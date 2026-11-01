<?php
/**
 * FundedControl — Bitfunded Paste Importer (v3.16.1)
 * Handles: preview_bitfunded_import, confirm_bitfunded_import
 *
 * v3.16.1 (Phase 1b, B2): after each matched-row UPDATE or new-row INSERT, recomputes
 * actual_risk_pct/target_r/clean_rep/exit_quality via helpers.php::computeTradeRiskFields()
 * now that real fill data (entry_price, lot_size, exit_reason) exists. Never touches
 * stop_loss/take_profit — those stay exactly whatever the trader set pre-entry (v3.16.1
 * B1), or NULL for an unattended new import, same as before this release.
 *
 * Replaces thirteen migration files' worth of hand-typing with a page that parses
 * Bitfunded's own Position History (and, optionally, Transaction History for funding)
 * directly. See CLAUDE.md v3.14.0 for the full division-of-responsibility rationale —
 * this controller only ever writes execution fields (time_in, time_out, entry_price,
 * exit_price, lot_size, fees, pnl, net_pnl, result, exit_reason, source) and never
 * touches trade_variables, emotion_tag, setup_grade, the three note columns, stop_loss,
 * take_profit, strategy_id, screenshots, or a trade's id.
 *
 * v3.17.3 added `funding` (per-trade, via bf_attribute_funding() in bitfunded_parser.php)
 * to that execution-field set — nullable, defaulting NULL not 0, never backfilled onto a
 * row imported before that release. It briefly fed into `net_pnl` too
 * (`pnl - fees - COALESCE(funding, 0)`); **v3.18.1 removed that** — a matched trade's own
 * attributed funding is already a subset of the whole-paste `funding_total` this same
 * `confirm()` writes to `challenges.funding_adjustment` below, so netting it into both
 * double-subtracted it (see CLAUDE.md v3.18.1 for the incident this closes — the
 * Bitfunded Altcoin sidebar balance sat ~$1.60 short of Bitfunded's own reported figure
 * because of exactly this). `trades.funding` is kept and written (display-only: shows
 * what was attributed to this specific position) but never feeds `challenges.
 * funding_adjustment` — that account-wide figure is `helpers.php::challengeBalance()`'s
 * one real funding number, subtracted exactly once.
 *
 * `net_pnl` was `pnl - fees`, full stop, from v3.18.1 through v3.27.3 — **v3.27.4
 * changed the basis for a margin-era position specifically** (see bf_reconcile_trade_
 * funding() in bitfunded_parser.php): Position History's own card `pnl` is gross of
 * whatever funding margin era already netted out of Close Position's own returned
 * amount, so `pnl - fees` silently dropped that funding — real on live, ~$17.46 on one
 * account (CLAUDE.md v3.27.4). `net_pnl` is now `realised_pnl - fees`, where
 * `realised_pnl` is the ledger's own exact figure for a margin-era position (Close
 * Position's Amount plus its own matched Open Position row(s)) and `pnl` unchanged for
 * everything else (zero era, or no Transaction History pasted at all). `trades.pnl`
 * itself is NEVER written as `realised_pnl` — it stays Position History's own card value
 * regardless of era, because matchAll()'s own re-import matching compares an incoming
 * paste's `pnl` against the STORED `trades.pnl` within a tight 0.01 tolerance; storing the
 * ledger figure there instead would make every margin-era trade fail its own re-import
 * match by the full funding amount.
 *
 * v3.14.1 adds one narrow exception: for a MATCHED row only, if the existing trade
 * already has a stop_loss on file (set pre-entry, before this execution data ever
 * landed), r_multiple/risk_amount/r_multiple_source='recorded' are computed from that
 * stop against Bitfunded's own entry/exit and written alongside the execution fields —
 * see CLAUDE.md v3.14.1 for why this was a real, deliberately-flagged gap in v3.14.0.
 * A 'new' row is never given a stop_loss by this importer (stop_loss stays NULL, per the
 * division of responsibility above), so this never applies to inserts, and a matched row
 * with no stop_loss on file is left exactly as untouched as before — r_multiple/
 * risk_amount/r_multiple_source are simply omitted from that row's UPDATE.
 *
 * preview() and confirm() both re-parse the pasted text from the request on every call —
 * there is no server-side session cache of a prior preview. This keeps the two actions
 * stateless and guarantees confirm() always acts on exactly what's currently in the
 * textareas, not a preview computed against data that may have changed since.
 */
require_once __DIR__ . '/../bitfunded_parser.php';

class BitfundedImportController {
    const MATCH_WINDOW_SECONDS = 600; // +/-10 minutes, per CLAUDE.md v3.14.0 §4
    const PNL_MATCH_TOLERANCE = 0.01; // v3.14.4 -- see matchAll()

    private $db;
    private $uid;

    public function __construct() {
        $this->db = getDB();
        $this->uid = uid();
    }

