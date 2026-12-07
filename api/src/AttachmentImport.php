<?php
declare(strict_types=1);

// Works out what attaching a folder of files would do, then does it. The folder holds attachments.json, which lists each
// file and what it belongs to: a purchase or some of its items, a transaction, or a bank statement. A statement Fluent
// doesn't have yet is added from the balances its entry gives. Saving adds only those statements; the browser then sends
// each file to the places the plan found, one request each. A file already attached to a place is skipped there, and a
// file Fluent already keeps is linked without being sent again. Nothing is changed or deleted.
final class AttachmentImport {
    public const FORMAT = 'fluent-attachments';
    public const LIMIT = 5000;
    private const ERRORS_SHOWN = 100;
    private const FIELDS = ['file', 'sha256', 'size', 'kind', 'note', 'purchase', 'item', 'transaction', 'statement'];
    private const PURCHASE_FIELDS = ['store', 'order_ref', 'date', 'total', 'channel'];
    private const ITEM_FIELDS = ['position', 'product_ref', 'name'];
    private const TRANSACTION_FIELDS = ['date', 'amount', 'type', 'description'];
    private const STATEMENT_FIELDS = ['account', 'period_start', 'period_end', 'opening', 'closing'];
    private const WHOLE_DIGITS = 13; // past this, an amount stops being exact as a JSON number

