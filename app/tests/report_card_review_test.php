<?php
// Pure rules of the Report Card internal review. No DB, no network.
// Run: php app/tests/report_card_review_test.php

require_once __DIR__ . '/../includes/report_card_review.php';

$pass = 0; $fail = 0;
function check(string $name, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
}
$keys = fn(array $list) => array_column($list, 'key');
$texts = fn(array $list) => implode(' | ', array_column($list, 'text'));

function blk(string $label, ?string $grade, bool $started = false, bool $ended = false, string $s = '09:00', string $e = '13:00'): array {
    return ['label' => $label, 'grade' => $grade, 'started' => $started, 'window_ended' => $ended, 'start_local' => $s, 'end_local' => $e];
}
function base(array $over = []): array {
    $blocks = $over['blocks'] ?? [blk('London', null), blk('NY open', null, false, false, '14:00', '17:00')];
    $mt = $over['mantras'] ?? ['total' => 0, 'checked' => 0, 'unchecked' => []];
    $in = [
        'card' => array_merge(['date' => '2026-12-22', 'locked' => false, 'finalized_at' => null, 'primary_goal' => null, 'learned' => null, 'changes_needed' => null,
            'easiest_money_trade' => null, 'overview' => null, 'wins' => null, 'morning_temperature' => null, 'sleep_quality' => null, 'overall_grade' => null], $over['card'] ?? []),
        'blocks' => $blocks,
        'trades' => array_merge(['timed_total' => 0, 'in_blocks' => 0, 'outside' => [], 'no_time' => []], $over['trades'] ?? []),
        'guard' => $over['guard'] ?? null,
        'mantras' => $mt,
        'snapshot' => $over['snapshot'] ?? null,
        'alignment_rule' => $over['alignment_rule'] ?? null,
        'recent' => $over['recent'] ?? [],
    ];
    $in['live_grade'] = rcComputeGrade([
        'block_grades' => array_column($blocks, 'grade'), 'mantras_total' => $mt['total'], 'mantras_checked' => $mt['checked'],
        'guard_exceeded' => (bool)($in['guard']['exceeded'] ?? false), 'unassigned_trades' => count($in['trades']['outside']), 'blocks_total' => count($blocks),
        'blocks_started' => count(array_filter($blocks, fn($b) => $b['started'])),
    ]);
    return $in;
}

// ── Empty draft: every empty field and ungraded block is named ──
$r = rcBuildReview(base());
$nf = $texts($r['not_filled']);
foreach (RC_REVIEW_FIELDS as $label) check("empty draft names \"$label\"", str_contains($nf, $label), true);
check('empty draft names each ungraded block with its window', [str_contains($nf, 'Grade for block "London" (09:00-13:00)'), str_contains($nf, 'Grade for block "NY open" (14:00-17:00)')], [true, true]);
check('empty draft has no comparison and says where the data comes from', [$r['compared'], $r['computed_from']], [null, 'Computed from your current data']);
check('empty draft: nothing is "went well"', $r['went_well'], []);
check('empty draft: next action is still chosen from the live breakdown', $r['next_action'] !== null, true);
check('empty draft: blocks not started are not flagged while their window is still ahead', in_array('blocks_not_started', $keys($r['needs_attention']), true), false);

// ── Same input, same output ──
check('five runs give the same output', array_unique(array_map(fn() => json_encode(rcBuildReview(base())), range(1, 5))) === [json_encode($r)], true);

// ── Went well / attention ──
$in = base(['blocks' => [blk('London', 'A', true, true), blk('NY open', 'B', true, true)], 'mantras' => ['total' => 3, 'checked' => 3, 'unchecked' => []],
    'trades' => ['timed_total' => 4, 'in_blocks' => 4], 'guard' => ['trades_day' => 4, 'trades_week' => 9, 'max_day' => 5, 'max_week' => 20, 'exceeded' => false],
    'card' => ['primary_goal' => 'x', 'learned' => 'x', 'changes_needed' => 'x', 'easiest_money_trade' => 'x', 'overview' => 'x', 'wins' => 'x', 'morning_temperature' => 'good', 'sleep_quality' => 7, 'overall_grade' => 'A']]);
