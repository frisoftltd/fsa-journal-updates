<?php
// FundedControl Hyro paste parser: pure functions, no DB, no session. Tests: php app/tests/hyro_parser_test.php
// Inputs are pasted terminal text (Trade History required; Order History, Details panel, Positions optional).

const HYRO_DEFAULT_SOURCE_TZ = 'Africa/Kigali';
const HYRO_STORE_TZ = 'UTC';
const HYRO_DATE_TZ = 'Africa/Kigali';
const HYRO_NET_TOLERANCE = 0.02;
const HYRO_FEE_DIFF_FLAG = 0.05;
const HYRO_FUNDING_SANITY_PCT = 0.5;
const HYRO_MAX_POSITION_DAYS = 30;

class HyroParseException extends Exception {}

const HYRO_MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
const HYRO_MONEY = '[+-]?\s?\$\s?[+-]?[\d,]*\.?\d+';

/** Collapses every whitespace run (tabs, newlines, NBSP) to one space so tab layout never matters. */
function hyro_flatten(string $s): string {
    $s = str_replace(["\u{2212}", "\u{2013}"], '-', $s);
    $s = preg_replace('/[\x{00A0}\x{200B}\x{FEFF}]/u', ' ', $s);
    return trim(preg_replace('/\s+/u', ' ', $s));
}

/** "-$51.11", "$-51.11", "+$0.14", "$3,232.63", "-51.11" -> float; "—" or "" -> null. */
function hyro_money(string $s): ?float {
    $s = trim($s);
    if ($s === '' || $s === '—' || $s === '-') return null;
    if (!preg_match('/^([+-])?\s?\$?\s?([+-])?\s?([\d,]*\.?\d+)$/', $s, $m)) {
        throw new HyroParseException("Cannot read \"$s\" as an amount.");
    }
    $v = (float) str_replace(',', '', $m[3]);
    return ($m[1] === '-' || $m[2] === '-') ? -$v : $v;
}

function hyro_num(string $s): float {
    return (float) str_replace(',', '', trim($s));
}

function hyro_eq(?float $a, ?float $b, float $eps = 1e-6): bool {
    return $a !== null && $b !== null && abs($a - $b) <= $eps;
}

/** Non-negative decimal string -> [integer digits, fraction digits]; "$" and "," are dropped. */
function hyro_dec_split(string $s): array {
    $s = str_replace(['$', ','], '', trim($s));
    $p = explode('.', $s, 2);
    $i = ltrim($p[0], '0');
    return [$i === '' ? '0' : $i, $p[1] ?? ''];
}

function hyro_big_cmp(string $a, string $b): int {
    $a = ltrim($a, '0'); $b = ltrim($b, '0');
    return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
}

/** a - b for digit strings with a >= b. */
function hyro_big_sub(string $a, string $b): string {
    $a = strrev($a); $b = strrev($b); $out = ''; $borrow = 0;
    for ($i = 0, $n = strlen($a); $i < $n; $i++) {
        $d = (int) $a[$i] - $borrow - (int) ($b[$i] ?? 0);
        $borrow = $d < 0 ? 1 : 0;
        $out .= $d < 0 ? $d + 10 : $d;
    }
    $r = ltrim(strrev($out), '0');
    return $r === '' ? '0' : $r;
}

function hyro_big_mul(string $a, string $b): string {
    if ($a === '0' || $b === '0') return '0';
    $la = strlen($a); $lb = strlen($b); $r = array_fill(0, $la + $lb, 0);
    for ($i = $la - 1; $i >= 0; $i--) {
        for ($j = $lb - 1; $j >= 0; $j--) {
            $p = (int) $a[$i] * (int) $b[$j] + $r[$i + $j + 1];
            $r[$i + $j + 1] = $p % 10;
            $r[$i + $j] += intdiv($p, 10);
        }
    }
    $s = ltrim(implode('', $r), '0');
    return $s === '' ? '0' : $s;
}

function hyro_big_inc(string $a): string {
    for ($i = strlen($a) - 1; $i >= 0; $i--) {
        if ($a[$i] !== '9') { $a[$i] = (string) ((int) $a[$i] + 1); return $a; }
        $a[$i] = '0';
    }
    return '1' . $a;
}

