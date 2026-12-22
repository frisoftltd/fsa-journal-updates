<?php
// Report Card internal review (v3.43.0): rule-based, read-only, computed live on every call.
// No outside service, no cap, nothing written. The rules are in includes/report_card_review.php.

require_once __DIR__ . '/../report_card_review.php';

class ReportCardReviewController {
    private PDO $db;
    private int $uid;

    public function __construct() {
        $this->db = getDB();
        $this->uid = uid();
    }

    public function run() {
        $d = jsonInput();
        $cardId = validId($d['card_id'] ?? 0);
        if (!$cardId) jsonError('Invalid card');
        $s = $this->db->prepare("SELECT * FROM report_cards WHERE id=? AND user_id=?");
        $s->execute([$cardId, $this->uid]);
        $card = $s->fetch();
        if (!$card) jsonError('Invalid card');
        jsonResponse(rcBuildReview($this->gather($card)));
    }

    /** Everything the rules need, read for the card's own date and challenge. */
    private function gather(array $card): array {
        $date = $card['card_date'];
        $chId = (int)$card['challenge_id'];
        $locked = $card['status'] === 'complete';
        $now = rcNow();
        $tz = new DateTimeZone('Africa/Kigali');

        $bs = $this->db->prepare("SELECT * FROM report_card_blocks WHERE card_id=? ORDER BY sort_order, id");
        $bs->execute([$card['id']]);
        $blocks = [];
        $windows = [];
        foreach ($bs->fetchAll() as $b) {
            $w = reportCardBlockWindow($date, $b['start_utc'], $b['end_utc']);
            $windows[(int)$b['id']] = $w;
            $blocks[] = ['id' => (int)$b['id'], 'label' => $b['label'], 'grade' => $b['grade'] ?: null, 'started' => ($b['started_at'] ?? null) !== null,
                'window_ended' => $w[1] <= $now, 'start_local' => $w[0]->setTimezone($tz)->format('H:i'), 'end_local' => $w[1]->setTimezone($tz)->format('H:i')];
        }

        $timed = []; $noTime = [];
        if ($chId > 0) {
            $ts = $this->db->prepare("SELECT id, pair, direction, time_in FROM trades WHERE challenge_id=? AND trade_date=? ORDER BY time_in, id");
            $ts->execute([$chId, $date]);
            foreach ($ts->fetchAll() as $t) {
                if ($t['time_in'] === null) { $noTime[] = ['pair' => $t['pair'], 'direction' => $t['direction']]; continue; }
                $timed[] = $t;
            }
        }
        $inBlock = 0; $outside = [];
        foreach ($timed as $t) {
            $in = new DateTime($t['time_in'], new DateTimeZone('UTC'));
            $hit = false;
            foreach ($windows as $w) if ($in >= $w[0] && $in < $w[1]) { $hit = true; break; }
            if ($hit) $inBlock++;
            else $outside[] = ['pair' => $t['pair'], 'direction' => $t['direction'], 'time_local' => $in->setTimezone($tz)->format('H:i')];
        }

        // The trade-count guard for the card's own date and that date's week, never today's.
        $guard = null;
        if ($chId > 0) {
            $l = $this->db->prepare("SELECT max_trades_day, max_trades_week FROM challenge_limits WHERE challenge_id=?");
            $l->execute([$chId]);
            $lim = $l->fetch() ?: ['max_trades_day' => null, 'max_trades_week' => null];
            [$monday, $sunday] = weekBounds($date);
            $td = $this->db->prepare("SELECT COUNT(*) FROM trades WHERE challenge_id=? AND trade_date=?");
            $td->execute([$chId, $date]);
            $tw = $this->db->prepare("SELECT COUNT(*) FROM trades WHERE challenge_id=? AND trade_date BETWEEN ? AND ?");
            $tw->execute([$chId, $monday, $sunday]);
            $day = (int)$td->fetchColumn(); $week = (int)$tw->fetchColumn();
            $md = $lim['max_trades_day'] !== null ? (int)$lim['max_trades_day'] : null;
            $mw = $lim['max_trades_week'] !== null ? (int)$lim['max_trades_week'] : null;
            $guard = ['trades_day' => $day, 'trades_week' => $week, 'max_day' => $md, 'max_week' => $mw,
                'exceeded' => ($md !== null && $day > $md) || ($mw !== null && $week > $mw)];
        }

        $ms = $this->db->prepare("SELECT id, text FROM report_card_mantras WHERE user_id=? AND is_active=1 ORDER BY sort_order, id");
        $ms->execute([$this->uid]);
        $mantras = $ms->fetchAll();
        $cs = $this->db->prepare("SELECT mantra_id FROM report_card_mantra_checks WHERE card_id=?");
        $cs->execute([$card['id']]);
        $ticked = array_map('intval', array_column($cs->fetchAll(), 'mantra_id'));
        $unchecked = array_values(array_map(fn($m) => $m['text'], array_filter($mantras, fn($m) => !in_array((int)$m['id'], $ticked, true))));

        $live = rcComputeGrade([
            'block_grades' => array_column($blocks, 'grade'), 'mantras_total' => count($mantras), 'mantras_checked' => count($mantras) - count($unchecked),
            'guard_exceeded' => (bool)($guard['exceeded'] ?? false), 'unassigned_trades' => count($outside), 'blocks_total' => count($blocks),
            'blocks_started' => count(array_filter($blocks, fn($b) => $b['started'])),
        ]);
        $snapshot = $locked && !empty($card['grade_breakdown']) ? json_decode($card['grade_breakdown'], true) : null;
        $aliveAlign = rcAlignmentRule(count($timed), $inBlock, (bool)($guard['exceeded'] ?? false));

        $rs = $this->db->prepare("SELECT * FROM report_cards WHERE user_id=? AND challenge_id=? AND status='complete' AND card_date < ? ORDER BY card_date DESC LIMIT " . RC_REVIEW_RECENT);
        $rs->execute([$this->uid, $chId, $date]);
        $recent = [];
        foreach ($rs->fetchAll() as $r) {
            $sn = !empty($r['grade_breakdown']) ? json_decode($r['grade_breakdown'], true) : null;
            $recent[] = ['date' => $r['card_date'], 'score' => isset($r['computed_score']) ? (int)$r['computed_score'] : null,
                'issues_known' => is_array($sn), 'issues' => is_array($sn) ? rcReviewSnapshotIssues($sn) : [], 'changes_needed' => $r['changes_needed']];
        }

        return [
            'card' => ['date' => $date, 'locked' => $locked, 'finalized_at' => $card['finalized_at'] ?? null, 'is_today' => $date === $now->setTimezone($tz)->format('Y-m-d'),
                'timer_existed' => $date >= RC_TIMER_START_DATE && !($locked && empty($card['finalized_at'])), 'primary_goal' => $card['primary_goal'], 'learned' => $card['learned'],
                'changes_needed' => $card['changes_needed'], 'easiest_money_trade' => $card['easiest_money_trade'], 'overview' => $card['overview'], 'wins' => $card['wins'],
                'morning_temperature' => $card['morning_temperature'], 'sleep_quality' => $card['sleep_quality'], 'overall_grade' => $card['overall_grade']],
            'blocks' => $blocks,
            'trades' => ['timed_total' => count($timed), 'in_blocks' => $inBlock, 'outside' => $outside, 'no_time' => $noTime],
            'guard' => $guard,
            'mantras' => ['total' => count($mantras), 'checked' => count($mantras) - count($unchecked), 'unchecked' => $unchecked],
            'live_grade' => $live,
            'snapshot' => $snapshot,
            'alignment_rule' => $locked ? (isset($card['alignment_rule_score']) ? (int)$card['alignment_rule_score'] : null) : $aliveAlign,
            'recent' => $recent,
        ];
    }
}
