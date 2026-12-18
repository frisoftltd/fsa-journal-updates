<?php
// Hyro parser self-test: no DB, no network. Run: php app/tests/hyro_parser_test.php
// Tables are the raw terminal copy of 18 Dec 2026; the Details panel is transcribed from screenshots.

require_once __DIR__ . '/../includes/hyro_parser.php';

$pass = 0; $fail = 0;
function check(string $name, $actual, $expected): void {
    global $pass, $fail;
    $ok = is_float($expected) ? (is_numeric($actual) && abs($actual - $expected) < 1e-9) : $actual === $expected;
    if ($ok) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
}
function throwsWith(string $name, callable $fn, string $needle): void {
    try { $fn(); check("$name (should throw)", 'no exception', 'exception'); }
    catch (HyroParseException $e) { check($name, stripos($e->getMessage(), $needle) !== false, true); if (stripos($e->getMessage(), $needle) === false) fwrite(STDERR, "  message: " . $e->getMessage() . "\n"); }
}
function utc(string $s): DateTimeImmutable { return new DateTimeImmutable($s, new DateTimeZone('UTC')); }

$TH = "Closed\tSymbol\tDirection\tQty\tEntry\tClose\tROE\tRealized P&L\t\n17 Dec, 12:30\tSOLUSDT\tShort\t41.5\t\$55.610\t\$56.800\t-22.15%\t-\$51.11\t\nDetails\n";
$OH = <<<TXT
Time    Symbol    Side    Type    Price    Filled / Qty    Avg fill    Fee    Status
18/12, 11:02:42    VVVUSDT    Buy    Market    Market    48.14 / 48.14    \$26.5193    \$0.51    Filled
18/12, 11:02:42    VVVUSDT    Sell    TP · reduce    Market    0 / 48.14    —    —    Waiting for trigger
18/12, 11:02:42    VVVUSDT    Sell    SL · reduce    Market    0 / 48.14    —    —    Waiting for trigger
17/12, 10:05:22    LTCUSDT    Buy    Market    Market    78.5 / 78.5    \$40.09    \$1.26    Filled
17/12, 10:05:22    LTCUSDT    Sell    SL · reduce    Market    0 / 78.5    —    —    Waiting for trigger
17/12, 10:05:22    LTCUSDT    Sell    TP · reduce    Market    0 / 78.5    —    —    Waiting for trigger
16/12, 08:11:02    SOLUSDT    Buy    TP · reduce    Market    0 / 41.5    —    —    Cancelled
16/12, 08:11:02    SOLUSDT    Buy    SL · reduce    Market    41.5 / 41.5    \$56.800    \$0.94    Filled
16/12, 08:11:02    SOLUSDT    Sell    Market    Market    41.5 / 41.5    \$55.610    \$0.92    Filled
TXT;
$POS = <<<TXT
Coin    Size    Position Value (USDT)    Initial Margin    Maintenance Margin    Entry Price    Mark Price    Unrealized PnL    Challenge PnL     Liq. Price    Breach Est.     TP/SL
LTCUSDT
10x
Cross
LONG
78.5    \$3,232.63    \$324.40    \$22.79    \$40.09    \$41.18
\$85.22 (+2.64%)

-\$1.72
Funding -\$0.46
Trading fees -\$1.26
—    —
\$42.05
/
\$39.49
Est. -\$48.70

Trailing
Close
Close…
VVVUSDT
10x
Cross
LONG
48.14    \$1,333.90    \$133.85    \$33.81    \$26.5193    \$27.7088
\$57.26 (+4.29%)

-\$0.57
Funding -\$0.06
Trading fees -\$0.51
—    —
\$29.5580
/
\$25.4900
Est. -\$50.06

