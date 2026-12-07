<?php
declare(strict_types=1);

// Works out what importing a purchases file would add, then saves exactly that. Each entry is one store order or
// receipt with its items, and its "payments" point at the expenses in your ledger that paid for it: a purchase never
// adds money on its own. An item's "shares" say who it was bought for and what they paid back. An order already in Fluent
// stays as it is, except that one with no charges linked yet gets the links the file can now make, and its items that no
// one is named on yet get the file's shares. Importing never deletes or changes anything else.
final class PurchaseImport {
    public const LIMIT = 5000;
    public const STATUSES = ['completed','pending','cancelled','returned','refunded'];
    public const ITEM_STATUSES = ['delivered','pending','cancelled','returned','refunded'];
    private const ERRORS_SHOWN = 100;
    private const ITEMS_LIMIT = 500;
    private const FIELDS = ['store','channel','order_ref','seller','date','status','total','shipping','tax','discount','refunded','original_total','original_currency','card_ending','note','items','payments','history_charge'];
    private const ITEM_FIELDS = ['name','variant','quantity','unit_price','total','list_price','status','product_ref','url','shares'];
    private const SHARE_FIELDS = ['person','amount','paid_back','paid_by','note'];
    private const PAYMENT_FIELDS = ['transaction','date','charge','amount','description'];
    private const CHARGE_FIELDS = ['category','description'];
    private const WHOLE_DIGITS = 13; // past this, an amount stops being exact as a JSON number

    /**
     * @param list<mixed> $entries the file's purchases, as decoded JSON
     * @param list<array> $purchases the person's purchases: id, store, channel, order_ref, ordered_on, total_cents, linked (how many charges it has) and items (id, position, name, total_cents and shares, how many it has)
     * @param array<int, array> $expenses the person's expenses by id: id, amount_cents, occurred_on, merchant, is_historical, account_name and linked_cents (already linked to purchases)
     * @param callable(string): list<array> $categories the person's categories with this name, compared the way the database compares names
     * @param callable(string): list<array> $people the people on the person's list with this name, compared the same way
     */
    public static function plan(array $entries, array $purchases, array $expenses, callable $categories, ?callable $people = null): array {
        $known = [];
        foreach ($purchases as $p) $known[self::key($p['store'], $p['order_ref'], $p['channel'], (string)$p['ordered_on'], (int)$p['total_cents'])] ??= ['id' => (int)$p['id'], 'linked' => (int)$p['linked'], 'items' => $p['items'] ?? []];
        // Each name the file gives is looked up once: someone already on the list, or null for someone the import adds.
        $people ??= fn(string $name) => []; $found = [];
        $lookup = function (string $name) use ($people, &$found): ?int { $key = self::fold($name); if (!array_key_exists($key, $found)) { $rows = $people($name); $found[$key] = $rows ? (int)$rows[0]['id'] : null; } return $found[$key]; };
        // What each expense still has to give, so two purchases never take the same money.
        $left = []; foreach ($expenses as $id => $t) $left[(int)$id] = (int)$t['amount_cents'] - (int)$t['linked_cents'];
        $plan = ['entries' => count($entries), 'additions' => [], 'links' => [], 'skipped' => 0, 'new_categories' => [], 'new_people' => [], 'unlinked' => [], 'errors' => []]; $seen = [];
        foreach ($entries as $index => $entry) {
            $number = $index + 1;
            try {
                $p = self::purchase($entry);
                $key = self::key($p['store'], $p['order_ref'], $p['channel'], $p['ordered_on'], $p['total_cents']);
                if (isset($seen[$key])) throw new InvalidArgumentException("Entry {$seen[$key]} is the same purchase. Each purchase can appear only once.");
                $seen[$key] = $number;
                $existing = $known[$key] ?? null;
                if ($existing !== null) {
                    // Already in Fluent: one with nothing linked gets the links the file can make now, and items no one is
                    // named on yet get the file's shares. One with nothing to add is skipped quietly.
                    [$payments, $problems] = $existing['linked'] > 0 ? [[], []] : self::payments($p, $expenses, $left);
                    $warnings = []; $shares = self::people(self::existingShares($p, $existing['items'], $warnings), $lookup, $plan['new_people']);
                    foreach ($warnings as $message) $plan['unlinked'][] = ['entry' => $number, 'message' => $message];
                    if (!$payments && !$shares) { $plan['skipped']++; continue; }
                    $plan['links'][] = ['entry' => $number, 'purchase_id' => $existing['id'], 'purchase' => self::shown($p), 'payments' => $payments, 'shares' => $shares];
                    if ($payments) foreach ($problems as $message) $plan['unlinked'][] = ['entry' => $number, 'message' => $message];
                    continue;
                }
                [$payments, $problems] = self::payments($p, $expenses, $left);
                $charge = null;
                if ($p['history_charge'] !== null) [$payments, $charge] = self::historyCharge($p, $expenses, $left, $categories);
                foreach ($p['items'] as $n => $item) $p['items'][$n]['shares'] = self::people($item['shares'], $lookup, $plan['new_people']);
                if ($charge !== null && $charge['new_category'] !== null) $plan['new_categories'][self::fold($charge['new_category'])] ??= $charge['new_category'];
                $plan['additions'][] = ['entry' => $number, 'purchase' => $p, 'payments' => $payments, 'history_charge' => $charge];
                foreach ($problems as $message) $plan['unlinked'][] = ['entry' => $number, 'message' => $message];
            } catch (InvalidArgumentException $e) {
                $plan['errors'][] = ['entry' => $number, 'message' => $e->getMessage()];
            }
        }
        $plan['new_categories'] = array_values($plan['new_categories']); $plan['new_people'] = array_values($plan['new_people']);
        $plan['error_count'] = count($plan['errors']); $plan['errors'] = array_slice($plan['errors'], 0, self::ERRORS_SHOWN);
        // Saving repeats the check and compares this, so purchases or charges that changed in between are never written over unseen.
        $plan['fingerprint'] = hash('sha256', json_encode($plan, JSON_INVALID_UTF8_SUBSTITUTE));
        return $plan;
    }