    public function preview() {
        $d = jsonInput();
        [$challenge, $positions, $funding] = $this->parseRequest($d);

        $matches = $this->matchAll($challenge['id'], $positions);
        $counts = ['total' => 0, 'new' => 0, 'matched' => 0, 'attention' => 0];
        $rows = [];
        // v3.17.3 §3 — Part 2's matchOpenRow() branch flags 'no_entry_price' whenever it
        // resolved a row (matched or attention) against an open trade that has no
        // entry_price on file. This is the exact failure mode from the v3.17.3 incident,
        // so it's surfaced here as its own loud, explicit list — never left to the
        // ordinary attention-card text alone, and never silent just because this
        // particular pass happened to resolve to exactly one candidate.
        $noEntryPriceWarnings = [];
        // v3.27.4 — aggregate across every row actually eligible for ledger reconciliation
        // (not 'attention' rows, which are never written), surfaced as its own preview
        // line so Acrob can see the total before confirming, not only discover it per-row.
        $marginEraCount = 0;
        $marginEraFundingTotal = 0.0;
        foreach ($positions as $i => $p) {
            $m = $matches[$i];
            $counts['total']++;
            // v3.27.4 — bf_reconcile_trade_funding() replaces a direct bf_attribute_funding()
            // call here: for a margin-era position it also hands back the ledger's own exact
            // realised PnL (confirm() uses this for net_pnl; shown here too so the preview's
            // own numbers match what confirming will actually write). Named 'position_funding'
            // for continuity with pre-v3.27.4 responses, distinct from the top-level 'funding'
            // key below (the whole parsed Transaction History result).
            $reconciled = ($funding !== null && $m['status'] !== 'attention')
                ? bf_reconcile_trade_funding($funding['rows'], $p['pair'], $p['time_in'], $p['time_out'], $p['pnl'])
                : null;

            // v3.31.0 — a reconciliation the parser itself couldn't trust (funding gap
            // guard) is surfaced as an ordinary 'attention' row, same as any other
            // ambiguous match: nothing downstream reads position_funding/realised_pnl as
            // real for it, and the existing attention card already renders 'reason'.
            if ($m['status'] !== 'attention' && $reconciled !== null && $reconciled['era'] === 'flagged') {
                $m = ['status' => 'attention', 'reason' => $reconciled['flag_reason']];
            }

            $positionFunding = $reconciled['funding'] ?? null;
            $realisedPnl = $reconciled['realised_pnl'] ?? $p['pnl'];

            // v3.31.0 — sign-consistency check, same rule confirm() enforces before
            // writing anything: a Win/Loss result that disagrees with net_pnl's own sign
            // (or R's, once a stop exists) is never silently shown as a clean match.
            if ($m['status'] !== 'attention') {
                $result = $p['pnl'] > 0 ? 'Win' : ($p['pnl'] < 0 ? 'Loss' : 'Break Even');
                $net = round($realisedPnl - $p['fees'], 4);
                $previewRMultiple = $this->computeRMultiple($p, $m['stop_loss'] ?? null);
                $mismatch = $this->signMismatchReason($result, $net, $previewRMultiple);
                if ($mismatch !== null) {
                    $m = ['status' => 'attention', 'reason' => $mismatch];
                }
            }

            if ($reconciled !== null && $reconciled['era'] === 'margin') {
                $marginEraCount++;
                $marginEraFundingTotal += $reconciled['funding'];
            }
            $counts[$m['status']]++;
            $rows[] = [
                'line' => $p['line'], 'pair' => $p['pair'], 'direction' => $p['direction'],
                'time_in' => $p['time_in'], 'entry_price' => $p['entry_price'], 'pnl' => $p['pnl'],
                'fees' => $p['fees'], 'exit_reason' => $p['exit_reason'],
                'status' => $m['status'], 'trade_id' => $m['trade_id'] ?? null, 'reason' => $m['reason'] ?? null,
                'no_entry_price' => $m['no_entry_price'] ?? false,
                'position_funding' => $positionFunding,
                'realised_pnl' => $realisedPnl,
            ];
            if ($m['no_entry_price'] ?? false) {
                $noEntryPriceWarnings[] = "{$p['pair']} {$p['direction']} — open trade found with no entry price. " .
                    "Add the fill price to that trade before importing, or this will be logged as a new trade.";
            }
        }

        $reconciliation = $this->reconciliation($challenge, $positions, $matches, $funding, $d['manual_balance'] ?? null);

        jsonResponse([
            'success' => true,
            'challenge_id' => $challenge['id'],
            'counts' => $counts,
            'rows' => $rows,
            'funding' => $funding,
            'margin_era_funding' => ['count' => $marginEraCount, 'total' => round($marginEraFundingTotal, 4)],
            'reconciliation' => $reconciliation,
            'no_entry_price_warnings' => $noEntryPriceWarnings,
        ]);
    }

