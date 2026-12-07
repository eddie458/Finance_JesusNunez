<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/Attachments.php';
require dirname(__DIR__) . '/src/AttachmentImport.php';

function ok(bool $passed, string $name, mixed $detail = null): void { if (!$passed) throw new RuntimeException("$name failed: " . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); echo "✓ $name\n"; }

$sha = fn(string $seed) => hash('sha256', $seed);
$purchases = [
    ['id'=>1,'store'=>'Amazon','channel'=>'online','order_ref'=>'701-5281681-1966624','ordered_on'=>'2021-02-07','total_cents'=>446600,'items'=>[
        ['id'=>10,'position'=>1,'name'=>'Moto G8 Power','product_ref'=>'B000TEST42'],
        ['id'=>11,'position'=>2,'name'=>'Panty Beige','product_ref'=>'B0038A5YJG'],
        ['id'=>12,'position'=>3,'name'=>'Panty Beige','product_ref'=>'B0038A5YJG'],
    ]],
    ['id'=>2,'store'=>'Soriana','channel'=>'in_store','order_ref'=>null,'ordered_on'=>'2020-09-02','total_cents'=>123450,'items'=>[['id'=>20,'position'=>1,'name'=>'Leche','product_ref'=>null]]],
    ['id'=>3,'store'=>'Gazpro','channel'=>'in_store','order_ref'=>null,'ordered_on'=>'2024-03-01','total_cents'=>50000,'items'=>[]],
    ['id'=>4,'store'=>'Gazpro','channel'=>'in_store','order_ref'=>null,'ordered_on'=>'2024-03-01','total_cents'=>50000,'items'=>[]],
];
$statements = [['id'=>30,'account_id'=>5,'period_start'=>'2024-01-01','period_end'=>'2024-01-31','opening_balance_cents'=>100000,'closing_balance_cents'=>250075]];
$accountRows = [['id'=>5,'name'=>'Santander Debit'],['id'=>6,'name'=>'Santander Dinero Creciente']];
// The database compares names without regard to case, so the stand-ins do too.
$accounts = fn(string $name) => array_values(array_filter($accountRows, fn($a) => mb_strtolower($a['name']) === mb_strtolower($name)));
$ledger = [
    ['id'=>40,'type'=>'income','amount_cents'=>864230,'occurred_on'=>'2024-05-14','merchant'=>'Depósito en efectivo (Santander)'],
    ['id'=>41,'type'=>'expense','amount_cents'=>15500,'occurred_on'=>'2024-05-28','merchant'=>'Wendys'],
    ['id'=>42,'type'=>'expense','amount_cents'=>15500,'occurred_on'=>'2024-05-28','merchant'=>'Oxxo'],
    ['id'=>43,'type'=>'income','amount_cents'=>15500,'occurred_on'=>'2024-05-28','merchant'=>'Reembolso'],
];
$transactions = fn(array $q) => array_values(array_filter($ledger, fn($t) => isset($q['id']) ? $t['id'] === $q['id'] : $t['occurred_on'] === $q['date'] && $t['amount_cents'] === $q['amount_cents']));
$plan = fn(array $entries, array $attached = [], array $stored = [], ?array $owned = null) => AttachmentImport::plan(json_decode(json_encode($entries), true), $purchases, $owned ?? $statements, $accounts, $transactions, $attached, $stored);
$file = fn(string $path, array $more) => ['file'=>$path,'sha256'=>$sha($path),'size'=>1000, ...$more];
$problem = fn(array $entry) => $plan([$entry])['errors'][0]['message'] ?? null;