/** (close - entry) x qty x dir as [exact decimal string, value rounded half away from zero to 2dp]. */
function hyro_dec_gross(string $entry, string $close, string $qty, int $dir): array {
    [$ei, $ef] = hyro_dec_split($entry);
    [$ci, $cf] = hyro_dec_split($close);
    [$qi, $qf] = hyro_dec_split($qty);
    $scale = max(strlen($ef), strlen($cf));
    $e = ltrim($ei . str_pad($ef, $scale, '0'), '0') ?: '0';
    $c = ltrim($ci . str_pad($cf, $scale, '0'), '0') ?: '0';
    $cmp = hyro_big_cmp($c, $e);
    if ($cmp === 0) return ['0', 0.0];
    $mag = $cmp > 0 ? hyro_big_sub($c, $e) : hyro_big_sub($e, $c);
    $p = hyro_big_mul($mag, ltrim($qi . $qf, '0') ?: '0');
    $ts = $scale + strlen($qf);
    $neg = ($cmp > 0 ? 1 : -1) * $dir < 0;

    $pp = str_pad($p, $ts + 1, '0', STR_PAD_LEFT);
    $frac = rtrim(substr($pp, strlen($pp) - $ts), '0');
    $exact = substr($pp, 0, strlen($pp) - $ts) . ($frac === '' ? '' : '.' . $frac);
    if ($ts === 0) $exact = $pp;

    if ($ts <= 2) $cents = $p . str_repeat('0', 2 - $ts);
    else {
        $drop = $ts - 2;
        $pd = str_pad($p, $drop + 1, '0', STR_PAD_LEFT);
        $cents = substr($pd, 0, -$drop);
        if ($pd[strlen($pd) - $drop] >= '5') $cents = hyro_big_inc($cents);
    }
    $cents = str_pad($cents, 3, '0', STR_PAD_LEFT);
    $rounded = (float) (substr($cents, 0, -2) . '.' . substr($cents, -2));
    return [($neg ? '-' : '') . $exact, $neg ? -$rounded : $rounded];
}

function hyro_month(string $m): int {
    $k = strtolower(substr($m, 0, 3));
    if (!isset(HYRO_MONTHS[$k])) throw new HyroParseException("Unknown month \"$m\".");
    return HYRO_MONTHS[$k];
}

/** 'hyro' | 'bitfunded' | 'unknown', so either importer page can reject the other firm's paste. */
function hyro_detect_format(string $text): string {
    $t = hyro_flatten($text);
    if (preg_match('/Closed Symbol Direction Qty Entry Close ROE Realized P&L|Time Symbol Side Type Price Filled \/ Qty|Coin Size Position Value|Closing order ID|Total Net PnL/i', $t)) return 'hyro';
    if (preg_match('/Opening Time/i', $t) && preg_match('/Liquidate Date|Liquidation Qty|Perpetual/i', $t)) return 'bitfunded';
    return 'unknown';
}

function hyro_require_hyro(string $t, string $what): void {
    if (hyro_detect_format($t) === 'bitfunded') {
        throw new HyroParseException("This looks like a Bitfunded Position History paste, not Hyro $what. Use the Bitfunded import page.");
    }
}

/** Number of open positions in a Positions table paste (they are skipped, never imported). */
function hyro_count_open_positions(string $text): int {
    $t = hyro_flatten($text);
    if ($t === '') return 0;
    hyro_require_hyro($t, 'Positions');
    return preg_match_all('/[A-Z0-9]+ \d+x (?:Cross|Isolated) (?:LONG|SHORT)/i', $t);
}

