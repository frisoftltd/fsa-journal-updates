<?php
// Pure grade / alignment / finalize-checklist rules (no DB). Run: php app/tests/report_card_grade_test.php
require_once __DIR__ . '/../includes/report_card_grade.php';

$pass = 0; $fail = 0;
function check(string $name, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
}

check('weights sum to 100', RC_WEIGHT_BLOCKS + RC_WEIGHT_MANTRAS + RC_WEIGHT_DISCIPLINE + RC_WEIGHT_ADHERENCE, 100);
check('band cut-offs', RC_BANDS, ['A' => 90, 'B' => 75, 'C' => 60, 'D' => 45]);
foreach ([[100, 'A'], [90, 'A'], [89, 'B'], [75, 'B'], [74, 'C'], [60, 'C'], [59, 'D'], [45, 'D'], [44, 'F'], [0, 'F']] as [$score, $grade]) check("score $score is $grade", rcGradeForScore($score), $grade);

$perfect = ['block_grades' => ['A', 'A', 'A', 'A'], 'mantras_total' => 3, 'mantras_checked' => 3, 'guard_exceeded' => false, 'unassigned_trades' => 0, 'blocks_total' => 4, 'blocks_started' => 4];
$g = rcComputeGrade($perfect);
check('perfect card is 100 / A', [$g['score'], $g['grade']], [100, 'A']);
check('perfect: points per component', array_map(fn($c) => $c['points'], $g['components']), ['blocks' => 50.0, 'mantras' => 20.0, 'discipline' => 20.0, 'adherence' => 10.0]);
check('breakdown carries formula version, weights, bands and penalties', [$g['formula_version'], $g['weights'], $g['bands'], array_keys($g['penalties'])],
    [RC_FORMULA_VERSION, ['blocks' => 50, 'mantras' => 20, 'discipline' => 20, 'adherence' => 10], RC_BANDS, ['guard', 'unassigned_trade', 'alignment_guard_points']]);

$mid = rcComputeGrade(['block_grades' => ['A', 'C'], 'mantras_total' => 4, 'mantras_checked' => 2, 'guard_exceeded' => false, 'unassigned_trades' => 0, 'blocks_total' => 2, 'blocks_started' => 1]);
check('mixed card: blocks 3 of 4 = 37.5, mantras half = 10, discipline 20, adherence half = 5', array_map(fn($c) => $c['points'], $mid['components']), ['blocks' => 37.5, 'mantras' => 10.0, 'discipline' => 20.0, 'adherence' => 5.0]);
check('mixed card total rounds to 73 / C', [$mid['score'], $mid['grade']], [73, 'C']);

$guard = rcComputeGrade(array_merge($perfect, ['guard_exceeded' => true]));
check('guard exceeded halves discipline', $guard['components']['discipline']['points'], 10.0);
$two = rcComputeGrade(array_merge($perfect, ['unassigned_trades' => 2]));
check('two trades outside every block take half of discipline', $two['components']['discipline']['points'], 10.0);
$many = rcComputeGrade(array_merge($perfect, ['guard_exceeded' => true, 'unassigned_trades' => 9]));
check('discipline never goes below zero', $many['components']['discipline']['points'], 0.0);

$noMantras = rcComputeGrade(array_merge($perfect, ['mantras_total' => 0, 'mantras_checked' => 0]));
check('no mantras: weight moves to block grades', [$noMantras['components']['mantras']['applies'], $noMantras['components']['blocks']['effective_weight'], $noMantras['score']], [false, 70, 100]);
$noTimer = rcComputeGrade(array_merge($perfect, ['blocks_started' => 0]));
check('timer unused: weight moves to block grades', [$noTimer['components']['adherence']['applies'], $noTimer['components']['blocks']['effective_weight'], $noTimer['score']], [false, 60, 100]);
$both = rcComputeGrade(array_merge($perfect, ['mantras_total' => 0, 'blocks_started' => 0]));
check('neither: block grades carry 80', [$both['components']['blocks']['effective_weight'], $both['score']], [80, 100]);
$none = rcComputeGrade(['block_grades' => [], 'mantras_total' => 2, 'mantras_checked' => 2, 'guard_exceeded' => false, 'unassigned_trades' => 0, 'blocks_total' => 0, 'blocks_started' => 0]);
check('no blocks at all: block and timer weight move to discipline', [$none['components']['blocks']['applies'], $none['components']['discipline']['effective_weight'], $none['components']['mantras']['effective_weight'], $none['score']], [false, 80, 20, 100]);
check('effective weights always add to 100', array_sum(array_map(fn($c) => $c['effective_weight'], $none['components'])), 100);
check('effective weights add to 100 (mixed)', array_sum(array_map(fn($c) => $c['effective_weight'], $both['components'])), 100);
$f = rcComputeGrade(['block_grades' => ['F', 'F'], 'mantras_total' => 2, 'mantras_checked' => 0, 'guard_exceeded' => true, 'unassigned_trades' => 4, 'blocks_total' => 2, 'blocks_started' => 2]);
check('worst card is 10 / F (only the timer adherence points)', [$f['score'], $f['grade']], [10, 'F']);
check('ungraded blocks are ignored by the formula', rcComputeGrade(['block_grades' => ['A', null], 'blocks_total' => 2])['components']['blocks']['fraction'], 1.0);
check('P&L is not an input: same inputs always give the same score', rcComputeGrade($perfect), rcComputeGrade($perfect));

