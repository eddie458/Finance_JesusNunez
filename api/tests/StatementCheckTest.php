<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/Rules.php';
require dirname(__DIR__) . '/src/StatementCheck.php';

function ok(bool $passed, string $name, mixed $detail = null): void { if (!$passed) throw new RuntimeException("$name failed: " . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); echo "✓ $name\n"; }

// A ledger in a database, so a check can be saved and then run again on what it saved.
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE transactions (id INTEGER PRIMARY KEY, user_id INTEGER DEFAULT 7, type TEXT, amount_cents INTEGER, occurred_on TEXT, posted_on TEXT, is_historical INTEGER DEFAULT 0, from_account_id INTEGER, to_account_id INTEGER, category_id INTEGER, merchant TEXT, note TEXT, source TEXT DEFAULT 'manual', external_ref TEXT)");
$db->exec('CREATE TABLE statements (id INTEGER PRIMARY KEY, user_id INTEGER, account_id INTEGER, period_start TEXT, period_end TEXT, opening_balance_cents INTEGER, closing_balance_cents INTEGER, note TEXT)');
$add = $db->prepare('INSERT INTO transactions (id,type,amount_cents,occurred_on,posted_on,is_historical,from_account_id,to_account_id,merchant,note,source,external_ref) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
$tx = function (int $id, string $type, int $cents, string $day, ?int $from, ?int $to, string $merchant, array $more = []) use ($add) {
    $add->execute([$id, $type, $cents, $day, $more['posted_on'] ?? null, (int)($more['history'] ?? false), $from, $to, $merchant, $more['note'] ?? null, $more['source'] ?? 'manual', $more['ref'] ?? null]);
};
$tx(113, 'expense', 1000, '2026-09-01', 1, null, 'Coffee');                 // Santander's first transaction in Fluent
$tx(101, 'expense', 8500, '2026-10-02', 1, null, 'Starbucks');
$tx(102, 'expense', 4500, '2026-10-05', 1, null, 'Oxxo', ['posted_on' => '2026-10-06']);
$tx(103, 'expense', 4500, '2026-10-09', 1, null, 'Oxxo');
$tx(104, 'income', 2500000, '2026-10-15', null, 1, 'Nómina');
$tx(105, 'transfer', 100000, '2026-10-20', 1, 2, 'To NU');
$tx(106, 'expense', 129900, '2026-10-12', null, null, 'Amazon: Headphones', ['history' => true, 'source' => 'store']);
$tx(100, 'expense', 129900, '2026-10-12', null, null, 'Amazon: Headphones', ['history' => true, 'note' => 'NU statement, posted 12 Oct 2026: AMAZON']);
$tx(108, 'expense', 3000, '2026-10-25', 1, null, 'Tacos');
$tx(109, 'expense', 2000, '2026-10-25', 1, null, 'Refresco');
$tx(110, 'expense', 11600, '2026-10-31', 1, null, 'Comisión Santander');
$tx(111, 'expense', 99900, '2026-10-28', 1, null, 'Gym');
$tx(112, 'transfer', 5000, '2026-10-29', null, 1, 'Balance adjustment');
$tx(201, 'expense', 12000, '2026-10-07', 2, null, 'Uber');
$tx(401, 'income', 1000, '2026-10-30', null, 4, 'Interest');               // NU Cajitas starts on 30 Oct
$db->exec("INSERT INTO statements (user_id,account_id,period_start,period_end,opening_balance_cents,closing_balance_cents) VALUES (7,1,'2026-10-01','2026-10-31',99000,2308100)");

$accountRows = [1 => ['id' => 1, 'name' => 'Santander Debit', 'type' => 'debit', 'opening' => 100000], 2 => ['id' => 2, 'name' => 'NU Debit', 'type' => 'debit', 'opening' => 50000],
    3 => ['id' => 3, 'name' => 'Cash', 'type' => 'cash', 'opening' => 0], 4 => ['id' => 4, 'name' => 'NU Cajitas', 'type' => 'savings', 'opening' => 0],
    5 => ['id' => 5, 'name' => 'Banregio Debit', 'type' => 'debit', 'opening' => 0]];
$first = fn(int $id) => $db->query("SELECT MIN(COALESCE(posted_on,occurred_on)) FROM transactions WHERE from_account_id=$id OR to_account_id=$id")->fetchColumn() ?: null;
// The database compares names without regard to case, so the stand-in does too.
$accounts = fn(string $name) => array_values(array_map(fn($a) => [...$a, 'first_activity_on' => $first($a['id'])], array_filter($accountRows, fn($a) => mb_strtolower($a['name']) === mb_strtolower($name))));
$ledger = function (int $account, string $from, string $to) use ($db) {
    $s = $db->prepare("SELECT * FROM transactions WHERE (from_account_id=? OR to_account_id=? OR (is_historical=1 AND from_account_id IS NULL AND to_account_id IS NULL AND type IN ('expense','income'))) AND (occurred_on BETWEEN ? AND ? OR posted_on BETWEEN ? AND ?) ORDER BY id");
    $s->execute([$account, $account, $from, $to, $from, $to]); return $s->fetchAll();
};
$balanceAt = function (int $account, string $day) use ($db, $accountRows) {
    $s = $db->prepare('SELECT COALESCE(SUM(CASE WHEN to_account_id=? THEN amount_cents ELSE -amount_cents END),0) FROM transactions WHERE (from_account_id=? OR to_account_id=?) AND COALESCE(posted_on,occurred_on)<=?');
    $s->execute([$account, $account, $account, $day]); return $accountRows[$account]['opening'] + (int)$s->fetchColumn();
};
// An account's balance adjustments, as the app finds them: one-sided transfers that a statement didn't add.
$adjustments = function (int $account) use ($db, $accountRows) {
    $s = $db->prepare("SELECT id, COALESCE(posted_on,occurred_on) AS day, CASE WHEN to_account_id IS NULL THEN -amount_cents ELSE amount_cents END AS cents, ? AS account FROM transactions WHERE type='transfer' AND (from_account_id IS NULL) <> (to_account_id IS NULL) AND COALESCE(from_account_id,to_account_id)=? AND COALESCE(source,'')<>'statement' ORDER BY day, id");
    $s->bindValue(1, $accountRows[$account]['name']); $s->bindValue(2, $account, PDO::PARAM_INT); $s->execute(); return $s->fetchAll();
};
$rule = fn(int $id, ?int $account, string $pattern, array $more) => ['id' => $id, 'account_id' => $account, 'pattern' => $pattern, 'merchant' => null, 'category_id' => null, 'category' => null, 'transfer_account_id' => null, 'transfer_account' => null, 'transfer_first_activity_on' => null, ...$more];
$rules = [
    $rule(1, null, 'OXXO', ['merchant' => 'Oxxo', 'category_id' => 10, 'category' => 'Food & Groceries']),
    $rule(2, null, 'oxxo gas', ['merchant' => 'Oxxo Gas', 'category_id' => 11, 'category' => 'Car & Transportation']),
    $rule(3, 1, 'CAJITA', ['merchant' => 'To Cajita', 'transfer_account_id' => 4, 'transfer_account' => 'NU Cajitas', 'transfer_first_activity_on' => '2026-10-30']),
    $rule(4, 2, 'ENVIO A SANTANDER', ['merchant' => 'To Santander', 'transfer_account_id' => 1, 'transfer_account' => 'Santander Debit', 'transfer_first_activity_on' => '2026-09-01']),
    $rule(5, null, 'steam', ['category_id' => 12, 'category' => 'Entertainment']),
    $rule(6, null, 'cajita', ['merchant' => 'Cajita', 'category_id' => 13, 'category' => 'Savings']),
    $rule(7, null, 'ABONO SPEI', ['merchant' => 'From NU', 'transfer_account_id' => 1, 'transfer_account' => 'Santander Debit']),
];
$line = fn(string $date, mixed $amount, string $description, array $more = []) => ['date' => $date, 'purchase_date' => null, 'description' => $description, 'amount' => $amount, ...$more];
$santander = ['account' => 'Santander Debit', 'bank' => 'Santander', 'file' => 'Santander 2026-10.pdf', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'opening' => 990.00, 'closing' => 23081.00, 'lines' => [
    $line('2026-10-03', -85.00, 'CONSUMO STARBUCKS', ['purchase_date' => '2026-10-02']),
    $line('2026-10-04', -150, 'CONSUMO OXXO GAS CENTRO'),
    $line('2026-10-06', -45, 'CONSUMO OXXO'),
    $line('2026-10-08', -45, 'CONSUMO OXXO'),
    $line('2026-10-11', -250, 'SPEI ENVIADO A CAJITA'),
    $line('2026-10-13', -1299, 'CONSUMO AMAZON MX'),
    $line('2026-10-15', 25000, 'NOMINA'),
    $line('2026-10-18', 300, 'ABONO SPEI DE NU'),
    $line('2026-10-21', -1000, 'SPEI ENVIADO NU'),
    $line('2026-10-22', -70, '0012345 PAGO SERVICIO XYZ · DETALLE'),
    $line('2026-10-23', -99, 'STEAM PURCHASE', ['merchant' => 'Steam']),
    $line('2026-10-26', -50, 'TAQUERIA'),
    $line('2026-10-31', -100, 'COMISION'),
    $line('2026-10-31', -16, 'IVA COMISION'),
]];
$nu = ['account' => 'nu debit', 'bank' => 'NU', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'opening' => '500.00', 'closing' => 1080, 'lines' => [
    $line('2026-10-07', -120, 'UBER', ['balance' => 380]),
    $line('2026-10-18', -300, 'ENVIO A SANTANDER', ['balance' => 80]),
    $line('2026-10-20', 1000, 'RECIBISTE DE SANTANDER', ['balance' => 1080]),
]];
$kept = fn() => $db->query('SELECT * FROM statements')->fetchAll();
// Every file goes through JSON the way an upload arrives.
$check = fn(array $statements, array $unmatch = [], ?array $withRules = null, ?callable $adjust = null) => StatementCheck::plan(json_decode(json_encode($statements), true), $accounts, $ledger, $balanceAt, $kept(), $withRules ?? $rules, $unmatch, $adjust);
$lines = fn(array $statement) => array_column($statement['lines'], null, 'line');
$statuses = fn(array $statement) => array_map(fn($l) => $l['status'] . ($l['matches'] ? ' ' . implode('+', array_column($l['matches'], 'id')) : ''), $lines($statement));

$p = $check([$santander, $nu]);
[$s, $n] = $p['statements'];
ok(!$p['errors'] && $statuses($s) === [1 => 'matched 101', 2 => 'new', 3 => 'matched 102', 4 => 'matched 103', 5 => 'new', 6 => 'matched 106', 7 => 'matched 104', 8 => 'paired', 9 => 'matched 105', 10 => 'new', 11 => 'new', 12 => 'matched 108+109', 13 => 'matched 110', 14 => 'matched 110'], 'each line finds its transaction, or is added', $statuses($s));
ok($statuses($n) === [1 => 'matched 201', 2 => 'new', 3 => 'matched 105'], 'a transfer matches on both accounts’ statements', $statuses($n));
$sl = $lines($s);
ok($sl[1]['matches'][0]['id'] === 101 && $sl[3]['matches'][0]['id'] === 102 && $sl[4]['matches'][0]['id'] === 103, 'a charge the bank already posted matches only a line from that day, and a purchase date counts', $sl);
ok($sl[6]['matches'][0]['history'] === true && $sl[6]['matches'][0]['id'] === 106, 'a charge kept as history only matches, but not one another bank’s statement showed', $sl[6]);
ok($sl[13]['part_of'] === [14] && $sl[14]['part_of'] === [13], 'a fee and its tax match the one transaction they add up to', [$sl[13], $sl[14]]);

$a = fn(int $n) => $sl[$n]['addition'];
ok($a(2)['type'] === 'expense' && $a(2)['category_id'] === 11 && $a(2)['merchant'] === 'Oxxo Gas' && $a(2)['rule']['id'] === 2, 'the longest text that matches names a new line', $a(2));
ok($a(5)['type'] === 'transfer' && $a(5)['from_account_id'] === 1 && $a(5)['to_account'] === 'NU Cajitas' && $a(5)['category_id'] === null && $a(5)['rule']['id'] === 3 && $a(5)['merchant'] === 'To Cajita', 'a rule for the account comes before one for every account, and can make a transfer', $a(5));
ok($a(5)['to_account_id'] === null && $a(5)['outside'] && !$a(2)['outside'], 'a transfer to an account before Fluent’s first transaction there stays in this account alone', $a(5));
ok($a(10)['type'] === 'expense' && $a(10)['merchant'] === 'PAGO SERVICIO XYZ · DETALLE' && $a(10)['rule'] === null && $a(10)['category_id'] === null, 'a line no rule names keeps its text, without its reference number', $a(10));
ok($a(11)['merchant'] === 'Steam' && $a(11)['category'] === 'Entertainment' && $a(11)['occurred_on'] === '2026-10-23' && $a(11)['posted_on'] === '2026-10-23', 'the statement’s name for the shop is used when the rule gives none', $a(11));
ok($a(11)['note'] === 'Santander statement, posted 23 Oct 2026: STEAM PURCHASE', 'a new transaction notes the statement line it came from', $a(11)['note']);
$nl = $lines($n);
ok($nl[2]['addition']['type'] === 'transfer' && $nl[2]['addition']['from_account_id'] === 2 && $nl[2]['addition']['to_account_id'] === 1 && $nl[2]['addition']['paired'] === ['entry' => 1, 'line' => 8]
    && $sl[8]['paired_with'] === ['entry' => 2, 'line' => 2, 'ref' => $nl[2]['ref']] && $sl[8]['addition'] === null, 'a move between two accounts checked together becomes one transfer, even when a rule for every account would point back at itself', [$nl[2], $sl[8]]);

ok($s['balance'] === ['closing_cents' => 2308100, 'fluent_now_cents' => 2370000, 'fluent_after_cents' => 2213200, 'difference_cents' => 94900], 'the balance after importing counts the new lines and the history charge that joins the account', $s['balance']);
ok($n['balance']['fluent_after_cents'] === 108000 && $n['balance']['difference_cents'] === 0, 'a statement whose lines all reach Fluent ends where the bank does', $n['balance']);
ok(array_map(fn($t) => [$t['id'], $t['amount_cents'], $t['adjustment']], $s['only_in_fluent']) === [[111, -99900, false], [112, 5000, true]], 'what Fluent has that the statement doesn’t is listed, and explains the difference', $s['only_in_fluent']);
ok($s['statement'] === 'same' && $n['statement'] === 'add', 'a statement Fluent keeps already is left alone, and a new one is added', [$s['statement'], $n['statement']]);
ok($s['warnings'] === ['Line 5 moves money to NU Cajitas on 11 Oct 2026, before Fluent’s first transaction in NU Cajitas. It goes in Santander Debit alone, so NU Cajitas’s balances stay as they are.'] && !$n['warnings'], 'a move into an account before Fluent tracked it is pointed out', $s['warnings']);
ok($p['totals'] === ['statements' => 2, 'lines' => 17, 'before' => 0, 'checked' => 0, 'matched' => 11, 'new' => 5, 'paired' => 1, 'only_in_fluent' => 2, 'history_joined' => 1, 'statements_to_add' => 1, 'warnings' => 1], 'the totals add up', $p['totals']);
ok($check([$santander, $nu])['fingerprint'] === $p['fingerprint'], 'checking the same files again gives the same answer');

$u = $check([$santander, $nu], [$sl[1]['ref']]);
$ul = $lines($u['statements'][0]);
ok($ul[1]['status'] === 'new' && $ul[1]['unmatched'] && $u['statements'][0]['only_in_fluent'][0]['id'] === 101 && $u['statements'][0]['balance']['fluent_after_cents'] === 2213200 - 8500 && $u['fingerprint'] !== $p['fingerprint'], 'a line the person says isn’t that transaction is added instead', $ul[1]);

// Saving, then checking the same statements again.
$done = StatementCheck::save($db, 7, $p, [$sl[10]['ref'], 'stmt:9:not-a-line']);
ok($done === ['matched' => 11, 'history_joined' => 1, 'added' => 4, 'left_out' => 1, 'statements_added' => 1, 'adjustments_changed' => 0, 'adjustments_removed' => 0], 'saving matches, adds and leaves out what the plan says', $done);
$row = fn(int $id) => $db->query("SELECT * FROM transactions WHERE id=$id")->fetch();
ok($row(101)['posted_on'] === '2026-10-03' && $row(101)['external_ref'] === $sl[1]['ref'] && $row(102)['posted_on'] === '2026-10-06' && $row(102)['external_ref'] === $sl[3]['ref'], 'a matched transaction gets the day the bank posted it and the line’s ref', [$row(101), $row(102)]);
ok((int)$row(106)['is_historical'] === 0 && (int)$row(106)['from_account_id'] === 1 && $row(106)['to_account_id'] === null && $row(106)['posted_on'] === '2026-10-13' && (int)$row(100)['is_historical'] === 1 && $row(100)['posted_on'] === null, 'a history charge the statement shows joins its account, and the other stays as it was', [$row(106), $row(100)]);
ok($row(110)['external_ref'] === $sl[13]['ref'] && $row(108)['external_ref'] === $sl[12]['ref'] && $row(109)['posted_on'] === '2026-10-26' && $row(105)['posted_on'] === '2026-10-21', 'transactions matched in parts or groups are marked too', [$row(110), $row(108), $row(105)]);
$new = $db->query("SELECT type, amount_cents, occurred_on, posted_on, from_account_id, to_account_id, category_id, merchant, source FROM transactions WHERE source='statement' ORDER BY id")->fetchAll();
ok(count($new) === 4 && $new[0] === ['type' => 'expense', 'amount_cents' => 15000, 'occurred_on' => '2026-10-04', 'posted_on' => '2026-10-04', 'from_account_id' => 1, 'to_account_id' => null, 'category_id' => 11, 'merchant' => 'Oxxo Gas', 'source' => 'statement']
    && $new[3]['type'] === 'transfer' && $new[3]['from_account_id'] === 2 && $new[3]['to_account_id'] === 1, 'new lines are added as statement transactions, the pair as one transfer', $new);
ok($new[1]['type'] === 'transfer' && $new[1]['from_account_id'] === 1 && $new[1]['to_account_id'] === null && $first(4) === '2026-10-30', 'the move to an account Fluent didn’t track yet leaves that account’s history as it was', [$new[1], $first(4)]);
ok($db->query('SELECT account_id, closing_balance_cents, note FROM statements ORDER BY id')->fetchAll() === [['account_id' => 1, 'closing_balance_cents' => 2308100, 'note' => null], ['account_id' => 2, 'closing_balance_cents' => 108000, 'note' => null]], 'the statement Fluent lacked is kept', $kept());

$again = $check([$santander, $nu]);
[$s2, $n2] = $again['statements'];
ok(array_count_values(array_column($s2['lines'], 'status')) === ['checked' => 13, 'new' => 1] && $lines($s2)[10]['status'] === 'new' && array_column($n2['lines'], 'status') === ['checked', 'checked', 'checked'], 'checking again finds everything already checked, except the line left out', $statuses($s2));
ok($s2['balance']['fluent_now_cents'] === 2213200 + 7000 && $s2['balance']['fluent_after_cents'] === 2213200 && $s2['balance']['difference_cents'] === 94900 && $n2['balance']['difference_cents'] === 0 && $n2['statement'] === 'same', 'Fluent’s balance now is what the first check said, apart from the line left out', [$s2['balance'], $n2['balance']]);
$done = StatementCheck::save($db, 7, $again);
ok($done['added'] === 1 && $done['matched'] === 0 && $done['statements_added'] === 0 && $check([$santander, $nu])['totals']['checked'] === 17, 'saving that check adds only the line left out before', $done);

// A balance adjustment keeps the balance it set. Banregio's opening of $40.00 isn't in Fluent: on 10 Nov the person set
// the balance Fluent showed to the bank's ($190.00), and on 20 Nov again ($182.00).
$tx(501, 'expense', 1000, '2026-11-03', 5, null, 'Gas');
$tx(502, 'transfer', 20000, '2026-11-10', null, 5, 'Balance adjustment');
$tx(503, 'expense', 500, '2026-11-12', 5, null, 'Coffee');
$tx(504, 'transfer', 300, '2026-11-20', 5, null, 'Balance adjustment');
$banregio = ['account' => 'Banregio Debit', 'bank' => 'Banregio', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'opening' => 40, 'closing' => 181, 'lines' => [
    $line('2026-11-03', -10, 'GAS'), $line('2026-11-05', -40, 'CONSUMO OXXO'), $line('2026-11-10', 200, 'DEPOSITO'),
    $line('2026-11-12', -5, 'COFFEE'), $line('2026-11-15', -3, 'COMISION'), $line('2026-11-25', -1, 'CONSUMO OXXO')]];
$r = $check([$banregio], [], null, $adjustments); $rs = $r['statements'][0]; $rl = $lines($rs);
ok($statuses($rs) === [1 => 'matched 501', 2 => 'new', 3 => 'new', 4 => 'matched 503', 5 => 'new', 6 => 'new'], 'a balance adjustment matches no line, even one of its amount and day', $statuses($rs));
ok($r['adjustments'] === [
    ['id' => 502, 'account_id' => 5, 'account' => 'Banregio Debit', 'day' => '2026-11-10', 'cents' => 20000, 'change_cents' => -16000, 'cents_after' => 4000],
    ['id' => 504, 'account_id' => 5, 'account' => 'Banregio Debit', 'day' => '2026-11-20', 'cents' => -300, 'change_cents' => 300, 'cents_after' => 0]], 'lines on or before an adjustment’s day change it instead of the balances after it', $r['adjustments']);
ok($rl[2]['absorbed'] === [['account_id' => 5, 'adjustment_id' => 502, 'day' => '2026-11-10', 'cents' => -4000]] && $rl[3]['absorbed'][0]['adjustment_id'] === 502 && $rl[5]['absorbed'][0]['adjustment_id'] === 504 && $rl[6]['absorbed'] === [], 'each line says which adjustment takes it in', $rl);
ok($rs['balance'] === ['closing_cents' => 18100, 'fluent_now_cents' => 18200, 'fluent_after_cents' => 18100, 'difference_cents' => 0] && $rs['only_in_fluent'] === [], 'only lines after the last adjustment change the balance', $rs['balance']);
$done = StatementCheck::save($db, 7, $r, [$rl[5]['ref']]);
ok($done['added'] === 3 && $done['left_out'] === 1 && $done['adjustments_changed'] === 1 && $done['adjustments_removed'] === 0 && (int)$row(502)['amount_cents'] === 4000 && (int)$row(502)['to_account_id'] === 5 && (int)$row(504)['amount_cents'] === 300, 'saving changes the adjustment, and a line left out gives its part back', [$done, $row(502), $row(504)]);
ok($balanceAt(5, '2026-11-10') === 19000 && $balanceAt(5, '2026-11-20') === 18200 && $balanceAt(5, '2026-11-30') === 18100, 'the balances the person set stay set', [$balanceAt(5, '2026-11-10'), $balanceAt(5, '2026-11-20')]);
$r2 = $check([$banregio], [], null, $adjustments);
ok(array_column($r2['adjustments'], 'cents_after', 'id') === [504 => 0] && $r2['statements'][0]['counts']['new'] === 1, 'checking again offers the line left out, which explains the last adjustment', $r2['adjustments']);
$done = StatementCheck::save($db, 7, $r2);
ok($done['adjustments_removed'] === 1 && $row(504) === false && $balanceAt(5, '2026-11-30') === 18100, 'an adjustment the lines explain fully goes', $done);
$tx(590, 'transfer', 100, '2026-11-26', null, 5, 'Balance adjustment');
$r3 = $check([$banregio], [], null, $adjustments);
ok($r3['adjustments'] === [] && $r3['statements'][0]['counts']['checked'] === 6 && $r3['statements'][0]['balance']['difference_cents'] === -100, 'an adjustment after every line stays as it is', $r3);

// A new line a few days and a few cents from something only Fluent has is pointed out, not matched.
$tx(592, 'expense', 50000, '2026-12-03', 5, null, 'Rent');
$tx(593, 'expense', 5000, '2026-12-20', 5, null, 'Gift');
$december = ['account' => 'Banregio Debit', 'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'closing' => 0, 'lines' => [
    $line('2026-12-04', -500.20, 'RENTA'), $line('2026-12-10', -30, 'CONSUMO OXXO'), $line('2026-12-21', -52, 'REGALO')]];