/** Closed rows: day, mon, year|null, h, mi, symbol, direction, qty, entry, close, roe, pnl. */
function hyro_parse_trade_history(string $text): array {
    $t = hyro_flatten($text);
    if ($t === '') throw new HyroParseException('Trade History is empty.');
    hyro_require_hyro($t, 'Trade History');
    if (!preg_match('/Closed Symbol Direction Qty Entry Close ROE Realized P&L/i', $t, $h, PREG_OFFSET_CAPTURE)) {
        throw new HyroParseException('Trade History header not found (expected: Closed, Symbol, Direction, Qty, Entry, Close, ROE, Realized P&L).');
    }
    $body = substr($t, $h[0][1] + strlen($h[0][0]));
    $re = '/(\d{1,2}) ([A-Za-z]{3})(?: (\d{4}))?, (\d{1,2}):(\d{2}) ([A-Z0-9]+) (Long|Short) ([\d,]*\.?\d+) (\$[\d,]*\.?\d+) (\$[\d,]*\.?\d+) ([+-]?[\d.,]+)% (' . HYRO_MONEY . ')/i';
    $n = preg_match_all($re, $body, $mm, PREG_SET_ORDER);
    $expected = preg_match_all('/\d{1,2} [A-Za-z]{3}(?: \d{4})?, \d{1,2}:\d{2} [A-Z0-9]+ (?:Long|Short)/i', $body);
    if ($n !== $expected) throw new HyroParseException("Could not read " . ($expected - $n) . " of $expected Trade History rows; re-copy the table.");
    if ($n === 0) throw new HyroParseException('No closed trades found in Trade History.');
    $rows = [];
    foreach ($mm as $m) {
        $rows[] = [
            'day' => (int) $m[1], 'mon' => hyro_month($m[2]), 'year' => $m[3] !== '' ? (int) $m[3] : null,
            'h' => (int) $m[4], 'mi' => (int) $m[5], 'symbol' => strtoupper($m[6]), 'direction' => ucfirst(strtolower($m[7])),
            'qty' => hyro_num($m[8]), 'entry' => hyro_money($m[9]), 'close' => hyro_money($m[10]),
            'qty_raw' => $m[8], 'entry_raw' => $m[9], 'close_raw' => $m[10],
            'roe' => hyro_num($m[11]), 'pnl' => hyro_money($m[12]),
        ];
    }
    return $rows;
}

/** Order rows: day, mon, h, mi, s, symbol, side, kind (market|limit|SL|TP), filled, qty, avg, fee, status. */
function hyro_parse_order_history(string $text): array {
    $t = hyro_flatten($text);
    if ($t === '') return [];
    hyro_require_hyro($t, 'Order History');
    if (!preg_match('/Time Symbol Side Type Price Filled \/ Qty Avg fill Fee Status/i', $t, $h, PREG_OFFSET_CAPTURE)) {
        throw new HyroParseException('Order History header not found (expected: Time, Symbol, Side, Type, Price, Filled / Qty, Avg fill, Fee, Status).');
    }
    $body = substr($t, $h[0][1] + strlen($h[0][0]));
    $re = '#(\d{1,2})/(\d{1,2}), (\d{1,2}):(\d{2}):(\d{2}) ([A-Z0-9]+) (Buy|Sell) (Market|Limit|(?:TP|SL)(?: \S)? reduce) (Market|\$[\d,]*\.?\d+|—) ([\d,]*\.?\d+) / ([\d,]*\.?\d+) (—|\$[\d,]*\.?\d+) (—|\$[\d,]*\.?\d+) (Filled|Cancelled|Canceled|Rejected|Expired|Partially filled|Waiting for trigger)#iu';
    $n = preg_match_all($re, $body, $mm, PREG_SET_ORDER);
    $expected = preg_match_all('#\d{1,2}/\d{1,2}, \d{1,2}:\d{2}:\d{2} [A-Z0-9]+ (?:Buy|Sell)#i', $body);
    if ($n !== $expected) throw new HyroParseException("Could not read " . ($expected - $n) . " of $expected Order History rows; re-copy the table.");
    $rows = [];
    foreach ($mm as $m) {
        $type = strtoupper($m[8]);
        $kind = str_starts_with($type, 'SL') ? 'SL' : (str_starts_with($type, 'TP') ? 'TP' : strtolower($m[8]));
        $rows[] = [
            'day' => (int) $m[1], 'mon' => (int) $m[2], 'h' => (int) $m[3], 'mi' => (int) $m[4], 's' => (int) $m[5],
            'symbol' => strtoupper($m[6]), 'side' => ucfirst(strtolower($m[7])), 'kind' => $kind,
            'filled' => hyro_num($m[10]), 'qty' => hyro_num($m[11]), 'avg' => hyro_money($m[12]), 'fee' => hyro_money($m[13]),
            'status' => strtolower($m[14]),
        ];
    }
    return $rows;
}

