<?php
// Pure tests for includes/stats_math.php (no DB): php app/tests/stats_math_test.php
function getDB() { throw new RuntimeException('no DB in this test'); }
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/stats_math.php';
$pass = 0; $fail = 0;
function check(string $name, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
}

$tiers = [['lower_balance' => '9500', 'upper_balance' => null, 'risk_pct' => '1'], ['lower_balance' => '0', 'upper_balance' => '9250', 'risk_pct' => '0.25'],
          ['lower_balance' => '9250', 'upper_balance' => '9500', 'risk_pct' => '0.5']];
$closed = [['trade_date' => '2026-11-01', 'net_pnl' => '-600']];
$sized = [
    ['id' => 1, 'trade_date' => '2026-11-01', 'entry_price' => '100', 'stop_loss' => '99', 'lot_size' => '100'],
    ['id' => 2, 'trade_date' => '2026-11-05', 'entry_price' => '100', 'stop_loss' => '98', 'lot_size' => '27.5'],
    ['id' => 3, 'trade_date' => '2026-12-02', 'entry_price' => '50', 'stop_loss' => '51', 'lot_size' => '46'],
];
$rows = statsLadderSizing($sized, $closed, 10000, $tiers);
check('same-day closed trade is not in that day\'s start balance', $rows[0]['balance'], 10000.0);
check('tier at 10000 is 1%', $rows[0]['planned_risk_pct'], 1.0);
check('on-tier trade deviates 0%', $rows[0]['deviation_pct'], 0.0);
check('balance after the -600 day', $rows[1]['balance'], 9400.0);
check('tier at 9400 is 0.5%', $rows[1]['planned_risk_pct'], 0.5);
check('actual risk = |entry-stop| x size / balance', $rows[1]['actual_risk_pct'], 0.585);
check('deviation +17.02%', $rows[1]['deviation_pct'], 17.02);
check('short trade deviation -2.13%', $rows[2]['deviation_pct'], -2.13);
check('funding is not in the live balance', statsLadderSizing([$sized[1]], $closed, 10000, $tiers)[0]['balance'], 9400.0);

$noTier = statsLadderSizing([$sized[0]], [], 10000, []);
check('no ladder: planned null', $noTier[0]['planned_risk_pct'], null);
check('no ladder: deviation null', $noTier[0]['deviation_pct'], null);

$sum = statsLadderSummary(array_merge($rows, $noTier), 4);
check('adherence counts only trades with a tier (2 of 3)', $sum['ladder_adherence_rate'], 66.7);
check('one breach (>15% above)', $sum['tier_breach_count'], 1);
check('worst deviation', $sum['worst_deviation'], 17.02);
check('sized_n = trades with a tier', $sum['sized_n'], 3);
check('no_tier_n', $sum['no_tier_n'], 1);
check('no_sl_closed_n passes through', $sum['no_sl_closed_n'], 4);
check('months', array_column($sum['deviation_by_month'], 'month'), ['2026-11', '2026-12']);
check('Nov signed average', $sum['deviation_by_month'][0]['avg_deviation_pct'], 8.51);
check('Dec signed average', $sum['deviation_by_month'][1]['avg_deviation_pct'], -2.13);
check('Dec absolute average', $sum['deviation_by_month'][1]['avg_abs_deviation_pct'], 2.13);

$edge = statsLadderSummary([['trade_date' => '2026-11-01', 'deviation_pct' => 15.0], ['trade_date' => '2026-11-01', 'deviation_pct' => 15.01],
                            ['trade_date' => '2026-11-01', 'deviation_pct' => -15.0], ['trade_date' => '2026-11-01', 'deviation_pct' => -20.0]], 0);
check('exactly +15% is adherent, -15% too; -20% is not', $edge['ladder_adherence_rate'], 50.0);
check('only +15.01% is a breach (under-sizing never is)', $edge['tier_breach_count'], 1);
check('cancelling month: absolute average keeps the size', statsLadderSummary([['trade_date' => '2026-10-01', 'deviation_pct' => 40.0], ['trade_date' => '2026-10-02', 'deviation_pct' => -40.0]], 0)['deviation_by_month'][0]['avg_abs_deviation_pct'], 40.0);
$empty = statsLadderSummary([], 0);
check('empty: adherence null', $empty['ladder_adherence_rate'], null);
check('empty: breaches null', $empty['tier_breach_count'], null);

check('static drawdown at end', statsDrawdownAt([100, -300, 50], 10000, 'static'), 1.5);
check('trailing drawdown at end', statsDrawdownAt([100, -300, 50], 10000, 'trailing'), 2.5);
check('static drawdown floors at 0 in profit', statsDrawdownAt([100], 10000, 'static'), 0.0);
check('drawdown with zero start', statsDrawdownAt([-100], 0, 'static'), 0.0);

$cum = statsCurve([['net_pnl' => '-50', 'date' => '2026-12-01'], ['net_pnl' => '300', 'date' => '2026-12-02']], [200, -100], 10000);
check('curve cumulative is month-relative', array_column($cum, 'cumulative'), [-50.0, 250.0]);
check('curve drawdown is from the real (seeded) peak', array_column($cum, 'drawdown'), [1.5, 0.0]);
check('unseeded curve, all losses', array_column(statsCurve([['net_pnl' => '-100', 'date' => 'x'], ['net_pnl' => '-100', 'date' => 'x']], [], 10000), 'drawdown'), [1.0, 2.0]);

check('profit factor with no loss is null', statsProfitFactor(300, 0), null);
check('profit factor', statsProfitFactor(300, 100), 3.0);

$t = fn($r, $sl, $src, $res = 'Win') => ['r_multiple' => $r, 'stop_loss' => $sl, 'r_multiple_source' => $src, 'result' => $res];
check('tradeHasR: R with a stop', tradeHasR($t('2.0', '99', null)), true);
check('tradeHasR: imported R without stop', tradeHasR($t('-1', null, 'recorded')), true);
check('tradeHasR: typed 0 with no stop is no R', tradeHasR($t('0.00', null, null)), false);
check('tradeHasR: NULL is no R', tradeHasR($t(null, '99', 'recorded')), false);
check('avgR leaves NULL and no-stop zeros out, reports n', avgR([$t('3', '1', null), $t('-1', '1', null), $t(null, null, null), $t('0.00', null, null)]), [1.0, 2]);
check('avgR with no R is [null, 0]', avgR([$t(null, null, null)]), [null, 0]);
check('avgR absolute (avg loss size)', avgR([$t('-1', '1', null, 'Loss'), $t('-2', '1', null, 'Loss')], true), [1.5, 2]);

echo "stats_math_test: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