Trailing
Close
Close…
TXT;
$DET = 'Overview Opened 16 Dec 2026, 08:11 Closed 17 Dec 2026, 12:30 Duration 1d 4h Closing order ID 382b05b9-fc30-4997-b40f-28a3bb60981d '
     . 'Entry price $55.610 Leverage 10x Used margin $230.78 ROE -22.15% Close price $56.800 Quantity 41.5 SOL ($2,307.82) Protected not tracked in this environment yet Realized PnL -$51.11 '
     . 'PnL Breakdown Total Net PnL -51.11 Total Gross PnL -49.39 Realized Net PnL -51.11 Realized Gross PnL -49.39 Transaction Costs -1.73 '
     . 'Commissions -1.87 open -0.92 close -0.94 Funding Fee +0.14 Slippage 0.42 open 0.42 close 0.00 Trigger gap 0.000 '
     . 'Triggered 17 Dec, 12:30:23.981 at 56.800 Last price at trigger 56.800 Filled 17 Dec, 12:30:30.348 at 56.800 Execution delay adjustment -0.830';
$NOW = utc('2026-12-18 12:00:00');
$opts = ['now' => $NOW];

// ---- format detection and rejection
check('detect trade history', hyro_detect_format($TH), 'hyro');
check('detect order history', hyro_detect_format($OH), 'hyro');
check('detect positions', hyro_detect_format($POS), 'hyro');
check('detect details', hyro_detect_format($DET), 'hyro');
$BF = "BNBUSDT Perpetual\nLong\n5X\nIsolated\nClose All\nStop Loss\nOpening Time\n2026-09-14 06:08:19\nAverage price\n723.41 USDT\nRealized PnL\n-98.68USDT\nLiquidation Qty\n6.75 BNB\nLiquidate Date\n2026-09-15 20:49:24\n";
check('detect bitfunded', hyro_detect_format($BF), 'bitfunded');
check('detect junk', hyro_detect_format('hello world'), 'unknown');
throwsWith('bitfunded into trade history', fn() => hyro_parse_trade_history($BF), 'Bitfunded');
throwsWith('bitfunded into order history', fn() => hyro_parse_order_history($BF), 'Bitfunded');
throwsWith('bitfunded into details', fn() => hyro_parse_details($BF), 'Bitfunded');
throwsWith('bitfunded as build input', fn() => hyro_build_trades($BF, null, null, null, $opts), 'Bitfunded');
throwsWith('junk trade history', fn() => hyro_parse_trade_history('hello world'), 'header not found');
throwsWith('empty trade history', fn() => hyro_parse_trade_history("  \n"), 'empty');

// ---- trade history parse, and layout independence
$rows = hyro_parse_trade_history($TH);
check('TH row count', count($rows), 1);
check('TH symbol', $rows[0]['symbol'], 'SOLUSDT');
check('TH direction', $rows[0]['direction'], 'Short');
check('TH qty', $rows[0]['qty'], 41.5);
check('TH entry', $rows[0]['entry'], 55.61);
check('TH close', $rows[0]['close'], 56.8);
check('TH pnl', $rows[0]['pnl'], -51.11);
check('TH roe', $rows[0]['roe'], -22.15);
check('TH date', [$rows[0]['day'], $rows[0]['mon'], $rows[0]['h'], $rows[0]['mi'], $rows[0]['year']], [17, 12, 12, 30, null]);
$thOneCellPerLine = implode("\n", ['Closed', 'Symbol', 'Direction', 'Qty', 'Entry', 'Close', 'ROE', 'Realized P&L', '17 Dec, 12:30', 'SOLUSDT', 'Short', '41.5', '$55.610', '$56.800', '-22.15%', '-$51.11', 'Details']);
check('TH one cell per line', hyro_parse_trade_history($thOneCellPerLine)[0]['pnl'], -51.11);
check('TH spaces not tabs', hyro_parse_trade_history('Closed Symbol Direction Qty Entry Close ROE Realized P&L 17 Dec, 12:30 SOLUSDT Short 41.5 $55.610 $56.800 -22.15% -$51.11')[0]['entry'], 55.61);
check('TH nbsp and CRLF', hyro_parse_trade_history(str_replace([' ', "\n"], ["\u{00A0}", "\r\n"], $TH))[0]['pnl'], -51.11);
check('TH minus after dollar', hyro_parse_trade_history(str_replace('-$51.11', '$-51.11', $TH))[0]['pnl'], -51.11);
throwsWith('TH truncated row', fn() => hyro_parse_trade_history("Closed Symbol Direction Qty Entry Close ROE Realized P&L 17 Dec, 12:30 SOLUSDT Short 41.5 \$55.610"), 'Could not read');

