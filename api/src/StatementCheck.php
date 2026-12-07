<?php
declare(strict_types=1);

// Checks bank statements against Fluent. Each line of a statement is matched to the transaction Fluent already has for
// it: the same account, the same amount, a few days apart at most. Lines Fluent doesn't have are added, named by the
// person's rules, and the bank's closing balance is compared with what Fluent will say once they are. Like the imports,
// the first request shows what would happen and the second saves it only if checking again gives the same answer.
// Saving adds transactions and statements. It changes a matched transaction only to note the day the bank posted it and
// that a statement showed it, or to put a charge kept as history only into the account the statement shows paid it.
// A balance adjustment keeps the balance it set: what saving adds on or before its day changes the adjustment instead,
// so balances from that day on stay as they were.
final class StatementCheck {
    public const LIMIT = 200; // statements in one check
    public const LINES_LIMIT = 20000; // lines in one check
    public const WINDOW = 5; // days a line and a transaction can be apart and still match: banks post some transfers days late
    private const MARGIN = 10; // days around each statement whose transactions are read
    private const GROUP_CANDIDATES = 14; // closest transactions tried when several add up to one line
    private const ERRORS_SHOWN = 100;
    private const FIELDS = ['account', 'bank', 'period_start', 'period_end', 'opening', 'closing', 'lines', 'file'];
    private const LINE_FIELDS = ['date', 'purchase_date', 'description', 'merchant', 'amount', 'balance'];
    private const WHOLE_DIGITS = 13; // past this, an amount stops being exact as a JSON number
    // Words on so many bank lines that they say nothing about who was paid.
    private const COMMON = ['compra', 'consumo', 'local', 'ajeno', 'terminacion', 'pago', 'pagos', 'transferencia', 'spei', 'abono', 'cargo', 'deposito', 'retiro', 'enviado', 'recibido', 'cuenta', 'cliente', 'hora', 'tarjeta', 'payment', 'transfer', 'purchase', 'from', 'with', 'para'];

