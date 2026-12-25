<?php
/**
 * FundedControl — Backtest Controller (Phase 1b, v3.20.0)
 * Handles: get_backtest_sessions, get_backtest_session, create_backtest_session,
 *          get_backtest_candles, backtest_advance, backtest_place_order,
 *          backtest_cancel_order, backtest_close_position
 *
 * No-lookahead is enforced here, server-side, on every read: get_backtest_candles()
 * never returns a candle later than the session's own replay_cursor_ms, regardless of
 * what a client asks for. The browser is never trusted to hide future data on its own.
 *
 * Equity/peak-equity are never stored columns — computeSessionState() derives both
 * live from the trades table every time, the same "don't trust a stored balance"
 * lesson challenges.current_balance's own removal (CLAUDE.md v3.13.0) already
 * established in this codebase. See migrations/2026_09_25_0001's own comment for why.
 *
 * Backtest trades write to the SAME `trades` table live trades use
 * (source='backtest', backtest_session_id=<this session>), per the briefing. Every
 * existing consumer of `trades` elsewhere in this app has been separately audited and
 * patched to exclude source='backtest' explicitly — this controller is the only one
 * that ever reads/writes backtest rows without that exclusion, because it's the one
 * place they're actually supposed to be read.
 */
require_once __DIR__ . '/../bybit_client.php';
require_once __DIR__ . '/../backtest_engine.php';

class BacktestController {
    private $db;
    private $uid;

    // v3.22.0 — was Bybit's generic 0.0550 (an unvalidated guess made when this column
    // was first added). Replaced with the calibrated, live-verified rate: 0.0400%, from
    // 64 real Bitfunded fills on challenge 6 (source='import'), where min=max=avg to
    // four decimal places — no maker/taker split exists on this account, confirmed by
    // hand against trade 123's own recorded fee. See CLAUDE.md's v3.22.0 section for the
    // full calibration. Only affects a brand-new session's own default — an existing
    // session's already-stored fee_rate_pct is never touched by this constant.
    const DEFAULT_FEE_RATE_PCT = 0.0400;
    // v3.22.0 — the order ticket's leverage dropdown (v3.22.1) offers exactly these six
    // multiples; a session's own default_leverage must be one of them, and this is the
    // single source of truth both createSession() and any future validation check
    // against. 5x (the DB column's own DEFAULT) is the mid-point of this list, not a
    // specially significant number.
    const ALLOWED_LEVERAGES = [1, 2, 3, 5, 10, 20];
    // v3.22.0 — the coded fallback ladder, applied whenever a session is created without
    // a valid risk_ladder payload (never an error — same "fall back to a sane default"
    // treatment this method already gives drawdown_type). Percentages of the SESSION's
    // OWN starting_balance, not absolute dollars — see the migration's own doc comment
    // for why. Matches the briefing's own stated default: >=95% starting balance -> 1.0%
    // risk, 92.5-95% -> 0.5%, <92.5% -> 0.25% (on a $10k account, the same 9,500/9,250
    // bands the live risk_ladder_tiers table already uses for challenge 6).
    const DEFAULT_RISK_LADDER = [
        ['lower_pct' => 0,    'upper_pct' => 92.5, 'risk_pct' => 0.25],
        ['lower_pct' => 92.5, 'upper_pct' => 95,   'risk_pct' => 0.5],
        ['lower_pct' => 95,   'upper_pct' => null, 'risk_pct' => 1.0],
    ];
    // v3.20.9 — how many bars of real history the setup form defaults Start Date to
    // being *behind*, so a session created without touching the field still opens with
    // genuine lead-in chart context (js/backtest.js's BT_LEAD_IN_BARS uses the same
    // number for how much history it *requests* on chart load; keep both in sync if this
    // ever changes — see getSymbolRange()'s own docblock for why the default can't just
    // be the absolute earliest candle).
    const DEFAULT_LEAD_IN_BARS = 300;

    public function __construct() {
        $this->db = getDB();
        $this->uid = uid();
    }

    // ── SESSIONS ─────────────────────────────────────────────

    public function getSessions() {
        $s = $this->db->prepare("SELECT * FROM backtest_sessions WHERE user_id=? ORDER BY created_at DESC");
        $s->execute([$this->uid]);
        $sessions = $s->fetchAll();
        jsonResponse(array_map(function ($sess) {
            $state = $this->computeSessionState($sess);
            $out = $this->sessionSummary($sess, $state);
            // v3.22.8 — the Saved Backtests card's own "n trades · win rate ·
            // expectancy R" line, per session.
            $out['results_summary'] = $this->quickResultsSummary((int) $sess['id']);
            return $out;
        }, $sessions));
    }

    /** v3.22.8 — the Saved Backtests card's summary line, computed from the exact same
     *  closed/non-rewound trade set getResults() itself queries (backtestMetricsBlock()
     *  is the one source of truth for n/win_rate/expectancy_r — not a second, cheaper
     *  approximation that could disagree with the real Results page). Only the columns
     *  that function actually reads are selected; starting balance is irrelevant to
     *  these three fields (only drawdown needs it), so 0.0 is passed rather than a real
     *  query for it. */
    private function quickResultsSummary(int $sessionId): array {
        $s = $this->db->prepare(
            "SELECT direction, result, r_multiple, net_pnl, fees, pnl, gate1_agree, gate1_atr_mult FROM trades
             WHERE backtest_session_id=? AND source='backtest' AND backtest_rewound=0
               AND result IN ('Win','Loss','Break Even')"
        );
        $s->execute([$sessionId]);
        $rows = array_map(function ($t) {
            return [
                'direction' => $t['direction'], 'result' => $t['result'],
                'r_multiple' => $t['r_multiple'] !== null ? (float) $t['r_multiple'] : null,
                'net_pnl' => (float) $t['net_pnl'], 'fees' => (float) $t['fees'], 'pnl' => (float) $t['pnl'],
                'gate1_agree' => $t['gate1_agree'] !== null ? (int) $t['gate1_agree'] : null,
                'gate1_atr_mult' => $t['gate1_atr_mult'] !== null ? (float) $t['gate1_atr_mult'] : null,
            ];
        }, $s->fetchAll());
        $block = backtestMetricsBlock($rows, 0.0);
        $out = ['trade_count' => $block['n'], 'win_rate' => $block['win_rate'], 'expectancy_r' => $block['expectancy_r']];

        // v3.24.0 — §6's condensed Saved Backtests line: only present when at least one
        // trade in this session actually has a recorded gate1_agree (a strategy-less
        // session, or one entirely pre-v3.24.0, omits the field entirely rather than
        // rendering an empty/zeroed line).
        // v3.25.0 — grouped by gate1_atr_mult so a session with orders placed at more
        // than one swing size (2.0, then later changed to 3.0) never reports one
        // combined agreed/disagreed number blending the two. Keyed by the multiplier as
        // a fixed-1-decimal string; a trade recorded before this column existed
        // (gate1_atr_mult NULL) groups under 'unset' rather than being assumed to be
        // 2.0 — see the migration's own doc comment for why this isn't backfilled.
        $withGate1 = array_values(array_filter($rows, fn($t) => $t['gate1_agree'] !== null));
        if ($withGate1) {
            $byMult = [];
            foreach ($withGate1 as $t) {
                $key = $t['gate1_atr_mult'] !== null ? number_format($t['gate1_atr_mult'], 1) : 'unset';
                $byMult[$key][] = $t;
            }
            $summary = [];
            foreach ($byMult as $key => $groupRows) {
                $agreedBlock = backtestMetricsBlock(array_values(array_filter($groupRows, fn($t) => $t['gate1_agree'] === 1)), 0.0);
                $disagreedBlock = backtestMetricsBlock(array_values(array_filter($groupRows, fn($t) => $t['gate1_agree'] === 0)), 0.0);
                $summary[$key] = [
                    'atr_mult' => $key === 'unset' ? null : (float) $key,
                    'agreed' => ['n' => $agreedBlock['n'], 'win_rate' => $agreedBlock['win_rate']],
                    'disagreed' => ['n' => $disagreedBlock['n'], 'win_rate' => $disagreedBlock['win_rate']],
                ];
            }
            $out['gate1_summary'] = $summary;
        }
        return $out;
    }

    public function getSession() {
        $id = validId($_GET['id'] ?? 0);
        if (!$id) jsonError('Invalid session id.');
        $session = $this->loadSession($id);

        // v3.22.3 Fix D — mark open positions to the session's own current bar, not
        // entry price. Passing no $markBar (the old behavior) makes computeSessionState()
        // fall back to marking every open position at its OWN entry price, which zeroes
        // out the gross side of floating P&L entirely -- what's left is just -fees,
        // which is exactly the live mismatch reported ("-$6.83 floating" on two open
        // longs = -(3.4137+3.4149), their combined entry fees and nothing else). Open
        // Positions and the header's floating figure already come from the SAME
        // $state['open_positions']/$state['floating_pnl'] either way (both built in one
        // pass over the same $openRows query) -- the only thing a missing markBar broke
        // was the price used to grade them, not which rows were included.
        $currentBar = $this->currentBar($session);
        $state = $this->computeSessionState($session, $currentBar);
        $out = $this->sessionSummary($session, $state);
        $out['open_positions'] = $state['open_positions'];
        $out['pending_orders'] = $this->getPendingOrders($id);
        $out['closed_trades'] = $this->getRecentClosedTrades($id);
        jsonResponse($out);
    }

    /**
     * v3.22.8 — the Results page's one data source. Computed live from `trades` every
     * call, never stored (same "derive, don't store" rule this whole controller already
     * lives by) — overall/Long/Short metric blocks + the equity curve come straight out
     * of backtest_engine.php's pure functions, and the trade-list rows are a plain
     * passthrough of the same query, not a second computation.
     */
    public function getResults() {
        $id = validId($_GET['session_id'] ?? 0);
        if (!$id) jsonError('Invalid session id.');
        $session = $this->loadSession($id);

        $s = $this->db->prepare(
            "SELECT id, direction, entry_price, stop_loss, take_profit, exit_price, time_in, time_out,
                    exit_reason, result, r_multiple, net_pnl, fees, pnl, gates_passed,
                    gate1_auto_state, gate1_agree, gate1_atr_mult
             FROM trades
             WHERE backtest_session_id=? AND source='backtest' AND backtest_rewound=0
               AND result IN ('Win','Loss','Break Even')
             ORDER BY time_out ASC, id ASC"
        );
        $s->execute([$id]);
        $trades = array_map(function ($t) {
            return [
                'id' => (int) $t['id'],
                'direction' => $t['direction'],
                'entry_price' => (float) $t['entry_price'],
                'stop_loss' => (float) $t['stop_loss'],
                'take_profit' => $t['take_profit'] !== null ? (float) $t['take_profit'] : null,
                'exit_price' => $t['exit_price'] !== null ? (float) $t['exit_price'] : null,
                'time_in' => $t['time_in'] !== null ? strtotime($t['time_in']) * 1000 : null,
                'time_out' => $t['time_out'] !== null ? strtotime($t['time_out']) * 1000 : null,
                'exit_reason' => $t['exit_reason'],
                'result' => $t['result'],
                'r_multiple' => $t['r_multiple'] !== null ? (float) $t['r_multiple'] : null,
                'net_pnl' => (float) $t['net_pnl'],
                'fees' => (float) $t['fees'],
                'pnl' => (float) $t['pnl'],
                'gates_passed' => $t['gates_passed'] !== null ? (int) $t['gates_passed'] : null,
                'gate1_auto_state' => $t['gate1_auto_state'] !== null ? (int) $t['gate1_auto_state'] : null,
                'gate1_agree' => $t['gate1_agree'] !== null ? (int) $t['gate1_agree'] : null,
                'gate1_atr_mult' => $t['gate1_atr_mult'] !== null ? (float) $t['gate1_atr_mult'] : null,
            ];
        }, $s->fetchAll());

        // Duration in bars — the trade list's own column, not a metrics-block concern,
        // so it's built here rather than inside backtest_engine.php's pure functions.
        $stepMs = backtestTimeframeStepMs($session['replay_timeframe']);
        $tradeList = array_map(function ($t) use ($stepMs) {
            $t['duration_bars'] = ($t['time_in'] !== null && $t['time_out'] !== null)
                ? (int) round(($t['time_out'] - $t['time_in']) / $stepMs) : null;
            return $t;
        }, $trades);

        // v3.24.0 — "trader vs indicator agreed on gate 1 vs disagreed" row group
        // (§6 of the briefing): reuses backtestMetricsBlock() (backtest_engine.php,
        // unchanged -- stays gate1-agnostic, just applied twice more) against the SAME
        // $trades rows already carrying gate1_agree, same split-then-block pattern
        // backtestResultsMetrics() itself already uses for Long/Short. Added to the
        // response only when at least one trade actually has a non-null gate1_agree --
        // a strategy-less session, or one entirely pre-v3.24.0, renders nothing extra.
        // v3.25.0 — grouped by gate1_atr_mult (metrics.gate1_by_atr_mult, replacing the
        // old flat gate1_agreed/gate1_disagreed pair) so a session with orders at more
        // than one swing size never reports one combined number blending them — see
        // quickResultsSummary()'s identical reasoning just above in this file.
        $metrics = backtestResultsMetrics($trades, (float) $session['starting_balance']);
        $withGate1 = array_values(array_filter($trades, fn($t) => $t['gate1_agree'] !== null));
        if ($withGate1) {
            $byMult = [];
            foreach ($withGate1 as $t) {
                $key = $t['gate1_atr_mult'] !== null ? number_format($t['gate1_atr_mult'], 1) : 'unset';
                $byMult[$key][] = $t;
            }
            $metrics['gate1_by_atr_mult'] = [];
            foreach ($byMult as $key => $groupRows) {
                $metrics['gate1_by_atr_mult'][$key] = [
                    'atr_mult' => $key === 'unset' ? null : (float) $key,
                    'agreed' => backtestMetricsBlock(array_values(array_filter($groupRows, fn($t) => $t['gate1_agree'] === 1)), (float) $session['starting_balance']),
                    'disagreed' => backtestMetricsBlock(array_values(array_filter($groupRows, fn($t) => $t['gate1_agree'] === 0)), (float) $session['starting_balance']),
                ];
            }
        }

        jsonResponse([
            'session' => [
                'id' => (int) $session['id'],
                'session_name' => $session['session_name'],
                'symbol' => $session['blind_mode'] ? null : $session['symbol'],
                'replay_timeframe' => $session['replay_timeframe'],
                'status' => $session['status'],
                'start_time' => $session['blind_mode'] ? null : (int) $session['start_time'],
                'replay_cursor_ms' => (int) $session['replay_cursor_ms'],
                'starting_balance' => (float) $session['starting_balance'],
            ],
            'metrics' => $metrics,
            'trades' => $tradeList,
        ]);
    }