// ---- order history parse
$orders = hyro_parse_order_history($OH);
check('OH row count', count($orders), 9);
check('OH SOL entry', [$orders[8]['symbol'], $orders[8]['side'], $orders[8]['kind'], $orders[8]['avg'], $orders[8]['fee'], $orders[8]['status']], ['SOLUSDT', 'Sell', 'market', 55.61, 0.92, 'filled']);
check('OH SOL SL', [$orders[7]['kind'], $orders[7]['avg'], $orders[7]['fee'], $orders[7]['status']], ['SL', 56.8, 0.94, 'filled']);
check('OH SOL TP cancelled', [$orders[6]['kind'], $orders[6]['avg'], $orders[6]['status']], ['TP', null, 'cancelled']);
check('OH waiting status', $orders[1]['status'], 'waiting for trigger');
check('OH stamp', [$orders[8]['day'], $orders[8]['mon'], $orders[8]['h'], $orders[8]['mi'], $orders[8]['s']], [16, 12, 8, 11, 2]);
throwsWith('OH unknown status', fn() => hyro_parse_order_history(str_replace('Cancelled', 'Exploded', $OH)), 'Could not read');
check('OH empty', hyro_parse_order_history(''), []);

// ---- open positions
check('positions skipped count', hyro_count_open_positions($POS), 2);
check('positions empty', hyro_count_open_positions(''), 0);

// ---- details parse
$det = hyro_parse_details($DET)[0];
check('DET order id', $det['order_id'], '382b05b9-fc30-4997-b40f-28a3bb60981d');
check('DET numbers', [$det['gross'], $det['net'], $det['commissions'], $det['funding'], $det['leverage'], $det['margin'], $det['qty'], $det['entry'], $det['close']], [-49.39, -51.11, 1.87, 0.14, 10, 230.78, 41.5, 55.61, 56.8]);
check('DET times', [$det['opened']['year'], $det['opened']['h'], $det['closed']['day'], $det['filled']['s']], [2026, 8, 17, 30]);
throwsWith('DET junk', fn() => hyro_parse_details('Overview nothing useful here'), 'Details panel');

// ---- full build: all inputs (the real SOL trade)
$res = hyro_build_trades($TH, $OH, $DET, $POS, $opts);
$t = $res['trades'][0];
check('build count', count($res['trades']), 1);
check('build skipped open positions', $res['skipped_open_positions'], 2);
check('build symbol/direction/qty', [$t['symbol'], $t['direction'], $t['qty']], ['SOLUSDT', 'Short', 41.5]);
check('build time_in local', $t['time_in_local'], '2026-12-16 08:11:02');
check('build time_in utc', $t['time_in_utc'], '2026-12-16 06:11:02');
check('build time_out local (details fill)', $t['time_out_local'], '2026-12-17 12:30:30');
check('build time_out utc', $t['time_out_utc'], '2026-12-17 10:30:30');
check('build trade_date', $t['trade_date'], '2026-12-16');
check('build close_date', $t['close_date'], '2026-12-17');
check('build pnl gross', $t['pnl'], -49.39);
check('build fees prefer details', $t['fees'], 1.87);
check('build funding received', $t['funding_received'], 0.14);
check('build funding stored sign (cost positive)', $t['funding'], -0.14);
check('build net', $t['net_pnl'], -51.11);
check('build result', $t['result'], 'Loss');
check('build exit reason', $t['exit_reason'], 'Stop Loss');
check('build leverage/margin', [$t['leverage'], $t['margin']], [10, 230.78]);
check('build external id', [$t['external_id'], $t['external_id_kind']], ['382b05b9-fc30-4997-b40f-28a3bb60981d', 'order_id']);
check('build importable', [$t['importable'], $t['flags']], [true, []]);
check('build warns about the one-cent fee difference', (bool) array_filter($t['warnings'], fn($x) => str_contains($x, 'Fees differ by 0.01')), true);
check('build source tz', $res['source_tz'], 'Africa/Kigali');
check('build reconciliation within tolerance', abs($t['pnl'] - $t['fees'] + $t['funding_received'] - $t['net_pnl']) <= HYRO_NET_TOLERANCE, true);

