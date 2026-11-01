<?php
/**
 * FundedControl — Bitfunded Paste Parser (v3.14.4)
 * Pure parsing: no DB access, no side effects. Used by BitfundedImportController and by
 * the self-test at the bottom of this file (run standalone: `php bitfunded_parser.php`).
 *
 * The two Bitfunded tabs paste in genuinely different shapes and are parsed differently:
 *
 * - Transaction History (Box 2) IS a real HTML table, and copies as tab-separated rows,
 *   one row per line — standard browser behavior for copying a table into plain text.
 *   parseTransactionHistory() below still expects that shape.
 * - Position History (Box 1) is a CARD layout, not a table — each position copies as a
 *   block of lines, a label on one line and its value on the next (e.g. "Opening Time" /
 *   "2026-09-14 06:08:19"). A real paste has one column, not thirteen. v3.14.0 assumed
 *   Position History was an HTML table too, without checking against a real paste — every
 *   real paste was rejected with "expected 13 columns... found 1". parsePositionHistory()
 *   below is label-driven, not position-driven: a line matching "<SYMBOL> Perpetual"
 *   starts a new record, and every field is found by its own label rather than by a fixed
 *   line offset, since which optional lines (the "Close All" button, the exit-reason line)
 *   are present varies row to row. See CLAUDE.md v3.14.1 for the full verified format.
 *
 * Both parsers still fail loudly, naming the line and the reason, on anything that doesn't
 * fit — silent misses on hand-typed data are exactly what this importer exists to stop
 * reproducing on parsed data (see CLAUDE.md v3.14.0, "Why this exists").
 */

class BitfundedParseException extends Exception {}

/** Strip thousands separators, %, currency suffixes, +, whitespace; keep sign and decimal point. */
function bf_parse_num(string $raw, int $lineNo, string $field): float {
    $s = trim($raw);
    if ($s === '') throw new BitfundedParseException("Line $lineNo: $field is empty.");
    $cleaned = preg_replace('/[^0-9.\-]/', '', $s);
    if ($cleaned === '' || $cleaned === '-' || $cleaned === '.' || !is_numeric($cleaned)) {
        throw new BitfundedParseException("Line $lineNo: $field \"$raw\" is not a recognizable number.");
    }
    return (float) $cleaned;
}

/** Bitfunded's own datetime format, "YYYY-MM-DD HH:MM:SS". Strict — reformats via strtotime as a sanity parse, not a tolerant one. */
function bf_parse_datetime(string $raw, int $lineNo, string $field): string {
    $s = trim($raw);
    if ($s === '') throw new BitfundedParseException("Line $lineNo: $field is empty.");
    $ts = strtotime($s);
    if ($ts === false) {
        throw new BitfundedParseException("Line $lineNo: $field \"$raw\" is not a recognizable date/time.");
    }
    return date('Y-m-d H:i:s', $ts);
}

/**
 * Normalizes a line before any exact-text comparison (label matching, Long/Short,
 * "Close All", margin mode). A browser copy of a styled card routinely carries non-breaking
 * spaces (U+00A0), zero-width spaces (U+200B), and a BOM/zero-width-no-break-space
 * (U+FEFF) in place of, or alongside, plain spaces — PHP's trim() does not strip any of
 * these, so a label like "Realized PnL%" with a trailing NBSP survives trim() as
 * "realized pnl% " (note the trailing space) and silently fails exact match against the
 * known-label set, misclassifying it as the exit reason instead of a discarded label.
 * Collapsing all of these to a single plain space before trimming makes exact-text
 * comparisons resilient to that class of invisible-character artifact.
 */
function bf_clean_line(string $l): string {
    $l = preg_replace('/[\x{00A0}\x{200B}\x{FEFF}]/u', ' ', $l) ?? $l;
    $l = preg_replace('/\s+/u', ' ', $l) ?? $l;
    return trim($l);
}

/** Space-separated hex byte dump, for diagnostics only -- never used in a comparison. */
function bf_hex(string $s): string {
    return implode(' ', str_split(bin2hex($s), 2));
}

function bf_split_line(string $line): array {
    // Tab-separated is the expected shape (browsers convert an HTML table's cells to
    // tabs on copy). If a line has no tabs at all but has runs of 2+ spaces, fall back
    // to that — some paste paths collapse tabs to spaces — but never fall back further
    // than that; a line that fits neither shape is a parse failure, not a guess.
    if (strpos($line, "\t") !== false) {
        return array_map('bf_clean_line', explode("\t", $line));
    }
    return array_values(array_filter(array_map('bf_clean_line', preg_split('/ {2,}/', $line))));
}

/**
 * Position History (Box 1). A CARD layout, not a table — see the file header. Each
 * position pastes as a block of lines starting with its contract line ("BNBUSDT
 * Perpetual") and running up to the next contract line (or end of paste). Verified
 * against a real two-position paste; see CLAUDE.md v3.14.1 for the sample block.
 *
 * A typical block, in the order Bitfunded renders it (order is NOT relied on below):
 *   BNBUSDT Perpetual / Long / 5X / Isolated / Close All / Stop Loss /
 *   Opening Time / 2026-09-14 06:08:19 / Average price / 723.41 USDT /
 *   Realized PnL / -98.68USDT / Liquidation Qty / 6.75 BNB /
 *   Liquidate Date / 2026-09-15 20:49:24 / Exit Price / 708.79USDT /
 *   Realized PnL% / -10.10% / Fee / -3.86690000 USDT
 *
 * Parsing is entirely label-driven, not position-driven, because two lines are known to
 * be optional and Bitfunded's exact label order isn't guaranteed to be stable release to
 * release:
 *   - "Close All" is a live-action button, not always present.
 *   - The exit-reason line ("Stop Loss", "Manual Closing", possibly others not seen yet)
 *     is an open set — never mapped to an enum, and may be absent entirely.
 * Contract line -> pair (the "<SYMBOL> Perpetual" pattern; SYMBOL is kept verbatim,
 * uppercased). Next line -> direction (Long/Short, required). Every other line in the
 * block is either a known label (its value is the line immediately after it), leverage
 * ("5X" — discarded), margin mode (Isolated/Cross — discarded), the literal "Close All"
 * (discarded), or — whatever single line is left over after all of those — the exit
 * reason. More than one leftover line is a parse failure (ambiguous), not a guess.
 *
 * Returns a list of associative rows:
 *   pair, direction, time_in, time_out, entry_price, exit_price, pnl, lot_size, fees, exit_reason
 *
 * Throws BitfundedParseException naming the exact line and reason on anything that
 * doesn't fit — including a paste from the wrong tab (Order History / Transaction
 * Details / Transaction History), which this rejects structurally: none of them contain
 * a "<SYMBOL> Perpetual" line followed by Long/Short.
 */
