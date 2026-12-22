<?php
// Report Card grade, alignment and finalize rules (v3.42.0). Pure, no DB.
// Tune the grade by editing the constants block below only.

// ── Constants block: weights, bands and penalties live here and nowhere else ──
const RC_FORMULA_VERSION = 1;
const RC_WEIGHT_BLOCKS = 50;      // average of the block grades (A=4 .. F=0)
const RC_WEIGHT_MANTRAS = 20;     // mantras ticked out of active mantras
const RC_WEIGHT_DISCIPLINE = 20;  // trade-count guard and trades outside every block
const RC_WEIGHT_ADHERENCE = 10;   // blocks that were started in the session timer
const RC_DISC_GUARD_PENALTY = 0.5;       // share of the discipline weight lost when the trade-count guard is exceeded
const RC_DISC_UNASSIGNED_PENALTY = 0.25; // share lost per trade taken outside every block
const RC_ALIGN_GUARD_PENALTY = 20;       // points off the rule-based alignment when the guard is exceeded
const RC_BANDS = ['A' => 90, 'B' => 75, 'C' => 60, 'D' => 45]; // minimum score, anything lower is F
const RC_GRADE_POINTS = ['A' => 4, 'B' => 3, 'C' => 2, 'D' => 1, 'F' => 0];

if (!function_exists('rcNow')) {
    function rcNow(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('UTC')); }
}

function rcGradeForScore(int $score): string {
    foreach (RC_BANDS as $grade => $min) if ($score >= $min) return $grade;
    return 'F';
}

// $in: block_grades, mantras_total, mantras_checked, guard_exceeded, unassigned_trades, blocks_total, blocks_started.
// A component that cannot apply gives its weight to the block grades, or to discipline when there are no blocks.
function rcComputeGrade(array $in): array {
    $blocksTotal = (int)($in['blocks_total'] ?? 0);
    $graded = array_values(array_filter($in['block_grades'] ?? [], fn($g) => isset(RC_GRADE_POINTS[$g])));
    $mantrasTotal = (int)($in['mantras_total'] ?? 0);
    $blocksStarted = (int)($in['blocks_started'] ?? 0);
    $guard = !empty($in['guard_exceeded']);
    $unassigned = max(0, (int)($in['unassigned_trades'] ?? 0));

    $w = ['blocks' => RC_WEIGHT_BLOCKS, 'mantras' => RC_WEIGHT_MANTRAS, 'discipline' => RC_WEIGHT_DISCIPLINE, 'adherence' => RC_WEIGHT_ADHERENCE];
    $applies = [
        'blocks' => count($graded) > 0,
        'mantras' => $mantrasTotal > 0,
        'discipline' => true,
        'adherence' => $blocksTotal > 0 && $blocksStarted > 0,
    ];
    $eff = $w;
    foreach (['mantras', 'adherence'] as $k) {
        if ($applies[$k]) continue;
        $eff[$applies['blocks'] ? 'blocks' : 'discipline'] += $eff[$k];
        $eff[$k] = 0;
    }
    if (!$applies['blocks']) { $eff['discipline'] += $eff['blocks']; $eff['blocks'] = 0; }

    $frac = ['blocks' => 0.0, 'mantras' => 0.0, 'discipline' => 0.0, 'adherence' => 0.0];
    if ($applies['blocks']) $frac['blocks'] = array_sum(array_map(fn($g) => RC_GRADE_POINTS[$g], $graded)) / (4 * count($graded));
    if ($applies['mantras']) $frac['mantras'] = min(1, max(0, (int)($in['mantras_checked'] ?? 0)) / $mantrasTotal);
    $frac['discipline'] = max(0.0, 1 - ($guard ? RC_DISC_GUARD_PENALTY : 0) - RC_DISC_UNASSIGNED_PENALTY * $unassigned);
    if ($applies['adherence']) $frac['adherence'] = min(1, $blocksStarted / $blocksTotal);

    $notes = [
        'blocks' => $applies['blocks'] ? count($graded) . ' graded block(s), average ' . round($frac['blocks'] * 4, 2) . ' of 4' : 'no graded blocks, weight moved to discipline',
        'mantras' => $applies['mantras'] ? ((int)($in['mantras_checked'] ?? 0)) . ' of ' . $mantrasTotal . ' ticked' : 'no active mantras, weight moved to ' . ($applies['blocks'] ? 'block grades' : 'discipline'),
        'discipline' => ($guard ? 'trade-count guard exceeded. ' : '') . $unassigned . ' trade(s) outside every block',
        'adherence' => $applies['adherence'] ? $blocksStarted . ' of ' . $blocksTotal . ' block(s) started in the timer' : 'timer not used, weight moved to ' . ($applies['blocks'] ? 'block grades' : 'discipline'),
    ];
    $components = [];
    $total = 0.0;
    foreach ($w as $k => $nominal) {
        $points = $eff[$k] * $frac[$k];
        $total += $points;
        $components[$k] = ['applies' => $applies[$k], 'weight' => $nominal, 'effective_weight' => $eff[$k], 'fraction' => round($frac[$k], 4), 'points' => round($points, 2), 'note' => $notes[$k]];
    }
    $score = (int)max(0, min(100, round($total)));
    return [
        'formula_version' => RC_FORMULA_VERSION,
        'weights' => $w,
        'bands' => RC_BANDS,
        'penalties' => ['guard' => RC_DISC_GUARD_PENALTY, 'unassigned_trade' => RC_DISC_UNASSIGNED_PENALTY, 'alignment_guard_points' => RC_ALIGN_GUARD_PENALTY],
        'components' => $components,
        'score' => $score,
        'grade' => rcGradeForScore($score),
    ];
}