// ---- build without Details: derived funding and synthetic key
$r2 = hyro_build_trades($TH, $OH, null, null, $opts)['trades'][0];
check('noDET fees from order history', $r2['fees'], 1.86);
check('noDET funding derived', $r2['funding_received'], 0.14);
check('noDET net', $r2['net_pnl'], -51.11);
check('noDET time_out minute precision', $r2['time_out_utc'], '2026-12-17 10:30:00');
check('noDET synthetic id', [str_starts_with($r2['external_id'], 'syn:'), $r2['external_id_kind']], [true, 'synthetic']);
check('noDET minute warning', (bool) array_filter($r2['warnings'], fn($x) => str_contains($x, 'minute precision')), true);
check('noDET importable', $r2['importable'], true);
check('noDET gross rounds half away', $r2['pnl'], -49.39);

// ---- synthetic key is deterministic and ignores seconds
$r2b = hyro_build_trades($TH, $OH, $DET, null, $opts)['trades'][0];
check('fingerprint equal with and without details', $r2b['fingerprint'], $r2['fingerprint']);
check('fingerprint equal across runs', hyro_build_trades($TH, $OH, null, null, $opts)['trades'][0]['external_id'], $r2['external_id']);

// ---- build with Trade History only
$r3 = hyro_build_trades($TH, null, null, null, $opts)['trades'][0];
check('THonly fees null', $r3['fees'], null);
check('THonly funding null', $r3['funding'], null);
check('THonly open time null', $r3['time_in_utc'], null);
check('THonly trade_date falls back to close date', $r3['trade_date'], '2026-12-17');
check('THonly net still set', $r3['net_pnl'], -51.11);
check('THonly exit unknown', $r3['exit_reason'], null);

// ---- guards
$detBadFunding = str_replace('Funding Fee +0.14', 'Funding Fee +1.00', $DET);
$g1 = hyro_build_trades($TH, $OH, $detBadFunding, null, $opts)['trades'][0];
check('net guard flags', [$g1['importable'], (bool) array_filter($g1['flags'], fn($x) => str_contains($x, 'does not reconcile'))], [false, true]);
$detBadNet = str_replace('Total Net PnL -51.11', 'Total Net PnL -50.00', $DET);
$g2 = hyro_build_trades($TH, $OH, $detBadNet, null, $opts)['trades'][0];
check('details net vs trade history flags', $g2['importable'], false);
$detBadFees = str_replace('Commissions -1.87', 'Commissions -2.50', $DET);
$g3 = hyro_build_trades($TH, $OH, $detBadFees, null, $opts)['trades'][0];
check('large fee disagreement flags', $g3['importable'], false);
$THbigFunding = str_replace('-$51.11', '-$5.11', $TH);
$g4 = hyro_build_trades($THbigFunding, $OH, null, null, $opts)['trades'][0];
check('implausible derived funding flags', [$g4['importable'], (bool) array_filter($g4['flags'], fn($x) => str_contains($x, 'implausibly'))], [false, true]);
$g5 = hyro_build_trades($TH . $TH, $OH, $DET, null, $opts)['trades'];
check('duplicate rows flagged', [$g5[0]['importable'], $g5[1]['importable']], [true, false]);
$OHlate = str_replace('16/12, 08:11:02', '17/12, 13:11:02', $OH);
$g6 = hyro_build_trades($TH, $OHlate, null, null, $opts)['trades'][0];
check('open after close, same day: not importable, year never shifted', [$g6['importable'], $g6['time_in_local']], [false, '2026-12-17 13:11:02']);
check('open after close: clear message', (bool) array_filter($g6['flags'], fn($x) => str_contains($x, 'after the close time')), true);

