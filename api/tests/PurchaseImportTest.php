<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/PurchaseImport.php';

function ok(bool $passed, string $name, mixed $detail = null): void { if (!$passed) throw new RuntimeException("$name failed: " . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); echo "✓ $name\n"; }

// The database compares names without regard to case, so the stand-in lookup does too.
$categories = [['id'=>10,'name'=>'Electronics'],['id'=>11,'name'=>'Video Games']];
$named = fn(string $name) => array_values(array_filter($categories, fn($row) => mb_strtolower($row['name']) === mb_strtolower($name)));
$expense = fn(int $id, int $cents, string $date, ?string $merchant, array $more = []) => ['id'=>$id,'amount_cents'=>$cents,'occurred_on'=>$date,'merchant'=>$merchant,'is_historical'=>0,'account_name'=>'Santander Debit','linked_cents'=>0, ...$more];
$expenses = [
    200 => $expense(200, 245060, '2023-05-29', 'Mercado Libre'),
    201 => $expense(201, 220130, '2025-06-16', 'AliExpress'),
    202 => $expense(202, 49900, '2024-04-21', 'Supercell'),
    203 => $expense(203, 49900, '2024-04-21', 'Supercell'),
    204 => $expense(204, 49900, '2024-04-21', 'Mercado Libre'),
    205 => $expense(205, 112345, '2026-01-11', 'Audífonos', ['linked_cents'=>12345]),
    206 => $expense(206, 18745, '2019-06-15', 'Steam', ['is_historical'=>1,'account_name'=>null]),
];
$purchases = [
    ['id'=>1,'store'=>'Amazon','channel'=>'online','order_ref'=>'702-1111111-1111111','ordered_on'=>'2023-03-01','total_cents'=>39900,'linked'=>1],
    ['id'=>2,'store'=>'Amazon','channel'=>'online','order_ref'=>'702-2222222-2222222','ordered_on'=>'2023-03-02','total_cents'=>27100,'linked'=>0],
    ['id'=>3,'store'=>'Walmart','channel'=>'in_store','order_ref'=>null,'ordered_on'=>'2023-08-17','total_cents'=>145600,'linked'=>0],
];
$plan = fn(array $entries, ?array $from = null, ?array $owned = null) => PurchaseImport::plan(json_decode(json_encode($entries), true), $owned ?? $purchases, $from ?? $expenses, $named);
$order = fn(array $more = []) => ['store'=>'Mercado Libre','order_ref'=>'2000001234567890','date'=>'2023-05-28','total'=>2450.60,'items'=>[['name'=>'Lámpara','quantity'=>1,'unit_price'=>2450.60,'total'=>2450.60]], ...$more];
$problem = fn(array $entry) => $plan([$entry])['errors'][0]['message'] ?? null;

$p = $plan([$order(['payments'=>[['date'=>'2023-05-29','amount'=>2450.60,'description'=>'Mercado Libre']]])]);
ok(!$p['errors'] && count($p['additions']) === 1 && $p['additions'][0]['payments'] === [['transaction_id'=>200,'amount_cents'=>245060,'transaction_cents'=>245060,'occurred_on'=>'2023-05-29','merchant'=>'Mercado Libre','account_name'=>'Santander Debit']], 'a purchase is linked to the charge on that day for that amount', $p);
$a = $p['additions'][0]['purchase'];
ok($a['ordered_on'] === '2023-05-28' && $a['total_cents'] === 245060 && $a['channel'] === 'online' && $a['status'] === 'completed' && $a['items'][0]['quantity'] === '1' && $a['items'][0]['status'] === 'delivered', 'a purchase gets the usual defaults', $a);

$p = $plan([$order(['payments'=>[['transaction'=>200]]])]);
ok($p['additions'][0]['payments'][0]['amount_cents'] === 245060, 'a payment by id takes what is left of that expense', $p['additions'][0]['payments']);
$p = $plan([$order(['payments'=>[['transaction'=>205]]])]);
ok($p['additions'][0]['payments'][0]['amount_cents'] === 100000, 'money already linked to another purchase is not taken again', $p['additions'][0]['payments']);

$p = $plan([$order(['payments'=>[['date'=>'2024-04-21','amount'=>499]]]), $order(['order_ref'=>'B','payments'=>[['date'=>'2024-04-21','amount'=>499]]]), $order(['order_ref'=>'C','payments'=>[['date'=>'2024-04-21','amount'=>499,'description'=>'mercado libre']]])]);
ok(array_map(fn($a) => $a['payments'][0]['transaction_id'], $p['additions']) === [202, 203, 204], 'equal charges on one day go oldest first, and a matching description goes first', $p['additions']);