    /**
     * v3.20.6 — backs the setup form's Start Date prefill/min/max. Symbol-level
     * symbols.earliest_candle_ms (what ChartController::getSymbols() returns) isn't
     * enough here: it's not scoped to a timeframe, and it has no "latest" counterpart at
     * all, so the form previously had no source for either the correct per-timeframe
     * earliest date or a max bound. candle_sync (via backtestGetSyncState(), the same
     * function createSession() itself validates against) is the one place both numbers
     * actually live, per (symbol, timeframe).
     *
     * v3.20.9 — also returns default_start_time: DEFAULT_LEAD_IN_BARS candles after
     * earliest_open_time, not earliest_open_time itself. v3.20.6 defaulted the form to
     * the absolute earliest candle, and v3.20.8 added a 300-bar lead-in fetch on session
     * open — but the earliest candle that exists has, by definition, zero candles before
     * it, so a session anchored there can never have any lead-in no matter how correctly
     * the fetch logic runs (confirmed against the live deployed js/backtest.js directly,
     * not assumed — the v3.20.8 code was already there and already correct). The fix is
     * to stop defaulting to the pathological zero-lead-in point: default_start_time is
     * the real Nth candle counted from the earliest (LIMIT/OFFSET, immune to any gaps in
     * the series, not earliest_open_time + N*stepMs), or earliest_open_time itself if
     * fewer than DEFAULT_LEAD_IN_BARS candles exist at all for this pair. Leaving the
     * field blank still means the literal absolute earliest candle (createSession()'s own
     * documented v3.20.6 behavior, unchanged) — this only changes what the field is
     * *prefilled* with by default, a deliberate, narrower choice than also redefining
     * what a blank field means.
     */
    public function getSymbolRange() {
        $symbol = strtoupper(trim($_GET['symbol'] ?? ''));
        $timeframe = trim($_GET['timeframe'] ?? '');
        if (!in_array($timeframe, ['15m', '1H', '4H', '1D'], true)) jsonError('Invalid replay timeframe.');

        $sc = $this->db->prepare("SELECT symbol FROM symbols WHERE symbol=? AND enabled=1");
        $sc->execute([$symbol]);
        if (!$sc->fetch()) jsonError('Unknown or disabled symbol.');

        $sync = backtestGetSyncState($this->db, $symbol, $timeframe);
        $earliest = $sync['earliest_open_time'] !== null ? (int) $sync['earliest_open_time'] : null;
        $defaultStart = $earliest;
        if ($earliest !== null) {
            $nth = $this->db->prepare("SELECT open_time FROM candles WHERE symbol=? AND timeframe=? ORDER BY open_time ASC LIMIT 1 OFFSET ?");
            $nth->bindValue(1, $symbol);
            $nth->bindValue(2, $timeframe);
            $nth->bindValue(3, self::DEFAULT_LEAD_IN_BARS, PDO::PARAM_INT);
            $nth->execute();
            $nthOpenTime = $nth->fetchColumn();
            // fetchColumn() returns false, not null, when OFFSET exhausts the result set
            // (fewer than DEFAULT_LEAD_IN_BARS candles exist at all) -- $defaultStart
            // correctly stays at $earliest in that case, per the docblock above.
            if ($nthOpenTime !== false) $defaultStart = (int) $nthOpenTime;
        }
        jsonResponse([
            'earliest_open_time' => $earliest,
            'latest_open_time' => $sync['latest_open_time'] !== null ? (int) $sync['latest_open_time'] : null,
            'default_start_time' => $defaultStart,
        ]);
    }

    /**
     * Every challenge field is user-entered and fully custom (per the briefing — a
     * dropdown prefill on the frontend just copies numbers into these same inputs
     * before submit; nothing server-side ever reads challenges.* directly). The only
     * required linkage to real market data is symbol + replay_timeframe + a start date
     * that must land inside candle_sync's own recorded range for that pair.
     */
    public function createSession() {
        $d = jsonInput();

        $sessionName = trim((string) ($d['session_name'] ?? ''));
        if ($sessionName === '') jsonError('Session name is required.');
        if (strlen($sessionName) > 120) jsonError('Session name is too long (120 characters max).');

        $symbol = strtoupper(trim($d['symbol'] ?? ''));
        $timeframe = trim($d['replay_timeframe'] ?? '');
        if (!in_array($timeframe, ['15m', '1H', '4H', '1D'], true)) jsonError('Invalid replay timeframe.');

        $sc = $this->db->prepare("SELECT symbol FROM symbols WHERE symbol=? AND enabled=1");
        $sc->execute([$symbol]);
        if (!$sc->fetch()) jsonError('Unknown or disabled symbol.');

        $sync = backtestGetSyncState($this->db, $symbol, $timeframe);
        if ($sync['earliest_open_time'] === null) jsonError('This symbol/timeframe has not been backfilled yet.');

        // v3.20.6 fix: Start Date is optional -- an empty field means "start at the
        // earliest available candle," not an invalid date. Previously $startMs was left
        // null for a blank field and then rejected by the exact same range check used
        // for a real, out-of-range date, so leaving the field untouched (the common
        // case) always failed with a "must fall within ... history" error that made no
        // sense against nothing having been entered at all. The range check itself is
        // still required, unchanged, whenever a date actually IS given.
        $startDateRaw = trim((string) ($d['start_date'] ?? ''));
        if ($startDateRaw === '') {
            $startMs = (int) $sync['earliest_open_time'];
        } else {
            $startMs = strtotime($startDateRaw . ' 00:00:00 UTC') * 1000;
            if (!$startMs) jsonError('Invalid start date.');
            // v3.20.9 fix: this was comparing a UTC-midnight timestamp against
            // earliest_open_time/latest_open_time's own exact millisecond values, but a
            // real exchange candle's open_time is essentially never exactly midnight UTC
            // -- it opens whenever the underlying market/backfill actually starts, which
            // for BTCUSDT 1H is some specific hour on 2020-03-25, not 00:00:00 that day.
            // The setup form's own helper text and Start Date prefill are both calendar-
            // day truncations of that same timestamp (new Date(ms).toISOString().slice(0,
            // 10)) -- so the exact date the UI told the user to use (the earliest day
            // shown) was numerically *before* earliest_open_time and got rejected by its
            // own displayed lower bound. Confirmed by reading what the frontend actually
            // sends (a native <input type="date">'s .value is always plain YYYY-MM-DD,
            // never locale- or timezone-shaped -- that part of the original bug report
            // doesn't hold up) against what candle_sync actually stores, not assumed.
            // Comparing calendar days instead of raw milliseconds matches the granularity
            // a date picker can even express, and the snap-to-nearest-real-candle query
            // right below this block already resolves the sub-day gap correctly once a
            // valid calendar day is let through -- both bounds are inclusive, unchanged.
            $requestedDay = gmdate('Y-m-d', (int) ($startMs / 1000));
            $earliestDay = gmdate('Y-m-d', (int) ($sync['earliest_open_time'] / 1000));
            $latestDay = gmdate('Y-m-d', (int) ($sync['latest_open_time'] / 1000));
            if ($requestedDay < $earliestDay || $requestedDay > $latestDay) {
                jsonError("Start date must fall within this symbol/timeframe's available history ($earliestDay to $latestDay).");
            }
        }
        // Snap to the nearest real candle at/after the requested date — the user picks
        // a calendar day, not necessarily an exact bar timestamp.
        $firstBar = $this->db->prepare("SELECT open_time FROM candles WHERE symbol=? AND timeframe=? AND open_time >= ? ORDER BY open_time ASC LIMIT 1");
        $firstBar->execute([$symbol, $timeframe, $startMs]);
        $realStart = $firstBar->fetchColumn();
        if ($realStart === false) jsonError('No candle found at or after the requested start date.');

        $riskPct = num($d['risk_pct'] ?? 1);
        if ($riskPct <= 0 || $riskPct > 100) jsonError('Risk % must be between 0 and 100.');
        $feeRatePct = num($d['fee_rate_pct'] ?? self::DEFAULT_FEE_RATE_PCT);
        if ($feeRatePct < 0) jsonError('Fee rate cannot be negative.');

        // v3.22.0 — leverage/ladder/flat-risk. Invalid or omitted input falls back to a
        // sane coded default rather than rejecting the request outright — the same
        // treatment drawdown_type already gets a few lines below, for the same reason:
        // these are optional session-setup fields, not measurements where a silent
        // default would hide something real (contrast trades.session/r_multiple, where
        // NULL-means-unknown is the rule specifically because a wrong guess there would
        // misrepresent a fact about an actual trade).
        $defaultLeverage = (int) ($d['default_leverage'] ?? 5);
        if (!in_array($defaultLeverage, self::ALLOWED_LEVERAGES, true)) $defaultLeverage = 5;
        // Missing entirely -> 1 (flat), matching the DB column's own DEFAULT -- a
        // request that says nothing about risk mode gets the historically-existing
        // behavior. The setup form itself always sends an explicit value either way (its
        // own checkbox default determines what a NEW session actually gets day-to-day);
        // this branch only matters for a malformed/direct API call.
        $useFlatRisk = array_key_exists('use_flat_risk', $d) ? (!empty($d['use_flat_risk']) ? 1 : 0) : 1;
        $riskLadder = $this->validateRiskLadder($d['risk_ladder'] ?? null);

        $startingBalance = num($d['starting_balance'] ?? 0);
        if ($startingBalance <= 0) jsonError('Account size must be greater than 0.');
        $profitTargetPct = num($d['profit_target_pct'] ?? 0);
        $dailyDrawdownPct = num($d['daily_drawdown_pct'] ?? 0);
        $maxDrawdownPct = num($d['max_drawdown_pct'] ?? 0);
        if ($profitTargetPct <= 0 || $dailyDrawdownPct <= 0 || $maxDrawdownPct <= 0) {
            jsonError('Profit target %, daily drawdown % and max drawdown % must all be greater than 0.');
        }
        $drawdownType = in_array($d['drawdown_type'] ?? '', ['static', 'trailing'], true) ? $d['drawdown_type'] : 'static';
        $maxTradesPerDay = (isset($d['max_trades_per_day']) && $d['max_trades_per_day'] !== '') ? max(1, (int) $d['max_trades_per_day']) : null;
        $blindMode = !empty($d['blind_mode']) ? 1 : 0;

        // v3.23.0 — optional: a session with no strategy (or one that doesn't belong to
        // this user) behaves exactly as every pre-v3.23.0 session does, no checklist ever
        // shown. Falls back to NULL rather than rejecting the request, same treatment
        // default_leverage/drawdown_type already get above.
        $strategyId = validId($d['strategy_id'] ?? 0);
        if ($strategyId) {
            $ownsStrategy = $this->db->prepare("SELECT id FROM strategies WHERE id=? AND user_id=?");
            $ownsStrategy->execute([$strategyId, $this->uid]);
            if (!$ownsStrategy->fetch()) $strategyId = null;
        } else {
            $strategyId = null;
        }

        // v3.20.11 — cursor_step_tf records which timeframe replay_cursor_ms's own bar
        // came from (see the migration's own comment for why this is needed at all). The
        // very first bar a session ever shows is always at the session's own
        // replay_timeframe -- adaptive stepping only takes it finer than that later, via
        // advance()/rewind() explicitly updating this column alongside the cursor.
        $this->db->prepare(
            "INSERT INTO backtest_sessions
                (user_id, session_name, symbol, replay_timeframe, start_time, replay_cursor_ms, cursor_step_tf, risk_pct, fee_rate_pct,
                 default_leverage, risk_ladder_json, use_flat_risk, blind_mode,
                 starting_balance, profit_target_pct, daily_drawdown_pct, max_drawdown_pct, drawdown_type, max_trades_per_day, strategy_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            $this->uid, $sessionName, $symbol, $timeframe, (int) $realStart, (int) $realStart, $timeframe, $riskPct, $feeRatePct,
            $defaultLeverage, json_encode($riskLadder), $useFlatRisk, $blindMode,
            $startingBalance, $profitTargetPct, $dailyDrawdownPct, $maxDrawdownPct, $drawdownType, $maxTradesPerDay, $strategyId,
        ]);

        jsonResponse(['success' => true, 'id' => (int) $this->db->lastInsertId()]);
    }

