<?php
// get_stats over real HTTP on a throwaway MariaDB (or MySQL via RC_TEST_MYSQL_DIR): php app/tests/stats_controller_test.php
require __DIR__ . '/rc_test_harness.php';

$db->exec('SET FOREIGN_KEY_CHECKS=0');
$db->exec('DROP TABLE trades');
$db->exec('DROP TABLE challenges');
$db->exec('SET FOREIGN_KEY_CHECKS=1');
$db->exec("CREATE TABLE challenges (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, name VARCHAR(100), starting_balance DECIMAL(14,2) NOT NULL DEFAULT 0,
  max_drawdown_pct DECIMAL(8,3), daily_loss_limit DECIMAL(14,2), funding_adjustment DECIMAL(12,4) NOT NULL DEFAULT 0, max_loss_amt DECIMAL(14,2) NULL,
  profit_target_amt DECIMAL(14,2) NULL, drawdown_type VARCHAR(10) NOT NULL DEFAULT 'static', is_active TINYINT DEFAULT 1) $ENG");
$db->exec("CREATE TABLE trades (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, challenge_id INT NULL, trade_date DATE NOT NULL, session VARCHAR(20) NULL,
  time_in DATETIME NULL, time_out DATETIME NULL, pair VARCHAR(30), direction VARCHAR(10), entry_price DECIMAL(20,12) NULL, stop_loss DECIMAL(20,12) NULL,
  take_profit DECIMAL(20,12) NULL, exit_price DECIMAL(20,12) NULL, lot_size DECIMAL(24,8) NULL, fees DECIMAL(12,4) NULL, funding DECIMAL(12,4) NULL,
  pnl DECIMAL(14,4) NULL DEFAULT 0, net_pnl DECIMAL(14,4) NULL, r_multiple DECIMAL(10,4) NULL, result VARCHAR(20) NULL, fib_level VARCHAR(20) NULL,
  strategy_id INT NULL, source VARCHAR(20) NOT NULL DEFAULT 'manual', r_multiple_source VARCHAR(20) NULL, exit_reason VARCHAR(40) NULL,
  external_source VARCHAR(20) NULL) $ENG");
$db->exec("CREATE TABLE risk_ladder_tiers (id INT AUTO_INCREMENT PRIMARY KEY, challenge_id INT, lower_balance DECIMAL(14,2), upper_balance DECIMAL(14,2) NULL, risk_pct DECIMAL(8,3), active TINYINT DEFAULT 1) $ENG");
$db->exec("CREATE TABLE strategies (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, name VARCHAR(100)) $ENG");
$db->exec("CREATE TABLE strategy_variables (id INT AUTO_INCREMENT PRIMARY KEY, strategy_id INT, label VARCHAR(100)) $ENG");
$db->exec("CREATE TABLE trade_variables (id INT AUTO_INCREMENT PRIMARY KEY, trade_id INT, variable_id INT, value VARCHAR(100)) $ENG");

$db->exec("INSERT INTO challenges (id, user_id, name, starting_balance, funding_adjustment, drawdown_type) VALUES (7, 1, 'Bitfunded', 10000, 5, 'static'), (8, 2, 'Trailing', 10000, 0, 'trailing')");
$db->exec("INSERT INTO risk_ladder_tiers (challenge_id, lower_balance, upper_balance, risk_pct, active) VALUES (7,0,9250,0.25,1),(7,9250,9500,0.5,1),(7,9500,NULL,1,1),(7,0,NULL,3,0)");
$ins = $db->prepare("INSERT INTO trades (user_id, challenge_id, trade_date, time_in, time_out, pair, direction, entry_price, stop_loss, lot_size, fees, funding, pnl, net_pnl,
  r_multiple, result, source, r_multiple_source, exit_reason, external_source) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
// T1 Bitfunded zero era: net = pnl - fees, funding lives in challenges.funding_adjustment.
$ins->execute([1, 7, '2026-11-02', '2026-11-02 10:00:00', '2026-11-03 10:00:00', 'SOLUSDT', 'Long', 100, 99, 100, 10, null, 300, 290, 3, 'Win', 'import', 'recorded', 'Take Profit', null]);
// T2 Hyro: net already includes a 3.00 funding cost, no stop.
$ins->execute([1, 7, '2026-11-10', '2026-11-10 08:00:00', '2026-11-12 08:00:00', 'LINKUSDT', 'Long', 20, null, 50, 5, 3, -200, -208, null, 'Loss', 'import', null, 'Manual Closing', 'hyro']);
// T3 Excel-style: R typed as 0 with no stop, fee-negative Win, opened Nov closed Dec.
$ins->execute([1, 7, '2026-11-20', '2026-11-20 08:00:00', '2026-12-01 08:00:00', 'XRPUSDT', 'Long', null, null, null, 60, null, 50, -10, 0, 'Win', 'manual', null, null, null]);
// T4 Dec short stop-out.
$ins->execute([1, 7, '2026-12-05', '2026-12-05 08:00:00', '2026-12-05 12:00:00', 'ADAUSDT', 'Short', 50, 51, 46, 2, null, -100, -102, -1, 'Loss', 'import', 'recorded', 'Stop Loss', null]);
// T5 open, T6 backtest (never counted).
$ins->execute([1, 7, '2026-12-10', null, null, 'BTCUSDT', 'Long', null, null, null, null, null, 0, null, null, 'Open', 'manual', null, null, null]);
$ins->execute([1, null, '2026-11-15', null, '2026-11-15 10:00:00', 'BTCUSDT', 'Long', null, null, null, 0, null, 999, 999, 9, 'Win', 'backtest', null, null, null]);
// Trailing challenge, user 2.
$ins->execute([2, 8, '2026-11-05', null, '2026-11-05 10:00:00', 'BTCUSDT', 'Long', null, null, null, 0, null, 500, 500, null, 'Win', 'import', null, null, null]);
$ins->execute([2, 8, '2026-12-03', null, '2026-12-03 10:00:00', 'BTCUSDT', 'Long', null, null, null, 0, null, -300, -300, null, 'Loss', 'import', null, null, null]);

