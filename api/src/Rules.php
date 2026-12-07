<?php
declare(strict_types=1);

// Rules say what a bank line's text means: the merchant to call it and its category, or the account of yours the money
// moved to or from. Cards say which account a card ending spends from. Both also come in from a rules file: Fluent
// checks the whole file first, and saving only adds what Fluent doesn't have yet, never changing or deleting anything.
final class Rules {
    public const FORMAT = 'fluent-rules';
    public const LIMIT = 2000; // rules or cards in one file
    private const ERRORS_SHOWN = 100;
    private const FILE_FIELDS = ['format', 'version', 'exported_at', 'rules', 'cards'];
    private const RULE_FIELDS = ['contains', 'merchant', 'category', 'account', 'transfer'];
    private const CARD_FIELDS = ['account', 'last4', 'label', 'from', 'until'];

    // The rule for a line of this account: the longest text the line contains, then a rule for this one account before
    // a rule for every account, then the oldest rule.
    public static function best(array $rules, int $accountId, string $text): ?array {
        $line = self::fold($text); $best = null;
        foreach ($rules as $rule) {
            if ($rule['account_id'] !== null && (int)$rule['account_id'] !== $accountId) continue;
            // A rule for every account that moves money into this one says nothing about this account's own lines.
            if ($rule['transfer_account_id'] !== null && (int)$rule['transfer_account_id'] === $accountId) continue;
            $pattern = self::fold((string)$rule['pattern']);
            if ($pattern === '' || !str_contains($line, $pattern)) continue;
            $rank = [mb_strlen($pattern), $rule['account_id'] !== null ? 1 : 0, -(int)$rule['id']];
            if ($best === null || $rank > $best[0]) $best = [$rank, $rule];
        }
        return $best[1] ?? null;
    }

    // A rule as a form sends it. Ids are checked against the person's own accounts and categories by the caller.
    public static function input(array $given): array {
        $pattern = self::text($given['pattern'] ?? null, 'The text to look for', 120);
        if ($pattern === null || mb_strlen(self::fold($pattern)) < 3) throw new InvalidArgumentException('Give at least three letters or digits of the bank’s text to look for.');
        $id = function (string $field) use ($given): ?int {
            $value = $given[$field] ?? null;
            if ($value === null || $value === '') return null;
            $id = filter_var($value, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) throw new InvalidArgumentException('Choose an account or category from the list.');
            return $id;
        };
        $rule = ['pattern' => $pattern, 'merchant' => self::text($given['merchant'] ?? null, 'The name', 120), 'category_id' => $id('category_id'), 'transfer_account_id' => $id('transfer_account_id'), 'account_id' => $id('account_id')];
        self::sense($rule['merchant'], $rule['category_id'], $rule['transfer_account_id'], $rule['account_id']);
        return $rule;
    }