    /**
     * v3.22.0 — normalizes/validates a risk-ladder payload from create_backtest_session,
     * falling back to self::DEFAULT_RISK_LADDER (not an error) on anything structurally
     * wrong — same "sane coded default for an optional setup field" policy createSession()
     * already applies to drawdown_type. Deliberately loose about individual tier values
     * (no cross-tier ordering/gap check) — same "MySQL validates well-formedness, not
     * shape" contract this whole column already carries; the engine that actually reads
     * these tiers (v3.22.2) is what will need a real value to look up against, not this
     * write path guaranteeing a perfectly-formed ladder in every edge case.
     */
    private function validateRiskLadder($raw): array {
        if (!is_array($raw) || count($raw) !== 3) return self::DEFAULT_RISK_LADDER;
        $out = [];
        foreach ($raw as $tier) {
            if (!is_array($tier) || !isset($tier['lower_pct']) || !isset($tier['risk_pct'])) return self::DEFAULT_RISK_LADDER;
            $lower = num($tier['lower_pct']);
            $risk = num($tier['risk_pct']);
            if ($lower < 0 || $lower > 100 || $risk <= 0 || $risk > 100) return self::DEFAULT_RISK_LADDER;
            $upperRaw = $tier['upper_pct'] ?? null;
            $upper = ($upperRaw === null || $upperRaw === '') ? null : num($upperRaw);
            if ($upper !== null && ($upper < 0 || $upper > 100)) return self::DEFAULT_RISK_LADDER;
            $out[] = ['lower_pct' => $lower, 'upper_pct' => $upper, 'risk_pct' => $risk];
        }
        return $out;
    }

    // ── REPLAY DATA (no-lookahead) ───────────────────────────

    /**
     * The one rule this whole method exists to enforce: never return a candle whose
     * open_time is later than the session's own no-lookahead ceiling, no matter what a
     * client's `before`/`limit`/`timeframe` params ask for. The browser is never trusted
     * to hide future data on its own, on any timeframe.
     *
     * v3.20.11 — the ceiling is now `replay_cursor_ms + stepMs(cursor_step_tf)`, not
     * `+ stepMs(replay_timeframe)`. Adaptive stepping means the session's clock can move
     * in a FINER unit than its own nominal replay_timeframe whenever the user is viewing
     * a finer display timeframe (see advance()/rewind()'s resolveStepTimeframe()) —
     * cursor_step_tf records which resolution the most recently revealed bar actually
     * came from, and the ceiling has to be computed from THAT, not the session's fixed
     * label, or a finer step would either over-reveal (ceiling too generous) or
     * under-reveal (ceiling too tight) depending on which way the mismatch ran.
     *
     * Whether the CURRENTLY DISPLAYED timeframe's own bar (the one containing the
     * cursor) needs synthesizing is now a direct question — does the ceiling fall
     * strictly before that bar's own end? — rather than a proxy comparison between two
     * timeframes' durations (v3.20.10's `displayStepMs <= replayStepMs`), because
     * cursor_step_tf can now be finer than replay_timeframe while the display timeframe
     * sits anywhere relative to either of them. If the bar is only partially revealed,
     * it's synthesized from real, already-revealed 15m candles (the finest timeframe
     * this app tracks, always safe and always available wherever coarser data is) via
     * backtestAggregateCandles() — the stored series at the DISPLAY timeframe itself
     * would hold the real, complete FUTURE candle for that same window.
     */
    public function getCandles() {
        $id = validId($_GET['session_id'] ?? 0);
        if (!$id) jsonError('Invalid session id.');
        $session = $this->loadSession($id);

        $cursorStepMs = backtestTimeframeStepMs($session['cursor_step_tf']);
        // Exclusive `before` semantics -- +cursorStepMs makes the most recently revealed
        // bar itself includable.
        $ceiling = (int) $session['replay_cursor_ms'] + $cursorStepMs;

        $displayTf = trim($_GET['timeframe'] ?? '');
        if ($displayTf === '') $displayTf = $session['replay_timeframe'];
        if (!in_array($displayTf, ['15m', '1H', '4H', '1D'], true)) jsonError('Invalid display timeframe.');
        $displayStepMs = backtestTimeframeStepMs($displayTf);

        $limit = isset($_GET['limit']) ? max(1, min(2000, (int) $_GET['limit'])) : 500;
        $before = isset($_GET['before']) && $_GET['before'] !== '' ? (int) $_GET['before'] : null;

        // UTC-epoch-aligned start/end of the display-timeframe bar the cursor currently
        // sits inside (real exchange kline data is always epoch-aligned, e.g. 4H bars
        // open at 00:00/04:00/08:00 UTC etc. — never an arbitrary offset).
        $alignedStart = intdiv((int) $session['replay_cursor_ms'], $displayStepMs) * $displayStepMs;
        $barEnd = $alignedStart + $displayStepMs;
        $needsSynthesis = $ceiling < $barEnd;

        if (!$needsSynthesis) {
            $effectiveBefore = $before !== null ? min($before, $ceiling) : $ceiling;
            $rows = $this->fetchStoredCandles($session['symbol'], $displayTf, $effectiveBefore, $limit);
        } else {
            $olderCeiling = $before !== null ? min($before, $alignedStart) : $alignedStart;
            // The synthesized in-progress bar only belongs on the page that's actually
            // at the "live edge" of the replay -- a request paginating further back into
            // pure history ($before at or before $alignedStart) is asking for older,
            // fully-elapsed bars only, and gets exactly that with no synthetic bar
            // appended, exactly like every other page of this same scroll-back query.
            $includePartial = ($before === null || $before > $alignedStart);
            $olderLimit = $includePartial ? max(1, $limit - 1) : $limit;
            $rows = $this->fetchStoredCandles($session['symbol'], $displayTf, $olderCeiling, $olderLimit);

            if ($includePartial) {
                $elapsed = $this->db->prepare("SELECT open_time, open, high, low, close, volume FROM candles WHERE symbol=? AND timeframe='15m' AND open_time >= ? AND open_time < ? ORDER BY open_time ASC");
                $elapsed->bindValue(1, $session['symbol']);
                $elapsed->bindValue(2, $alignedStart, PDO::PARAM_INT);
                $elapsed->bindValue(3, $ceiling, PDO::PARAM_INT);
                $elapsed->execute();
                $partial = backtestAggregateCandles($elapsed->fetchAll());
                if ($partial !== null) $rows[] = $partial;
            }
        }

        jsonResponse([
            'candles' => array_map(fn($r) => [
                'time' => (int) $r['open_time'], 'open' => (float) $r['open'], 'high' => (float) $r['high'],
                'low' => (float) $r['low'], 'close' => (float) $r['close'], 'volume' => (float) $r['volume'],
            ], $rows),
            'replay_cursor_ms' => (int) $session['replay_cursor_ms'],
            'timeframe' => $displayTf,
        ]);
    }

    /** Real, stored candles at $timeframe strictly before $before, most-recent $limit of
     *  them, ascending. Shared by both branches of getCandles() -- the only difference
     *  between them is what $before/$limit/$timeframe are computed as. */
    private function fetchStoredCandles(string $symbol, string $timeframe, int $before, int $limit): array {
        $s = $this->db->prepare("SELECT open_time, open, high, low, close, volume FROM candles WHERE symbol=? AND timeframe=? AND open_time < ? ORDER BY open_time DESC LIMIT ?");
        $s->bindValue(1, $symbol);
        $s->bindValue(2, $timeframe);
        $s->bindValue(3, $before, PDO::PARAM_INT);
        $s->bindValue(4, $limit, PDO::PARAM_INT);
        $s->execute();
        return array_reverse($s->fetchAll());
    }

    // ── REPLAY ADVANCE ───────────────────────────────────────

    /**
     * v3.20.11 — resolves what ONE click of Next Bar/Prev Bar/Play actually advances by:
     * the FINER of (whatever the client says it's currently viewing, the session's own
     * fixed replay_timeframe). Viewing 15m while replaying a nominally 1H session steps
     * 15 minutes at a time (finer than the session's own label — the whole point of this
     * release: "the 4H candle must be seen developing, never appearing whole" applies
     * symmetrically to entry timing on a finer view too). Viewing 4H/1D while replaying
     * 1H still only steps 1H at a time — going COARSER than the session's own
     * replay_timeframe in one click was never a real feature to begin with (that's just
     * "view a bigger picture," handled entirely by getCandles()'s own display-timeframe
     * synthesis) and isn't how a prop-firm challenge's own timeframe is meant to be sped
     * past. No display timeframe given at all falls back to the session's own
     * replay_timeframe, matching pre-v3.20.11 behavior exactly.
     */
    private function resolveStepTimeframe(array $session, $requestedDisplayTf): string {
        $replayTf = $session['replay_timeframe'];
        $displayTf = trim((string) ($requestedDisplayTf ?? ''));
        if ($displayTf === '') return $replayTf;
        if (!in_array($displayTf, ['15m', '1H', '4H', '1D'], true)) jsonError('Invalid display timeframe.');
        return backtestTimeframeStepMs($displayTf) < backtestTimeframeStepMs($replayTf) ? $displayTf : $replayTf;
    }