function parsePositionHistory(string $raw): array {
    $rawLines = preg_split('/\r\n|\r|\n/', $raw);
    $lines = [];
    foreach ($rawLines as $i => $l) {
        $clean = bf_clean_line($l);
        if ($clean === '') continue;
        // 'raw' is kept only for the ambiguous-leftover diagnostic below (v3.14.3) -- it's
        // the pre-bf_clean_line() text, so a hex dump of it can show whether a character
        // was stripped during cleaning or was never touched at all.
        $lines[] = ['n' => $i + 1, 'text' => $clean, 'raw' => $l];
    }
    if (empty($lines)) {
        throw new BitfundedParseException('Position History paste is empty. Copy each position\'s card from Bitfunded → Trader Hub → Position History and paste them in Box 1.');
    }

    $CONTRACT_RE = '/^([A-Za-z0-9]+)\s+Perpetual$/i';

    $starts = [];
    foreach ($lines as $idx => $entry) {
        if (preg_match($CONTRACT_RE, $entry['text'])) $starts[] = $idx;
    }
    if (empty($starts)) {
        throw new BitfundedParseException(
            'No position blocks found — no line reads "<SYMBOL> Perpetual". This does not look like ' .
            'Position History. Order History and Transaction History use different layouts and are not ' .
            'read by this box. Copy from Bitfunded → Trader Hub → Position History and paste each ' .
            'position\'s card block in Box 1.'
        );
    }

    // label (lowercased, exact line match) => target field key, or null to read-and-discard.
    $LABELS = [
        'opening time'    => 'time_in_raw',
        'average price'   => 'entry_price_raw',
        'realized pnl'    => 'pnl_raw',
        'liquidation qty' => 'lot_size_raw',
        'liquidate date'  => 'time_out_raw',
        'exit price'      => 'exit_price_raw',
        'realized pnl%'   => null,
        'fee'             => 'fee_raw',
    ];
    $DISPLAY = [
        'time_in_raw' => 'Opening Time', 'entry_price_raw' => 'Average price', 'pnl_raw' => 'Realized PnL',
        'lot_size_raw' => 'Liquidation Qty', 'time_out_raw' => 'Liquidate Date', 'exit_price_raw' => 'Exit Price',
        'fee_raw' => 'Fee',
    ];
    $REQUIRED = ['time_in_raw', 'entry_price_raw', 'pnl_raw', 'lot_size_raw', 'time_out_raw', 'exit_price_raw', 'fee_raw'];

    $rows = [];
    $total = count($lines);
    foreach ($starts as $s => $begin) {
        $end = ($s + 1 < count($starts)) ? $starts[$s + 1] : $total;
        $block = array_slice($lines, $begin, $end - $begin);
        $startLineNo = $block[0]['n'];

        $m = [];
        preg_match($CONTRACT_RE, $block[0]['text'], $m);
        $pair = strtoupper($m[1]);

        if (!isset($block[1])) {
            throw new BitfundedParseException("Line $startLineNo: \"{$block[0]['text']}\" has no direction line after it.");
        }
        $direction = ucfirst(strtolower($block[1]['text']));
        if ($direction !== 'Long' && $direction !== 'Short') {
            throw new BitfundedParseException("Line {$block[1]['n']}: expected Long or Short after \"{$block[0]['text']}\", found \"{$block[1]['text']}\".");
        }

        $values = [];
        $consumed = [0 => true, 1 => true];
        for ($i = 2; $i < count($block); $i++) {
            if (isset($consumed[$i])) continue;
            $key = strtolower($block[$i]['text']);
            if (!array_key_exists($key, $LABELS)) continue;
            if (!isset($block[$i + 1])) {
                throw new BitfundedParseException("Line {$block[$i]['n']}: \"{$block[$i]['text']}\" has no value line after it.");
            }
            $target = $LABELS[$key];
            $valueText = $block[$i + 1]['text'];
            $valueLineNo = $block[$i + 1]['n'];
            $consumed[$i] = true;
            $consumed[$i + 1] = true;

            // v3.14.4: a value and its unit can land on separate lines -- "Fee" / "-3.8669"
            // / "USDT" as three lines, not "Fee" / "-3.8669 USDT" as two. Confirmed against
            // a real paste (the orphaned "USDT" line was what actually collided with the
            // exit reason and produced the "more than one unrecognized line" error). If the
            // line right after the value is a bare unit token -- USDT, or the position's own
            // asset symbol, always plain uppercase letters and nothing else on the line --
            // fold it into the value instead of leaving it loose. Not specific to Fee: any
            // label's value can split this way depending on how Bitfunded renders that row.
            $unitIdx = $i + 2;
            if (isset($block[$unitIdx]) && !isset($consumed[$unitIdx])) {
                $unitText = $block[$unitIdx]['text'];
                if (preg_match('/^[A-Z]{2,10}$/', $unitText) && !array_key_exists(strtolower($unitText), $LABELS)) {
                    $valueText .= ' ' . $unitText;
                    $consumed[$unitIdx] = true;
                }
            }

            if ($target !== null) {
                $values[$target] = ['text' => $valueText, 'n' => $valueLineNo];
            }
            $i++;
        }

        // Whatever's left (not contract, direction, a label, or a label's value) is
        // leverage, margin mode, "Close All", or the exit reason — recognized by pattern
        // for the first three (a bounded, stable set); anything else left over is the
        // exit reason, since that set is open. See function doc above.
        $leftover = [];
        for ($i = 2; $i < count($block); $i++) {
            if (isset($consumed[$i])) continue;
            $text = $block[$i]['text'];
            if (preg_match('/^\d+(\.\d+)?x$/i', $text)) continue;      // leverage, e.g. "5X"
            if (preg_match('/^(isolated|cross)$/i', $text)) continue; // margin mode
            if (strcasecmp($text, 'Close All') === 0) continue;       // live-action button
            $leftover[] = $block[$i];
        }
        if (count($leftover) > 1) {
            $where = implode(', ', array_map(fn($l) => $l['n'], $leftover));
            // v3.14.3: two rounds of fixing this exact error from reasoning about plausible
            // causes (13-column assumption, then an explicit NBSP/ZWSP/BOM strip list) both
            // shipped without ever seeing the actual bytes on the unrecognized line. Show
            // them here instead of guessing again -- raw (pre-bf_clean_line) and cleaned
            // (post-bf_clean_line) text plus a hex dump of each, so the next failure is
            // self-diagnosing from one paste rather than another round of inference.
            $diag = array_map(function ($l) {
                return "  line {$l['n']}: \"{$l['text']}\"\n" .
                    "    raw:                  " . bf_hex($l['raw']) . "\n" .
                    "    after bf_clean_line(): \"{$l['text']}\" (hex: " . bf_hex($l['text']) . ")";
            }, $leftover);
            throw new BitfundedParseException(
                "Lines $where: more than one unrecognized line in the $pair block starting at line " .
                "$startLineNo — expected at most one, the exit reason.\n" . implode("\n", $diag)
            );
        }
        $exitReason = $leftover ? trim($leftover[0]['text']) : '';
        if (strlen($exitReason) > 40) {
            throw new BitfundedParseException("Line {$leftover[0]['n']}: exit reason \"$exitReason\" is longer than 40 characters — truncating would silently lose data, not applying it.");
        }

        foreach ($REQUIRED as $key) {
            if (!isset($values[$key])) {
                throw new BitfundedParseException("Line $startLineNo ($pair): missing \"{$DISPLAY[$key]}\" in this position's block.");
            }
        }

        $rows[] = [
            'line'        => $startLineNo,
            'pair'        => $pair,
            'direction'   => $direction,
            'time_in'     => bf_parse_datetime($values['time_in_raw']['text'], $values['time_in_raw']['n'], 'Opening Time'),
            'time_out'    => bf_parse_datetime($values['time_out_raw']['text'], $values['time_out_raw']['n'], 'Liquidate Date'),
            'entry_price' => bf_parse_num($values['entry_price_raw']['text'], $values['entry_price_raw']['n'], 'Average price'),
            'exit_price'  => bf_parse_num($values['exit_price_raw']['text'], $values['exit_price_raw']['n'], 'Exit Price'),
            'pnl'         => bf_parse_num($values['pnl_raw']['text'], $values['pnl_raw']['n'], 'Realized PnL'),
            'lot_size'    => bf_parse_num($values['lot_size_raw']['text'], $values['lot_size_raw']['n'], 'Liquidation Qty'),
            // Position History shows Fee as a negative (a cost); trades.fees is a
            // positive magnitude, subtracted explicitly in net_pnl = pnl - fees.
            'fees'        => abs(bf_parse_num($values['fee_raw']['text'], $values['fee_raw']['n'], 'Fee')),
            'exit_reason' => $exitReason,
        ];
    }

    return $rows;
}

/**
 * Transaction History (Box 2, optional). Tab-separated: Type, Transaction, Amount, Time, Balance.
 *
 * v3.17.3 — verified against a real 13-row paste (see CLAUDE.md v3.17.3), five distinct
 * Type values actually appear: 'Funding Fee', 'Opening fee', 'Closing fee', 'Open
 * Position', 'Close Position' — capitalization is inconsistent between them ("fee"
 * lowercase, "Position" capitalized), so every comparison here is case-insensitive.
 * 'Open Position'/'Close Position' carry the traded symbol in the Transaction column,
 * slash-separated ("TRX/USDT"); every other row's Transaction column is just "USDT" (no
 * symbol). That's the only place a symbol appears anywhere in this tab — Funding Fee
 * rows never carry one, which is the whole reason per-position funding can't be read off
 * directly and has to be derived (see bf_attribute_funding() below).
 *
 * Returns ['funding_total' => float, 'latest_balance' => float|null, 'row_count' => int,
 * 'rows' => array]. funding_total/latest_balance/row_count are unchanged from before this
 * release — funding_total is still the sum of every Funding Fee row across the whole
 * paste (challenge-level, feeds challenges.funding_adjustment, not touched by this
 * release at all), negated so it's ready to write directly (a negative Amount is money
 * leaving the account — a cost — and funding_adjustment is a positive magnitude
 * subtracted in the balance formula). latest_balance is keyed off the row with the
 * latest Time, not the last row in the paste or a running total — Balance does NOT
 * update per row (several rows share one value, confirmed against the real paste), so a
 * row-order or row-count assumption would be wrong.
 *
 * 'rows' is new: every row, with 'symbol' populated (normalized: slash stripped,
 * uppercased, to match trades.pair's own format) only for Open Position/Close Position
 * rows, null otherwise. This is what BitfundedImportController and
 * bf_attribute_funding() read to attribute funding per position — nothing here decides
 * that attribution itself; this function only parses and normalizes.
 */