/** One entry per Details panel (split at each "Opened d Mon yyyy"); absent labels stay null. */
function hyro_parse_details(string $text): array {
    $t = hyro_flatten($text);
    if ($t === '') return [];
    hyro_require_hyro($t, 'Details');
    if (!preg_match('/Closing order ID|Total Net PnL|Realized Net PnL/i', $t)) {
        throw new HyroParseException('This does not look like a Hyro trade Details panel (no closing order ID or PnL breakdown).');
    }
    $segs = preg_split('/(?=Opened \d{1,2} [A-Za-z]{3} \d{4})/', $t, -1, PREG_SPLIT_NO_EMPTY);
    $out = [];
    foreach ($segs as $s) {
        if (!preg_match('/Closing order ID|Total Net PnL|Realized Net PnL/i', $s)) continue;
        $money = fn(string $label) => preg_match('/' . $label . ' (' . HYRO_MONEY . '|[+-]?[\d,]*\.?\d+)/i', $s, $m) ? hyro_money($m[1]) : null;
        $dt = function (string $label, bool $secs) use ($s) {
            $re = '/' . $label . ' (\d{1,2}) ([A-Za-z]{3})(?: (\d{4}))?, (\d{1,2}):(\d{2})' . ($secs ? ':(\d{2})' : '') . '/i';
            if (!preg_match($re, $s, $m)) return null;
            return ['day' => (int) $m[1], 'mon' => hyro_month($m[2]), 'year' => $m[3] !== '' ? (int) $m[3] : null,
                    'h' => (int) $m[4], 'mi' => (int) $m[5], 's' => $secs ? (int) $m[6] : 0];
        };
        $d = [
            'order_id' => preg_match('/Closing order ID:? ([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i', $s, $m) ? strtolower($m[1]) : null,
            'opened' => $dt('Opened', false), 'closed' => $dt('Closed', false), 'filled' => $dt('Filled', true),
            'entry' => $money('Entry price'), 'close' => $money('Close price'),
            'qty' => preg_match('/Quantity ([\d,]*\.?\d+)/i', $s, $m) ? hyro_num($m[1]) : null,
            'leverage' => preg_match('/Leverage (\d+)x/i', $s, $m) ? (int) $m[1] : null,
            'margin' => $money('Used margin'),
            'gross' => $money('Total Gross PnL') ?? $money('Realized Gross PnL'),
            'net' => $money('Total Net PnL') ?? $money('Realized Net PnL'),
            'commissions' => $money('Commissions'),
            'funding' => $money('Funding Fee'),
        ];
        if ($d['commissions'] !== null) $d['commissions'] = abs($d['commissions']);
        $out[] = $d;
    }
    if (!$out) throw new HyroParseException('No readable Details panel found.');
    return $out;
}

/** Local wall-clock -> UTC plus the Kigali calendar date; warns on a nonexistent or near-DST time. */
function hyro_local_to_utc(int $y, int $mo, int $d, int $h, int $mi, int $s, DateTimeZone $tz): array {
    $local = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $s);
    if (!checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $s > 59) throw new HyroParseException("Invalid date/time $local.");
    $dt = new DateTimeImmutable($local, $tz);
    $warn = [];
    if ($dt->format('Y-m-d H:i:s') !== $local) $warn[] = "$local does not exist in {$tz->getName()}; treated as " . $dt->format('H:i:s') . '.';
    elseif ($tz->getOffset($dt->modify('-1 day')) !== $tz->getOffset($dt->modify('+1 day'))) $warn[] = "$local is near a daylight-saving change in {$tz->getName()}; check the stored time.";
    return [
        'local' => $local,
        'utc' => $dt->setTimezone(new DateTimeZone(HYRO_STORE_TZ))->format('Y-m-d H:i:s'),
        'kigali_date' => $dt->setTimezone(new DateTimeZone(HYRO_DATE_TZ))->format('Y-m-d'),
        'warnings' => $warn,
    ];
}