    /**
     * @param list<mixed> $entries the file's attachments, as decoded JSON, each with the sha256 and size the browser read from its file (null when the folder doesn't have it)
     * @param list<array> $purchases the person's purchases: id, store, channel, order_ref, ordered_on, total_cents and items (id, position, name, product_ref)
     * @param list<array> $statements the person's statements: id, account_id, period_start, period_end, opening_balance_cents and closing_balance_cents
     * @param callable(string): list<array> $accounts the person's accounts with this name (id, name), compared the way the database compares names
     * @param callable(array): list<array> $transactions the person's transactions with ['id' => …], or ['date' => …, 'amount_cents' => …]: id, type, amount_cents, occurred_on, merchant
     * @param list<array> $attached what's attached already: the column of the place it's attached to (purchase_id, item_id, transaction_id or statement_id), that place's id, and the file's sha256
     * @param list<string> $stored the sha256 of every file Fluent keeps for the person
     */
    public static function plan(array $entries, array $purchases, array $statements, callable $accounts, callable $transactions, array $attached, array $stored): array {
        $byRef = []; $byDay = [];
        foreach ($purchases as $p) {
            $store = self::fold(trim((string)$p['store']));
            $ref = trim((string)($p['order_ref'] ?? ''));
            if ($ref !== '') $byRef[$store . '|' . self::fold($ref)][] = $p;
            $byDay[$store . '|' . $p['ordered_on'] . '|' . (int)$p['total_cents']][] = $p;
        }
        $statementAt = []; foreach ($statements as $s) $statementAt[(int)$s['account_id'] . '|' . $s['period_end']] = $s;
        $have = []; foreach ($attached as $a) $have[$a['column'] . '|' . (int)$a['id'] . '|' . $a['sha256']] = true;
        $kept = array_fill_keys($stored, true);
        $found = []; // each account name the file gives is looked up once
        $account = function (string $name) use ($accounts, &$found): ?array { $key = self::fold($name); if (!array_key_exists($key, $found)) $found[$key] = $accounts($name)[0] ?? null; return $found[$key]; };
        $plan = ['entries' => count($entries), 'uploads' => [], 'attached' => 0, 'new_statements' => [], 'warnings' => [], 'errors' => []];
        $seen = []; $adding = [];
        foreach ($entries as $index => $entry) {
            $number = $index + 1;
            try {
                if (!is_array($entry) || ($entry && array_is_list($entry))) throw new InvalidArgumentException('Each attachment is an object with a "file" and the place it goes.');
                self::known($entry, self::FIELDS, '');
                $file = self::file($entry['file'] ?? null);
                $sha = $entry['sha256'] ?? null; $size = $entry['size'] ?? null;
                if ($sha === null) throw new InvalidArgumentException("The folder you chose has no file \"$file\".");
                if (!is_string($sha) || !preg_match('/^[0-9a-f]{64}$/', $sha) || !is_int($size)) throw new InvalidArgumentException("Fluent couldn’t read \"$file\".");
                if ($size < 1) throw new InvalidArgumentException("\"$file\" is empty.");
                if ($size > Attachments::MAX_BYTES) throw new InvalidArgumentException("\"$file\" is larger than " . (Attachments::MAX_BYTES >> 20) . ' MB.');
                $kind = $entry['kind'] ?? null;
                if ($kind !== null && !in_array($kind, Attachments::KINDS, true)) throw new InvalidArgumentException('"kind" is one of ' . implode(', ', Attachments::KINDS) . ', or null.');
                $note = self::text($entry['note'] ?? null, 'note', 255);
                $places = array_values(array_filter(['purchase', 'transaction', 'statement'], fn($key) => ($entry[$key] ?? null) !== null));
                if (count($places) !== 1) throw new InvalidArgumentException('Give each file one "purchase", "transaction" or "statement" to go with.');
                if (($entry['item'] ?? null) !== null && $places[0] !== 'purchase') throw new InvalidArgumentException('"item" chooses items of the purchase, so it needs a "purchase".');
                [$targets, $label] = match ($places[0]) {
                    'purchase' => self::purchaseTargets($entry['purchase'], $entry['item'] ?? null, $byRef, $byDay),
                    'transaction' => self::transactionTarget($entry['transaction'], $transactions),
                    'statement' => self::statementTarget($entry['statement'], $account, $statementAt, $adding, $plan, $number),
                };
                $kind ??= Attachments::DEFAULT_KINDS[$targets[0]['column']];
                $left = [];
                foreach ($targets as $target) {
                    $key = $target['column'] . '|' . ($target['id'] ?? 'new' . $target['new']) . '|' . $sha;
                    if (isset($seen[$key])) throw new InvalidArgumentException("Entry {$seen[$key]} already puts this file in the same place.");
                    $seen[$key] = $number;
                    if (isset($have[$key])) { $plan['attached']++; continue; }
                    $left[] = $target;
                }
                if ($left) $plan['uploads'][] = ['entry' => $number, 'file' => $file, 'sha256' => $sha, 'size' => $size, 'stored' => isset($kept[$sha]), 'kind' => $kind, 'note' => $note, 'label' => $label, 'targets' => $left];
            } catch (InvalidArgumentException $e) {
                $plan['errors'][] = ['entry' => $number, 'message' => $e->getMessage()];
            }
        }
        // What will be sent: each file Fluent doesn't keep yet, once, however many places it goes.
        $sending = []; $places = 0; $kinds = [];
        foreach ($plan['uploads'] as $u) {
            if (!$u['stored']) $sending[$u['sha256']] = $u['size'];
            $places += count($u['targets']); $kinds[$u['kind']] = ($kinds[$u['kind']] ?? 0) + count($u['targets']);
        }
        $plan['files_to_send'] = count($sending); $plan['bytes_to_send'] = array_sum($sending); $plan['places'] = $places; $plan['by_kind'] = $kinds;
        $plan['error_count'] = count($plan['errors']); $plan['errors'] = array_slice($plan['errors'], 0, self::ERRORS_SHOWN);
        // Saving repeats the check and compares this, so statements or files that changed in between are never written over unseen.
        $plan['fingerprint'] = hash('sha256', json_encode($plan, JSON_INVALID_UTF8_SUBSTITUTE));
        return $plan;
    }