function parseTransactionHistory(string $raw): array {
    $rawLines = preg_split('/\r\n|\r|\n/', $raw);
    $lines = [];
    foreach ($rawLines as $i => $l) {
        if (trim($l) === '') continue;
        $lines[] = ['n' => $i + 1, 'text' => $l];
    }
    if (empty($lines)) {
        throw new BitfundedParseException('Transaction History paste is empty.');
    }

    $EXPECTED_COLS = 5;
    $headerSkipped = false;
    $latestBalance = null;
    $latestTs = null;
    $rowCount = 0;
    $rows = [];

    foreach ($lines as $entry) {
        $lineNo = $entry['n'];
        $cells = bf_split_line($entry['text']);

        if (!$headerSkipped && count($cells) >= 2 && strcasecmp(trim($cells[0]), 'Type') === 0) {
            $headerSkipped = true;
            continue;
        }

        if (count($cells) !== $EXPECTED_COLS) {
            throw new BitfundedParseException(
                "Line $lineNo: expected $EXPECTED_COLS columns (Type, Transaction, Amount, Time, Balance) " .
                "but found " . count($cells) . ". This does not look like Transaction History — Order History " .
                "and Transaction Details use a different layout and are not read by this importer. Copy from " .
                "Bitfunded → Trader Hub → Transaction History and paste that table in Box 2."
            );
        }

        [$type, $transactionRaw, $amountRaw, $timeRaw, $balanceRaw] = $cells;
        $type = trim($type);
        $transactionRaw = trim($transactionRaw);
        $rowCount++;

        $amount = bf_parse_num($amountRaw, $lineNo, 'Amount');

        $balance = bf_parse_num($balanceRaw, $lineNo, 'Balance');
        $ts = strtotime(trim($timeRaw));
        if ($ts === false) {
            throw new BitfundedParseException("Line $lineNo: Time \"$timeRaw\" is not a recognizable date/time.");
        }
        if ($latestTs === null || $ts > $latestTs) {
            $latestTs = $ts;
            $latestBalance = $balance;
        }

        $symbol = null;
        if (strcasecmp($type, 'Open Position') === 0 || strcasecmp($type, 'Close Position') === 0) {
            $symbol = strtoupper(str_replace('/', '', $transactionRaw));
        }

        $rows[] = [
            'type'        => $type,
            'transaction' => $transactionRaw,
            'symbol'      => $symbol,
            'amount'      => $amount,
            // Reformatted through the same strtotime()-then-date() pass as everywhere
            // else in this file (bf_parse_datetime()) specifically so exact-string time
            // comparisons in bf_find_position_row() below are comparing like formats,
            // not raw paste text that happens to look similar.
            'time'        => date('Y-m-d H:i:s', $ts),
        ];
    }

    if ($rowCount === 0) {
        throw new BitfundedParseException('No transaction rows found after the header — paste looks empty or header-only.');
    }

    // v3.27.3 — margin-era Funding Fee rows (see bf_era_cutover_timestamp() below) are
    // already folded into what Close Position returns; summing them again into the
    // challenge-level total double-counts, which is exactly what overcounted funding by
    // 17.45 on a real mixed-era paste before this fix. Only rows after the cutover
    // (or every row, when the paste has no margin era at all) feed funding_total.
    $cutoverTs = bf_era_cutover_timestamp($rows);
    $excludedCount = 0; $excludedSum = 0.0;
    $countedCount = 0; $countedSum = 0.0;
    foreach ($rows as $r) {
        if (strcasecmp($r['type'], 'Funding Fee') !== 0) continue;
        if ($cutoverTs !== null && strtotime($r['time']) <= $cutoverTs) {
            $excludedCount++; $excludedSum += $r['amount'];
        } else {
            $countedCount++; $countedSum += $r['amount'];
        }
    }

    return [
        'funding_total'  => round(-1 * $countedSum, 4),
        'latest_balance' => $latestBalance,
        'row_count'      => $rowCount,
        'rows'           => $rows,
        // v3.27.3 — surfaced so the import preview can show Acrob the rule actually
        // applied, rather than a total he has to trust blind. excluded/counted totals are
        // the raw signed Amount sums (not the negated funding_total convention) so they
        // read the same way the ledger's own rows do.
        'funding_excluded_count' => $excludedCount,
        'funding_excluded_total' => round($excludedSum, 4),
        'funding_counted_count'  => $countedCount,
        'funding_counted_total'  => round($countedSum, 4),
        'era_cutover_time'       => $cutoverTs !== null ? date('Y-m-d H:i:s', $cutoverTs) : null,
    ];
}

/**
 * v3.27.3 — Bitfunded's Transaction History comes in two formats, and which one a given
 * paste uses is a fact about the data, never a hardcoded date (Bitfunded could change
 * format again, and a different account switched on a different day than this one did):
 * margin era, where Open Position carries the real margin as a negative Amount and Close
 * Position returns margin+PnL with funding already netted out of it; zero era, where Open
 * Position is always 0.0000 and Close Position carries only realised PnL, with Funding Fee
 * rows moving the balance directly. Mixing the two — summing every Funding Fee row
 * regardless of era — double-counts whatever margin-era funding is already folded into a
 * Close Position's own returned amount (see CLAUDE.md v3.27.3 for the incident this closes,
 * a real 17.45 overcount on a ledger that spans both eras).
 *
 * Pairs each symbol's Open/Close Position rows FIFO in chronological order (ties on an
 * identical Time broken by original paste order, so the real ledger's same-timestamp
 * double-fill case collapses into one open slot rather than being treated as two) to find,
 * for every Close, whether ITS OWN Open had a non-zero Amount. The cutover returned is the
 * latest such Close's own Time — margin-era Funding Fee rows at or before it are
 * informational (already inside the margin return), rows after it move the balance and
 * must be counted.
 *
 * This FIFO pairing is not exact for two genuinely concurrent same-symbol positions
 * (confirmed to happen later in the real ledger this was built against, entirely within the
 * zero era) — but that's harmless specifically for era detection: every Open in a given era
 * shares the same zero/non-zero Amount, so whichever exact Open a mis-paired Close lands on
 * never changes the era it gets tagged with.
 *
 * Returns null when no Open Position row has a non-zero Amount — the caller's behaviour is
 * then unchanged from before this fix (every pre-fix ledger, e.g. Bitfunded Altcoin, is
 * entirely zero-era and takes this path).
 */
function bf_era_cutover_timestamp(array $rows): ?int {
    $ordered = [];
    foreach ($rows as $i => $r) {
        $r['_n'] = $i;
        $r['_ts'] = strtotime($r['time']);
        $ordered[] = $r;
    }
    usort($ordered, function ($a, $b) {
        if ($a['_ts'] === $b['_ts']) return $a['_n'] <=> $b['_n'];
        return $a['_ts'] <=> $b['_ts'];
    });

    $openIsMargin = []; // symbol => bool, for whichever position of that symbol is currently open
    $cutoverTs = null;
    foreach ($ordered as $r) {
        if (strcasecmp($r['type'], 'Open Position') === 0) {
            if (!array_key_exists($r['symbol'], $openIsMargin)) {
                $openIsMargin[$r['symbol']] = (abs($r['amount']) > 0.00005);
            }
            // else: an extra fill of the already-open position — era already recorded,
            // never overwritten.
        } elseif (strcasecmp($r['type'], 'Close Position') === 0) {
            if (array_key_exists($r['symbol'], $openIsMargin)) {
                $isMargin = $openIsMargin[$r['symbol']];
                unset($openIsMargin[$r['symbol']]);
                if ($isMargin && ($cutoverTs === null || $r['_ts'] > $cutoverTs)) {
                    $cutoverTs = $r['_ts'];
                }
            }
        }
    }
    return $cutoverTs;
}

/**
 * v3.17.3 — derives the funding cost attributable to ONE closed position, from the Open
 * Position / Close Position rows parseTransactionHistory() already extracted. See
 * CLAUDE.md v3.17.3 for the incident this closes: challenges.funding_adjustment is a
 * challenge-level total and stays that way (unchanged by this function or its caller);
 * this is the first place funding is ever attributed to a single trade.
 *
 * PRECONDITION, not checked in code: isolated margin. This derivation only works because
 * margin is locked specifically to one position and returned specifically on that
 * position's own close — the two Open Position/Close Position rows this function looks
 * for are a real, direct record of that. Under cross margin there is no such per-position
 * margin row at all, and calling this against a cross-margin account's Transaction
 * History would not fail — it would silently return a plausible-looking, meaningless
 * number, because the two rows this function is built to find simply don't exist in that
 * shape. This importer has no way to detect which margin mode an account uses, so this is
 * a documented precondition of calling it, not a runtime guard.
 *
 * v3.27.3 — branches on era (see bf_era_cutover_timestamp()'s doc for the two formats).
 *
 * Margin era (the matched Open Position row's own Amount is non-zero): funding =
 * open_margin − returned_margin + pnl, where open_margin/returned_margin are the ABSOLUTE
 * VALUES of the matched Open/Close Position rows' Amount and pnl is the position's own
 * signed realized P&L (from Position History, not Transaction History — no 'Realized PnL'
 * row type exists in a real paste). Verified against real data (CLAUDE.md v3.17.3/v3.27.3):
 * TRX open margin 3488.4954, returned 3394.5281, pnl -91.288 -> 2.6793, matching three real
 * Funding Fee rows (0.1527+0.7599+1.7664) to the same sub-cent rounding gap documented
 * elsewhere. Not clamped to a sign: a trader can be paid to hold a position, and a negative
 * result here is real and must be able to increase $net, not just decrease it.
 *
 * Zero era (the matched Open Position row's own Amount is zero): Close Position carries
 * only realised PnL, nothing is folded into it, so funding instead has to be read directly
 * off whichever Funding Fee rows fall inside this position's own open->close window.
 * Funding Fee rows never carry a symbol (see file header) — this is a time-window sum, not
 * a per-symbol one. Display-only (trades.funding, never net_pnl or funding_adjustment — see
 * this file's confirm() caller), so a brief overlap with a concurrent different-symbol
 * position's own funding is an accepted imprecision here, not a correctness bug.
 *
 * Returns null — unknown, never a guessed 0 — whenever either leg can't be found
 * unambiguously: no candidate row, or more than one equally-good candidate. See
 * bf_find_position_row() for exactly what "unambiguous" requires. A found zero-era window
 * with no Funding Fee rows inside it is a real, legitimate 0.0, not unknown.
 */
