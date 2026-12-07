<?php
declare(strict_types=1);
require __DIR__ . '/src/Database.php'; require __DIR__ . '/src/Http.php'; require __DIR__ . '/src/Auth.php'; require __DIR__ . '/src/AdminBootstrap.php'; require __DIR__ . '/src/BillingCycle.php'; require __DIR__ . '/src/TransactionImport.php'; require __DIR__ . '/src/PurchaseImport.php'; require __DIR__ . '/src/PurchaseForm.php'; require __DIR__ . '/src/SessionStore.php'; require __DIR__ . '/src/Attachments.php'; require __DIR__ . '/src/AttachmentImport.php'; require __DIR__ . '/src/Rules.php'; require __DIR__ . '/src/StatementCheck.php';

header('Access-Control-Allow-Credentials: true');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
$pdo = Database::connection(); AdminBootstrap::ensure($pdo); $method = $_SERVER['REQUEST_METHOD'];
$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: '/';

function rows(PDOStatement $statement): array { $statement->execute(); return $statement->fetchAll(); }
function one(PDOStatement $statement): ?array { $statement->execute(); return $statement->fetch() ?: null; }
function accountForUser(PDO $pdo, int $id, int $userId): array {
    $s = $pdo->prepare('SELECT * FROM accounts WHERE id = ? AND user_id = ?'); $s->execute([$id, $userId]);
    return $s->fetch() ?: Http::fail('Account not found.', 404);
}
// $id is the transaction being edited, so its own refunds and the refunds tied to it are counted correctly.
function validateTransaction(PDO $pdo, array $data, int $userId, ?int $id = null): array {
    $type = $data['type'] ?? ''; $amount = filter_var($data['amount_cents'] ?? null, FILTER_VALIDATE_INT);
    $date = $data['occurred_on'] ?? ''; $from = $data['from_account_id'] ?? null; $to = $data['to_account_id'] ?? null; $historical = filter_var($data['is_historical'] ?? false, FILTER_VALIDATE_BOOLEAN); $excluded = filter_var($data['exclude_from_insights'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if (!in_array($type, ['expense','income','transfer'], true) || $amount === false || $amount <= 0 || !DateTimeImmutable::createFromFormat('!Y-m-d', $date)) Http::fail('Type, positive amount, and valid date are required.');
    $from = $from === null || $from === '' ? null : (int)$from; $to = $to === null || $to === '' ? null : (int)$to;
    if ($historical) {
        if ($from || $to) Http::fail('Transactions that don’t change balances cannot be connected to an account.');
    } elseif (($type === 'expense' && (!$from || $to)) || ($type === 'income' && ($from || !$to)) || ($type === 'transfer' && (!$from || !$to || $from === $to))) Http::fail('The selected accounts do not match this transaction type.');
    foreach (array_filter([$from, $to]) as $accountId) accountForUser($pdo, $accountId, $userId);
    $category = empty($data['category_id']) ? null : (int)$data['category_id'];
    if ($category) { $s=$pdo->prepare('SELECT id FROM categories WHERE id = ? AND user_id = ?'); $s->execute([$category,$userId]); if (!$s->fetch()) Http::fail('Category not found.', 404); }
    // What the bank says: the day it posted the transaction, and the amount in another currency when it was charged in one.
    $blank = fn($v) => $v === null || (is_string($v) && trim($v) === '');
    $posted = $blank($data['posted_on'] ?? null) ? null : (string)$data['posted_on'];
    if ($posted !== null && !DateTimeImmutable::createFromFormat('!Y-m-d', $posted)) Http::fail('The posted date has to be a valid date.');
    $currency = $blank($data['original_currency'] ?? null) ? null : strtoupper(trim((string)$data['original_currency']));
    $original = $blank($data['original_amount_cents'] ?? null) ? null : filter_var($data['original_amount_cents'], FILTER_VALIDATE_INT);
    if (($currency === null) !== ($original === null) || $original === false || ($original !== null && $original <= 0) || ($currency !== null && !preg_match('/^[A-Z]{3}$/', $currency))) Http::fail('Give the original amount and its three-letter currency together, or leave both empty.');
    $source = $data['source'] ?? 'manual'; if (!in_array($source, ['manual','import','statement','store','receipt'], true)) Http::fail('Unknown source.');
    $reference = $blank($data['external_ref'] ?? null) ? null : trim((string)$data['external_ref']);
    if ($reference !== null && mb_strlen($reference) > 120) Http::fail('The reference can be at most 120 characters.');
    // A one-off purchase (a car, a laptop) is still spending, shown apart from day-to-day spending.
    $scope = ($data['spending_scope'] ?? 'day_to_day') === 'one_off' && $type === 'expense' ? 'one_off' : 'day_to_day';
    // A refund lowers what its purchase cost instead of counting as income, so it has to point at an expense it doesn't exceed.
    $refundOf = $blank($data['refund_of_id'] ?? null) ? null : filter_var($data['refund_of_id'], FILTER_VALIDATE_INT);
    if ($refundOf === false) Http::fail('Choose the purchase this refund is for.');
    if ($refundOf !== null) {
        if ($type !== 'income') Http::fail('Only income can be a refund.');
        if ($refundOf === $id) Http::fail('A transaction can’t be a refund of itself.');
        $s=$pdo->prepare("SELECT t.amount_cents, (SELECT COALESCE(SUM(r.amount_cents),0) FROM transactions r WHERE r.user_id=t.user_id AND r.refund_of_id=t.id AND r.id<>?) AS refunded FROM transactions t WHERE t.id=? AND t.user_id=? AND t.type='expense'");
        $s->execute([$id ?? 0, $refundOf, $userId]); $purchase=$s->fetch();
        if (!$purchase) Http::fail('The purchase this refund is for wasn’t found. Choose an expense.', 404);
        if ($amount > (int)$purchase['amount_cents'] - (int)$purchase['refunded']) Http::fail('Refunds for that purchase would add up to more than it cost.');
    }
    // A purchase with refunds tied to it stays an expense that costs at least what was refunded.
    if ($id !== null) {
        $s=$pdo->prepare('SELECT COALESCE(SUM(amount_cents),0) FROM transactions WHERE user_id=? AND refund_of_id=?'); $s->execute([$userId,$id]); $refunded=(int)$s->fetchColumn();
        if ($refunded && $type !== 'expense') Http::fail('Refunds are tied to this purchase, so it has to stay an expense. Unlink them first.');
        if ($refunded > $amount) Http::fail('Refunds tied to this purchase add up to more than this amount.');
        // A charge linked to purchases stays an expense that covers those links, and income that paid you back for
        // purchases stays income that covers those paybacks, so purchases and the money behind them keep adding up.
        $s=$pdo->prepare('SELECT (SELECT COALESCE(SUM(amount_cents),0) FROM purchase_payments WHERE transaction_id=?) AS linked, (SELECT COALESCE(SUM(paid_cents),0) FROM item_shares WHERE payback_transaction_id=?) AS payback'); $s->execute([$id,$id]); $links=$s->fetch();
        if ((int)$links['linked'] && $type !== 'expense') Http::fail('This charge is linked to a purchase, so it has to stay an expense. Unlink it on the Purchases page first.');
        if ((int)$links['linked'] > $amount) Http::fail('This charge is linked to purchases for '.moneyText((int)$links['linked']).', so it can’t be less than that. Unlink it on the Purchases page first.');
        if ((int)$links['payback'] && ($type !== 'income' || $refundOf !== null)) Http::fail('This income paid you back for a purchase, so it has to stay income and can’t be a refund. Unlink the payback on the Purchases page first.');
        if ((int)$links['payback'] > $amount) Http::fail('This income paid you back '.moneyText((int)$links['payback']).' for purchases, so it can’t be less than that. Unlink the payback on the Purchases page first.');
    }
    return ['type'=>$type,'amount_cents'=>$amount,'original_currency'=>$currency,'original_amount_cents'=>$original,'occurred_on'=>$date,'posted_on'=>$posted,'is_historical'=>(int)$historical,'from_account_id'=>$from,'to_account_id'=>$to,'category_id'=>$category,'refund_of_id'=>$refundOf,'merchant'=>trim($data['merchant'] ?? '') ?: null,'note'=>trim($data['note'] ?? '') ?: null,'source'=>$source,'external_ref'=>$reference,'exclude_from_insights'=>(int)($excluded && $type !== 'transfer'),'spending_scope'=>$scope];
}
function accountList(PDO $pdo, int $userId): array {
    $sql = "SELECT a.*, a.opening_balance_cents + COALESCE(SUM(CASE WHEN t.to_account_id=a.id THEN t.amount_cents ELSE 0 END),0) - COALESCE(SUM(CASE WHEN t.from_account_id=a.id THEN t.amount_cents ELSE 0 END),0) AS balance_cents, c.credit_limit_cents, c.statement_day, c.due_day FROM accounts a LEFT JOIN transactions t ON (t.from_account_id=a.id OR t.to_account_id=a.id) AND t.user_id=a.user_id LEFT JOIN credit_card_details c ON c.account_id=a.id WHERE a.user_id=? GROUP BY a.id ORDER BY a.is_archived, a.name";
    $s=$pdo->prepare($sql); $s->execute([$userId]); $accounts=$s->fetchAll();
    // The cards that spend from each account, so a store order's card ending can say which account paid for it.
    $s=$pdo->prepare('SELECT id, account_id, last4, label, active_from, active_until FROM account_cards WHERE user_id=? ORDER BY last4, id'); $s->execute([$userId]); $cards=[]; foreach($s->fetchAll() as $c)$cards[$c['account_id']][]=$c;
    return array_map(fn($a)=>[...$a,'cards'=>$cards[$a['id']]??[]],$accounts);
}
// Rules say what a bank line's text means. Each comes with the names of its account, category and other account, and
// the first day Fluent has a transaction in that other account, which a statement check warns about.
function ruleList(PDO $pdo, int $userId, ?int $id = null): array {
    $s=$pdo->prepare('SELECT r.id, r.account_id, a.name AS account, r.pattern, r.merchant, r.category_id, c.name AS category, r.transfer_account_id, ta.name AS transfer_account, (SELECT MIN(COALESCE(t.posted_on,t.occurred_on)) FROM transactions t WHERE t.user_id=r.user_id AND (t.from_account_id=r.transfer_account_id OR t.to_account_id=r.transfer_account_id)) AS transfer_first_activity_on, r.created_at FROM merchant_rules r LEFT JOIN accounts a ON a.id=r.account_id LEFT JOIN categories c ON c.id=r.category_id LEFT JOIN accounts ta ON ta.id=r.transfer_account_id WHERE r.user_id=?'.($id?' AND r.id=?':'').' ORDER BY r.pattern, r.id');
    $s->execute($id?[$userId,$id]:[$userId]); return $s->fetchAll();
}
// A rule from a form, checked against the person's own accounts and categories and their other rules. $id is the rule being changed.
function ruleInput(PDO $pdo, int $userId, array $b, ?int $id = null): array {
    try { $r=Rules::input($b); } catch (InvalidArgumentException $e) { Http::fail($e->getMessage()); }
    foreach (['account_id','transfer_account_id'] as $field) if ($r[$field]!==null) accountForUser($pdo,$r[$field],$userId);
    if ($r['category_id']!==null) { $s=$pdo->prepare('SELECT id FROM categories WHERE id=? AND user_id=?'); $s->execute([$r['category_id'],$userId]); if(!$s->fetch()) Http::fail('Category not found.',404); }
    // The database compares the text the way it compares names: without regard to case or accents.
    $s=$pdo->prepare('SELECT id FROM merchant_rules WHERE user_id=? AND pattern=? AND account_id <=> ? AND id<>?'); $s->execute([$userId,$r['pattern'],$r['account_id'],$id??0]);
    if ($s->fetch()) Http::fail('Another rule already looks for “'.$r['pattern'].'”'.($r['account_id']?' in that account':'').'. Change that one instead.',409);
    return $r;
}
// Refunds tied to each purchase, joined as rf. A refund lowers what its purchase cost instead of counting as income.
const REFUNDS_JOIN = 'LEFT JOIN (SELECT refund_of_id, SUM(amount_cents) AS refunded_cents FROM transactions WHERE user_id=? AND refund_of_id IS NOT NULL GROUP BY refund_of_id) rf ON rf.refund_of_id=t.id';
// What people paid you back for things you bought them, joined as pb on the charges that paid for those purchases. Each
// charge takes the part of a purchase's paybacks that matches its part of the purchase, so a payback lowers what its charge
// cost the way a refund does. A purchase with no charge linked has nothing to lower.
// Sums come from correlated subqueries, not grouped tables nested inside: MariaDB can turn those into lateral tables that lose rows.
const PAYBACKS_JOIN = 'LEFT JOIN (SELECT pp.transaction_id, p.user_id, SUM(LEAST(pp.amount_cents, ROUND(CAST((SELECT SUM(s.paid_cents) FROM item_shares s JOIN purchase_items i ON i.id=s.item_id WHERE i.purchase_id=p.id) AS DECIMAL(20,0))*pp.amount_cents/GREATEST((SELECT SUM(x.amount_cents) FROM purchase_payments x WHERE x.purchase_id=p.id), p.total_cents-COALESCE(p.refunded_cents,0))))) AS paid_back_cents FROM purchase_payments pp JOIN purchases p ON p.id=pp.purchase_id WHERE EXISTS (SELECT 1 FROM item_shares s JOIN purchase_items i ON i.id=s.item_id WHERE i.purchase_id=p.id AND s.paid_cents>0) GROUP BY pp.transaction_id, p.user_id) pb ON pb.transaction_id=t.id AND pb.user_id=t.user_id';
// Income that brought paybacks, joined as pk: that part of it is money coming back, not income.
const PAYBACK_INCOME_JOIN = 'LEFT JOIN (SELECT s.payback_transaction_id, p.user_id, SUM(s.paid_cents) AS payback_cents, MIN(pe.name) AS payback_person, MIN(p.id) AS payback_purchase_id, MIN(p.store) AS payback_store FROM item_shares s JOIN purchase_items i ON i.id=s.item_id JOIN purchases p ON p.id=i.purchase_id LEFT JOIN people pe ON pe.id=s.paid_by_id WHERE s.payback_transaction_id IS NOT NULL GROUP BY s.payback_transaction_id, p.user_id) pk ON pk.payback_transaction_id=t.id AND pk.user_id=t.user_id';
// Refunds and paybacks together. Only the refunds join takes a parameter, the person's id.
const ADJUSTMENTS_JOIN = REFUNDS_JOIN.' '.PAYBACKS_JOIN.' '.PAYBACK_INCOME_JOIN;
const NET_CENTS = 'GREATEST(t.amount_cents-COALESCE(rf.refunded_cents,0)-COALESCE(pb.paid_back_cents,0),0)'; // a charge refunded and also paid back by someone costs nothing, never less
// Income that isn't a refund, less the part of it that paid you back for purchases.
const INCOME_CENTS = '(CASE WHEN t.refund_of_id IS NULL THEN t.amount_cents-COALESCE(pk.payback_cents,0) ELSE 0 END)';
// What a ledger row says about its refunds and paybacks.
const ADJUSTMENT_COLUMNS = 'COALESCE(rf.refunded_cents,0) refunded_cents, COALESCE(pb.paid_back_cents,0) paid_back_cents, COALESCE(pk.payback_cents,0) payback_cents, pk.payback_person, pk.payback_purchase_id, pk.payback_store';
// The purchases each transaction paid for, joined as pu, so the ledger can say what a charge bought.
const PURCHASES_JOIN = 'LEFT JOIN (SELECT pp.transaction_id, COUNT(*) AS purchase_count, MIN(pp.purchase_id) AS purchase_id, MIN(p.store) AS purchase_store, SUM(pp.amount_cents) AS linked_cents FROM purchase_payments pp JOIN purchases p ON p.id=pp.purchase_id WHERE p.user_id=? GROUP BY pp.transaction_id) pu ON pu.transaction_id=t.id';
const ATTACHMENT_COLUMNS = 'id, purchase_id, item_id, transaction_id, statement_id, kind, file_name, mime_type, size_bytes, sha256, note, created_at';
// The files attached to these rows of one kind of place (purchase_id, item_id, transaction_id or statement_id), by row id.
function attachmentsOf(PDO $pdo, int $userId, string $column, array $ids): array {
    if (!$ids || !in_array($column, Attachments::OWNERS, true)) return [];
    $s=$pdo->prepare('SELECT '.ATTACHMENT_COLUMNS." FROM attachments WHERE user_id=? AND $column IN (".implode(',',array_fill(0,count($ids),'?')).') ORDER BY id'); $s->execute([$userId,...array_map('intval',$ids)]);
    $by=[]; foreach ($s->fetchAll() as $f) $by[$f[$column]][]=$f; return $by;
}
// The stored files of the attachments a delete is about to take with it, so they can leave the server too.
function filesOf(PDO $pdo, int $userId, string $where, array $params): array { $s=$pdo->prepare("SELECT DISTINCT a.sha256 FROM attachments a WHERE a.user_id=? AND ($where)"); $s->execute([$userId,...$params]); return $s->fetchAll(PDO::FETCH_COLUMN); }
// Deletes those files once no attachment uses them. The rows are already gone, so a folder that can't be reached only leaves the files behind.
function forgetFiles(PDO $pdo, int $userId, array $hashes): void { if (!$hashes) return; try { Attachments::sweep($pdo, Attachments::dir(), $userId, $hashes); } catch (Throwable) {} }
function attachmentDir(): string { try { return Attachments::dir(); } catch (RuntimeException $e) { Http::fail($e->getMessage(), 500); } }
// The one place a file goes, checked against the person's own purchases, items, transactions and statements.
function attachmentOwner(PDO $pdo, int $userId, array $b): array {
    $given=array_values(array_filter(Attachments::OWNERS, fn($c)=>($b[$c]??'')!=='' && $b[$c]!==null));
    if (count($given)!==1) Http::fail('Attach each file to one purchase, item, transaction or statement.');
    $column=$given[0]; $id=filter_var($b[$column],FILTER_VALIDATE_INT); if(!$id) Http::fail('Choose where the file goes.');
    $sql=['purchase_id'=>'SELECT p.id FROM purchases p WHERE p.id=? AND p.user_id=?','item_id'=>'SELECT i.id FROM purchase_items i JOIN purchases p ON p.id=i.purchase_id WHERE i.id=? AND p.user_id=?','transaction_id'=>'SELECT t.id FROM transactions t WHERE t.id=? AND t.user_id=?','statement_id'=>'SELECT s.id FROM statements s WHERE s.id=? AND s.user_id=?'][$column];
    $s=$pdo->prepare($sql); $s->execute([$id,$userId]); if(!$s->fetch()) Http::fail(['purchase_id'=>'Purchase','item_id'=>'Item','transaction_id'=>'Transaction','statement_id'=>'Statement'][$column].' not found.',404);
    return [$column,$id];
}
// Every purchase with its items and the charges that paid for it, newest first. $id narrows it to one purchase.
function purchaseList(PDO $pdo, int $userId, ?int $id = null): array {
    $where='p.user_id=?'.($id?' AND p.id=?':''); $params=$id?[$userId,$id]:[$userId];
    $s=$pdo->prepare("SELECT p.* FROM purchases p WHERE $where ORDER BY p.ordered_on DESC, p.id DESC"); $s->execute($params); $purchases=$s->fetchAll();
    // Who each item was bought for, what they owe for it and what they've paid back, with the income that brought it.
    $s=$pdo->prepare("SELECT s.*, pe.name AS person_name, pa.name AS paid_by_name, t.occurred_on AS payback_date, t.amount_cents AS payback_transaction_cents, t.merchant AS payback_merchant, ta.name AS payback_account FROM item_shares s JOIN purchase_items i ON i.id=s.item_id JOIN purchases p ON p.id=i.purchase_id JOIN people pe ON pe.id=s.person_id LEFT JOIN people pa ON pa.id=s.paid_by_id LEFT JOIN transactions t ON t.id=s.payback_transaction_id AND t.user_id=p.user_id LEFT JOIN accounts ta ON ta.id=t.to_account_id WHERE $where ORDER BY s.item_id, s.id"); $s->execute($params); $shares=[]; foreach($s->fetchAll() as $r)$shares[$r['item_id']][]=$r;
    $s=$pdo->prepare("SELECT i.* FROM purchase_items i JOIN purchases p ON p.id=i.purchase_id WHERE $where ORDER BY i.purchase_id, i.position"); $s->execute($params); $rows=$s->fetchAll();
    // Receipts and other files kept with each purchase, and each item's photos.
    $files=attachmentsOf($pdo,$userId,'purchase_id',array_column($purchases,'id')); $photos=attachmentsOf($pdo,$userId,'item_id',array_column($rows,'id'));
    $items=[]; foreach($rows as $i)$items[$i['purchase_id']][]=[...$i,'shares'=>$shares[$i['id']]??[],'files'=>$photos[$i['id']]??[]];
    $s=$pdo->prepare("SELECT pp.purchase_id, pp.transaction_id, pp.amount_cents, t.amount_cents AS transaction_cents, t.occurred_on, t.posted_on, t.merchant, t.is_historical, t.source, fa.name AS account_name FROM purchase_payments pp JOIN purchases p ON p.id=pp.purchase_id JOIN transactions t ON t.id=pp.transaction_id AND t.user_id=p.user_id LEFT JOIN accounts fa ON fa.id=t.from_account_id WHERE $where ORDER BY t.occurred_on, t.id"); $s->execute($params); $payments=[]; foreach($s->fetchAll() as $r)$payments[$r['purchase_id']][]=$r;
    return array_map(fn($p)=>[...$p,'items'=>$items[$p['id']]??[],'payments'=>$payments[$p['id']]??[],'files'=>$files[$p['id']]??[]],$purchases);
}
function purchaseForUser(PDO $pdo, int $id, int $userId): array { return purchaseList($pdo,$userId,$id)[0] ?? Http::fail('Purchase not found.',404); }
function moneyText(int $cents): string { return '$'.number_format($cents/100,2); }
function personName(mixed $value): string {
    $name=is_string($value)?trim($value):'';
    if ($name==='' || mb_strlen($name)>60) Http::fail('A name is 1 to 60 characters.');
    return $name;
}
// A person with how many shares name them, as the one it was for or the one who paid it back.
function personForUser(PDO $pdo, int $id, int $userId): array {
    $s=$pdo->prepare('SELECT pe.id, pe.name, (SELECT COUNT(*) FROM item_shares s WHERE s.person_id=pe.id OR s.paid_by_id=pe.id) AS share_count FROM people pe WHERE pe.id=? AND pe.user_id=?'); $s->execute([$id,$userId]);
    return $s->fetch() ?: Http::fail('Person not found.',404);
}
// A share, checked: their part fits in what the item cost next to its other shares, what they paid back fits in their
// part, and the income that brought it has that much left that isn't a refund or another payback.
function shareInput(PDO $pdo, int $userId, array $item, array $b, ?int $shareId): array {
    $int=fn($v)=>$v===null||$v===''?null:filter_var($v,FILTER_VALIDATE_INT);
    $person=$int($b['person_id']??null); if(!$person) Http::fail('Choose who it was for.');
    personForUser($pdo,$person,$userId);
    foreach ($item['shares'] as $s) if ((int)$s['person_id']===$person && (int)$s['id']!==($shareId??0)) Http::fail('That person already has a share of this item. Change theirs instead.',409);
    $share=$int($b['share_cents']??null); if($share===null||$share===false||$share<0) Http::fail('Their share is an amount of zero or more.');
    $others=array_sum(array_map(fn($s)=>(int)$s['id']===$shareId?0:(int)$s['share_cents'],$item['shares']));
    if ($share+$others>(int)$item['total_cents']) Http::fail('The shares of this item would add up to more than it cost ('.moneyText((int)$item['total_cents']).').');
    $paid=$int($b['paid_cents']??null)??0; if($paid===false||$paid<0) Http::fail('What they paid back is an amount of zero or more.');
    if ($paid>$share) Http::fail('They can’t have paid back more than their share.');
    $paidBy=$paid>0?$int($b['paid_by_id']??null):null; if($paidBy===false) Http::fail('Choose who paid you back.');
    if ($paidBy) personForUser($pdo,$paidBy,$userId);
    $income=$paid>0?$int($b['payback_transaction_id']??null):null; if($income===false) Http::fail('Choose the income that paid you back.');
    if ($income) {
        $s=$pdo->prepare("SELECT t.amount_cents, t.refund_of_id, (SELECT COALESCE(SUM(o.paid_cents),0) FROM item_shares o WHERE o.payback_transaction_id=t.id AND o.id<>?) AS taken FROM transactions t WHERE t.id=? AND t.user_id=? AND t.type='income'"); $s->execute([$shareId??0,$income,$userId]); $t=$s->fetch();
        if (!$t) Http::fail('Choose one of your income transactions.',404);
        if ($t['refund_of_id']!==null) Http::fail('That income is a refund, so it can’t also pay back a purchase.');
        $left=(int)$t['amount_cents']-(int)$t['taken'];
        if ($paid>$left) Http::fail('That income has only '.moneyText(max(0,$left)).' left to pay back purchases.');
    }
    $note=trim((string)($b['note']??'')); if(mb_strlen($note)>255) Http::fail('The note can be at most 255 characters.');
    return ['person_id'=>$person,'share_cents'=>$share,'paid_cents'=>$paid,'paid_by_id'=>$paidBy?:null,'payback_transaction_id'=>$income?:null,'note'=>$note===''?null:$note];
}
// What the bank says an account held when each statement closed, next to what Fluent says for that day. Fluent counts a
// transaction on the day the bank posted it when it knows that day, because that's the day the bank counts it.
function statementList(PDO $pdo, int $userId, ?int $accountId = null): array {
    $flow = 'FROM transactions t WHERE t.user_id=s.user_id AND (t.from_account_id=a.id OR t.to_account_id=a.id)';
    $s=$pdo->prepare("SELECT s.*, a.name AS account_name, a.type AS account_type, a.opening_balance_cents+COALESCE((SELECT SUM(CASE WHEN t.to_account_id=a.id THEN t.amount_cents ELSE -t.amount_cents END) $flow AND COALESCE(t.posted_on,t.occurred_on)<=s.period_end),0) AS fluent_balance_cents, (SELECT MIN(COALESCE(t.posted_on,t.occurred_on)) $flow) AS first_activity_on FROM statements s JOIN accounts a ON a.id=s.account_id AND a.user_id=s.user_id WHERE s.user_id=?".($accountId?' AND s.account_id=?':'').' ORDER BY s.period_end DESC, s.id DESC');
    $s->execute($accountId?[$userId,$accountId]:[$userId]); $rows=$s->fetchAll(); $files=attachmentsOf($pdo,$userId,'statement_id',array_column($rows,'id'));
    return array_map(fn($r) => [...$r, 'difference_cents' => (int)$r['closing_balance_cents'] - (int)$r['fluent_balance_cents'], 'files' => $files[$r['id']] ?? []], $rows);
}
function insightGroup(string $group): string {
    $fields = ['day'=>"DATE_FORMAT(t.occurred_on, '%Y-%m-%d')",'month'=>"DATE_FORMAT(t.occurred_on, '%Y-%m')",'category'=>"COALESCE(c.name, 'Uncategorized')",'merchant'=>"COALESCE(t.merchant, 'Unspecified')"];
    return $fields[$group] ?? Http::fail('Invalid grouping.');
}
// The first date of a month or day label and the date after it ends. Comparing DATE_FORMAT output with a bound value returns a 500 on Hostinger.
function insightDates(string $group, string $label): array {
    $format=$group==='month'?'Y-m':'Y-m-d'; $first=DateTimeImmutable::createFromFormat("!$format",$label);
    if(!$first||$first->format($format)!==$label)Http::fail('Choose a valid month or day to review.');
    return [$first->format('Y-m-d'),$first->modify($group==='month'?'+1 month':'+1 day')->format('Y-m-d')];
}
function dateFilters(string $column): array {
    $where = []; $params = [];
    foreach (['from'=>'>=','to'=>'<='] as $key=>$op) if (!empty($_GET[$key])) { $where[] = "$column $op ?"; $params[] = $_GET[$key]; }
    return [$where, $params];
}

// Authentication
if ($path === '/api/auth/login' && $method === 'POST') { $b=Http::body(); $s=$pdo->prepare('SELECT * FROM users WHERE email=?'); $s->execute([strtolower(trim($b['email']??''))]); $u=$s->fetch(); if (!$u || !password_verify($b['password']??'', $u['password_hash'])) Http::fail('Invalid email or password.',401); Auth::login((int)$u['id']); Http::respond(['id'=>(int)$u['id'],'email'=>$u['email'],'base_currency'=>$u['base_currency'],'role'=>$u['role']]); }
if ($path === '/api/auth/logout' && $method === 'POST') { Auth::logout(); Http::respond(['ok'=>true]); }
if ($path === '/api/auth/me' && $method === 'GET') Http::respond(Auth::currentUser($pdo));
if ($path === '/api/auth/me' && $method === 'PATCH') { $user=Auth::currentUser($pdo);$b=Http::body();if(!array_key_exists('skip_balances_by_default',$b))Http::fail('Nothing to update.');$skip=(int)filter_var($b['skip_balances_by_default'],FILTER_VALIDATE_BOOLEAN);$pdo->prepare('UPDATE users SET skip_balances_by_default=? WHERE id=?')->execute([$skip,$user['id']]);Http::respond([...$user,'skip_balances_by_default'=>$skip]); }

$userId = Auth::userId();
// Administration: account creation is intentionally unavailable to non-admin users.
if ($path === '/api/admin/users' && $method === 'GET') {
    Auth::requireAdmin($pdo);
    $users = $pdo->query('SELECT id, email, base_currency, role, created_at FROM users ORDER BY created_at DESC')->fetchAll();
    Http::respond($users);
}
if ($path === '/api/admin/users' && $method === 'POST') {
    Auth::requireAdmin($pdo); $body = Http::body();
    $email = filter_var($body['email'] ?? '', FILTER_VALIDATE_EMAIL); $password = $body['password'] ?? ''; $currency = strtoupper($body['base_currency'] ?? 'MXN');
    if (!$email || strlen($password) < 8 || !preg_match('/^[A-Z]{3}$/', $currency)) Http::fail('Provide an email, an 8-character password, and a three-letter currency.');
    try { $s = $pdo->prepare("INSERT INTO users (email, password_hash, base_currency, role) VALUES (?, ?, ?, 'user')"); $s->execute([$email, password_hash($password, PASSWORD_DEFAULT), $currency]); }
    catch (PDOException) { Http::fail('That email is already registered.', 409); }
    Http::respond(['id'=>(int)$pdo->lastInsertId(), 'email'=>$email, 'base_currency'=>$currency, 'role'=>'user'], 201);
}
// Accounts
if ($path === '/api/accounts' && $method === 'GET') Http::respond(accountList($pdo,$userId));
if ($path === '/api/accounts' && $method === 'POST') {
    $b=Http::body(); $type=$b['type']??''; $name=trim($b['name']??''); $opening=filter_var($b['opening_balance_cents']??0,FILTER_VALIDATE_INT);
    if (!$name || !in_array($type,['cash','savings','debit','credit','investment'],true) || $opening===false) Http::fail('Name, account type, and integer opening balance are required.');
    $pdo->beginTransaction(); try { $s=$pdo->prepare('INSERT INTO accounts (user_id,name,type,opening_balance_cents) VALUES (?,?,?,?)');$s->execute([$userId,$name,$type,$opening]);$id=(int)$pdo->lastInsertId(); if ($type==='credit') { $limit=filter_var($b['credit_limit_cents']??null,FILTER_VALIDATE_INT);$sd=filter_var($b['statement_day']??null,FILTER_VALIDATE_INT);$dd=filter_var($b['due_day']??null,FILTER_VALIDATE_INT);if($limit===false||$limit<0||$sd<1||$sd>31||$dd<1||$dd>31) Http::fail('Credit limit, statement day, and due day are required for a card.'); $pdo->prepare('INSERT INTO credit_card_details VALUES (?,?,?,?)')->execute([$id,$limit,$sd,$dd]); } $pdo->commit(); } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; } Http::respond(accountForUser($pdo,$id,$userId),201);
}
if (preg_match('#^/api/accounts/(\d+)$#',$path,$m) && $method === 'PATCH') {
    $a=accountForUser($pdo,(int)$m[1],$userId); $b=Http::body(); $name=trim($b['name']??$a['name']);
    $opening=array_key_exists('opening_balance_cents',$b)?filter_var($b['opening_balance_cents'],FILTER_VALIDATE_INT):(int)$a['opening_balance_cents'];
    $archived=array_key_exists('is_archived',$b)?(int)(bool)$b['is_archived']:(int)$a['is_archived'];
    if(!$name || $opening===false) Http::fail('Account name and integer opening balance are required.');
    $pdo->beginTransaction(); try {
        $pdo->prepare('UPDATE accounts SET name=?, opening_balance_cents=?, is_archived=? WHERE id=? AND user_id=?')->execute([$name,$opening,$archived,$a['id'],$userId]);
        if ($a['type']==='credit') { $s=$pdo->prepare('SELECT * FROM credit_card_details WHERE account_id=?');$s->execute([$a['id']]);$card=$s->fetch();$limit=array_key_exists('credit_limit_cents',$b)?filter_var($b['credit_limit_cents'],FILTER_VALIDATE_INT):(int)$card['credit_limit_cents'];$sd=array_key_exists('statement_day',$b)?filter_var($b['statement_day'],FILTER_VALIDATE_INT):(int)$card['statement_day'];$dd=array_key_exists('due_day',$b)?filter_var($b['due_day'],FILTER_VALIDATE_INT):(int)$card['due_day'];if($limit===false||$limit<0||$sd<1||$sd>31||$dd<1||$dd>31)Http::fail('Provide a valid credit limit, statement day, and due day.');$pdo->prepare('UPDATE credit_card_details SET credit_limit_cents=?,statement_day=?,due_day=? WHERE account_id=?')->execute([$limit,$sd,$dd,$a['id']]); }
        $pdo->commit();
    } catch(Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    Http::respond(accountForUser($pdo,$a['id'],$userId));
}
// A new balance is recorded as a one-sided transfer of the difference: earlier balances and net worth keep their history, and transfers never count as spending or income.
if (preg_match('#^/api/accounts/(\d+)/balance$#',$path,$m) && $method === 'POST') {
    $a=accountForUser($pdo,(int)$m[1],$userId); $b=Http::body(); $target=filter_var($b['balance_cents']??null,FILTER_VALIDATE_INT); $date=$b['occurred_on']??'';
    if($target===false || !DateTimeImmutable::createFromFormat('!Y-m-d',$date)) Http::fail('A balance in whole cents and a date are required.');
    $change=$target-(int)array_column(accountList($pdo,$userId),'balance_cents','id')[$a['id']];
    if($change!==0) $pdo->prepare("INSERT INTO transactions (user_id,type,amount_cents,occurred_on,from_account_id,to_account_id,merchant) VALUES (?,'transfer',?,?,?,?,'Balance adjustment')")->execute([$userId,abs($change),$date,$change<0?$a['id']:null,$change>0?$a['id']:null]);
    Http::respond(['balance_cents'=>$target,'change_cents'=>$change]);
}
if (preg_match('#^/api/accounts/(\d+)$#',$path,$m) && $method === 'DELETE') {
    $a=accountForUser($pdo,(int)$m[1],$userId);
    $s=$pdo->prepare('SELECT id FROM transactions WHERE user_id=? AND (from_account_id=? OR to_account_id=?) LIMIT 1');
    $s->execute([$userId,$a['id'],$a['id']]);
    if($s->fetch()) Http::fail('Accounts with transaction history cannot be deleted. Archive this account instead.',409);
    $hashes=filesOf($pdo,$userId,'a.statement_id IN (SELECT id FROM statements WHERE account_id=?)',[$a['id']]); // its statements go with it, and their files
    $pdo->prepare('DELETE FROM accounts WHERE id=? AND user_id=?')->execute([$a['id'],$userId]);
    forgetFiles($pdo,$userId,$hashes); Http::respond(['ok'=>true]);
}
if (preg_match('#^/api/accounts/(\d+)/delete$#',$path,$m) && $method === 'POST') {
    $a=accountForUser($pdo,(int)$m[1],$userId);
    $s=$pdo->prepare('SELECT id FROM transactions WHERE user_id=? AND (from_account_id=? OR to_account_id=?) LIMIT 1');
    $s->execute([$userId,$a['id'],$a['id']]);
    if($s->fetch()) Http::fail('Accounts with transaction history cannot be deleted. Archive this account instead.',409);
    $hashes=filesOf($pdo,$userId,'a.statement_id IN (SELECT id FROM statements WHERE account_id=?)',[$a['id']]); // its statements go with it, and their files
    $pdo->prepare('DELETE FROM accounts WHERE id=? AND user_id=?')->execute([$a['id'],$userId]);
    forgetFiles($pdo,$userId,$hashes); Http::respond(['ok'=>true]);
}
if (preg_match('#^/api/accounts/(\d+)/statement$#',$path,$m) && $method === 'GET') { $a=accountForUser($pdo,(int)$m[1],$userId);if($a['type']!=='credit')Http::fail('Statements are available only for credit cards.');$s=$pdo->prepare('SELECT * FROM credit_card_details WHERE account_id=?');$s->execute([$a['id']]);$card=$s->fetch();$cycle=BillingCycle::latestClosedCycle((int)$card['statement_day'],(int)$card['due_day'],new DateTimeImmutable('today'));$q=$pdo->prepare("SELECT COALESCE(SUM(CASE WHEN from_account_id=? THEN amount_cents WHEN to_account_id=? THEN -amount_cents ELSE 0 END),0) owed FROM transactions WHERE user_id=? AND occurred_on BETWEEN ? AND ?");$q->execute([$a['id'],$a['id'],$userId,$cycle['start'],$cycle['end']]);$owed=max(0,(int)$q->fetch()['owed']);Http::respond([...$cycle,'amount_due_cents'=>$owed]); }
// Card endings: which account a card spends from. A store order's card ending then says which account paid for it.
if (preg_match('#^/api/accounts/(\d+)/cards$#',$path,$m) && $method === 'POST') {
    $a=accountForUser($pdo,(int)$m[1],$userId); $b=Http::body();
    $last4=trim((string)($b['last4']??'')); if(!preg_match('/^\d{4}$/',$last4)) Http::fail('Give the card’s last four digits.');
    $label=trim((string)($b['label']??'')); if(mb_strlen($label)>60) Http::fail('The card’s name can be at most 60 characters.');
    $day=function(string $field) use ($b): ?string { $v=trim((string)($b[$field]??'')); if($v==='') return null; $d=DateTimeImmutable::createFromFormat('!Y-m-d',$v); if(!$d||$d->format('Y-m-d')!==$v) Http::fail('Use real days for when the card was in use, or leave them empty.'); return $v; };
    $from=$day('active_from'); $until=$day('active_until'); if($from!==null&&$until!==null&&$from>$until) Http::fail('The card’s first day comes after its last day.');
    try { $pdo->prepare('INSERT INTO account_cards (user_id,account_id,last4,label,active_from,active_until) VALUES (?,?,?,?,?,?)')->execute([$userId,$a['id'],$last4,$label===''?null:$label,$from,$until]); }
    catch (PDOException) { Http::fail("{$a['name']} already has a card ending in $last4.",409); }
    Http::respond(['id'=>(int)$pdo->lastInsertId(),'account_id'=>(int)$a['id'],'last4'=>$last4,'label'=>$label===''?null:$label,'active_from'=>$from,'active_until'=>$until],201);
}
if (preg_match('#^/api/cards/(\d+)/delete$#',$path,$m) && $method === 'POST') { $s=$pdo->prepare('DELETE FROM account_cards WHERE id=? AND user_id=?'); $s->execute([(int)$m[1],$userId]); if(!$s->rowCount())Http::fail('Card not found.',404); Http::respond(['ok'=>true]); }

// Bank statements
if ($path === '/api/statements' && $method === 'GET') { $account=empty($_GET['account_id'])?null:(int)accountForUser($pdo,(int)$_GET['account_id'],$userId)['id']; Http::respond(statementList($pdo,$userId,$account)); }
if ($path === '/api/statements' && $method === 'POST') {
    $b=Http::body(); $a=accountForUser($pdo,(int)($b['account_id']??0),$userId); $end=$b['period_end']??''; $start=($b['period_start']??'')?:null;
    $closing=filter_var($b['closing_balance_cents']??null,FILTER_VALIDATE_INT); $opening=($b['opening_balance_cents']??null)===null||($b['opening_balance_cents']??'')===''?null:filter_var($b['opening_balance_cents'],FILTER_VALIDATE_INT); $note=trim((string)($b['note']??''))?:null;
    if (!DateTimeImmutable::createFromFormat('!Y-m-d',$end) || $closing===false || $opening===false || ($start!==null && (!DateTimeImmutable::createFromFormat('!Y-m-d',$start) || $start>$end))) Http::fail('A closing date and a closing balance in whole cents are required.');
    if ($note!==null && mb_strlen($note)>255) Http::fail('The note can be at most 255 characters.');
    try { $pdo->prepare('INSERT INTO statements (user_id,account_id,period_start,period_end,opening_balance_cents,closing_balance_cents,note) VALUES (?,?,?,?,?,?,?)')->execute([$userId,$a['id'],$start,$end,$opening,$closing,$note]); }
    catch (PDOException) { Http::fail('This account already has a statement closing on that day.',409); }
    $id=(int)$pdo->lastInsertId(); Http::respond(array_values(array_filter(statementList($pdo,$userId,(int)$a['id']),fn($r)=>(int)$r['id']===$id))[0],201);
}
if (preg_match('#^/api/statements/(\d+)(/delete)?$#',$path,$m) && ($method==='DELETE' || ($method==='POST' && !empty($m[2])))) { $hashes=filesOf($pdo,$userId,'a.statement_id=?',[(int)$m[1]]); $s=$pdo->prepare('DELETE FROM statements WHERE id=? AND user_id=?'); $s->execute([(int)$m[1],$userId]); if(!$s->rowCount())Http::fail('Statement not found.',404); forgetFiles($pdo,$userId,$hashes); Http::respond(['ok'=>true]); }
// Checking statement files against Fluent, like an import: the first request shows what would happen, and the second saves
// it only if checking again gives the same answer. "unmatch" lists lines the person says match nothing in Fluent, which
// changes the answer, and "skip" the new lines to leave out when saving, which doesn't.
if ($path === '/api/statements/check' && $method === 'POST') {
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''), 'application/json')) Http::fail('Send the statements as JSON.', 415);
    $b=Http::body();
    foreach (['unmatch','skip'] as $list) if (isset($b[$list]) && (!is_array($b[$list]) || !array_is_list($b[$list]) || count($b[$list])>StatementCheck::LINES_LIMIT)) Http::fail('Choose lines from the statements being checked.');
    // The database matches names, so a file finds whichever account the database would treat as the same name.
    $accounts=function(string $name) use ($pdo,$userId){ $s=$pdo->prepare('SELECT a.id, a.name, a.type, (SELECT MIN(COALESCE(t.posted_on,t.occurred_on)) FROM transactions t WHERE t.user_id=a.user_id AND (t.from_account_id=a.id OR t.to_account_id=a.id)) AS first_activity_on FROM accounts a WHERE a.user_id=? AND a.name=?'); $s->execute([$userId,$name]); return $s->fetchAll(); };
    $ledger=function(int $account,string $from,string $to) use ($pdo,$userId){ $s=$pdo->prepare("SELECT id,type,amount_cents,occurred_on,posted_on,is_historical,from_account_id,to_account_id,merchant,note,source,external_ref FROM transactions WHERE user_id=? AND (from_account_id=? OR to_account_id=? OR (is_historical=1 AND from_account_id IS NULL AND to_account_id IS NULL AND type IN ('expense','income'))) AND (occurred_on BETWEEN ? AND ? OR posted_on BETWEEN ? AND ?) ORDER BY id"); $s->execute([$userId,$account,$account,$from,$to,$from,$to]); return $s->fetchAll(); };
    $balance=$pdo->prepare('SELECT a.opening_balance_cents+COALESCE((SELECT SUM(CASE WHEN t.to_account_id=a.id THEN t.amount_cents ELSE -t.amount_cents END) FROM transactions t WHERE t.user_id=a.user_id AND (t.from_account_id=a.id OR t.to_account_id=a.id) AND COALESCE(t.posted_on,t.occurred_on)<=?),0) FROM accounts a WHERE a.id=? AND a.user_id=?');
    $balanceAt=function(int $account,string $day) use ($balance,$userId){ $balance->execute([$day,$account,$userId]); return (int)$balance->fetchColumn(); };
    // Balance adjustments: one-sided transfers made by Update balance. A statement's own one-sided transfers aren't.
    $adjust=$pdo->prepare("SELECT t.id, COALESCE(t.posted_on,t.occurred_on) AS day, CASE WHEN t.to_account_id IS NULL THEN -t.amount_cents ELSE t.amount_cents END AS cents, a.name AS account FROM transactions t JOIN accounts a ON a.id=COALESCE(t.from_account_id,t.to_account_id) WHERE t.user_id=? AND t.type='transfer' AND (t.from_account_id IS NULL)<>(t.to_account_id IS NULL) AND COALESCE(t.from_account_id,t.to_account_id)=? AND COALESCE(t.source,'')<>'statement' ORDER BY day, t.id");
    $adjustments=function(int $account) use ($adjust,$userId){ $adjust->execute([$userId,$account]); return $adjust->fetchAll(); };
    $s=$pdo->prepare('SELECT account_id,period_start,period_end,opening_balance_cents,closing_balance_cents FROM statements WHERE user_id=?'); $s->execute([$userId]);
    $plan=StatementCheck::plan($b['statements']??null,$accounts,$ledger,$balanceAt,$s->fetchAll(),ruleList($pdo,$userId),$b['unmatch']??[],$adjustments);
    if (empty($b['apply'])) Http::respond($plan);
    if ($plan['error_count']) Http::fail('Fix the problems in the statement files before importing them.');
    if (($b['fingerprint']??null)!==$plan['fingerprint']) Http::fail('Your transactions or statements changed after these statements were checked. Check them again before importing.',409);
    Http::respond(StatementCheck::save($pdo,$userId,$plan,$b['skip']??[]));
}

