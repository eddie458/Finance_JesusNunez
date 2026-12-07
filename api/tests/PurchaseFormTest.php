<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/PurchaseForm.php';

function ok(bool $passed, string $name, mixed $detail = null): void { if (!$passed) throw new RuntimeException("$name failed: " . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); echo "✓ $name\n"; }
function problem(callable $work): ?string { try { $work(); return null; } catch (InvalidArgumentException | DomainException $e) { return $e->getMessage(); } }

// A form as the Purchases page sends it.
$form = fn(array $more = []) => [...['store' => '  Walmart ', 'channel' => 'in_store', 'order_ref' => '', 'ordered_on' => '2026-11-28', 'status' => 'completed', 'total_cents' => 51230, 'shipping_cents' => null, 'discount_cents' => null, 'card_last4' => '', 'note' => ' ', 'items' => [
    ['name' => 'Leche', 'quantity' => 2, 'unit_price_cents' => 3150, 'total_cents' => 6300, 'status' => 'delivered'],
    ['name' => 'Detergente', 'quantity' => '1', 'total_cents' => 44930],
]], ...$more];

// 1. The form, checked
$p = PurchaseForm::input($form());
ok($p['store'] === 'Walmart' && $p['order_ref'] === null && $p['note'] === null && $p['card_last4'] === null && $p['total_cents'] === 51230, 'text is trimmed and empty fields are left empty', $p);
ok($p['items'][0]['quantity'] === '2' && $p['items'][1]['quantity'] === '1' && $p['items'][1]['status'] === 'delivered' && $p['items'][1]['id'] === null, 'items keep their order, with quantities as the database stores them', $p['items']);
ok(PurchaseForm::input($form(['total_cents' => '51230']))['total_cents'] === 51230 && PurchaseForm::input($form(['items' => [['name' => 'Kilo', 'quantity' => 0.535, 'total_cents' => 4810]]]))['items'][0]['quantity'] === '0.535', 'amounts can come as digits and quantities with decimals');
$bad = fn(array $more) => problem(fn() => PurchaseForm::input($form($more)));
ok($bad(['store' => ' ']) === 'Enter the store’s name.', 'a purchase needs a store');
ok($bad(['ordered_on' => '2026-02-30']) === 'Enter the day of the purchase.', 'and a real day');
ok($bad(['items' => []]) === 'Add at least one item.', 'and an item');
ok($bad(['items' => [['name' => 'X', 'total_cents' => 100], ['name' => '  ', 'total_cents' => 100]]]) === 'Item 2 needs a name.', 'each item has a name');
ok($bad(['items' => [['name' => 'X']]]) === 'Enter item 1’s amount, like 129.00.', 'and an amount');
ok($bad(['items' => [['name' => 'X', 'quantity' => 0, 'total_cents' => 100]]]) === 'Item 1’s quantity is a number more than zero, with up to three decimals.', 'and a quantity above zero');
ok($bad(['total_cents' => -5]) === 'The total has to be an amount of zero or more.' && $bad(['total_cents' => 12.5]) === 'The total has to be an amount of zero or more.', 'amounts are whole cents, zero or more');
ok($bad(['refunded_cents' => 60000]) === 'What was refunded can’t be more than the total.', 'a refund fits in the total');
ok($bad(['card_last4' => '12a4']) === 'A card ending is its last four digits, like 1234.', 'a card ending is four digits');
ok($bad(['original_currency' => 'USD']) !== null && $bad(['original_total_cents' => 4862]) !== null && PurchaseForm::input($form(['original_currency' => 'usd', 'original_total_cents' => 4862]))['original_currency'] === 'USD', 'another currency comes with its amount');
ok($bad(['items' => [['name' => 'X', 'total_cents' => 100, 'url' => 'javascript:alert(1)']]]) === 'Item 1’s link is a web address starting with https://.', 'links are web addresses');
ok($bad(['items' => [['id' => 7, 'name' => 'X', 'total_cents' => 100], ['id' => '7', 'name' => 'Y', 'total_cents' => 100]]]) === 'Item 2 is listed twice.', 'an item appears once');
ok($bad(['channel' => 'phone']) === 'Choose whether it was bought online or in a store.' && $bad(['status' => 'lost']) === 'Choose the purchase’s status.', 'choices come from the lists');

