<?php
/**
 * FundedControl — Shared Helper Functions
 * Used by all controllers. Never put business logic here.
 */

require_once __DIR__ . '/screenshots.php';

/**
 * CSRF Protection — validates Origin/Referer on form POSTs
 */
function csrfCheck() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    $content_type = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
    if (stripos($content_type, 'application/json') !== false) return;
    $origin  = $_SERVER['HTTP_ORIGIN'] ?? '';
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    $host    = $_SERVER['HTTP_HOST'] ?? '';
    $allowed = false;
    if ($origin && parse_url($origin, PHP_URL_HOST) === $host) $allowed = true;
    if (!$allowed && $referer && parse_url($referer, PHP_URL_HOST) === $host) $allowed = true;
    if (!$allowed) {
        http_response_code(403);
        echo json_encode(['error' => 'Request blocked — invalid origin']);
        exit;
    }
}

/**
 * v3.36.0 — the one shared gate for every admin action. Called from AdminController's
 * own constructor (router.php always runs `new $controllerName()` before the routed
 * method), so every current and future admin action is covered automatically — there is
 * nowhere in that controller a non-admin request can reach without passing through here
 * first, not something each method has to remember to call itself. Plain 403, not a
 * redirect, in both contexts (api.php's JSON responses vs. admin.php's own page load) —
 * IS_API (defined only by api.php) is what tells the two apart.
 */
function requireAdmin(): void {
    $db = getDB();
    $s = $db->prepare("SELECT is_admin FROM users WHERE id=?");
    $s->execute([uid()]);
    if ((int) ($s->fetchColumn() ?: 0) === 1) return;

    http_response_code(403);
    if (defined('IS_API')) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Admin access required']);
    } else {
        echo '403 Forbidden';
    }
    exit;
}

/**
 * v3.36.0 — makes a suspension (or a rejection/demotion, though only suspend currently
 * reaches an already-logged-in session) take effect immediately rather than waiting for
 * the session to expire on its own. Every authenticated JSON action (api.php) and the
 * main app shell's own page load (index.php) call this right after requireLogin() —
 * between them, that's everywhere a logged-in user can do anything in this app, since
 * index.php is a shell that does nothing but issue further API calls. Destroys the
 * session as part of the check, not just reports false, so the very next request (even
 * to a page that forgot to check the return value) is simply logged out.
 */
function enforceActiveSession(): bool {
    if (!isset($_SESSION['user_id'])) return false;
    $db = getDB();
    $s = $db->prepare("SELECT status FROM users WHERE id=?");
    $s->execute([$_SESSION['user_id']]);
    $status = $s->fetchColumn();
    if ($status === 'approved') return true;
    session_destroy();
    return false;
}

/**
 * v3.36.0 — the self-protection rule ("the admin cannot suspend, reject, or demote
 * themselves"), extracted as pure logic so it's directly testable without a database —
 * AdminController::suspend()/reject() both call this instead of each inlining their own
 * copy of "is the target me." Only suspend/reject are blocked — reactivate and approve
 * have no self-harm or privilege-escalation concern (an admin is approved by
 * construction already), so they're deliberately not in this list.
 */
function adminSelfActionBlocked(int $actingUserId, int $targetUserId, string $action): bool {
    return $actingUserId === $targetUserId && in_array($action, ['suspend', 'reject'], true);
}

/**
 * v3.36.0 — the login-time status/verification decision (login.php), extracted so the
 * exact wording-per-status rule is testable without running the page itself. Returns
 * null when sign-in should proceed, or ['message' => ..., 'resend' => bool] when it
 * should be blocked — 'resend' is whether to surface the "Resend verification email"
 * form (only ever true for the approved-but-not-yet-verified case). Rejected and
 * suspended deliberately share one identical message — neither reveals which one it is,
 * or anything beyond "you can't sign in right now."
 */
function loginBlockReason(string $status, bool $hasEmail, bool $emailVerified): ?array {
    if ($status === 'pending') {
        return ['message' => 'Your account is awaiting approval.', 'resend' => false];
    }
    if ($status === 'rejected' || $status === 'suspended') {
        return ['message' => 'Please contact support.', 'resend' => false];
    }
    if ($hasEmail && !$emailVerified) {
        return ['message' => 'Please verify your email before signing in. Check your inbox.', 'resend' => true];
    }
    return null;
}

/** Where a freshly signed-in user lands: admins on the admin dashboard, everyone else in the app. */
function loginLandingPage(array $user): string {
    return (int) ($user['is_admin'] ?? 0) === 1 ? 'admin.php' : 'index.php';
}

const IMPERSONATION_TTL = 1800;