$mkOH = fn(string $stamp) => "Time Symbol Side Type Price Filled / Qty Avg fill Fee Status $stamp SOLUSDT Sell Market Market 41.5 / 41.5 \$55.610 \$0.92 Filled";
$mkTH = fn(string $close) => "Closed Symbol Direction Qty Entry Close ROE Realized P&L $close SOLUSDT Short 41.5 \$55.610 \$56.800 -22.15% -\$51.11";
$later = hyro_build_trades($mkTH('17 Dec, 12:30'), $mkOH('18/12, 09:00:00'), null, null, $opts)['trades'][0];
check('open date later than close date rolls back a year, then the 30-day flag catches it', [$later['time_in_local'], $later['importable']], ['2025-12-18 09:00:00', false]);
check('...with the long-position message', (bool) array_filter($later['flags'], fn($x) => str_contains($x, '30 days')), true);
$ny = hyro_build_trades($mkTH('02 Jan, 09:00'), $mkOH('30/12, 22:00:00'), null, null, ['now' => utc('2027-01-03 09:00:00')])['trades'][0];
check('New Year crossing rolls the open back one year and stays importable', [$ny['time_in_local'], $ny['time_out_local'], $ny['importable']], ['2026-12-30 22:00:00', '2027-01-02 09:00:00', true]);
$d30 = hyro_build_trades($mkTH('17 Dec, 12:30'), $mkOH('17/11, 12:30:00'), null, null, $opts)['trades'][0];
check('exactly 30 days is allowed', [$d30['time_in_local'], $d30['importable']], ['2026-11-17 12:30:00', true]);
$d31 = hyro_build_trades($mkTH('17 Dec, 12:30'), $mkOH('16/11, 12:29:59'), null, null, $opts)['trades'][0];
check('just over 30 days is flagged', [$d31['importable'], (bool) array_filter($d31['flags'], fn($x) => str_contains($x, '30 days'))], [false, true]);
$expl = str_replace('Opened 16 Dec 2026, 08:11', 'Opened 17 Dec 2026, 13:00', $DET);
$e1 = hyro_build_trades($TH, null, $expl, null, $opts)['trades'][0];
check('Details year is never shifted either', [$e1['time_in_local'], $e1['importable']], ['2026-12-17 13:00:00', false]);

// ---- year inference
$tz = new DateTimeZone('Africa/Kigali');
check('year: same year', hyro_infer_year(17, 12, 12, 30, 0, $tz, utc('2026-12-18 12:00:00')), 2026);
check('year: future date goes back one year', hyro_infer_year(30, 12, 10, 0, 0, $tz, utc('2027-01-03 09:00:00')), 2026);
check('year: January import of a December trade', hyro_infer_year(17, 12, 12, 30, 0, $tz, utc('2026-01-02 08:00:00')), 2025);
check('year: later today is still future', hyro_infer_year(18, 12, 23, 0, 0, $tz, utc('2026-12-18 12:00:00')), 2025);
check('year: 29 Feb skips non-leap years', hyro_infer_year(29, 2, 10, 0, 0, $tz, utc('2029-03-01 09:00:00')), 2028);
$jan = hyro_build_trades(
    "Closed Symbol Direction Qty Entry Close ROE Realized P&L 02 Jan, 09:00 BTCUSDT Long 0.1 \$100.000 \$110.000 10.00% \$1.00",
    "Time Symbol Side Type Price Filled / Qty Avg fill Fee Status 30/12, 22:00:00 BTCUSDT Buy Market Market 0.1 / 0.1 \$100.000 \$0.00 Filled",
    null, null, ['now' => utc('2027-01-03 09:00:00')])['trades'][0];