/** Rule-based alignment 0-100: share of the day's trades taken inside a block, minus a penalty when the guard was exceeded. Null when there were no trades. */
function rcAlignmentRule(int $tradesTotal, int $tradesInBlocks, bool $guardExceeded): ?int {
    if ($tradesTotal <= 0) return null;
    $v = $tradesInBlocks / $tradesTotal * 100 - ($guardExceeded ? RC_ALIGN_GUARD_PENALTY : 0);
    return (int)max(0, min(100, round($v)));
}

/**
 * History row status. A complete card is "final". A draft is "empty" when nothing was traded or filled in, else "draft" with a hint from the Finalize rules.
 * $card: status + header fields. $blocks: label, grade, comments, started. Counts are trades, mantra ticks and tickers on the card.
 */
function rcHistoryStatus(array $card, array $blocks, int $trades, int $mantraChecks, int $tickers): array {
    if (($card['status'] ?? '') === 'complete') return ['label' => 'final', 'missing' => [], 'hint' => null];
    $missing = rcMissingForFinalize($card['primary_goal'] ?? null, $blocks);
    $filled = false;
    foreach (['primary_goal', 'learned', 'changes_needed', 'easiest_money_trade', 'overview', 'wins', 'morning_temperature', 'sleep_quality', 'overall_grade', 'pnl'] as $f) {
        if (trim((string)($card[$f] ?? '')) !== '') { $filled = true; break; }
    }
    foreach ($blocks as $b) if (!empty($b['grade']) || !empty($b['started']) || trim((string)($b['comments'] ?? '')) !== '') { $filled = true; break; }
    if (!$filled && $trades === 0 && $mantraChecks === 0 && $tickers === 0) return ['label' => 'empty', 'missing' => $missing, 'hint' => null];
    $parts = [];
    if (trim((string)($card['primary_goal'] ?? '')) === '') $parts[] = 'no goal';
    $ungraded = count(array_filter($blocks, fn($b) => empty($b['grade'])));
    if ($ungraded > 0) $parts[] = $ungraded . ($ungraded === 1 ? ' block' : ' blocks') . ' ungraded';
    return ['label' => 'draft', 'missing' => $missing, 'hint' => $parts ? implode(', ', $parts) : 'ready to finalize'];
}

/** Plain-words list of what stops a card being finalized. Blocks are rows with label, start_local, end_local, grade. */
function rcMissingForFinalize(?string $primaryGoal, array $blocks): array {
    $missing = [];
    if (trim((string)$primaryGoal) === '') $missing[] = 'Primary goal';
    foreach ($blocks as $b) {
        if (empty($b['grade'])) $missing[] = 'Grade for block "' . $b['label'] . '"' . (isset($b['start_local'], $b['end_local']) ? ' (' . $b['start_local'] . '-' . $b['end_local'] . ')' : '');
    }
    return $missing;
}