$p = $plan([$order(['order_ref'=>'A1','total'=>1012.45,'payments'=>[['date'=>'2025-06-16','charge'=>2201.30,'amount'=>1012.45]]]), $order(['order_ref'=>'A2','total'=>1188.85,'payments'=>[['date'=>'2025-06-16','charge'=>2201.30,'amount'=>1188.85]]])]);
ok(!$p['unlinked'] && array_map(fn($a) => [$a['payments'][0]['transaction_id'], $a['payments'][0]['amount_cents']], $p['additions']) === [[201,101245],[201,118885]], 'one charge can pay several orders, each its own part', $p);
$p = $plan([$order(['order_ref'=>'A1','total'=>1500,'payments'=>[['date'=>'2025-06-16','charge'=>2201.30,'amount'=>1500]]]), $order(['order_ref'=>'A2','total'=>1500,'payments'=>[['date'=>'2025-06-16','charge'=>2201.30,'amount'=>1500]]])]);
ok(count($p['additions']) === 2 && !$p['additions'][1]['payments'] && $p['unlinked'] === [['entry'=>2,'message'=>'No expense of $2,201.30 on 16 Jun 2025 with $1,500.00 still unlinked, so it isn’t linked. Import that charge first, or link it later on the Purchases page.']], 'a charge is never linked for more than it was', $p);

$p = $plan([$order(['payments'=>[['transaction'=>999]]]), $order(['order_ref'=>'X','payments'=>[['date'=>'2023-01-01','amount'=>50]]])]);
ok(count($p['additions']) === 2 && !$p['errors'] && array_column($p['unlinked'], 'message') === ['Transaction 999 isn’t one of your expenses, so it isn’t linked.', 'No expense of $50.00 on 1 Jan 2023 with $50.00 still unlinked, so it isn’t linked. Import that charge first, or link it later on the Purchases page.'], 'a link that can’t be made is reported, and the purchase still comes in', $p);
$p = $plan([$order(['payments'=>[['transaction'=>200],['transaction'=>200]]])]);
ok(count($p['additions'][0]['payments']) === 1 && $p['unlinked'][0]['message'] === 'Transaction 200 is listed twice for this purchase, so it’s linked once.', 'the same charge is linked once per purchase', $p);

// Orders older than the statements
$steam = ['store'=>'Steam','date'=>'2019-06-15','total'=>187.45,'items'=>[['name'=>'Puzzle game','total'=>187.45]],'history_charge'=>['category'=>'Video Games','description'=>'Steam']];
$p = $plan([$steam], array_diff_key($expenses, [206=>true]));
ok($p['additions'][0]['history_charge'] === ['amount_cents'=>18745,'occurred_on'=>'2019-06-15','merchant'=>'Steam','category'=>'Video Games','category_id'=>11,'new_category'=>null,'external_ref'=>null] && !$p['additions'][0]['payments'] && !$p['new_categories'], 'an older order adds a charge that doesn’t change balances, in an existing category', $p['additions']);
$p = $plan([[...$steam, 'history_charge'=>['category'=>'Hobbies']]], array_diff_key($expenses, [206=>true]));
ok($p['additions'][0]['history_charge']['new_category'] === 'Hobbies' && $p['new_categories'] === ['Hobbies'], 'a category that doesn’t exist yet is created', $p);
$p = $plan([$steam]);
ok($p['additions'][0]['history_charge'] === null && $p['additions'][0]['payments'][0]['transaction_id'] === 206, 'the same history charge from an earlier import is linked, not added again', $p['additions']);
$p = $plan([[...$steam, 'refunded'=>187.45]]);
ok(($p['errors'][0]['message'] ?? null) === '"history_charge" needs a purchase that cost something after refunds.', 'a fully refunded order adds no charge', $p);
ok($problem([...$steam, 'payments'=>[['transaction'=>200]]]) === 'Use "history_charge" only for a purchase with no "payments". It adds the charge your statements don’t have.', 'history_charge is only for orders without payments');