check('year boundary: open Dec 2026, close Jan 2027', [$jan['time_in_local'], $jan['time_out_local']], ['2026-12-30 22:00:00', '2027-01-02 09:00:00']);

// ---- timezone conversion across midnight (Kigali -> UTC)
$c1 = hyro_local_to_utc(2026, 12, 18, 1, 0, 0, $tz);
check('01:00 Kigali 18 Dec -> 23:00 UTC 17 Dec', $c1['utc'], '2026-12-17 23:00:00');
check('...and its Kigali date stays 18 Dec', $c1['kigali_date'], '2026-12-18');
$c2 = hyro_local_to_utc(2027, 1, 1, 0, 30, 0, $tz);
check('00:30 Kigali 1 Jan 2027 -> 22:30 UTC 31 Dec 2026', $c2['utc'], '2026-12-31 22:30:00');
$c3 = hyro_local_to_utc(2026, 12, 17, 23, 30, 0, $tz);
check('23:30 Kigali -> 21:30 UTC same day', $c3['utc'], '2026-12-17 21:30:00');
$cu = hyro_local_to_utc(2026, 12, 17, 23, 0, 0, new DateTimeZone('UTC'));
check('UTC source: stored as-is, Kigali date moves forward', [$cu['utc'], $cu['kigali_date']], ['2026-12-17 23:00:00', '2026-12-18']);
$cross = hyro_build_trades(
    "Closed Symbol Direction Qty Entry Close ROE Realized P&L 18 Dec, 01:30 ETHUSDT Long 1 \$100.000 \$101.000 10.00% \$1.00",
    "Time Symbol Side Type Price Filled / Qty Avg fill Fee Status 17/12, 23:30:00 ETHUSDT Buy Market Market 1 / 1 \$100.000 \$0.00 Filled",
    null, null, $opts)['trades'][0];
check('midnight trade: UTC times', [$cross['time_in_utc'], $cross['time_out_utc']], ['2026-12-17 21:30:00', '2026-12-17 23:30:00']);
check('midnight trade: trade_date is the Kigali open date, close_date the next', [$cross['trade_date'], $cross['close_date']], ['2026-12-17', '2026-12-18']);
$ov = hyro_build_trades($TH, $OH, $DET, null, ['now' => $NOW, 'source_tz' => 'UTC'])['trades'][0];
check('source tz override shifts by 2h', [$ov['time_in_utc'], $ov['time_out_utc'], $ov['source_tz']], ['2026-12-16 08:11:02', '2026-12-17 12:30:30', 'UTC']);
check('source tz override: new trade_date is the Kigali date', $ov['trade_date'], '2026-12-16');
throwsWith('unknown timezone', fn() => hyro_build_trades($TH, null, null, null, ['source_tz' => 'Mars/Olympus', 'now' => $NOW]), 'timezone');
throwsWith('invalid calendar date', fn() => hyro_local_to_utc(2026, 2, 30, 1, 0, 0, $tz), 'Invalid');
$ny = hyro_local_to_utc(2026, 3, 8, 2, 30, 0, new DateTimeZone('America/New_York'));
check('nonexistent DST time warns', (bool) $ny['warnings'], true);
check('Kigali never warns', hyro_local_to_utc(2026, 3, 8, 2, 30, 0, $tz)['warnings'], []);

