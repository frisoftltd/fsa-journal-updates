<?php
// get_report_card_history over real HTTP against a throwaway DB: status labels, Missing hints, query count, nothing rewritten.
// Run: php app/tests/report_card_history_test.php   (HYRO_TEST_MARIADB_BIN / RC_TEST_MYSQL_DIR as in report_card_controller_test.php)

require __DIR__ . '/rc_test_harness.php';
$db->exec(file_get_contents(__DIR__ . '/../migrations/2026_12_22_0001_report_card_sessions_and_finalize.sql'));

function mk(string $date, array $f, array $grades, string $status = 'draft'): int {
    global $db;
    $cols = array_merge(['user_id' => 1, 'challenge_id' => 7, 'card_date' => $date, 'status' => $status], $f);
    $db->prepare('INSERT INTO report_cards (' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($cols));
    $id = (int)$db->lastInsertId();
    foreach (['Prep' => ['06:00', '07:00'], 'London' => ['07:00', '11:00'], 'NY open' => ['12:00', '15:00'], 'Review' => ['19:00', '19:30']] as $label => $w) {
        $g = array_shift($grades);
        $db->prepare("INSERT INTO report_card_blocks (card_id, sort_order, label, start_utc, end_utc, market_session, grade) VALUES (?, 0, ?, ?, ?, 'none', ?)")->execute([$id, $label, $w[0] . ':00', $w[1] . ':00', $g]);
    }
    return $id;
}
$n = null;
mk('2026-12-10', ['primary_goal' => 'Only A+ setups'], ['A', null, null, null]);             // goal, 1 of 4 graded
mk('2026-12-11', [], ['A', 'B', 'A', 'C']);                                                    // no goal, all graded
mk('2026-12-12', [], [$n, $n, $n, $n]);                                                         // empty day, default blocks, no trades
mk('2026-12-13', ['primary_goal' => 'x', 'overall_grade' => 'B'], ['A', 'A', 'A', 'A'], 'complete'); // finalized, manual grade
mk('2026-12-14', ['primary_goal' => 'x'], ['A', 'A', 'A', 'A']);                               // ready
$traded = mk('2026-12-15', [], [$n, $n, $n, $n]);                                              // nothing filled but a trade that day
$db->exec("INSERT INTO trades (user_id, challenge_id, trade_date, time_in, pair, direction, net_pnl, result) VALUES (1, 7, '2026-12-15', '2026-12-15 08:00:00', 'BTCUSDT', 'Long', 5, 'Win')");
$mantra = mk('2026-12-16', [], [$n, $n, $n, $n]);                                               // only a mantra ticked
$db->exec("INSERT INTO report_card_mantras (id, user_id, text) VALUES (1, 1, 'Wait')");
$db->exec("INSERT INTO report_card_mantra_checks (card_id, mantra_id) VALUES ($mantra, 1)");
mk('2026-12-17', [], [$n, $n, $n, $n]);
$db->exec("UPDATE report_cards SET learned='something' WHERE card_date='2026-12-17'");           // only a text field
$sig = sigReport();

$h = call('get_report_card_history&limit=60');
$by = array_column($h['cards'], null, 'card_date');
$row = fn($d) => [$by[$d]['status_label'], $by[$d]['missing_hint']];
check('goal + 1 of 4 blocks graded: draft, "3 blocks ungraded"', $row('2026-12-10'), ['draft', '3 blocks ungraded']);
check('no goal: draft, "no goal"', $row('2026-12-11'), ['draft', 'no goal']);
check('empty day with default blocks: "empty", no hint', $row('2026-12-12'), ['empty', null]);
check('finalized card: "final", no hint, never "draft"', [$row('2026-12-13'), $by['2026-12-13']['missing']], [['final', null], []]);
check('nothing missing: "ready to finalize"', $row('2026-12-14'), ['draft', 'ready to finalize']);
check('a trade on the day makes it a draft, not empty', $row('2026-12-15'), ['draft', 'no goal, 4 blocks ungraded']);
check('a ticked mantra makes it a draft, not empty', $row('2026-12-16')[0], 'draft');
check('one filled text field makes it a draft, not empty', $row('2026-12-17')[0], 'draft');
check('the hint comes with the exact Finalize list', $by['2026-12-10']['missing'], ['Grade for block "London" (09:00-13:00)', 'Grade for block "NY open" (14:00-17:00)', 'Grade for block "Review" (21:00-21:30)']);
check('effective grade label unchanged (manual on the finalized card)', [$by['2026-12-13']['effective_grade'], $by['2026-12-13']['effective_grade_source']], ['B', 'manual']);
check('stored status is untouched: the empty day is still "draft" in the database', [q("SELECT status FROM report_cards WHERE card_date='2026-12-12'")[0]['status'], sigReport()], ['draft', $sig]);
check('free-text card contents are not leaked into the history payload', array_key_exists('learned', $by['2026-12-17']) || array_key_exists('primary_goal', $by['2026-12-17']), false);
check('streak unchanged by the new fields', $h['streak'], 0);

// ── Cost: the number of server queries does not grow with the number of rows ──
function questions(): int { global $db; return (int)$db->query("SHOW GLOBAL STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1]; }
$measure = function (int $limit) { $a = questions(); $r = call("get_report_card_history&limit=$limit"); $b = questions(); return [$b - $a - 1, count($r['cards'])]; }; // -1: the second SHOW itself
$small = $measure(3);
for ($i = 1; $i <= 40; $i++) mk(date('Y-m-d', strtotime("2026-10-01 +$i days")), $i % 2 ? ['primary_goal' => 'g'] : [], [$i % 3 ? 'A' : null, null, null, null]);
$big = $measure(60);
check('history reads 3 rows and 48 rows with the same number of queries', [$small[1], $big[1], $small[0] === $big[0]], [3, 48, true]);
fwrite(STDOUT, "queries per history call: {$small[0]} for {$small[1]} rows, {$big[0]} for {$big[1]} rows\n");

echo "report_card_history_test.php: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