    /**
     * v3.20.11 — "Jump to Latest" is removed (a replay whose cursor is already the
     * latest visible point has nothing to jump to); this is Next Bar only now, always
     * exactly one step at whatever resolveStepTimeframe() resolves to for this click.
     * cursor_step_tf is updated alongside replay_cursor_ms every time, so
     * get_backtest_candles' own no-lookahead ceiling always knows which resolution the
     * bar just revealed actually came from (see that method's own docblock).
     */
    public function advance() {
        $d = jsonInput();
        $id = validId($d['session_id'] ?? 0);
        if (!$id) jsonError('Invalid session id.');
        $session = $this->loadSession($id);
        if ($session['status'] !== 'active') jsonError('This session is already ' . $session['status'] . ' — nothing further to replay.');

        $stepTf = $this->resolveStepTimeframe($session, $d['display_timeframe'] ?? null);

        $nextBar = $this->db->prepare("SELECT open_time, open, high, low, close, volume FROM candles WHERE symbol=? AND timeframe=? AND open_time > ? ORDER BY open_time ASC LIMIT 1");
        $nextBar->bindValue(1, $session['symbol']);
        $nextBar->bindValue(2, $stepTf);
        $nextBar->bindValue(3, (int) $session['replay_cursor_ms'], PDO::PARAM_INT);
        $nextBar->execute();
        $bar = $nextBar->fetch();

        if (!$bar) {
            // v3.22.3 Fix D — this branch used to omit open_positions/pending_orders
            // entirely. js/backtest.js's own renderOpenPositions(res.open_positions ||
            // []) treats a missing key exactly like an empty list, so the moment replay
            // reached the end of available history (every subsequent Next Bar/Play tick
            // after that point hits this branch), the Open Positions panel was silently
            // wiped even though the session's own two open longs were still open -- this
            // is the live report's actual root cause ("Open Positions says None" while
            // equity still showed a floating figure from the session object, which THIS
            // branch did keep correct). Now returns the exact same shape the normal
            // branch below does, just with nothing new having happened.
            $noAdvanceState = $this->computeSessionState($session, $this->currentBar($session));
            jsonResponse([
                'success' => true, 'advanced' => 0,
                'session' => $this->sessionSummary($session, $noAdvanceState),
                'open_positions' => $noAdvanceState['open_positions'],
                'pending_orders' => $this->getPendingOrders($id),
                'closed_trades' => $this->getRecentClosedTrades($id),
                'step_timeframe' => $stepTf,
            ]);
            return;
        }
        $bar['open_time'] = (int) $bar['open_time'];

        $events = $this->evaluateBar($session, $bar);

        $this->db->prepare("UPDATE backtest_sessions SET replay_cursor_ms=?, cursor_step_tf=? WHERE id=?")->execute([$bar['open_time'], $stepTf, $session['id']]);
        $session['replay_cursor_ms'] = $bar['open_time'];
        $session['cursor_step_tf'] = $stepTf;

        $state = $this->computeSessionState($session, $bar);
        if ($this->checkChallengeRules($session, $state, $bar)) {
            $session['status'] = 'failed';
        } elseif ($this->checkProfitTarget($session, $state, $bar)) {
            $session['status'] = 'passed';
        }

        $session = $this->loadSession($id); // re-read: status/fail/pass columns may have just changed
        $finalState = $this->computeSessionState($session, $bar);

        jsonResponse([
            'success' => true,
            'advanced' => 1,
            'last_bar_time' => $bar['open_time'],
            'events' => $events,
            'session' => $this->sessionSummary($session, $finalState),
            'open_positions' => $finalState['open_positions'],
            'pending_orders' => $this->getPendingOrders($id),
            'closed_trades' => $this->getRecentClosedTrades($id),
            'step_timeframe' => $stepTf,
        ]);
    }

    /**
     * v3.20.10 — Prev Bar. Steps replay_cursor_ms back exactly one bar at
     * resolveStepTimeframe()'s own resolution (v3.20.11 — the same adaptive step
     * advance() uses; a display_timeframe finer than the session's replay_timeframe
     * steps back that finer amount, never coarser than replay_timeframe) and undoes
     * everything that happened strictly after the new cursor, so stale P&L can never
     * survive a rewind:
     *   - a trade OPENED after the new cursor never happened from this point of view —
     *     flagged backtest_rewound=1 (excluded from every equity/stats query in this
     *     controller), never deleted, per the requirement that it stay visible in the log.
     *   - a trade opened BEFORE the new cursor but closed AFTER it is reopened: its close
     *     is undone (result back to 'Open', exit fields cleared), its entry is left
     *     exactly as it was. Its fee is recomputed to entry-only via backtestFee() (a
     *     pure function of entry_price/lot_size/fee_rate_pct) rather than "subtracted"
     *     from the stored combined total — settleTrade() overwrites `fees` with
     *     entry+exit combined and there is no separate stored entry-only column, but the
     *     fee formula is deterministic, so recomputing it returns exactly what was
     *     originally charged at fill time.
     *   - a pending order PLACED after the new cursor never existed from this point of
     *     view either — deleted outright (unlike a trade, an order that never filled has
     *     no execution facts of its own worth preserving in a log).
     *   - a pending order that FILLED after the new cursor (i.e. its trade is one of the
     *     ones just flagged rewound) returns to status='pending', trade_id=NULL — the
     *     fill itself is exactly the kind of "thing that happened after the cursor" this
     *     whole method undoes.
     *   - session status/pass/fail rolls back to 'active' if the bar that set it is now
     *     after the new cursor.
     * rewind_count accumulates how many trade OUTCOMES were actually undone (fully
     * rewound + reopened-from-closed), not how many times this endpoint was called — a
     * step back into empty history doesn't move the count, so it stays a meaningful
     * measure of "how much has been erased," per the requirement.
     *
     * Two-phase confirm: with no {confirmed:true} in the body, this only ever COUNTS what
     * would be undone and reports it back without writing anything — the frontend uses
     * this to show "this will undo N trade(s)" before the user commits. A step back that
     * would undo nothing needs no confirmation and applies immediately.
     */
    public function rewind() {
        $d = jsonInput();
        $id = validId($d['session_id'] ?? 0);
        if (!$id) jsonError('Invalid session id.');
        $session = $this->loadSession($id);

        $stepTf = $this->resolveStepTimeframe($session, $d['display_timeframe'] ?? null);
        $stepMs = backtestTimeframeStepMs($stepTf);
        $newCursorMs = (int) $session['replay_cursor_ms'] - $stepMs;

        // Snap to a real candle at the step's own resolution, same "the cursor always
        // sits on a real bar" principle createSession() itself already uses — a rewind
        // must never leave the cursor on an arbitrary timestamp between two actual bars.
        $prevBar = $this->db->prepare("SELECT open_time FROM candles WHERE symbol=? AND timeframe=? AND open_time <= ? ORDER BY open_time DESC LIMIT 1");
        $prevBar->execute([$session['symbol'], $stepTf, $newCursorMs]);
        $realNewCursor = $prevBar->fetchColumn();
        if ($realNewCursor === false || (int) $realNewCursor < (int) $session['start_time']) {
            jsonError('Already at the start of this session — nothing to step back to.');
        }
        $realNewCursor = (int) $realNewCursor;
        $newCursorDt = gmdate('Y-m-d H:i:s', (int) ($realNewCursor / 1000));

        $openedAfter = $this->db->prepare("SELECT id FROM trades WHERE backtest_session_id=? AND source='backtest' AND backtest_rewound=0 AND time_in > ?");
        $openedAfter->execute([$id, $newCursorDt]);
        $openedAfterIds = array_map('intval', array_column($openedAfter->fetchAll(), 'id'));

        $reopen = $this->db->prepare("SELECT * FROM trades WHERE backtest_session_id=? AND source='backtest' AND backtest_rewound=0 AND time_in <= ? AND time_out IS NOT NULL AND time_out > ?");
        $reopen->execute([$id, $newCursorDt, $newCursorDt]);
        $reopenRows = $reopen->fetchAll();

        $affected = count($openedAfterIds) + count($reopenRows);
        if (empty($d['confirmed']) && $affected > 0) {
            jsonResponse(['confirm_required' => true, 'trades_affected' => $affected]);
            return;
        }

        if ($openedAfterIds) {
            $in = implode(',', array_fill(0, count($openedAfterIds), '?'));
            $this->db->prepare("UPDATE trades SET backtest_rewound=1 WHERE id IN ($in)")->execute($openedAfterIds);
            $this->db->prepare("UPDATE backtest_pending_orders SET status='pending', trade_id=NULL WHERE trade_id IN ($in)")->execute($openedAfterIds);
        }
        foreach ($reopenRows as $t) {
            $entryFee = round(backtestFee((float) $t['lot_size'], (float) $t['entry_price'], (float) $session['fee_rate_pct']), 4);
            $this->db->prepare(
                "UPDATE trades SET result='Open', exit_price=NULL, time_out=NULL, fees=?, pnl=NULL, net_pnl=NULL, exit_reason=NULL, r_multiple=NULL, r_multiple_source=NULL WHERE id=?"
            )->execute([$entryFee, $t['id']]);
        }
        $this->db->prepare("DELETE FROM backtest_pending_orders WHERE session_id=? AND placed_at_bar_time > ?")->execute([$id, $realNewCursor]);

        $clearFail = $session['fail_bar_time'] !== null && (int) $session['fail_bar_time'] > $realNewCursor;
        $clearPass = $session['passed_at_bar_time'] !== null && (int) $session['passed_at_bar_time'] > $realNewCursor;
        if ($clearFail || $clearPass) {
            $this->db->prepare(
                "UPDATE backtest_sessions SET status='active', fail_reason=NULL, fail_bar_time=NULL, fail_equity=NULL, passed_at_bar_time=NULL, passed_trading_days=NULL, passed_trade_count=NULL WHERE id=?"
            )->execute([$id]);
        }
        $this->db->prepare("UPDATE backtest_sessions SET replay_cursor_ms=?, cursor_step_tf=?, rewind_count = rewind_count + ? WHERE id=?")->execute([$realNewCursor, $stepTf, $affected, $id]);

        $session = $this->loadSession($id);
        $state = $this->computeSessionState($session, $this->currentBar($session));
        jsonResponse([
            'success' => true,
            'trades_rewound' => $affected,
            'session' => $this->sessionSummary($session, $state),
            'open_positions' => $state['open_positions'],
            'pending_orders' => $this->getPendingOrders($id),
            'closed_trades' => $this->getRecentClosedTrades($id),
            'step_timeframe' => $stepTf,
        ]);
    }

    // ── ORDERS ───────────────────────────────────────────────