function bf_attribute_funding(array $txRows, string $pair, string $timeIn, string $timeOut, float $pnl): ?float {
    $openRow = bf_find_position_row($txRows, 'open position', $pair, $timeIn);
    if ($openRow === null) return null;

    $closeRow = bf_find_position_row($txRows, 'close position', $pair, $timeOut);
    if ($closeRow === null) return null;

    if (abs($openRow['amount']) > 0.00005) {
        $openMargin = abs($openRow['amount']);
        $returnedMargin = abs($closeRow['amount']);
        return round($openMargin - $returnedMargin + $pnl, 4);
    }

    $openTs = strtotime($openRow['time']);
    $closeTs = strtotime($closeRow['time']);
    $sum = 0.0;
    foreach ($txRows as $r) {
        if (strcasecmp($r['type'], 'Funding Fee') !== 0) continue;
        $ts = strtotime($r['time']);
        if ($ts >= $openTs && $ts <= $closeTs) $sum += $r['amount'];
    }
    return round(-1 * $sum, 4);
}

/**
 * v3.27.4 — the real fix this release ships. v3.27.3 correctly stopped double-counting
 * margin-era funding into `challenges.funding_adjustment`, but left every margin-era
 * trade's own `net_pnl` computed from Position History's own gross PnL (pnl - fees) —
 * which is gross of the exact same funding, since margin era nets funding out of Close
 * Position's own returned amount before Bitfunded ever reports a card's "Realized PnL".
 * The result: that funding was excluded from funding_adjustment (correct) but never
 * landed anywhere else either (wrong) — it just vanished, a real ~$17.46 hole confirmed
 * on live (CLAUDE.md v3.27.4).
 *
 * This is the single entry point BitfundedImportController uses per position (replacing a
 * direct bf_attribute_funding() call in that role — bf_attribute_funding() itself is
 * unchanged and still used here as the zero-era/fallback path, and still exercised
 * directly by its own self-test cases above).
 *
 * Margin era (every Open Position row found for this position has a non-zero Amount):
 * realised PnL is read straight off the ledger — Close Position's own Amount plus the SUM
 * of every matched Open Position row's own Amount (open amounts are negative margin; two
 * same-timestamp Open rows, the real ledger's documented double-fill case, are two fills
 * of one position and are summed, never picked or averaged) — exact to 4 decimals, no
 * dependence on however many decimals Bitfunded's own card rounds its "Realized PnL" to.
 * funding is then cardPnl minus that ledger figure. Verified against the same real TRX
 * example as bf_attribute_funding()'s own margin-era branch: open margin 3488.4954,
 * returned 3394.5281, card PnL -91.288 -> ledger PnL -93.9673, funding 2.6793 — identical
 * result, this function and that one agree by construction (open_margin - returned_margin
 * + pnl === pnl - (returned_margin - open_margin) === cardPnl - ledgerPnl), this one just
 * also hands back the ledger PnL itself so the caller can use it for net_pnl.
 *
 * Zero era, or the ledger rows for this position can't be found/are ambiguous: realised
 * PnL falls back to cardPnl unchanged (today's behaviour, net_pnl is unaffected), funding
 * falls back to bf_attribute_funding()'s own existing logic for that same case. This is a
 * deliberate, lower-priority scope boundary, not an oversight — see CLAUDE.md v3.27.4 for
 * why zero era was left as-is rather than also moved onto its own ledger's exact Close
 * Position amount.
 *
 * v3.31.0 — added a sanity guard (CLAUDE.md v3.31.0, the ENAUSDT 2026-10-30 incident):
 * a margin-era funding gap this large relative to the trade's own card PnL is far more
 * likely a mismatched Open/Close Position row than a real funding cost. That case now
 * returns era='flagged', funding=null (unknown, never a guessed number), realised_pnl
 * falling back to cardPnl, and a human-readable flag_reason — the caller treats this
 * exactly like matchAll()'s own 'attention' rows: nothing is written, the user decides.
 *
 * Returns ['realised_pnl' => float, 'funding' => float|null, 'era' => 'margin'|'other'|
 * 'flagged', 'flag_reason' => string (only when era='flagged')].
 */
const BF_FUNDING_GAP_MAX_PCT = 0.20;
const BF_FUNDING_GAP_FLOOR = 5.0;

function bf_reconcile_trade_funding(array $txRows, string $pair, string $timeIn, string $timeOut, float $cardPnl): array {
    $closeRow = bf_find_position_row($txRows, 'close position', $pair, $timeOut);
    $openRows = bf_find_open_position_rows($txRows, $pair, $timeIn);

    if ($closeRow !== null && $openRows !== null) {
        $openSum = 0.0;
        foreach ($openRows as $o) $openSum += $o['amount'];
        if (abs($openSum) > 0.00005) {
            $realised = round($closeRow['amount'] + $openSum, 4);
            $funding = round($cardPnl - $realised, 4);

            // Base the % on whichever of cardPnl/openSum is bigger -- a small cardPnl
            // next to a large locked margin is a normal long-held, funding-dominated
            // trade (confirmed by the pre-existing SYM1 fixture below), not a red flag.
            $gapLimit = max(abs($cardPnl), abs($openSum)) * BF_FUNDING_GAP_MAX_PCT;
            $gapLimit = max($gapLimit, BF_FUNDING_GAP_FLOOR);
            if (abs($funding) > $gapLimit) {
                return [
                    'realised_pnl' => $cardPnl,
                    'funding' => null,
                    'era' => 'flagged',
                    'flag_reason' => "$pair: margin-era funding gap " . number_format($funding, 2) .
                        ' exceeds the sanity limit (' . number_format($gapLimit, 2) .
                        ') — needs manual review, not saved as funding.',
                ];
            }

            return ['realised_pnl' => $realised, 'funding' => $funding, 'era' => 'margin'];
        }
    }

    $funding = bf_attribute_funding($txRows, $pair, $timeIn, $timeOut, $cardPnl);
    return ['realised_pnl' => $cardPnl, 'funding' => $funding, 'era' => 'other'];
}

/**
 * v3.31.0 — widened from "exact-second match, else a single unambiguous row within 60s"
 * to a flat ±BF_OPEN_FILL_WINDOW_SECONDS window around the position's own Opening Time
 * (CLAUDE.md v3.31.0: real ENAUSDT fills landed at 14:24:19 and 14:24:20 — the old
 * exact-match branch returned as soon as it found the :19 row, never reaching the
 * fallback that could have caught :20 too). Still excludes any candidate separated from
 * the target time by an intervening Close Position row for the same pair — that boundary
 * means it belongs to a different, already-closed position, not a fill of this one.
 */
const BF_OPEN_FILL_WINDOW_SECONDS = 5;

function bf_find_open_position_rows(array $txRows, string $pair, string $targetTime): ?array {
    $opens = array_values(array_filter($txRows, function ($r) use ($pair) {
        return $r['symbol'] === $pair && strcasecmp($r['type'], 'open position') === 0;
    }));
    if (!$opens) return null;

    $closes = array_values(array_filter($txRows, function ($r) use ($pair) {
        return $r['symbol'] === $pair && strcasecmp($r['type'], 'close position') === 0;
    }));

    $targetTs = strtotime($targetTime);
    $near = array_values(array_filter($opens, function ($r) use ($targetTs, $closes) {
        $rTs = strtotime($r['time']);
        if (abs($rTs - $targetTs) > BF_OPEN_FILL_WINDOW_SECONDS) return false;
        $lo = min($rTs, $targetTs);
        $hi = max($rTs, $targetTs);
        foreach ($closes as $c) {
            $cTs = strtotime($c['time']);
            if ($cTs > $lo && $cTs < $hi) return false;
        }
        return true;
    }));

    return $near ?: null;
}