    public function confirm() {
        $d = jsonInput();
        [$challenge, $positions, $funding] = $this->parseRequest($d);

        $matches = $this->matchAll($challenge['id'], $positions);

        $inserted = 0; $updated = 0; $attention = 0;
        $flaggedForReview = [];

        try {
            $this->db->beginTransaction();

            foreach ($positions as $i => $p) {
                $m = $matches[$i];
                if ($m['status'] === 'attention') { $attention++; continue; }

                $result = $p['pnl'] > 0 ? 'Win' : ($p['pnl'] < 0 ? 'Loss' : 'Break Even');
                // v3.17.3 — $p['fees'] here is Position History's own combined Fee field
                // ONLY, unchanged from before this release. Transaction History's
                // 'Opening fee'/'Closing fee' rows (read into $funding['rows'] purely for
                // the margin/funding derivation below) are never added to it — they're
                // the same cost reported twice by Bitfunded at two different
                // granularities, not two separate costs. Confirmed against a real paste:
                // TRX's Opening fee (6.9769) + Closing fee (6.9404) = 13.9173, matching
                // the card's own combined Fee (13.9175) to the same sub-cent rounding gap
                // already documented elsewhere in this codebase (CLAUDE.md v3.13.2/
                // v3.13.4) — not a discrepancy to reconcile, just confirmation this is the
                // same money counted once, not a second cost to add in.
                //
                // $positionFunding is null whenever Transaction History wasn't
                // pasted, or this specific position's Open/Close Position rows aren't in
                // what was pasted (bf_reconcile_trade_funding()'s own null cases) —
                // "unknown," never a guessed 0, so trades.funding stores that same null
                // rather than 0.
                //
                // v3.27.4 — $realisedPnl replaces $p['pnl'] as $net's own basis for a
                // margin-era position specifically: Position History's own card PnL is
                // gross of the funding margin era already nets out of Close Position's
                // own returned amount, so using it for net_pnl silently dropped that
                // funding (confirmed live — CLAUDE.md v3.27.4, a real ~$17.46 hole). The
                // ledger's own Close Position amount + matched Open Position amount(s) is
                // exact to 4 decimals and carries no such gap. trades.pnl itself is left as
                // $p['pnl'] regardless of era — matchAll()'s own re-import matching
                // compares an incoming paste's $p['pnl'] against the STORED trades.pnl
                // within a tight 0.01 tolerance (see matchAll()'s own doc comment); writing
                // the ledger figure there instead would make every margin-era trade fail
                // its own re-import match by the full funding amount, far outside that
                // tolerance. v3.18.1's division still holds for zero era / unmatched ledger
                // rows: $net stays $p['pnl'] - fees there, funding stays display-only, never
                // folded into $net or challenges.funding_adjustment (that total comes from
                // parseTransactionHistory()'s own counted-rows-only funding_total, entirely
                // separate from this per-trade figure).
                $reconciled = $funding !== null
                    ? bf_reconcile_trade_funding($funding['rows'], $p['pair'], $p['time_in'], $p['time_out'], $p['pnl'])
                    : null;

                // v3.31.0 — a reconciliation the parser itself couldn't trust (funding
                // gap guard) is never written as if it were real: skipped and surfaced
                // for manual review, same 'attention' treatment as any ambiguous match.
                if ($reconciled !== null && $reconciled['era'] === 'flagged') {
                    $attention++;
                    $flaggedForReview[] = "{$p['pair']} {$p['direction']} {$p['time_in']} — {$reconciled['flag_reason']}";
                    continue;
                }

                $positionFunding = $reconciled['funding'] ?? null;
                $realisedPnl = $reconciled['realised_pnl'] ?? $p['pnl'];
                $net = round($realisedPnl - $p['fees'], 4);
                $exitReasonForDb = $p['exit_reason'] !== '' ? $p['exit_reason'] : null;

                // §5: R is measurable, not estimated, once a real stop_loss exists —
                // only ever computed here when the existing matched row already carries
                // one; never invented, never overwriting an estimated value that has none.
                $rMultiple = $m['status'] === 'matched' ? $this->computeRMultiple($p, $m['stop_loss']) : null;
                $riskAmount = $rMultiple !== null ? round(abs($p['entry_price'] - $m['stop_loss']) * $p['lot_size'], 4) : null;

                // v3.31.0 sign-consistency guard (CLAUDE.md v3.31.0) — never save a
                // trade whose net_pnl sign disagrees with its own result or R; flag it
                // for review instead, same non-silent rule as the guard above.
                $signMismatch = $this->signMismatchReason($result, $net, $rMultiple);
                if ($signMismatch !== null) {
                    $attention++;
                    $flaggedForReview[] = "{$p['pair']} {$p['direction']} {$p['time_in']} — $signMismatch";
                    continue;
                }

                if ($m['status'] === 'matched') {
                    $sql = "UPDATE trades SET trade_date=?, time_in=?, time_out=?, entry_price=?, exit_price=?,
                            lot_size=?, fees=?, funding=?, pnl=?, net_pnl=?, result=?, exit_reason=?, source='import'";
                    $params = [
                        substr($p['time_in'], 0, 10), $p['time_in'], $p['time_out'], $p['entry_price'], $p['exit_price'],
                        $p['lot_size'], $p['fees'], $positionFunding, $p['pnl'], $net, $result, $exitReasonForDb,
                    ];

                    if ($rMultiple !== null) {
                        $sql .= ", r_multiple=?, risk_amount=?, r_multiple_source='recorded'";
                        $params[] = $rMultiple;
                        $params[] = $riskAmount;
                    }

                    $sql .= " WHERE id=? AND challenge_id=?";
                    $params[] = $m['trade_id'];
                    $params[] = $challenge['id'];
                    $this->db->prepare($sql)->execute($params);
                    $updated++;

                    // v3.16.1 B2: recompute actual_risk_pct/target_r/clean_rep/
                    // exit_quality now that real fill data (entry_price, lot_size,
                    // exit_reason) just landed. Never touches stop_loss/take_profit
                    // themselves — computeTradeRiskFields() only reads them, so whatever
                    // was set pre-entry (v3.16.1 B1) stays exactly as the trader left it.
                    // balance_at_day_start/planned_risk_pct are NOT recomputed here on
                    // purpose: they're a function of trade_date/challenge history, which
                    // this UPDATE doesn't change, and were already correct from the
                    // pre-entry save.
                    $riskFields = computeTradeRiskFields($this->db, $m['trade_id']);
                    $this->db->prepare(
                        "UPDATE trades SET actual_risk_pct=?, target_r=?, clean_rep=?, exit_quality=? WHERE id=?"
                    )->execute([
                        $riskFields['actual_risk_pct'], $riskFields['target_r'],
                        $riskFields['clean_rep'], $riskFields['exit_quality'], $m['trade_id'],
                    ]);
                } else { // new
                    $this->db->prepare(
                        "INSERT INTO trades
                            (user_id, challenge_id, trade_date, session, time_in, time_out, pair, direction,
                             entry_price, stop_loss, take_profit, exit_price, lot_size, fees, funding, pnl, net_pnl,
                             result, exit_reason, confidence, exec_score, fib_level, fsa_rules, notes,
                             strategy_id, emotion_tag, setup_grade, note_saw, note_why, note_unsure, source)
                         VALUES (?,?,?,NULL,?,?,?,?, ?,NULL,NULL,?,?,?,?,?,?, ?,?,NULL,NULL,NULL,NULL,NULL, NULL,NULL,NULL,NULL,NULL,NULL, 'import')"
                    )->execute([
                        $this->uid, $challenge['id'], substr($p['time_in'], 0, 10), $p['time_in'], $p['time_out'],
                        $p['pair'], $p['direction'],
                        $p['entry_price'], $p['exit_price'], $p['lot_size'], $p['fees'], $positionFunding, $p['pnl'], $net,
                        $result, $exitReasonForDb,
                    ]);
                    $newTradeId = (int)$this->db->lastInsertId();
                    // v3.16.1 B2: a brand-new import has no pre-entry data (stop_loss/
                    // take_profit stay NULL by this importer's own design), so
                    // actual_risk_pct/target_r/clean_rep resolve to null/null/0 here --
                    // but balance_at_day_start/planned_risk_pct and exit_quality
                    // ('unknown', since target_r is null) are real, useful facts even for
                    // an unattended import, and this is what lets EXIT_NO_TARGET count it
                    // correctly without waiting for a future edit to trigger the compute.
                    $riskFields = computeTradeRiskFields($this->db, $newTradeId);
                    persistTradeRiskFields($this->db, $newTradeId, $riskFields);
                    $inserted++;
                }
            }

            if ($funding !== null) {
                $this->db->prepare("UPDATE challenges SET funding_adjustment=? WHERE id=? AND user_id=?")
                    ->execute([$funding['funding_total'], $challenge['id'], $this->uid]);
            }

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            jsonError('Import failed, nothing was written: ' . $e->getMessage());
        }

        jsonResponse([
            'success' => true,
            'inserted' => $inserted,
            'updated' => $updated,
            'skipped_attention' => $attention,
            'funding_updated' => $funding !== null,
            'flagged_for_review' => $flaggedForReview,
        ]);
    }