$r = rcBuildReview($in);
check('good day: went-well keys', $keys($r['went_well']), ['blocks_graded', 'blocks_strong', 'mantras_ticked', 'timer_used', 'trades_inside', 'guard_ok']);
check('good day: numbers are stated', [str_contains($texts($r['went_well']), 'All 2 block(s) are graded, average 3.5 of 4'), str_contains($texts($r['went_well']), '3 of 3 mantra'), str_contains($texts($r['went_well']), '4 on the day (limit 5)')], [true, true, true]);
check('good day: nothing needs attention, nothing missing', [$r['needs_attention'], $r['not_filled']], [[], []]);

$in = base(['blocks' => [blk('London', 'D', false, true), blk('NY open', null, false, true)], 'trades' => ['timed_total' => 3, 'in_blocks' => 1,
    'outside' => [['pair' => 'BTCUSDT', 'direction' => 'Long', 'time_local' => '05:10'], ['pair' => 'ETHUSDT', 'direction' => 'Short', 'time_local' => '13:40']],
    'no_time' => [['pair' => 'SOLUSDT', 'direction' => 'Long']]], 'guard' => ['trades_day' => 7, 'trades_week' => 12, 'max_day' => 5, 'max_week' => 20, 'exceeded' => true]]);
$r = rcBuildReview($in);
check('attention: guard, outside trades, no-entry-time, ungraded, never started, in that order', $keys($r['needs_attention']), ['guard_exceeded', 'trades_outside', 'trades_no_time', 'blocks_ungraded', 'blocks_not_started']);
$a = $texts($r['needs_attention']);
check('attention: guard numbers', str_contains($a, '7 on the day (limit 5)') && str_contains($a, '12 this week (limit 20)'), true);
check('attention: outside trades named with their time', str_contains($a, '2 of 3 trade(s) with an entry time were taken outside every block: BTCUSDT Long at 05:10, ETHUSDT Short at 13:40'), true);
check('trades without time_in have their own line, named, not counted as outside', [str_contains($a, '1 trade(s) have no entry time, so they cannot be placed in a block: SOLUSDT Long'), $r['summary']['trades']['no_entry_time'], $r['summary']['trades']['outside']], [true, 1, 2]);
check('went well does not claim trades inside when one is outside', in_array('trades_inside', $keys($r['went_well']), true), false);

// ── Next action: largest point loss, ties in fixed order ──
$r = rcBuildReview(base(['blocks' => [blk('London', 'F', true, true), blk('NY open', 'A', true, true)], 'mantras' => ['total' => 4, 'checked' => 4, 'unchecked' => []]]));
check('next action: block grades lost the most, names the lowest block', [$r['next_action']['key'], str_contains($r['next_action']['text'], 'Review block "London", your lowest grade (F)')], ['loss_blocks', true]);
$r = rcBuildReview(base(['blocks' => [blk('London', 'A', true, true), blk('NY open', 'A', true, true)], 'mantras' => ['total' => 4, 'checked' => 0, 'unchecked' => ['a', 'b', 'c', 'd']]]));
check('next action: mantras', [$r['next_action']['key'], str_contains($r['next_action']['text'], 'Tick the remaining mantra(s): a, b, c, d')], ['loss_mantras', true]);
$r = rcBuildReview(base(['blocks' => [blk('London', 'A', true, true)], 'mantras' => ['total' => 2, 'checked' => 2, 'unchecked' => []], 'trades' => ['timed_total' => 2, 'in_blocks' => 0, 'outside' => [['pair' => 'A', 'direction' => 'L', 'time_local' => '01:00'], ['pair' => 'B', 'direction' => 'L', 'time_local' => '02:00']]]]));
check('next action: discipline when trades are outside', $r['next_action']['key'], 'loss_discipline');
$r = rcBuildReview(base(['blocks' => [blk('London', 'A', true, true)], 'mantras' => ['total' => 2, 'checked' => 2, 'unchecked' => []]]));
check('next action: no loss means nothing to fix', $r['next_action']['key'], 'none');
$r = rcBuildReview(base(['blocks' => [blk('London', 'A', true, true), blk('NY', 'A', false, true)], 'mantras' => ['total' => 2, 'checked' => 2, 'unchecked' => []]]));
check('next action: timer adherence when only some blocks were started', $r['next_action']['key'], 'loss_adherence');