    /**
     * Works out what checking these statements would do.
     * @param mixed $entries the statements as statement files list them, each with its file's name in "file"
     * @param callable(string): list<array> $accounts the person's accounts with this name (id, name, type, first_activity_on),
     *        compared the way the database compares names
     * @param callable(int, string, string): list<array> $ledger the transactions in an account, and those kept as history
     *        only, that happened or posted between two days
     * @param callable(int, string): int $balanceAt what Fluent says an account held at the end of a day
     * @param list<array> $kept the statements Fluent keeps: account_id, period_end, opening_balance_cents, closing_balance_cents
     * @param list<array> $rules the person's rules, with their category's name and their other account's name and first activity
     * @param list<string> $unmatch the lines the person said match nothing in Fluent, by ref
     * @param (callable(int): list<array>)|null $adjustments an account's balance adjustments (id, day, signed cents, account
     *        name), oldest first: one-sided transfers made by updating its balance, not by a statement
     */
    public static function plan(mixed $entries, callable $accounts, callable $ledger, callable $balanceAt, array $kept, array $rules, array $unmatch = [], ?callable $adjustments = null): array {
        $errors = [];
        $st = self::read($entries, $accounts, $errors);
        if ($errors) return self::finish(['statements' => [], 'adjustments' => [], 'totals' => self::totals([]), 'errors' => $errors]);
        $unmatch = array_fill_keys(array_filter($unmatch, 'is_string'), true);
        foreach ($st as $k => $s) foreach ($s['lines'] ?? [] as $i => $l) {
            // Fluent can't have a line from before the first transaction it has in that account: those months are history.
            if ($s['account']['first'] !== null && $l['date'] < $s['account']['first']) $st[$k]['lines'][$i]['status'] = 'before';
            elseif (isset($unmatch[$l['ref']])) $st[$k]['lines'][$i]['unmatched'] = true;
        }
        [$tx, $byAmount, $byDay] = self::load($st, $ledger);
        $taken = [];
        self::singles($st, $tx, $byAmount, $taken);
        self::groups($st, $tx, $byDay, $taken);
        self::parts($st, $tx, $byDay, $taken);
        $warnings = self::additions($st, $rules);
        self::pair($st);

        // What saving does to each account's balance, as [account, cents, day] moves: transactions added, transactions that
        // count on the day the bank posted them instead of the day they happened, and history-only charges put in an account.
        $moves = []; $posted = [];
        foreach ($st as $k => $s) foreach ($s['lines'] ?? [] as $i => $l) {
            if ($l['status'] === 'new') {
                $a = $l['addition'];
                if ($a['from_account_id'] !== null) $moves[] = [$a['from_account_id'], -$a['amount_cents'], $a['posted_on'], $k, $i];
                if ($a['to_account_id'] !== null) $moves[] = [$a['to_account_id'], $a['amount_cents'], $a['posted_on'], $k, $i];
            }
            if ($l['status'] !== 'matched') continue;
            $changes = false;
            foreach ($l['matches'] as $id) {
                $t = $tx[$id];
                $changes = $changes || $t['history'] || $t['posted_on'] === null || $t['external_ref'] === null;
                if (isset($posted[$id])) continue;
                $posted[$id] = $t['posted_on'] ?? $l['date']; // the first line to match it, in this order, is the one saving uses
                if ($t['history']) { $moves[] = [$s['account']['id'], $t['type'] === 'expense' ? -$t['amount_cents'] : $t['amount_cents'], $posted[$id], $k, $i]; continue; }
                $was = $t['occurred_on'];
                if ($t['posted_on'] !== null || $was === $posted[$id]) continue;
                foreach ([[$t['from_account_id'], -1], [$t['to_account_id'], 1]] as [$side, $sign]) if ($side !== null) {
                    $moves[] = [$side, -$sign * $t['amount_cents'], $was, $k, $i]; $moves[] = [$side, $sign * $t['amount_cents'], $posted[$id], $k, $i];
                }
            }
            // A line whose transactions already say all it would is checked already: saving it changes nothing.
            if (!$changes) $st[$k]['lines'][$i]['status'] = 'checked';
        }

        // The first balance adjustment on or after a move's day takes it in: the adjustment set the balance at the end of
        // its day, so it changes by what the move adds before then. Each line keeps its pieces, so lines left out give theirs back.
        $anchors = []; $adjusted = [];
        foreach ($moves as $n => [$account, $cents, $day, $k, $i]) {
            $anchors[$account] ??= $adjustments === null ? [] : array_map(fn($r) => ['id' => (int)$r['id'], 'day' => (string)$r['day'], 'cents' => (int)$r['cents'], 'account' => (string)$r['account']], $adjustments($account));
            $anchor = null;
            foreach ($anchors[$account] as $a) if ($a['day'] >= $day) { $anchor = $a; break; }
            if ($anchor === null) continue;
            $moves[$n][5] = $anchor['day'];
            $adjusted[$anchor['id']] ??= ['id' => $anchor['id'], 'account_id' => $account, 'account' => $anchor['account'], 'day' => $anchor['day'], 'cents' => $anchor['cents'], 'change_cents' => 0];
            $adjusted[$anchor['id']]['change_cents'] -= $cents;
            $st[$k]['lines'][$i]['absorbed'][] = ['account_id' => $account, 'adjustment_id' => $anchor['id'], 'day' => $anchor['day'], 'cents' => $cents];
        }

        $byKey = [];
        foreach ($kept as $r) $byKey[(int)$r['account_id'] . '|' . $r['period_end']] = $r;
        $out = [];
        foreach ($st as $k => $s) {
            $account = $s['account']['id']; $first = $s['account']['first'];
            $before = $first !== null && $s['end'] < $first;
            $now = $balanceAt($account, $s['end']);
            $after = $now + array_sum(array_map(fn($m) => $m[0] !== $account ? 0 : ($m[2] <= $s['end'] ? $m[1] : 0) - (($m[5] ?? null) !== null && $m[5] <= $s['end'] ? $m[1] : 0), $moves));
            $notes = self::warnings($s, $warnings[$k] ?? []);
            $keep = $byKey["$account|{$s['end']}"] ?? null;
            $record = 'add';
            if ($keep !== null) {
                $same = (int)$keep['closing_balance_cents'] === $s['closing'] && ($keep['opening_balance_cents'] === null || $s['opening'] === null || (int)$keep['opening_balance_cents'] === $s['opening']);
                $record = $same ? 'same' : 'differs';
                if (!$same) $notes[] = 'Fluent already keeps this statement with a closing balance of ' . self::money((int)$keep['closing_balance_cents']) . ($keep['opening_balance_cents'] === null ? '' : ' and an opening balance of ' . self::money((int)$keep['opening_balance_cents'])) . '. It keeps that one. To keep this file’s instead, delete it from the account’s statements first.';
            }
            // Transactions in this account and period that no line matched.
            $only = [];
            if ($s['lines'] !== null && !$before) {
                $from = $s['start'] ?? (min(array_column($s['lines'], 'date') ?: [$s['end']]));
                foreach ($byDay[$account] ?? [] as $day => $ids) {
                    if ($day < $from || $day > $s['end']) continue;
                    foreach ($ids as $id) {
                        $t = $tx[$id];
                        // An adjustment this import changes is listed with the adjustments instead.
                        if (isset($taken[self::key($t, $account)]) || ($t['adjustment'] && isset($adjusted[$t['id']]))) continue;
                        $only[] = ['id' => $t['id'], 'type' => $t['type'], 'amount_cents' => $t['to_account_id'] === $account ? $t['amount_cents'] : -$t['amount_cents'], 'occurred_on' => $t['occurred_on'], 'posted_on' => $t['posted_on'], 'merchant' => $t['merchant'], 'adjustment' => $t['adjustment']];
                    }
                }
                usort($only, fn($a, $b) => [$a['posted_on'] ?? $a['occurred_on'], $a['id']] <=> [$b['posted_on'] ?? $b['occurred_on'], $b['id']]);
            }
            $lines = array_values(array_filter($s['lines'] ?? [], fn($l) => $l['status'] !== 'before'));
            $near = self::near($lines, $only);
            $count = fn(string $status) => count(array_filter($s['lines'] ?? [], fn($l) => $l['status'] === $status));
            $out[] = [
                'entry' => $s['entry'], 'file' => $s['file'], 'bank' => $s['bank'], 'account_id' => $account, 'account' => $s['account']['name'], 'account_type' => $s['account']['type'],
                'period_start' => $s['start'], 'period_end' => $s['end'], 'opening_cents' => $s['opening'], 'closing_cents' => $s['closing'],
                'tracked_from' => $first, 'before_tracking' => $before, 'has_lines' => $s['lines'] !== null,
                'counts' => ['lines' => count($s['lines'] ?? []), 'before' => $count('before'), 'checked' => $count('checked'), 'matched' => $count('matched'), 'new' => $count('new'), 'paired' => $count('paired'), 'only_in_fluent' => count($only)],
                'balance' => ['closing_cents' => $s['closing'], 'fluent_now_cents' => $now, 'fluent_after_cents' => $after, 'difference_cents' => $s['closing'] - $after],
                'statement' => $record,
                'warnings' => $notes,
                'lines' => array_map(fn($l) => [...self::shown($l, $tx), 'near' => $near[$l['ref']] ?? null], $lines),
                'only_in_fluent' => $only,
            ];
        }
        $adjusted = array_map(fn($a) => [...$a, 'cents_after' => $a['cents'] + $a['change_cents']], array_values($adjusted));
        usort($adjusted, fn($a, $b) => [$a['account'], $a['day'], $a['id']] <=> [$b['account'], $b['day'], $b['id']]);
        return self::finish(['statements' => $out, 'adjustments' => $adjusted, 'totals' => self::totals($out), 'errors' => []]);
    }