// Orders already in Fluent
$p = $plan([['store'=>'amazon','order_ref'=>'702-1111111-1111111','date'=>'2023-03-01','total'=>399,'items'=>[['name'=>'Case','total'=>399]],'payments'=>[['transaction'=>200]]]]);
ok($p['skipped'] === 1 && !$p['additions'] && !$p['links'], 'an order already in Fluent with its charge is skipped, whatever the store’s capitalization', $p);
$p = $plan([['store'=>'Amazon','order_ref'=>'702-2222222-2222222','date'=>'2023-03-02','total'=>271,'items'=>[['name'=>'Paste','total'=>271]],'payments'=>[['transaction'=>200,'amount'=>271]]]]);
ok(!$p['additions'] && count($p['links']) === 1 && $p['links'][0]['purchase_id'] === 2 && $p['links'][0]['payments'][0]['amount_cents'] === 27100 && $p['links'][0]['purchase']['item_count'] === 1, 'an order already in Fluent without a charge gets the link the file can make now', $p);
$p = $plan([['store'=>'Amazon','order_ref'=>'702-2222222-2222222','date'=>'2023-03-02','total'=>271,'items'=>[['name'=>'Paste','total'=>271]],'payments'=>[['transaction'=>999]]]]);
ok($p['skipped'] === 1 && !$p['links'] && !$p['unlinked'], 'an order already in Fluent with nothing to link is skipped quietly', $p);
$p = $plan([['store'=>'Amazon','order_ref'=>'702-2222222-2222222','date'=>'2023-03-02','total'=>271,'items'=>[['name'=>'Paste','total'=>271]],'payments'=>[['transaction'=>200,'amount'=>200],['transaction'=>999,'amount'=>71]]]]);
ok(count($p['links']) === 1 && count($p['links'][0]['payments']) === 1 && count($p['unlinked']) === 1 && $p['unlinked'][0]['entry'] === 1 && str_starts_with($p['unlinked'][0]['message'], 'Transaction 999'), 'linking an order already in Fluent still says which charges it couldn’t link', $p);
$p = $plan([['store'=>'Amazon','order_ref'=>'702-2222222-2222222','date'=>'2023-03-02','total'=>271,'items'=>[['name'=>'Paste','total'=>21],['name'=>'Cooler','total'=>250],['name'=>'Fan','total'=>900,'status'=>'cancelled']],'payments'=>[['transaction'=>200,'amount'=>271]]]]);
ok($p['links'][0]['purchase']['items'] === [['name'=>'Cooler']] && $p['links'][0]['purchase']['item_count'] === 3, 'the review names a purchase by its priciest item that wasn’t cancelled', $p['links'][0]['purchase']);
$receipt = ['store'=>'Walmart','channel'=>'in_store','date'=>'2023-08-17','total'=>1456,'items'=>[['name'=>'MR CINTURO','total'=>92]]];
ok($plan([$receipt])['skipped'] === 1 && count($plan([[...$receipt, 'total'=>1457]])['additions']) === 1, 'a receipt without a number is the same purchase when the store, day and total match');
$p = $plan([$order(), $order(['store'=>'MERCADO LIBRE'])]);
ok(count($p['additions']) === 1 && $p['errors'] === [['entry'=>2,'message'=>'Entry 1 is the same purchase. Each purchase can appear only once.']], 'an order listed twice in the file is a problem', $p);
ok($plan([$order(['store'=>'Mércado Libre']), $order()])['error_count'] === 1, 'store names match without accents, like the database');

