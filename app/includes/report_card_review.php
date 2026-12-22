<?php
// Report Card internal review (v3.43.0). Pure rules over data the controller passes in: no DB, no network, nothing stored.
// Every finding states the numbers it is based on. Free text is only checked for filled or empty, and for exact repeats.

require_once __DIR__ . '/report_card_grade.php';

const RC_REVIEW_FIELDS = [
    'primary_goal' => 'Primary goal', 'learned' => 'What I learned', 'changes_needed' => 'Changes I need to make',
    'easiest_money_trade' => 'Easiest money trade', 'overview' => 'Overview', 'wins' => 'Wins',
    'morning_temperature' => 'Morning temperature', 'sleep_quality' => 'Sleep quality', 'overall_grade' => 'Overall grade (yours)',
];
const RC_TIMER_START_DATE = '2026-12-22'; // cards dated before this predate the session timer
const RC_REVIEW_RECENT = 5;          // earlier finalized cards compared
const RC_REVIEW_TREND_POINTS = 3;    // score difference that counts as up or down
const RC_REVIEW_REPEAT_MIN = 2;      // earlier cards with the same issue before it is called repeated
const RC_REVIEW_LIST_MAX = 10;       // trades named in one line
const RC_REVIEW_COMPONENT_ORDER = ['blocks', 'mantras', 'discipline', 'adherence']; // tie order for the largest loss

function rcReviewNormalize(?string $t): string {
    $t = mb_strtolower(trim((string)$t));
    return rtrim(trim((string)preg_replace('/\s+/u', ' ', $t)), ".!?;:, ");
}

function rcReviewEmpty($v): bool { return $v === null || trim((string)$v) === ''; }

function rcReviewFinding(string $key, string $text): array { return ['key' => $key, 'text' => $text]; }

function rcReviewTradeList(array $trades, bool $withTime): string {
    $parts = [];
    foreach (array_slice($trades, 0, RC_REVIEW_LIST_MAX) as $t) {
        $parts[] = trim(($t['pair'] ?? '?') . ' ' . ($t['direction'] ?? '')) . ($withTime && !empty($t['time_local']) ? ' at ' . $t['time_local'] : '');
    }
    return implode(', ', $parts) . (count($trades) > RC_REVIEW_LIST_MAX ? ' and ' . (count($trades) - RC_REVIEW_LIST_MAX) . ' more' : '');
}

/** Issue keys a stored breakdown shows. Used for earlier days, so only what a snapshot records. */
function rcReviewSnapshotIssues(array $snap): array {
    $issues = [];
    $al = $snap['alignment'] ?? null;
    if (is_array($al) && !empty($al['guard_exceeded'])) $issues[] = 'guard_exceeded';
    if (is_array($al) && (int)($al['trades'] ?? 0) > (int)($al['trades_in_blocks'] ?? 0)) $issues[] = 'trades_outside';
    if (isset($snap['components']['adherence']) && empty($snap['components']['adherence']['applies'])) $issues[] = 'timer_unused';
    $m = $snap['components']['mantras'] ?? null;
    if (is_array($m) && !empty($m['applies']) && (float)$m['fraction'] < 1) $issues[] = 'mantras_incomplete';
    return $issues;
}

const RC_REVIEW_ISSUE_TEXT = [
    'guard_exceeded' => 'Trade-count guard exceeded', 'trades_outside' => 'Trades taken outside every block',
    'timer_unused' => 'Session timer not used', 'mantras_incomplete' => 'Mantras not all ticked',
];