/**
 * v3.17.3 — finds exactly one Transaction History row of the given $type ('open position'
 * / 'close position', matched case-insensitively) whose normalized symbol equals $pair
 * and whose own Time matches $targetTime.
 *
 * Exact-timestamp match first: a real Open/Close Position row's own Time is identical to
 * the position's Opening Time / Liquidate Date (confirmed against a real paste — both
 * landed on the same second). Only if the exact second has no candidate does this fall
 * back to a narrow +/-60 second window, and it returns null beyond that rather than
 * taking whatever is nearest — an unbounded "nearest in time" search would happily
 * attribute a completely different position's own margin event from days earlier and
 * report a confident, wrong number. That is the identical silent-wrong shape as the bug
 * this whole release exists to fix, just relocated into a brand-new function instead of
 * the original matcher.
 *
 * More than one candidate at whichever precision tier actually finds something — exact,
 * or the 60s fallback — returns null immediately, at that tier, without ever trying the
 * next one. An ambiguous match is not a match; this function never disambiguates by
 * picking the closer of two, only by finding exactly one.
 */
function bf_find_position_row(array $txRows, string $type, string $pair, string $targetTime): ?array {
    $candidates = array_values(array_filter($txRows, function ($r) use ($type, $pair) {
        return $r['symbol'] === $pair && strcasecmp($r['type'], $type) === 0;
    }));
    if (!$candidates) return null;

    $exact = array_values(array_filter($candidates, fn($r) => $r['time'] === $targetTime));
    if (count($exact) === 1) return $exact[0];
    if (count($exact) > 1) return null;

    $targetTs = strtotime($targetTime);
    $near = array_values(array_filter($candidates, function ($r) use ($targetTs) {
        return abs(strtotime($r['time']) - $targetTs) <= 60;
    }));
    if (count($near) === 1) return $near[0];

    return null; // zero or ambiguous within the fallback window
}

// ── SELF-TEST ────────────────────────────────────────────────────────────
// Run standalone: `php bitfunded_parser.php`. Not executed when this file is required by
// BitfundedImportController — guarded on being the directly-invoked CLI script.
if (PHP_SAPI === 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    bf_self_test();
}