$dl = $lines($check([$december], [], null, $adjustments)['statements'][0]);
ok($dl[1]['status'] === 'new' && $dl[1]['near'] === ['id' => 592, 'merchant' => 'Rent', 'amount_cents' => -50000, 'occurred_on' => '2026-12-03'] && $dl[2]['near'] === null && $dl[3]['near'] === null, 'a line a few cents from a transaction only Fluent has points to it', $dl);

// A month before Fluent's first transaction in the account is history: none of its lines are added.
$august = ['account' => 'Santander Debit', 'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'opening' => 1000, 'closing' => 990, 'lines' => [$line('2026-08-05', -10, 'CONSUMO OXXO')]];
$b = $check([$august])['statements'][0];
ok($b['before_tracking'] && $b['lines'] === [] && $b['counts']['before'] === 1 && $b['counts']['new'] === 0 && $b['only_in_fluent'] === [], 'a month before Fluent tracked the account adds nothing', $b);
$b = $check([[...$august, 'lines' => null, 'closing' => 980]])['statements'][0];
ok($b['has_lines'] === false && $b['statement'] === 'add' && $b['counts']['lines'] === 0, 'a statement can give only its balances', $b);

// A charge another line of the account's statements already claimed isn't matched to a different line. Neither is a
// charge whose posted day Fluent knows. The bank's text naming a transaction outweighs a closer day.
$tx(120, 'expense', 4500, '2026-11-01', 1, null, 'Oxxo', ['ref' => 'stmt:1:from-another-line']);
$tx(121, 'expense', 4500, '2026-11-02', 1, null, 'Oxxo', ['posted_on' => '2026-11-03']);
$tx(122, 'expense', 3300, '2026-11-05', 1, null, 'Uber');
$tx(123, 'expense', 3300, '2026-11-07', 1, null, 'Farmacia del Ahorro');
$november = ['account' => 'Santander Debit', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'closing' => 0, 'lines' => [
    $line('2026-11-02', -45, 'CONSUMO OXXO'), $line('2026-11-05', -33, 'CONSUMO F AHORRO FARMACIA')]];
$v = $lines($check([$november])['statements'][0]);
ok($v[1]['status'] === 'new' && $v[2]['status'] === 'matched' && $v[2]['matches'][0]['id'] === 123, 'claimed and posted charges stay with their own lines, and a named one wins', $v);

// What doesn't add up in a statement is pointed out.
$odd = ['account' => 'Cash', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'opening' => 100, 'closing' => 60, 'lines' => [$line('2026-10-02', -20, 'A', ['balance' => 80]), $line('2026-10-03', -30, 'B', ['balance' => 40]), $line('2026-11-02', -1, 'C')]];
$w = $check([$odd])['statements'][0]['warnings'];
ok(count($w) === 3 && str_starts_with($w[0], 'Its lines add up to −$51.00, but its balance goes from $100.00 to $60.00') && $w[1] === 'One line is dated outside the statement’s period.' && str_starts_with($w[2], 'The balance after line 2 doesn’t follow'), 'lines that don’t add up are pointed out', $w);
$db->exec("INSERT INTO statements (user_id,account_id,period_start,period_end,opening_balance_cents,closing_balance_cents) VALUES (7,3,NULL,'2026-10-31',NULL,5000)");
$d = $check([$odd])['statements'][0];
ok($d['statement'] === 'differs' && str_starts_with(end($d['warnings']), 'Fluent already keeps this statement with a closing balance of $50.00.'), 'a statement Fluent keeps with another balance is pointed out, not replaced', $d['warnings']);

// Problems in the file.
$errors = fn(array $statements) => array_map(fn($e) => ($e['entry'] ?? '-') . ':' . ($e['line'] ?? '-') . ' ' . $e['message'], $check($statements)['errors']);
ok($errors([['account' => 'Savings', 'period_end' => '2026-10-31', 'closing' => 1]]) === ['1:- You have no account named "Savings". Add it on the Accounts page, or fix the name.'], 'an account Fluent doesn’t have is named');
ok($errors([[...$odd, 'lines' => [$line('2026-10-02', 0, 'A'), $line('2026-10-02', 'x', 'B'), [...$line('2026-10-03', -1, 'C'), 'purchase_date' => '2026-10-04'], [...$line('2026-10-03', -1, 'D'), 'memo' => 'x']]]]) === [
    '1:1 "amount" can’t be zero: it’s what the line added to the balance, or took from it as a negative number.', '1:2 "amount" is a number with up to two decimals, like 1520.75 or -80.00.',
    '1:3 "purchase_date" comes after "date", the day the bank posted the line.', '1:4 "memo" isn’t a field Fluent knows. Check its spelling.'], 'each bad line is named', $errors([[...$odd, 'lines' => [$line('2026-10-02', 0, 'A')]]]));
ok($errors([$odd, [...$odd, 'period_start' => null], [...$odd, 'period_start' => '2026-10-15', 'period_end' => '2026-11-15']]) === ['2:- Statement 1 is Cash’s statement closing 31 Oct 2026 too. Check each statement once.', '3:- This statement and statement 1 cover some of the same days of Cash. Check each day once.'], 'a statement can be checked once, and its days once', $errors([$odd, $odd]));
ok($errors([]) === ['-:- There are no statements to check.'] && $check([['account' => 'Cash']])['statements'] === [] && $check([['account' => 'Cash']])['error_count'] === 1, 'an empty or broken file checks nothing');

echo "All statement check tests passed.\n";