// Rules: what the text of a bank line means. A statement check uses them to name the lines it adds.
if ($path === '/api/rules' && $method === 'GET') Http::respond(ruleList($pdo,$userId));
if ($path === '/api/rules' && $method === 'POST') { $r=ruleInput($pdo,$userId,Http::body()); $pdo->prepare('INSERT INTO merchant_rules (user_id,account_id,pattern,merchant,category_id,transfer_account_id) VALUES (?,?,?,?,?,?)')->execute([$userId,$r['account_id'],$r['pattern'],$r['merchant'],$r['category_id'],$r['transfer_account_id']]); Http::respond(ruleList($pdo,$userId,(int)$pdo->lastInsertId())[0],201); }
// A rules file, like the imports: the first request shows what would be added, and the second adds it if checking again
// gives the same answer. Rules and cards Fluent already has are left as they are.
if ($path === '/api/rules/import' && $method === 'POST') {
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''), 'application/json')) Http::fail('Send the rules as JSON.', 415);
    $b=Http::body();
    $named=function(string $table) use ($pdo,$userId){ $s=$pdo->prepare("SELECT id,name FROM $table WHERE user_id=? AND name=?"); return function(string $name) use ($s,$userId){ $s->execute([$userId,$name]); return $s->fetchAll(); }; };
    $s=$pdo->prepare('SELECT account_id, pattern FROM merchant_rules WHERE user_id=?'); $s->execute([$userId]); $rules=$s->fetchAll();
    $s=$pdo->prepare('SELECT account_id, last4 FROM account_cards WHERE user_id=?'); $s->execute([$userId]); $cards=$s->fetchAll();
    $plan=Rules::plan($b['file']??null,$named('accounts'),$named('categories'),$rules,$cards);
    if (empty($b['apply'])) Http::respond($plan);
    if ($plan['error_count']) Http::fail('Fix the problems in the file before importing it.');
    if (($b['fingerprint']??null)!==$plan['fingerprint']) Http::fail('Your rules, cards, accounts or categories changed after this file was checked. Check it again before importing.',409);
    Http::respond(Rules::save($pdo,$userId,$plan));
}
if (preg_match('#^/api/rules/(\d+)(/delete)?$#',$path,$m) && $method==='POST') {
    $rule=ruleList($pdo,$userId,(int)$m[1])[0] ?? Http::fail('Rule not found.',404);
    if (!empty($m[2])) { $pdo->prepare('DELETE FROM merchant_rules WHERE id=? AND user_id=?')->execute([$rule['id'],$userId]); Http::respond(['ok'=>true]); }
    $r=ruleInput($pdo,$userId,Http::body(),(int)$rule['id']);
    $pdo->prepare('UPDATE merchant_rules SET account_id=?, pattern=?, merchant=?, category_id=?, transfer_account_id=? WHERE id=? AND user_id=?')->execute([$r['account_id'],$r['pattern'],$r['merchant'],$r['category_id'],$r['transfer_account_id'],$rule['id'],$userId]);
    Http::respond(ruleList($pdo,$userId,(int)$rule['id'])[0]);
}