// Purchases and their items
$p = $plan([$file('Shopping/order.png', ['purchase'=>['store'=>'amazon','order_ref'=>'701-5281681-1966624']])]);
ok(!$p['errors'] && $p['uploads'][0]['targets'] === [['column'=>'purchase_id','id'=>1]] && $p['uploads'][0]['kind'] === 'receipt' && $p['uploads'][0]['label'] === 'Amazon · 701-5281681-1966624', 'a purchase is found by its store and order number, whatever the case', $p);
$p = $plan([$file('Scans/0003.jpg', ['purchase'=>['store'=>'Soriana','date'=>'2020-09-02','total'=>1234.5]])]);
ok($p['uploads'][0]['targets'] === [['column'=>'purchase_id','id'=>2]] && $p['uploads'][0]['label'] === 'Soriana · 2 Sep 2020', 'a receipt with no order number is found by its store, day and total', $p);
ok($problem($file('a.jpg', ['purchase'=>['store'=>'Soriana','date'=>'2020-09-02','total'=>1234.5,'channel'=>'online']])) === 'There’s no Soriana purchase from 2 Sep 2020 for $1,234.50 in Fluent. Import the purchase first.', 'a channel, when given, has to match too');
ok(str_contains((string)$problem($file('a.jpg', ['purchase'=>['store'=>'Gazpro','date'=>'2024-03-01','total'=>500]])), '2 Gazpro purchases are from 1 Mar 2024 for $500.00'), 'two purchases alike can’t be told apart without an order number');
ok($problem($file('a.jpg', ['purchase'=>['store'=>'Amazon','order_ref'=>'701-0000000-0000000']])) === 'There’s no Amazon purchase with order 701-0000000-0000000 in Fluent. Import the purchase first.', 'a purchase that isn’t in Fluent is reported');
$p = $plan([$file('photos/B0038A5YJG.jpg', ['purchase'=>['store'=>'Amazon','order_ref'=>'701-5281681-1966624'],'item'=>['product_ref'=>'B0038A5YJG']])]);
ok($p['uploads'][0]['targets'] === [['column'=>'item_id','id'=>11],['column'=>'item_id','id'=>12]] && $p['uploads'][0]['kind'] === 'photo', 'a photo goes on every item with its product number, as a photo', $p['uploads']);
$p = $plan([$file('photos/moto.jpg', ['purchase'=>['store'=>'Amazon','order_ref'=>'701-5281681-1966624'],'item'=>['position'=>1]]), $file('photos/leche.jpg', ['purchase'=>['store'=>'Soriana','date'=>'2020-09-02','total'=>1234.5],'item'=>['name'=>'LECHE']])]);
ok(array_column(array_merge(...array_column($p['uploads'], 'targets')), 'id') === [10, 20], 'an item can also be chosen by its place in the purchase or its name', $p['uploads']);
ok($problem($file('a.jpg', ['purchase'=>['store'=>'Amazon','order_ref'=>'701-5281681-1966624'],'item'=>['position'=>9]])) === 'The Amazon · 701-5281681-1966624 purchase has no item 9.', 'an item that isn’t there is reported');
ok($problem($file('a.jpg', ['purchase'=>['store'=>'Amazon','order_ref'=>'701-5281681-1966624'],'item'=>['position'=>1,'name'=>'Moto']])) === 'Choose items by one of "position", "product_ref" or "name".', 'items are chosen one way at a time');
ok($problem($file('a.jpg', ['transaction'=>40,'item'=>['position'=>1]])) === '"item" chooses items of the purchase, so it needs a "purchase".', 'an item needs its purchase');

// Transactions
$p = $plan([$file('Scans/0093.jpg', ['transaction'=>['date'=>'2024-05-14','amount'=>8642.30],'note'=>'Cash deposit slip'])]);
ok($p['uploads'][0]['targets'] === [['column'=>'transaction_id','id'=>40]] && $p['uploads'][0]['note'] === 'Cash deposit slip' && $p['uploads'][0]['label'] === '14 May 2024 · Depósito en efectivo (Santander)', 'a transaction is found by its day and amount', $p['uploads']);
ok($plan([$file('a.jpg', ['transaction'=>41])])['uploads'][0]['targets'] === [['column'=>'transaction_id','id'=>41]], 'or by its id');
ok($problem($file('a.jpg', ['transaction'=>99])) === 'There’s no transaction 99 in your ledger.', 'an id that isn’t in the ledger is reported');
ok($problem($file('a.jpg', ['transaction'=>['date'=>'2024-05-28','amount'=>155,'type'=>'expense']])) === '2 transactions are on 28 May 2024 for $155.00. Give the one you mean by its id.', 'two alike can’t be told apart by day and amount alone');
ok($plan([$file('a.jpg', ['transaction'=>['date'=>'2024-05-28','amount'=>155,'type'=>'expense','description'=>'wendy']])])['uploads'][0]['targets'][0]['id'] === 41, 'a description picks between them');
ok($plan([$file('a.jpg', ['transaction'=>['date'=>'2024-05-28','amount'=>155,'type'=>'income']])])['uploads'][0]['targets'][0]['id'] === 43, 'and so does the type');
ok($problem($file('a.jpg', ['transaction'=>['date'=>'2024-05-29','amount'=>155]])) === 'There’s no transaction on 29 May 2024 for $155.00 in your ledger.', 'a day and amount with no transaction is reported');