// What a file can hold
ok(count($plan([$order(['status'=>'cancelled','total'=>0,'items'=>[['name'=>'Funda','total'=>129,'status'=>'cancelled']]])])['additions']) === 1, 'a cancelled order that was never charged has a total of zero');
$p = $plan([$order(['channel'=>'in_store','seller'=>'Sucursal Centro','card_ending'=>'1234','note'=>'Gift','shipping'=>0,'tax'=>151.24,'discount'=>20,'refunded'=>100,'original_total'=>41.37,'original_currency'=>'usd','items'=>[['name'=>'Dev board','variant'=>'Dock kit','quantity'=>0.535,'unit_price'=>812.40,'total'=>812.40,'list_price'=>899.10,'status'=>'returned','product_ref'=>'1005004','url'=>'https://www.aliexpress.com/item/1005004.html']]])]);
$a = $p['additions'][0]['purchase'];
ok(!$p['errors'] && $a['card_last4'] === '1234' && $a['original_currency'] === 'USD' && $a['original_total_cents'] === 4137 && $a['tax_cents'] === 15124 && $a['shipping_cents'] === 0 && $a['items'][0]['quantity'] === '0.535' && $a['items'][0]['list_price_cents'] === 89910, 'every optional field is read', $a);
$cases = [
    [['store'=>null], 'A purchase needs "store".'],
    [['store'=>'  '], '"store" is the store’s name, like Amazon.'],
    [['date'=>'2023-02-30'], '"date" is a real day, written like 2026-11-05.'],
    [['total'=>-5], '"total" is a number with up to two decimals, like 48.62.'],
    [['total'=>12.345], '"total" is a number with up to two decimals, like 48.62.'],
    [['refunded'=>4000], '"refunded" can’t be more than "total".'],
    [['status'=>'lost'], '"status" is "completed", "pending", "cancelled", "returned" or "refunded".'],
    [['channel'=>'phone'], '"channel" is "online" or "in_store".'],
    [['original_total'=>41.37], 'Give "original_total" and "original_currency" together, or set both to null.'],
    [['card_ending'=>'12O4'], '"card_ending" is the card’s last four digits, like "1234", or null.'],
    [['colour'=>'red'], '"colour" isn’t a field Fluent knows. Check its spelling.'],
    [['items'=>[]], '"items" is a list with at least one item.'],
    [['items'=>[['total'=>5]]], 'Item 1 needs "name".'],
    [['items'=>[['name'=>'A','total'=>5,'size'=>'L']]], 'Item 1: "size" isn’t a field Fluent knows. Check its spelling.'],
    [['items'=>[['name'=>'A','total'=>5,'quantity'=>0]]], 'Item 1: "quantity" is a number more than zero, with up to three decimals.'],
    [['items'=>[['name'=>'A','total'=>5,'url'=>'javascript:alert(1)']]], 'Item 1: "url" is a web address starting with https://, or null.'],
    [['payments'=>[['transaction'=>200,'date'=>'2023-05-29']]], 'Payment 1 needs either "transaction" (an id) or "date", not both.'],
    [['payments'=>[['date'=>'2023-05-29']]], 'Payment 1 needs "amount": how much of the charge paid for this purchase.'],
    [['payments'=>[['date'=>'2023-05-29','charge'=>10,'amount'=>20]]], 'Payment 1: "amount" can’t be more than "charge".'],
    [['payments'=>[['transaction'=>200,'description'=>'x']]], 'Payment 1: "charge" and "description" go with "date", not with "transaction".'],
    [['payments'=>'200'], '"payments" is a list of the charges that paid for this purchase, or null.'],
];
foreach ($cases as [$change, $message]) ok($problem([...$order(), ...$change]) === $message, "rule: $message", $plan([[...$order(), ...$change]])['errors']);
ok($plan(['not a purchase'])['errors'][0]['message'] === 'This isn’t a purchase. Each entry is an object with fields like "store", "date", "total" and "items".', 'a file entry that isn’t an object is a problem');