// ---- exit reasons (the manual-close case is synthetic: no real sample yet)
$OHtp = str_replace(['TP · reduce    Market    0 / 41.5    —    —    Cancelled', 'SL · reduce    Market    41.5 / 41.5'], ['SL · reduce    Market    0 / 41.5    —    —    Cancelled', 'TP · reduce    Market    41.5 / 41.5'], $OH);
check('exit: filled TP -> Take Profit', hyro_build_trades($TH, $OHtp, null, null, $opts)['trades'][0]['exit_reason'], 'Take Profit');
$OHman = str_replace('16/12, 08:11:02    SOLUSDT    Buy    SL · reduce    Market    41.5 / 41.5    $56.800    $0.94    Filled', "17/12, 12:30:05    SOLUSDT    Buy    Market    Market    41.5 / 41.5    \$56.800    \$0.94    Filled", $OH);
$man = hyro_build_trades($TH, $OHman, null, null, $opts)['trades'][0];
check('exit: matching market close -> Manual Closing', [$man['exit_reason'], $man['fees']], ['Manual Closing', 1.86]);
check('exit: manual inference is warned', (bool) array_filter($man['warnings'], fn($x) => str_contains($x, 'manual close')), true);
$OHnone = str_replace('SOLUSDT    Buy    SL · reduce    Market    41.5 / 41.5    $56.800    $0.94    Filled', 'SOLUSDT    Buy    SL · reduce    Market    0 / 41.5    —    —    Waiting for trigger', $OH);
check('exit: nothing filled -> unknown', hyro_build_trades($TH, $OHnone, null, null, $opts)['trades'][0]['exit_reason'], null);

// ---- decimal-safe gross (string arithmetic, no floats)
if (!function_exists('hyro_dec_gross')) {
    check('hyro_dec_gross exists', false, true);
} else {
    [$e, $rd] = hyro_dec_gross('55.610', '56.800', '41.5', -1);
    check('gross: SOL short exact', $e, '-49.385');
    check('gross: SOL short rounds half away from zero', $rd, -49.39);
    check('gross: positive half rounds up', hyro_dec_gross('100', '100.01', '0.5', 1), ['0.005', 0.01]);
    check('gross: negative half rounds away from zero', hyro_dec_gross('100', '100.01', '0.5', -1), ['-0.005', -0.01]);
    check('gross: below half rounds down', hyro_dec_gross('100', '100.0099', '0.5', 1)[1], 0.0);
    check('gross: long profit', hyro_dec_gross('100', '110', '3', 1), ['30', 30.0]);
    check('gross: long loss', hyro_dec_gross('110', '100', '3', 1), ['-30', -30.0]);
    check('gross: short profit', hyro_dec_gross('110', '100', '3', -1), ['30', 30.0]);
    check('gross: zero move', hyro_dec_gross('55.61', '55.610', '41.5', 1), ['0', 0.0]);
    check('gross: sub-cent result', hyro_dec_gross('1', '1.001', '1', 1), ['0.001', 0.0]);
    check('gross: micro-cap price and huge size', hyro_dec_gross('0.0000037719', '0.0000041719', '25000000000', 1), ['10000', 10000.0]);
    check('gross: 12-decimal price, 8-decimal size', hyro_dec_gross('71968.123456789012', '71969.123456789012', '12345678901.12345678', 1)[0], '12345678901.12345678');
    check('gross: leading-dot quantity', hyro_dec_gross('10', '12', '.5', 1), ['1', 1.0]);
    if (function_exists('bcmul')) {
        $bc = bcmul(bcsub('71969.123456789012', '71968.123456789012', 12), '12345678901.12345678', 20);
        check('gross: agrees with bcmath', rtrim(rtrim($bc, '0'), '.'), hyro_dec_gross('71968.123456789012', '71969.123456789012', '12345678901.12345678', 1)[0]);
    }
}

// ---- money parsing
check('money plain', hyro_money('$3,232.63'), 3232.63);
check('money plus', hyro_money('+$0.14'), 0.14);
check('money dash', hyro_money('—'), null);
check('money unicode minus', hyro_parse_trade_history(str_replace('-$51.11', "\u{2212}\$51.11", $TH))[0]['pnl'], -51.11);

echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