// Statements: one Fluent has gets the file, and one it doesn't is added.
$p = $plan([$file('statements/Santander 2024-01 Enero.pdf', ['statement'=>['account'=>'santander debit','period_end'=>'2024-01-31','closing'=>2500.75]])]);
ok($p['uploads'][0]['targets'] === [['column'=>'statement_id','id'=>30]] && $p['uploads'][0]['kind'] === 'statement' && !$p['new_statements'] && !$p['warnings'], 'a statement already in Fluent gets its PDF', $p);
$p = $plan([$file('statements/Santander 2024-01 Enero.pdf', ['statement'=>['account'=>'Santander Debit','period_end'=>'2024-01-31','closing'=>2500.00]])]);
ok($p['uploads'][0]['targets'][0]['id'] === 30 && $p['warnings'][0]['message'] === 'Your Santander Debit · 31 Jan 2024 statement closed at $2,500.75, and this entry says $2,500.00. The file goes with yours, which stays as it is.', 'a different balance is pointed out, and Fluent’s stays', $p['warnings']);
$p = $plan([
    $file('statements/Santander 2024-02 Febrero.pdf', ['statement'=>['account'=>'Santander Debit','period_start'=>'2024-02-01','period_end'=>'2024-02-29','opening'=>2500.75,'closing'=>-80]]),
    $file('statements/Santander 2024-02 Febrero.pdf', ['statement'=>['account'=>'Santander Dinero Creciente','period_end'=>'2024-02-29','closing'=>'1520.10']]),
]);
ok($p['new_statements'] === [
    ['entry'=>1,'account_id'=>5,'account'=>'Santander Debit','period_start'=>'2024-02-01','period_end'=>'2024-02-29','opening_balance_cents'=>250075,'closing_balance_cents'=>-8000],
    ['entry'=>2,'account_id'=>6,'account'=>'Santander Dinero Creciente','period_start'=>null,'period_end'=>'2024-02-29','opening_balance_cents'=>null,'closing_balance_cents'=>152010],
] && array_column($p['uploads'], 'targets') === [[['column'=>'statement_id','new'=>0]], [['column'=>'statement_id','new'=>1]]], 'a statement Fluent doesn’t have is added from its balances, one per account in the PDF', $p);
ok($p['files_to_send'] === 1 && $p['bytes_to_send'] === 1000 && $p['places'] === 2 && $p['by_kind'] === ['statement'=>2], 'a PDF that covers two accounts is sent once', $p);
$twice = $plan([$file('a.pdf', ['statement'=>['account'=>'Santander Debit','period_end'=>'2024-02-29','closing'=>10]]), $file('b.pdf', ['statement'=>['account'=>'Santander Debit','period_end'=>'2024-02-29','closing'=>10]])]);
ok(count($twice['new_statements']) === 1 && $twice['uploads'][1]['targets'] === [['column'=>'statement_id','new'=>0]], 'two files for a statement being added go with the one statement');
ok($plan([$file('a.pdf', ['statement'=>['account'=>'Santander Debit','period_end'=>'2024-02-29','closing'=>10]]), $file('b.pdf', ['statement'=>['account'=>'Santander Debit','period_end'=>'2024-02-29','closing'=>11]])])['errors'][0]['message'] === 'Entry 1 adds this statement with other balances.', 'but not with other balances');
ok($problem($file('a.pdf', ['statement'=>['account'=>'Santander Debit','period_end'=>'2024-03-31']])) === '"statement.closing" is needed to add the Santander Debit · 31 Mar 2024 statement.', 'adding a statement needs its closing balance');
ok($problem($file('a.pdf', ['statement'=>['account'=>'Banregio','period_end'=>'2024-03-31','closing'=>0]])) === 'You have no account named "Banregio". Add it on the Accounts page, or fix the name.', 'an account that doesn’t exist is reported');
ok($problem($file('a.pdf', ['statement'=>['account'=>'Santander Debit','period_start'=>'2024-04-01','period_end'=>'2024-03-31','closing'=>0]])) === '"statement.period_start" comes after its "period_end".', 'a period has to run forward');
ok($problem($file('a.pdf', ['statement'=>['account'=>'Santander Debit','period_end'=>'2024-03-31','closing'=>'12,5']])) === '"statement.closing" is a number with up to two decimals, like 1520.75 or -80.00.', 'a balance is a plain number');

// What's already done is skipped.
$p = $plan([$file('photos/B0038A5YJG.jpg', ['purchase'=>['store'=>'Amazon','order_ref'=>'701-5281681-1966624'],'item'=>['product_ref'=>'B0038A5YJG']])], [['column'=>'item_id','id'=>11,'sha256'=>$sha('photos/B0038A5YJG.jpg')]], [$sha('photos/B0038A5YJG.jpg')]);
ok($p['attached'] === 1 && $p['uploads'][0]['targets'] === [['column'=>'item_id','id'=>12]] && $p['uploads'][0]['stored'] === true && $p['files_to_send'] === 0, 'a file already on an item is skipped there, and one Fluent keeps isn’t sent again', $p);
$p = $plan([$file('a.jpg', ['transaction'=>40])], [['column'=>'transaction_id','id'=>40,'sha256'=>$sha('a.jpg')]], [$sha('a.jpg')]);
ok($p['attached'] === 1 && !$p['uploads'] && !$p['errors'], 'a folder attached twice has nothing left to do the second time');