// 2. A test database shaped like Fluent's
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec("CREATE TABLE transactions (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, type TEXT NOT NULL, amount_cents INTEGER NOT NULL, occurred_on TEXT NOT NULL, is_historical INTEGER NOT NULL DEFAULT 0, merchant TEXT, source TEXT, refund_of_id INTEGER REFERENCES transactions(id) ON DELETE SET NULL)");
$pdo->exec("CREATE TABLE purchases (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, store TEXT NOT NULL COLLATE NOCASE, channel TEXT NOT NULL, order_ref TEXT COLLATE NOCASE, seller TEXT, ordered_on TEXT NOT NULL, status TEXT NOT NULL, total_cents INTEGER NOT NULL, shipping_cents INTEGER, tax_cents INTEGER, discount_cents INTEGER, refunded_cents INTEGER, original_currency TEXT, original_total_cents INTEGER, card_last4 TEXT, note TEXT, UNIQUE (user_id, store, order_ref))");
$pdo->exec("CREATE TABLE purchase_items (id INTEGER PRIMARY KEY, purchase_id INTEGER NOT NULL REFERENCES purchases(id) ON DELETE CASCADE, position INTEGER NOT NULL, name TEXT NOT NULL, variant TEXT, quantity TEXT NOT NULL, unit_price_cents INTEGER, total_cents INTEGER NOT NULL, list_price_cents INTEGER, status TEXT NOT NULL, product_ref TEXT, url TEXT, UNIQUE (purchase_id, position))");
$pdo->exec("CREATE TABLE purchase_payments (purchase_id INTEGER NOT NULL REFERENCES purchases(id) ON DELETE CASCADE, transaction_id INTEGER NOT NULL REFERENCES transactions(id) ON DELETE CASCADE, amount_cents INTEGER NOT NULL, PRIMARY KEY (purchase_id, transaction_id))");
$pdo->exec("CREATE TABLE item_shares (id INTEGER PRIMARY KEY, item_id INTEGER NOT NULL REFERENCES purchase_items(id) ON DELETE CASCADE, person_id INTEGER NOT NULL, share_cents INTEGER NOT NULL, paid_cents INTEGER NOT NULL DEFAULT 0)");
$pdo->exec("CREATE TABLE attachments (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, item_id INTEGER REFERENCES purchase_items(id) ON DELETE CASCADE, transaction_id INTEGER REFERENCES transactions(id) ON DELETE CASCADE, sha256 TEXT)");
$pdo->exec("INSERT INTO transactions (id,user_id,type,amount_cents,occurred_on,merchant) VALUES (10,1,'expense',51230,'2026-11-28','WALMART'),(11,1,'income',50000,'2026-11-28','Payroll'),(12,2,'expense',9900,'2026-11-28','Someone else’s'),(13,1,'expense',20000,'2026-11-29','Amazon')");

// The purchase as the API lists it: MySQL sends numbers as strings, so this does too.
$strings = fn(array $row) => array_map(fn($v) => $v === null ? null : (string)$v, $row);
$load = function (int $id) use ($pdo, $strings): array {
    $p = $strings($pdo->query("SELECT * FROM purchases WHERE id=$id")->fetch());
    $p['items'] = array_map(function ($i) use ($pdo, $strings) { $i = $strings($i); $i['shares'] = array_map($strings, $pdo->query("SELECT * FROM item_shares WHERE item_id={$i['id']} ORDER BY id")->fetchAll()); return $i; }, $pdo->query("SELECT * FROM purchase_items WHERE purchase_id=$id ORDER BY position")->fetchAll());
    $p['payments'] = array_map($strings, $pdo->query("SELECT pp.*, t.source, t.is_historical FROM purchase_payments pp JOIN transactions t ON t.id=pp.transaction_id WHERE pp.purchase_id=$id ORDER BY t.occurred_on, t.id")->fetchAll());
    return $p;
};
$links = fn(int $id) => $pdo->query("SELECT transaction_id, amount_cents FROM purchase_payments WHERE purchase_id=$id ORDER BY transaction_id")->fetchAll(PDO::FETCH_KEY_PAIR);