// Categories
if ($path === '/api/categories' && $method === 'GET') { $s=$pdo->prepare('SELECT id,name FROM categories WHERE user_id=? ORDER BY name');$s->execute([$userId]);Http::respond($s->fetchAll()); }
if ($path === '/api/categories' && $method === 'POST') { $name=trim(Http::body()['name']??'');if(!$name)Http::fail('Category name is required.');try{$s=$pdo->prepare('INSERT INTO categories (user_id,name) VALUES (?,?)');$s->execute([$userId,$name]);}catch(PDOException){Http::fail('This category already exists.',409);}Http::respond(['id'=>(int)$pdo->lastInsertId(),'name'=>$name],201); }

// Transactions
// Pages of 50, as a bare list. with_total=1 wraps a page with the full match count for the ledger; all=1 returns every match for exports.
if ($path === '/api/transactions' && $method === 'GET') { $where=['t.user_id=?'];$params=[$userId];foreach(['from'=>'t.occurred_on >= ?','to'=>'t.occurred_on <= ?','account_id'=>'(t.from_account_id=? OR t.to_account_id=?)','category_id'=>'t.category_id=?','type'=>'t.type=?'] as $key=>$clause)if(!empty($_GET[$key])){ $where[]=$clause; $params[]=$_GET[$key];if($key==='account_id')$params[]=$_GET[$key]; }$totals=null;if(!empty($_GET['with_total'])){$c=$pdo->prepare("SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN t.type='expense' THEN ".NET_CENTS." ELSE 0 END),0) AS spent_cents, COALESCE(SUM(CASE WHEN t.type='income' THEN ".INCOME_CENTS." ELSE 0 END),0) AS earned_cents, COALESCE(SUM(CASE WHEN t.type='transfer' THEN t.amount_cents ELSE 0 END),0) AS moved_cents FROM transactions t ".ADJUSTMENTS_JOIN." WHERE ".implode(' AND ',$where));$c->execute([$userId,...$params]);$totals=array_map('intval',$c->fetch());}$page=max(1,(int)($_GET['page']??1));$direction=($_GET['sort']??'desc')==='asc'?'ASC':'DESC';$all=!empty($_GET['all']);if(!$all){$params[] = 50; $params[] = ($page-1)*50;}$sql='SELECT t.*, fa.name from_account_name, ta.name to_account_name, c.name category_name, '.ADJUSTMENT_COLUMNS.', ro.merchant refund_of_merchant, ro.occurred_on refund_of_date, COALESCE(pu.purchase_count,0) purchase_count, pu.purchase_id, pu.purchase_store, COALESCE(pu.linked_cents,0) purchase_linked_cents FROM transactions t LEFT JOIN accounts fa ON fa.id=t.from_account_id LEFT JOIN accounts ta ON ta.id=t.to_account_id LEFT JOIN categories c ON c.id=t.category_id '.ADJUSTMENTS_JOIN.' '.PURCHASES_JOIN.' LEFT JOIN transactions ro ON ro.id=t.refund_of_id AND ro.user_id=t.user_id WHERE '.implode(' AND ',$where)." ORDER BY t.occurred_on $direction, t.id $direction".($all?'':' LIMIT ? OFFSET ?');$s=$pdo->prepare($sql);$s->execute([$userId,$userId,...$params]);$rows=$s->fetchAll();Http::respond($totals===null?$rows:['rows'=>$rows,...$totals]); }
if ($path === '/api/transactions' && $method === 'POST') { $d=validateTransaction($pdo,Http::body(),$userId);$s=$pdo->prepare('INSERT INTO transactions (user_id,'.implode(',',array_keys($d)).') VALUES (?'.str_repeat(',?',count($d)).')');$s->execute([$userId,...array_values($d)]);Http::respond(['id'=>(int)$pdo->lastInsertId(),...$d],201); }
// Importing a file takes two requests: the first shows what would change, and the second saves it only if checking again gives the same answer.
if ($path === '/api/transactions/import' && $method === 'POST') {
    // A form on another site can't send this content type, which matters on a route that can change every transaction at once.
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''), 'application/json')) Http::fail('Send the transactions as JSON.', 415);
    $b=Http::body(); $entries=$b['transactions']??null;
    if (!is_array($entries) || !$entries || !array_is_list($entries)) Http::fail('There are no transactions to import.');
    if (count($entries) > TransactionImport::LIMIT) Http::fail('Import at most '.number_format(TransactionImport::LIMIT).' transactions at a time.');
    $s=$pdo->prepare('SELECT t.id,t.type,t.amount_cents,t.original_currency,t.original_amount_cents,t.occurred_on,t.posted_on,t.is_historical,t.from_account_id,t.to_account_id,t.category_id,t.refund_of_id,t.merchant,t.note,t.source,t.external_ref,t.exclude_from_insights,t.spending_scope,fa.name from_account_name,ta.name to_account_name,c.name category_name,(SELECT COALESCE(SUM(pp.amount_cents),0) FROM purchase_payments pp WHERE pp.transaction_id=t.id) AS linked_cents,(SELECT COALESCE(SUM(sh.paid_cents),0) FROM item_shares sh WHERE sh.payback_transaction_id=t.id) AS payback_cents FROM transactions t LEFT JOIN accounts fa ON fa.id=t.from_account_id LEFT JOIN accounts ta ON ta.id=t.to_account_id LEFT JOIN categories c ON c.id=t.category_id WHERE t.user_id=? ORDER BY t.id'); $s->execute([$userId]);
    // The database matches names, so a file finds whichever account or category the database would treat as the same name.
    $named=function(string $table) use ($pdo,$userId){ $s=$pdo->prepare("SELECT id,name FROM $table WHERE user_id=? AND name=?"); return function(string $name) use ($s,$userId){ $s->execute([$userId,$name]); return $s->fetchAll(); }; };
    $plan=TransactionImport::plan($entries,array_column($s->fetchAll(),null,'id'),$named('accounts'),$named('categories'));
    if (empty($b['apply'])) Http::respond($plan);
    if ($plan['error_count']) Http::fail('Fix the problems in the file before importing it.');
    if (($b['fingerprint']??null)!==$plan['fingerprint']) Http::fail('Your transactions changed after this file was checked. Check it again before importing.',409);
    Http::respond(TransactionImport::save($pdo,$userId,$plan));
}
if (preg_match('#^/api/transactions/(\d+)$#',$path,$m) && in_array($method,['PATCH','DELETE'],true)) { $id=(int)$m[1];$s=$pdo->prepare('SELECT * FROM transactions WHERE id=? AND user_id=?');$s->execute([$id,$userId]);$old=$s->fetch();if(!$old)Http::fail('Transaction not found.',404);if($method==='DELETE'){$hashes=filesOf($pdo,$userId,'a.transaction_id=?',[$id]);$pdo->prepare('DELETE FROM transactions WHERE id=? AND user_id=?')->execute([$id,$userId]);forgetFiles($pdo,$userId,$hashes);Http::respond(['ok'=>true]);}$d=validateTransaction($pdo,[...$old,...Http::body()],$userId,$id);$pdo->prepare('UPDATE transactions SET '.implode(',',array_map(fn($c)=>"$c=?",array_keys($d))).' WHERE id=? AND user_id=?')->execute([...array_values($d),$id,$userId]);Http::respond(['id'=>$id,...$d]); }