    public function placeOrder() {
        $d = jsonInput();
        $id = validId($d['session_id'] ?? 0);
        if (!$id) jsonError('Invalid session id.');
        $session = $this->loadSession($id);
        if ($session['status'] !== 'active') jsonError('This session is ' . $session['status'] . ' — no new orders can be placed.');

        // Blocks placing an order while viewing an earlier bar (view-only scrollback) —
        // the client must be looking at exactly the session's own current replay bar.
        $clientBarTime = isset($d['client_bar_time']) ? (int) $d['client_bar_time'] : null;
        if ($clientBarTime === null || $clientBarTime !== (int) $session['replay_cursor_ms']) {
            jsonError('You are viewing an earlier bar. Jump to the latest bar before placing an order.');
        }

        $type = in_array($d['type'] ?? '', ['market', 'limit'], true) ? $d['type'] : null;
        $direction = in_array($d['direction'] ?? '', ['Long', 'Short'], true) ? $d['direction'] : null;
        if (!$type || !$direction) jsonError('Order type and direction (Long/Short) are required.');

        // v3.22.3 Fix B — rounded server-side too (not just in the ticket's own display),
        // so a raw-float value from an older/unpatched client, or any other caller of
        // this endpoint, can never store an unrealistic 15-decimal price regardless of
        // what the UI happened to send.
        $stopLoss = backtestRoundPrice(num($d['stop_loss'] ?? 0));
        if ($stopLoss <= 0) jsonError('Stop loss is required for every backtest order.');
        $takeProfit = (isset($d['take_profit']) && $d['take_profit'] !== '') ? backtestRoundPrice(num($d['take_profit'])) : null;

        // v3.22.3 Fix F — a double-click (or a slow first response retried by the
        // browser) submitting the SAME ticket twice placed two identical market orders
        // on live (trades 132/134: same direction, same SL/TP, same bar) -- the trader
        // had no on-screen confirmation the first one had already gone through. Server-
        // side is the actual enforcement (the client-side disable-on-click below is only
        // the first line of defence, same "a real rule is never client-only" standing
        // practice this controller already applies to margin/liquidation); "same bar"
        // means this session's own current replay_cursor_ms (already confirmed to equal
        // $clientBarTime above), "within 5 seconds" is wall-clock, against created_at.
        $dupWindow = gmdate('Y-m-d H:i:s', time() - 5);
        if ($type === 'market') {
            $dup = $this->db->prepare(
                "SELECT id FROM trades WHERE backtest_session_id=? AND source='backtest' AND direction=? AND stop_loss=?
                   AND (take_profit <=> ?) AND created_at >= ? LIMIT 1"
            );
            $dup->execute([$id, $direction, $stopLoss, $takeProfit, $dupWindow]);
        } else {
            $limitPriceForDupCheck = backtestRoundPrice(num($d['limit_price'] ?? 0));
            $dup = $this->db->prepare(
                "SELECT id FROM backtest_pending_orders WHERE session_id=? AND direction=? AND limit_price=? AND stop_loss=?
                   AND (take_profit <=> ?) AND created_at >= ? LIMIT 1"
            );
            $dup->execute([$id, $direction, $limitPriceForDupCheck, $stopLoss, $takeProfit, $dupWindow]);
        }
        if ($dup->fetch()) jsonError('Duplicate order ignored.');

        // v3.22.1 — the order ticket lets both be edited per order; each falls back to
        // the session's own default rather than rejecting the request when omitted or
        // invalid, so the plain New Order sidebar panel (which may not send either) keeps
        // working exactly as before this release.
        $leverage = (int) ($d['leverage'] ?? $session['default_leverage']);
        if (!in_array($leverage, self::ALLOWED_LEVERAGES, true)) $leverage = (int) $session['default_leverage'];
        $riskPct = num($d['risk_pct'] ?? $session['risk_pct']);
        if ($riskPct <= 0 || $riskPct > 100) $riskPct = (float) $session['risk_pct'];

        // v3.23.0 — the pre-order checklist's own aggregate answer (1 = every active gate
        // variable was checked, 0 = the trader overrode with at least one unchecked).
        // Never validated/enforced beyond this coercion — the indicator this feeds (a
        // later release) never blocks, same non-blocking principle the off-ladder risk
        // note already applies elsewhere in this controller. NULL (no strategy/no gate
        // variables, or simply omitted by an older client) passes through unchanged.
        $gatesPassed = null;
        if (array_key_exists('gates_passed', $d) && $d['gates_passed'] !== null) {
            $gatesPassed = !empty($d['gates_passed']) ? 1 : 0;
        }

        // v3.24.0 — the FSA Gate 1 engine's own state (-2..2) at order time, sent on
        // EVERY order regardless of whether any checklist UI appeared (the client-side
        // engine, app/js/structure-gate1.js, runs continuously on the chart independent
        // of strategy_id) — never validated beyond this coercion, same non-blocking
        // principle as gates_passed. gate1Agree is only ever non-null when the checklist
        // actually opened and showed its own dedicated Gate 1 row (js/backtest.js::
        // btOpenChecklist()); both pass straight through otherwise.
        $gate1AutoState = null;
        if (array_key_exists('gate1_auto_state', $d) && $d['gate1_auto_state'] !== null) {
            $gate1AutoState = max(-2, min(2, (int) $d['gate1_auto_state']));
        }
        $gate1Agree = null;
        if (array_key_exists('gate1_agree', $d) && $d['gate1_agree'] !== null) {
            $gate1Agree = !empty($d['gate1_agree']) ? 1 : 0;
        }

        // v3.25.0 — the swing-size (ATR multiplier) the client's engine was actually
        // running with at order time (js/backtest.js's gate1Settings.atrMult, user- and
        // session-settable via the Inputs tab). Never validated against the dialog's own
        // 0.5-10 range here — same non-blocking "coerce, don't reject" treatment every
        // other gate1_* field already gets; an out-of-range or malformed value just
        // means an older/tampered client, not something worth failing the whole order
        // over. NULL (an older client that predates this field) passes straight through.
        $gate1AtrMult = null;
        if (array_key_exists('gate1_atr_mult', $d) && $d['gate1_atr_mult'] !== null && is_numeric($d['gate1_atr_mult'])) {
            $gate1AtrMult = round((float) $d['gate1_atr_mult'], 1);
        }

        $state = $this->computeSessionState($session);
        $limits = $this->checkTradeLimits($session, $state, $session['replay_cursor_ms']);
        if ($limits['blocked']) jsonError($limits['reason']);

        $currentBar = $this->currentBar($session);
        if (!$currentBar) jsonError('No candle data at the current replay position.');

        if ($type === 'market') {
            $entryPrice = (float) $currentBar['close'];
            if ($direction === 'Long' && $stopLoss >= $entryPrice) jsonError('For a Long, stop loss must be below entry.');
            if ($direction === 'Short' && $stopLoss <= $entryPrice) jsonError('For a Short, stop loss must be above entry.');
            $this->checkMarginAndLiquidation($session, $direction, $entryPrice, $stopLoss, $riskPct, $leverage, $state['equity']);
            // v3.22.10 — a market order fills on the same bar it's placed, so "the tier
            // at placement" and "the tier right now" are the same state — no historical
            // re-derivation needed (that's only for a limit order sitting pending across
            // bars/days, see evaluateBar()'s own call site below).
            $plannedRiskPct = $state['ladder_risk_pct'] ?? (float) $session['risk_pct'];
            [$tradeId, $lotSize] = $this->fillPosition($session, $direction, $entryPrice, $stopLoss, $takeProfit, $riskPct, $leverage, $state['equity'], $currentBar['open_time'], $plannedRiskPct, $state['start_of_day_equity'], $gatesPassed, $gate1AutoState, $gate1Agree, $gate1AtrMult);
            jsonResponse(['success' => true, 'filled' => true, 'entry_price' => $entryPrice, 'lot_size' => $lotSize, 'direction' => $direction, 'trade_id' => $tradeId]);
        } else {
            $limitPrice = backtestRoundPrice(num($d['limit_price'] ?? 0));
            if ($limitPrice <= 0) jsonError('Limit price is required for a limit order.');
            // v3.22.4 — a marketable limit: a Long limit placed AT OR ABOVE the current
            // close (or a Short at/below it) is already through the market the instant
            // it's placed, and a real exchange fills it immediately at the market, not at
            // the stated limit price. Confirmed on live (session 6, order #1/trade #126):
            // a Long limit at 6902.39 placed against a bar that went on to trade
            // 6591.5-6666 filled at 6902.39 once touched -- backtestCheckSlTp()'s own
            // touched = low <= limit doesn't care WHY it was touched, so a limit sitting
            // far above the whole bar's range still "touched" the moment price rose
            // through it, and filled at the stale, far-too-high limit price instead of
            // wherever the market actually was. Rejected here, at placement, rather than
            // silently reinterpreted as a market order -- the trader typed a specific
            // number expecting it to mean something; silently ignoring it would be its
            // own surprise. backtestLimitFillPrice() below is the separate safety net for
            // an order that was NOT marketable when placed but becomes so later (price
            // gaps through it before the next bar touches it) -- this check can only ever
            // catch the at-placement case.
            if ($direction === 'Long' && $limitPrice >= $currentBar['close']) {
                jsonError('A Long limit above the market fills immediately. Use Market.');
            }
            if ($direction === 'Short' && $limitPrice <= $currentBar['close']) {
                jsonError('A Short limit below the market fills immediately. Use Market.');
            }
            if ($direction === 'Long' && $stopLoss >= $limitPrice) jsonError('For a Long, stop loss must be below the limit price.');
            if ($direction === 'Short' && $stopLoss <= $limitPrice) jsonError('For a Short, stop loss must be above the limit price.');
            $this->checkMarginAndLiquidation($session, $direction, $limitPrice, $stopLoss, $riskPct, $leverage, $state['equity']);
            $this->db->prepare(
                "INSERT INTO backtest_pending_orders (session_id, direction, limit_price, stop_loss, take_profit, risk_pct, leverage, placed_at_bar_time, gates_passed, gate1_auto_state, gate1_agree, gate1_atr_mult)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?)"
            )->execute([$session['id'], $direction, $limitPrice, $stopLoss, $takeProfit, $riskPct, $leverage, $currentBar['open_time'], $gatesPassed, $gate1AutoState, $gate1Agree, $gate1AtrMult]);
            jsonResponse(['success' => true, 'filled' => false, 'pending_order_id' => (int) $this->db->lastInsertId()]);
        }
    }

    /** ON DELETE CASCADE on both fk_bpo_session and fk_trades_backtest_session
     *  (2026_09_25_0001) means a plain delete here also removes this session's pending
     *  orders and its simulated trades rows -- nothing left behind to leak into a real
     *  challenge's trade log, and no separate cleanup query needed. */
    public function deleteSession() {
        $d = jsonInput();
        $id = validId($d['id'] ?? 0);
        if (!$id) jsonError('Invalid session id.');
        $this->loadSession($id); // 404s if it doesn't exist or isn't this user's
        $this->db->prepare("DELETE FROM backtest_sessions WHERE id=? AND user_id=?")->execute([$id, $this->uid]);
        jsonResponse(['success' => true]);
    }

    public function cancelOrder() {
        $d = jsonInput();
        $orderId = validId($d['order_id'] ?? 0);
        if (!$orderId) jsonError('Invalid order id.');
        $o = $this->db->prepare("SELECT bpo.id, bpo.status FROM backtest_pending_orders bpo JOIN backtest_sessions bs ON bs.id=bpo.session_id WHERE bpo.id=? AND bs.user_id=?");
        $o->execute([$orderId, $this->uid]);
        $row = $o->fetch();
        if (!$row) jsonError('Order not found.');
        if ($row['status'] !== 'pending') jsonError('Only a still-pending order can be cancelled.');
        $this->db->prepare("UPDATE backtest_pending_orders SET status='cancelled' WHERE id=?")->execute([$orderId]);
        jsonResponse(['success' => true]);
    }

    public function closePosition() {
        $d = jsonInput();
        $tradeId = validId($d['trade_id'] ?? 0);
        if (!$tradeId) jsonError('Invalid trade id.');
        $t = $this->db->prepare("SELECT * FROM trades WHERE id=? AND user_id=? AND source='backtest' AND backtest_rewound=0");
        $t->execute([$tradeId, $this->uid]);
        $trade = $t->fetch();
        if (!$trade) jsonError('Backtest trade not found.');
        if ($trade['result'] !== 'Open') jsonError('This position is already closed.');

        $session = $this->loadSession((int) $trade['backtest_session_id']);
        $currentBar = $this->currentBar($session);
        if (!$currentBar) jsonError('No candle data at the current replay position.');

        [$net, $rMultiple] = $this->settleTrade($trade, (float) $currentBar['close'], 'Manual Closing', (float) $session['fee_rate_pct'], $currentBar['open_time']);
        jsonResponse(['success' => true, 'net_pnl' => $net, 'r_multiple' => $rMultiple]);
    }

    // ── INTERNALS ────────────────────────────────────────────

    private function loadSession(int $id): array {
        $s = $this->db->prepare("SELECT * FROM backtest_sessions WHERE id=? AND user_id=?");
        $s->execute([$id, $this->uid]);
        $row = $s->fetch();
        if (!$row) jsonError('Backtest session not found.');
        return $row;
    }

    /** The market-fill/close price at exactly the current cursor position.
     *
     *  v3.22.3 Fix D — reads the candle at `cursor_step_tf` (whichever resolution the
     *  cursor's own last step actually moved at), not a hardcoded '15m'. Querying 15m
     *  unconditionally was itself the root cause of a live mismatch: a Market order's
     *  fill used the exact-cursor 15m sub-candle's close (e.g. 7140, the first 15
     *  minutes of an hourly bar), while the ticket's own "entry" preview reads
     *  chartState's last DISPLAYED candle's close (e.g. 7166, the full 1H bar) --
     *  two different numbers for what the trader was told was "the current price," with
     *  no way to predict which one a submitted order would actually use. cursor_step_tf
     *  always has a real candle at exactly this timestamp (it's literally the bar
     *  advance()/rewind() last moved the cursor to), so this query can never find
     *  nothing the old 15m-everywhere assumption was written to guard against. */
    private function currentBar(array $session): ?array {
        $s = $this->db->prepare("SELECT open_time, open, high, low, close, volume FROM candles WHERE symbol=? AND timeframe=? AND open_time=?");
        $s->execute([$session['symbol'], $session['cursor_step_tf'], $session['replay_cursor_ms']]);
        $row = $s->fetch();
        if (!$row) return null;
        $row['open_time'] = (int) $row['open_time'];
        foreach (['open', 'high', 'low', 'close', 'volume'] as $f) $row[$f] = (float) $row[$f];
        return $row;
    }

    private function getPendingOrders(int $sessionId): array {
        $s = $this->db->prepare("SELECT * FROM backtest_pending_orders WHERE session_id=? AND status='pending' ORDER BY placed_at_bar_time DESC");
        $s->execute([$sessionId]);
        return $s->fetchAll();
    }