    // One database transaction: either the whole file is saved or none of it is.
    public static function save(PDO $pdo, int $userId, array $plan): array {
        $pdo->beginTransaction();
        try {
            $find = $pdo->prepare('SELECT id FROM categories WHERE user_id=? AND name=?'); $create = $pdo->prepare('INSERT INTO categories (user_id,name) VALUES (?,?)');
            $categoryIds = []; $created = 0;
            foreach ($plan['new_categories'] as $name) {
                $find->execute([$userId, $name]); $id = $find->fetchColumn();
                if ($id === false) { $create->execute([$userId, $name]); $id = $pdo->lastInsertId(); $created++; }
                $categoryIds[self::fold($name)] = (int)$id;
            }
            $purchase = $pdo->prepare('INSERT INTO purchases (user_id,store,channel,order_ref,seller,ordered_on,status,total_cents,shipping_cents,tax_cents,discount_cents,refunded_cents,original_currency,original_total_cents,card_last4,note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $item = $pdo->prepare('INSERT INTO purchase_items (purchase_id,position,name,variant,quantity,unit_price_cents,total_cents,list_price_cents,status,product_ref,url) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            $charge = $pdo->prepare("INSERT INTO transactions (user_id,type,amount_cents,occurred_on,is_historical,category_id,merchant,source,external_ref) VALUES (?,'expense',?,?,1,?,?,?,?)");
            $payment = $pdo->prepare('INSERT INTO purchase_payments (purchase_id,transaction_id,amount_cents) VALUES (?,?,?)');
            $findPerson = $pdo->prepare('SELECT id FROM people WHERE user_id=? AND name=?'); $createPerson = $pdo->prepare('INSERT INTO people (user_id,name) VALUES (?,?)');
            $peopleIds = []; $peopleAdded = 0;
            foreach ($plan['new_people'] as $name) {
                $findPerson->execute([$userId, $name]); $id = $findPerson->fetchColumn();
                if ($id === false) { $createPerson->execute([$userId, $name]); $id = $pdo->lastInsertId(); $peopleAdded++; }
                $peopleIds[self::fold($name)] = (int)$id;
            }
            $insertShare = $pdo->prepare('INSERT INTO item_shares (item_id,person_id,share_cents,paid_cents,paid_by_id,note) VALUES (?,?,?,?,?,?)');
            $share = function (int $itemId, array $s) use ($insertShare, $peopleIds): void {
                $insertShare->execute([$itemId, $s['person_id'] ?? $peopleIds[self::fold($s['person'])], $s['amount_cents'], $s['paid_cents'], $s['paid_by'] === null ? null : ($s['paid_by_id'] ?? $peopleIds[self::fold($s['paid_by'])]), $s['note']]);
            };
            $items = 0; $charges = 0; $links = 0; $shares = 0;
            foreach ($plan['additions'] as $a) {
                $p = $a['purchase'];
                $purchase->execute([$userId, $p['store'], $p['channel'], $p['order_ref'], $p['seller'], $p['ordered_on'], $p['status'], $p['total_cents'], $p['shipping_cents'], $p['tax_cents'], $p['discount_cents'], $p['refunded_cents'], $p['original_currency'], $p['original_total_cents'], $p['card_last4'], $p['note']]);
                $id = (int)$pdo->lastInsertId();
                foreach ($p['items'] as $position => $i) {
                    $item->execute([$id, $position + 1, $i['name'], $i['variant'], $i['quantity'], $i['unit_price_cents'], $i['total_cents'], $i['list_price_cents'], $i['status'], $i['product_ref'], $i['url']]); $items++;
                    $itemId = (int)$pdo->lastInsertId(); foreach ($i['shares'] as $s) { $share($itemId, $s); $shares++; }
                }
                if ($a['history_charge'] !== null) {
                    $c = $a['history_charge'];
                    $charge->execute([$userId, $c['amount_cents'], $c['occurred_on'], $c['new_category'] === null ? $c['category_id'] : $categoryIds[self::fold($c['new_category'])], $c['merchant'], $p['channel'] === 'in_store' ? 'receipt' : 'store', $c['external_ref']]);
                    $payment->execute([$id, (int)$pdo->lastInsertId(), $c['amount_cents']]); $charges++;
                }
                foreach ($a['payments'] as $pay) { $payment->execute([$id, $pay['transaction_id'], $pay['amount_cents']]); $links++; }
            }
            foreach ($plan['links'] as $l) {
                foreach ($l['payments'] as $pay) { $payment->execute([$l['purchase_id'], $pay['transaction_id'], $pay['amount_cents']]); $links++; }
                foreach ($l['shares'] as $s) { $share($s['item_id'], $s); $shares++; }
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        return ['purchases_added' => count($plan['additions']), 'items_added' => $items, 'charges_added' => $charges, 'links_added' => $links, 'purchases_linked' => count(array_filter($plan['links'], fn($l) => $l['payments'])), 'categories_added' => $created, 'people_added' => $peopleAdded, 'shares_added' => $shares];
    }

    // An entry checked field by field, in the shape the database stores.
    private static function purchase(mixed $entry): array {
        if (!is_array($entry) || (array_is_list($entry) && $entry !== [])) throw new InvalidArgumentException('This isn’t a purchase. Each entry is an object with fields like "store", "date", "total" and "items".');
        self::known($entry, self::FIELDS, '');
        foreach (['store','date','total','items'] as $field) if (!array_key_exists($field, $entry) || $entry[$field] === null) throw new InvalidArgumentException("A purchase needs \"$field\".");
        $p = [
            'store' => self::text($entry['store'], 'store', 80) ?? throw new InvalidArgumentException('"store" is the store’s name, like Amazon.'),
            'channel' => self::choice($entry['channel'] ?? 'online', 'channel', ['online','in_store']),
            'order_ref' => self::text($entry['order_ref'] ?? null, 'order_ref', 80),
            'seller' => self::text($entry['seller'] ?? null, 'seller', 120),
            'ordered_on' => self::date($entry['date'], 'date'),
            'status' => self::choice($entry['status'] ?? 'completed', 'status', self::STATUSES),
            'total_cents' => self::cents($entry['total'], 'total', true),
            'shipping_cents' => self::optionalCents($entry['shipping'] ?? null, 'shipping'),
            'tax_cents' => self::optionalCents($entry['tax'] ?? null, 'tax'),
            'discount_cents' => self::optionalCents($entry['discount'] ?? null, 'discount'),
            'refunded_cents' => self::optionalCents($entry['refunded'] ?? null, 'refunded'),
            'original_total_cents' => ($entry['original_total'] ?? null) === null ? null : self::cents($entry['original_total'], 'original_total'),
            'original_currency' => self::currency($entry['original_currency'] ?? null),
            'card_last4' => self::cardEnding($entry['card_ending'] ?? null),
            'note' => self::text($entry['note'] ?? null, 'note', 500),
        ];
        if (($p['original_total_cents'] === null) !== ($p['original_currency'] === null)) throw new InvalidArgumentException('Give "original_total" and "original_currency" together, or set both to null.');
        if ($p['refunded_cents'] !== null && $p['refunded_cents'] > $p['total_cents']) throw new InvalidArgumentException('"refunded" can’t be more than "total".');
        $items = $entry['items'];
        if (!is_array($items) || !array_is_list($items) || !$items) throw new InvalidArgumentException('"items" is a list with at least one item.');
        if (count($items) > self::ITEMS_LIMIT) throw new InvalidArgumentException('A purchase can have at most '.self::ITEMS_LIMIT.' items.');
        $p['items'] = array_map(fn($item, $n) => self::item($item, $n + 1), $items, array_keys($items));
        $payments = $entry['payments'] ?? [];
        if (!is_array($payments) || !array_is_list($payments)) throw new InvalidArgumentException('"payments" is a list of the charges that paid for this purchase, or null.');
        $p['payments'] = array_map(fn($pay, $n) => self::payment($pay, $n + 1), $payments, array_keys($payments));
        $charge = $entry['history_charge'] ?? null;
        if ($charge !== null) {
            if (!is_array($charge) || (array_is_list($charge) && $charge !== [])) throw new InvalidArgumentException('"history_charge" is an object with "category" and "description", or null.');
            self::known($charge, self::CHARGE_FIELDS, 'history_charge.');
            if ($p['payments']) throw new InvalidArgumentException('Use "history_charge" only for a purchase with no "payments". It adds the charge your statements don’t have.');
            if ($p['total_cents'] - ($p['refunded_cents'] ?? 0) <= 0) throw new InvalidArgumentException('"history_charge" needs a purchase that cost something after refunds.');
            $charge = ['category' => self::text($charge['category'] ?? null, 'history_charge.category', 60), 'description' => self::text($charge['description'] ?? null, 'history_charge.description', 120)];
        }
        $p['history_charge'] = $charge;
        return $p;
    }

    private static function item(mixed $item, int $number): array {
        if (!is_array($item) || (array_is_list($item) && $item !== [])) throw new InvalidArgumentException("Item $number isn’t an item. Each item is an object with \"name\" and \"total\".");
        self::known($item, self::ITEM_FIELDS, "item $number: ");
        foreach (['name','total'] as $field) if (!array_key_exists($field, $item) || $item[$field] === null) throw new InvalidArgumentException("Item $number needs \"$field\".");
        $url = self::text($item['url'] ?? null, 'url', 1000); $total = self::cents($item['total'], 'total', true);
        // Links open from the Purchases page, so only web addresses are allowed.
        if ($url !== null && !preg_match('#^https?://[^\s]+$#i', $url)) throw new InvalidArgumentException("Item $number: \"url\" is a web address starting with https://, or null.");
        return [
            'name' => self::text($item['name'], 'name', 255) ?? throw new InvalidArgumentException("Item $number needs \"name\"."),
            'variant' => self::text($item['variant'] ?? null, 'variant', 120),
            'quantity' => self::quantity($item['quantity'] ?? 1, $number),
            'unit_price_cents' => self::optionalCents($item['unit_price'] ?? null, 'unit_price'),
            'total_cents' => $total,
            'list_price_cents' => self::optionalCents($item['list_price'] ?? null, 'list_price'),
            'status' => self::choice($item['status'] ?? 'delivered', 'status', self::ITEM_STATUSES),
            'product_ref' => self::text($item['product_ref'] ?? null, 'product_ref', 60),
            'url' => $url,
            'shares' => self::shares($item['shares'] ?? null, $number, $total),
        ];
    }

    // Who an item was bought for: each person's part of what it cost (0 for a gift) and what they've paid back of it.
    private static function shares(mixed $shares, int $item, int $total): array {
        if ($shares === null) return [];
        if (!is_array($shares) || !array_is_list($shares)) throw new InvalidArgumentException("Item $item: \"shares\" is a list of the people it was bought for, or null.");
        $out = []; $seen = [];
        foreach ($shares as $n => $share) {
            $s = self::share($share, $item, $n + 1); $key = self::fold($s['person']);
            if (isset($seen[$key])) throw new InvalidArgumentException("Item $item names {$s['person']} in two shares. Give each person one share.");
            $seen[$key] = true; $out[] = $s;
        }
        if (array_sum(array_column($out, 'amount_cents')) > $total) throw new InvalidArgumentException("Item $item: its shares add up to more than it cost.");
        return $out;
    }

    // "paid_by" is who paid it back: the person it was for unless the file names someone else, or null when no one was named.
    private static function share(mixed $share, int $item, int $number): array {
        if (!is_array($share) || (array_is_list($share) && $share !== [])) throw new InvalidArgumentException("Item $item, share $number isn’t a share. Each one is an object with \"person\" and \"amount\".");
        self::known($share, self::SHARE_FIELDS, "item $item, share $number: ");
        $person = self::text($share['person'] ?? null, 'person', 60) ?? throw new InvalidArgumentException("Item $item, share $number needs \"person\": who it was bought for.");
        if (($share['amount'] ?? null) === null) throw new InvalidArgumentException("Item $item, share $number needs \"amount\": their part of what it cost, or 0 for a gift.");
        $amount = self::cents($share['amount'], 'amount', true);
        $paid = ($share['paid_back'] ?? null) === null ? 0 : self::cents($share['paid_back'], 'paid_back', true);
        if ($paid > $amount) throw new InvalidArgumentException("Item $item, share $number: \"paid_back\" can’t be more than \"amount\".");
        $paidBy = array_key_exists('paid_by', $share) ? self::text($share['paid_by'], 'paid_by', 60) : $person;
        return ['person' => $person, 'amount_cents' => $amount, 'paid_cents' => $paid, 'paid_by' => $paid > 0 ? $paidBy : null, 'note' => self::text($share['note'] ?? null, 'note', 255)];
    }

    // The file's shares for items of a purchase already in Fluent. Only items with no shares yet get them, matched by their
    // place in the order and their name, so a file never names someone on the wrong item.
    private static function existingShares(array $p, array $items, array &$warnings): array {
        $byPosition = []; foreach ($items as $i) $byPosition[(int)$i['position']] = $i;
        $shares = [];
        foreach ($p['items'] as $n => $item) {
            if (!$item['shares']) continue;
            $old = $byPosition[$n + 1] ?? null;
            if ($old === null || self::fold(trim((string)$old['name'])) !== self::fold($item['name'])) { $warnings[] = 'Item '.($n + 1).' of this purchase in Fluent isn’t “'.$item['name'].'”, so who it was for isn’t added.'; continue; }
            if ((int)$old['shares'] > 0) continue;
            if (array_sum(array_column($item['shares'], 'amount_cents')) > (int)$old['total_cents']) { $warnings[] = 'Item '.($n + 1).' cost '.self::money((int)$old['total_cents']).' in Fluent, less than its shares in the file, so who it was for isn’t added.'; continue; }
            foreach ($item['shares'] as $share) $shares[] = ['item_id' => (int)$old['id'], 'item' => $item['name'], ...$share];
        }
        return $shares;
    }

    // Each share names people: one already on the list (its id), or someone the import adds (null, and listed in $new).
    private static function people(array $shares, callable $lookup, array &$new): array {
        foreach ($shares as $n => $s) foreach (['person' => 'person_id', 'paid_by' => 'paid_by_id'] as $field => $id) {
            $shares[$n][$id] = $s[$field] === null ? null : $lookup($s[$field]);
            if ($s[$field] !== null && $shares[$n][$id] === null) $new[self::fold($s[$field])] ??= $s[$field];
        }
        return $shares;
    }

    // A payment names an expense by id, or by the day and amount of the charge, which a statement file gives before ids exist.
    private static function payment(mixed $pay, int $number): array {
        if (!is_array($pay) || (array_is_list($pay) && $pay !== [])) throw new InvalidArgumentException("Payment $number isn’t a payment. Each one is an object with \"transaction\", or \"date\" and \"amount\".");
        self::known($pay, self::PAYMENT_FIELDS, "payment $number: ");
        $id = $pay['transaction'] ?? null; $date = $pay['date'] ?? null;
        if (($id === null) === ($date === null)) throw new InvalidArgumentException("Payment $number needs either \"transaction\" (an id) or \"date\", not both.");
        $amount = ($pay['amount'] ?? null) === null ? null : self::cents($pay['amount'], 'amount');
        if ($id !== null) {
            if (!(is_int($id) && $id > 0) && !(is_string($id) && preg_match('/^[1-9]\d{0,17}$/', $id))) throw new InvalidArgumentException("Payment $number: \"transaction\" is the id of an expense in your ledger.");
            if (array_key_exists('charge', $pay) || array_key_exists('description', $pay)) throw new InvalidArgumentException("Payment $number: \"charge\" and \"description\" go with \"date\", not with \"transaction\".");
            return ['transaction' => (int)$id, 'date' => null, 'charge_cents' => null, 'amount_cents' => $amount, 'description' => null];
        }
        $charge = ($pay['charge'] ?? null) === null ? null : self::cents($pay['charge'], 'charge');
        if ($charge === null && $amount === null) throw new InvalidArgumentException("Payment $number needs \"amount\": how much of the charge paid for this purchase.");
        $charge ??= $amount; $amount ??= $charge;
        if ($amount > $charge) throw new InvalidArgumentException("Payment $number: \"amount\" can’t be more than \"charge\".");
        return ['transaction' => null, 'date' => self::date($date, 'date'), 'charge_cents' => $charge, 'amount_cents' => $amount, 'description' => self::text($pay['description'] ?? null, 'description', 120)];
    }

    // Each payment becomes a link to one expense. A link the ledger can't give is left out and reported, and the purchase still comes in.
    private static function payments(array $p, array $expenses, array &$left): array {
        $links = []; $problems = [];
        foreach ($p['payments'] as $n => $pay) {
            if ($pay['transaction'] !== null) {
                $id = $pay['transaction'];
                if (!isset($expenses[$id])) { $problems[] = "Transaction $id isn’t one of your expenses, so it isn’t linked."; continue; }
                $cents = $pay['amount_cents'] ?? $left[$id];
            } else {
                $id = self::findCharge($pay, $expenses, $left, array_column($links, 'transaction_id'));
                if ($id === null) { $problems[] = 'No expense of '.self::money($pay['charge_cents']).' on '.self::day($pay['date']).' with '.self::money($pay['amount_cents']).' still unlinked, so it isn’t linked. Import that charge first, or link it later on the Purchases page.'; continue; }
                $cents = $pay['amount_cents'];
            }
            if (in_array($id, array_column($links, 'transaction_id'), true)) { $problems[] = "Transaction $id is listed twice for this purchase, so it’s linked once."; continue; }
            if ($cents <= 0 || $cents > $left[$id]) { $problems[] = "Transaction $id has only ".self::money(max(0, $left[$id])).' left to link, so it isn’t linked.'; continue; }
            $left[$id] -= $cents;
            $links[] = self::link($id, $cents, $expenses[$id]);
        }
        return [$links, $problems];
    }

    // The charge a payment describes: an expense on that day for that amount that still has the money to give. When the
    // file names it, a charge with that description goes first; otherwise the oldest one does.
    private static function findCharge(array $pay, array $expenses, array $left, array $taken): ?int {
        $found = []; $named = [];
        foreach ($expenses as $id => $t) {
            $id = (int)$id;
            if ((string)$t['occurred_on'] !== $pay['date'] || (int)$t['amount_cents'] !== $pay['charge_cents'] || $left[$id] < $pay['amount_cents'] || in_array($id, $taken, true)) continue;
            $found[] = $id;
            if ($pay['description'] !== null && self::fold(trim((string)$t['merchant'])) === self::fold($pay['description'])) $named[] = $id;
        }
        return $named ? min($named) : ($found ? min($found) : null);
    }

    // An order older than your statements has no charge to link, so the file can add one that doesn't change balances.
    // A matching one from an earlier import (the purchase was deleted and imported again) is linked instead of added twice.
    private static function historyCharge(array $p, array $expenses, array &$left, callable $categories): array {
        $cents = $p['total_cents'] - ($p['refunded_cents'] ?? 0); $merchant = $p['history_charge']['description'] ?? $p['store'];
        foreach ($expenses as $id => $t) {
            $id = (int)$id;
            if ((int)$t['is_historical'] && (string)$t['occurred_on'] === $p['ordered_on'] && (int)$t['amount_cents'] === $cents && $left[$id] === $cents && self::fold(trim((string)$t['merchant'])) === self::fold($merchant)) {
                $left[$id] = 0;
                return [[self::link($id, $cents, $expenses[$id])], null];
            }
        }
        $category = $p['history_charge']['category']; $categoryId = null; $new = null;
        if ($category !== null) { $matches = $categories($category); if ($matches) $categoryId = (int)$matches[0]['id']; else $new = $category; }
        return [[], ['amount_cents' => $cents, 'occurred_on' => $p['ordered_on'], 'merchant' => $merchant, 'category' => $category, 'category_id' => $categoryId, 'new_category' => $new, 'external_ref' => $p['order_ref']]];
    }

    private static function link(int $id, int $cents, array $t): array {
        return ['transaction_id' => $id, 'amount_cents' => $cents, 'transaction_cents' => (int)$t['amount_cents'], 'occurred_on' => (string)$t['occurred_on'], 'merchant' => $t['merchant'], 'account_name' => $t['account_name'] ?? null];
    }

    // What the review shows for a purchase that's already in Fluent: it goes by its priciest item that wasn't cancelled, as the Purchases page does.
    private static function shown(array $p): array {
        $kept = array_values(array_filter($p['items'], fn($i) => $i['status'] !== 'cancelled')) ?: $p['items'];
        $main = array_reduce($kept, fn($best, $i) => $best === null || $i['total_cents'] > $best['total_cents'] ? $i : $best);
        return ['store' => $p['store'], 'order_ref' => $p['order_ref'], 'ordered_on' => $p['ordered_on'], 'total_cents' => $p['total_cents'], 'channel' => $p['channel'], 'items' => [['name' => $main['name']]], 'item_count' => count($p['items'])];
    }

    // The same order: its number at that store, or for a receipt without one, the same store, day and total.
    private static function key(string $store, ?string $ref, string $channel, string $date, int $cents): string {
        $ref = $ref === null ? null : trim($ref);
        return self::fold(trim($store)).'|'.($ref !== null && $ref !== '' ? 'ref|'.self::fold($ref) : "$channel|$date|$cents");
    }

    private static function known(array $object, array $fields, string $where): void {
        foreach (array_keys($object) as $field) if (!in_array($field, $fields, true)) throw new InvalidArgumentException(ucfirst("$where\"$field\" isn’t a field Fluent knows. Check its spelling."));
    }

    private static function choice(mixed $value, string $field, array $choices): string {
        if (!in_array($value, $choices, true)) throw new InvalidArgumentException("\"$field\" is ".self::series(array_map(fn($c) => "\"$c\"", $choices)).'.');
        return $value;
    }

    private static function date(mixed $value, string $field): string {
        $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (!$date || $date->format('Y-m-d') !== $value || $value < '1900-01-01' || $value > '2100-12-31') throw new InvalidArgumentException("\"$field\" is a real day, written like 2026-11-05.");
        return $value;
    }

    // Exact to the cent. A JSON number like 45.5 arrives as a float, so it has to print back as itself with two decimals.
    private static function cents(mixed $value, string $field, bool $zero = false): int {
        $text = match (true) {
            is_int($value) => (string)$value,
            is_float($value) => (float)sprintf('%.2f', $value) === $value ? sprintf('%.2f', $value) : '',
            is_string($value) => trim($value),
            default => '',
        };
        if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $text, $parts)) throw new InvalidArgumentException("\"$field\" is a ".($zero ? '' : 'positive ')."number with up to two decimals, like 48.62.");
        $whole = ltrim($parts[1], '0');
        if (strlen($whole) > self::WHOLE_DIGITS) throw new InvalidArgumentException("\"$field\" is too large.");
        $cents = (int)$whole * 100 + (int)str_pad($parts[2] ?? '', 2, '0');
        if ($cents === 0 && !$zero) throw new InvalidArgumentException("\"$field\" has to be more than zero.");
        return $cents;
    }

    private static function optionalCents(mixed $value, string $field): ?int { return $value === null ? null : self::cents($value, $field, true); }

    private static function quantity(mixed $value, int $number): string {
        $text = match (true) { is_int($value) => (string)$value, is_float($value) => rtrim(rtrim(sprintf('%.3f', $value), '0'), '.'), is_string($value) => trim($value), default => '' };
        if (is_float($value) && (float)$text !== $value) $text = '';
        if (!preg_match('/^\d{1,7}(?:\.\d{1,3})?$/', $text) || (float)$text <= 0) throw new InvalidArgumentException("Item $number: \"quantity\" is a number more than zero, with up to three decimals.");
        return $text;
    }

    private static function currency(mixed $value): ?string {
        if ($value === null) return null;
        if (!is_string($value) || !preg_match('/^[A-Za-z]{3}$/', trim($value))) throw new InvalidArgumentException('"original_currency" is a three-letter code like USD, or null.');
        return strtoupper(trim($value));
    }

    private static function cardEnding(mixed $value): ?string {
        if ($value === null) return null;
        if (is_int($value)) $value = str_pad((string)$value, 4, '0', STR_PAD_LEFT);
        if (!is_string($value) || !preg_match('/^\d{4}$/', trim($value))) throw new InvalidArgumentException('"card_ending" is the card’s last four digits, like "1234", or null.');
        return trim($value);
    }

    private static function text(mixed $value, string $field, int $limit): ?string {
        if ($value === null) return null;
        if (!is_string($value)) throw new InvalidArgumentException("\"$field\" is text, or null to leave it empty.");
        $value = trim($value);
        if ($value === '') return null;
        if (preg_match_all('/./su', $value) > $limit) throw new InvalidArgumentException("\"$field\" can be at most $limit characters.");
        return $value;
    }

    private static function money(int $cents): string { return '$'.number_format($cents / 100, 2); }
    private static function day(string $date): string { return DateTimeImmutable::createFromFormat('!Y-m-d', $date)->format('j M Y'); }
    // Names compare the way the database compares them: without case or accents.
    private static function fold(string $text): string {
        if (class_exists('Normalizer')) $text = preg_replace('/\p{Mn}+/u', '', Normalizer::normalize($text, Normalizer::FORM_D) ?: $text) ?? $text;
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }
    private static function series(array $items): string { return count($items) < 2 ? implode('', $items) : implode(', ', array_slice($items, 0, -1)).' or '.end($items); }
}