// 3. Adding one
$walmart = PurchaseForm::create($pdo, 1, PurchaseForm::input($form()), 10);
$saved = $load($walmart);
ok($saved['store'] === 'Walmart' && array_column($saved['items'], 'name') === ['Leche', 'Detergente'] && array_column($saved['items'], 'position') === ['1', '2'], 'a purchase is saved with its items in order', $saved);
ok($links($walmart) === [10 => 51230], 'and linked to the charge that paid for it', $links($walmart));
ok(problem(fn() => PurchaseForm::create($pdo, 1, PurchaseForm::input($form()), 10)) === 'That charge is already linked in full to other purchases.' && $pdo->query('SELECT COUNT(*) FROM purchases')->fetchColumn() === 1, 'a charge with nothing left isn’t linked again, and nothing is saved');
ok(problem(fn() => PurchaseForm::create($pdo, 1, PurchaseForm::input($form()), 11)) === 'Choose one of your expenses as the charge that paid for it.' && problem(fn() => PurchaseForm::create($pdo, 1, PurchaseForm::input($form()), 12)) !== null, 'only one’s own expenses can be linked');
$small = PurchaseForm::create($pdo, 1, PurchaseForm::input($form(['store' => 'Amazon', 'channel' => 'online', 'order_ref' => '701-1', 'total_cents' => 15000, 'items' => [['name' => 'Cable', 'total_cents' => 15000]]])), 13);
ok($links($small) === [13 => 15000], 'a charge bigger than the purchase gives it only what it cost', $links($small));
$twice = PurchaseForm::create($pdo, 1, PurchaseForm::input($form(['store' => 'AMAZON', 'channel' => 'online', 'order_ref' => '701-2', 'total_cents' => 9000, 'items' => [['name' => 'Funda', 'total_cents' => 9000]]])), 13);
ok($links($twice) === [13 => 5000], 'and the next purchase gets what the charge has left', $links($twice));
ok(problem(fn() => PurchaseForm::create($pdo, 1, PurchaseForm::input($form(['store' => 'amazon', 'order_ref' => '701-1'])))) === 'You already have a purchase from amazon with order number 701-1.', 'an order number is used once per store, whatever its capitals');
ok(is_int(PurchaseForm::create($pdo, 1, PurchaseForm::input($form()))), 'a receipt without an order number can repeat, as two visits can cost the same');

// 4. Changing one: rename, reorder, add, and take out an item that someone had a share of and a photo
$pdo->exec("INSERT INTO purchase_items (id,purchase_id,position,name,quantity,total_cents,status) VALUES (900,$walmart,3,'Juguete','1',2000,'delivered')");
$pdo->exec("INSERT INTO item_shares (item_id,person_id,share_cents,paid_cents) VALUES (900,1,2000,0)");
$pdo->exec("INSERT INTO attachments (user_id,item_id,sha256) VALUES (1,900,'aa')");
$before = $load($walmart); [$leche, $detergente] = $before['items'];
$pdo->exec("INSERT INTO item_shares (item_id,person_id,share_cents,paid_cents) VALUES ({$detergente['id']},2,20000,20000)");
$before = $load($walmart);
$edit = $form(['store' => 'Walmart Express', 'note' => 'Para la casa', 'items' => [
    ['id' => (int)$detergente['id'], 'name' => 'Detergente líquido', 'quantity' => 1, 'total_cents' => 44930, 'status' => 'delivered'],
    ['name' => 'Pan', 'quantity' => 1, 'total_cents' => 4500],
    ['id' => $leche['id'], 'name' => 'Leche', 'quantity' => 2, 'unit_price_cents' => 3150, 'total_cents' => 6300, 'status' => 'returned'],
]]);
$plan = PurchaseForm::plan($pdo, 1, $before, PurchaseForm::input($edit));
ok($plan['removed_items'] === [900] && $plan['history'] === null, 'the plan says which items go', $plan);
PurchaseForm::update($pdo, 1, $plan);
$after = $load($walmart);
ok($after['store'] === 'Walmart Express' && $after['note'] === 'Para la casa' && array_column($after['items'], 'name') === ['Detergente líquido', 'Pan', 'Leche'] && array_column($after['items'], 'position') === ['1', '2', '3'], 'the purchase and its items change, in the form’s order', $after);
ok($after['items'][0]['id'] === $detergente['id'] && count($after['items'][0]['shares']) === 1 && $after['items'][2]['status'] === 'returned', 'a kept item keeps its id and who it was for', $after['items']);
ok($pdo->query('SELECT COUNT(*) FROM item_shares WHERE item_id=900')->fetchColumn() === 0 && $pdo->query('SELECT COUNT(*) FROM attachments WHERE item_id=900')->fetchColumn() === 0, 'an item taken out takes its share and photo with it');
ok($links($walmart) === [10 => 51230], 'and the charge stays linked');