/** Latest year (<= now's year in the source zone) whose d/mo h:mi:s is not in the future. */
function hyro_infer_year(int $d, int $mo, int $h, int $mi, int $s, DateTimeZone $tz, DateTimeImmutable $now): int {
    $y = (int) $now->setTimezone($tz)->format('Y');
    for ($i = 0; $i < 8; $i++, $y--) {
        if (!checkdate($mo, $d, $y)) continue;
        if (new DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $s), $tz) <= $now) return $y;
    }
    throw new HyroParseException("Cannot infer a year for $d/$mo.");
}

function hyro_dt(array $p, int $year, DateTimeZone $tz): DateTimeImmutable {
    if (!checkdate($p['mon'], $p['day'], $year)) throw new HyroParseException("Invalid date {$p['day']}/{$p['mon']}/$year.");
    return new DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $p['mon'], $p['day'], $p['h'], $p['mi'], $p['s'] ?? 0), $tz);
}

function hyro_synthetic_id(string $symbol, string $dir, float $qty, float $entry, float $close, string $closeMinuteUtc): string {
    return 'syn:' . substr(sha1(implode('|', [$symbol, $dir, sprintf('%.8F', $qty), sprintf('%.8F', $entry), sprintf('%.8F', $close), $closeMinuteUtc])), 0, 32);
}

/**
 * Combines the pastes into importable trades. opts: source_tz (default Africa/Kigali), now (DateTimeImmutable).
 * A trade with any 'flags' entry is not importable; 'warnings' are informational.
 */