    // Saves what the plan found, all or none. $skip lists the refs of new lines the person chose to leave out.
    public static function save(PDO $pdo, int $userId, array $plan, array $skip = []): array {
        $skip = array_fill_keys(array_filter($skip, 'is_string'), true);
        $done = ['matched' => 0, 'history_joined' => 0, 'added' => 0, 'left_out' => 0, 'statements_added' => 0, 'adjustments_changed' => 0, 'adjustments_removed' => 0];
        $pdo->beginTransaction();
        try {
            $touch = $pdo->prepare('UPDATE transactions SET posted_on=COALESCE(posted_on,?), external_ref=COALESCE(external_ref,?) WHERE id=? AND user_id=?');
            $join = $pdo->prepare('UPDATE transactions SET is_historical=0, from_account_id=?, to_account_id=?, posted_on=COALESCE(posted_on,?), external_ref=COALESCE(external_ref,?) WHERE id=? AND user_id=? AND is_historical=1 AND from_account_id IS NULL AND to_account_id IS NULL');
            $add = $pdo->prepare("INSERT INTO transactions (user_id,type,amount_cents,occurred_on,posted_on,is_historical,from_account_id,to_account_id,category_id,merchant,note,source,external_ref) VALUES (?,?,?,?,?,0,?,?,?,?,?,'statement',?)");
            $keep = $pdo->prepare('INSERT INTO statements (user_id,account_id,period_start,period_end,opening_balance_cents,closing_balance_cents,note) VALUES (?,?,?,?,?,?,?)');
            foreach ($plan['statements'] as $s) {
                foreach ($s['lines'] as $l) {
                    if ($l['status'] === 'matched') {
                        foreach ($l['matches'] as $t) {
                            if (!$t['history']) { $touch->execute([$l['date'], $l['ref'], $t['id'], $userId]); continue; }
                            $out = $t['type'] === 'expense';
                            $join->execute([$out ? $s['account_id'] : null, $out ? null : $s['account_id'], $l['date'], $l['ref'], $t['id'], $userId]);
                            $done['history_joined'] += $join->rowCount();
                        }
                        $done['matched']++;
                    } elseif ($l['status'] === 'new') {
                        if (isset($skip[$l['ref']])) { $done['left_out']++; continue; }
                        $a = $l['addition'];
                        $add->execute([$userId, $a['type'], $a['amount_cents'], $a['occurred_on'], $a['posted_on'], $a['from_account_id'], $a['to_account_id'], $a['category_id'], $a['merchant'], $a['note'], $l['ref']]);
                        $done['added']++;
                    }
                }
                if ($s['statement'] === 'add') {
                    $keep->execute([$userId, $s['account_id'], $s['period_start'], $s['period_end'], $s['opening_cents'], $s['closing_cents'], $s['file'] === null ? null : mb_substr('From ' . $s['file'], 0, 255)]);
                    $done['statements_added']++;
                }
            }
            // Each adjustment changes by what the saved lines put on or before its day; one they explain fully goes.
            $change = array_column($plan['adjustments'], 'change_cents', 'id');
            foreach ($plan['statements'] as $s) foreach ($s['lines'] as $l)
                if ($l['status'] === 'new' && isset($skip[$l['ref']])) foreach ($l['absorbed'] as $p) $change[$p['adjustment_id']] += $p['cents'];
            $set = $pdo->prepare("UPDATE transactions SET amount_cents=?, from_account_id=?, to_account_id=? WHERE id=? AND user_id=? AND type='transfer' AND amount_cents=?");
            $drop = $pdo->prepare("DELETE FROM transactions WHERE id=? AND user_id=? AND type='transfer' AND amount_cents=?");
            foreach ($plan['adjustments'] as $a) {
                $cents = $a['cents'] + $change[$a['id']];
                if ($cents === $a['cents']) continue;
                if ($cents === 0) { $drop->execute([$a['id'], $userId, abs($a['cents'])]); $changed = $drop->rowCount(); $done['adjustments_removed'] += $changed; }
                else { $set->execute([abs($cents), $cents < 0 ? $a['account_id'] : null, $cents > 0 ? $a['account_id'] : null, $a['id'], $userId, abs($a['cents'])]); $changed = $set->rowCount(); $done['adjustments_changed'] += $changed; }
                if ($changed !== 1) throw new RuntimeException('A balance adjustment changed while the statements were saved.');
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        return $done;
    }

    // Each statement and its lines, checked. Statements are numbered from 1 in the order sent, and lines within each.
    private static function read(mixed $entries, callable $accounts, array &$errors): array {
        $fail = function (?int $entry, ?int $line, string $message) use (&$errors): void { $errors[] = ['entry' => $entry, 'line' => $line, 'message' => $message]; };
        if (!is_array($entries) || !$entries || !array_is_list($entries)) { $fail(null, null, 'There are no statements to check.'); return []; }
        if (count($entries) > self::LIMIT) { $fail(null, null, 'Check at most ' . self::LIMIT . ' statements at a time.'); return []; }
        $found = []; $st = []; $total = 0;
        foreach ($entries as $index => $entry) {
            $number = $index + 1;
            try {
                if (!is_array($entry) || array_is_list($entry)) throw new InvalidArgumentException('Each statement is an object with its "account", "period_end", "closing" balance and "lines".');
                self::known($entry, self::FIELDS);
                $name = self::text($entry['account'] ?? null, 'account', 100) ?? throw new InvalidArgumentException('"account" is the name of the account in Fluent that this statement is for.');
                $key = Rules::fold($name);
                if (!array_key_exists($key, $found)) $found[$key] = $accounts($name)[0] ?? null;
                $account = $found[$key] ?? throw new InvalidArgumentException("You have no account named \"$name\". Add it on the Accounts page, or fix the name.");
                $end = self::date($entry['period_end'] ?? null, 'period_end');
                $start = ($entry['period_start'] ?? null) === null ? null : self::date($entry['period_start'], 'period_start');
                if ($start !== null && $start > $end) throw new InvalidArgumentException('"period_start" comes after "period_end".');
                $closing = self::signedCents($entry['closing'] ?? null, 'closing');
                $opening = ($entry['opening'] ?? null) === null ? null : self::signedCents($entry['opening'], 'opening');
                $list = $entry['lines'] ?? null;
                if ($list !== null && (!is_array($list) || !array_is_list($list))) throw new InvalidArgumentException('"lines" is a list of the statement’s lines, or null when it gives only its balances.');
                $s = ['entry' => $number, 'file' => self::text($entry['file'] ?? null, 'file', 255), 'bank' => self::text($entry['bank'] ?? null, 'bank', 40),
                    'account' => ['id' => (int)$account['id'], 'name' => (string)$account['name'], 'type' => (string)$account['type'], 'first' => ($account['first_activity_on'] ?? null) ?: null],
                    'start' => $start, 'end' => $end, 'opening' => $opening, 'closing' => $closing, 'lines' => null];
            } catch (InvalidArgumentException $e) { $fail($number, null, $e->getMessage()); continue; }
            if ($list !== null) {
                $total += count($list);
                if ($total > self::LINES_LIMIT) { $fail(null, null, 'Check at most ' . number_format(self::LINES_LIMIT) . ' lines at a time.'); return []; }
                $s['lines'] = []; $bad = false;
                foreach ($list as $i => $line) {
                    try { $s['lines'][] = self::line($line, $i + 1); }
                    catch (InvalidArgumentException $e) { $fail($number, $i + 1, $e->getMessage()); $bad = true; }
                }
                if ($bad) continue;
            }
            // Two statements of one account can't cover the same days, or their lines would count twice.
            foreach ($st as $other) {
                if ($other['account']['id'] !== $s['account']['id']) continue;
                if ($other['end'] === $s['end']) { $fail($number, null, "Statement {$other['entry']} is {$s['account']['name']}’s statement closing " . self::dayText($s['end']) . ' too. Check each statement once.'); continue 2; }
                if (($s['start'] ?? $s['end']) <= $other['end'] && ($other['start'] ?? $other['end']) <= $s['end']) { $fail($number, null, "This statement and statement {$other['entry']} cover some of the same days of {$s['account']['name']}. Check each day once."); continue 2; }
            }
            $st[] = $s;
        }
        // Each line's ref: the same line always gets the same one, so checking a statement again finds what the first check
        // saved. Lines alike in day and amount are told apart by their order.
        foreach ($st as $k => $s) {
            $seen = [];
            foreach ($s['lines'] ?? [] as $i => $l) {
                $same = $l['date'] . '|' . $l['amount_cents']; $seen[$same] = ($seen[$same] ?? 0) + 1;
                $st[$k]['lines'][$i]['ref'] = "stmt:{$s['account']['id']}:" . substr(hash('sha256', "{$s['account']['id']}|$same|{$seen[$same]}"), 0, 24);
            }
        }
        return $st;
    }

    private static function line(mixed $line, int $number): array {
        if (!is_array($line) || array_is_list($line)) throw new InvalidArgumentException('Each line is an object with its "date", "description" and "amount".');
        self::known($line, self::LINE_FIELDS);
        $date = self::date($line['date'] ?? null, 'date');
        $bought = ($line['purchase_date'] ?? null) === null ? null : self::date($line['purchase_date'], 'purchase_date');
        if ($bought !== null && $bought > $date) throw new InvalidArgumentException('"purchase_date" comes after "date", the day the bank posted the line.');
        $description = self::text($line['description'] ?? null, 'description', 500) ?? throw new InvalidArgumentException('"description" is the line’s text on the statement.');
        $amount = self::signedCents($line['amount'] ?? null, 'amount');
        if ($amount === 0) throw new InvalidArgumentException('"amount" can’t be zero: it’s what the line added to the balance, or took from it as a negative number.');
        return ['line' => $number, 'date' => $date, 'purchase_date' => $bought, 'description' => $description, 'merchant' => self::text($line['merchant'] ?? null, 'merchant', 120),
            'amount_cents' => $amount, 'balance_cents' => ($line['balance'] ?? null) === null ? null : self::signedCents($line['balance'], 'balance'),
            'ref' => null, 'status' => null, 'unmatched' => false, 'matches' => [], 'part_of' => [], 'addition' => null, 'paired_with' => null, 'absorbed' => []];
    }

    // The transactions each account's statements could match, by amount for single matches and by day for the rest.
    private static function load(array $st, callable $ledger): array {
        $span = [];
        foreach ($st as $s) {
            $days = [$s['start'] ?? $s['end'], $s['end'], ...array_column($s['lines'] ?? [], 'date'), ...($span[$s['account']['id']] ?? [])];
            $span[$s['account']['id']] = [min($days), max($days)];
        }
        $tx = []; $byAmount = []; $byDay = [];
        foreach ($span as $account => [$from, $to]) {
            foreach ($ledger($account, self::shift($from, -self::MARGIN), self::shift($to, self::MARGIN)) as $row) {
                $t = self::transaction($row);
                if (!$t['history'] && $t['from_account_id'] !== $account && $t['to_account_id'] !== $account) continue;
                $tx[$t['id']] ??= $t;
                // A balance adjustment isn't money the bank moved, so no line matches it.
                if (!$t['adjustment']) $byAmount[$account][$t['amount_cents']][] = $t['id'];
                if (!$t['history']) $byDay[$account][$t['posted_on'] ?? $t['occurred_on']][] = $t['id'];
            }
        }
        foreach ($byDay as &$days) ksort($days);
        unset($days);
        return [$tx, $byAmount, $byDay];
    }

    private static function transaction(array $r): array {
        $from = $r['from_account_id'] === null ? null : (int)$r['from_account_id']; $to = $r['to_account_id'] === null ? null : (int)$r['to_account_id'];
        return ['id' => (int)$r['id'], 'type' => (string)$r['type'], 'amount_cents' => (int)$r['amount_cents'], 'occurred_on' => (string)$r['occurred_on'], 'posted_on' => ($r['posted_on'] ?? null) ?: null,
            'from_account_id' => $from, 'to_account_id' => $to, 'history' => (bool)(int)$r['is_historical'] && $from === null && $to === null,
            'adjustment' => $r['type'] === 'transfer' && ($from === null) !== ($to === null) && ($r['source'] ?? null) !== 'statement',
            'merchant' => $r['merchant'] ?? null, 'note' => $r['note'] ?? null, 'external_ref' => ($r['external_ref'] ?? null) ?: null];
    }

    // One transaction for one line: the line's own ref first, then a transaction whose name the bank's text mentions, then
    // the closest day, then one in the account before one kept as history only.
    private static function singles(array &$st, array $tx, array $byAmount, array &$taken): void {
        $pairs = [];
        foreach ($st as $k => $s) {
            $account = $s['account']['id'];
            foreach ($s['lines'] ?? [] as $i => $l) {
                if ($l['status'] !== null || $l['unmatched']) continue;
                foreach ($byAmount[$account][abs($l['amount_cents'])] ?? [] as $id) {
                    $t = $tx[$id];
                    if (!self::faces($t, $account, $l['amount_cents'], $s['bank']) || self::claimed($t, $account, [$l['ref']])) continue;
                    $d = self::distance($t, $l);
                    if ($d !== null) $pairs[] = [$t['external_ref'] === $l['ref'] ? 0 : 1, -self::likeness($t, $l), $d, (int)$t['history'], $id, $k, $i];
                }
            }
        }
        sort($pairs);
        foreach ($pairs as [, , , , $id, $k, $i]) {
            $key = self::key($tx[$id], $st[$k]['account']['id']);
            if ($st[$k]['lines'][$i]['status'] !== null || isset($taken[$key])) continue;
            $st[$k]['lines'][$i]['status'] = 'matched'; $st[$k]['lines'][$i]['matches'] = [$id]; $taken[$key] = true;
        }
    }

    // One line that several transactions add up to: things bought together and entered one by one, all on one day.
    private static function groups(array &$st, array $tx, array $byDay, array &$taken): void {
        foreach ($st as $k => $s) {
            $account = $s['account']['id'];
            foreach ($s['lines'] ?? [] as $i => $l) {
                if ($l['status'] !== null || $l['unmatched']) continue;
                $target = abs($l['amount_cents']); $pool = [];
                foreach (self::nearby($byDay[$account] ?? [], $l) as $id) {
                    $t = $tx[$id];
                    if ($t['type'] !== ($l['amount_cents'] < 0 ? 'expense' : 'income') || $t['amount_cents'] >= $target || !self::faces($t, $account, $l['amount_cents'], null)) continue;
                    if (isset($taken[self::key($t, $account)]) || self::claimed($t, $account, [$l['ref']])) continue;
                    $d = self::distance($t, $l);
                    if ($d !== null) $pool[] = [$id, $t['amount_cents'], $t['occurred_on'], $d];
                }
                usort($pool, fn($a, $b) => [$a[3], $a[0]] <=> [$b[3], $b[0]]);
                $group = self::subset(array_slice($pool, 0, self::GROUP_CANDIDATES), $target, 4);
                if ($group === null) continue;
                $st[$k]['lines'][$i]['status'] = 'matched'; $st[$k]['lines'][$i]['matches'] = $group[1];
                foreach ($group[1] as $id) $taken[self::key($tx[$id], $account)] = true;
            }
        }
    }

    // One transaction that several lines of one day add up to: a fee and its tax, or a charge the bank split.
    private static function parts(array &$st, array $tx, array $byDay, array &$taken): void {
        $open = [];
        foreach ($st as $k => $s) foreach ($s['lines'] ?? [] as $i => $l)
            if ($l['status'] === null && !$l['unmatched']) $open[$s['account']['id']][$l['date'] . ($l['amount_cents'] < 0 ? '-' : '+')][] = [$k, $i];
        foreach ($open as $account => $buckets) {
            foreach ($byDay[$account] ?? [] as $ids) foreach ($ids as $id) {
                $t = $tx[$id];
                if ($t['adjustment'] || isset($taken[self::key($t, $account)])) continue;
                $sign = $t['from_account_id'] === $account ? '-' : '+'; $best = null;
                foreach ($buckets as $bucket => $members) {
                    if (!str_ends_with($bucket, $sign)) continue;
                    $pool = []; $required = null;
                    foreach ($members as [$k, $i]) {
                        $l = $st[$k]['lines'][$i];
                        if ($l['status'] !== null || abs($l['amount_cents']) >= $t['amount_cents']) continue;
                        $d = self::distance($t, $l);
                        if ($d === null) continue;
                        if ($l['ref'] === $t['external_ref']) $required = count($pool);
                        $pool[] = [[$k, $i], abs($l['amount_cents']), $l['date'], $d];
                    }
                    // A transaction one of these lines already marked as shown on a statement goes only with that line.
                    if ($required === null && self::claimed($t, $account, [])) continue;
                    $group = self::subset($pool, $t['amount_cents'], 3, $required);
                    if ($group !== null && ($best === null || $group[0] < $best[0])) $best = $group;
                }
                if ($best === null) continue;
                $taken[self::key($t, $account)] = true;
                $numbers = array_map(fn($m) => $st[$m[0]]['lines'][$m[1]]['line'], $best[1]);
                foreach ($best[1] as [$k, $i]) {
                    $st[$k]['lines'][$i]['status'] = 'matched'; $st[$k]['lines'][$i]['matches'] = [$id];
                    $st[$k]['lines'][$i]['part_of'] = array_values(array_diff($numbers, [$st[$k]['lines'][$i]['line']]));
                }
            }
        }
    }

    // The closest few of the pool that add up to the target, all on one day, each used once, as [rank, keys]: at least
    // two of them, at most $most, and the one at index $required among them when one is.
    private static function subset(array $pool, int $target, int $most, ?int $required = null): ?array {
        $best = null; $n = count($pool);
        $walk = function (int $from, array $chosen, int $sum) use (&$walk, &$best, $pool, $n, $target, $most, $required): void {
            if ($sum === $target) {
                if (count($chosen) < 2 || ($required !== null && !in_array($required, $chosen, true))) return;
                $rank = [array_sum(array_map(fn($c) => $pool[$c][3], $chosen)), count($chosen)];
                if ($best === null || $rank < $best[0]) $best = [$rank, $chosen];
                return;
            }
            if (count($chosen) === $most) return;
            for ($c = $from; $c < $n; $c++) {
                if ($sum + $pool[$c][1] > $target || ($chosen && $pool[$c][2] !== $pool[$chosen[0]][2])) continue;
                $walk($c + 1, [...$chosen, $c], $sum + $pool[$c][1]);
            }
        };
        $walk(0, [], 0);
        return $best === null ? null : [$best[0], array_map(fn($c) => $pool[$c][0], $best[1])];
    }

    // Lines Fluent doesn't have become transactions, named by the best rule for their text. Returns warnings by statement.
    private static function additions(array &$st, array $rules): array {
        $warnings = [];
        foreach ($st as $k => $s) {
            $account = $s['account'];
            foreach ($s['lines'] ?? [] as $i => $l) {
                if ($l['status'] !== null) continue;
                $rule = Rules::best($rules, $account['id'], $l['description'] . ($l['merchant'] === null ? '' : ' · ' . $l['merchant']));
                $other = $rule === null || $rule['transfer_account_id'] === null ? null : ['id' => (int)$rule['transfer_account_id'], 'name' => (string)$rule['transfer_account'], 'first' => ($rule['transfer_first_activity_on'] ?? null) ?: null];
                // Money moved to or from an account before Fluent's first transaction there goes in this account alone: that
                // account's balances start later, and a transfer would change every one of them.
                $outside = $other !== null && $other['first'] !== null && $l['date'] < $other['first'];
                $side = $outside ? ['id' => null, 'name' => $other['name']] : $other;
                $out = $l['amount_cents'] < 0; $from = $out ? $account : $side; $to = $out ? $side : $account;
                $st[$k]['lines'][$i]['status'] = 'new';
                $st[$k]['lines'][$i]['addition'] = [
                    'type' => $other !== null ? 'transfer' : ($out ? 'expense' : 'income'),
                    'amount_cents' => abs($l['amount_cents']), 'occurred_on' => $l['purchase_date'] ?? $l['date'], 'posted_on' => $l['date'],
                    'from_account_id' => $from['id'] ?? null, 'from_account' => $from['name'] ?? null, 'to_account_id' => $to['id'] ?? null, 'to_account' => $to['name'] ?? null,
                    'category_id' => $other === null && ($rule['category_id'] ?? null) !== null ? (int)$rule['category_id'] : null,
                    'category' => $other === null ? ($rule['category'] ?? null) : null,
                    'merchant' => $rule['merchant'] ?? ($outside ? $other['name'] : null) ?? $l['merchant'] ?? self::merchant($l['description']),
                    'note' => ($s['bank'] ?? $account['name']) . ' statement, posted ' . self::dayText($l['date']) . ': ' . $l['description'],
                    'rule' => $rule === null ? null : ['id' => (int)$rule['id'], 'pattern' => (string)$rule['pattern']],
                    'outside' => $outside,
                    'paired' => null,
                ];
                if ($outside)
                    $warnings[$k][] = "Line {$l['line']} moves money " . ($out ? 'to' : 'from') . " {$other['name']} on " . self::dayText($l['date']) . ", before Fluent’s first transaction in {$other['name']}. It goes in {$account['name']} alone, so {$other['name']}’s balances stay as they are.";
            }
        }
        return $warnings;
    }

    // A move between two of your accounts shows on both statements. Checked together, the two lines become one transfer:
    // the line a rule calls a transfer keeps it, and the other line, on the other account within a few days, joins it.
    private static function pair(array &$st): void {
        $added = [];
        foreach ($st as $k => $s) foreach ($s['lines'] ?? [] as $i => $l) if ($l['status'] === 'new') $added[$s['account']['id']][] = [$k, $i];
        foreach ($st as $k => $s) foreach (array_keys($s['lines'] ?? []) as $i) {
            $l = $st[$k]['lines'][$i];
            if ($l['status'] !== 'new' || $l['addition']['type'] !== 'transfer' || $l['addition']['outside'] || $l['addition']['paired'] !== null) continue;
            $account = $s['account']['id']; $a = $l['addition'];
            $other = $a['from_account_id'] === $account ? $a['to_account_id'] : $a['from_account_id'];
            $best = null;
            foreach ($added[$other] ?? [] as [$ok, $oi]) {
                $o = $st[$ok]['lines'][$oi];
                if ($o['status'] !== 'new' || $o['amount_cents'] !== -$l['amount_cents'] || $o['addition']['paired'] !== null) continue;
                // The other line's own rule, when it has one, has to agree that the money moved between these two accounts.
                $oa = $o['addition'];
                if ($oa['rule'] !== null && !($oa['type'] === 'transfer' && in_array($account, [$oa['from_account_id'], $oa['to_account_id']], true))) continue;
                $gap = abs(self::days($l['date'], $o['date']));
                if ($gap > self::WINDOW) continue;
                $rank = [$gap, $oa['rule'] === null ? 1 : 0, $ok, $oi];
                if ($best === null || $rank < $best) $best = $rank;
            }
            if ($best === null) continue;
            [, , $ok, $oi] = $best;
            $st[$ok]['lines'][$oi]['status'] = 'paired'; $st[$ok]['lines'][$oi]['addition'] = null;
            $st[$ok]['lines'][$oi]['paired_with'] = ['entry' => $s['entry'], 'line' => $l['line'], 'ref' => $l['ref']];
            $st[$k]['lines'][$i]['addition']['paired'] = ['entry' => $st[$ok]['entry'], 'line' => $st[$ok]['lines'][$oi]['line']];
        }
    }

    // A new line and something only Fluent has, a few days apart with almost the same amount, are likely the same money
    // with a typo on one side. They're pointed out, never matched: the person decides which amount is right.
    private static function near(array $lines, array $only): array {
        $near = [];
        foreach ($lines as $l) {
            if ($l['status'] !== 'new') continue;
            $best = null;
            foreach ($only as $o) {
                if ($o['adjustment'] || ($o['amount_cents'] < 0) !== ($l['amount_cents'] < 0)) continue;
                $gap = abs($o['amount_cents'] - $l['amount_cents']); $days = abs(self::days($o['posted_on'] ?? $o['occurred_on'], $l['date']));
                if ($gap === 0 || $gap > max(100, intdiv(abs($l['amount_cents']), 100)) || $days > self::WINDOW) continue;
                if ($best === null || [$gap, $days, $o['id']] < $best[0]) $best = [[$gap, $days, $o['id']], $o];
            }
            if ($best !== null) $near[$l['ref']] = ['id' => $best[1]['id'], 'merchant' => $best[1]['merchant'], 'amount_cents' => $best[1]['amount_cents'], 'occurred_on' => $best[1]['occurred_on']];
        }
        return $near;
    }

    // What doesn't add up within a statement itself.
    private static function warnings(array $s, array $notes): array {
        if (!$s['lines']) return $notes;
        $sum = array_sum(array_column($s['lines'], 'amount_cents'));
        if ($s['opening'] !== null && $s['opening'] + $sum !== $s['closing']) array_unshift($notes, 'Its lines add up to ' . self::money($sum) . ', but its balance goes from ' . self::money($s['opening']) . ' to ' . self::money($s['closing']) . '. A line may be missing or misread.');
        $outside = count(array_filter($s['lines'], fn($l) => $l['date'] > $s['end'] || ($s['start'] !== null && $l['date'] < $s['start'])));
        if ($outside) $notes[] = ($outside === 1 ? 'One line is' : "$outside lines are") . ' dated outside the statement’s period.';
        $running = $s['opening'];
        foreach ($s['lines'] as $l) {
            if ($running !== null) $running += $l['amount_cents'];
            if ($l['balance_cents'] === null) continue;
            if ($running !== null && $running !== $l['balance_cents']) { $notes[] = "The balance after line {$l['line']} doesn’t follow from the line before it. A line may be missing or misread."; break; }
            $running = $l['balance_cents'];
        }
        return $notes;
    }

    private static function shown(array $l, array $tx): array {
        return ['line' => $l['line'], 'ref' => $l['ref'], 'date' => $l['date'], 'purchase_date' => $l['purchase_date'], 'description' => $l['description'], 'merchant' => $l['merchant'], 'amount_cents' => $l['amount_cents'],
            'status' => $l['status'], 'unmatched' => $l['unmatched'], 'part_of' => $l['part_of'], 'addition' => $l['addition'], 'paired_with' => $l['paired_with'], 'absorbed' => $l['absorbed'],
            'matches' => array_map(fn($id) => ['id' => $id, 'type' => $tx[$id]['type'], 'amount_cents' => $tx[$id]['amount_cents'], 'occurred_on' => $tx[$id]['occurred_on'], 'posted_on' => $tx[$id]['posted_on'], 'merchant' => $tx[$id]['merchant'], 'history' => $tx[$id]['history']], $l['matches'])];
    }

    private static function totals(array $statements): array {
        $totals = ['statements' => count($statements), 'lines' => 0, 'before' => 0, 'checked' => 0, 'matched' => 0, 'new' => 0, 'paired' => 0, 'only_in_fluent' => 0, 'history_joined' => 0, 'statements_to_add' => 0, 'warnings' => 0];
        foreach ($statements as $s) {
            foreach (['lines', 'before', 'checked', 'matched', 'new', 'paired', 'only_in_fluent'] as $field) $totals[$field] += $s['counts'][$field];
            foreach ($s['lines'] as $l) if ($l['status'] === 'matched') $totals['history_joined'] += count(array_filter($l['matches'], fn($t) => $t['history']));
            $totals['statements_to_add'] += (int)($s['statement'] === 'add');
            $totals['warnings'] += count($s['warnings']);
        }
        return $totals;
    }

    private static function finish(array $plan): array {
        $plan['error_count'] = count($plan['errors']); $plan['errors'] = array_slice($plan['errors'], 0, self::ERRORS_SHOWN);
        $plan['fingerprint'] = hash('sha256', json_encode($plan, JSON_INVALID_UTF8_SUBSTITUTE));
        return $plan;
    }

    // Whether a transaction is on the side of this account a line of this sign is: money out of it, or money into it. One
    // kept as history only can be either, unless its note says another bank's statement showed it.
    private static function faces(array $t, int $account, int $amount, ?string $bank): bool {
        if (!$t['history']) return $amount < 0 ? $t['from_account_id'] === $account : $t['to_account_id'] === $account;
        if ($t['type'] !== ($amount < 0 ? 'expense' : 'income')) return false;
        return $bank === null || !preg_match('/^(.+?) statement, posted /u', (string)$t['note'], $m) || Rules::fold($m[1]) === Rules::fold($bank);
    }

    // Whether another line of this account's statements already marked the transaction as shown.
    private static function claimed(array $t, int $account, array $refs): bool {
        $ref = (string)$t['external_ref'];
        return str_starts_with($ref, "stmt:$account:") && !in_array($ref, $refs, true);
    }

    // How many days apart a line and a transaction are, or null when they are too far apart to match. Once Fluent knows
    // the day the bank posted a charge, only a line from that day is it. A transfer posts on two statements, maybe on two days.
    private static function distance(array $t, array $line): ?int {
        if ($t['posted_on'] !== null) {
            if ($t['type'] !== 'transfer') return $t['posted_on'] === $line['date'] ? 0 : null;
            $d = abs(self::days($t['posted_on'], $line['date']));
        } else {
            $d = abs(self::days($t['occurred_on'], $line['date']));
            if ($line['purchase_date'] !== null) $d = min($d, abs(self::days($t['occurred_on'], $line['purchase_date'])));
        }
        return $d <= self::WINDOW ? $d : null;
    }

    // Whether the bank's text mentions the transaction's name.
    private static function likeness(array $t, array $line): int {
        $name = self::words((string)$t['merchant']);
        return $name && array_intersect_key($name, self::words($line['description'] . ' ' . $line['merchant'])) ? 1 : 0;
    }

    private static function words(string $text): array {
        static $seen = [];
        if (isset($seen[$text])) return $seen[$text];
        $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', Rules::fold($text)) ?: [], fn($w) => mb_strlen($w) >= 4 && !in_array($w, self::COMMON, true));
        return $seen[$text] = array_fill_keys($words, true);
    }

    // The transactions of an account whose day is near the line's: the day it posted, or the day of the purchase.
    private static function nearby(array $byDay, array $line): array {
        $ids = [];
        foreach (array_unique(array_filter([$line['date'], $line['purchase_date']])) as $center)
            for ($d = -self::WINDOW; $d <= self::WINDOW; $d++) foreach ($byDay[self::shift($center, $d)] ?? [] as $id) $ids[$id] = $id;
        return array_values($ids);
    }

    // A transaction matches once on each account's statements. One kept as history only goes into one account, so it matches once.
    private static function key(array $t, int $account): string { return $t['history'] ? "h{$t['id']}" : "{$t['id']}|$account"; }

    // A name for a line no rule names: its text, without the reference numbers banks put first.
    private static function merchant(string $description): string {
        $parts = array_filter(array_map(fn($p) => trim(preg_replace('/^\d{5,}\s+/', '', trim($p)) ?? $p), explode(' · ', $description)), fn($p) => $p !== '');
        return mb_substr(implode(' · ', $parts) ?: $description, 0, 120);
    }

    private static function known(array $object, array $fields): void {
        foreach (array_keys($object) as $field) if (!in_array($field, $fields, true)) throw new InvalidArgumentException("\"$field\" isn’t a field Fluent knows. Check its spelling.");
    }
    private static function date(mixed $value, string $field): string {
        $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (!$date || $date->format('Y-m-d') !== $value || $value < '1900-01-01' || $value > '2100-12-31') throw new InvalidArgumentException("\"$field\" is a real day, written like 2026-11-05.");
        return $value;
    }
    private static function signedCents(mixed $value, string $field): int {
        $problem = "\"$field\" is a number with up to two decimals, like 1520.75 or -80.00.";
        $negative = (is_int($value) || is_float($value)) ? $value < 0 : (is_string($value) && str_starts_with(trim($value), '-'));
        if ($negative) $value = is_string($value) ? substr(trim($value), 1) : -$value;
        $text = match (true) {
            is_int($value) => (string)$value,
            is_float($value) => (float)sprintf('%.2f', $value) === $value ? sprintf('%.2f', $value) : '',
            is_string($value) => trim($value),
            default => '',
        };
        if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $text, $parts)) throw new InvalidArgumentException($problem);
        $whole = ltrim($parts[1], '0');
        if (strlen($whole) > self::WHOLE_DIGITS) throw new InvalidArgumentException("\"$field\" is too large.");
        $cents = (int)$whole * 100 + (int)str_pad($parts[2] ?? '', 2, '0');
        return $negative ? -$cents : $cents;
    }
    private static function text(mixed $value, string $field, int $limit): ?string {
        if ($value === null) return null;
        if (!is_string($value)) throw new InvalidArgumentException("\"$field\" is text, or null to leave it empty.");
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        if ($value === '') return null;
        if (mb_strlen($value) > $limit) throw new InvalidArgumentException("\"$field\" can be at most $limit characters.");
        return $value;
    }
    private static function money(int $cents): string { return ($cents < 0 ? '−$' : '$') . number_format(abs($cents) / 100, 2); }
    private static function dayText(string $date): string { return DateTimeImmutable::createFromFormat('!Y-m-d', $date)->format('j M Y'); }
    private static function shift(string $date, int $days): string {
        static $seen = [];
        return $seen["$date$days"] ??= DateTimeImmutable::createFromFormat('!Y-m-d', $date)->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }
    private static function days(string $from, string $to): int { return self::dayNumber($to) - self::dayNumber($from); }
    private static function dayNumber(string $date): int {
        static $seen = [];
        return $seen[$date] ??= intdiv(DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'))->getTimestamp(), 86400);
    }
}