/** The only API actions allowed while viewing as another user: each traced to be free of database writes. */
const IMPERSONATION_READ_ACTIONS = [
    'get_user', 'get_challenges', 'get_active_challenge', 'get_ladder_tiers', 'get_trades', 'get_stats', 'get_alerts',
    'calculate_risk', 'size_preview', 'auto_risk_preview', 'get_risk_status', 'custom_risk_preview', 'get_pairs',
    'get_strategy_trades', 'get_strategy_stats', 'get_reviews', 'get_review_periods', 'get_strategies', 'get_leaderboard',
    'get_report_card_history', 'get_report_card_mantras', 'get_ai_reviews', 'get_ai_review', 'get_report_card_review', 'get_symbols', 'get_candles',
    'get_backtest_sessions', 'get_backtest_session', 'get_backtest_results', 'get_backtest_symbol_range', 'get_backtest_candles',
    'get_backtest_drawings', 'get_drawing_defaults', 'get_gate1_settings',
];

/** Null when this session is a normal one; otherwise who is behind it and how long is left (30 minutes in all). */
function impersonationState(array $session, ?int $now = null): ?array {
    $admin = (int) ($session['impersonator_admin_id'] ?? 0);
    if ($admin < 1) return null;
    $left = IMPERSONATION_TTL - (($now ?? time()) - (int) ($session['impersonation_started_at'] ?? 0));
    return ['admin_id' => $admin, 'remaining' => max(0, $left), 'expired' => $left <= 0];
}

/** Why an API action must be refused while viewing as another user, or null. Deny by default. */
function impersonationApiBlock(?array $state, string $action): ?string {
    if ($state === null || in_array($action, IMPERSONATION_READ_ACTIONS, true)) return null;
    return 'Read-only view: this action is not available while viewing as another user. Return to admin first.';
}

function auditLogWrite($db, int $adminId, int $targetId, string $action, ?string $detail): void {
    $db->prepare("INSERT INTO admin_audit_log (admin_user_id, target_user_id, action, detail) VALUES (?,?,?,?)")
        ->execute([$adminId, $targetId, $action, $detail]);
}

/** Ends a viewing session: audit row, then the admin's own session back ($restore) or nothing (logout). Returns the admin id. */
function impersonationEnd(string $reason, bool $restore = true): ?int {
    $st = impersonationState($_SESSION);
    if (!$st) return null;
    $db = getDB();
    $q = $db->prepare("SELECT username FROM users WHERE id = ? AND is_admin = 1");
    $q->execute([$st['admin_id']]);
    $name = $q->fetchColumn();
    try { auditLogWrite($db, $st['admin_id'], (int) ($_SESSION['user_id'] ?? 0), 'impersonate_end', $reason); }
    catch (Throwable $e) { error_log('Impersonation end audit failed: ' . $e->getMessage()); }
    if (!$restore) return $st['admin_id'];
    if ($name === false) { session_destroy(); return null; }
    session_regenerate_id(true);
    $_SESSION['user_id'] = $st['admin_id'];
    $_SESSION['username'] = $name;
    unset($_SESSION['impersonator_admin_id'], $_SESSION['impersonation_started_at']);
    return $st['admin_id'];
}

/**
 * Sanitize numeric input — always returns float
 */
function num($val, $default = 0) {
    if ($val === null || $val === '') return $default;
    return floatval($val);
}

/**
 * Validate ID — must be positive integer
 */