// Purchases: store orders and receipts, with what was in them and the charges that paid for them.
if ($path === '/api/purchases' && $method === 'GET') Http::respond(purchaseList($pdo,$userId));
// A purchase added by hand. Given the expense that paid for it, it's linked to that expense, which stays as it is.
if ($path === '/api/purchases' && $method === 'POST') {
    $b=Http::body();
    try { $id=PurchaseForm::create($pdo,$userId,PurchaseForm::input($b),PurchaseForm::id($b['transaction_id']??null,'Choose one of your expenses as the charge that paid for it.')); }
    catch (InvalidArgumentException $e) { Http::fail($e->getMessage()); } catch (DomainException $e) { Http::fail($e->getMessage(),$e->getCode()?:409); }
    Http::respond(purchaseForUser($pdo,$id,$userId),201);
}
// A purchase changed by hand. Its items keep who they were for and their photos; an item taken out takes them with it.
if (preg_match('#^/api/purchases/(\d+)$#',$path,$m) && $method==='POST') {
    $old=purchaseForUser($pdo,(int)$m[1],$userId);
    try { $plan=PurchaseForm::plan($pdo,$userId,$old,PurchaseForm::input(Http::body())); } catch (InvalidArgumentException $e) { Http::fail($e->getMessage()); }
    // The files of the items taken out, and of a history entry that goes because the order was refunded in full.
    $gone=$plan['removed_items']; $charge=$plan['history']!==null&&$plan['history']['cents']<=0?[$plan['history']['transaction_id']]:[];
    $where=array_filter([$gone?'a.item_id IN ('.implode(',',array_fill(0,count($gone),'?')).')':null,$charge?'a.transaction_id=?':null]);
    $hashes=$where?filesOf($pdo,$userId,implode(' OR ',$where),[...$gone,...$charge]):[];
    try { PurchaseForm::update($pdo,$userId,$plan); } catch (DomainException $e) { Http::fail($e->getMessage(),$e->getCode()?:409); }
    forgetFiles($pdo,$userId,$hashes);
    Http::respond(purchaseForUser($pdo,$plan['id'],$userId));
}
// Like the transactions import: the first request shows what would be added, the second saves it if checking again gives the same answer.
if ($path === '/api/purchases/import' && $method === 'POST') {
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''), 'application/json')) Http::fail('Send the purchases as JSON.', 415);
    $b=Http::body(); $entries=$b['purchases']??null;
    if (!is_array($entries) || !$entries || !array_is_list($entries)) Http::fail('There are no purchases to import.');
    if (count($entries) > PurchaseImport::LIMIT) Http::fail('Import at most '.number_format(PurchaseImport::LIMIT).' purchases at a time.');
    $s=$pdo->prepare('SELECT p.id,p.store,p.channel,p.order_ref,p.ordered_on,p.total_cents,(SELECT COUNT(*) FROM purchase_payments pp WHERE pp.purchase_id=p.id) AS linked FROM purchases p WHERE p.user_id=? ORDER BY p.id'); $s->execute([$userId]); $purchases=$s->fetchAll();
    $s=$pdo->prepare('SELECT i.id,i.purchase_id,i.position,i.name,i.total_cents,(SELECT COUNT(*) FROM item_shares sh WHERE sh.item_id=i.id) AS shares FROM purchase_items i JOIN purchases p ON p.id=i.purchase_id WHERE p.user_id=? ORDER BY i.purchase_id,i.position'); $s->execute([$userId]); $items=[]; foreach($s->fetchAll() as $i)$items[$i['purchase_id']][]=$i;
    $purchases=array_map(fn($p)=>[...$p,'items'=>$items[$p['id']]??[]],$purchases);
    $s=$pdo->prepare("SELECT t.id,t.amount_cents,t.occurred_on,t.merchant,t.is_historical,fa.name AS account_name,COALESCE((SELECT SUM(pp.amount_cents) FROM purchase_payments pp WHERE pp.transaction_id=t.id),0) AS linked_cents FROM transactions t LEFT JOIN accounts fa ON fa.id=t.from_account_id WHERE t.user_id=? AND t.type='expense' ORDER BY t.id"); $s->execute([$userId]);
    // The database matches names, so a file finds whichever category or person the database would treat as the same name.
    $named=function(string $table) use ($pdo,$userId){ $s=$pdo->prepare("SELECT id,name FROM $table WHERE user_id=? AND name=?"); return function(string $name) use ($s,$userId){ $s->execute([$userId,$name]); return $s->fetchAll(); }; };
    $plan=PurchaseImport::plan($entries,$purchases,array_column($s->fetchAll(),null,'id'),$named('categories'),$named('people'));
    if (empty($b['apply'])) Http::respond($plan);
    if ($plan['error_count']) Http::fail('Fix the problems in the file before importing it.');
    if (($b['fingerprint']??null)!==$plan['fingerprint']) Http::fail('Your purchases or transactions changed after this file was checked. Check it again before importing.',409);
    Http::respond(PurchaseImport::save($pdo,$userId,$plan));
}
// People: who you buy things for. Someone named on a share can be renamed but not deleted.
if ($path === '/api/people' && $method === 'GET') { $s=$pdo->prepare('SELECT pe.id, pe.name, (SELECT COUNT(*) FROM item_shares s WHERE s.person_id=pe.id OR s.paid_by_id=pe.id) AS share_count FROM people pe WHERE pe.user_id=? ORDER BY pe.name'); $s->execute([$userId]); Http::respond($s->fetchAll()); }
if ($path === '/api/people' && $method === 'POST') { $name=personName(Http::body()['name']??null); try { $pdo->prepare('INSERT INTO people (user_id,name) VALUES (?,?)')->execute([$userId,$name]); } catch (PDOException) { Http::fail("$name is already on your list of people.",409); } Http::respond(['id'=>(int)$pdo->lastInsertId(),'name'=>$name,'share_count'=>0],201); }
if (preg_match('#^/api/people/(\d+)(/delete)?$#',$path,$m) && $method==='POST') {
    $person=personForUser($pdo,(int)$m[1],$userId);
    if (!empty($m[2])) { if ((int)$person['share_count']) Http::fail("{$person['name']} is named on purchases, so they can’t be deleted. Rename them instead, or remove them from those purchases first.",409); $pdo->prepare('DELETE FROM people WHERE id=? AND user_id=?')->execute([$person['id'],$userId]); Http::respond(['ok'=>true]); }
    $name=personName(Http::body()['name']??null);
    try { $pdo->prepare('UPDATE people SET name=? WHERE id=? AND user_id=?')->execute([$name,$person['id'],$userId]); } catch (PDOException) { Http::fail("$name is already on your list of people.",409); }
    Http::respond([...$person,'name'=>$name]);
}
// Shares: who an item was bought for, what they owe for it and what they've paid back. Each answer is the whole purchase again.
if (preg_match('#^/api/purchases/(\d+)/items/(\d+)/shares$#',$path,$m) && $method==='POST') {
    $p=purchaseForUser($pdo,(int)$m[1],$userId); $item=current(array_filter($p['items'],fn($i)=>(int)$i['id']===(int)$m[2])) ?: Http::fail('Item not found.',404);
    $d=shareInput($pdo,$userId,$item,Http::body(),null);
    try { $pdo->prepare('INSERT INTO item_shares (item_id,person_id,share_cents,paid_cents,paid_by_id,payback_transaction_id,note) VALUES (?,?,?,?,?,?,?)')->execute([(int)$item['id'],...array_values($d)]); } catch (PDOException) { Http::fail('That person already has a share of this item. Change theirs instead.',409); }
    Http::respond(purchaseForUser($pdo,(int)$p['id'],$userId),201);
}
if (preg_match('#^/api/shares/(\d+)(/delete)?$#',$path,$m) && $method==='POST') {
    $s=$pdo->prepare('SELECT s.id, s.item_id, i.purchase_id FROM item_shares s JOIN purchase_items i ON i.id=s.item_id JOIN purchases p ON p.id=i.purchase_id WHERE s.id=? AND p.user_id=?'); $s->execute([(int)$m[1],$userId]); $share=$s->fetch() ?: Http::fail('Share not found.',404);
    if (!empty($m[2])) { $pdo->prepare('DELETE FROM item_shares WHERE id=?')->execute([$share['id']]); Http::respond(purchaseForUser($pdo,(int)$share['purchase_id'],$userId)); }
    $p=purchaseForUser($pdo,(int)$share['purchase_id'],$userId); $item=current(array_filter($p['items'],fn($i)=>(int)$i['id']===(int)$share['item_id']));
    $d=shareInput($pdo,$userId,$item,Http::body(),(int)$share['id']);
    try { $pdo->prepare('UPDATE item_shares SET person_id=?,share_cents=?,paid_cents=?,paid_by_id=?,payback_transaction_id=?,note=? WHERE id=?')->execute([...array_values($d),(int)$share['id']]); } catch (PDOException) { Http::fail('That person already has a share of this item. Change theirs instead.',409); }
    Http::respond(purchaseForUser($pdo,(int)$share['purchase_id'],$userId));
}
// Deleting a purchase removes its items and links. The transactions that paid for it stay, because that money was still spent.
if (preg_match('#^/api/purchases/(\d+)(/delete)?$#',$path,$m) && ($method==='DELETE' || ($method==='POST' && !empty($m[2])))) {
    $pdo->beginTransaction();
    // The history charge a purchase import added for this order goes with it, unless another purchase or a refund uses it.
    $s=$pdo->prepare("SELECT t.id FROM purchase_payments pp JOIN transactions t ON t.id=pp.transaction_id AND t.user_id=? WHERE pp.purchase_id=? AND t.source IN ('store','receipt') AND t.is_historical=1 AND NOT EXISTS (SELECT 1 FROM purchase_payments o WHERE o.transaction_id=t.id AND o.purchase_id<>pp.purchase_id) AND NOT EXISTS (SELECT 1 FROM transactions r WHERE r.refund_of_id=t.id)"); $s->execute([$userId,(int)$m[1]]); $charges=array_map('intval',$s->fetchAll(PDO::FETCH_COLUMN));
    // Its receipts, its items' photos and the files of the history charge that goes with it.
    $hashes=filesOf($pdo,$userId,'a.purchase_id=? OR a.item_id IN (SELECT id FROM purchase_items WHERE purchase_id=?)'.($charges?' OR a.transaction_id IN ('.implode(',',array_fill(0,count($charges),'?')).')':''),[(int)$m[1],(int)$m[1],...$charges]);
    $s=$pdo->prepare('DELETE FROM purchases WHERE id=? AND user_id=?'); $s->execute([(int)$m[1],$userId]); if(!$s->rowCount()){ $pdo->rollBack(); Http::fail('Purchase not found.',404); }
    if($charges) $pdo->prepare('DELETE FROM transactions WHERE user_id=? AND id IN ('.implode(',',array_fill(0,count($charges),'?')).')')->execute([$userId,...$charges]);
    $pdo->commit(); forgetFiles($pdo,$userId,$hashes); Http::respond(['ok'=>true,'charges_removed'=>count($charges)]);
}
// Linking a charge by hand. Without an amount, the link takes what the purchase still needs, up to what the charge has left.
if (preg_match('#^/api/purchases/(\d+)/payments$#',$path,$m) && $method==='POST') {
    $p=purchaseForUser($pdo,(int)$m[1],$userId); $b=Http::body(); $tid=filter_var($b['transaction_id']??null,FILTER_VALIDATE_INT);
    $s=$pdo->prepare("SELECT t.amount_cents-COALESCE((SELECT SUM(pp.amount_cents) FROM purchase_payments pp WHERE pp.transaction_id=t.id),0) AS left_cents FROM transactions t WHERE t.id=? AND t.user_id=? AND t.type='expense'"); $s->execute([$tid?:0,$userId]); $left=$s->fetchColumn();
    if ($left===false) Http::fail('Choose one of your expenses.',404);
    if (in_array((int)$tid,array_map('intval',array_column($p['payments'],'transaction_id')),true)) Http::fail('That charge is already linked to this purchase.',409);
    $needs=(int)$p['total_cents']-array_sum(array_map('intval',array_column($p['payments'],'amount_cents')));
    if (($b['amount_cents']??null)===null) {
        if ((int)$left<=0) Http::fail('That charge is already linked in full to other purchases.',409);
        if ($needs<=0) Http::fail('This purchase is already paid by the charges linked to it.',409);
        $amount=min((int)$left,$needs);
    } else {
        $amount=filter_var($b['amount_cents'],FILTER_VALIDATE_INT);
        if ($amount===false || $amount<=0) Http::fail('Link a positive amount in whole cents.');
        if ($amount>(int)$left) Http::fail('That charge has only $'.number_format(max(0,(int)$left)/100,2).' left to link.');
    }
    $pdo->prepare('INSERT INTO purchase_payments (purchase_id,transaction_id,amount_cents) VALUES (?,?,?)')->execute([$p['id'],$tid,$amount]);
    Http::respond(purchaseForUser($pdo,(int)$p['id'],$userId),201);
}
if (preg_match('#^/api/purchases/(\d+)/payments/(\d+)(/delete)?$#',$path,$m) && ($method==='DELETE' || ($method==='POST' && !empty($m[3])))) { $p=purchaseForUser($pdo,(int)$m[1],$userId); $s=$pdo->prepare('DELETE FROM purchase_payments WHERE purchase_id=? AND transaction_id=?'); $s->execute([$p['id'],(int)$m[2]]); if(!$s->rowCount())Http::fail('That charge isn’t linked to this purchase.',404); Http::respond(purchaseForUser($pdo,(int)$p['id'],$userId)); }