// ── Locked cards: snapshot first ──
$snap = rcComputeGrade(['block_grades' => ['A', 'B'], 'mantras_total' => 2, 'mantras_checked' => 1, 'guard_exceeded' => false, 'unassigned_trades' => 0, 'blocks_total' => 2, 'blocks_started' => 2]);
$snap['alignment'] = ['score' => 100, 'trades' => 3, 'trades_in_blocks' => 3, 'guard_exceeded' => false];
$locked = ['card' => ['locked' => true, 'finalized_at' => '2026-12-22 09:20:00', 'overall_grade' => 'D'], 'blocks' => [blk('London', 'A', true, true), blk('NY open', 'B', true, true)],
    'mantras' => ['total' => 2, 'checked' => 1, 'unchecked' => ['m2']], 'snapshot' => $snap, 'alignment_rule' => 100];
$r = rcBuildReview(base($locked + ['trades' => ['timed_total' => 3, 'in_blocks' => 3]]));
check('locked, live data agrees: uses the snapshot, no difference note', [$r['summary']['grade_source'], $r['summary']['score'], $r['summary']['manual_grade'], count($r['notes'])], ['snapshot', $snap['score'], 'D', 1]);
$r = rcBuildReview(base($locked + ['trades' => ['timed_total' => 4, 'in_blocks' => 3, 'outside' => [['pair' => 'X', 'direction' => 'L', 'time_local' => '03:00']]],
    'guard' => ['trades_day' => 4, 'trades_week' => 4, 'max_day' => 3, 'max_week' => null, 'exceeded' => true]]));
$n = implode(' ', $r['notes']);
check('locked, live data differs: score still the snapshot, note names every difference', [$r['summary']['score'], str_contains($n, 'the snapshot counted 3 trade(s), live data shows 4'), str_contains($n, 'the snapshot said the trade-count guard was not exceeded, live data for this date says exceeded'), str_contains($n, 'The grade above is the snapshot.')], [$snap['score'], true, true, true]);
$r = rcBuildReview(base(['card' => ['locked' => true], 'blocks' => [blk('London', 'A', true, true)]]));
check('old locked card with no snapshot: says there is no breakdown to rank', [$r['summary']['grade_source'], $r['summary']['score'], $r['next_action'], str_contains(implode(' ', $r['notes']), 'no breakdown to rank')], ['none', null, null, true]);

// ── Compared with recent days ──
function rec(string $d, ?int $score, ?array $snap, ?string $changes = null): array { return ['date' => $d, 'score' => $score, 'issues_known' => is_array($snap), 'issues' => is_array($snap) ? rcReviewSnapshotIssues($snap) : [], 'changes_needed' => $changes]; }
$sn = fn(bool $guard, int $total, int $inBlocks) => ['alignment' => ['guard_exceeded' => $guard, 'trades' => $total, 'trades_in_blocks' => $inBlocks], 'components' => ['adherence' => ['applies' => true], 'mantras' => ['applies' => true, 'fraction' => 1]]];
$cur = ['blocks' => [blk('London', 'A', true, true)], 'mantras' => ['total' => 1, 'checked' => 1, 'unchecked' => []], 'trades' => ['timed_total' => 2, 'in_blocks' => 0, 'outside' => [['pair' => 'A', 'direction' => 'L', 'time_local' => '01:00']]],
    'card' => ['changes_needed' => 'Wait for the 15m close.']];