// Problems with the entries themselves
ok($problem(['file'=>'Scans/0200.jpg','sha256'=>null,'size'=>null,'transaction'=>40]) === 'The folder you chose has no file "Scans/0200.jpg".', 'a file missing from the folder is reported');
ok($problem($file('../secret.pdf', ['transaction'=>40])) === '"../secret.pdf" isn’t a path inside the folder. Write it like "receipts/0001.jpg".', 'a path out of the folder is refused');
ok($problem($file('/etc/passwd', ['transaction'=>40])) !== null && $plan([$file('Scans\\0001.jpg', ['transaction'=>40])])['uploads'][0]['file'] === 'Scans/0001.jpg', 'and so is a full path, while Windows separators are read as folders');
ok(str_contains((string)$problem(['file'=>'big.pdf','sha256'=>$sha('big'),'size'=>Attachments::MAX_BYTES + 1,'transaction'=>40]), 'larger than 10 MB') && $problem(['file'=>'e.pdf','sha256'=>$sha('e'),'size'=>0,'transaction'=>40]) === '"e.pdf" is empty.', 'a file over 10 MB or empty is refused before it’s sent');
ok($problem($file('a.jpg', ['transaction'=>40,'statement'=>['account'=>'Santander Debit','period_end'=>'2024-01-31']])) === 'Give each file one "purchase", "transaction" or "statement" to go with.' && $problem($file('a.jpg', [])) !== null, 'each file goes to exactly one place');
ok($problem($file('a.jpg', ['transaction'=>40,'kind'=>'selfie'])) === '"kind" is one of receipt, statement, photo, invoice, other, or null.', 'a kind Fluent doesn’t know is refused');
ok($problem($file('a.jpg', ['transaction'=>40,'folder'=>'x'])) === '"folder" isn’t a field Fluent knows. Check its spelling.' && $problem($file('a.jpg', ['purchase'=>['store'=>'Amazon','order'=>'1']])) === '"purchase.order" isn’t a field Fluent knows. Check its spelling.', 'a misspelled field is reported, where it is');
ok($plan([$file('a.jpg', ['transaction'=>40]), $file('a.jpg', ['transaction'=>40])])['errors'][0] === ['entry'=>2,'message'=>'Entry 1 already puts this file in the same place.'], 'a file listed twice for one place is reported');
$many = $plan(array_fill(0, 150, ['file'=>'x.jpg','sha256'=>null,'size'=>null,'transaction'=>40]));
ok($many['error_count'] === 150 && count($many['errors']) === 100, 'every problem is counted, and the first 100 are shown');

// Saving only what was checked
$entries = [$file('statements/Santander 2024-02 Febrero.pdf', ['statement'=>['account'=>'Santander Debit','period_end'=>'2024-02-29','closing'=>100]])];
$checked = $plan($entries);
ok($checked['fingerprint'] === $plan($entries)['fingerprint'] && $checked['fingerprint'] !== $plan($entries, [], [], [...$statements, ['id'=>31,'account_id'=>5,'period_start'=>null,'period_end'=>'2024-02-29','opening_balance_cents'=>null,'closing_balance_cents'=>100]])['fingerprint'], 'the fingerprint changes when the statements do');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE statements (id INTEGER PRIMARY KEY, user_id INTEGER, account_id INTEGER, period_start TEXT, period_end TEXT, opening_balance_cents INTEGER, closing_balance_cents INTEGER)');
$db->exec("INSERT INTO statements (id, user_id, account_id, period_end, closing_balance_cents) VALUES (30, 1, 5, '2024-01-31', 250075)");
$saved = AttachmentImport::save($db, 1, $plan([...$entries, $file('Shopping/order.png', ['purchase'=>['store'=>'Amazon','order_ref'=>'701-5281681-1966624']])]));
$row = $db->query('SELECT * FROM statements WHERE id <> 30')->fetch(PDO::FETCH_ASSOC);
ok($saved['statements_added'] === 1 && $row['account_id'] == 5 && $row['period_end'] === '2024-02-29' && $row['closing_balance_cents'] == 10000 && $row['user_id'] == 1, 'saving adds the missing statement', $row);
ok($saved['uploads'][0]['targets'] === [['column'=>'statement_id','id'=>(int)$row['id']]] && $saved['uploads'][1]['targets'] === [['column'=>'purchase_id','id'=>1]], 'and answers with where each file goes, by id', $saved['uploads']);
echo "All attachment import tests passed.\n";
