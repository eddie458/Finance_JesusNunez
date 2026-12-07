<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/Rules.php';

function ok(bool $passed, string $name, mixed $detail = null): void { if (!$passed) throw new RuntimeException("$name failed: " . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); echo "✓ $name\n"; }

// Which rule names a line.
$rule = fn(int $id, ?int $account, string $pattern, ?int $transfer = null) => ['id' => $id, 'account_id' => $account, 'pattern' => $pattern, 'transfer_account_id' => $transfer];
$rules = [$rule(1, null, 'OXXO'), $rule(2, null, 'oxxo gas'), $rule(3, 5, 'OXXO'), $rule(4, 6, 'oxxo gas estación'), $rule(5, null, 'Café Punta'), $rule(6, null, 'TRASPASO', 5), $rule(7, null, 'oxxo')];
$best = fn(int $account, string $text) => Rules::best($rules, $account, $text)['id'] ?? null;
ok($best(9, 'CONSUMO OXXO GAS CENTRO') === 2, 'the longest text the line contains wins');
ok($best(5, 'CONSUMO OXXO CENTRO') === 3 && $best(9, 'CONSUMO OXXO CENTRO') === 1, 'a rule for the account comes before one for every account, then the oldest');
ok($best(5, 'OXXO GAS ESTACION 4') === 2 && $best(6, 'OXXO GAS ESTACION 4') === 4, 'a rule for another account is ignored');
ok($best(9, 'cafe   punta del sol') === 5, 'case, accents and runs of spaces don’t matter');
ok($best(5, 'TRASPASO A CUENTA') === null && $best(9, 'TRASPASO A CUENTA') === 6, 'a rule that moves money into an account says nothing about that account’s own lines');
ok($best(9, 'SPEI') === null, 'a line no rule names has none');

// A rule from a form.
$problem = function (array $given) { try { Rules::input($given); return null; } catch (InvalidArgumentException $e) { return $e->getMessage(); } };
ok(Rules::input(['pattern' => '  OXXO   GAS ', 'merchant' => 'Oxxo Gas', 'category_id' => '11', 'account_id' => '']) === ['pattern' => 'OXXO GAS', 'merchant' => 'Oxxo Gas', 'category_id' => 11, 'transfer_account_id' => null, 'account_id' => null], 'a form’s rule is tidied');
ok($problem(['pattern' => 'ab', 'merchant' => 'X']) === 'Give at least three letters or digits of the bank’s text to look for.', 'the text to look for is at least three characters');
ok($problem(['pattern' => 'SPEI', 'category_id' => 3, 'transfer_account_id' => 5]) === 'A move between your accounts has no category. Give a category or the other account, not both.', 'a rule is a category or a transfer, not both');
ok($problem(['pattern' => 'SPEI']) === 'Say what the text means: a name, a category, or the account the money moves to or from.', 'a rule has to say something');
ok($problem(['pattern' => 'SPEI', 'transfer_account_id' => 5, 'account_id' => 5]) === 'A move goes to a different account than the one the rule is for.', 'a transfer goes to another account');
ok($problem(['pattern' => 'SPEI', 'category_id' => 'x']) === 'Choose an account or category from the list.', 'ids are numbers');

// A rules file.
$accountRows = [['id' => 5, 'name' => 'Santander Debit'], ['id' => 6, 'name' => 'NU Cajitas']];
$categoryRows = [['id' => 11, 'name' => 'Car & Transportation'], ['id' => 12, 'name' => 'Entertainment']];
// The database compares names without regard to case or accents, so the stand-ins do too.
$named = fn(array $rows) => fn(string $name) => array_values(array_filter($rows, fn($r) => Rules::fold($r['name']) === Rules::fold($name)));
$plan = fn(mixed $file, array $have = [], array $cards = []) => Rules::plan(json_decode(json_encode($file), true), $named($accountRows), $named($categoryRows), $have, $cards);
$messages = fn(array $p) => array_map(fn($e) => ($e['list'] ?? '-') . ':' . ($e['entry'] ?? '-') . ' ' . $e['message'], $p['errors']);
$file = ['format' => 'fluent-rules', 'version' => 1, 'rules' => [
    ['contains' => 'OXXO GAS', 'merchant' => 'Oxxo Gas', 'category' => 'car & transportation'],
    ['contains' => 'STEAM', 'category' => 'Videojuegos'],
    ['contains' => 'NETFLIX', 'merchant' => 'Netflix', 'category' => 'VIDEOJUEGOS'],
    ['contains' => 'CAJITA', 'merchant' => 'To Cajita', 'account' => 'santander debit', 'transfer' => 'NU Cajitas'],
    ['contains' => 'OXXO', 'merchant' => 'Oxxo'],
], 'cards' => [['account' => 'Santander Debit', 'last4' => '1234', 'label' => 'Debit card', 'from' => '2023-01-01', 'until' => null], ['account' => 'NU Cajitas', 'last4' => '9999']]];
$p = $plan($file, [['account_id' => null, 'pattern' => 'oxxo']], [['account_id' => 6, 'last4' => '9999']]);
ok(!$p['errors'] && count($p['rules']) === 4 && $p['skipped_rules'] === 1 && count($p['cards']) === 1 && $p['skipped_cards'] === 1, 'a file adds what Fluent doesn’t have and skips what it does', $p);
ok($p['rules'][0]['category_id'] === 11 && $p['rules'][0]['category'] === 'Car & Transportation' && $p['new_categories'] === ['Videojuegos'] && $p['rules'][2]['category'] === 'Videojuegos', 'existing categories are found, and a new one is listed once', $p);
ok($p['rules'][3]['account_id'] === 5 && $p['rules'][3]['transfer_account_id'] === 6 && $p['rules'][3]['category_id'] === null, 'a rule can move money between two accounts', $p['rules'][3]);
ok($p['cards'][0] === ['entry' => 1, 'account_id' => 5, 'account' => 'Santander Debit', 'last4' => '1234', 'label' => 'Debit card', 'active_from' => '2023-01-01', 'active_until' => null], 'a card names the account it spends from', $p['cards']);
ok($plan($file, [['account_id' => null, 'pattern' => 'oxxo']], [['account_id' => 6, 'last4' => '9999']])['fingerprint'] === $p['fingerprint'], 'checking the same file again gives the same answer');