$r = rcBuildReview(base($cur + ['recent' => [rec('2026-12-21', 60, $sn(true, 3, 1), 'wait for the 15M close'), rec('2026-12-20', 66, $sn(true, 2, 2), 'Something else'), rec('2026-12-19', null, null, null)]]));
$c = $r['compared'];
$ct = $texts($c['findings']);
check('compared: lists the earlier dates used', $c['dates'], ['2026-12-21', '2026-12-20', '2026-12-19']);
check('compared: trend against the average of earlier scores', str_contains($ct, 'against an average of 63 over the last 2 finalized day(s) with a score'), true);
check('compared: repeated guard issue counts only cards with a stored breakdown', str_contains($ct, 'Trade-count guard exceeded on 2 of the last 2 finalized day(s) with a stored breakdown'), true);
check('compared: an issue seen once is not called repeated', str_contains($ct, 'Trades taken outside every block on'), false);
check('compared: cards with no breakdown are counted out, said plainly', str_contains($ct, '1 of the 3 earlier card(s) have no stored breakdown'), true);
check('compared: same "Changes I need to make" text found despite case and punctuation', str_contains($ct, 'appears on 2 days: 2026-12-21, 2026-12-22'), true);
$r = rcBuildReview(base($cur + ['recent' => [rec('2026-12-21', 100, null)]]));
check('compared: a drop is called down', str_contains($texts($r['compared']['findings']), ': down.'), true);
$r = rcBuildReview(base(['recent' => [rec('2026-12-21', null, null)]]));
check('compared: earlier cards with no score give a plain note, no error', str_contains($texts($r['compared']['findings']), 'No score trend'), true);

// ── Cards from before the timer existed: "never started" is not a finding ──
$ended = ['blocks' => [blk('London', 'A', false, true)]];
check('timer existed: an ended block never started is flagged', in_array('blocks_not_started', $keys(rcBuildReview(base($ended + ['card' => ['timer_existed' => true]]))['needs_attention']), true), true);
check('card from before the timer (or complete with no finalized_at): not flagged', in_array('blocks_not_started', $keys(rcBuildReview(base($ended + ['card' => ['timer_existed' => false]]))['needs_attention']), true), false);
check('RC_TIMER_START_DATE is the day the timer shipped', RC_TIMER_START_DATE, '2026-12-22');

// ── Mantra list is today's: said only on cards that are not today ──
$mant = ['mantras' => ['total' => 2, 'checked' => 1, 'unchecked' => ['b']]];
$line = fn($r) => count(array_filter($r['notes'], fn($n) => str_contains($n, "The mantra list is today's list")));
check('past card with mantras: one line saying the list is today\'s', $line(rcBuildReview(base($mant + ['card' => ['is_today' => false, 'date' => '2026-12-20']]))), 1);
check('today\'s card: no such line', $line(rcBuildReview(base($mant + ['card' => ['is_today' => true]]))), 0);
check('past card with no mantras: no such line', $line(rcBuildReview(base(['card' => ['is_today' => false]]))), 0);

// ── The review reads $in only: no network, no storage ──
$src = file_get_contents(__DIR__ . '/../includes/report_card_review.php') . file_get_contents(__DIR__ . '/../includes/controllers/ReportCardReviewController.php');
$bad = [];
foreach (['curl', 'file_get_contents(\'http', 'fsockopen', 'stream_socket_client', 'anthropic', 'callAnthropic', 'INSERT', 'UPDATE', 'DELETE', 'ReportCardAiController'] as $needle) if (stripos($src, $needle) !== false) $bad[] = $needle;
check('review code has no network call, no write statement, no link to the AI controller', $bad, []);

echo "report_card_review_test.php: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
