<?php
// FundedControl Hyro paste importer: preview (read-only) and confirm (one transaction, re-parses the paste).
// Posted values are only challenge_id, source_tz, the pasted text and per-row decisions; never trade data.
require_once __DIR__ . '/../hyro_parser.php';

class HyroImportException extends Exception {}

class HyroImportController {
    const ENTRY_TOLERANCE = 0.001; // +/-0.1% of Hyro's entry price

    private $db;
    private $uid;

    public function __construct() {
        $this->db = getDB();
        $this->uid = uid();
    }

    public function preview() { $this->respond(fn() => $this->handlePreview(jsonInput())); }

    public function confirm() { $this->respond(fn() => $this->handleConfirm(jsonInput())); }

    private function respond(callable $fn): void {
        try {
            $out = $fn();
        } catch (HyroImportException | HyroParseException $e) {
            jsonError($e->getMessage());
        }
        jsonResponse($out);
    }

    public function handlePreview(array $d, ?DateTimeImmutable $now = null): array {
        [$challenge, $parsed] = $this->load($d, $now);
        $rows = $this->plan($challenge, $parsed['trades']);
        $counts = ['total' => count($rows), 'already_imported' => 0, 'flagged' => 0, 'ambiguous' => 0, 'candidate' => 0, 'new' => 0, 'possible_duplicate' => 0];
        $out = [];
        foreach ($rows as $r) {
            $counts[$r['status']]++;
            $t = $r['trade'];
            $out[] = [
                'key' => $r['key'], 'status' => $r['status'], 'existing_trade_id' => $r['existing_id'],
                'fingerprint' => $t['fingerprint'], 'upgrade_external_id' => $r['upgrade'], 'possible_duplicate_ids' => $r['dup_ids'],
                'symbol' => $t['symbol'], 'direction' => $t['direction'], 'qty' => $t['qty'],
                'entry_price' => $t['entry_price'], 'exit_price' => $t['exit_price'],
                'time_in_local' => $t['time_in_local'], 'time_in_utc' => $t['time_in_utc'],
                'time_out_local' => $t['time_out_local'], 'time_out_utc' => $t['time_out_utc'],
                'trade_date' => $t['trade_date'], 'close_date' => $t['close_date'],
                'pnl' => $t['pnl'], 'fees' => $t['fees'], 'funding' => $t['funding'], 'net_pnl' => $t['net_pnl'],
                'result' => $t['result'], 'exit_reason' => $t['exit_reason'], 'external_id_kind' => $t['external_id_kind'],
                'warnings' => $t['warnings'], 'flags' => $t['flags'], 'sign_reason' => $r['sign_reason'],
                'candidates' => $r['candidates'], 'unmatchable_open_trade_ids' => $r['unmatchable'],
            ];
        }
        $warnings = [];
        if (!preg_match('/hyro/i', (string) ($challenge['prop_firm'] ?? ''))) {
            $warnings[] = 'This challenge\'s prop firm is "' . ($challenge['prop_firm'] ?? '') . '", which does not look like HyroTrader. Check you picked the right challenge.';
        }
        return [
            'success' => true, 'challenge_id' => (int) $challenge['id'], 'source_tz' => $parsed['source_tz'],
            'counts' => $counts, 'rows' => $out, 'skipped_open_positions' => $parsed['skipped_open_positions'],
            'warnings' => $warnings,
        ];
    }