$bad = $plan(['rules' => [
    ['contains' => 'ab', 'merchant' => 'X'], ['contains' => 'SPEI', 'account' => 'Savings', 'merchant' => 'X'], ['contains' => 'SPEI', 'category' => 'Fees', 'transfer' => 'NU Cajitas'],
    ['contains' => 'SPEI'], ['contains' => 'SPEI', 'merchant' => 'X', 'memo' => 1], ['contains' => 'cajita', 'account' => 'NU Cajitas', 'transfer' => 'NU Cajitas'], ['contains' => 'NETFLIX', 'merchant' => 'A'], ['contains' => 'netflix', 'merchant' => 'B'],
], 'cards' => [['account' => 'NU Cajitas', 'last4' => 1234], ['account' => 'NU Cajitas', 'last4' => '1234', 'from' => '2026-02-01', 'until' => '2026-01-01'], ['account' => 'NU Cajitas', 'last4' => '4321'], ['account' => 'nu cajitas', 'last4' => '4321'], ['last4' => '5555']]]);
ok($messages($bad) === [
    'rules:1 "contains" is at least three letters or digits of the bank’s text.',
    'rules:2 You have no account named "Savings". Add it on the Accounts page, or fix the name.',
    'rules:3 A move between your accounts has no category. Give a category or the other account, not both.',
    'rules:4 Say what the text means: a name, a category, or the account the money moves to or from.',
    'rules:5 "memo" isn’t a field Fluent knows. Check its spelling.',
    'rules:6 A move goes to a different account than the one the rule is for.',
    'rules:8 Rule 7 already looks for this text.',
    'cards:1 "last4" is the card’s last four digits, written as text like "1234".',
    'cards:2 "from" comes after "until".',
    'cards:4 Card 3 is this card too.',
    'cards:5 "account" names the account the card spends from.',
], 'each problem is named with its rule or card', $messages($bad));
ok($messages($plan([1, 2])) === ['-:- A rules file is an object with "rules", "cards" or both.'] && $messages($plan(['format' => 'fluent-transactions', 'rules' => []])) === ['-:- This isn’t a Fluent rules file.']
    && $messages($plan(['version' => 2, 'rules' => [['contains' => 'abc', 'merchant' => 'x']]])) === ['-:- This rules file comes from a newer version of Fluent.'] && $messages($plan(['rules' => [], 'cards' => null])) === ['-:- This file has no rules or cards.'], 'a file that isn’t a rules file adds nothing');

// Saving.
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT)');
$db->exec('CREATE TABLE merchant_rules (id INTEGER PRIMARY KEY, user_id INTEGER, account_id INTEGER, pattern TEXT, merchant TEXT, category_id INTEGER, transfer_account_id INTEGER)');
$db->exec('CREATE TABLE account_cards (id INTEGER PRIMARY KEY, user_id INTEGER, account_id INTEGER, last4 TEXT, label TEXT, active_from TEXT, active_until TEXT)');
$db->exec("INSERT INTO categories (id,user_id,name) VALUES (11,7,'Car & Transportation'),(12,7,'Entertainment')");
ok(Rules::save($db, 7, $p) === ['rules_added' => 4, 'cards_added' => 1, 'categories_added' => 1], 'saving adds the rules, cards and new category');
$saved = $db->query('SELECT r.pattern, r.account_id, r.merchant, c.name AS category, r.transfer_account_id FROM merchant_rules r LEFT JOIN categories c ON c.id=r.category_id ORDER BY r.id')->fetchAll();
ok(array_column($saved, 'category') === ['Car & Transportation', 'Videojuegos', 'Videojuegos', null] && $saved[3]['transfer_account_id'] === 6 && $saved[3]['account_id'] === 5, 'rules point at their categories, old and new', $saved);
ok($db->query('SELECT account_id, last4, label, active_from, active_until FROM account_cards')->fetchAll() === [['account_id' => 5, 'last4' => '1234', 'label' => 'Debit card', 'active_from' => '2023-01-01', 'active_until' => null]], 'cards are saved', $db->query('SELECT * FROM account_cards')->fetchAll());

echo "All rules tests passed.\n";