function bf_self_test(): void {
    $pass = 0; $fail = 0;
    $check = function (string $label, $actual, $expected) use (&$pass, &$fail) {
        $ok = is_float($expected) ? (is_numeric($actual) && abs($actual - $expected) < 0.00005) : ($actual === $expected);
        if ($ok) { $pass++; return; }
        $fail++;
        fwrite(STDERR, "FAIL: $label — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
    };

    // Real four-position paste (v3.14.4), byte-for-byte from a Notepad-saved copy of an
    // actual Bitfunded Position History clipboard paste -- not typed, not reconstructed
    // from a chat-pasted sample. This replaces the v3.14.1 two-position fixture, which was
    // close enough to pass every prior self-test while the live path kept failing: it had
    // every field's unit inline, and the real paste doesn't. Here, Exit Price genuinely
    // splits across two lines ("708.79" / "USDT") on every one of the four positions while
    // every other field keeps its unit inline -- exactly the shape that produced "Lines 6,
    // 19: more than one unrecognized line" on live, now exercised directly rather than
    // inferred. TRXUSDT additionally covers a Short position, a leading '+' on a winning
    // trade's Realized PnL, and a "Manual Closing" exit reason (not "Stop Loss").
    $paste = <<<'TXT'
BNBUSDT Perpetual
Long
5X
Isolated
Close All
Stop Loss
Opening Time
2026-09-14 06:08:19
Average price
723.41 USDT
Realized PnL
-98.68USDT
Liquidation Qty
6.75 BNB
Liquidate Date
2026-09-15 20:49:24
Exit Price
708.79
USDT
Realized PnL%
-10.10%
Fee
-3.86690000 USDT
ZECUSDT Perpetual
Long
5X
Isolated
Close All
Stop Loss
Opening Time
2026-09-13 06:05:09
Average price
1135.75 USDT
Realized PnL
-95.79USDT
Liquidation Qty
1.77 ZEC
Liquidate Date
2026-09-13 11:31:43
Exit Price
1081.63
USDT
Realized PnL%
-23.82%
Fee
-1.56990000 USDT
LITUSDT Perpetual
Long
5X
Isolated
Close All
Stop Loss
Opening Time
2026-09-11 15:07:02
Average price
4.6370 USDT
Realized PnL
-102.1657USDT
Liquidation Qty
237 LIT
Liquidate Date
2026-09-12 21:54:14
Exit Price
4.2060
USDT
Realized PnL%
-46.48%
Fee
-0.83830000 USDT
TRXUSDT Perpetual
Short
5X
Isolated
Close All
Manual Closing
Opening Time
2026-09-10 15:09:17
Average price
0.33838 USDT
Realized PnL
+3.75199USDT
Liquidation Qty
35300 TRX
Liquidate Date
2026-09-10 15:15:20
Exit Price
0.33828
USDT
Realized PnL%
+0.15%
Fee
-9.55450000 USDT
TXT;

    try {
        $rows = parsePositionHistory($paste);
        $check('row count', count($rows), 4);
        if (count($rows) === 4) {
            [$bnb, $zec, $lit, $trx] = $rows;
            $check('BNB pair', $bnb['pair'], 'BNBUSDT');
            $check('BNB direction', $bnb['direction'], 'Long');
            $check('BNB time_in', $bnb['time_in'], '2026-09-14 06:08:19');
            $check('BNB time_out', $bnb['time_out'], '2026-09-15 20:49:24');
            $check('BNB entry_price', $bnb['entry_price'], 723.41);
            $check('BNB exit_price (split across two lines)', $bnb['exit_price'], 708.79);
            $check('BNB pnl', $bnb['pnl'], -98.68);
            $check('BNB lot_size', $bnb['lot_size'], 6.75);
            $check('BNB fees', $bnb['fees'], 3.8669);
            $check('BNB exit_reason', $bnb['exit_reason'], 'Stop Loss');

            $check('ZEC pair', $zec['pair'], 'ZECUSDT');
            $check('ZEC direction', $zec['direction'], 'Long');
            $check('ZEC time_in', $zec['time_in'], '2026-09-13 06:05:09');
            $check('ZEC time_out', $zec['time_out'], '2026-09-13 11:31:43');
            $check('ZEC entry_price', $zec['entry_price'], 1135.75);
            $check('ZEC exit_price (split across two lines)', $zec['exit_price'], 1081.63);
            $check('ZEC pnl', $zec['pnl'], -95.79);
            $check('ZEC lot_size', $zec['lot_size'], 1.77);
            $check('ZEC fees', $zec['fees'], 1.5699);
            $check('ZEC exit_reason', $zec['exit_reason'], 'Stop Loss');

            $check('LIT pair', $lit['pair'], 'LITUSDT');
            $check('LIT direction', $lit['direction'], 'Long');
            $check('LIT time_in', $lit['time_in'], '2026-09-11 15:07:02');
            $check('LIT time_out', $lit['time_out'], '2026-09-12 21:54:14');
            $check('LIT entry_price', $lit['entry_price'], 4.637);
            $check('LIT exit_price (split across two lines)', $lit['exit_price'], 4.206);
            $check('LIT pnl', $lit['pnl'], -102.1657);
            $check('LIT lot_size (unit is the asset symbol, not USDT)', $lit['lot_size'], 237.0);
            $check('LIT fees', $lit['fees'], 0.8383);
            $check('LIT exit_reason', $lit['exit_reason'], 'Stop Loss');

            $check('TRX pair', $trx['pair'], 'TRXUSDT');
            $check('TRX direction (Short)', $trx['direction'], 'Short');
            $check('TRX time_in', $trx['time_in'], '2026-09-10 15:09:17');
            $check('TRX time_out', $trx['time_out'], '2026-09-10 15:15:20');
            $check('TRX entry_price', $trx['entry_price'], 0.33838);
            $check('TRX exit_price (split across two lines)', $trx['exit_price'], 0.33828);
            $check('TRX pnl is +3.75199, not -3.75199 (leading + on a winning trade)', $trx['pnl'], 3.75199);
            $check('TRX lot_size', $trx['lot_size'], 35300.0);
            $check('TRX fees', $trx['fees'], 9.5545);
            $check('TRX exit_reason (Manual Closing, not Stop Loss)', $trx['exit_reason'], 'Manual Closing');
        }
    } catch (BitfundedParseException $e) {
        $fail++;
        fwrite(STDERR, "FAIL: real four-position paste threw: " . $e->getMessage() . "\n");
    }

    // These two are legitimate, still-true properties of the exact-match label design
    // (added v3.14.1, unrelated to the real cause found in v3.14.4 -- the actual bug was
    // an orphaned unit line, not a stray character or a prefix collision). Kept because
    // they still pin real current behavior, not because either one turned out to be the
    // live defect.
    $pnlPercentOrderSwapped = <<<'TXT'
BNBUSDT Perpetual
Long
5X
Isolated
Close All
Stop Loss
Opening Time
2026-09-14 06:08:19
Average price
723.41 USDT
Realized PnL%
-10.10%
Realized PnL
-98.68USDT
Liquidation Qty
6.75 BNB
Liquidate Date
2026-09-15 20:49:24
Exit Price
708.79USDT
Fee
-3.86690000 USDT
TXT;
    try {
        $rows = parsePositionHistory($pnlPercentOrderSwapped);
        $check('PnL%-before-PnL row count', count($rows), 1);
        $check('PnL%-before-PnL pnl is -98.68, not -10.10', $rows[0]['pnl'] ?? null, -98.68);
        $check('PnL%-before-PnL exit_reason', $rows[0]['exit_reason'] ?? null, 'Stop Loss');
    } catch (BitfundedParseException $e) {
        $fail++;
        fwrite(STDERR, "FAIL: block with Realized PnL% before Realized PnL threw: " . $e->getMessage() . "\n");
    }

    // A trailing non-breaking space (U+00A0) on a label line was v3.14.2's theory for the
    // real failure -- shown in v3.14.3/v3.14.4 not to have been the actual cause (line 19
    // was a bare "USDT", clean ASCII, no invisible character at all). Kept as a real,
    // still-true property: bf_clean_line()'s whitespace normalization does work correctly
    // for this character, it just wasn't what live was hitting.
    $nbspLabel = str_replace('Realized PnL%', "Realized PnL%\u{00A0}", $pnlPercentOrderSwapped);
    try {
        $rows = parsePositionHistory($nbspLabel);
        $check('NBSP-suffixed label row count', count($rows), 1);
        $check('NBSP-suffixed label pnl', $rows[0]['pnl'] ?? null, -98.68);
    } catch (BitfundedParseException $e) {
        $fail++;
        fwrite(STDERR, "FAIL: block with a non-breaking space on the Realized PnL% line threw: " . $e->getMessage() . "\n");
    }

    // Edge case: "Close All" is a live-action button, not always present -- a block
    // missing it must still parse, with the exit reason still found. Exit Price is written
    // split across two lines here (matching the real paste's actual shape, confirmed
    // v3.14.4 -- not the inline guess this block used before) so this case also exercises
    // the value/unit-split fix, not just the missing-button case.
    $noCloseAll = <<<'TXT'
BNBUSDT Perpetual
Long
5X
Isolated
Stop Loss
Opening Time
2026-09-14 06:08:19
Average price
723.41 USDT
Realized PnL
-98.68USDT
Liquidation Qty
6.75 BNB
Liquidate Date
2026-09-15 20:49:24
Exit Price
708.79
USDT
Fee
-3.86690000 USDT
TXT;
    try {
        $rows = parsePositionHistory($noCloseAll);
        $check('no-Close-All row count', count($rows), 1);
        $check('no-Close-All exit_price (still split)', $rows[0]['exit_price'] ?? null, 708.79);
        $check('no-Close-All exit_reason', $rows[0]['exit_reason'] ?? null, 'Stop Loss');
    } catch (BitfundedParseException $e) {
        $fail++;
        fwrite(STDERR, "FAIL: block without Close All threw: " . $e->getMessage() . "\n");
    }

    // Edge case: the exit-reason line itself is an open set and may be absent entirely --
    // must not be required. Same split-Exit-Price shape as above.
    $noExitReason = <<<'TXT'
BNBUSDT Perpetual
Long
5X
Isolated
Close All
Opening Time
2026-09-14 06:08:19
Average price
723.41 USDT
Realized PnL
-98.68USDT
Liquidation Qty
6.75 BNB
Liquidate Date
2026-09-15 20:49:24
Exit Price
708.79
USDT
Fee
-3.86690000 USDT
TXT;
    try {
        $rows = parsePositionHistory($noExitReason);
        $check('no-exit-reason row count', count($rows), 1);
        $check('no-exit-reason exit_price (still split)', $rows[0]['exit_price'] ?? null, 708.79);
        $check('no-exit-reason exit_reason', $rows[0]['exit_reason'] ?? null, '');
    } catch (BitfundedParseException $e) {
        $fail++;
        fwrite(STDERR, "FAIL: block without exit reason threw: " . $e->getMessage() . "\n");
    }

    // A Transaction History paste (a real tab-separated table) must be rejected by
    // parsePositionHistory() structurally, not silently misread as one column.
    try {
        parsePositionHistory("Type\tTransaction\tAmount\tTime\tBalance\nFunding Fee\tFunding\t-1.23\t2026-09-14 00:00:00\t1000.00");
        $fail++;
        fwrite(STDERR, "FAIL: a Transaction History paste was accepted by parsePositionHistory()\n");
    } catch (BitfundedParseException $e) {
        $pass++;
    }

    // Transaction History parser — v3.17.3: replaced with a verbatim real paste (see
    // CLAUDE.md v3.17.3). The previous fixture here used a 'Realized PnL' Type that, on
    // inspection of an actual paste, does not exist — it was a plausible-looking guess
    // that passed every test while never having been checked against real bytes, the
    // identical mistake bitfunded_parser.php's own Position History self-test already
    // learned this lesson from once (v3.14.4). The five Type values below — Funding Fee,
    // Opening fee, Closing fee, Open Position, Close Position, inconsistently capitalized
    // — are what a real paste actually contains.
    $tx = <<<'TXT'
Type	Transaction	Amount	Time	Balance
Funding Fee	USDT	-0.1441	2026-09-22 18:00:17	8623.6757
Closing fee	USDT	-6.9404	2026-09-22 15:43:20	8623.6757
Close Position	TRX/USDT	3394.5281	2026-09-22 15:43:20	8623.6757
Funding Fee	USDT	-0.2305	2026-09-22 10:00:22	5236.0880
Funding Fee	USDT	-1.7664	2026-09-22 10:00:13	5236.0880
Funding Fee	USDT	-0.4946	2026-09-22 02:00:23	5236.0880
Funding Fee	USDT	-0.7599	2026-09-22 02:00:16	5236.0880
Funding Fee	USDT	-0.6387	2026-09-21 18:00:18	5236.0880
Funding Fee	USDT	-0.1527	2026-09-21 18:00:13	5236.0880
Opening fee	USDT	-6.9769	2026-09-21 11:04:01	5236.0880
Open Position	TRX/USDT	-3488.4954	2026-09-21 11:04:01	5243.0650
Opening fee	USDT	-2.0032	2026-09-21 11:00:03	8731.5604
Open Position	BNB/USDT	-1001.6136	2026-09-21 11:00:03	8733.5636
TXT;
    $txResult = null;
    try {
        $txResult = parseTransactionHistory($tx);
        // Balance does NOT update per row -- several rows above share one value (see the
        // 2026-09-22 15:43:20 pair, and the two 2026-09-21 11:0x:0x rows) -- so
        // latest_balance has to be keyed off the row with the latest Time, not the last
        // row in the paste or a running total. 8623.6757 is the 18:00:17 row, the most
        // recent Time in the whole paste, not the first row (paste order here is
        // newest-first, which this assertion deliberately does not rely on).
        //
        // v3.27.3 — this paste's own TRX Open Position Amount (-3488.4954) is non-zero,
        // so it's margin era by the data-driven rule, and its cutover is TRX's own Close
        // (2026-09-22 15:43:20). Of the 7 Funding Fee rows, only the one after that
        // (18:00:17, -0.1441) counts; the other 6 (sum -4.0428) are the margin-era rows
        // already folded into TRX's own Close Position return and are excluded. Before
        // this fix, funding_total summed all 7 (4.1869) — this fixture is exactly the
        // double-counting bug the fix closes, not a pre-existing passing case.
        $check('funding_total (only the 1 post-cutover Funding Fee row counts)', $txResult['funding_total'], 0.1441);
        $check('funding_excluded_count (margin-era rows folded into TRX\'s own Close)', $txResult['funding_excluded_count'], 6);
        $check('funding_excluded_total', $txResult['funding_excluded_total'], -4.0428);
        $check('funding_counted_count', $txResult['funding_counted_count'], 1);
        $check('funding_counted_total', $txResult['funding_counted_total'], -0.1441);
        $check('era_cutover_time (TRX\'s own Close, BNB never closes so doesn\'t count)', $txResult['era_cutover_time'], '2026-09-22 15:43:20');
        $check('latest_balance (by Time, not row order/count)', $txResult['latest_balance'], 8623.6757);
        $check('row_count', $txResult['row_count'], 13);
    } catch (BitfundedParseException $e) {
        $fail++;
        fwrite(STDERR, "FAIL: Transaction History parse threw: " . $e->getMessage() . "\n");
    }

    // bf_attribute_funding() against the same real paste. TRX: Opening Time
    // 2026-09-21 11:04:01 (identical to the Open Position row's own Time), Liquidate Date
    // 2026-09-22 15:43:20 (identical to Close Position's), pnl -91.288 -- independently
    // verified against the three real TRX Funding Fee rows (0.1527+0.7599+1.7664 =
    // 2.6790, 0.0003 short of the derived 2.6793 from rounding, confirmed as the real
    // mechanism, not a coincidence). BNB has no Close Position row anywhere in this paste
    // (it's still open) -- must return null, not a guess.
    if ($txResult !== null) {
        $trxFunding = bf_attribute_funding($txResult['rows'], 'TRXUSDT', '2026-09-21 11:04:01', '2026-09-22 15:43:20', -91.288);
        $check('bf_attribute_funding TRX (verified against real funding rows)', $trxFunding, 2.6793);

        $bnbFunding = bf_attribute_funding($txResult['rows'], 'BNBUSDT', '2026-09-21 11:00:03', '2026-09-22 23:59:59', -1.0);
        $check('bf_attribute_funding BNB (still open, no Close Position row) -> null', $bnbFunding, null);

        $absentFunding = bf_attribute_funding($txResult['rows'], 'ETHUSDT', '2026-09-21 00:00:00', '2026-09-22 00:00:00', 1.0);
        $check('bf_attribute_funding symbol absent from paste entirely -> null', $absentFunding, null);
    }

    // Synthetic cases bf_attribute_funding() needs that the real paste above doesn't
    // exercise: a negative funding result (paid to hold — must not be sign-clamped),
    // ambiguous candidates within the 60s fallback window (must return null, never pick
    // the closer one), an exact-timestamp collision (same rule, at the other tier), and a
    // real row that exists but sits outside the 60s tolerance (must return null rather
    // than matching a different, distant event for the same symbol — the "grab a
    // different TRX position from two days earlier" failure shape named directly).
    $synthetic = <<<'TXT'
Type	Transaction	Amount	Time	Balance
Open Position	SIG/USDT	-1000.0000	2026-01-01 00:00:00	5000.0000
Close Position	SIG/USDT	1050.0000	2026-01-01 01:00:00	5000.0000
Open Position	AMB/USDT	-500.0000	2026-01-02 00:00:00	5000.0000
Open Position	AMB/USDT	-500.0000	2026-01-02 00:00:30	5000.0000
Close Position	AMB/USDT	500.0000	2026-01-02 01:00:00	5000.0000
Open Position	DUP/USDT	-300.0000	2026-01-04 00:00:00	5000.0000
Open Position	DUP/USDT	-300.0000	2026-01-04 00:00:00	5000.0000
Close Position	DUP/USDT	310.0000	2026-01-04 01:00:00	5000.0000
Open Position	FAR/USDT	-200.0000	2026-01-03 00:00:00	5000.0000
Close Position	FAR/USDT	210.0000	2026-01-03 01:00:00	5000.0000
TXT;
    try {
        $synResult = parseTransactionHistory($synthetic);

        // SIG: returned margin (1050) exceeds open margin (1000) + pnl (10) -- funding
        // must come back negative, not clamped to 0 or made positive. A negative funding
        // figure means $net = pnl - fees - funding must be able to INCREASE from it.
        $sigFunding = bf_attribute_funding($synResult['rows'], 'SIGUSDT', '2026-01-01 00:00:00', '2026-01-01 01:00:00', 10.0);
        $check('bf_attribute_funding sign is not clamped (paid to hold -> negative)', $sigFunding, -40.0);

        // AMB: two Open Position rows 30s apart, target time 15s from each -- both inside
        // the 60s fallback window, neither an exact match. Ambiguous, must be null, not
        // whichever is closer.
        $ambFunding = bf_attribute_funding($synResult['rows'], 'AMBUSDT', '2026-01-02 00:00:15', '2026-01-02 01:00:00', 5.0);
        $check('bf_attribute_funding two candidates within 60s tolerance -> null, not a pick', $ambFunding, null);

        // DUP: two Open Position rows at the exact same identical timestamp -- ambiguous
        // at the exact tier itself, must be null before the 60s fallback is ever tried.
        $dupFunding = bf_attribute_funding($synResult['rows'], 'DUPUSDT', '2026-01-04 00:00:00', '2026-01-04 01:00:00', 5.0);
        $check('bf_attribute_funding two candidates at the exact same timestamp -> null', $dupFunding, null);

        // FAR: a real Open Position row exists for this symbol, but 5 minutes (300s) from
        // the target time -- outside the 60s tolerance. Must be null, not matched as
        // "nearest available" -- an unbounded nearest-in-time search is exactly the
        // failure shape being guarded against here.
        $farFunding = bf_attribute_funding($synResult['rows'], 'FARUSDT', '2026-01-03 00:05:00', '2026-01-03 01:00:00', 1.0);
        $check('bf_attribute_funding candidate outside the 60s tolerance -> null, not nearest-match', $farFunding, null);
    } catch (BitfundedParseException $e) {
        $fail++;
        fwrite(STDERR, "FAIL: synthetic Transaction History (bf_attribute_funding edge cases) threw: " . $e->getMessage() . "\n");
    }

    // v3.27.3 — dedicated mixed-era fixture: one margin-era position (SYM1, non-zero Open
    // Amount) followed by one zero-era position (SYM2, Open Amount exactly 0.0000),
    // exercising bf_era_cutover_timestamp()'s own boundary (a Funding Fee row at the exact
    // cutover second must be excluded, "at or before") and both branches of
    // bf_attribute_funding() in the same paste.
    $mixedEra = <<<'TXT'
Type	Transaction	Amount	Time	Balance
Open Position	SYM1/USDT	-1000.0000	2026-01-01 00:00:00	5000.0000
Funding Fee	USDT	-0.5000	2026-01-01 00:30:00	5000.0000
Funding Fee	USDT	-0.3000	2026-01-01 00:45:00	5000.0000
Close Position	SYM1/USDT	1050.0000	2026-01-01 01:00:00	5000.0000
Funding Fee	USDT	-0.0500	2026-01-01 01:00:00	5000.0000
Open Position	SYM2/USDT	0.0000	2026-01-02 00:00:00	5000.0000
Funding Fee	USDT	-0.2000	2026-01-02 00:30:00	5000.0000
Funding Fee	USDT	0.1000	2026-01-02 00:45:00	5000.0000
Close Position	SYM2/USDT	20.0000	2026-01-02 01:00:00	5000.0000
TXT;
    try {
        $mixedResult = parseTransactionHistory($mixedEra);
        $check('mixed-era cutover is SYM1\'s own Close (the only margin-era close)', $mixedResult['era_cutover_time'], '2026-01-01 01:00:00');
        // 3 excluded: the two inside SYM1's window (-0.5, -0.3) plus the one at the exact
        // cutover second (-0.05) -- "at or before" must include an exact boundary match,
        // not just strictly-before.
        $check('mixed-era funding_excluded_count (2 inside SYM1 + 1 exactly at cutover)', $mixedResult['funding_excluded_count'], 3);
        $check('mixed-era funding_excluded_total', $mixedResult['funding_excluded_total'], -0.85);
        $check('mixed-era funding_counted_count (SYM2\'s own 2 rows, after cutover)', $mixedResult['funding_counted_count'], 2);
        $check('mixed-era funding_counted_total', $mixedResult['funding_counted_total'], -0.1);
        $check('mixed-era funding_total (challenge adjustment from counted rows only)', $mixedResult['funding_total'], 0.1);

        // SYM1 (margin era): same open/returned-margin/pnl formula as the SIG case above --
        // 1000 - 1050 + 10 = -40 (paid to hold).
        $sym1Funding = bf_attribute_funding($mixedResult['rows'], 'SYM1USDT', '2026-01-01 00:00:00', '2026-01-01 01:00:00', 10.0);
        $check('bf_attribute_funding margin-era branch unaffected by the era fix', $sym1Funding, -40.0);

        // SYM2 (zero era): Open Amount is 0, so this must take the new branch -- sum of
        // Funding Fee rows strictly inside [time_in, time_out] (-0.2 + 0.1 = -0.1),
        // negated to the same "positive = cost" convention as the margin-era branch and
        // funding_total. Using the OLD margin formula here (0 - |20| + 20 = 0) would have
        // silently returned 0 instead of the real 0.1 -- exactly the bug this branch fixes.
        $sym2Funding = bf_attribute_funding($mixedResult['rows'], 'SYM2USDT', '2026-01-02 00:00:00', '2026-01-02 01:00:00', 20.0);
        $check('bf_attribute_funding zero-era branch sums Funding Fee rows in the window', $sym2Funding, 0.1);
    } catch (BitfundedParseException $e) {
        $fail++;
        fwrite(STDERR, "FAIL: mixed-era Transaction History fixture threw: " . $e->getMessage() . "\n");
    }

    // A ledger with no margin-era rows at all must behave exactly as before this fix --
    // era_cutover_time null, every Funding Fee row counted, funding_total unchanged. This
    // is what every pre-fix ledger (e.g. Bitfunded Altcoin) actually is.
    $zeroEraOnly = <<<'TXT'
Type	Transaction	Amount	Time	Balance
Open Position	SYM3/USDT	0.0000	2026-06-01 00:00:00	5000.0000
Funding Fee	USDT	-0.4000	2026-06-01 00:30:00	5000.0000
Close Position	SYM3/USDT	15.0000	2026-06-01 01:00:00	5000.0000
TXT;
    try {
        $zeroEraResult = parseTransactionHistory($zeroEraOnly);
        $check('zero-era-only paste has no cutover (unchanged behaviour)', $zeroEraResult['era_cutover_time'], null);
        $check('zero-era-only paste counts every Funding Fee row', $zeroEraResult['funding_counted_count'], 1);
        $check('zero-era-only paste excludes none', $zeroEraResult['funding_excluded_count'], 0);
        $check('zero-era-only paste funding_total', $zeroEraResult['funding_total'], 0.4);
    } catch (BitfundedParseException $e) {
        $fail++;
        fwrite(STDERR, "FAIL: zero-era-only Transaction History fixture threw: " . $e->getMessage() . "\n");
    }

    // v3.27.4 — bf_reconcile_trade_funding() against the same mixed-era fixture above.
    // SYM1 (margin era): ledger PnL read straight off the ledger (1050 + -1000 = 50 --
    // note this is NOT the same as the card PnL of 10.0 used in the bf_attribute_funding
    // check above; a different, round-numbered cardPnl is used here on purpose so
    // realised_pnl and funding are each independently distinguishable from it in the
    // assertion, not coincidentally equal).
    if (isset($mixedResult)) {
        $sym1 = bf_reconcile_trade_funding($mixedResult['rows'], 'SYM1USDT', '2026-01-01 00:00:00', '2026-01-01 01:00:00', 10.0);
        $check('bf_reconcile_trade_funding SYM1 era', $sym1['era'], 'margin');
        $check('bf_reconcile_trade_funding SYM1 realised_pnl (ledger-exact: 1050 + -1000)', $sym1['realised_pnl'], 50.0);
        $check('bf_reconcile_trade_funding SYM1 funding (cardPnl 10 - ledgerPnl 50)', $sym1['funding'], -40.0);

        // SYM2 (zero era): realised_pnl falls back to cardPnl unchanged; funding matches
        // bf_attribute_funding()'s own zero-era branch exactly (same underlying call).
        $sym2 = bf_reconcile_trade_funding($mixedResult['rows'], 'SYM2USDT', '2026-01-02 00:00:00', '2026-01-02 01:00:00', 20.0);
        $check('bf_reconcile_trade_funding SYM2 era', $sym2['era'], 'other');
        $check('bf_reconcile_trade_funding SYM2 realised_pnl falls back to cardPnl unchanged', $sym2['realised_pnl'], 20.0);
        $check('bf_reconcile_trade_funding SYM2 funding matches the zero-era branch', $sym2['funding'], 0.1);
    }

    // v3.27.4 — the real ledger's own documented double-fill shape: two Open Position rows
    // for the same symbol at the EXACT same second, one position, closed once. Both must
    // be found and summed, not just the first one picked.
    $doubleFill = <<<'TXT'
Type	Transaction	Amount	Time	Balance
Open Position	BTC/USDT	-2000.0000	2026-01-06 15:36:32	9000.0000
Open Position	BTC/USDT	-1488.4954	2026-01-06 15:36:32	7000.0000
Close Position	BTC/USDT	3394.5281	2026-01-06 18:25:36	5500.0000
TXT;
    try {
        $dfResult = parseTransactionHistory($doubleFill);
        $openRows = bf_find_open_position_rows($dfResult['rows'], 'BTCUSDT', '2026-01-06 15:36:32');
        $check('bf_find_open_position_rows returns both same-second fills', count($openRows ?? []), 2);

        // Same TRX numbers as every other check in this file, just split across two
        // fills (-2000 + -1488.4954 = -3488.4954) instead of one Open Position row --
        // must reconcile to the exact same funding, proving the fills are summed, not
        // just the first one used.
        $df = bf_reconcile_trade_funding($dfResult['rows'], 'BTCUSDT', '2026-01-06 15:36:32', '2026-01-06 18:25:36', -91.288);
        $check('bf_reconcile_trade_funding double-fill era', $df['era'], 'margin');
        $check('bf_reconcile_trade_funding double-fill realised_pnl (3394.5281 + -3488.4954)', $df['realised_pnl'], -93.9673);
        $check('bf_reconcile_trade_funding double-fill funding (same TRX figure, fills summed not picked)', $df['funding'], 2.6793);
    } catch (BitfundedParseException $e) {
        $fail++;
        fwrite(STDERR, "FAIL: double-fill Transaction History fixture threw: " . $e->getMessage() . "\n");
    }

    // v3.27.4 — a position whose ledger rows genuinely can't be found (absent from the
    // paste entirely) must fall back cleanly: realised_pnl stays cardPnl, funding is null
    // (unknown), era is 'other' -- never a crash, never a guessed number.
    $noLedgerRows = bf_reconcile_trade_funding([], 'ETHUSDT', '2026-01-01 00:00:00', '2026-01-01 01:00:00', 5.0);
    $check('bf_reconcile_trade_funding with no ledger rows at all: era', $noLedgerRows['era'], 'other');
    $check('bf_reconcile_trade_funding with no ledger rows at all: realised_pnl falls back to cardPnl', $noLedgerRows['realised_pnl'], 5.0);
    $check('bf_reconcile_trade_funding with no ledger rows at all: funding is unknown, not guessed', $noLedgerRows['funding'], null);

    // v3.31.0 — the real ENAUSDT 2026-10-30 incident: fills split across a SECOND
    // boundary (14:24:19 / 14:24:20), not the same second like the double-fill fixture
    // above. The pre-fix exact-match branch found only :19 and stopped, never reaching
    // the fallback that could have caught :20 — missing $42.50 of real margin, which
    // then surfaced as a fabricated ~$42.50 "funding" cost instead.
    $splitFillTx = [
        ['type' => 'Open Position', 'symbol' => 'ENAUSDT', 'amount' => -40.00, 'time' => '2026-10-30 14:24:19'],
        ['type' => 'Open Position', 'symbol' => 'ENAUSDT', 'amount' => -42.50, 'time' => '2026-10-30 14:24:20'],
        ['type' => 'Close Position', 'symbol' => 'ENAUSDT', 'amount' => 36.46, 'time' => '2026-10-30 15:10:00'],
    ];
    $splitRows = bf_find_open_position_rows($splitFillTx, 'ENAUSDT', '2026-10-30 14:24:19');
    $check('split-second fills: both Open Position rows found', count($splitRows ?? []), 2);
    $splitReconciled = bf_reconcile_trade_funding($splitFillTx, 'ENAUSDT', '2026-10-30 14:24:19', '2026-10-30 15:10:00', -46.04);
    $check('split-second fills: era', $splitReconciled['era'], 'margin');
    $check('split-second fills: realised_pnl (close + BOTH opens)', $splitReconciled['realised_pnl'], -46.04);
    $check('split-second fills: funding is the real near-zero gap, not the missed $42.50 fill', $splitReconciled['funding'], 0.0);

    // v3.31.0 — the ±5s window must never reach across an intervening Close Position for
    // the same pair and pick up a different, already-closed position's own Open row.
    $boundaryTx = [
        ['type' => 'Open Position', 'symbol' => 'ENAUSDT', 'amount' => -10.00, 'time' => '2026-10-30 14:24:17'],
        ['type' => 'Close Position', 'symbol' => 'ENAUSDT', 'amount' => 9.50, 'time' => '2026-10-30 14:24:18'],
        ['type' => 'Open Position', 'symbol' => 'ENAUSDT', 'amount' => -40.00, 'time' => '2026-10-30 14:24:19'],
        ['type' => 'Open Position', 'symbol' => 'ENAUSDT', 'amount' => -42.50, 'time' => '2026-10-30 14:24:20'],
        ['type' => 'Close Position', 'symbol' => 'ENAUSDT', 'amount' => 36.46, 'time' => '2026-10-30 15:10:00'],
    ];
    $boundaryRows = bf_find_open_position_rows($boundaryTx, 'ENAUSDT', '2026-10-30 14:24:19');
    $check('window excludes a prior position\'s own Open across an intervening Close', count($boundaryRows ?? []), 2);

    // v3.31.0 — sanity guard: a margin-era gap this large relative to the card's own PnL
    // is flagged for manual review, never saved as a real funding number.
    $badMatchTx = [
        ['type' => 'Open Position', 'symbol' => 'XXXUSDT', 'amount' => -100.00, 'time' => '2026-10-30 10:00:00'],
        ['type' => 'Close Position', 'symbol' => 'XXXUSDT', 'amount' => 50.00, 'time' => '2026-10-30 10:30:00'],
    ];
    $flagged = bf_reconcile_trade_funding($badMatchTx, 'XXXUSDT', '2026-10-30 10:00:00', '2026-10-30 10:30:00', 10.00);
    $check('funding-gap guard: era is flagged', $flagged['era'], 'flagged');
    $check('funding-gap guard: funding is null, not a guessed number', $flagged['funding'], null);
    $check('funding-gap guard: realised_pnl falls back to cardPnl', $flagged['realised_pnl'], 10.0);
    $check('funding-gap guard: carries a reason string', is_string($flagged['flag_reason'] ?? null), true);

    fwrite(STDOUT, "bitfunded_parser.php self-test: $pass passed, $fail failed\n");
    if ($fail > 0) exit(1);
}