    /**
     * Works out what importing a rules file would add.
     * @param mixed $file the decoded file
     * @param callable(string): list<array> $accounts the person's accounts with this name (id, name), compared the way the database compares names
     * @param callable(string): list<array> $categories the person's categories with this name (id, name)
     * @param list<array> $rules the person's rules: account_id, pattern
     * @param list<array> $cards the person's cards: account_id, last4
     */
    public static function plan(mixed $file, callable $accounts, callable $categories, array $rules, array $cards): array {
        $plan = ['rules' => [], 'cards' => [], 'skipped_rules' => 0, 'skipped_cards' => 0, 'new_categories' => [], 'errors' => []];
        try {
            if (!is_array($file) || array_is_list($file)) throw new InvalidArgumentException('A rules file is an object with "rules", "cards" or both.');
            self::known($file, self::FILE_FIELDS, '');
            if (($file['format'] ?? self::FORMAT) !== self::FORMAT) throw new InvalidArgumentException('This isn’t a Fluent rules file.');
            if (($file['version'] ?? 1) !== 1) throw new InvalidArgumentException('This rules file comes from a newer version of Fluent.');
            foreach (['rules', 'cards'] as $list) if (($file[$list] ?? null) !== null && (!is_array($file[$list]) || !array_is_list($file[$list]))) throw new InvalidArgumentException("\"$list\" is a list.");
            if (!($file['rules'] ?? []) && !($file['cards'] ?? [])) throw new InvalidArgumentException('This file has no rules or cards.');
            if (count($file['rules'] ?? []) > self::LIMIT || count($file['cards'] ?? []) > self::LIMIT) throw new InvalidArgumentException('A file can hold up to ' . number_format(self::LIMIT) . ' rules and ' . number_format(self::LIMIT) . ' cards.');
        } catch (InvalidArgumentException $e) {
            $plan['errors'][] = ['list' => null, 'entry' => null, 'message' => $e->getMessage()];
            return self::finish($plan);
        }
        $found = [];
        $account = function (?string $name) use ($accounts, &$found): ?array {
            if ($name === null) return null;
            $key = self::fold($name);
            if (!array_key_exists($key, $found)) $found[$key] = $accounts($name)[0] ?? null;
            return $found[$key] ?? throw new InvalidArgumentException("You have no account named \"$name\". Add it on the Accounts page, or fix the name.");
        };
        $haveRule = []; foreach ($rules as $r) $haveRule[self::fold((string)$r['pattern']) . '|' . ($r['account_id'] ?? '')] = true;
        $newCategories = [];
        foreach ($file['rules'] ?? [] as $index => $entry) {
            $number = $index + 1;
            try {
                if (!is_array($entry) || array_is_list($entry)) throw new InvalidArgumentException('Each rule is an object with the text to look for in "contains".');
                self::known($entry, self::RULE_FIELDS, '');
                $pattern = self::text($entry['contains'] ?? null, '"contains"', 120);
                if ($pattern === null || mb_strlen(self::fold($pattern)) < 3) throw new InvalidArgumentException('"contains" is at least three letters or digits of the bank’s text.');
                $scope = $account(self::text($entry['account'] ?? null, '"account"', 100));
                $other = $account(self::text($entry['transfer'] ?? null, '"transfer"', 100));
                $category = self::text($entry['category'] ?? null, '"category"', 60);
                $merchant = self::text($entry['merchant'] ?? null, '"merchant"', 120);
                self::sense($merchant, $category, $other['id'] ?? null, $scope['id'] ?? null);
                $categoryId = null;
                if ($category !== null) {
                    $categoryId = $categories($category)[0]['id'] ?? null;
                    if ($categoryId === null) $newCategories[self::fold($category)] ??= $category;
                }
                $key = self::fold($pattern) . '|' . ($scope['id'] ?? '');
                if (isset($haveRule[$key]) && $haveRule[$key] !== true) throw new InvalidArgumentException("Rule {$haveRule[$key]} already looks for this text" . ($scope ? " in {$scope['name']}." : '.'));
                if (isset($haveRule[$key])) { $plan['skipped_rules']++; continue; }
                $haveRule[$key] = $number;
                $plan['rules'][] = ['entry' => $number, 'pattern' => $pattern, 'merchant' => $merchant, 'category_id' => $categoryId, 'category' => $category === null ? null : ($categoryId === null ? $newCategories[self::fold($category)] : $categories($category)[0]['name']), 'account_id' => $scope['id'] ?? null, 'account' => $scope['name'] ?? null, 'transfer_account_id' => $other['id'] ?? null, 'transfer_account' => $other['name'] ?? null];
            } catch (InvalidArgumentException $e) {
                $plan['errors'][] = ['list' => 'rules', 'entry' => $number, 'message' => $e->getMessage()];
            }
        }
        $haveCard = []; foreach ($cards as $c) $haveCard[(int)$c['account_id'] . '|' . $c['last4']] = true;
        foreach ($file['cards'] ?? [] as $index => $entry) {
            $number = $index + 1;
            try {
                if (!is_array($entry) || array_is_list($entry)) throw new InvalidArgumentException('Each card is an object with its "account" and "last4".');
                self::known($entry, self::CARD_FIELDS, '');
                $a = $account(self::text($entry['account'] ?? null, '"account"', 100) ?? throw new InvalidArgumentException('"account" names the account the card spends from.'));
                $last4 = $entry['last4'] ?? null;
                if (!is_string($last4) || !preg_match('/^\d{4}$/', $last4)) throw new InvalidArgumentException('"last4" is the card’s last four digits, written as text like "1234".');
                [$from, $until] = [self::date($entry['from'] ?? null, '"from"'), self::date($entry['until'] ?? null, '"until"')];
                if ($from !== null && $until !== null && $from > $until) throw new InvalidArgumentException('"from" comes after "until".');
                $key = (int)$a['id'] . '|' . $last4;
                if (isset($haveCard[$key]) && $haveCard[$key] !== true) throw new InvalidArgumentException("Card {$haveCard[$key]} is this card too.");
                if (isset($haveCard[$key])) { $plan['skipped_cards']++; continue; }
                $haveCard[$key] = $number;
                $plan['cards'][] = ['entry' => $number, 'account_id' => (int)$a['id'], 'account' => $a['name'], 'last4' => $last4, 'label' => self::text($entry['label'] ?? null, '"label"', 60), 'active_from' => $from, 'active_until' => $until];
            } catch (InvalidArgumentException $e) {
                $plan['errors'][] = ['list' => 'cards', 'entry' => $number, 'message' => $e->getMessage()];
            }
        }
        $plan['new_categories'] = array_values($newCategories);
        return self::finish($plan);
    }