// Who items were bought for
$people = [['id'=>30,'name'=>'Mom'],['id'=>31,'name'=>'Brother']];
$whoIs = fn(string $name) => array_values(array_filter($people, fn($row) => mb_strtolower($row['name']) === mb_strtolower($name)));
$withPeople = fn(array $entries, ?array $owned = null) => PurchaseImport::plan(json_decode(json_encode($entries), true), $owned ?? $purchases, $expenses, $named, $whoIs);
$bag = fn(mixed $shares) => $order(['items'=>[['name'=>'Tote bag','total'=>1186.80,'shares'=>$shares]]]);
$p = $withPeople([$bag([['person'=>'mom','amount'=>593.40,'paid_back'=>593.40,'paid_by'=>'Brother','note'=>'Split with your brother']])]);
ok(!$p['errors'] && !$p['new_people'] && $p['additions'][0]['purchase']['items'][0]['shares'] === [['person'=>'mom','amount_cents'=>59340,'paid_cents'=>59340,'paid_by'=>'Brother','note'=>'Split with your brother','person_id'=>30,'paid_by_id'=>31]], 'a share names people already on the list, whatever their capitalization', $p);
$p = $withPeople([$bag([['person'=>'Dad','amount'=>1186.80,'paid_back'=>1186.80,'paid_by'=>'Mom']]), $order(['order_ref'=>'B','items'=>[['name'=>'LEGO','total'=>455.90,'shares'=>[['person'=>'dad','amount'=>0]]]]])]);
$first = $p['additions'][0]['purchase']['items'][0]['shares'][0]; $gift = $p['additions'][1]['purchase']['items'][0]['shares'][0];
ok($p['new_people'] === ['Dad'] && $first['person_id'] === null && $first['paid_by_id'] === 30 && $gift['amount_cents'] === 0 && $gift['paid_by'] === null, 'someone new is added once, and a gift has nothing to pay back', $p);
$s = $withPeople([$bag([['person'=>'Mom','amount'=>593.40,'paid_back'=>593.40,'paid_by'=>null],['person'=>'Brother','amount'=>593.40]])])['additions'][0]['purchase']['items'][0]['shares'];
ok($s[0]['paid_by'] === null && $s[0]['paid_by_id'] === null && $s[0]['paid_cents'] === 59340 && $s[1]['paid_cents'] === 0 && $s[1]['paid_by'] === null, 'paid_by null means no one was named, and a share not paid back has no payer', $s);
$shareCases = [
    [[['amount'=>5]], 'Item 1, share 1 needs "person": who it was bought for.'],
    [[['person'=>'Mom']], 'Item 1, share 1 needs "amount": their part of what it cost, or 0 for a gift.'],
    [[['person'=>'Mom','amount'=>5,'paid_back'=>6]], 'Item 1, share 1: "paid_back" can’t be more than "amount".'],
    [[['person'=>'Mom','amount'=>600],['person'=>'Dad','amount'=>600]], 'Item 1: its shares add up to more than it cost.'],
    [[['person'=>'Mom','amount'=>5],['person'=>'MOM','amount'=>5]], 'Item 1 names MOM in two shares. Give each person one share.'],
    [[['person'=>'Mom','amount'=>5,'owes'=>1]], 'Item 1, share 1: "owes" isn’t a field Fluent knows. Check its spelling.'],
    ['Mom', 'Item 1: "shares" is a list of the people it was bought for, or null.'],
];
foreach ($shareCases as [$shares, $message]) ok(($withPeople([$bag($shares)])['errors'][0]['message'] ?? null) === $message, "rule: $message", $withPeople([$bag($shares)])['errors']);
// On purchases already in Fluent, only items no one is named on yet get the file's shares, and only when their name matches.
$owned = $purchases;
$owned[0]['items'] = [['id'=>40,'position'=>1,'name'=>'Case','total_cents'=>39900,'shares'=>0]];
$owned[1]['items'] = [['id'=>41,'position'=>1,'name'=>'Paste','total_cents'=>2100,'shares'=>0],['id'=>42,'position'=>2,'name'=>'Cooler','total_cents'=>25000,'shares'=>1]];
$p = $withPeople([['store'=>'Amazon','order_ref'=>'702-1111111-1111111','date'=>'2023-03-01','total'=>399,'items'=>[['name'=>'case','total'=>399,'shares'=>[['person'=>'Mom','amount'=>399,'paid_back'=>399]]]],'payments'=>[['transaction'=>200]]]], $owned);
ok(!$p['additions'] && $p['skipped'] === 0 && count($p['links']) === 1 && $p['links'][0]['purchase_id'] === 1 && !$p['links'][0]['payments'] && $p['links'][0]['shares'] === [['item_id'=>40,'item'=>'case','person'=>'Mom','amount_cents'=>39900,'paid_cents'=>39900,'paid_by'=>'Mom','note'=>null,'person_id'=>30,'paid_by_id'=>30]], 'an order already in Fluent with its charge still learns who its items were for', $p);
$p = $withPeople([['store'=>'Amazon','order_ref'=>'702-2222222-2222222','date'=>'2023-03-02','total'=>271,'items'=>[['name'=>'Paste','total'=>21,'shares'=>[['person'=>'Brother','amount'=>21]]],['name'=>'Cooler','total'=>250,'shares'=>[['person'=>'Mom','amount'=>250]]]]]], $owned);
ok(count($p['links']) === 1 && array_column($p['links'][0]['shares'], 'item_id') === [41] && !$p['unlinked'], 'an item someone is already named on keeps its shares', $p);
$p = $withPeople([['store'=>'Amazon','order_ref'=>'702-2222222-2222222','date'=>'2023-03-02','total'=>271,'items'=>[['name'=>'Toothpaste','total'=>21,'shares'=>[['person'=>'Brother','amount'=>21]]]]]], $owned);
ok($p['skipped'] === 1 && !$p['links'] && $p['unlinked'] === [['entry'=>1,'message'=>'Item 1 of this purchase in Fluent isn’t “Toothpaste”, so who it was for isn’t added.']], 'a share never lands on an item with another name', $p);
$p = $withPeople([['store'=>'Amazon','order_ref'=>'702-1111111-1111111','date'=>'2023-03-01','total'=>399,'items'=>[['name'=>'Case','total'=>399]]]], $owned);
ok($p['skipped'] === 1 && !$p['links'] && !$p['unlinked'], 'an order already in Fluent with nothing new is skipped quietly', $p);

// Saving only what was checked
$p = $plan([$order(['payments'=>[['transaction'=>200]]])]);
$changed = $expenses; $changed[200]['linked_cents'] = 100;
ok($p['fingerprint'] !== $plan([$order(['payments'=>[['transaction'=>200]]])], $changed)['fingerprint'] && $p['fingerprint'] === $plan([$order(['payments'=>[['transaction'=>200]]])])['fingerprint'], 'the fingerprint changes when the ledger does, and only then');