    // ── SHARED ────────────────────────────────────────────────

    /**
     * v3.31.0 — shared by confirm() (writes r_multiple) and preview() (sign-consistency
     * check only), so both compute R the same way: §5's existing rule, only when the
     * matched row already carries a real stop_loss.
     */
    private function computeRMultiple(array $p, ?float $stopLoss): ?float {
        if ($stopLoss === null) return null;
        $riskPerUnit = abs($p['entry_price'] - $stopLoss);
        if ($riskPerUnit <= 0) return null;
        $r = $p['direction'] === 'Short'
            ? ($p['entry_price'] - $p['exit_price']) / $riskPerUnit
            : ($p['exit_price'] - $p['entry_price']) / $riskPerUnit;
        return round($r, 4);
    }

    /**
     * v3.31.0 — sign-consistency guard (CLAUDE.md v3.31.0, the ENAUSDT incident): a Win
     * result with negative net_pnl, a Loss result with positive net_pnl, or an R whose
     * sign disagrees with net_pnl, is never saved silently. Break Even is exempt — its
     * own gross pnl is 0 by definition, so fees alone routinely push net_pnl negative.
     */
    private function signMismatchReason(string $result, float $net, ?float $rMultiple): ?string {
        if ($result === 'Win' && $net < 0) return "result is Win but net P&L is $net";
        if ($result === 'Loss' && $net > 0) return "result is Loss but net P&L is $net";
        if ($rMultiple !== null) {
            if ($rMultiple > 0 && $net < 0) return "R is $rMultiple but net P&L is $net";
            if ($rMultiple < 0 && $net > 0) return "R is $rMultiple but net P&L is $net";
        }
        return null;
    }