    // Adds everything the plan found, all or none, creating the categories it names that don't exist yet.
    public static function save(PDO $pdo, int $userId, array $plan): array {
        $pdo->beginTransaction();
        try {
            $ids = [];
            $find = $pdo->prepare('SELECT id FROM categories WHERE user_id=? AND name=?');
            $create = $pdo->prepare('INSERT INTO categories (user_id,name) VALUES (?,?)');
            foreach ($plan['new_categories'] as $name) {
                $find->execute([$userId, $name]); $id = $find->fetchColumn();
                if ($id === false) { $create->execute([$userId, $name]); $id = $pdo->lastInsertId(); }
                $ids[self::fold($name)] = (int)$id;
            }
            $rule = $pdo->prepare('INSERT INTO merchant_rules (user_id,account_id,pattern,merchant,category_id,transfer_account_id) VALUES (?,?,?,?,?,?)');
            foreach ($plan['rules'] as $r) $rule->execute([$userId, $r['account_id'], $r['pattern'], $r['merchant'], $r['category_id'] ?? ($r['category'] === null ? null : $ids[self::fold($r['category'])]), $r['transfer_account_id']]);
            $card = $pdo->prepare('INSERT INTO account_cards (user_id,account_id,last4,label,active_from,active_until) VALUES (?,?,?,?,?,?)');
            foreach ($plan['cards'] as $c) $card->execute([$userId, $c['account_id'], $c['last4'], $c['label'], $c['active_from'], $c['active_until']]);
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        return ['rules_added' => count($plan['rules']), 'cards_added' => count($plan['cards']), 'categories_added' => count($plan['new_categories'])];
    }

    // A rule either names a category or moves money between two of your accounts, and it has to do something.
    private static function sense(?string $merchant, mixed $category, ?int $transfer, ?int $scope): void {
        if ($category !== null && $transfer !== null) throw new InvalidArgumentException('A move between your accounts has no category. Give a category or the other account, not both.');
        if ($merchant === null && $category === null && $transfer === null) throw new InvalidArgumentException('Say what the text means: a name, a category, or the account the money moves to or from.');
        if ($transfer !== null && $transfer === $scope) throw new InvalidArgumentException('A move goes to a different account than the one the rule is for.');
    }

    private static function finish(array $plan): array {
        $plan['error_count'] = count($plan['errors']); $plan['errors'] = array_slice($plan['errors'], 0, self::ERRORS_SHOWN);
        $plan['fingerprint'] = hash('sha256', json_encode($plan, JSON_INVALID_UTF8_SUBSTITUTE));
        return $plan;
    }
    private static function known(array $object, array $fields, string $where): void {
        foreach (array_keys($object) as $field) if (!in_array($field, $fields, true)) throw new InvalidArgumentException("\"$where$field\" isn’t a field Fluent knows. Check its spelling.");
    }
    private static function text(mixed $value, string $field, int $limit): ?string {
        if ($value === null) return null;
        if (!is_string($value)) throw new InvalidArgumentException("$field is text, or null to leave it empty.");
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        if ($value === '') return null;
        if (mb_strlen($value) > $limit) throw new InvalidArgumentException("$field can be at most $limit characters.");
        return $value;
    }
    private static function date(mixed $value, string $field): ?string {
        if ($value === null) return null;
        $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException("$field is a real day, written like 2026-11-05, or null.");
        return $value;
    }
    // Text compares without regard to case, accents or runs of spaces.
    public static function fold(string $text): string {
        if (class_exists('Normalizer')) $text = preg_replace('/\p{Mn}+/u', '', Normalizer::normalize($text, Normalizer::FORM_D) ?: $text) ?? $text;
        $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