function hyro_build_trades(string $tradeHistory, ?string $orderHistory = null, ?string $details = null, ?string $positions = null, array $opts = []): array {
    try {
        $tz = new DateTimeZone($opts['source_tz'] ?? HYRO_DEFAULT_SOURCE_TZ);
    } catch (Exception $e) {
        throw new HyroParseException('Unknown source timezone "' . ($opts['source_tz'] ?? '') . '".');
    }
    $now = $opts['now'] ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $closed = hyro_parse_trade_history($tradeHistory);
    $orders = $orderHistory !== null ? hyro_parse_order_history($orderHistory) : [];
    $panels = $details !== null ? hyro_parse_details($details) : [];
    $skipped = $positions !== null ? hyro_count_open_positions($positions) : 0;

    $groups = [];
    foreach ($orders as $o) $groups[$o['symbol'] . '|' . sprintf('%02d/%02d %02d:%02d:%02d', $o['day'], $o['mon'], $o['h'], $o['mi'], $o['s'])][] = $o;

    $trades = [];
    $seen = [];
    foreach ($closed as $r) {
        $w = [];
        $f = [];
        $dir = $r['direction'] === 'Short' ? -1 : 1;
        $entrySide = $dir < 0 ? 'Sell' : 'Buy';

        $panel = null;
        foreach ($panels as $p) {
            if (hyro_eq($p['qty'], $r['qty']) && hyro_eq($p['entry'], $r['entry']) && hyro_eq($p['close'], $r['close'])
                && $p['closed'] && $p['closed']['day'] === $r['day'] && $p['closed']['mon'] === $r['mon']) { $panel = $p; break; }
        }
        if ($details !== null && !$panel) $w[] = 'No Details panel matched this trade; fees, funding and the order ID come from other inputs.';

        $closeYear = $r['year'] ?? ($panel['closed']['year'] ?? null);
        if ($closeYear === null) $closeYear = hyro_infer_year($r['day'], $r['mon'], $r['h'], $r['mi'], 0, $tz, $now);
        $closeP = ($panel && $panel['filled']) ? $panel['filled'] : ['day' => $r['day'], 'mon' => $r['mon'], 'h' => $r['h'], 'mi' => $r['mi'], 's' => 0];
        if (!($panel && $panel['filled'])) $w[] = 'Close time has minute precision only (seconds set to 00).';
        $closeDt = hyro_dt($closeP, $closeYear, $tz);

        $entryGroup = null;
        $matches = [];
        foreach ($groups as $key => $rows) {
            foreach ($rows as $o) {
                if ($o['symbol'] === $r['symbol'] && $o['side'] === $entrySide && $o['kind'] === 'market' && $o['status'] === 'filled'
                    && hyro_eq($o['filled'], $r['qty']) && hyro_eq($o['avg'], $r['entry'])) { $matches[$key] = $rows; break; }
            }
        }
        if (count($matches) === 1) $entryGroup = reset($matches);
        elseif (count($matches) > 1) $w[] = count($matches) . ' order groups match this entry; Order History not used.';
        elseif ($orderHistory !== null) $w[] = 'No Order History rows matched this trade; open time and exit type unknown.';

        $openP = null;
        $exit = null;
        $orderFees = null;
        if ($entryGroup) {
            $e = $entryGroup[0];
            foreach ($entryGroup as $o) if ($o['kind'] === 'market' && $o['side'] === $entrySide && $o['status'] === 'filled') { $e = $o; break; }
            $openP = ['day' => $e['day'], 'mon' => $e['mon'], 'h' => $e['h'], 'mi' => $e['mi'], 's' => $e['s']];
            $orderFees = 0.0;
            foreach ($entryGroup as $o) {
                if ($o['status'] === 'filled' && $o['fee'] !== null) $orderFees += $o['fee'];
                if ($o['status'] === 'filled' && ($o['kind'] === 'SL' || $o['kind'] === 'TP') && hyro_eq($o['avg'], $r['close'])) {
                    $exit = $o['kind'] === 'SL' ? 'Stop Loss' : 'Take Profit';
                }
            }
            if (!$exit) {
                foreach ($groups as $rows) foreach ($rows as $o) {
                    if ($o['symbol'] === $r['symbol'] && $o['side'] !== $entrySide && $o['kind'] === 'market' && $o['status'] === 'filled'
                        && hyro_eq($o['filled'], $r['qty']) && hyro_eq($o['avg'], $r['close'])) {
                        $exit = 'Manual Closing';
                        $orderFees += (float) $o['fee'];
                        $w[] = 'Exit inferred as a manual close from a matching market order.';
                        break 2;
                    }
                }
            }
        } elseif ($panel && $panel['opened']) {
            $openP = ['day' => $panel['opened']['day'], 'mon' => $panel['opened']['mon'], 'h' => $panel['opened']['h'], 'mi' => $panel['opened']['mi'], 's' => 0];
            $w[] = 'Open time has minute precision only (from Details).';
        }
        if (!$exit) $w[] = 'Exit type unknown (no filled SL/TP or matching market close found).';

        $openDt = null;
        if ($openP) {
            $explicitYear = $panel && $panel['opened'] && $panel['opened']['year'];
            $oy = $explicitYear ? $panel['opened']['year'] : (int) $closeDt->format('Y');
            $cm = (int) $closeDt->format('n'); $cd = (int) $closeDt->format('j');
            if (!$explicitYear && ($openP['mon'] > $cm || ($openP['mon'] === $cm && $openP['day'] > $cd))) $oy--;
            try {
                $openDt = hyro_dt($openP, $oy, $tz);
            } catch (HyroParseException $e) {
                $f[] = "Open date {$openP['day']}/{$openP['mon']} does not exist in $oy.";
            }
            if ($openDt && $openDt > $closeDt) {
                $f[] = 'Open time ' . $openDt->format('Y-m-d H:i:s') . ' is after the close time ' . $closeDt->format('Y-m-d H:i:s') . '; the year is not adjusted.';
            } elseif ($openDt) {
                $days = (int) floor(($closeDt->getTimestamp() - $openDt->getTimestamp()) / 86400);
                if (($closeDt->getTimestamp() - $openDt->getTimestamp()) > HYRO_MAX_POSITION_DAYS * 86400) $f[] = "Position open for $days days (over " . HYRO_MAX_POSITION_DAYS . ' days); check the dates.';
            }
        } else {
            $w[] = 'Open time unknown (needs Order History or Details).';
        }

        $out = hyro_local_to_utc((int) $closeDt->format('Y'), (int) $closeDt->format('n'), (int) $closeDt->format('j'), (int) $closeDt->format('G'), (int) $closeDt->format('i'), (int) $closeDt->format('s'), $tz);
        $in = $openDt ? hyro_local_to_utc((int) $openDt->format('Y'), (int) $openDt->format('n'), (int) $openDt->format('j'), (int) $openDt->format('G'), (int) $openDt->format('i'), (int) $openDt->format('s'), $tz) : null;
        $w = array_merge($w, $out['warnings'], $in ? $in['warnings'] : []);

        $net = $r['pnl'];
        if ($panel && $panel['net'] !== null && !hyro_eq($panel['net'], $net, 0.005)) $f[] = "Details net {$panel['net']} differs from Trade History P&L $net.";
        [$grossExact, $grossRounded] = hyro_dec_gross($r['entry_raw'], $r['close_raw'], $r['qty_raw'], $dir);
        $grossCalc = (float) $grossExact;
        $gross = ($panel && $panel['gross'] !== null) ? $panel['gross'] : $grossRounded;
        if ($panel && $panel['gross'] !== null && abs($panel['gross'] - $grossCalc) > HYRO_NET_TOLERANCE + 0.005) $f[] = "Details gross {$panel['gross']} disagrees with qty x price move (" . round($grossCalc, 3) . ').';

        $fees = null;
        if ($panel && $panel['commissions'] !== null) {
            $fees = $panel['commissions'];
            if ($orderFees !== null && abs($orderFees - $fees) > 0.0049) {
                $diff = round(abs($orderFees - $fees), 2);
                $w[] = "Fees differ by $diff (Details $fees vs Order History " . round($orderFees, 2) . '); using Details.';
                if ($diff > HYRO_FEE_DIFF_FLAG) $f[] = "Fees disagree by $diff between Details and Order History.";
            }
        } elseif ($orderFees !== null) {
            $fees = round($orderFees, 2);
        } else {
            $w[] = 'Fees unknown (needs Order History or Details).';
        }

        $fundingRecv = null;
        if ($panel && $panel['funding'] !== null) {
            $fundingRecv = $panel['funding'];
            if ($fees !== null && abs($gross - $fees + $fundingRecv - $net) > HYRO_NET_TOLERANCE) {
                $f[] = 'Net does not reconcile: gross ' . $gross . ' - fees ' . $fees . ' + funding ' . $fundingRecv . ' vs net ' . $net . '.';
            }
        } elseif ($fees !== null) {
            $fundingRecv = round($net - ($grossCalc - $fees) + 1e-9, 2);
            $notional = $r['qty'] * $r['entry'];
            if (abs($fundingRecv) > $notional * HYRO_FUNDING_SANITY_PCT / 100 + 0.5) $f[] = "Derived funding $fundingRecv is implausibly large; check fees and prices.";
        }

        $closeMin = (new DateTimeImmutable($out['utc'], new DateTimeZone('UTC')))->format('Y-m-d H:i');
        $synthetic = hyro_synthetic_id($r['symbol'], $r['direction'], $r['qty'], $r['entry'], $r['close'], $closeMin);
        $extId = ($panel && $panel['order_id']) ? $panel['order_id'] : $synthetic;
        if (isset($seen[$extId])) $f[] = 'Duplicate of another trade in this paste.';
        $seen[$extId] = true;
        if (!($panel && $panel['order_id'])) $w[] = 'No closing order ID; using a synthetic key.';

        $trades[] = [
            'symbol' => $r['symbol'], 'direction' => $r['direction'], 'qty' => $r['qty'],
            'entry_price' => $r['entry'], 'exit_price' => $r['close'],
            'time_in_local' => $in ? $in['local'] : null, 'time_in_utc' => $in ? $in['utc'] : null,
            'time_out_local' => $out['local'], 'time_out_utc' => $out['utc'],
            'trade_date' => $in ? $in['kigali_date'] : $out['kigali_date'], 'close_date' => $out['kigali_date'],
            'pnl' => $gross, 'fees' => $fees, 'funding' => $fundingRecv === null ? null : round(-$fundingRecv, 2),
            'funding_received' => $fundingRecv, 'net_pnl' => $net,
            'result' => $gross > 0 ? 'Win' : ($gross < 0 ? 'Loss' : 'Break Even'),
            'exit_reason' => $exit, 'leverage' => $panel['leverage'] ?? null, 'margin' => $panel['margin'] ?? null,
            'external_id' => $extId, 'external_id_kind' => ($panel && $panel['order_id']) ? 'order_id' : 'synthetic',
            'fingerprint' => $synthetic, 'source_tz' => $tz->getName(),
            'warnings' => $w, 'flags' => $f, 'importable' => !$f,
        ];
    }
    return ['trades' => $trades, 'skipped_open_positions' => $skipped, 'source_tz' => $tz->getName()];
}