// Files: receipts, statements and photos kept with a purchase, an item, a transaction or a statement, in a folder outside
// the website. Each upload sends one file, or names by its sha256 one Fluent already keeps, so it isn't sent twice.
if ($path === '/api/attachments' && $method === 'POST') {
    // A form on another site can't add this header, so it can't put files into someone's account.
    if (($_SERVER['HTTP_X_FLUENT_UPLOAD'] ?? '') !== '1') Http::fail('Send files from Fluent itself.', 403);
    // PHP drops a body larger than post_max_size, so say why the file didn't arrive.
    if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) Http::fail('That file is larger than this server accepts. Raise post_max_size in its PHP settings.', 413);
    [$column,$owner]=attachmentOwner($pdo,$userId,$_POST);
    $kind=(string)($_POST['kind']??'')?:Attachments::DEFAULT_KINDS[$column]; if(!in_array($kind,Attachments::KINDS,true)) Http::fail('Choose what kind of file it is: '.implode(', ',Attachments::KINDS).'.');
    $note=trim((string)($_POST['note']??'')); if(mb_strlen($note)>255) Http::fail('The note can be at most 255 characters.');
    $dir=attachmentDir(); $upload=$_FILES['file']??null;
    if ($upload) {
        $error=(int)($upload['error']??UPLOAD_ERR_NO_FILE);
        if ($error===UPLOAD_ERR_INI_SIZE || $error===UPLOAD_ERR_FORM_SIZE) Http::fail('That file is larger than this server accepts ('.ini_get('upload_max_filesize').'). Raise upload_max_filesize in its PHP settings.',413);
        if ($error!==UPLOAD_ERR_OK || !is_uploaded_file((string)$upload['tmp_name'])) Http::fail('The file didn’t arrive. Try again.');
        try { $f=Attachments::store($dir,$userId,(string)$upload['tmp_name']); } catch (InvalidArgumentException $e) { Http::fail($e->getMessage(),415); }
        $name=Attachments::name(($_POST['name']??'')?:($upload['name']??''),$f['mime_type']);
    } else {
        // A file Fluent already keeps for this person, put in one more place.
        $sha=(string)($_POST['sha256']??''); if(!preg_match('/^[0-9a-f]{64}$/',$sha)) Http::fail('Choose a file to attach.');
        $s=$pdo->prepare('SELECT mime_type, size_bytes FROM attachments WHERE user_id=? AND sha256=? LIMIT 1'); $s->execute([$userId,$sha]); $known=$s->fetch();
        if(!$known || !is_file(Attachments::path($dir,$userId,$sha))) Http::fail('Fluent doesn’t have that file yet. Send the file itself.',409);
        $f=['sha256'=>$sha,'mime_type'=>$known['mime_type'],'size_bytes'=>(int)$known['size_bytes']]; $name=Attachments::name($_POST['name']??'',$f['mime_type']);
    }
    $s=$pdo->prepare("SELECT id FROM attachments WHERE user_id=? AND $column=? AND sha256=? LIMIT 1"); $s->execute([$userId,$owner,$f['sha256']]); $same=$s->fetchColumn();
    if ($same===false) {
        try { $pdo->prepare("INSERT INTO attachments (user_id,$column,kind,file_name,mime_type,size_bytes,sha256,note) VALUES (?,?,?,?,?,?,?,?)")->execute([$userId,$owner,$kind,$name,$f['mime_type'],$f['size_bytes'],$f['sha256'],$note===''?null:$note]); }
        catch (Throwable $e) { forgetFiles($pdo,$userId,[$f['sha256']]); throw $e; }
    }
    $s=$pdo->prepare('SELECT '.ATTACHMENT_COLUMNS.' FROM attachments WHERE id=?'); $s->execute([$same===false?(int)$pdo->lastInsertId():(int)$same]);
    Http::respond([...$s->fetch(),'already_attached'=>$same!==false],$same===false?201:200);
}
// Attaching a folder takes two requests, like the imports: the first shows what would happen, and the second adds the
// statements it needs and answers with where each file goes. The browser then sends the files one at a time.
if ($path === '/api/attachments/import' && $method === 'POST') {
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''), 'application/json')) Http::fail('Send the list of files as JSON.', 415);
    $b=Http::body(); $entries=$b['attachments']??null;
    if (!is_array($entries) || !$entries || !array_is_list($entries)) Http::fail('There are no files to attach.');
    if (count($entries) > AttachmentImport::LIMIT) Http::fail('Attach at most '.number_format(AttachmentImport::LIMIT).' files at a time.');
    $s=$pdo->prepare('SELECT id,store,channel,order_ref,ordered_on,total_cents FROM purchases WHERE user_id=? ORDER BY id'); $s->execute([$userId]); $purchases=$s->fetchAll();
    $s=$pdo->prepare('SELECT i.id,i.purchase_id,i.position,i.name,i.product_ref FROM purchase_items i JOIN purchases p ON p.id=i.purchase_id WHERE p.user_id=? ORDER BY i.purchase_id,i.position'); $s->execute([$userId]); $items=[]; foreach($s->fetchAll() as $i)$items[$i['purchase_id']][]=$i;
    $purchases=array_map(fn($p)=>[...$p,'items'=>$items[$p['id']]??[]],$purchases);
    $s=$pdo->prepare('SELECT id,account_id,period_start,period_end,opening_balance_cents,closing_balance_cents FROM statements WHERE user_id=?'); $s->execute([$userId]); $statements=$s->fetchAll();
    // The database matches names, so a file finds whichever account the database would treat as the same name.
    $accounts=function(string $name) use ($pdo,$userId){ $s=$pdo->prepare('SELECT id,name FROM accounts WHERE user_id=? AND name=?'); $s->execute([$userId,$name]); return $s->fetchAll(); };
    $byId=$pdo->prepare('SELECT id,type,amount_cents,occurred_on,merchant FROM transactions WHERE user_id=? AND id=?'); $byDay=$pdo->prepare('SELECT id,type,amount_cents,occurred_on,merchant FROM transactions WHERE user_id=? AND occurred_on=? AND amount_cents=? ORDER BY id');
    $transactions=function(array $q) use ($byId,$byDay,$userId){ if(isset($q['id'])){ $byId->execute([$userId,$q['id']]); return $byId->fetchAll(); } $byDay->execute([$userId,$q['date'],$q['amount_cents']]); return $byDay->fetchAll(); };
    $s=$pdo->prepare('SELECT purchase_id,item_id,transaction_id,statement_id,sha256 FROM attachments WHERE user_id=?'); $s->execute([$userId]); $attached=[];
    foreach($s->fetchAll() as $a) foreach(Attachments::OWNERS as $c) if($a[$c]!==null) $attached[]=['column'=>$c,'id'=>(int)$a[$c],'sha256'=>$a['sha256']];
    $plan=AttachmentImport::plan($entries,$purchases,$statements,$accounts,$transactions,$attached,array_values(array_unique(array_column($attached,'sha256'))));
    if (empty($b['apply'])) Http::respond($plan);
    if ($plan['error_count']) Http::fail('Fix the problems in the file before attaching the folder.');
    if (($b['fingerprint']??null)!==$plan['fingerprint']) Http::fail('Your purchases, statements or files changed after this folder was checked. Check it again before attaching it.',409);
    attachmentDir(); // a files folder that can't be used stops this before any statement is added
    Http::respond(AttachmentImport::save($pdo,$userId,$plan));
}
if (preg_match('#^/api/attachments/(\d+)/file$#',$path,$m) && $method==='GET') {
    $s=$pdo->prepare('SELECT * FROM attachments WHERE id=? AND user_id=?'); $s->execute([(int)$m[1],$userId]); $a=$s->fetch() ?: Http::fail('File not found.',404);
    session_write_close(); // pictures load several at a time, and none of them needs to wait for another
    Attachments::send(attachmentDir(),$a,!empty($_GET['download']),!empty($_GET['preview']));
}
if (preg_match('#^/api/attachments/(\d+)(/delete)?$#',$path,$m) && ($method==='DELETE' || ($method==='POST' && !empty($m[2])))) {
    $s=$pdo->prepare('SELECT sha256 FROM attachments WHERE id=? AND user_id=?'); $s->execute([(int)$m[1],$userId]); $sha=$s->fetchColumn(); if($sha===false) Http::fail('File not found.',404);
    $pdo->prepare('DELETE FROM attachments WHERE id=? AND user_id=?')->execute([(int)$m[1],$userId]); forgetFiles($pdo,$userId,[$sha]); Http::respond(['ok'=>true]);
}
// What a transaction's details show: its own files, the receipts of the purchases it paid for, and the bank statement
// that covers its day. A transaction in an account gets that account's statement. One kept as history only gets every
// statement with a file that covers its day, because its bank isn't known; a PDF that covers two accounts is listed once.
if (preg_match('#^/api/transactions/(\d+)/files$#',$path,$m) && $method==='GET') {
    $s=$pdo->prepare('SELECT id, occurred_on, posted_on, from_account_id, to_account_id FROM transactions WHERE id=? AND user_id=?'); $s->execute([(int)$m[1],$userId]); $t=$s->fetch() ?: Http::fail('Transaction not found.',404);
    $own=attachmentsOf($pdo,$userId,'transaction_id',[$t['id']])[$t['id']]??[];
    $s=$pdo->prepare('SELECT p.id, p.store, p.order_ref, p.ordered_on FROM purchase_payments pp JOIN purchases p ON p.id=pp.purchase_id AND p.user_id=? WHERE pp.transaction_id=? ORDER BY p.ordered_on, p.id'); $s->execute([$userId,$t['id']]); $purchases=$s->fetchAll();
    $files=attachmentsOf($pdo,$userId,'purchase_id',array_column($purchases,'id'));
    $day=$t['posted_on']?:$t['occurred_on']; $accounts=array_values(array_filter([$t['from_account_id'],$t['to_account_id']],fn($id)=>$id!==null));
    $s=$pdo->prepare('SELECT s.id, s.period_start, s.period_end, a.name AS account_name FROM statements s JOIN accounts a ON a.id=s.account_id AND a.user_id=s.user_id WHERE s.user_id=? AND s.period_end>=? AND (s.period_start IS NULL OR s.period_start<=?) AND s.period_end=(SELECT MIN(o.period_end) FROM statements o WHERE o.account_id=s.account_id AND o.period_end>=?) AND EXISTS (SELECT 1 FROM attachments x WHERE x.statement_id=s.id)'.($accounts?' AND s.account_id IN ('.implode(',',array_fill(0,count($accounts),'?')).')':'').' ORDER BY a.name');
    $s->execute([$userId,$day,$day,$day,...$accounts]); $statements=$s->fetchAll(); $pdfs=attachmentsOf($pdo,$userId,'statement_id',array_column($statements,'id'));
    $covering=[];
    foreach ($statements as $st) foreach ($pdfs[$st['id']]??[] as $f) {
        if (isset($covering[$f['sha256']])) { $covering[$f['sha256']]['accounts'][]=$st['account_name']; continue; }
        $covering[$f['sha256']]=['file'=>$f,'accounts'=>[$st['account_name']],'period_start'=>$st['period_start'],'period_end'=>$st['period_end']];
    }
    Http::respond(['files'=>$own,'purchases'=>array_map(fn($p)=>[...$p,'files'=>$files[$p['id']]??[]],$purchases),'statements'=>array_values($covering)]);
}