check('alignment: all trades in blocks', rcAlignmentRule(4, 4, false), 100);
check('alignment: 3 of 4 in blocks', rcAlignmentRule(4, 3, false), 75);
check('alignment: guard exceeded takes 20', rcAlignmentRule(4, 3, true), 55);
check('alignment never below 0', rcAlignmentRule(5, 0, true), 0);
check('alignment is null on a no-trade day', rcAlignmentRule(0, 0, false), null);

$blocks = [['label' => 'Prep', 'grade' => 'A', 'start_local' => '08:00', 'end_local' => '09:00'], ['label' => 'London', 'grade' => null, 'start_local' => '09:00', 'end_local' => '13:00'], ['label' => 'Review', 'grade' => null, 'start_local' => '21:00', 'end_local' => '21:30']];
check('missing: goal and the named ungraded blocks', rcMissingForFinalize('  ', $blocks), ['Primary goal', 'Grade for block "London" (09:00-13:00)', 'Grade for block "Review" (21:00-21:30)']);
check('missing: nothing when goal set and all graded', rcMissingForFinalize('Only A+ setups', [$blocks[0]]), []);
check('missing: zero-block card needs only the goal', rcMissingForFinalize('x', []), []);
check('manual overall grade is not required to finalize', rcMissingForFinalize('x', [$blocks[0]]), []);

// ── History row status (rcHistoryStatus) ──
$b4 = fn(int $graded, bool $started = false) => array_map(fn($i) => ['label' => "B$i", 'grade' => $i < $graded ? 'A' : null, 'comments' => null, 'started' => $started && $i === 0], range(0, 3));
$hs = fn(array $card, array $blocks, int $trades = 0, int $m = 0, int $t = 0) => rcHistoryStatus($card + ['status' => 'draft', 'primary_goal' => null], $blocks, $trades, $m, $t);
$r = $hs(['primary_goal' => 'Only A+ setups'], $b4(1));
check('history: goal and 1 of 4 blocks graded says "3 blocks ungraded"', [$r['label'], $r['hint']], ['draft', '3 blocks ungraded']);
$r = $hs(['primary_goal' => 'x'], $b4(3));
check('history: one block left says "1 block ungraded" (singular)', $r['hint'], '1 block ungraded');
$r = $hs([], $b4(4));
check('history: no goal says "no goal"', [$r['label'], $r['hint']], ['draft', 'no goal']);
$r = $hs(['sleep_quality' => 7], $b4(0));
check('history: both missing are listed together', $r['hint'], 'no goal, 4 blocks ungraded');
$r = $hs(['primary_goal' => 'x'], $b4(4));
check('history: nothing missing says "ready to finalize"', [$r['label'], $r['hint'], $r['missing']], ['draft', 'ready to finalize', []]);
$r = $hs([], $b4(0));
check('history: empty day (default blocks, nothing traded or filled) shows "empty", no hint', [$r['label'], $r['hint']], ['empty', null]);
check('history: the empty label still carries the Finalize missing list', count($r['missing']), 5);
foreach ([['a trade that day', [[], $b4(0), 1]], ['a ticked mantra', [[], $b4(0), 0, 1]], ['a ticker', [[], $b4(0), 0, 0, 1]], ['a filled header field', [['wins' => 'x'], $b4(0)]],
          ['a typed P&L of 0', [['pnl' => '0.00'], $b4(0)]], ['a started block', [[], $b4(0, true)]], ['a block comment', [[], [['label' => 'L', 'grade' => null, 'comments' => 'note', 'started' => false]]]]] as [$what, $args]) {
    check("history: not empty when there is $what", $hs(...$args)['label'], 'draft');
}
$r = rcHistoryStatus(['status' => 'complete', 'primary_goal' => null], $b4(0), 0, 0, 0);
check('history: a finalized card is "final" with no hint, whatever it holds', [$r['label'], $r['hint'], $r['missing']], ['final', null, []]);

echo "report_card_grade_test.php: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