    /** Validates the challenge, parses both boxes, returns [challenge, positions, funding|null]. Fails loudly on anything unrecognized — never partial-parses. */
    private function parseRequest($d): array {
        $challengeId = validId($d['challenge_id'] ?? 0);
        if (!$challengeId) jsonError('Select a challenge first.');
        $cs = $this->db->prepare("SELECT * FROM challenges WHERE id=? AND user_id=?");
        $cs->execute([$challengeId, $this->uid]);
        $challenge = $cs->fetch();
        if (!$challenge) jsonError('Challenge not found.');
        $challenge = enrichChallenge($this->db, $challenge);

        $positionsRaw = $d['position_history'] ?? '';
        if (trim($positionsRaw) === '') jsonError('Paste Bitfunded\'s Position History into Box 1 first.');
        try {
            $positions = parsePositionHistory($positionsRaw);
        } catch (BitfundedParseException $e) {
            jsonError($e->getMessage());
        }

        $funding = null;
        $txRaw = $d['transaction_history'] ?? '';
        if (trim($txRaw) !== '') {
            try {
                $funding = parseTransactionHistory($txRaw);
            } catch (BitfundedParseException $e) {
                jsonError($e->getMessage());
            }
        }

        return [$challenge, $positions, $funding];
    }

    /**
     * Matching rule (CLAUDE.md v3.14.0 §4, revised v3.14.4/v3.14.5/v3.14.6): pair +
     * direction exactly, entry_price consistent with the known corruption pattern (see
     * below), pnl within +/-0.01, time_in within +/-10 minutes. A ±5-minute (pair,
     * direction)-only window produced a false positive during the manual migrations this
     * importer replaces (BTCUSDT Long re-entries 4.5 minutes apart, same symbol, different
     * price and P&L — not a duplicate) — entry_price and pnl are not optional narrowing,
     * they're the actual duplicate signature.
     *
     * pnl is a tolerance, not an equality, because Bitfunded reports it at up to 4 decimal
     * places and this account's existing rows were hand-transcribed from screenshots at 2
     * (e.g. stored -98.68 against Bitfunded's real -98.6850) — an exact match would reject
     * every one of the 59 historical rows. 0.01 is comfortably inside that rounding gap
     * (at most half a cent) and nowhere near the dollars-wide gap between genuine distinct
     * trades that pair/direction/time-window already rule out.
     *
     * entry_price v3.14.5's 0.5% relative tolerance was itself wrong, confirmed against a
     * real full-account run: a full paste of challenge 6 with it in place still flagged 15
     * rows 'needs attention' purely on entry_price, spanning 0.9% off (ADA 0.1816 vs stored
     * 0.1800) to 100% off (PUMP 0.004412 vs stored 0.0000) — no single percentage covers
     * that range, because it isn't rounding error at all. Checking the actual stored values
     * against the incoming ones shows the real mechanism precisely: every historical
     * discrepancy is explained by TRUNCATING (not rounding — confirmed by JUP: 0.189
     * truncates to 0.18, matching the stored 0.1800, but *rounds* to 0.19, which would not)
     * the incoming price to exactly 2 decimal places. `entry_price` now matches if it's
     * either exactly equal to the incoming price (the normal case, and what keeps a
     * re-paste of already-correctly-imported rows idempotent) or equal to the incoming
     * price truncated to 2 decimals (the legacy hand-transcription case) — or if the
     * stored value is exactly 0, which is its own case: the pre-v3.14.5 DECIMAL(14,4)
     * column could truncate a genuinely sub-cent price to nothing, and no comparison
     * against a destroyed value can ever be meaningful, so a stored 0 accepts the match on
     * pair/direction/time/pnl alone rather than being compared at all.
     *
     * Three outcomes per row, never a silent guess:
     *   'new'       — no candidate at all.
     *   'matched'   — exactly one candidate consistent with the rule above.
     *   'attention' — more than one such candidate, or a near-match (same pair/direction/
     *                 time window, but entry_price or pnl doesn't fit) with zero exact
     *                 candidates. Nothing is written for these; the user decides.
     *
     * v3.17.3 — this branch above only ever considers a row that already HAS
     * entry_price/pnl/time_in on file (a previously-imported or hand-closed trade). It
     * can never see a manually-logged trade that's still open: entry_price, pnl, and
     * time_in are all NULL on such a row (see CLAUDE.md v3.17.3 for the incident — a
     * closed Bitfunded position inserted a duplicate instead of updating the existing
     * open manual row, because every one of this branch's comparisons against those
     * three columns evaluates to NULL, not TRUE, under SQL three-valued logic, and a
     * NULL AND'd into a WHERE clause silently drops the row rather than erroring). Below,
     * matchOpenRow() is the second branch that exists specifically to catch that case —
     * see its own docblock for the NULL-guard reasoning in each of its conditions.
     */
    private function matchAll($challengeId, array $positions): array {
        $out = [];
        foreach ($positions as $p) {
            $ts = strtotime($p['time_in']);
            $windowStart = date('Y-m-d H:i:s', $ts - self::MATCH_WINDOW_SECONDS);
            $windowEnd = date('Y-m-d H:i:s', $ts + self::MATCH_WINDOW_SECONDS);

            // NULL guard #1 (of three total in this method — see the v3.17.3 doc note
            // above): every one of entry_price/pnl/time_in in this query's WHERE clause
            // silently excludes a row where that column is NULL, rather than matching or
            // erroring. That's correct and intentional HERE — this branch is only meant
            // to find a row that already carries real execution data — but it's exactly
            // why a second branch below exists for the row shape this one structurally
            // cannot see.
            $exact = $this->db->prepare(
                "SELECT id, stop_loss FROM trades WHERE challenge_id=? AND pair=? AND direction=?
                 AND (entry_price = ? OR TRUNCATE(?, 2) = entry_price OR entry_price = 0)
                 AND ABS(pnl - ?) <= ? AND time_in BETWEEN ? AND ?"
            );
            $exact->execute([
                $challengeId, $p['pair'], $p['direction'],
                $p['entry_price'], $p['entry_price'],
                $p['pnl'], self::PNL_MATCH_TOLERANCE,
                $windowStart, $windowEnd,
            ]);
            $exactRows = $exact->fetchAll();

            if (count($exactRows) === 1) {
                $out[] = [
                    'status' => 'matched',
                    'trade_id' => (int)$exactRows[0]['id'],
                    'stop_loss' => $exactRows[0]['stop_loss'] !== null ? (float)$exactRows[0]['stop_loss'] : null,
                ];
                continue;
            }
            if (count($exactRows) > 1) {
                $out[] = ['status' => 'attention', 'reason' => count($exactRows) . ' existing trades match on pair/direction/price/pnl within the time window — cannot tell which one this is.'];
                continue;
            }

            $openMatch = $this->matchOpenRow($challengeId, $p);
            if ($openMatch !== null) {
                $out[] = $openMatch;
                continue;
            }

            // Not a NULL guard fix in itself — this query still has the same blind spot
            // (`entry_price<>?`/`pnl<>?` are both NULL, not TRUE, against a NULL column,
            // so a no-execution-data row is invisible here too) — but it's a non-issue in
            // practice now: matchOpenRow() above already catches every row this bug can
            // reach before control ever gets here. Left as-is rather than patched, since
            // patching a diagnostic-only query that's already unreachable for this case
            // would be speculative, not a fix for anything currently broken.
            $near = $this->db->prepare(
                "SELECT id, time_in, entry_price, pnl FROM trades WHERE challenge_id=? AND pair=? AND direction=?
                 AND time_in BETWEEN ? AND ? AND (entry_price<>? OR pnl<>?) LIMIT 1"
            );
            $near->execute([$challengeId, $p['pair'], $p['direction'], $windowStart, $windowEnd, $p['entry_price'], $p['pnl']]);
            $nearRow = $near->fetch();
            if ($nearRow) {
                $out[] = ['status' => 'attention', 'reason' =>
                    "close in time to an existing trade (id {$nearRow['id']}, {$nearRow['time_in']}, entry {$nearRow['entry_price']}, pnl {$nearRow['pnl']}) " .
                    "but entry_price/pnl don't match Bitfunded's ({$p['entry_price']}, {$p['pnl']}) exactly."];
                continue;
            }

            $out[] = ['status' => 'new'];
        }
        return $out;
    }