// $in: card, blocks, trades, guard, mantras, live_grade, snapshot (locked cards only), alignment_rule, recent.
// Returns the review sections; it reads only $in.
function rcBuildReview(array $in): array {
    $card = $in['card'];
    $blocks = $in['blocks'];
    $tr = $in['trades'];
    $guard = $in['guard'];
    $mt = $in['mantras'];
    $locked = !empty($card['locked']);
    $snap = $locked && is_array($in['snapshot'] ?? null) && isset($in['snapshot']['components']) ? $in['snapshot'] : null;
    $M = count($blocks);
    $graded = array_values(array_filter($blocks, fn($b) => !empty($b['grade'])));
    $started = array_values(array_filter($blocks, fn($b) => !empty($b['started'])));
    $outside = $tr['outside'];
    $noTime = $tr['no_time'];
    $notes = [];
    if (!($card['is_today'] ?? true) && $mt['total'] > 0) $notes[] = "The mantra list is today's list, not the list you had on " . $card['date'] . '.';

    // Grade source: a locked card only ever uses its stored snapshot, a draft uses the live computation.
    if ($locked) $grade = $snap ? ['source' => 'snapshot', 'data' => $snap] : ['source' => 'none', 'data' => null];
    else $grade = ['source' => 'live', 'data' => $in['live_grade']];
    if ($grade['source'] === 'snapshot') $notes[] = 'Grade breakdown comes from the snapshot taken when the card was finalized' . (!empty($card['finalized_at']) ? ' (' . $card['finalized_at'] . ' UTC)' : '') . '. It is not recalculated.';
    elseif ($grade['source'] === 'live') $notes[] = 'Grade breakdown is a live preview, because the card is not finalized.';
    else $notes[] = 'This card was finalized before grades were calculated, so there is no breakdown to rank.';
    if ($snap && is_array($snap['alignment'] ?? null)) {
        $al = $snap['alignment'];
        $diff = [];
        if ((int)$al['trades'] !== (int)$tr['timed_total']) $diff[] = 'the snapshot counted ' . (int)$al['trades'] . ' trade(s), live data shows ' . (int)$tr['timed_total'];
        if ((int)$al['trades_in_blocks'] !== (int)$tr['in_blocks']) $diff[] = 'the snapshot had ' . (int)$al['trades_in_blocks'] . ' inside a block, live data shows ' . (int)$tr['in_blocks'];
        $gLive = !empty($guard['exceeded']);
        if (!empty($al['guard_exceeded']) !== $gLive) $diff[] = 'the snapshot said the trade-count guard was ' . (!empty($al['guard_exceeded']) ? 'exceeded' : 'not exceeded') . ', live data for this date says ' . ($gLive ? 'exceeded' : 'not exceeded');
        if ($diff) $notes[] = 'Live trade data differs from the snapshot: ' . implode('; ', $diff) . '. The grade above is the snapshot.';
    }

    // ── What went well ──
    $well = [];
    if ($M > 0 && count($graded) > 0) {
        $avg = round(array_sum(array_map(fn($b) => RC_GRADE_POINTS[$b['grade']] ?? 0, $graded)) / count($graded), 2);
        $well[] = rcReviewFinding('blocks_graded', (count($graded) === $M ? 'All ' . $M . ' block(s) are graded' : count($graded) . ' of ' . $M . ' blocks are graded') . ', average ' . $avg . ' of 4.');
        $good = array_filter($graded, fn($b) => in_array($b['grade'], ['A', 'B'], true));
        if ($good) $well[] = rcReviewFinding('blocks_strong', count($good) . ' block(s) graded A or B: ' . implode(', ', array_map(fn($b) => $b['label'] . ' (' . $b['grade'] . ')', $good)) . '.');
    }
    if ($mt['total'] > 0 && $mt['checked'] > 0) $well[] = rcReviewFinding('mantras_ticked', $mt['checked'] . ' of ' . $mt['total'] . ' mantra(s) ticked.');
    if (count($started) > 0) $well[] = rcReviewFinding('timer_used', count($started) . ' of ' . $M . ' block(s) were started in the session timer.');
    if ($tr['timed_total'] > 0 && !$outside) $well[] = rcReviewFinding('trades_inside', 'All ' . $tr['timed_total'] . ' trade(s) with an entry time were taken inside a block.');
    if ($guard && ($guard['max_day'] !== null || $guard['max_week'] !== null) && empty($guard['exceeded'])) {
        $p = [];
        if ($guard['max_day'] !== null) $p[] = $guard['trades_day'] . ' on the day (limit ' . $guard['max_day'] . ')';
        if ($guard['max_week'] !== null) $p[] = $guard['trades_week'] . ' this week (limit ' . $guard['max_week'] . ')';
        $well[] = rcReviewFinding('guard_ok', 'Trade count within the limits: ' . implode(', ', $p) . '.');
    }

    // ── What needs attention ──
    $attn = [];
    if ($guard && !empty($guard['exceeded'])) {
        $p = [];
        if ($guard['max_day'] !== null) $p[] = $guard['trades_day'] . ' on the day (limit ' . $guard['max_day'] . ')';
        if ($guard['max_week'] !== null) $p[] = $guard['trades_week'] . ' this week (limit ' . $guard['max_week'] . ')';
        $attn[] = rcReviewFinding('guard_exceeded', 'Trade-count guard exceeded for ' . $card['date'] . ': ' . implode(', ', $p) . '.');
    }
    if ($outside) $attn[] = rcReviewFinding('trades_outside', count($outside) . ' of ' . $tr['timed_total'] . ' trade(s) with an entry time were taken outside every block: ' . rcReviewTradeList($outside, true) . '.');
    if ($noTime) $attn[] = rcReviewFinding('trades_no_time', count($noTime) . ' trade(s) have no entry time, so they cannot be placed in a block: ' . rcReviewTradeList($noTime, false) . '.');
    $ungraded = array_values(array_filter($blocks, fn($b) => empty($b['grade'])));
    if ($ungraded) $attn[] = rcReviewFinding('blocks_ungraded', count($ungraded) . ' of ' . $M . ' block(s) not graded: ' . implode(', ', array_map(fn($b) => $b['label'], $ungraded)) . '.');
    $unstarted = ($card['timer_existed'] ?? true) ? array_values(array_filter($blocks, fn($b) => empty($b['started']) && !empty($b['window_ended']))) : [];
    if ($unstarted) $attn[] = rcReviewFinding('blocks_not_started', count($unstarted) . ' block(s) whose window has ended were never started in the timer: ' . implode(', ', array_map(fn($b) => $b['label'], $unstarted)) . '.');

    // ── Not filled in yet ──
    $empty = [];
    foreach (RC_REVIEW_FIELDS as $k => $label) if (rcReviewEmpty($card[$k] ?? null)) $empty[] = rcReviewFinding($k, $label);
    if ($M === 0) $empty[] = rcReviewFinding('no_blocks', 'No session blocks on this card');
    foreach ($ungraded as $b) $empty[] = rcReviewFinding('block_grade', 'Grade for block "' . $b['label'] . '" (' . $b['start_local'] . '-' . $b['end_local'] . ')');
    foreach ($mt['unchecked'] as $name) $empty[] = rcReviewFinding('mantra', 'Mantra not ticked: "' . $name . '"');

    // ── Compared with recent days ──
    $compared = null;
    if ($in['recent']) {
        $recent = $in['recent'];
        $cf = [];
        $dates = array_column($recent, 'date');
        $prior = array_values(array_filter(array_column($recent, 'score'), fn($s) => $s !== null));
        $cur = $grade['data']['score'] ?? null;
        if ($cur !== null && $prior) {
            $mean = round(array_sum($prior) / count($prior), 1);
            $delta = round($cur - $mean, 1);
            $dir = $delta >= RC_REVIEW_TREND_POINTS ? 'up' : ($delta <= -RC_REVIEW_TREND_POINTS ? 'down' : 'steady');
            $cf[] = rcReviewFinding('trend', 'Computed score ' . $cur . ' against an average of ' . $mean . ' over the last ' . count($prior) . ' finalized day(s) with a score (' . ($delta >= 0 ? '+' : '') . $delta . '): ' . $dir . '.');
        } else {
            $cf[] = rcReviewFinding('trend', 'No score trend: ' . ($cur === null ? 'this card has no computed score' : 'the earlier finalized days have no computed score') . '.');
        }
        $withSnap = array_values(array_filter($recent, fn($r) => !empty($r['issues_known'])));
        $curIssues = [];
        if (!empty($guard['exceeded'])) $curIssues[] = 'guard_exceeded';
        if ($outside) $curIssues[] = 'trades_outside';
        if ($M > 0 && !$started) $curIssues[] = 'timer_unused';
        if ($mt['total'] > 0 && $mt['checked'] < $mt['total']) $curIssues[] = 'mantras_incomplete';
        foreach (RC_REVIEW_ISSUE_TEXT as $key => $label) {
            $n = count(array_filter($withSnap, fn($r) => in_array($key, $r['issues'], true)));
            if ($n >= RC_REVIEW_REPEAT_MIN) $cf[] = rcReviewFinding('repeat_' . $key, $label . ' on ' . $n . ' of the last ' . count($withSnap) . ' finalized day(s) with a stored breakdown' . (in_array($key, $curIssues, true) ? ', and on this card too' : '') . '.');
        }
        if (count($withSnap) < count($recent)) $cf[] = rcReviewFinding('no_breakdown', (count($recent) - count($withSnap)) . ' of the ' . count($recent) . ' earlier card(s) have no stored breakdown, so they are not counted for repeated issues.');
        $texts = [];
        if (!rcReviewEmpty($card['changes_needed'] ?? null)) $texts[rcReviewNormalize($card['changes_needed'])][] = $card['date'];
        foreach ($recent as $r) if (!rcReviewEmpty($r['changes_needed'])) $texts[rcReviewNormalize($r['changes_needed'])][] = $r['date'];
        foreach ($texts as $t => $ds) if (count($ds) >= 2) { sort($ds); $cf[] = rcReviewFinding('repeat_changes', 'The same "Changes I need to make" text appears on ' . count($ds) . ' days: ' . implode(', ', $ds) . '.'); }
        $compared = ['dates' => $dates, 'findings' => $cf];
    }

    // ── One suggested next action: the largest point loss in the grade breakdown ──
    $next = null;
    if ($grade['data']) {
        $loss = [];
        foreach (RC_REVIEW_COMPONENT_ORDER as $k) {
            $c = $grade['data']['components'][$k] ?? null;
            if ($c) $loss[$k] = round((float)$c['effective_weight'] - (float)$c['points'], 2);
        }
        arsort($loss); // stable for equal values, so ties keep RC_REVIEW_COMPONENT_ORDER
        $top = $loss ? array_key_first($loss) : null;
        if ($top === null || $loss[$top] < 0.05) {
            $next = rcReviewFinding('none', 'No points were lost in the grade breakdown, so there is nothing to fix first.');
        } else {
            $c = $grade['data']['components'][$top];
            $base = 'Largest point loss: ' . $top . ', ' . $loss[$top] . ' of ' . $c['effective_weight'] . ' points (' . $c['note'] . '). ';
            if ($top === 'blocks' && $graded) {
                usort($graded, fn($a, $b) => (RC_GRADE_POINTS[$a['grade']] ?? 0) <=> (RC_GRADE_POINTS[$b['grade']] ?? 0));
                $txt = 'Review block "' . $graded[0]['label'] . '", your lowest grade (' . $graded[0]['grade'] . ').';
            } elseif ($top === 'mantras') $txt = $mt['unchecked'] ? 'Tick the remaining mantra(s): ' . implode(', ', array_slice($mt['unchecked'], 0, RC_REVIEW_LIST_MAX)) . '.' : 'Tick every mantra.';
            elseif ($top === 'discipline') $txt = $outside ? 'Keep trades inside a block: ' . count($outside) . ' were taken outside.' : 'Stay within the trade-count limit.';
            else $txt = 'Start the session timer on the blocks you trade in (' . count($started) . ' of ' . $M . ' started).';
            $next = rcReviewFinding('loss_' . $top, $base . 'Next action: ' . $txt);
        }
    }

    $summary = ['grade_source' => $grade['source'], 'score' => $grade['data']['score'] ?? null, 'grade' => $grade['data']['grade'] ?? null,
        'manual_grade' => rcReviewEmpty($card['overall_grade'] ?? null) ? null : $card['overall_grade'], 'alignment_rule' => $in['alignment_rule'] ?? null,
        'trades' => ['with_time' => $tr['timed_total'], 'in_blocks' => $tr['in_blocks'], 'outside' => count($outside), 'no_entry_time' => count($noTime)]];
    return ['computed_from' => 'Computed from your current data', 'card_date' => $card['date'], 'locked' => $locked, 'summary' => $summary,
        'went_well' => $well, 'needs_attention' => $attn, 'not_filled' => $empty, 'compared' => $compared, 'next_action' => $next, 'notes' => $notes];
}