    /** v3.22.3 Part C — the closed trades the chart draws a faint entry/exit-arrow +
     *  R-multiple marker for. Capped at 50, most recent first: a long-running session's
     *  full history has no bound otherwise, and the chart only ever needs markers for
     *  whatever's within the currently-loaded candle window anyway. Excludes
     *  backtest_rewound rows -- same exclusion every other query in this controller
     *  already applies, and a rewound trade's marker shouldn't still be sitting on the
     *  chart after the rewind that undid it. Relies on Fix E's corrected settleTrade()
     *  for time_out to actually be the exit bar's own time, not wall-clock "now" -- a
     *  pre-repair time_out would place every marker off at the literal edge of the chart. */
    private function getRecentClosedTrades(int $sessionId): array {
        $s = $this->db->prepare(
            "SELECT id, direction, entry_price, exit_price, time_in, time_out, r_multiple, exit_reason, net_pnl
             FROM trades WHERE backtest_session_id=? AND source='backtest' AND backtest_rewound=0
               AND result IN ('Win','Loss','Break Even')
             ORDER BY time_out DESC LIMIT 50"
        );
        $s->execute([$sessionId]);
        return array_map(function ($t) {
            return [
                'id' => (int) $t['id'],
                'direction' => $t['direction'],
                'entry_price' => (float) $t['entry_price'],
                'exit_price' => (float) $t['exit_price'],
                'time_in' => strtotime($t['time_in']) * 1000,
                'time_out' => strtotime($t['time_out']) * 1000,
                'r_multiple' => $t['r_multiple'] !== null ? (float) $t['r_multiple'] : null,
                'exit_reason' => $t['exit_reason'],
                'net_pnl' => (float) $t['net_pnl'],
            ];
        }, $s->fetchAll());
    }

    /**
     * One bar's worth of simulation: pending limit orders that just got touched fill
     * first (using their own limit_price as the fill — not the bar's open/close,
     * since a limit order fills exactly at its own price by definition), then every
     * currently-open position is checked for a stop-loss/take-profit touch on this
     * same bar. If a single bar's high/low range touches BOTH levels, stop-loss wins —
     * a deliberately conservative assumption (OHLC data alone cannot tell which was
     * touched first intrabar, and assuming the worse outcome never overstates a
     * backtest's performance the way assuming the better one could).
     */
    private function evaluateBar(array $session, array $bar): array {
        // PDO returns DECIMAL columns as strings by default -- PHP's <=/>= operators do
        // compare a numeric string against a float correctly, but casting explicitly
        // once here (rather than relying on that implicit conversion at every
        // comparison below) keeps every fill/SL/TP check unambiguous, matching how the
        // rest of this controller casts DB values explicitly everywhere else.
        $bar['open'] = (float) $bar['open'];
        $bar['high'] = (float) $bar['high'];
        $bar['low'] = (float) $bar['low'];
        $bar['close'] = (float) $bar['close'];

        $events = [];
        // v3.22.4 — trade id -> fill price for every position that fills on THIS bar
        // (below), so the open-positions loop further down can apply
        // backtestCheckSameBarFillTouch()'s own "beyond the fill price" rule to exactly
        // these trades instead of backtestCheckSlTp()'s full-bar-range assumption, which
        // is only valid for a position that was already open before this bar started.
        $filledThisBar = [];

        $pending = $this->getPendingOrders($session['id']);
        foreach ($pending as $order) {
            $limitPrice = (float) $order['limit_price'];
            $touched = $order['direction'] === 'Long' ? $bar['low'] <= $limitPrice : $bar['high'] >= $limitPrice;
            if (!$touched) continue;

            // v3.22.4 — fills at the better of the limit or this bar's own open, not the
            // limit verbatim: a limit that's become marketable (price gapped through it
            // before this bar even opened) fills at the market, exactly like a real
            // exchange -- see backtestLimitFillPrice()'s own docblock for the live bug
            // this replaces (a Long limit filling at a stale price far above the bar's
            // entire traded range).
            $fillPrice = backtestLimitFillPrice($order['direction'], $limitPrice, $bar['open']);

            $state = $this->computeSessionState($session, $bar);
            // v3.22.1 — the ORDER's own risk_pct/leverage (whatever was chosen in the
            // ticket at placement time), never the session's current defaults — a
            // limit order can sit pending for many bars, during which the session's own
            // defaults could in principle be nothing this trade was ever sized against.
            // v3.22.10 — "limit orders store the tier at placement": re-derived from this
            // order's own already-stored placed_at_bar_time, not the CURRENT $state above
            // (which is this bar's state, possibly a different day/tier by the time a
            // multi-bar-pending limit actually fills) — see ladderInfoAsOf()'s own doc
            // comment for why this needs no new column.
            $dayInfo = $this->ladderInfoAsOf($session, (int) $order['placed_at_bar_time']);
            $plannedRiskPct = $dayInfo['ladder_risk_pct'] ?? (float) $session['risk_pct'];
            [$tradeId, $lotSize] = $this->fillPosition(
                $session, $order['direction'], $fillPrice, (float) $order['stop_loss'],
                $order['take_profit'] !== null ? (float) $order['take_profit'] : null,
                (float) $order['risk_pct'], (int) $order['leverage'], $state['equity'], $bar['open_time'],
                $plannedRiskPct, $dayInfo['start_of_day_equity'],
                $order['gates_passed'] !== null ? (int) $order['gates_passed'] : null,
                $order['gate1_auto_state'] !== null ? (int) $order['gate1_auto_state'] : null,
                $order['gate1_agree'] !== null ? (int) $order['gate1_agree'] : null,
                $order['gate1_atr_mult'] !== null ? (float) $order['gate1_atr_mult'] : null
            );
            $this->db->prepare("UPDATE backtest_pending_orders SET status='filled', trade_id=? WHERE id=?")->execute([$tradeId, $order['id']]);
            $filledThisBar[$tradeId] = $fillPrice;
            // order_id (the PENDING order's own id, not the resulting trade's) lets the
            // client (js/backtest.js::btAdvance()) find whichever drawing was linked to
            // this order (linked_order_id) and flip it over to linked_trade_id now that
            // it's actually filled -- see btLinkDrawingToOrder()'s own docblock.
            $events[] = ['type' => 'limit_filled', 'trade_id' => $tradeId, 'order_id' => (int) $order['id'], 'price' => $fillPrice, 'lot_size' => $lotSize, 'direction' => $order['direction']];
        }

        $open = $this->db->prepare("SELECT * FROM trades WHERE backtest_session_id=? AND source='backtest' AND backtest_rewound=0 AND result='Open'");
        $open->execute([$session['id']]);
        foreach ($open->fetchAll() as $trade) {
            $tradeId = (int) $trade['id'];
            $stop = (float) $trade['stop_loss'];
            $target = $trade['take_profit'] !== null ? (float) $trade['take_profit'] : null;

            // v3.22.4 — a position that just filled THIS bar (above) uses the same-bar
            // rule instead of the normal full-bar-range check; every other open position
            // (filled on a prior bar, genuinely open for this bar's entire duration)
            // keeps the existing, unrestricted backtestCheckSlTp(). The two return
            // different shapes ([reason, exitPrice] vs a plain reason string) because
            // the same-bar path can exit at a price that's neither the stop nor the
            // target (the wrong-side-stop case closes AT THE FILL PRICE) -- handled as
            // two separate branches rather than normalizing both into one shape, so
            // neither path has to fake a value the other one doesn't actually have.
            if (isset($filledThisBar[$tradeId])) {
                $result = backtestCheckSameBarFillTouch($trade['direction'], $bar['high'], $bar['low'], $filledThisBar[$tradeId], $stop, $target);
                if ($result !== null) {
                    [$reason, $exitPrice] = $result;
                    $label = $reason === 'stop_loss' ? 'Stop Loss' : 'Take Profit';
                    [$net, $rMultiple] = $this->settleTrade($trade, $exitPrice, $label, (float) $session['fee_rate_pct'], $bar['open_time']);
                    $events[] = ['type' => $reason, 'trade_id' => $tradeId, 'price' => $exitPrice, 'net_pnl' => $net, 'r_multiple' => $rMultiple];
                }
            } else {
                $touch = backtestCheckSlTp($trade['direction'], $bar['high'], $bar['low'], $stop, $target);
                if ($touch === 'stop_loss') {
                    [$net, $rMultiple] = $this->settleTrade($trade, $stop, 'Stop Loss', (float) $session['fee_rate_pct'], $bar['open_time']);
                    $events[] = ['type' => 'stop_loss', 'trade_id' => $tradeId, 'price' => $stop, 'net_pnl' => $net, 'r_multiple' => $rMultiple];
                } elseif ($touch === 'take_profit') {
                    [$net, $rMultiple] = $this->settleTrade($trade, $target, 'Take Profit', (float) $session['fee_rate_pct'], $bar['open_time']);
                    $events[] = ['type' => 'take_profit', 'trade_id' => $tradeId, 'price' => $target, 'net_pnl' => $net, 'r_multiple' => $rMultiple];
                }
            }
        }

        return $events;
    }

    /** Opens a new backtest position: sizes it from risk % of current equity against
     *  the stop distance, charges the entry-side fee, writes it into `trades` exactly
     *  like a live import would (source='backtest' instead of 'import'/'manual').
     *
     *  v3.22.1 — riskPct/leverage are now explicit parameters, not always read from
     *  $session: a market order uses whatever the ticket actually submitted (already
     *  validated/defaulted by the caller), a limit order uses what was stored on the
     *  pending order at placement time (see evaluateBar()'s own call site) — neither is
     *  necessarily the session's CURRENT risk_pct/default_leverage by the time this
     *  actually runs. leverage/planned_margin are stored so the ticket's own "margin
     *  required" figure is reconstructable from the trade row afterward; planned_margin
     *  is reused (not a new column) per the original v3.22.0 briefing's own "reuse
     *  existing trades columns" instruction — see the migration's own doc comment.
     *
     *  v3.22.10 — $plannedRiskPct/$balanceAtDayStart are reused v3.15/v3.16 columns too
     *  (planned_risk_pct/balance_at_day_start), same "no new columns" instruction. Never
     *  blocks an off-ladder trade — $riskPct (whatever the order actually used) is always
     *  honoured as-is; $plannedRiskPct is recorded purely for the deviation figure, not
     *  compared against anything that could reject the order. */
    /** @return array{0:int,1:float} [tradeId, lotSize] -- lotSize is returned (not just
     *  the id) so callers can report a real fill confirmation ("Long 0.87 BTC filled @
     *  7140", v3.22.3 Fix F) without a second query or re-deriving the sizing math. */
    private function fillPosition(array $session, string $direction, float $entryPrice, float $stopLoss, ?float $takeProfit, float $riskPct, int $leverage, float $equity, int $barTime, float $plannedRiskPct, float $balanceAtDayStart, ?int $gatesPassed = null, ?int $gate1AutoState = null, ?int $gate1Agree = null, ?float $gate1AtrMult = null): array {
        $riskAmount = $equity * $riskPct / 100;
        $lotSize = backtestPositionSize($equity, $riskPct, $entryPrice, $stopLoss);
        $entryFee = round(backtestFee($lotSize, $entryPrice, (float) $session['fee_rate_pct']), 4);
        $marginUsed = round(backtestMarginRequired($lotSize * $entryPrice, $leverage), 2);
        $tradeDate = gmdate('Y-m-d', (int) ($barTime / 1000));
        $timeIn = gmdate('Y-m-d H:i:s', (int) ($barTime / 1000));
        $riskDeviationPct = $plannedRiskPct > 0 ? round(($riskPct - $plannedRiskPct) / $plannedRiskPct * 100, 2) : null;

        $this->db->prepare(
            "INSERT INTO trades
                (user_id, challenge_id, trade_date, time_in, pair, direction, entry_price, stop_loss, take_profit,
                 lot_size, fees, result, source, backtest_session_id, risk_amount, leverage, planned_margin,
                 planned_risk_pct, actual_risk_pct, balance_at_day_start, risk_deviation_pct, gates_passed,
                 gate1_auto_state, gate1_agree, gate1_atr_mult, r_multiple)
             VALUES (?,NULL,?,?,?,?,?,?,?,?,?,'Open','backtest',?,?,?,?,?,?,?,?,?,?,?,?,NULL)"
        )->execute([
            $this->uid, $tradeDate, $timeIn, $session['symbol'], $direction, $entryPrice, $stopLoss, $takeProfit,
            $lotSize, $entryFee, $session['id'], $riskAmount, $leverage, $marginUsed,
            $plannedRiskPct, $riskPct, $balanceAtDayStart, $riskDeviationPct, $gatesPassed,
            $gate1AutoState, $gate1Agree, $gate1AtrMult,
        ]);
        return [(int) $this->db->lastInsertId(), $lotSize];
    }