    // Adds the statements the plan found missing, all or none, and returns every upload with the ids of the places it goes.
    public static function save(PDO $pdo, int $userId, array $plan): array {
        $ids = [];
        $pdo->beginTransaction();
        try {
            $add = $pdo->prepare('INSERT INTO statements (user_id,account_id,period_start,period_end,opening_balance_cents,closing_balance_cents) VALUES (?,?,?,?,?,?)');
            foreach ($plan['new_statements'] as $n => $s) { $add->execute([$userId, $s['account_id'], $s['period_start'], $s['period_end'], $s['opening_balance_cents'], $s['closing_balance_cents']]); $ids[$n] = (int)$pdo->lastInsertId(); }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $uploads = array_map(fn($u) => [...$u, 'targets' => array_map(fn($t) => isset($t['new']) ? ['column' => 'statement_id', 'id' => $ids[$t['new']]] : $t, $u['targets'])], $plan['uploads']);
        return ['statements_added' => count($ids), 'uploads' => $uploads];
    }

    private static function purchaseTargets(mixed $given, mixed $item, array $byRef, array $byDay): array {
        if (!is_array($given) || !$given || array_is_list($given)) throw new InvalidArgumentException('"purchase" is an object with the "store" and its "order_ref", or its "date" and "total".');
        self::known($given, self::PURCHASE_FIELDS, 'purchase.');
        $store = self::text($given['store'] ?? null, 'purchase.store', 120) ?? throw new InvalidArgumentException('"purchase.store" names the store.');
        $ref = self::text($given['order_ref'] ?? null, 'purchase.order_ref', 120);
        if ($ref !== null) {
            $rows = $byRef[self::fold($store) . '|' . self::fold($ref)] ?? [];
            $where = "with order $ref";
        } else {
            $date = self::date($given['date'] ?? null, 'purchase.date'); $total = self::cents($given['total'] ?? null, 'purchase.total', true);
            $rows = $byDay[self::fold($store) . "|$date|$total"] ?? [];
            $channel = $given['channel'] ?? null;
            if ($channel !== null && !in_array($channel, ['online', 'in_store'], true)) throw new InvalidArgumentException('"purchase.channel" is "online" or "in_store".');
            if ($channel !== null) $rows = array_values(array_filter($rows, fn($p) => $p['channel'] === $channel));
            $where = 'from ' . self::day($date) . ' for ' . self::money($total);
            if (count($rows) > 1) throw new InvalidArgumentException(count($rows) . " $store purchases are $where. Give the one you mean by its \"order_ref\".");
        }
        if (!$rows) throw new InvalidArgumentException("There’s no $store purchase $where in Fluent. Import the purchase first.");
        $p = $rows[0]; $label = trim($p['store']) . ' · ' . ($ref !== null ? $ref : self::day((string)$p['ordered_on']));
        if ($item === null) return [[['column' => 'purchase_id', 'id' => (int)$p['id']]], $label];
        if (!is_array($item) || !$item || array_is_list($item)) throw new InvalidArgumentException('"item" is an object with the item’s "position", "product_ref" or "name".');
        self::known($item, self::ITEM_FIELDS, 'item.');
        $by = array_values(array_filter(self::ITEM_FIELDS, fn($key) => ($item[$key] ?? null) !== null));
        if (count($by) !== 1) throw new InvalidArgumentException('Choose items by one of "position", "product_ref" or "name".');
        $items = $p['items'] ?? [];
        if ($by[0] === 'position') {
            $position = $item['position'];
            if (!is_int($position) || $position < 1) throw new InvalidArgumentException('"item.position" is the item’s place in the purchase, counting from 1.');
            $matches = array_filter($items, fn($i) => (int)$i['position'] === $position); $what = "no item $position";
        } else {
            $value = self::text($item[$by[0]], "item.{$by[0]}", 255) ?? throw new InvalidArgumentException("\"item.{$by[0]}\" can’t be empty.");
            $matches = array_filter($items, fn($i) => self::fold(trim((string)($i[$by[0]] ?? ''))) === self::fold($value)); $what = $by[0] === 'name' ? "no item named \"$value\"" : "no item $value";
        }
        if (!$matches) throw new InvalidArgumentException("The $label purchase has $what.");
        return [array_values(array_map(fn($i) => ['column' => 'item_id', 'id' => (int)$i['id']], $matches)), $label];
    }

    private static function transactionTarget(mixed $given, callable $transactions): array {
        if (is_int($given)) {
            if ($given < 1) throw new InvalidArgumentException('"transaction" is a transaction’s id, or an object with its "date" and "amount".');
            $rows = $transactions(['id' => $given]);
            if (!$rows) throw new InvalidArgumentException("There’s no transaction $given in your ledger.");
        } else {
            if (!is_array($given) || !$given || array_is_list($given)) throw new InvalidArgumentException('"transaction" is a transaction’s id, or an object with its "date" and "amount".');
            self::known($given, self::TRANSACTION_FIELDS, 'transaction.');
            $date = self::date($given['date'] ?? null, 'transaction.date'); $amount = self::cents($given['amount'] ?? null, 'transaction.amount');
            $type = $given['type'] ?? null;
            if ($type !== null && !in_array($type, ['expense', 'income', 'transfer'], true)) throw new InvalidArgumentException('"transaction.type" is "expense", "income" or "transfer".');
            $description = self::text($given['description'] ?? null, 'transaction.description', 255);
            $rows = array_values(array_filter($transactions(['date' => $date, 'amount_cents' => $amount]), fn($t) => $type === null || $t['type'] === $type));
            if (count($rows) > 1 && $description !== null) $rows = array_values(array_filter($rows, fn($t) => str_contains(self::fold((string)($t['merchant'] ?? '')), self::fold($description))));
            $what = self::day($date) . ' for ' . self::money($amount);
            if (!$rows) throw new InvalidArgumentException("There’s no transaction on $what in your ledger.");
            if (count($rows) > 1) throw new InvalidArgumentException(count($rows) . " transactions are on $what. Give the one you mean by its id.");
        }
        $t = $rows[0];
        return [[['column' => 'transaction_id', 'id' => (int)$t['id']]], self::day((string)$t['occurred_on']) . ' · ' . (trim((string)($t['merchant'] ?? '')) ?: ucfirst((string)$t['type']))];
    }

    // A statement Fluent has gets the file. One it doesn't is added, so the entry has to give its closing balance.
    private static function statementTarget(mixed $given, callable $account, array $statementAt, array &$adding, array &$plan, int $number): array {
        if (!is_array($given) || !$given || array_is_list($given)) throw new InvalidArgumentException('"statement" is an object with the "account", "period_end" and "closing" balance.');
        self::known($given, self::STATEMENT_FIELDS, 'statement.');
        $name = self::text($given['account'] ?? null, 'statement.account', 100) ?? throw new InvalidArgumentException('"statement.account" names one of your accounts.');
        $a = $account($name) ?? throw new InvalidArgumentException("You have no account named \"$name\". Add it on the Accounts page, or fix the name.");
        $end = self::date($given['period_end'] ?? null, 'statement.period_end');
        $start = ($given['period_start'] ?? null) === null ? null : self::date($given['period_start'], 'statement.period_start');
        if ($start !== null && $start > $end) throw new InvalidArgumentException('"statement.period_start" comes after its "period_end".');
        $opening = ($given['opening'] ?? null) === null ? null : self::signedCents($given['opening'], 'statement.opening');
        $closing = ($given['closing'] ?? null) === null ? null : self::signedCents($given['closing'], 'statement.closing');
        $key = (int)$a['id'] . "|$end"; $label = "{$a['name']} · " . self::day($end);
        if (isset($statementAt[$key])) {
            $s = $statementAt[$key];
            if ($closing !== null && (int)$s['closing_balance_cents'] !== $closing) $plan['warnings'][] = ['entry' => $number, 'message' => "Your $label statement closed at " . self::money((int)$s['closing_balance_cents']) . ', and this entry says ' . self::money($closing) . '. The file goes with yours, which stays as it is.'];
            return [[['column' => 'statement_id', 'id' => (int)$s['id']]], $label];
        }
        if (isset($adding[$key])) {
            $other = $plan['new_statements'][$adding[$key]];
            if (($closing !== null && $closing !== $other['closing_balance_cents']) || ($opening !== null && $other['opening_balance_cents'] !== null && $opening !== $other['opening_balance_cents'])) throw new InvalidArgumentException("Entry {$other['entry']} adds this statement with other balances.");
            return [[['column' => 'statement_id', 'new' => $adding[$key]]], $label];
        }
        if ($closing === null) throw new InvalidArgumentException("\"statement.closing\" is needed to add the $label statement.");
        $adding[$key] = count($plan['new_statements']);
        $plan['new_statements'][] = ['entry' => $number, 'account_id' => (int)$a['id'], 'account' => $a['name'], 'period_start' => $start, 'period_end' => $end, 'opening_balance_cents' => $opening, 'closing_balance_cents' => $closing];
        return [[['column' => 'statement_id', 'new' => $adding[$key]]], $label];
    }

    // A path inside the chosen folder. The server never opens it: the browser finds the file by it.
    private static function file(mixed $value): string {
        if (!is_string($value) || trim($value) === '') throw new InvalidArgumentException('"file" is the path of a file in the folder, like "receipts/0001.jpg".');
        $path = str_replace('\\', '/', trim($value));
        if (str_starts_with($path, '/') || preg_match('#(^|/)\.\.?(/|$)#', $path) || preg_match_all('/./su', $path) > 500) throw new InvalidArgumentException("\"$path\" isn’t a path inside the folder. Write it like \"receipts/0001.jpg\".");
        return $path;
    }

    private static function known(array $object, array $fields, string $where): void {
        foreach (array_keys($object) as $field) if (!in_array($field, $fields, true)) throw new InvalidArgumentException("\"$where$field\" isn’t a field Fluent knows. Check its spelling.");
    }
    private static function date(mixed $value, string $field): string {
        $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (!$date || $date->format('Y-m-d') !== $value || $value < '1900-01-01' || $value > '2100-12-31') throw new InvalidArgumentException("\"$field\" is a real day, written like 2026-11-05.");
        return $value;
    }
    private static function cents(mixed $value, string $field, bool $zero = false): int {
        $text = match (true) {
            is_int($value) => (string)$value,
            is_float($value) => (float)sprintf('%.2f', $value) === $value ? sprintf('%.2f', $value) : '',
            is_string($value) => trim($value),
            default => '',
        };
        if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $text, $parts)) throw new InvalidArgumentException("\"$field\" is a " . ($zero ? '' : 'positive ') . 'number with up to two decimals, like 48.62.');
        $whole = ltrim($parts[1], '0');
        if (strlen($whole) > self::WHOLE_DIGITS) throw new InvalidArgumentException("\"$field\" is too large.");
        $cents = (int)$whole * 100 + (int)str_pad($parts[2] ?? '', 2, '0');
        if ($cents === 0 && !$zero) throw new InvalidArgumentException("\"$field\" has to be more than zero.");
        return $cents;
    }
    // A balance, which can be below zero.
    private static function signedCents(mixed $value, string $field): int {
        $negative = (is_int($value) || is_float($value)) ? $value < 0 : (is_string($value) && str_starts_with(trim($value), '-'));
        if ($negative) $value = is_string($value) ? substr(trim($value), 1) : -$value;
        try { $cents = self::cents($value, $field, true); } catch (InvalidArgumentException) { throw new InvalidArgumentException("\"$field\" is a number with up to two decimals, like 1520.75 or -80.00."); }
        return $negative ? -$cents : $cents;
    }
    private static function text(mixed $value, string $field, int $limit): ?string {
        if ($value === null) return null;
        if (!is_string($value)) throw new InvalidArgumentException("\"$field\" is text, or null to leave it empty.");
        $value = trim($value);
        if ($value === '') return null;
        if (preg_match_all('/./su', $value) > $limit) throw new InvalidArgumentException("\"$field\" can be at most $limit characters.");
        return $value;
    }
    private static function money(int $cents): string { return ($cents < 0 ? '−$' : '$') . number_format(abs($cents) / 100, 2); }
    private static function day(string $date): string { $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date); return $day ? $day->format('j M Y') : $date; }
    // Names compare the way the database compares them: without regard to case or accents.
    private static function fold(string $text): string {
        if (class_exists('Normalizer')) $text = preg_replace('/\p{Mn}+/u', '', Normalizer::normalize($text, Normalizer::FORM_D) ?: $text) ?? $text;
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }
}