// 5. What a change can't do
$now = $load($walmart); $items = array_map(fn($i) => ['id' => (int)$i['id'], 'name' => $i['name'], 'quantity' => $i['quantity'], 'total_cents' => (int)$i['total_cents'], 'status' => $i['status']], $now['items']);
$try = fn(array $more) => problem(fn() => PurchaseForm::plan($pdo, 1, $now, PurchaseForm::input($form(['items' => $items, ...$more]))));
$cheaper = $items; $cheaper[0]['total_cents'] = 15000;
ok($try(['items' => $cheaper]) === 'Item 1 was bought for other people, and their shares add up to $200.00, more than its new amount. Change who it was for first.', 'an item can’t cost less than the shares of it');
ok($try(['total_cents' => 40000]) === 'The charges linked to this purchase add up to $512.30, more than its new total. Unlink one first.', 'the total can’t drop below the charges linked to it');
$stranger = $items; $stranger[1]['id'] = 999;
ok($try(['items' => $stranger]) === 'Item 2 isn’t part of this purchase anymore. Close the form and try again.', 'an item of another purchase can’t be changed here');
ok(problem(fn() => PurchaseForm::update($pdo, 1, PurchaseForm::plan($pdo, 1, $load($twice), PurchaseForm::input($form(['store' => 'Amazon', 'order_ref' => '701-1', 'total_cents' => 9000, 'items' => [['name' => 'Funda', 'total_cents' => 9000]]]))))) === 'You already have a purchase from Amazon with order number 701-1.', 'a change can’t take another order’s number');

// 6. An old order and the history entry its import added
$pdo->exec("INSERT INTO purchases (id,user_id,store,channel,order_ref,ordered_on,status,total_cents,refunded_cents) VALUES (50,1,'Mercado Libre','online','2000123','2019-05-04','completed',80000,NULL),(51,1,'Liverpool','in_store',NULL,'2018-01-02','completed',30000,NULL),(52,1,'Sears','in_store',NULL,'2018-02-02','completed',30000,NULL),(53,1,'Sears','in_store',NULL,'2018-02-02','completed',10000,NULL)");
$pdo->exec("INSERT INTO purchase_items (purchase_id,position,name,quantity,total_cents,status) VALUES (50,1,'Bocina','1',80000,'delivered'),(51,1,'Saco','1',30000,'delivered'),(52,1,'Reloj','1',30000,'delivered'),(53,1,'Pila','1',10000,'delivered')");
$pdo->exec("INSERT INTO transactions (id,user_id,type,amount_cents,occurred_on,is_historical,merchant,source) VALUES (60,1,'expense',80000,'2019-05-04',1,'Mercado Libre','store'),(61,1,'expense',25000,'2018-01-02',1,'Liverpool','receipt'),(62,1,'expense',40000,'2018-02-02',1,'Sears','receipt')");
$pdo->exec("INSERT INTO purchase_payments VALUES (50,60,80000),(51,61,25000),(52,62,30000),(53,62,10000)");
$pdo->exec("INSERT INTO attachments (user_id,transaction_id,sha256) VALUES (1,60,'bb')");
$old = fn(int $id, array $more) => PurchaseForm::input($form(['store' => 'x', 'items' => [['id' => (int)$load($id)['items'][0]['id'], 'name' => $load($id)['items'][0]['name'], 'total_cents' => $more['total_cents'] ?? (int)$load($id)['total_cents']]], ...$more]));
$change = function (int $id, array $more) use ($pdo, $load, $old) { $plan = PurchaseForm::plan($pdo, 1, $load($id), $old($id, $more)); PurchaseForm::update($pdo, 1, $plan); return $plan; };
$entry = fn(int $id) => $pdo->query("SELECT amount_cents, occurred_on FROM transactions WHERE id=$id")->fetch() ?: null;
$plan = $change(50, ['total_cents' => 85000, 'ordered_on' => '2019-05-06']);
ok($plan['history'] === ['transaction_id' => 60, 'cents' => 85000, 'occurred_on' => '2019-05-06'] && $entry(60) === ['amount_cents' => 85000, 'occurred_on' => '2019-05-06'] && $links(50) === [60 => 85000], 'its history entry follows the order’s new day and cost', [$plan['history'], $entry(60), $links(50)]);
$plan = $change(50, ['total_cents' => 85000, 'ordered_on' => '2019-05-06', 'refunded_cents' => 85000, 'status' => 'refunded']);
ok($plan['history']['cents'] === 0 && $entry(60) === null && $links(50) === [] && $pdo->query('SELECT COUNT(*) FROM attachments WHERE transaction_id=60')->fetchColumn() === 0, 'refunded in full, the order cost nothing, so its history entry goes', [$plan['history'], $entry(60)]);
$plan = $change(51, ['total_cents' => 31000, 'ordered_on' => '2018-01-03']);
ok($plan['history'] === null && $entry(61) === ['amount_cents' => 25000, 'occurred_on' => '2018-01-02'], 'one that no longer matches the order is left as it is', [$plan['history'], $entry(61)]);
$plan = $change(52, ['total_cents' => 30000, 'ordered_on' => '2018-02-03']);
ok($plan['history'] === null && $entry(62) === ['amount_cents' => 40000, 'occurred_on' => '2018-02-02'], 'and so is one that pays for another order too', [$plan['history'], $entry(62)]);

echo "All purchase form checks passed.\n";