    /** v3.22.1 — the order ticket's own blocking rules, enforced server-side too (not
     *  just a frontend convenience — every other real validation rule in this
     *  controller already works this way, e.g. the side check just above this method's
     *  call sites). Rejects with the exact reason the ticket is meant to show:
     *  margin required exceeding available margin, or the estimated liquidation price
     *  sitting between entry and the stop (the stop could never realistically be hit).
     *  $entryPrice is the market fill price or the limit price, whichever the caller is
     *  actually validating — both share this one check. */
    private function checkMarginAndLiquidation(array $session, string $direction, float $entryPrice, float $stopLoss, float $riskPct, int $leverage, float $equity): void {
        $lotSize = backtestPositionSize($equity, $riskPct, $entryPrice, $stopLoss);
        $marginRequired = backtestMarginRequired($lotSize * $entryPrice, $leverage);
        $availableMargin = $equity - $this->marginInUse($session['id']);
        if ($marginRequired > $availableMargin) {
            jsonError(sprintf('Margin required ($%s) exceeds available margin ($%s).', number_format($marginRequired, 2), number_format(max(0, $availableMargin), 2)));
        }
        $liqPrice = backtestLiquidationPrice($direction, $entryPrice, $leverage);
        if (backtestLiquidationBeforeStop($direction, $liqPrice, $stopLoss)) {
            jsonError(sprintf('At %dx leverage, the estimated liquidation price (%s) sits before your stop — the stop could never realistically be hit. Lower leverage or widen the stop.', $leverage, number_format($liqPrice, 5)));
        }
    }

    /** Sum of planned_margin over this session's own currently-open backtest positions
     *  — same convention CalculatorController::getRiskStatus()'s own margin_in_use
     *  already uses for the live app (array_sum treats a NULL planned_margin as 0). */
    private function marginInUse(int $sessionId): float {
        $s = $this->db->prepare("SELECT planned_margin FROM trades WHERE backtest_session_id=? AND source='backtest' AND backtest_rewound=0 AND result='Open'");
        $s->execute([$sessionId]);
        return (float) array_sum(array_column($s->fetchAll(), 'planned_margin'));
    }

    /** Closes an open backtest position: applies the exit-side fee on top of whatever
     *  entry fee was already charged at fill time, computes gross/net P&L, and writes
     *  the resolved result — same net_pnl = pnl - fees formula this codebase already
     *  settled on for every other trade source (CLAUDE.md v3.18.1).
     *
     *  v3.22.3 Fix E — $exitBarTimeMs is the REPLAY bar's own open_time (UTC ms) that
     *  actually closed this trade, NOT wall-clock "now." The previous version wrote
     *  gmdate('Y-m-d H:i:s') here -- the real date this code happened to run, 2026-09-30
     *  for every trade closed that day regardless of which 2020 bar the SL/TP touch
     *  actually happened on. That broke rewind() outright: it reopens trades WHERE
     *  time_in <= cursor AND time_out > cursor, and with every closed trade's time_out
     *  stuck in the same wall-clock instant, ANY rewind to a cursor before "now" (i.e.
     *  every rewind, ever) satisfied time_out > cursor for EVERY already-closed trade
     *  opened before the new cursor, not just the ones actually closed after it --
     *  silently reopening the trader's entire closed trade history on the first rewind.
     *  Every caller now passes the exit bar's own time: the bar that triggered the SL/TP
     *  touch (evaluateBar()), the current replay cursor's bar for a manual close
     *  (closePosition()), or the failing bar for a forced close (failSession()). Returns
     *  [pnl, rMultiple] so callers that need to report a close (evaluateBar()'s own
     *  event list, for the "Trade closed: {+/-$} ({R})" toast) don't have to
     *  re-derive them from the now-stale $trade array afterward. */
    private function settleTrade(array $trade, float $exitPrice, string $exitReason, float $feeRatePct, int $exitBarTimeMs): array {
        $entry = (float) $trade['entry_price'];
        $lot = (float) $trade['lot_size'];
        $long = $trade['direction'] === 'Long';
        $pnl = round(backtestPnl($trade['direction'], $entry, $exitPrice, $lot), 4);
        $exitFee = round(backtestFee($lot, $exitPrice, $feeRatePct), 4);
        $totalFees = round((float) $trade['fees'] + $exitFee, 4);
        $net = round($pnl - $totalFees, 4);
        $result = $pnl > 0 ? 'Win' : ($pnl < 0 ? 'Loss' : 'Break Even');
        $riskPerUnit = abs($entry - (float) $trade['stop_loss']);
        $rMultiple = $riskPerUnit > 0 ? round(backtestPnl($trade['direction'], $entry, $exitPrice, 1) / $riskPerUnit, 4) : null;

        $this->db->prepare(
            "UPDATE trades SET time_out=?, exit_price=?, fees=?, pnl=?, net_pnl=?, result=?, exit_reason=?, r_multiple=?, r_multiple_source='recorded' WHERE id=?"
        )->execute([
            gmdate('Y-m-d H:i:s', (int) ($exitBarTimeMs / 1000)), $exitPrice, $totalFees, $pnl, $net, $result, $exitReason, $rMultiple, $trade['id'],
        ]);
        return [$net, $rMultiple];
    }

    /**
     * Derives everything the challenge panel and the rule checks need, fresh, from
     * `trades` — no stored equity/peak_equity column to drift (see this file's own
     * header comment and the migration's matching one). $markBar, when given, is used
     * to mark still-open positions to market for floating P&L; when omitted, open
     * positions are marked at their own entry price (zero floating P&L) — used only by
     * getSessions()' list view, which doesn't need a live mark, just a summary.
     */
    private function computeSessionState(array $session, ?array $markBar = null): array {
        $closed = $this->db->prepare("SELECT trade_date, net_pnl FROM trades WHERE backtest_session_id=? AND source='backtest' AND backtest_rewound=0 AND result IN ('Win','Loss','Break Even') ORDER BY time_out ASC, id ASC");
        $closed->execute([$session['id']]);
        $closedRows = $closed->fetchAll();

        // v3.22.10 — needed before the main accumulation loop below so that same loop can
        // capture start-of-day equity in one pass (see startOfDayEquityAndTier()'s own
        // doc comment for why this has to be the running total BEFORE today's first
        // trade, not today's OWN first trade's entry balance).
        $todayDate = $markBar ? gmdate('Y-m-d', (int) ($markBar['open_time'] / 1000)) : gmdate('Y-m-d', (int) ($session['replay_cursor_ms'] / 1000));

        $starting = (float) $session['starting_balance'];
        $running = $starting;
        $peak = $starting;
        $tradingDays = [];
        foreach ($closedRows as $row) {
            $running += (float) $row['net_pnl'];
            if ($running > $peak) $peak = $running;
            if ($row['trade_date']) $tradingDays[$row['trade_date']] = true;
        }
        $closedEquity = $running;
        $dayInfo = $this->startOfDayEquityAndTier($session, $closedRows, $todayDate);

        $open = $this->db->prepare("SELECT * FROM trades WHERE backtest_session_id=? AND source='backtest' AND backtest_rewound=0 AND result='Open'");
        $open->execute([$session['id']]);
        $openRows = $open->fetchAll();

        $floatingTotal = 0.0;
        $openPositions = [];
        foreach ($openRows as $t) {
            $mark = $markBar ? (float) $markBar['close'] : (float) $t['entry_price'];
            $long = $t['direction'] === 'Long';
            $gross = ($long ? ($mark - (float) $t['entry_price']) : ((float) $t['entry_price'] - $mark)) * (float) $t['lot_size'];
            $floating = round($gross - (float) $t['fees'], 4); // entry fee already paid; exit fee not yet known/charged
            $floatingTotal += $floating;
            $openPositions[] = [
                'id' => (int) $t['id'], 'direction' => $t['direction'], 'entry_price' => (float) $t['entry_price'],
                'stop_loss' => (float) $t['stop_loss'], 'take_profit' => $t['take_profit'] !== null ? (float) $t['take_profit'] : null,
                'lot_size' => (float) $t['lot_size'], 'floating_pnl' => $floating, 'mark_price' => $mark,
                // v3.22.1 — exposed so the order ticket can compute margin_in_use /
                // available_margin client-side (sum of planned_margin across these,
                // same convention CalculatorController::getRiskStatus() already uses
                // for the live app) without a dedicated endpoint, and so the running
                // trade display (v3.22.3) has fees-paid-so-far/leverage to show.
                'fees_paid' => (float) $t['fees'], 'leverage' => $t['leverage'] !== null ? (int) $t['leverage'] : null,
                'planned_margin' => $t['planned_margin'] !== null ? (float) $t['planned_margin'] : null,
                // v3.22.3 Part C — the fill bar's own time (UTC ms), so the running
                // trade display can draw its box from the actual fill bar to the
                // current cursor, not just a price/pnl snapshot with no left edge.
                'time_in' => strtotime($t['time_in']) * 1000,
            ];
        }
        if ($peak < $closedEquity + $floatingTotal) $peak = $closedEquity + $floatingTotal;

        $tradesToday = $this->db->prepare("SELECT COUNT(*) FROM trades WHERE backtest_session_id=? AND source='backtest' AND backtest_rewound=0 AND trade_date=?");
        $tradesToday->execute([$session['id'], $todayDate]);

        // Today's own realised change (from $closedRows, already fetched above — no
        // second query needed) plus any current floating P&L, shared by both the
        // daily-drawdown rule check and the challenge panel's own display figure, so
        // the two can never disagree about what "today's loss" actually is.
        $todayRealised = 0.0;
        foreach ($closedRows as $row) {
            if ($row['trade_date'] === $todayDate) $todayRealised += (float) $row['net_pnl'];
        }
        $todayChange = round($todayRealised + $floatingTotal, 2);

        return [
            'equity' => round($closedEquity + $floatingTotal, 2),
            'closed_equity' => round($closedEquity, 2),
            'floating_pnl' => round($floatingTotal, 2),
            'peak_equity' => round($peak, 2),
            'open_positions' => $openPositions,
            'trading_days' => count($tradingDays),
            'trade_count' => count($closedRows),
            'trades_today' => (int) $tradesToday->fetchColumn(),
            'today_date' => $todayDate,
            'today_change' => $todayChange,
            // v3.22.10 — start_of_day_equity excludes floating P&L (matching live since
            // v3.16.0); ladder_risk_pct is null whenever use_flat_risk=1.
            'start_of_day_equity' => $dayInfo['start_of_day_equity'],
            'ladder_risk_pct' => $dayInfo['ladder_risk_pct'],
        ];
    }

    /**
     * v3.22.10 — shared by computeSessionState() (the session's CURRENT state) and
     * ladderInfoAsOf() (a past moment, for a limit order's own placement-time tier): the
     * running equity total immediately BEFORE the first trade whose own trade_date equals
     * $todayDate (not today's own first trade's post-fill balance — the basis is what the
     * day STARTED with), or the full running total if nothing has closed on $todayDate
     * (yet, for the current-state caller; or at all, for a historical one). $closedRows
     * must already be ordered time_out ASC, id ASC, with whatever upper time bound the
     * caller wants already applied by its own query.
     */
    private function startOfDayEquityAndTier(array $session, array $closedRows, string $todayDate): array {
        $starting = (float) $session['starting_balance'];
        $running = $starting;
        $startOfDayEquity = $starting;
        $sawToday = false;
        foreach ($closedRows as $row) {
            if (!$sawToday && $row['trade_date'] === $todayDate) { $startOfDayEquity = $running; $sawToday = true; }
            $running += (float) $row['net_pnl'];
        }
        if (!$sawToday) $startOfDayEquity = $running;

        $ladderRiskPct = null;
        if (empty($session['use_flat_risk'])) {
            $tiers = $session['risk_ladder_json'] !== null
                ? (json_decode($session['risk_ladder_json'], true) ?: self::DEFAULT_RISK_LADDER)
                : self::DEFAULT_RISK_LADDER;
            $ladderRiskPct = backtestLadderTier($tiers, $startOfDayEquity, $starting);
        }
        return [
            'start_of_day_equity' => round($startOfDayEquity, 2),
            'ladder_risk_pct' => $ladderRiskPct !== null ? round($ladderRiskPct, 3) : null,
        ];
    }