// Reporting: transfers never enter spending figures, and expenses hidden from insights are skipped unless include_hidden is set.
// Spending is day-to-day unless scope=one_off asks for one-off purchases, and every purchase counts net of its refunds.
$scope=($_GET['scope']??'')==='one_off'?'one_off':'day_to_day';
if ($path === '/api/insights/summary' && $method === 'GET') { $expr=insightGroup($_GET['group_by']??'month');$where=['t.user_id=?','t.type=\'expense\'','t.spending_scope=?'];$params=[$userId,$userId,$scope];if(empty($_GET['include_hidden']))$where[]='t.exclude_from_insights=0';[$dw,$dp]=dateFilters('t.occurred_on');$where=[...$where,...$dw];$params=[...$params,...$dp];$sql="SELECT $expr AS label, SUM(".NET_CENTS.") AS total_cents FROM transactions t LEFT JOIN categories c ON c.id=t.category_id ".ADJUSTMENTS_JOIN." WHERE ".implode(' AND ',$where)." GROUP BY $expr HAVING total_cents<>0 ORDER BY label";$s=$pdo->prepare($sql);$s->execute($params);Http::respond($s->fetchAll()); }
// The transactions behind one chart bar (hidden ones included, so they can be switched back on), or every hidden transaction.
// Bars are expenses only, unless flow is set for the income-vs-expenses chart.
if ($path === '/api/insights/transactions' && $method === 'GET') { $where=['t.user_id=?',!empty($_GET['hidden'])?"t.type IN ('income','expense')":(!empty($_GET['flow'])?"((t.type='expense' AND t.spending_scope=?) OR (t.type='income' AND t.refund_of_id IS NULL AND t.amount_cents>COALESCE(pk.payback_cents,0)))":"t.type='expense' AND t.spending_scope=?")];$params=[$userId,$userId];if(empty($_GET['hidden']))$params[]=$scope;if(!empty($_GET['hidden']))$where[]='t.exclude_from_insights=1';else{$label=$_GET['label']??'';if($label==='')Http::fail('Choose a month or category to review.');$group=$_GET['group_by']??'month';if($group==='month'||$group==='day'){array_push($where,'t.occurred_on >= ?','t.occurred_on < ?');array_push($params,...insightDates($group,$label));}else{$where[]=insightGroup($group).' = ?';$params[]=$label;}}$sql='SELECT t.*, fa.name from_account_name, ta.name to_account_name, c.name category_name, '.ADJUSTMENT_COLUMNS.' FROM transactions t LEFT JOIN accounts fa ON fa.id=t.from_account_id LEFT JOIN accounts ta ON ta.id=t.to_account_id LEFT JOIN categories c ON c.id=t.category_id '.ADJUSTMENTS_JOIN.' WHERE '.implode(' AND ',$where).' ORDER BY '.NET_CENTS.' DESC, t.occurred_on DESC, t.id DESC';$s=$pdo->prepare($sql);$s->execute($params);Http::respond($s->fetchAll()); }
// One-off purchases, newest first: shown on their own instead of inside day-to-day spending.
if ($path === '/api/insights/one-offs' && $method === 'GET') { [$dw,$dp]=dateFilters('t.occurred_on');$s=$pdo->prepare('SELECT t.*, fa.name from_account_name, c.name category_name, '.ADJUSTMENT_COLUMNS.' FROM transactions t LEFT JOIN accounts fa ON fa.id=t.from_account_id LEFT JOIN categories c ON c.id=t.category_id '.ADJUSTMENTS_JOIN.' WHERE '.implode(' AND ',['t.user_id=?',"t.type='expense'","t.spending_scope='one_off'",'t.exclude_from_insights=0',...$dw]).' ORDER BY t.occurred_on DESC, t.id DESC');$s->execute([$userId,$userId,...$dp]);Http::respond($s->fetchAll()); }
if ($path === '/api/insights/cashflow' && $method === 'GET') { [$dw,$dp]=dateFilters('t.occurred_on');$month=insightGroup('month');$net=NET_CENTS;$s=$pdo->prepare("SELECT $month AS month, SUM(CASE WHEN t.type='income' THEN ".INCOME_CENTS." ELSE 0 END) AS income_cents, SUM(CASE WHEN t.type='expense' AND t.spending_scope='day_to_day' THEN $net ELSE 0 END) AS expense_cents, SUM(CASE WHEN t.type='expense' AND t.spending_scope='one_off' THEN $net ELSE 0 END) AS one_off_cents, SUM(CASE WHEN t.type='expense' AND t.spending_scope='day_to_day' THEN COALESCE(pb.paid_back_cents,0) ELSE 0 END) AS paid_back_cents FROM transactions t ".ADJUSTMENTS_JOIN." WHERE ".implode(' AND ',['t.user_id=?',"t.type IN ('income','expense')",'t.exclude_from_insights=0',...$dw])." GROUP BY $month ORDER BY month");$s->execute([$userId,$userId,...$dp]);Http::respond($s->fetchAll()); }
if ($path === '/api/insights/category-trends' && $method === 'GET') { [$dw,$dp]=dateFilters('t.occurred_on');$month=insightGroup('month');$category=insightGroup('category');$s=$pdo->prepare("SELECT $month AS month, $category AS category, SUM(".NET_CENTS.") AS total_cents FROM transactions t LEFT JOIN categories c ON c.id=t.category_id ".ADJUSTMENTS_JOIN." WHERE ".implode(' AND ',['t.user_id=?',"t.type='expense'","t.spending_scope='day_to_day'",'t.exclude_from_insights=0',...$dw])." GROUP BY $month, $category HAVING total_cents<>0 ORDER BY month");$s->execute([$userId,$userId,...$dp]);Http::respond($s->fetchAll()); }
// Net worth and card use follow real balances, so transactions hidden from insights still count here.
if ($path === '/api/insights/net-worth' && $method === 'GET') { $s=$pdo->prepare('SELECT COALESCE(SUM(opening_balance_cents),0) FROM accounts WHERE user_id=?');$s->execute([$userId]);$opening=(int)$s->fetchColumn();$month=insightGroup('month');$s=$pdo->prepare("SELECT $month AS month, SUM(CASE WHEN t.to_account_id IS NOT NULL THEN t.amount_cents ELSE 0 END) - SUM(CASE WHEN t.from_account_id IS NOT NULL THEN t.amount_cents ELSE 0 END) AS net_cents FROM transactions t WHERE t.user_id=? GROUP BY $month ORDER BY month");$s->execute([$userId]);Http::respond(['opening_cents'=>$opening,'months'=>$s->fetchAll()]); }
// A statement's balance is everything owed on its closing day; payments made after it count toward what remains due.
if ($path === '/api/insights/cards' && $method === 'GET') { $today=DateTimeImmutable::createFromFormat('!Y-m-d',$_GET['as_of']??'')?:new DateTimeImmutable('today');$cards=[];foreach(accountList($pdo,$userId) as $a){if($a['type']!=='credit'||(int)$a['is_archived'])continue;$sd=(int)$a['statement_day'];$dd=(int)$a['due_day'];$last=BillingCycle::latestClosedCycle($sd,$dd,$today);$q=$pdo->prepare('SELECT COALESCE(SUM(CASE WHEN occurred_on <= ? THEN (CASE WHEN to_account_id=? THEN amount_cents ELSE -amount_cents END) ELSE 0 END),0) AS flow_at_close, COALESCE(SUM(CASE WHEN occurred_on > ? AND occurred_on <= ? AND to_account_id=? THEN amount_cents ELSE 0 END),0) AS paid_since FROM transactions WHERE user_id=? AND (from_account_id=? OR to_account_id=?)');$q->execute([$last['end'],$a['id'],$last['end'],$today->format('Y-m-d'),$a['id'],$userId,$a['id'],$a['id']]);$r=$q->fetch();$owed=max(0,-((int)$a['opening_balance_cents']+(int)$r['flow_at_close']));$cards[]=['id'=>(int)$a['id'],'name'=>$a['name'],'balance_cents'=>(int)$a['balance_cents'],'credit_limit_cents'=>(int)$a['credit_limit_cents'],'last_statement'=>[...$last,'owed_cents'=>$owed,'remaining_cents'=>max(0,$owed-(int)$r['paid_since'])],'current_cycle'=>BillingCycle::currentCycle($sd,$dd,$today)];}Http::respond($cards); }
Http::fail('Route not found.',404);