    public function handleConfirm(array $d, ?DateTimeImmutable $now = null): array {
        [$challenge, $parsed] = $this->load($d, $now);
        $rows = $this->plan($challenge, $parsed['trades']);
        $decisions = $d['decisions'] ?? [];
        if (!is_array($decisions)) throw new HyroImportException('Decisions must be a list.');
        $byKey = [];
        foreach ($rows as $r) $byKey[$r['key']] = $r;
        foreach ($decisions as $key => $dec) {
            if (!isset($byKey[$key])) throw new HyroImportException('A decision refers to a trade that is not in this paste.');
            $act = is_array($dec) ? ($dec['action'] ?? '') : '';
            if (!in_array($act, ['match', 'insert', 'skip'], true)) throw new HyroImportException("Unknown decision \"$act\" for {$byKey[$key]['trade']['symbol']}.");
        }

        $res = ['inserted' => 0, 'matched' => 0, 'already_imported' => 0, 'upgraded' => 0, 'skipped' => 0, 'no_decision' => 0];
        $flagged = [];
        $results = [];
        $claimed = [];
        $label = null;

        try {
            $this->db->beginTransaction();
            foreach ($rows as $r) {
                $t = $r['trade'];
                $label = "{$t['symbol']} {$t['direction']} closed {$t['close_date']} ({$r['key']})";
                $dec = $decisions[$r['key']] ?? null;
                $act = $dec['action'] ?? null;

                if ($r['status'] === 'already_imported') {
                    $res['already_imported']++;
                    if ($r['upgrade']) { $this->upgradeKey($challenge, $r['existing_id'], $r['key']); $res['upgraded']++; }
                    $results[] = ['key' => $r['key'], 'result' => 'already_imported', 'trade_id' => $r['existing_id']];
                    continue;
                }
                if ($act === null) { $res['no_decision']++; $results[] = ['key' => $r['key'], 'result' => 'no_decision']; continue; }
                if ($act === 'skip') { $res['skipped']++; $results[] = ['key' => $r['key'], 'result' => 'skipped']; continue; }
                if ($r['status'] === 'flagged' || $t['flags']) { $flagged[] = "$label: " . implode(' ', $t['flags']); $results[] = ['key' => $r['key'], 'result' => 'flagged']; continue; }

                if ($act === 'match') {
                    $tradeId = (int) ($dec['trade_id'] ?? 0);
                    $cand = null;
                    foreach ($r['candidates'] as $c) if ($c['id'] === $tradeId) $cand = $c;
                    if (!$cand) throw new HyroImportException('The chosen trade is not one of the candidates for this row.');
                    if (isset($claimed[$tradeId])) throw new HyroImportException("Trade #$tradeId is chosen for more than one row.");
                    $claimed[$tradeId] = true;
                    $reason = $this->applyMatch($challenge, $t, $tradeId);
                    if ($reason !== null) { $flagged[] = "$label: $reason"; $results[] = ['key' => $r['key'], 'result' => 'flagged']; unset($claimed[$tradeId]); continue; }
                    $res['matched']++;
                    $results[] = ['key' => $r['key'], 'result' => 'matched', 'trade_id' => $tradeId];
                } else {
                    $reason = $this->signMismatchReason($t['result'], (float) $t['net_pnl'], null);
                    if ($reason !== null) { $flagged[] = "$label: $reason"; $results[] = ['key' => $r['key'], 'result' => 'flagged']; continue; }
                    $newId = $this->insertNew($challenge, $t);
                    $res['inserted']++;
                    $results[] = ['key' => $r['key'], 'result' => 'inserted', 'trade_id' => $newId];
                }
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw new HyroImportException('Import failed, nothing was written. Row ' . ($label ?? '?') . ': ' . $e->getMessage());
        }

        return ['success' => true] + $res + ['flagged_for_review' => $flagged, 'results' => $results];
    }

    // ── SHARED ────────────────────────────────────────────────

    /** Validates ownership, then re-parses the pasted text. Returns [challenge, parsed]. */
    private function load(array $d, ?DateTimeImmutable $now): array {
        $challengeId = validId($d['challenge_id'] ?? 0);
        if (!$challengeId) throw new HyroImportException('Select a challenge first.');
        $cs = $this->db->prepare("SELECT * FROM challenges WHERE id=? AND user_id=?");
        $cs->execute([$challengeId, $this->uid]);
        $challenge = $cs->fetch();
        if (!$challenge) throw new HyroImportException('Challenge not found.');

        $text = fn(string $k) => trim((string) ($d[$k] ?? '')) === '' ? null : (string) $d[$k];
        if ($text('trade_history') === null) throw new HyroImportException('Paste Hyro\'s Trade History first.');
        $opts = ['source_tz' => trim((string) ($d['source_tz'] ?? '')) ?: HYRO_DEFAULT_SOURCE_TZ];
        if ($now) $opts['now'] = $now;
        $parsed = hyro_build_trades($text('trade_history'), $text('order_history'), $text('details'), $text('positions'), $opts);
        return [$challenge, $parsed];
    }

    /** One planned row per parsed trade: status, existing row or candidate manual rows. Read-only. */
    private function plan(array $challenge, array $trades): array {
        $rows = [];
        foreach ($trades as $t) {
            $row = ['key' => $t['external_id'], 'trade' => $t, 'status' => 'new', 'existing_id' => null, 'candidates' => [], 'unmatchable' => [], 'sign_reason' => null, 'upgrade' => false, 'dup_ids' => []];

            [$found, $upgrade, $dups] = $this->findExisting($challenge, $t);
            if ($found) {
                $row['status'] = 'already_imported';
                $row['existing_id'] = $found;
                $row['upgrade'] = $upgrade;
            } elseif ($dups) {
                $row['status'] = 'possible_duplicate';
                $row['dup_ids'] = $dups;
            } elseif ($t['flags']) {
                $row['status'] = 'flagged';
            } else {
                [$row['candidates'], $row['unmatchable']] = $this->candidates($challenge, $t);
                $row['status'] = count($row['candidates']) > 1 ? 'ambiguous' : (count($row['candidates']) === 1 ? 'candidate' : 'new');
                if (!$row['candidates']) $row['sign_reason'] = $this->signMismatchReason($t['result'], (float) $t['net_pnl'], null);
            }
            $rows[] = $row;
        }
        $uses = [];
        foreach ($rows as $r) foreach ($r['candidates'] as $c) $uses[$c['id']] = ($uses[$c['id']] ?? 0) + 1;
        foreach ($rows as &$r) foreach ($r['candidates'] as &$c) $c['contested'] = $uses[$c['id']] > 1;
        unset($r, $c);
        return $rows;
    }

    /** Lookup order: external_id, then fingerprint. Returns [trade id|null, upgrade key?, ids sharing the fingerprint]. */
    private function findExisting(array $challenge, array $t): array {
        $base = "SELECT id, external_id FROM trades WHERE challenge_id=? AND user_id=? AND external_source='hyro'";
        $q = $this->db->prepare("$base AND external_id=? LIMIT 1");
        $q->execute([$challenge['id'], $this->uid, $t['external_id']]);
        if ($id = $q->fetchColumn()) return [(int) $id, false, []];

        $q = $this->db->prepare("$base AND external_fingerprint=? ORDER BY id");
        $q->execute([$challenge['id'], $this->uid, $t['fingerprint']]);
        $newIsSynthetic = $t['external_id_kind'] === 'synthetic';
        $same = [];
        foreach ($q->fetchAll() as $row) {
            if ($newIsSynthetic || str_starts_with((string) $row['external_id'], 'syn:')) $same[] = $row; // two different real order ids are two trades
        }
        if (count($same) === 1) return [(int) $same[0]['id'], !$newIsSynthetic, []];
        return [null, false, array_map(fn($r) => (int) $r['id'], $same)];
    }

    private function upgradeKey(array $challenge, int $tradeId, string $orderId): void {
        $this->db->prepare("UPDATE trades SET external_id=? WHERE id=? AND user_id=? AND challenge_id=? AND external_source='hyro' AND external_id LIKE 'syn:%'")
            ->execute([$orderId, $tradeId, $this->uid, $challenge['id']]);
    }

    /** Open manual rows: same pair/direction, entry within tolerance, no exit price, no external id, trade_date <= close date. */
    private function candidates(array $challenge, array $t): array {
        $s = $this->db->prepare(
            "SELECT id, trade_date, entry_price, stop_loss, take_profit FROM trades
             WHERE challenge_id=? AND user_id=? AND pair=? AND direction=? AND exit_price IS NULL AND external_id IS NULL
             AND source <> 'backtest' AND trade_date <= ? ORDER BY trade_date, id"
        );
        $s->execute([$challenge['id'], $this->uid, $t['symbol'], $t['direction'], $t['close_date']]);
        $cands = [];
        $unmatchable = [];
        foreach ($s->fetchAll() as $row) {
            if ($row['entry_price'] === null) { $unmatchable[] = (int) $row['id']; continue; }
            $diff = abs((float) $row['entry_price'] - $t['entry_price']) / $t['entry_price'];
            if ($diff > self::ENTRY_TOLERANCE + 1e-12) continue;
            $stop = $row['stop_loss'] !== null ? (float) $row['stop_loss'] : null;
            $r = $this->computeRMultiple($t, $stop);
            $cands[] = [
                'id' => (int) $row['id'], 'trade_date' => $row['trade_date'], 'entry_price' => (float) $row['entry_price'],
                'entry_diff_pct' => round($diff * 100, 4), 'stop_loss' => $stop,
                'take_profit' => $row['take_profit'] !== null ? (float) $row['take_profit'] : null,
                'r_multiple' => $r, 'sign_reason' => $this->signMismatchReason($t['result'], (float) $t['net_pnl'], $r),
            ];
        }
        return [$cands, $unmatchable];
    }

    /** Writes execution fields onto an existing manual row. Returns a sign-guard reason (nothing written) or null. */
    private function applyMatch(array $challenge, array $t, int $tradeId): ?string {
        $lock = $this->db->prepare("SELECT id, stop_loss, exit_price, external_id FROM trades WHERE id=? AND user_id=? AND challenge_id=? FOR UPDATE");
        $lock->execute([$tradeId, $this->uid, $challenge['id']]);
        $row = $lock->fetch();
        if (!$row) throw new HyroImportException("Trade #$tradeId was not found in this challenge.");
        if ($row['exit_price'] !== null || $row['external_id'] !== null) throw new HyroImportException("Trade #$tradeId is already closed or imported.");

        $stop = $row['stop_loss'] !== null ? (float) $row['stop_loss'] : null;
        $r = $this->computeRMultiple($t, $stop);
        $reason = $this->signMismatchReason($t['result'], (float) $t['net_pnl'], $r);
        if ($reason !== null) return $reason;

        $set = ['exit_price=?', 'lot_size=?', 'pnl=?', 'net_pnl=?', 'result=?', "external_source='hyro'", 'external_id=?', 'external_fingerprint=?', "source='import'"];
        $p = [$t['exit_price'], $t['qty'], $t['pnl'], $t['net_pnl'], $t['result'], $t['external_id'], $t['fingerprint']];
        foreach (['fees' => 'fees', 'funding' => 'funding', 'time_in_utc' => 'time_in', 'time_out_utc' => 'time_out', 'exit_reason' => 'exit_reason'] as $from => $col) {
            if ($t[$from] !== null) { $set[] = "$col=?"; $p[] = $t[$from]; }
        }
        if ($r !== null) {
            $set[] = "r_multiple=?, risk_amount=?, r_multiple_source='recorded'";
            $p[] = $r;
            $p[] = round(abs($t['entry_price'] - $stop) * $t['qty'], 4);
        }
        $p[] = $tradeId; $p[] = $this->uid; $p[] = $challenge['id'];
        $this->db->prepare('UPDATE trades SET ' . implode(', ', $set) . ' WHERE id=? AND user_id=? AND challenge_id=?')->execute($p);

        $f = computeTradeRiskFields($this->db, $tradeId);
        $this->db->prepare("UPDATE trades SET actual_risk_pct=?, risk_deviation_pct=?, target_r=?, clean_rep=?, exit_quality=? WHERE id=? AND user_id=?")
            ->execute([$f['actual_risk_pct'], $f['risk_deviation_pct'], $f['target_r'], $f['clean_rep'], $f['exit_quality'], $tradeId, $this->uid]);
        return null;
    }

    private function insertNew(array $challenge, array $t): int {
        $this->db->prepare(
            "INSERT INTO trades
                (user_id, challenge_id, trade_date, session, time_in, time_out, pair, direction,
                 entry_price, stop_loss, take_profit, exit_price, lot_size, fees, funding, pnl, net_pnl,
                 result, exit_reason, source, external_source, external_id, external_fingerprint, r_multiple)
             VALUES (?,?,?,NULL,?,?,?,?, ?,NULL,NULL,?,?,?,?,?,?, ?,?,'import','hyro',?,?,NULL)"
        )->execute([
            $this->uid, $challenge['id'], $t['trade_date'], $t['time_in_utc'], $t['time_out_utc'], $t['symbol'], $t['direction'],
            $t['entry_price'], $t['exit_price'], $t['qty'], $t['fees'], $t['funding'], $t['pnl'], $t['net_pnl'],
            $t['result'], $t['exit_reason'], $t['external_id'], $t['fingerprint'],
        ]);
        $id = (int) $this->db->lastInsertId();
        persistTradeRiskFields($this->db, $id, $this->uid, computeTradeRiskFields($this->db, $id));
        return $id;
    }

    private function computeRMultiple(array $t, ?float $stop): ?float {
        if ($stop === null) return null;
        $risk = abs($t['entry_price'] - $stop);
        if ($risk <= 0) return null;
        $r = $t['direction'] === 'Short' ? ($t['entry_price'] - $t['exit_price']) / $risk : ($t['exit_price'] - $t['entry_price']) / $risk;
        return round($r, 4);
    }

    /** Same rule as BitfundedImportController::signMismatchReason(): fees can't turn a Loss or negative R into profit. */
    private function signMismatchReason(string $result, float $net, ?float $rMultiple): ?string {
        if ($result === 'Loss' && $net > 0) return "result is Loss but net P&L is $net";
        if ($rMultiple !== null && $rMultiple < 0 && $net > 0) return "R is $rMultiple but net P&L is $net";
        return null;
    }
}