    /**
     * v3.22.10 — "limit orders store the tier at placement and fill using the order's own
     * risk_pct, as today." backtest_pending_orders has no column to literally persist a
     * planned_risk_pct/balance_at_day_start at placement time (and this release adds
     * none — see the briefing's own "no schema change expected"), so this re-derives
     * exactly what those would have been AS OF the order's own already-stored
     * placed_at_bar_time, from the session's immutable closed-trade history up to that
     * point — the same "derive, don't store" rule this whole controller already lives by
     * for equity itself. Deterministic and always reproducible: placed_at_bar_time never
     * changes once an order exists, and a trade that closes AFTER it can't retroactively
     * change what the tier was AT that earlier moment.
     */
    private function ladderInfoAsOf(array $session, int $asOfBarTimeMs): array {
        $asOfDt = gmdate('Y-m-d H:i:s', (int) ($asOfBarTimeMs / 1000));
        $todayDate = gmdate('Y-m-d', (int) ($asOfBarTimeMs / 1000));
        $closed = $this->db->prepare(
            "SELECT trade_date, net_pnl FROM trades WHERE backtest_session_id=? AND source='backtest' AND backtest_rewound=0
               AND result IN ('Win','Loss','Break Even') AND time_out <= ? ORDER BY time_out ASC, id ASC"
        );
        $closed->execute([$session['id'], $asOfDt]);
        return $this->startOfDayEquityAndTier($session, $closed->fetchAll(), $todayDate);
    }

    /** Daily trade-count cap — a soft BLOCK on new entries, not a session failure, per
     *  the briefing's own distinction ("max trades per day blocks further entries"
     *  versus "the session is marked FAILED" for a drawdown breach). */
    private function checkTradeLimits(array $session, array $state, $barTime): array {
        if ($session['max_trades_per_day'] !== null && $state['trades_today'] >= (int) $session['max_trades_per_day']) {
            return ['blocked' => true, 'reason' => "Daily trade limit reached ({$state['trades_today']}/{$session['max_trades_per_day']}) for " . $state['today_date'] . '.'];
        }
        return ['blocked' => false, 'reason' => null];
    }

    /**
     * Drawdown rules — checked against TOTAL equity (closed + floating), matching how
     * a real funded account is actually liquidated on unrealized loss, not just on a
     * closed trade. Daily drawdown compares today's own realised+floating change
     * against starting_balance; max drawdown compares the account's distance below
     * starting_balance (static) or below its own peak (trailing) — same static/
     * trailing distinction this codebase already uses for real challenges
     * (helpers.php::staticDrawdownPct()), just evaluated against this session's own
     * simulated equity instead of a live challenge's current_balance. Returns true and
     * marks the session failed the instant either rule is breached; false otherwise.
     */
    private function checkChallengeRules(array $session, array $state, array $bar): bool {
        $starting = (float) $session['starting_balance'];

        // Daily drawdown: today's own net change (closed same-day trades + any current
        // floating loss) against the day's own allowance. $state['today_change'] is
        // computed once in computeSessionState() and shared here and in
        // sessionSummary()'s own daily_drawdown_used_pct, so the rule check and the
        // challenge panel's display figure can never disagree about what "today's
        // loss" means.
        $todayChange = $state['today_change'];
        $dailyAllowance = $starting * (float) $session['daily_drawdown_pct'] / 100;
        if (-$todayChange >= $dailyAllowance) {
            $this->failSession($session, "Daily drawdown breached: -" . number_format(-$todayChange, 2) . " vs a " . $session['daily_drawdown_pct'] . "% allowance ($" . number_format($dailyAllowance, 2) . ").", $bar, $state['equity']);
            return true;
        }

        $maxAllowance = $starting * (float) $session['max_drawdown_pct'] / 100;
        $distance = backtestDrawdownDistance($session['drawdown_type'], $starting, $state['peak_equity'], $state['equity']);
        if ($distance >= $maxAllowance) {
            $basis = $session['drawdown_type'] === 'trailing' ? 'peak equity' : 'starting balance';
            $this->failSession($session, ucfirst($session['drawdown_type']) . " max drawdown breached: -" . number_format($distance, 2) . " below $basis vs a " . $session['max_drawdown_pct'] . "% allowance ($" . number_format($maxAllowance, 2) . ").", $bar, $state['equity']);
            return true;
        }
        return false;
    }

    private function checkProfitTarget(array $session, array $state, array $bar): bool {
        $starting = (float) $session['starting_balance'];
        $target = $starting * (1 + (float) $session['profit_target_pct'] / 100);
        if ($state['equity'] >= $target) {
            $this->db->prepare(
                "UPDATE backtest_sessions SET status='passed', passed_at_bar_time=?, passed_trading_days=?, passed_trade_count=? WHERE id=?"
            )->execute([$bar['open_time'], $state['trading_days'], $state['trade_count'], $session['id']]);
            return true;
        }
        return false;
    }

    private function failSession(array $session, string $reason, array $bar, float $equity): void {
        // A failed account stops trading — any still-open position is force-closed at
        // this same failing bar's price, same as a real prop firm liquidating on
        // breach, so the trade log and the recorded fail_equity agree with each other
        // (an open position left dangling would keep moving after the session is
        // already over, silently disagreeing with the frozen fail_equity snapshot).
        $open = $this->db->prepare("SELECT * FROM trades WHERE backtest_session_id=? AND source='backtest' AND backtest_rewound=0 AND result='Open'");
        $open->execute([$session['id']]);
        foreach ($open->fetchAll() as $trade) {
            $this->settleTrade($trade, (float) $bar['close'], 'Manual Closing', (float) $session['fee_rate_pct'], $bar['open_time']);
        }
        $this->db->prepare(
            "UPDATE backtest_sessions SET status='failed', fail_reason=?, fail_bar_time=?, fail_equity=? WHERE id=?"
        )->execute([$reason, $bar['open_time'], round($equity, 2), $session['id']]);
    }

    /** v3.23.0 — the exact filter trades.js:937 already uses client-side for the live
     *  pre-trade checklist (role='gate' AND is_active=1), moved server-side so the
     *  backtest ticket doesn't need its own get_strategies round trip. Empty array (not
     *  an error) whenever $strategyId is null — "no checklist configured" is a normal,
     *  silent state here, same as the live journal's own openChecklist() empty-gates
     *  message. */
    private function getActiveGateVariables(?int $strategyId): array {
        if (!$strategyId) return [];
        $v = $this->db->prepare(
            "SELECT id, label, criteria, timeframe FROM strategy_variables
             WHERE strategy_id=? AND role='gate' AND is_active=1 ORDER BY sort_order ASC, id ASC"
        );
        $v->execute([$strategyId]);
        return array_map(function ($row) {
            return [
                'id' => (int) $row['id'],
                'label' => $row['label'],
                'criteria' => $row['criteria'],
                'timeframe' => $row['timeframe'],
            ];
        }, $v->fetchAll());
    }

    private function sessionSummary(array $session, array $state): array {
        $starting = (float) $session['starting_balance'];
        $strategyId = $session['strategy_id'] !== null ? (int) $session['strategy_id'] : null;
        return [
            'id' => (int) $session['id'],
            'session_name' => $session['session_name'],
            'strategy_id' => $strategyId,
            'gate_variables' => $this->getActiveGateVariables($strategyId),
            'symbol' => $session['blind_mode'] ? null : $session['symbol'],
            'blind_mode' => (bool) $session['blind_mode'],
            'replay_timeframe' => $session['replay_timeframe'],
            'status' => $session['status'],
            'risk_pct' => (float) $session['risk_pct'],
            'fee_rate_pct' => (float) $session['fee_rate_pct'],
            // v3.22.0 — default_leverage/use_flat_risk are NOT NULL with a real column
            // DEFAULT, so a pre-migration session already has a concrete value (5,
            // flat=1) the instant this migration runs; the `?? ` fallbacks below are
            // defensive only. risk_ladder_json IS nullable (a pre-migration session has
            // no ladder ever written), so a NULL there falls back to
            // DEFAULT_RISK_LADDER for display — this session is use_flat_risk=1 anyway,
            // so nothing currently reads this array for it, but the response always
            // carries a real, well-shaped ladder rather than null for any future reader.
            'default_leverage' => (int) ($session['default_leverage'] ?? 5),
            'risk_ladder' => $session['risk_ladder_json'] !== null
                ? (json_decode($session['risk_ladder_json'], true) ?? self::DEFAULT_RISK_LADDER)
                : self::DEFAULT_RISK_LADDER,
            'use_flat_risk' => (bool) ($session['use_flat_risk'] ?? 1),
            'starting_balance' => $starting,
            'profit_target_pct' => (float) $session['profit_target_pct'],
            'daily_drawdown_pct' => (float) $session['daily_drawdown_pct'],
            'max_drawdown_pct' => (float) $session['max_drawdown_pct'],
            'drawdown_type' => $session['drawdown_type'],
            'max_trades_per_day' => $session['max_trades_per_day'] !== null ? (int) $session['max_trades_per_day'] : null,
            'replay_cursor_ms' => (int) $session['replay_cursor_ms'],
            'start_time' => $session['blind_mode'] ? null : (int) $session['start_time'],
            'equity' => $state['equity'],
            'floating_pnl' => $state['floating_pnl'],
            'peak_equity' => $state['peak_equity'],
            'today_change' => $state['today_change'],
            // v3.22.10 — start_of_day_equity is always a real number (excludes floating
            // P&L); ladder_risk_pct is null whenever use_flat_risk=1, so the ticket/header
            // strip can tell "ladder off" apart from "ladder says 0%" by key value alone.
            'start_of_day_equity' => $state['start_of_day_equity'],
            'ladder_risk_pct' => $state['ladder_risk_pct'],
            'progress_to_target_pct' => $session['profit_target_pct'] > 0 ? round(($state['equity'] - $starting) / ($starting * (float) $session['profit_target_pct'] / 100) * 100, 1) : null,
            // Same today_change the daily-drawdown rule check itself uses (see
            // checkChallengeRules()) — the panel and the rule can never disagree.
            'daily_drawdown_used_pct' => $session['daily_drawdown_pct'] > 0 ? round(max(0, -$state['today_change']) / ($starting * (float) $session['daily_drawdown_pct'] / 100) * 100, 1) : null,
            // Distance basis matches drawdown_type exactly the way the rule check does
            // (starting balance for static, this session's own peak for trailing) —
            // previously always used starting balance regardless of type, which would
            // have understated how close a trailing session was to actually failing.
            'max_drawdown_used_pct' => $session['max_drawdown_pct'] > 0 ? round(backtestDrawdownDistance($session['drawdown_type'], $starting, $state['peak_equity'], $state['equity']) / ($starting * (float) $session['max_drawdown_pct'] / 100) * 100, 1) : null,
            'trades_today' => $state['trades_today'],
            'trade_count' => $state['trade_count'],
            'trading_days' => $state['trading_days'],
            'fail_reason' => $session['fail_reason'],
            'fail_bar_time' => $session['fail_bar_time'] !== null ? (int) $session['fail_bar_time'] : null,
            'fail_equity' => $session['fail_equity'] !== null ? (float) $session['fail_equity'] : null,
            'passed_at_bar_time' => $session['passed_at_bar_time'] !== null ? (int) $session['passed_at_bar_time'] : null,
            'passed_trading_days' => $session['passed_trading_days'] !== null ? (int) $session['passed_trading_days'] : null,
            'passed_trade_count' => $session['passed_trade_count'] !== null ? (int) $session['passed_trade_count'] : null,
            // v3.20.10 — how many trade outcomes a rewind has ever undone for this
            // session (see rewind()'s own docblock for exactly what counts). 0 for every
            // session created before this migration ran, correctly (the column defaults
            // to 0, and there is nothing to backfill — no rewind could have happened
            // before this feature existed).
            'rewind_count' => (int) ($session['rewind_count'] ?? 0),
            'created_at' => $session['created_at'],
        ];
    }
}