    /**
     * v3.17.3 — second match branch, for a manually-logged open row with no execution
     * data at all. Only ever called when matchAll()'s first branch found zero exact
     * candidates, so there is no double-counting risk: a row with real entry_price/pnl
     * on file would already have been found (or ruled ambiguous) above, and this branch's
     * own result filter excludes anything already closed.
     *
     * Match key: challenge_id + pair + direction (exact), trade_date against the pasted
     * position's own Opening Time date (same day, or ±1 day if same-day finds nothing —
     * a late-night trade can straddle midnight), and — only when the candidate row
     * actually has one — entry_price within 0.5% of the pasted price.
     *
     * Every condition below that touches a nullable column states which NULL guard it
     * is, because this entire bug is the same mechanism appearing three times: a
     * comparison against a NULL column evaluates to NULL, not TRUE or FALSE, and a NULL
     * ANDed into a WHERE clause drops the row silently instead of matching, erroring, or
     * even surfacing as 'attention' for a human to see.
     *
     * Returns matchAll()'s normal ['status' => ...] shape (with an added
     * 'no_entry_price' flag so preview() can render Part 3's explicit warning), or null
     * if this branch has nothing to report — the caller then falls through to the
     * existing near-match/new logic unchanged.
     */
    private function matchOpenRow($challengeId, array $p): ?array {
        $date = substr($p['time_in'], 0, 10);

        // NULL guard #2: a bare "result NOT IN ('Win','Loss','Break Even')" returns
        // NULL, not TRUE, when result itself is NULL — which is exactly what an
        // untouched Result dropdown on the manual trade form submits (TradeController::
        // saveTrade() normalizes an empty selection to NULL, not the literal string
        // 'Open'). A plain NOT IN here would silently drop every never-touched manual
        // row from this branch's own candidate set, recreating the identical bug one
        // level down. The explicit "result IS NULL OR" is load-bearing, not defensive
        // styling.
        $sql = "SELECT id, stop_loss, entry_price FROM trades
                WHERE challenge_id=? AND pair=? AND direction=?
                AND (result IS NULL OR result NOT IN ('Win','Loss','Break Even'))
                AND trade_date=?";
        $s = $this->db->prepare($sql);
        $s->execute([$challengeId, $p['pair'], $p['direction'], $date]);
        $rows = $s->fetchAll();

        if (!$rows) {
            $sql2 = "SELECT id, stop_loss, entry_price FROM trades
                     WHERE challenge_id=? AND pair=? AND direction=?
                     AND (result IS NULL OR result NOT IN ('Win','Loss','Break Even'))
                     AND trade_date BETWEEN DATE_SUB(?, INTERVAL 1 DAY) AND DATE_ADD(?, INTERVAL 1 DAY)";
            $s2 = $this->db->prepare($sql2);
            $s2->execute([$challengeId, $p['pair'], $p['direction'], $date, $date]);
            $rows = $s2->fetchAll();
        }

        if (!$rows) return null;

        // NULL guard #3: entry_price is compared in PHP, not SQL, specifically so a
        // candidate whose entry_price IS NULL can still stay in the running (skip the
        // condition entirely, per the brief) while a candidate whose entry_price is
        // present but genuinely outside tolerance is disqualified outright — two
        // different outcomes for two different reasons that a single SQL "OR entry_price
        // IS NULL" clause would have collapsed into one.
        $withPrice = [];
        $withoutPrice = [];
        foreach ($rows as $row) {
            if ($row['entry_price'] === null) {
                $withoutPrice[] = $row;
                continue;
            }
            $stored = (float)$row['entry_price'];
            if ($p['entry_price'] > 0 && abs($stored - $p['entry_price']) / $p['entry_price'] <= 0.005) {
                $withPrice[] = $row;
            }
            // present but out of tolerance: disqualified, added to neither list.
        }

        // A real, checkable entry price beats "we don't know yet" — when at least one
        // candidate's price actually matches, the NULL-entry candidates are dropped from
        // consideration entirely rather than padding out an ambiguous set.
        $usingPriceless = empty($withPrice);
        $candidates = $usingPriceless ? $withoutPrice : $withPrice;

        // Every row that reached here had a real entry_price but it fell outside
        // tolerance -- $withoutPrice is empty too (nothing was NULL), so $candidates is
        // empty. That's "no candidate survived," not "multiple candidates, ambiguous" --
        // falling through to the caller's existing near-match/new logic (which can still
        // flag this as "close in time but price doesn't fit") is correct here, not a
        // silent drop: the row was considered and explicitly ruled out, not missed.
        if (!$candidates) return null;

        if (count($candidates) === 1) {
            $c = $candidates[0];
            return [
                'status' => 'matched',
                'trade_id' => (int)$c['id'],
                'stop_loss' => $c['stop_loss'] !== null ? (float)$c['stop_loss'] : null,
                'no_entry_price' => $usingPriceless,
            ];
        }

        // More than one candidate — list every one, never take the first.
        $ids = implode(', ', array_map(fn($c) => $c['id'], $candidates));
        return [
            'status' => 'attention',
            'reason' => count($candidates) . " open trade(s) with no execution data on file (ids $ids) match this position on pair/direction/date alone" .
                ($usingPriceless ? ', all missing an entry price' : '') . ' — cannot tell which one this is.',
            'no_entry_price' => $usingPriceless,
        ];
    }