function validId($val) {
    return filter_var($val, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
}

/**
 * Get safe media directory for user uploads
 */
function safeMediaDir($user_id) {
    $dir = dirname(__DIR__) . '/media/uploads/' . intval($user_id) . '/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    return $dir;
}

/**
 * Handle screenshot upload with size + MIME validation
 * Returns: filename on success, null if no file, false on error
 */
function handleScreenshot($uid) {
    if (empty($_FILES['screenshot']) || $_FILES['screenshot']['error'] !== UPLOAD_ERR_OK) return null;
    $file = $_FILES['screenshot'];
    if ($file['size'] > 5 * 1024 * 1024) return false;
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg','jpeg','png','gif','webp'])) return false;
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if (!in_array($mime, ['image/jpeg','image/png','image/gif','image/webp'])) return false;
    $fn = 'trade_' . bin2hex(random_bytes(16)) . '.' . $ext;
    $media_dir = safeMediaDir($uid);
    if (move_uploaded_file($file['tmp_name'], $media_dir . $fn)) return $fn;
    return false;
}

/**
 * Get active challenge for current user
 */
function getActiveChallenge() {
    $db = getDB();
    $uid = uid();
    $s = $db->prepare("SELECT * FROM challenges WHERE user_id=? AND is_active=1 LIMIT 1");
    $s->execute([$uid]);
    $ch = $s->fetch() ?: null;
    return $ch ? enrichChallenge($db, $ch) : null;
}

/**
 * v3.18.1 — THE single balance formula for a challenge: `starting_balance + SUM(net_pnl
 * of closed trades[, strictly before $beforeDate if given]) - funding_adjustment`. Every
 * place in this codebase that needs "what does this account have" (enrichChallenge()'s
 * current_balance) or "what did it have at the start of some date" (balanceAtDayStart(),
 * below, is now a thin wrapper around this) must go through here — not a second,
 * independently-written copy of this sum.
 *
 * This closes two related incidents (see CLAUDE.md v3.18.1): before this,
 * balanceAtDayStart() duplicated this formula without the funding_adjustment term at
 * all (the Risk Calculator, its ladder-tier lookup, and the trade-limits status strip
 * were all funding-blind), and separately, BitfundedImportController::confirm() had
 * subtracted a matched trade's own attributed funding inside that trade's own net_pnl
 * *and* rolled the same funding into the challenge-level funding_adjustment total this
 * function subtracts — double-counting it. net_pnl is now always `pnl - fees` (see
 * BitfundedImportController), so funding is subtracted exactly once, here.
 *
 * $beforeDate === null means "as of right now" (every closed trade counts) —
 * enrichChallenge()'s job. A `Y-m-d` string means "balance before the first trade of
 * that date" — balanceAtDayStart()'s job. $excludeTradeId is a defensive pass-through
 * (kept from balanceAtDayStart()'s original signature) for a caller recomputing a
 * trade's own balance mid-save.
 */
function challengeBalance(PDO $db, int $challengeId, ?string $beforeDate = null, ?int $excludeTradeId = null): float {
    $cs = $db->prepare("SELECT starting_balance, funding_adjustment FROM challenges WHERE id=?");
    $cs->execute([$challengeId]);
    $ch = $cs->fetch();
    $starting = (float)($ch['starting_balance'] ?? 0);
    $funding  = (float)($ch['funding_adjustment'] ?? 0);

    $sql = "SELECT COALESCE(SUM(net_pnl),0) FROM trades WHERE challenge_id=? AND result IN ('Win','Loss','Break Even')";
    $params = [$challengeId];
    if ($beforeDate !== null) { $sql .= " AND trade_date < ?"; $params[] = $beforeDate; }
    if ($excludeTradeId) { $sql .= " AND id <> ?"; $params[] = $excludeTradeId; }
    $s = $db->prepare($sql);
    $s->execute($params);
    $realised = (float)$s->fetchColumn();

    return round($starting + $realised - $funding, 2);
}

/**
 * v3.13.0 — challenges.current_balance was a stored column nothing ever recalculated,
 * and it drifted silently for five weeks on the Bitfunded Altcoin challenge (see
 * CLAUDE.md). The column is gone; balance is derived here, every time, via
 * challengeBalance() (v3.18.1 — previously an inline copy of that same formula), and
 * written back onto the array under the same 'current_balance' key so every existing
 * caller (PHP and the JSON API surface JS reads) keeps working unchanged.
 *
 * max_drawdown_pct / profit_target_pct are similarly overridden — as a percentage of
 * starting_balance — whenever max_loss_amt / profit_target_amt is on file. Some prop
 * firms (Bitfunded included) state challenge criteria as currency amounts per stage, not
 * percentages; where an amount is known it is the source of truth, not the stored pct
 * column (which stays as-is, and remains authoritative, for challenges/prop firms where
 * only a percentage was ever given).
 *
 * Call this on every challenge row before it reaches a controller response or a
 * review-engine calculation. Never read challenges.current_balance directly — there is
 * nothing left to read; the column was dropped in 2026_09_17_0004.
 */
function enrichChallenge($db, $challenge) {
    if (!$challenge) return $challenge;
    $challenge['current_balance'] = challengeBalance($db, (int)$challenge['id']);
    $starting = (float)($challenge['starting_balance'] ?? 0);

    $maxLossAmt = $challenge['max_loss_amt'] ?? null;
    if ($starting > 0 && $maxLossAmt !== null && (float)$maxLossAmt > 0) {
        $challenge['max_drawdown_pct'] = round((float)$maxLossAmt / $starting * 100, 4);
    }
    $profitTargetAmt = $challenge['profit_target_amt'] ?? null;
    if ($starting > 0 && $profitTargetAmt !== null && (float)$profitTargetAmt > 0) {
        $challenge['profit_target_pct'] = round((float)$profitTargetAmt / $starting * 100, 4);
    }
    return $challenge;
}

/**
 * Apply enrichChallenge() to a list of challenge rows (ChallengeController::getAll(),
 * ReviewEngineController::userChallengeMap()) — same derivation, once per row.
 */
function enrichChallenges($db, array $challenges) {
    foreach ($challenges as &$c) $c = enrichChallenge($db, $c);
    unset($c);
    return $challenges;
}

/**
 * "Static" drawdown (added v3.14.7): distance below starting_balance, floored at 0 —
 * how most prop firms, Bitfunded included, actually judge a Maximum Loss rule. Confirmed
 * against Bitfunded's own dashboard: it reports 264.82 used of a 1,000 allowance,
 * matching 10,000 - 9,735.17 (starting_balance - current_balance) exactly — not a
 * peak-relative figure. This is the default for challenges.drawdown_type and the single
 * shared implementation for every consumer that measures drawdown against the starting
 * balance rather than an equity high-water mark: AlertController's MAX DRAWDOWN REACHED
 * threshold, StatsController's sidebar dd_pct, StatsController's current_drawdown_pct
 * when drawdown_type='static', and ReviewEngineController::ruleDrawdownProximity() — one
 * formula to get right, not four copies to keep in sync by hand (they used to be four
 * near-identical inline copies; unified here in the same release that added the setting).
 *
 * $challenge must already be enrichChallenge()'d — reads current_balance, never
 * challenges.current_balance directly (that column doesn't exist, see enrichChallenge()
 * above). Not rounded — callers already round at their own display precision.
 */
function staticDrawdownPct(array $challenge): float {
    $starting = (float)($challenge['starting_balance'] ?? 0);
    if ($starting <= 0) return 0.0;
    $current = (float)($challenge['current_balance'] ?? $starting);
    return abs(min(0, $current - $starting)) / $starting * 100;
}

/**
 * v3.17.0 (Auto Risk Calculator) — the account balance at which this challenge fails its
 * Maximum Loss rule. $challenge must already be enrichChallenge()'d: max_drawdown_pct is
 * read post-enrichment specifically so a challenge whose criteria are stated as a currency
 * amount (max_loss_amt, e.g. Bitfunded's $1,000-per-stage rule) is honored via the same
 * amount-to-percentage conversion enrichChallenge() already does for every other consumer
 * of max_drawdown_pct — this function does not re-read max_loss_amt itself, to avoid a
 * second, independently-maintained copy of that preference rule.
 */
function failureBalance(array $challenge): float {
    $starting = (float)($challenge['starting_balance'] ?? 0);
    $maxDrawdownPct = (float)($challenge['max_drawdown_pct'] ?? 0);
    return round($starting * (1 - $maxDrawdownPct / 100), 2);
}

/**
 * v3.21.8 — "today" in the trader's own timezone (Africa/Kigali, CAT, UTC+2, no DST),
 * not the server's default PHP timezone. This app has no `date_default_timezone_set()`
 * call anywhere, and `users.timezone` was never migrated (see ReportCardController's own
 * docblock, v3.18.0) — so a bare `date('Y-m-d')` resolves in whatever the host happens to
 * be configured to, which is not guaranteed to be Kigali. `ReportCardController::today()`
 * already solved exactly this for itself with a fixed `Africa/Kigali` constant; extracted
 * here so every other "what day is it for this trader" computation (the risk ladder's
 * start-of-day balance, today's trade-limit counts) uses the same day boundary instead of
 * silently drifting from it by however many hours the server's own timezone is off from
 * Kigali. `ReportCardController::today()` now delegates here — one implementation, not
 * two copies of the same DateTime/timezone construction to keep in sync by hand.
 */
function appTodayKigali(): string {
    return (new DateTime('now', new DateTimeZone('Africa/Kigali')))->format('Y-m-d');
}

/**
 * v3.29.0 — true when $strategyId is usable on $challengeId: either the strategy applies
 * to every challenge (`strategies.applies_all_challenges`, the explicit default — never
 * inferred from an empty `strategy_challenges` set, see that migration's own comment for
 * why: inferring it would silently turn a deliberately-scoped strategy into "all
 * challenges" the moment its last assigned challenge is deleted), or it has an explicit
 * row in `strategy_challenges` for this exact challenge.
 *
 * Used wherever a strategy is being ASSIGNED to a trade on a specific challenge (the
 * bulk "Set Strategy" action's own server-side check) — never for reading or filtering
 * already-recorded trades, which may legitimately carry a `strategy_id` that's since
 * been scoped away from that challenge; that history isn't rewritten by a later
 * reassignment and must stay visible, not silently excluded.
 */
function strategyValidForChallenge(PDO $db, int $strategyId, int $challengeId): bool {
    $s = $db->prepare("SELECT applies_all_challenges FROM strategies WHERE id=?");
    $s->execute([$strategyId]);
    $appliesAll = $s->fetchColumn();
    if ($appliesAll === false) return false; // strategy doesn't exist
    if ((int)$appliesAll === 1) return true;

    $c = $db->prepare("SELECT 1 FROM strategy_challenges WHERE strategy_id=? AND challenge_id=?");
    $c->execute([$strategyId, $challengeId]);
    return (bool)$c->fetchColumn();
}

/**
 * v3.17.0 (Auto Risk Calculator) — [Monday, Sunday] of the week containing $date
 * (Y-m-d), inclusive on both ends. PHP's 'N' format (ISO-8601 day-of-week, 1=Monday,
 * 7=Sunday) makes this a plain offset rather than a special-cased "what if today is
 * Sunday" branch.
 */
function weekBounds(string $date): array {
    $d = new DateTime($date);
    $dow = (int)$d->format('N');
    $monday = (clone $d)->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
    $sunday = (clone $d)->modify('+' . (7 - $dow) . ' days')->format('Y-m-d');
    return [$monday, $sunday];
}

/**
 * v3.17.1 — live trade-limit counts (today's trades, this week's trades, today's losses,
 * today's net P&L) against challenge_limits, plus a single STOP reason if any configured
 * limit has been reached. Extracted from CalculatorController::getRiskStatus() (v3.17.0)
 * so TradeController::saveTrade() can enforce the exact same rule server-side, rather
 * than a second, independently-maintained copy of the four-condition check — one place
 * that decides "can a new trade be logged right now," the same principle as
 * ladderTierForBalance() being the one place that reads the ladder.
 *
 * A limit column that's NULL (no challenge_limits row at all, or an individual NULL
 * column) is "not tracked" — it can never trigger a stop, same "absence of information
 * is not a recorded zero" convention as everywhere else limits appear in this codebase.
 *
 * Checked in order, first breach wins: daily trades, weekly trades, daily losses, daily
 * loss $ — "the most actionable reason first," not a claimed severity ranking, since
 * neither the v3.17.0 nor v3.17.1 briefing specified what happens when more than one
 * limit is breached at once.
 */
function tradeLimitStatus(PDO $db, int $challengeId, ?string $date = null): array {
    $ls = $db->prepare("SELECT max_trades_day, max_trades_week, max_losses_day, daily_loss_usd FROM challenge_limits WHERE challenge_id=?");
    $ls->execute([$challengeId]);
    $limits = $ls->fetch() ?: ['max_trades_day' => null, 'max_trades_week' => null, 'max_losses_day' => null, 'daily_loss_usd' => null];

    $today = $date ?? appTodayKigali(); // a card passes its own date, everyone else gets today
    [$monday, $sunday] = weekBounds($today);

    $td = $db->prepare("SELECT COUNT(*) FROM trades WHERE challenge_id=? AND trade_date=?");
    $td->execute([$challengeId, $today]);
    $tradesToday = (int)$td->fetchColumn();

    $tw = $db->prepare("SELECT COUNT(*) FROM trades WHERE challenge_id=? AND trade_date BETWEEN ? AND ?");
    $tw->execute([$challengeId, $monday, $sunday]);
    $tradesWeek = (int)$tw->fetchColumn();

    $ld = $db->prepare("SELECT COUNT(*) FROM trades WHERE challenge_id=? AND result='Loss' AND trade_date=?");
    $ld->execute([$challengeId, $today]);
    $lossesToday = (int)$ld->fetchColumn();

    $pl = $db->prepare("SELECT COALESCE(SUM(net_pnl),0) FROM trades WHERE challenge_id=? AND trade_date=?");
    $pl->execute([$challengeId, $today]);
    $dailyPnl = round((float)$pl->fetchColumn(), 2);

    $reason = null;
    if ($limits['max_trades_day'] !== null && $tradesToday >= (int)$limits['max_trades_day']) {
        $reason = "daily trade limit reached ({$tradesToday}/{$limits['max_trades_day']})";
    } elseif ($limits['max_trades_week'] !== null && $tradesWeek >= (int)$limits['max_trades_week']) {
        $reason = "weekly trade limit reached ({$tradesWeek}/{$limits['max_trades_week']})";
    } elseif ($limits['max_losses_day'] !== null && $lossesToday >= (int)$limits['max_losses_day']) {
        $reason = "daily loss-count limit reached ({$lossesToday}/{$limits['max_losses_day']})";
    } elseif ($limits['daily_loss_usd'] !== null && $dailyPnl <= -1 * (float)$limits['daily_loss_usd']) {
        $reason = 'daily loss limit reached ($' . number_format(abs($dailyPnl), 2) . ' / $' . number_format((float)$limits['daily_loss_usd'], 2) . ')';
    }

    return [
        'limits' => [
            'max_trades_day' => $limits['max_trades_day'] !== null ? (int)$limits['max_trades_day'] : null,
            'max_trades_week' => $limits['max_trades_week'] !== null ? (int)$limits['max_trades_week'] : null,
            'max_losses_day' => $limits['max_losses_day'] !== null ? (int)$limits['max_losses_day'] : null,
            'daily_loss_usd' => $limits['daily_loss_usd'] !== null ? (float)$limits['daily_loss_usd'] : null,
        ],
        'trades_today' => $tradesToday,
        'trades_week' => $tradesWeek,
        'losses_today' => $lossesToday,
        'daily_pnl' => $dailyPnl,
        'stopped' => $reason !== null,
        'reason' => $reason,
    ];
}

/**
 * Read JSON POST body
 */
function jsonInput() {
    return json_decode(file_get_contents('php://input'), true) ?? [];
}

/**
 * Send JSON response and exit
 */
function jsonResponse($data) {
    echo json_encode($data);
    exit;
}

/**
 * Send error JSON response and exit
 */
function jsonError($msg, $code = 200) {
    if ($code !== 200) http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

/**
 * v3.16.1 (Phase 1b) — balance before the first trade of $tradeDate. As of v3.18.1 this
 * is a thin wrapper around challengeBalance() (see above) rather than its own copy of
 * the formula — the pre-v3.18.1 version summed starting_balance + net_pnl only, with no
 * funding_adjustment term at all, which is why the Risk Calculator's "Balance (today,
 * auto)", its Available Margin, the trade-limits status strip, and the ladder-tier
 * lookup (all of which read this function, directly or via computeTradeRiskFields())
 * were funding-blind. See CLAUDE.md v3.18.1.
 *
 * Shared by computeTradeRiskFields() below and CalculatorController::sizePreview() (the
 * B4 pre-trade sizing panel) so both read the exact same definition rather than two
 * independently-written copies of the same sum drifting apart over time.
 */
function balanceAtDayStart(PDO $db, int $challengeId, string $tradeDate, ?int $excludeTradeId = null): float {
    return challengeBalance($db, $challengeId, $tradeDate, $excludeTradeId);
}

/**
 * v3.16.1 (Phase 1b) — ladder tier for a given balance. Always reads risk_ladder_tiers
 * WHERE active=1 live; never a hardcoded percentage. Per the B1 briefing: "The ladder
 * changed once already because I seeded it wrong; it must not be able to drift out of
 * sync again" — every consumer of the ladder (this function, ReviewEngineController's
 * own getLadderTiers()/ladderLookup(), the migrations) reads the same table, so a
 * correction to risk_ladder_tiers takes effect everywhere the next time each is called,
 * with nothing left to independently update by hand.
 */
/**
 * v3.33.0 — the actual "which tier matches this balance" rule (highest lower_balance <=
 * balance; tiers are contiguous/non-overlapping, so checking against each one's own
 * upper_balance picks the same single tier), extracted so ladderTierForBalance() (DB-
 * backed, real challenges) and Custom capital mode's own typed ladder
 * (CalculatorController::customRiskPreview(), no challenge_id at all) share one
 * implementation instead of two copies of the same loop.
 */
// A trade has an R only if one is stored and rests on a stop, or an importer recorded/estimated it. Same rule in SQL and PHP.
const TRADE_HAS_R_SQL = "r_multiple IS NOT NULL AND (stop_loss IS NOT NULL OR r_multiple_source IS NOT NULL)";
function tradeHasR(array $t): bool {
    return ($t['r_multiple'] ?? null) !== null && (($t['stop_loss'] ?? null) !== null || ($t['r_multiple_source'] ?? null) !== null);
}
/** [average R or null, number of trades it uses]. Trades with no R are left out, never counted as 0. */
function avgR(array $trades, bool $abs = false): array {
    $r = array_map(fn($t) => $abs ? abs((float) $t['r_multiple']) : (float) $t['r_multiple'], array_values(array_filter($trades, 'tradeHasR')));
    return [$r ? round(array_sum($r) / count($r), 2) : null, count($r)];
}

function tierRiskPctForBalance(array $tiers, float $balance): ?float {
    usort($tiers, fn($a, $b) => (float)$a['lower_balance'] <=> (float)$b['lower_balance']);
    foreach ($tiers as $tier) {
        $lower = (float)$tier['lower_balance'];
        $upper = $tier['upper_balance'] !== null ? (float)$tier['upper_balance'] : null;
        if ($balance >= $lower && ($upper === null || $balance < $upper)) return (float)$tier['risk_pct'];
    }
    return null;
}

function ladderTierForBalance(PDO $db, int $challengeId, float $balance): ?float {
    $s = $db->prepare("SELECT lower_balance, upper_balance, risk_pct FROM risk_ladder_tiers WHERE challenge_id=? AND active=1 ORDER BY lower_balance ASC");
    $s->execute([$challengeId]);
    return tierRiskPctForBalance($s->fetchAll(), $balance);
}

/**
 * v3.32.0 — the same is_current flagging CalculatorController's getRiskStatus() renders.
 * v3.33.0 — takes the tier rows directly instead of querying DB itself, so Custom mode's
 * own typed ladder (never stored in risk_ladder_tiers) can reuse this too.
 */
function ladderTiersForDisplay(array $tiers, float $balance): array {
    return array_map(function ($t) use ($balance) {
        $lower = (float)$t['lower_balance'];
        $upper = $t['upper_balance'] !== null ? (float)$t['upper_balance'] : null;
        return [
            'lower_balance' => $lower,
            'upper_balance' => $upper,
            'risk_pct' => (float)$t['risk_pct'],
            'is_current' => $balance >= $lower && ($upper === null || $balance < $upper),
        ];
    }, $tiers);
}

/**
 * v3.33.0 — Custom capital mode's typed ladder (`[{from, risk_pct}, ...]`, no upper
 * bound typed — each tier's upper is the next tier's own lower) is never trusted as-is:
 * sorted ascending, a negative "from" or out-of-0-100-range risk_pct is clamped, an exact
 * duplicate "from" drops the later row, and the lowest tier is forced to start at $0 —
 * every fix reported back as a non-blocking warning string, never a jsonError(), since a
 * messy typed ladder is expected input here, not a bug. A risk_pct over 5% is left alone
 * but still flagged, since it's valid, just unusual for a prop account.
 */
function normalizeCustomLadder(array $rows): array {
    $warnings = [];
    $tiers = [];
    $seenFrom = [];
    foreach ($rows as $row) {
        if (!isset($row['from']) || $row['from'] === '' || !isset($row['risk_pct']) || $row['risk_pct'] === '') continue;
        $from = (float)$row['from'];
        $riskPct = (float)$row['risk_pct'];
        if ($from < 0) {
            $from = 0.0;
            $warnings[] = 'A tier\'s From balance was negative — clamped to $0.';
        }
        if ($riskPct < 0 || $riskPct > 100) {
            $riskPct = max(0.0, min(100.0, $riskPct));
            $warnings[] = 'A tier\'s Risk % was outside 0–100 — clamped.';
        } elseif ($riskPct > 5) {
            $warnings[] = "A tier's Risk % of {$riskPct}% is unusually high — most prop accounts use under 5%.";
        }
        $key = round($from, 2);
        if (isset($seenFrom[$key])) {
            $warnings[] = "Duplicate From balance \${$key} — later tier dropped.";
            continue;
        }
        $seenFrom[$key] = true;
        $tiers[] = ['lower_balance' => $from, 'risk_pct' => $riskPct];
    }
    usort($tiers, fn($a, $b) => $a['lower_balance'] <=> $b['lower_balance']);
    if ($tiers && $tiers[0]['lower_balance'] != 0.0) {
        $warnings[] = 'Lowest tier didn\'t start at $0 — adjusted automatically.';
        $tiers[0]['lower_balance'] = 0.0;
    }
    $n = count($tiers);
    for ($i = 0; $i < $n; $i++) {
        $tiers[$i]['upper_balance'] = $i < $n - 1 ? $tiers[$i + 1]['lower_balance'] : null;
    }
    return ['tiers' => $tiers, 'warnings' => $warnings];
}

/**
 * v3.16.1 (Phase 1b, B1/B2) — computes the seven Size-Integrity / Exit-Quality columns
 * for one trade, reading whatever is CURRENTLY on the row (and in trade_journal) rather
 * than taking values as arguments. This is what makes it safe to call from both
 * TradeController::saveTrade() (right after a pre-entry insert/update, where entry_price/
 * lot_size are usually still null — this form has had no execution inputs since v3.14.0)
 * and BitfundedImportController::confirm() (right after its own execution-field UPDATE,
 * where entry_price/lot_size/exit_reason just became real) — same function, same
 * definitions, called at two different points in a trade's life as more of its data
 * becomes known. Every figure that can't yet be derived from what's on the row comes back
 * null (or 0 for clean_rep), never guessed — degrading gracefully is the point, not an
 * edge case to special-case around.
 *
 * clean_rep additionally requires a trade_journal row with phase='pre_entry' to exist —
 * queried fresh here rather than trusted from a caller-supplied flag, so this always
 * reflects whatever was actually just persisted, regardless of call order.
 */
function computeTradeRiskFields(PDO $db, int $tradeId): array {
    $out = [
        'balance_at_day_start' => null, 'planned_risk_pct' => null, 'actual_risk_pct' => null,
        'risk_deviation_pct' => null, 'target_r' => null, 'clean_rep' => 0, 'exit_quality' => null,
    ];

    $s = $db->prepare("SELECT challenge_id, trade_date, entry_price, stop_loss, take_profit, lot_size, exit_reason, result FROM trades WHERE id=?");
    $s->execute([$tradeId]);
    $t = $s->fetch();
    if (!$t || !$t['challenge_id'] || !$t['trade_date']) return $out;

    $challengeId = (int)$t['challenge_id'];
    $balanceAtDayStart = balanceAtDayStart($db, $challengeId, $t['trade_date'], $tradeId);
    $out['balance_at_day_start'] = $balanceAtDayStart;

    $planned = ladderTierForBalance($db, $challengeId, $balanceAtDayStart);
    $out['planned_risk_pct'] = $planned;

    $entry = $t['entry_price']; $stop = $t['stop_loss']; $target = $t['take_profit']; $lot = $t['lot_size'];

    if ($entry !== null && $stop !== null && $lot !== null && $balanceAtDayStart > 0) {
        $out['actual_risk_pct'] = round(abs((float)$entry - (float)$stop) * (float)$lot / $balanceAtDayStart * 100, 3);
    }
    if ($out['actual_risk_pct'] !== null && $planned !== null && $planned > 0) {
        $out['risk_deviation_pct'] = round(($out['actual_risk_pct'] / $planned - 1) * 100, 2);
    }
    // Signed, no direction branch — see CLAUDE.md v3.16.0 for why this is correct for
    // both Long and Short by construction and exposes (rather than masks) a stop/target
    // on the wrong side of entry as a negative value.
    if ($entry !== null && $stop !== null && $target !== null && (float)$entry != (float)$stop) {
        $out['target_r'] = round(((float)$target - (float)$entry) / ((float)$entry - (float)$stop), 2);
    }

    $pj = $db->prepare("SELECT COUNT(*) FROM trade_journal WHERE trade_id=? AND phase='pre_entry'");
    $pj->execute([$tradeId]);
    $hasPreEntry = (int)$pj->fetchColumn() > 0;

    $exitReason = $t['exit_reason'];
    $out['clean_rep'] = ($hasPreEntry && $stop !== null && $target !== null && in_array($exitReason, ['Take Profit', 'Stop Loss'], true)) ? 1 : 0;

    // v3.16.1 A3(a): 'target_hit_sub_gate' (renamed from 'target_hit_short' — see
    // 2026_09_19_0007) for a Take Profit exit whose target_r sits below the 2.5 gate.
    //
    // v3.16.4: an unresolved trade (result not yet Win/Loss/Break Even — the same
    // closed-trades-only test used everywhere else in this codebase) gets 'open', checked
    // first and before target_r's null check specifically. Before this, a trade that
    // hadn't closed yet and a trade that HAD closed but had no stop/target on file both
    // landed on the same 'unknown' — two different facts wearing one label. 'open' is not
    // a judgement (there's nothing to judge yet); it only ever means "ask again once this
    // closes."
    if (!in_array($t['result'], ['Win', 'Loss', 'Break Even'], true)) {
        $out['exit_quality'] = 'open';
    } elseif ($exitReason === 'Manual Closing') {
        $out['exit_quality'] = 'manual_close';
    } elseif ($out['target_r'] === null) {
        $out['exit_quality'] = 'unknown';
    } elseif ($exitReason === 'Take Profit') {
        $out['exit_quality'] = $out['target_r'] >= 2.5 ? 'target_hit_valid' : 'target_hit_sub_gate';
    } elseif ($exitReason === 'Stop Loss') {
        $out['exit_quality'] = $out['target_r'] >= 2.5 ? 'stopped_valid' : 'stopped_short';
    } else {
        $out['exit_quality'] = 'unknown';
    }

    return $out;
}

/**
 * Report Card (v3.18.0) — [startUtcDateTime, endUtcDateTime) for a session block on
 * $date. Handles midnight-crossing (build briefing §4.1 rule 8): end <= start means the
 * block's end belongs to the next calendar day, not a zero/negative-length window.
 * Shared by ReportCardController (single-day card view) and ReportCardAiController
 * (multi-day AI review payload) — one definition of "which UTC instant does this block
 * actually span," not two copies that could drift.
 */
function reportCardBlockWindow(string $date, string $startUtc, string $endUtc): array {
    $start = new DateTime("$date $startUtc", new DateTimeZone('UTC'));
    $end = new DateTime("$date $endUtc", new DateTimeZone('UTC'));
    if ($end <= $start) $end->modify('+1 day');
    return [$start, $end];
}

/**
 * Writes computeTradeRiskFields()'s output onto the row. Separate from the compute step so
 * a caller can inspect the values (e.g. for a response) before/without persisting, though
 * every current caller persists immediately.
 *
 * v3.34.0 — $userId is now required and scopes the UPDATE (AND user_id=?). Both existing
 * callers (TradeController::saveTrade(), already ownership-gated before this is reached;
 * BitfundedImportController::confirm(), always called with a trade id it either just
 * matched against its own already-owned challenge or just inserted itself with this same
 * user_id) already only ever reach here with a trade genuinely owned by $userId — this is
 * defense in depth, not a behavior change for either of them.
 */
function persistTradeRiskFields(PDO $db, int $tradeId, int $userId, array $fields): void {
    $db->prepare(
        "UPDATE trades SET balance_at_day_start=?, planned_risk_pct=?, actual_risk_pct=?, risk_deviation_pct=?, target_r=?, clean_rep=?, exit_quality=? WHERE id=? AND user_id=?"
    )->execute([
        $fields['balance_at_day_start'], $fields['planned_risk_pct'], $fields['actual_risk_pct'],
        $fields['risk_deviation_pct'], $fields['target_r'], $fields['clean_rep'], $fields['exit_quality'],
        $tradeId, $userId,
    ]);
}
