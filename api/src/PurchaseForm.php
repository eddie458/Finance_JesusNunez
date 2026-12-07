<?php
declare(strict_types=1);

// A purchase added or changed by hand: a store order or a receipt, with its items. Like an imported one, it never adds
// money on its own: a new one can be linked to the expense that paid for it, and that expense stays as it is. Changing a
// purchase keeps each item's shares and photos, and an item taken out takes them with it. The history entry an import
// added for an old order follows the order's day and cost, as long as it still matches them.
final class PurchaseForm {
    public const STATUSES = ['completed', 'pending', 'cancelled', 'returned', 'refunded'];
    public const ITEM_STATUSES = ['delivered', 'pending', 'cancelled', 'returned', 'refunded'];
    public const ITEMS_LIMIT = 500;
    private const LARGEST = 999_999_999_999_999; // cents: far past any real purchase, and still exact everywhere
    private const INSERT_ITEM = 'INSERT INTO purchase_items (purchase_id,position,name,variant,quantity,unit_price_cents,total_cents,list_price_cents,status,product_ref,url) VALUES (?,?,?,?,?,?,?,?,?,?,?)';

    /** The form's purchase, checked, in the shape the database stores. Amounts come in whole cents. */
    public static function input(array $b): array {
        $p = [
            'store' => self::text($b['store'] ?? null, 80, 'The store’s name') ?? throw new InvalidArgumentException('Enter the store’s name.'),
            'channel' => self::choice($b['channel'] ?? 'online', ['online', 'in_store'], 'Choose whether it was bought online or in a store.'),
            'order_ref' => self::text($b['order_ref'] ?? null, 80, 'The order number'),
            'seller' => self::text($b['seller'] ?? null, 120, 'The seller'),
            'ordered_on' => self::date($b['ordered_on'] ?? null),
            'status' => self::choice($b['status'] ?? 'completed', self::STATUSES, 'Choose the purchase’s status.'),
            'total_cents' => self::cents($b['total_cents'] ?? null, 'the total') ?? throw new InvalidArgumentException('Enter the total, like 512.30.'),
            'shipping_cents' => self::cents($b['shipping_cents'] ?? null, 'the shipping'),
            'tax_cents' => self::cents($b['tax_cents'] ?? null, 'the tax'),
            'discount_cents' => self::cents($b['discount_cents'] ?? null, 'the discount'),
            'refunded_cents' => self::cents($b['refunded_cents'] ?? null, 'what was refunded'),
            'original_currency' => self::currency($b['original_currency'] ?? null),
            'original_total_cents' => self::cents($b['original_total_cents'] ?? null, 'the amount in the other currency'),
            'card_last4' => self::card($b['card_last4'] ?? null),
            'note' => self::text($b['note'] ?? null, 500, 'The note'),
        ];
        if ($p['refunded_cents'] !== null && $p['refunded_cents'] > $p['total_cents']) throw new InvalidArgumentException('What was refunded can’t be more than the total.');
        if (($p['original_currency'] === null) !== ($p['original_total_cents'] === null) || $p['original_total_cents'] === 0) throw new InvalidArgumentException('Give the amount in the other currency and its three-letter code together, like 48.62 and USD, or neither.');
        $items = $b['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || !$items) throw new InvalidArgumentException('Add at least one item.');
        if (count($items) > self::ITEMS_LIMIT) throw new InvalidArgumentException('A purchase can have at most '.self::ITEMS_LIMIT.' items.');
        $p['items'] = []; $ids = [];
        foreach ($items as $n => $item) {
            $i = self::item($item, $n + 1);
            if ($i['id'] !== null) {
                if (isset($ids[$i['id']])) throw new InvalidArgumentException('Item '.($n + 1).' is listed twice.');
                $ids[$i['id']] = true;
            }
            $p['items'][] = $i;
        }
        return $p;
    }

    /** Saves a new purchase. Given the expense that paid for it, it links as much of it as the purchase cost and the expense has left. */
    public static function create(PDO $pdo, int $userId, array $p, ?int $chargeId = null): int {
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO purchases (user_id,store,channel,order_ref,seller,ordered_on,status,total_cents,shipping_cents,tax_cents,discount_cents,refunded_cents,original_currency,original_total_cents,card_last4,note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$userId, ...self::row($p)]);
            $id = (int)$pdo->lastInsertId();
            $item = $pdo->prepare(self::INSERT_ITEM);
            foreach ($p['items'] as $n => $i) $item->execute([$id, $n + 1, ...self::itemRow($i)]);
            if ($chargeId !== null) {
                $s = $pdo->prepare("SELECT t.amount_cents-COALESCE((SELECT SUM(pp.amount_cents) FROM purchase_payments pp WHERE pp.transaction_id=t.id),0) FROM transactions t WHERE t.id=? AND t.user_id=? AND t.type='expense'");
                $s->execute([$chargeId, $userId]); $left = $s->fetchColumn();
                if ($left === false) throw new DomainException('Choose one of your expenses as the charge that paid for it.', 404);
                if ((int)$left <= 0) throw new DomainException('That charge is already linked in full to other purchases.', 409);
                $cents = min((int)$left, $p['total_cents']);
                if ($cents > 0) $pdo->prepare('INSERT INTO purchase_payments (purchase_id,transaction_id,amount_cents) VALUES (?,?,?)')->execute([$id, $chargeId, $cents]);
            }
            $pdo->commit();
            return $id;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw self::duplicate($e, $p);
        }
    }

    /**
     * What saving the form over a purchase would do, checked against what the purchase already has: who its items were
     * for, the charges linked to it and the history entry its import added. $old is the purchase as the API lists it.
     */
    public static function plan(PDO $pdo, int $userId, array $old, array $p): array {
        $items = []; foreach ($old['items'] ?? [] as $i) $items[(int)$i['id']] = $i;
        foreach ($p['items'] as $n => $i) {
            if ($i['id'] === null) continue;
            $was = $items[$i['id']] ?? throw new InvalidArgumentException('Item '.($n + 1).' isn’t part of this purchase anymore. Close the form and try again.');
            $shared = array_sum(array_map(fn($s) => (int)$s['share_cents'], $was['shares'] ?? []));
            if ($i['total_cents'] < $shared) throw new InvalidArgumentException('Item '.($n + 1).' was bought for other people, and their shares add up to '.self::money($shared).', more than its new amount. Change who it was for first.');
        }
        $removed = array_values(array_diff(array_keys($items), array_filter(array_column($p['items'], 'id'))));
        // The history entry an import added for an old order, when nothing else uses it and it still matches the order.
        $s = $pdo->prepare("SELECT t.id, t.amount_cents, t.occurred_on, pp.amount_cents AS linked_cents FROM purchase_payments pp JOIN transactions t ON t.id=pp.transaction_id AND t.user_id=? WHERE pp.purchase_id=? AND t.source IN ('store','receipt') AND t.is_historical=1 AND NOT EXISTS (SELECT 1 FROM purchase_payments o WHERE o.transaction_id=t.id AND o.purchase_id<>pp.purchase_id) AND NOT EXISTS (SELECT 1 FROM transactions r WHERE r.refund_of_id=t.id)");
        $s->execute([$userId, (int)$old['id']]); $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        $wasNet = (int)$old['total_cents'] - (int)($old['refunded_cents'] ?? 0);
        $history = null;
        if (count($rows) === 1 && (int)$rows[0]['amount_cents'] === $wasNet && (int)$rows[0]['linked_cents'] === $wasNet) {
            $h = $rows[0];
            $history = ['transaction_id' => (int)$h['id'], 'cents' => $p['total_cents'] - ($p['refunded_cents'] ?? 0), 'occurred_on' => (string)$h['occurred_on'] === (string)$old['ordered_on'] ? $p['ordered_on'] : (string)$h['occurred_on']];
        }
        $linked = array_sum(array_map(fn($pay) => $history !== null && (int)$pay['transaction_id'] === $history['transaction_id'] ? 0 : (int)$pay['amount_cents'], $old['payments'] ?? []));
        if ($linked + ($history['cents'] ?? 0) > $p['total_cents']) throw new InvalidArgumentException('The charges linked to this purchase add up to '.self::money($linked).', more than its new total. Unlink one first.');
        return ['id' => (int)$old['id'], 'purchase' => $p, 'removed_items' => $removed, 'history' => $history];
    }

    /** Saves what plan() worked out, in one database transaction. */
    public static function update(PDO $pdo, int $userId, array $plan): void {
        $p = $plan['purchase']; $id = $plan['id']; $gone = $plan['removed_items'];
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE purchases SET store=?,channel=?,order_ref=?,seller=?,ordered_on=?,status=?,total_cents=?,shipping_cents=?,tax_cents=?,discount_cents=?,refunded_cents=?,original_currency=?,original_total_cents=?,card_last4=?,note=? WHERE id=? AND user_id=?')->execute([...self::row($p), $id, $userId]);
            if ($gone) $pdo->prepare('DELETE FROM purchase_items WHERE purchase_id=? AND id IN ('.implode(',', array_fill(0, count($gone), '?')).')')->execute([$id, ...$gone]);
            // The kept items step out of the way first, so no two ever hold the same place while they move.
            $pdo->prepare('UPDATE purchase_items SET position=position+'.self::ITEMS_LIMIT.' WHERE purchase_id=?')->execute([$id]);
            $change = $pdo->prepare('UPDATE purchase_items SET position=?,name=?,variant=?,quantity=?,unit_price_cents=?,total_cents=?,list_price_cents=?,status=?,product_ref=?,url=? WHERE id=? AND purchase_id=?');
            $add = $pdo->prepare(self::INSERT_ITEM);
            foreach ($p['items'] as $n => $i) {
                if ($i['id'] === null) $add->execute([$id, $n + 1, ...self::itemRow($i)]);
                else $change->execute([$n + 1, ...self::itemRow($i), $i['id'], $id]);
            }
            $h = $plan['history'];
            if ($h !== null && $h['cents'] > 0) {
                $pdo->prepare('UPDATE transactions SET amount_cents=?, occurred_on=? WHERE id=? AND user_id=?')->execute([$h['cents'], $h['occurred_on'], $h['transaction_id'], $userId]);
                $pdo->prepare('UPDATE purchase_payments SET amount_cents=? WHERE purchase_id=? AND transaction_id=?')->execute([$h['cents'], $id, $h['transaction_id']]);
            } elseif ($h !== null) {
                // Refunded in full, the old order cost nothing, so its history entry goes.
                $pdo->prepare('DELETE FROM transactions WHERE id=? AND user_id=?')->execute([$h['transaction_id'], $userId]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw self::duplicate($e, $p);
        }
    }

    /** An id from a form: a whole number above zero, or nothing. */
    public static function id(mixed $value, string $message): ?int {
        if ($value === null || $value === '') return null;
        if (is_int($value) && $value > 0) return $value;
        if (is_string($value) && preg_match('/^[1-9]\d{0,17}$/', $value)) return (int)$value;
        throw new InvalidArgumentException($message);
    }

    private static function item(mixed $item, int $n): array {
        if (!is_array($item) || (array_is_list($item) && $item !== [])) throw new InvalidArgumentException("Item $n isn’t an item.");
        $url = self::text($item['url'] ?? null, 1000, "Item {$n}’s link");
        // Links open from the Purchases page, so only web addresses are allowed.
        if ($url !== null && !preg_match('#^https?://\S+$#i', $url)) throw new InvalidArgumentException("Item {$n}’s link is a web address starting with https://.");
        return [
            'id' => self::id($item['id'] ?? null, "Item $n isn’t part of this purchase."),
            'name' => self::text($item['name'] ?? null, 255, "Item {$n}’s name") ?? throw new InvalidArgumentException("Item $n needs a name."),
            'variant' => self::text($item['variant'] ?? null, 120, "Item {$n}’s variant"),
            'quantity' => self::quantity($item['quantity'] ?? 1, $n),
            'unit_price_cents' => self::cents($item['unit_price_cents'] ?? null, "item {$n}’s price each"),
            'total_cents' => self::cents($item['total_cents'] ?? null, "item {$n}’s amount") ?? throw new InvalidArgumentException("Enter item {$n}’s amount, like 129.00."),
            'list_price_cents' => self::cents($item['list_price_cents'] ?? null, "item {$n}’s price before discount"),
            'status' => self::choice($item['status'] ?? 'delivered', self::ITEM_STATUSES, "Choose a status for item $n."),
            'product_ref' => self::text($item['product_ref'] ?? null, 60, "Item {$n}’s product number"),
            'url' => $url,
        ];
    }

    // The database keeps one purchase per order number at a store.
    private static function duplicate(Throwable $e, array $p): Throwable {
        $unique = $e instanceof PDOException && (str_contains($e->getMessage(), 'uq_purchases_order') || str_contains($e->getMessage(), 'purchases.order_ref'));
        return $unique ? new DomainException("You already have a purchase from {$p['store']} with order number {$p['order_ref']}.", 409) : $e;
    }

    private static function row(array $p): array {
        return [$p['store'], $p['channel'], $p['order_ref'], $p['seller'], $p['ordered_on'], $p['status'], $p['total_cents'], $p['shipping_cents'], $p['tax_cents'], $p['discount_cents'], $p['refunded_cents'], $p['original_currency'], $p['original_total_cents'], $p['card_last4'], $p['note']];
    }

    private static function itemRow(array $i): array {
        return [$i['name'], $i['variant'], $i['quantity'], $i['unit_price_cents'], $i['total_cents'], $i['list_price_cents'], $i['status'], $i['product_ref'], $i['url']];
    }

    // Whole cents, zero or more. The form sends numbers; a string of digits is read the same way.
    private static function cents(mixed $value, string $what): ?int {
        if ($value === null || $value === '') return null;
        if (is_string($value) && preg_match('/^\d{1,15}$/', trim($value))) $value = (int)trim($value);
        if (is_float($value) && is_finite($value) && floor($value) === $value && $value >= 0 && $value <= self::LARGEST) $value = (int)$value;
        if (!is_int($value) || $value < 0) throw new InvalidArgumentException(ucfirst($what).' has to be an amount of zero or more.');
        if ($value > self::LARGEST) throw new InvalidArgumentException(ucfirst($what).' is too large.');
        return $value;
    }

    private static function quantity(mixed $value, int $n): string {
        $text = match (true) { is_int($value) => (string)$value, is_float($value) => rtrim(rtrim(sprintf('%.3f', $value), '0'), '.'), is_string($value) => trim($value), default => '' };
        if (is_float($value) && (float)$text !== $value) $text = '';
        if (!preg_match('/^\d{1,7}(?:\.\d{1,3})?$/', $text) || (float)$text <= 0) throw new InvalidArgumentException("Item {$n}’s quantity is a number more than zero, with up to three decimals.");
        return $text;
    }

    private static function date(mixed $value): string {
        $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (!$date || $date->format('Y-m-d') !== $value || $value < '1900-01-01' || $value > '2100-12-31') throw new InvalidArgumentException('Enter the day of the purchase.');
        return $value;
    }

    private static function choice(mixed $value, array $choices, string $message): string {
        if (!in_array($value, $choices, true)) throw new InvalidArgumentException($message);
        return $value;
    }

    private static function card(mixed $value): ?string {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || !preg_match('/^\d{4}$/', trim($value))) throw new InvalidArgumentException('A card ending is its last four digits, like 1234.');
        return trim($value);
    }

    private static function currency(mixed $value): ?string {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || !preg_match('/^[A-Za-z]{3}$/', trim($value))) throw new InvalidArgumentException('The other currency is a three-letter code, like USD.');
        return strtoupper(trim($value));
    }

    private static function text(mixed $value, int $limit, string $what): ?string {
        if ($value === null) return null;
        if (!is_string($value)) throw new InvalidArgumentException("$what is text.");
        $value = trim($value);
        if ($value === '') return null;
        if (preg_match_all('/./su', $value) > $limit) throw new InvalidArgumentException("$what can be at most $limit characters.");
        return $value;
    }

    private static function money(int $cents): string { return '$'.number_format($cents / 100, 2); }
}