    /**
     * §6: derived balance projected AFTER this import would apply (new + matched rows;
     * 'attention' rows are never written and are excluded), compared against Bitfunded's
     * own reported balance. Flags anything over $1 — sub-cent residuals are expected (see
     * CLAUDE.md v3.13.x: the journal stores P&L at 4 decimals, Bitfunded displays 2).
     *
     * v3.17.3 — Bitfunded's own reported `Balance` (Transaction History's latest row, or
     * a manually entered figure) is the account's FREE wallet balance — it excludes
     * whatever margin is currently locked in a still-open position. `$derived` has no
     * such exclusion; it's every closed trade's realised P&L against `starting_balance`,
     * which is closer to full account equity. Comparing the two directly, unadjusted,
     * reports a false "mismatch" of roughly however much margin is locked right now —
     * not a real discrepancy, a unit mismatch between two different balance concepts.
     * Corrected by adding the sum of open positions' `planned_margin` back onto the
     * reported free balance before comparing, putting both sides on the same basis.
     * `planned_margin` is the only figure this codebase has for what's actually locked;
     * if even one open position's is unknown (`NULL`), the correction itself would be
     * wrong, so the comparison is marked unavailable rather than silently showing a
     * partially-corrected number that could still look like a real flagged mismatch.
     */
    private function reconciliation($challenge, array $positions, array $matches, $funding, $manualBalance) {
        $matchedIds = [];
        foreach ($matches as $m) if ($m['status'] === 'matched') $matchedIds[] = $m['trade_id'];

        if ($matchedIds) {
            $ph = implode(',', array_fill(0, count($matchedIds), '?'));
            $s = $this->db->prepare("SELECT COALESCE(SUM(net_pnl),0) FROM trades WHERE challenge_id=? AND result IN ('Win','Loss','Break Even') AND id NOT IN ($ph)");
            $s->execute(array_merge([$challenge['id']], $matchedIds));
        } else {
            $s = $this->db->prepare("SELECT COALESCE(SUM(net_pnl),0) FROM trades WHERE challenge_id=? AND result IN ('Win','Loss','Break Even')");
            $s->execute([$challenge['id']]);
        }
        $baseSum = (float)$s->fetchColumn();

        // v3.17.3 — deliberately NOT subtracting per-position funding here, even though
        // confirm()'s actual written net_pnl does. $fundingAdj below already subtracts
        // the whole pasted Transaction History's funding_total from $derived. Subtracting
        // per-position funding again here would double-count it: once per-position (now
        // inside $realisedPnl for a margin-era row, see v3.27.4 below), once again for the
        // whole paste via $fundingAdj.
        //
        // v3.27.4 — $realisedPnl replaces the raw $p['pnl'] this sum used through v3.27.3,
        // for the same reason confirm()'s own $net does (see bf_reconcile_trade_funding()
        // in bitfunded_parser.php): a margin-era position's card pnl is gross of funding
        // already netted into the ledger's own Close Position amount, and this preview's
        // own "Derived balance" line needs to match what confirm() will actually write, not
        // the pre-fix figure that was still off by the same ~$17.46 this release closes.
        $importedSum = 0.0;
        foreach ($positions as $i => $p) {
            if ($matches[$i]['status'] === 'attention') continue;
            $reconciled = $funding !== null
                ? bf_reconcile_trade_funding($funding['rows'], $p['pair'], $p['time_in'], $p['time_out'], $p['pnl'])
                : null;
            $realisedPnl = $reconciled['realised_pnl'] ?? $p['pnl'];
            $importedSum += ($realisedPnl - $p['fees']);
        }

        $fundingAdj = $funding !== null ? $funding['funding_total'] : (float)($challenge['funding_adjustment'] ?? 0);
        $derived = round((float)$challenge['starting_balance'] + $baseSum + $importedSum - $fundingAdj, 4);

        $bitfundedBalance = null;
        if ($funding !== null && $funding['latest_balance'] !== null) $bitfundedBalance = (float)$funding['latest_balance'];
        elseif ($manualBalance !== null && $manualBalance !== '') $bitfundedBalance = (float)$manualBalance;

        $om = $this->db->prepare("SELECT COUNT(*) AS n, SUM(planned_margin IS NULL) AS null_count, COALESCE(SUM(planned_margin),0) AS margin_sum FROM trades WHERE challenge_id=? AND result='Open'");
        $om->execute([$challenge['id']]);
        $omRow = $om->fetch();
        $openCount = (int)$omRow['n'];
        $openMarginKnown = $openCount === 0 || (int)$omRow['null_count'] === 0;
        $openMarginSum = round((float)$omRow['margin_sum'], 4);

        $comparisonUnavailable = $bitfundedBalance !== null && !$openMarginKnown;

        $difference = null;
        if ($bitfundedBalance !== null && !$comparisonUnavailable) {
            $adjustedBitfundedBalance = $bitfundedBalance + $openMarginSum;
            $difference = round($derived - $adjustedBitfundedBalance, 4);
        }

        return [
            'derived_balance' => $derived,
            'bitfunded_balance' => $bitfundedBalance,
            'open_positions_count' => $openCount,
            'open_margin' => $openMarginKnown ? $openMarginSum : null,
            'comparison_unavailable' => $comparisonUnavailable,
            'difference' => $difference,
            'flagged' => $difference !== null && abs($difference) > 1.0,
        ];
    }
}