$f = fn($v) => $v === null ? null : round((float) $v, 2);
// JSON drops a zero fraction (3.0 arrives as 3), so numbers are compared by value, not by int/float type.
function nv($v) { if (is_array($v)) return array_map('nv', $v); return (is_int($v) || is_float($v)) ? (float) $v : $v; }
function checkv(string $name, $actual, $expected): void { check($name, nv($actual), nv($expected)); }
$s = call('get_stats');
checkv('all: closed trades', [(int) $s['closed_trades'], (int) $s['wins'], (int) $s['losses']], [4, 2, 2]);
checkv('all: net / gross / fees', [$f($s['net_pnl']), $f($s['gross_pnl']), $f($s['total_fees'])], [-30.0, 50.0, 77.0]);
checkv('A: funding inside net (Hyro)', $s['funding_in_net'], 3.0);
checkv('A: funding total = inside net + account total', $s['funding_total'], 8.0);
checkv('A: net before funding', $s['net_before_funding'], -27.0);
checkv('A: net after funding', $s['net_pnl_after_funding'], -35.0);
checkv('A: gross - fees - funding = net after funding', round(50 - 77 - $s['funding_total'], 2), $s['net_pnl_after_funding']);
checkv('B: avg R skips the typed 0 with no stop', [$s['avg_r'], $s['r_count']], [1.0, 2]);
checkv('E: avg win/loss by net sign', [$s['avg_win'], $s['avg_loss']], [290.0, -106.67]);
checkv('E: profit factor by net sign', $s['profit_factor'], 0.91);
checkv('E: streak in close order', $s['streak'], ['current' => 1, 'type' => 'Loss', 'max_win' => 1, 'max_loss' => 1]);
checkv('E: curve is closed trades only', count($s['cumulative']), 4);
checkv('now drawdown (static, includes account funding)', $s['current_drawdown_pct'], 0.35);
checkv('no month: month-end drawdown null', $s['month_end_drawdown_pct'], null);
$si = $s['size_integrity'];
checkv('C: ladder sized trades and adherence', [$si['sized_n'], $si['ladder_adherence_rate'], $si['tier_breach_count']], [2, 50.0, 0]);
checkv('C: worst deviation (live balance 10072, tier 1%)', $si['worst_deviation'], 54.33);
checkv('C: closed with no SL counted', $si['no_sl_closed_n'], 2);
checkv('C: no-tier count', $si['no_tier_n'], 0);
checkv('C: breach threshold reported', $si['breach_threshold_pct'], 15.0);
checkv('$/R winners, losers', [$si['dollars_per_R_winners'], $si['dollars_per_R_losers']], [96.67, 102.0]);
$mr = array_column($s['by_exit_reason'], null, 'exit_reason');
checkv('B: exit-reason R blank when no trade has a valid R', [$mr['Manual Closing']['avg_r'], (int) $mr['Manual Closing']['r_n']], [null, 0]);
checkv('backtest trade never counted', (int) $s['total_trades'], 5);

$n = call('get_stats&month=11&year=2026');
checkv('D: Nov by close date (T3 closes in Dec)', [(int) $n['total_trades'], $f($n['net_pnl'])], [2, 82.0]);
checkv('A: Nov funding leaves out the undated account total', [$n['funding_total'], $n['funding_account_excluded'], $n['net_pnl_after_funding']], [3.0, true, 82.0]);
checkv('D: Nov streak follows the month', $n['streak'], ['current' => 1, 'type' => 'Loss', 'max_win' => 1, 'max_loss' => 1]);
checkv('D: Nov month-end drawdown (in profit)', $n['month_end_drawdown_pct'], 0.0);
checkv('D: "now" ignores the month', $n['current_drawdown_pct'], 0.35);

$d = call('get_stats&month=12&year=2026');
checkv('D: Dec trades', [(int) $d['total_trades'], (int) $d['closed_trades'], $f($d['net_pnl'])], [3, 2, -112.0]);
checkv('D: Dec streak', $d['streak'], ['current' => 1, 'type' => 'Loss', 'max_win' => 1, 'max_loss' => 1]);
checkv('D: Dec curve starts from real equity', array_column($d['cumulative'], 'drawdown'), [2.18, 3.2]);
checkv('D: Dec max drawdown', $d['max_drawdown_pct'], 3.2);
checkv('D: Dec month-end drawdown (static)', $d['month_end_drawdown_pct'], 0.3);
checkv('C: Dec ladder only Dec-closed sized trades', [$d['size_integrity']['sized_n'], $d['size_integrity']['ladder_adherence_rate']], [1, 0.0]);

$x = call('get_stats&strategy_filter=none');
checkv('A: strategy filter also leaves out the account total', [$x['funding_total'], $x['funding_account_excluded']], [3.0, true]);

$t = call('get_stats', null, 2);
checkv('trailing now', $t['current_drawdown_pct'], 3.0);
checkv('trailing Nov month-end', call('get_stats&month=11&year=2026', null, 2)['month_end_drawdown_pct'], 0.0);
checkv('trailing Dec month-end', call('get_stats&month=12&year=2026', null, 2)['month_end_drawdown_pct'], 3.0);
checkv('no losses: profit factor null + infinite flag', [call('get_stats&month=11&year=2026', null, 2)['profit_factor'], call('get_stats&month=11&year=2026', null, 2)['profit_factor_infinite']], [null, true]);

echo "stats_controller_test.php: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
