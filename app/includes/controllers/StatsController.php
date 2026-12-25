
<?php
/**
 * FundedControl — Stats Controller
 * Handles: get_stats — all stats scoped to active challenge
 */
require_once __DIR__ . '/../stats_math.php';
class StatsController {
    // Same sample-size floor StrategyBuilderController::MIN_SPLIT_TRADES uses for its
    // per-value win-rate splits — a bucket's win rate isn't shown as settled until it
    // clears this. Fields below (conclusive/based_on_n) match the vocabulary already
    // used by ReviewEngineController::insight() and rendered by js/review.js, rather
    // than inventing a second "early signal" convention for the same concept.
    const MIN_BREAKDOWN_SAMPLE = 8;

    private $db;
    private $uid;

    public function __construct() {
        $this->db = getDB();
        $this->uid = uid();
    }

    public function getStats() {
        $ch = getActiveChallenge();
        $chId = $ch['id'] ?? 0;
        $month = $_GET['month'] ?? null;
        $year  = $_GET['year']  ?? null;
        $monthOn = $month && $year && intval($month) >= 1 && intval($month) <= 12;
        // Backtest trades have challenge_id NULL, so source != 'backtest' is required with the OR-NULL scope.
        $base = "WHERE user_id=? AND (challenge_id=? OR challenge_id IS NULL) AND source != 'backtest'";
        $baseP = [$this->uid, $chId];
        // The month filter goes by close date (open trades: trade_date).
        $closeDate = "COALESCE(DATE(time_out), trade_date)";
        $monthSql = ''; $monthP = []; $monthStart = null; $monthEnd = null;
        if ($monthOn) {
            $monthStart = sprintf('%04d-%02d-01', intval($year), intval($month));
            $monthEnd = date('Y-m-t', strtotime($monthStart));
            $monthSql = " AND $closeDate BETWEEN ? AND ?";
            $monthP = [$monthStart, $monthEnd];
        }
        // Strategy filter: performance figures only; balance, "now" drawdown and the daily-loss check never read it.
        [$stratSql, $stratParams, $stratScope] = $this->strategyFilterClause($_GET['strategy_filter'] ?? 'all');
        $where = $base . $monthSql . $stratSql;
        $p = array_merge($baseP, $monthP, $stratParams);
        $whereNoMonth = $base . $stratSql;
        $pNoMonth = array_merge($baseP, $stratParams);

        $qv = function($sql, $p) { $s = $this->db->prepare($sql); $s->execute($p); return $s->fetchColumn(); };
        $qa = function($sql, $p) { $s = $this->db->prepare($sql); $s->execute($p); return $s->fetchAll(); };

        // Closed trades only for R, win rate and every breakdown.
        $closedFilter = "result IN ('Win','Loss','Break Even')";
        // An R counts only when it rests on a stop (or an importer recorded/estimated it); a typed-in 0 with no stop is no R.
        $rValid = TRADE_HAS_R_SQL;

        $stats = [];
        $stats['strategy_scope'] = $stratScope;
        $stats['month_scope'] = $monthOn ? ['start' => $monthStart, 'end' => $monthEnd, 'by' => 'close_date'] : null;
        $stats['total_trades']  = $qv("SELECT COUNT(*) FROM trades $where", $p);
        $stats['wins']          = $qv("SELECT COUNT(*) FROM trades $where AND result='Win'", $p);
        $stats['losses']        = $qv("SELECT COUNT(*) FROM trades $where AND result='Loss'", $p);
        $stats['break_evens']   = $qv("SELECT COUNT(*) FROM trades $where AND result='Break Even'", $p);
        $stats['open_trades']   = $qv("SELECT COUNT(*) FROM trades $where AND result='Open'", $p);
        $stats['closed_trades'] = $stats['wins'] + $stats['losses'] + $stats['break_evens'];
        $stats['win_rate']      = $stats['closed_trades'] > 0 ? round($stats['wins'] / $stats['closed_trades'] * 100, 1) : 0;
        $stats['net_pnl']       = $qv("SELECT COALESCE(SUM(net_pnl),0) FROM trades $where", $p);
        $stats['gross_pnl']     = $qv("SELECT COALESCE(SUM(pnl),0) FROM trades $where", $p);
        $stats['total_fees']    = $qv("SELECT COALESCE(SUM(fees),0) FROM trades $where", $p);

        // Funding = what sits inside net_pnl (Hyro, Bitfunded margin era) + the undated challenge total.
        // The challenge total is account-wide and undated, so it is left out under a month or strategy filter.
        $fundingInNet = (float) $qv("SELECT COALESCE(SUM(COALESCE(pnl,0) - COALESCE(fees,0) - COALESCE(net_pnl,0)),0) FROM trades $where", $p);
        $adjIncluded = (!$monthOn && $stratScope['mode'] === 'all') ? round((float) ($ch['funding_adjustment'] ?? 0), 4) : 0.0;
        $stats['funding_adjustment']    = round((float) ($ch['funding_adjustment'] ?? 0), 2);
        $stats['funding_in_net']        = round($fundingInNet, 2);
        $stats['funding_account_included'] = round($adjIncluded, 2);
        $stats['funding_account_excluded'] = round((float) ($ch['funding_adjustment'] ?? 0), 2) != 0 && $adjIncluded == 0.0;
        $stats['funding_total']         = round($fundingInNet + $adjIncluded, 2);
        $stats['net_before_funding']    = round((float) $stats['gross_pnl'] - (float) $stats['total_fees'], 2);
        $stats['net_pnl_after_funding'] = round((float) $stats['net_pnl'] - $adjIncluded, 2);

        // Avg win/loss and profit factor go by the sign of net P&L (a fee-negative "Win" is a loss of money).
        $pos = $qa("SELECT COUNT(*) AS n, COALESCE(SUM(net_pnl),0) AS s FROM trades $where AND $closedFilter AND net_pnl > 0", $p)[0];
        $neg = $qa("SELECT COUNT(*) AS n, COALESCE(SUM(net_pnl),0) AS s FROM trades $where AND $closedFilter AND net_pnl < 0", $p)[0];
        $stats['avg_win']  = (int) $pos['n'] ? round((float) $pos['s'] / (int) $pos['n'], 2) : null;
        $stats['avg_loss'] = (int) $neg['n'] ? round((float) $neg['s'] / (int) $neg['n'], 2) : null;
        $stats['avg_win_n'] = (int) $pos['n'];
        $stats['avg_loss_n'] = (int) $neg['n'];
        $stats['profit_factor'] = statsProfitFactor((float) $pos['s'], abs((float) $neg['s']));
        $stats['profit_factor_infinite'] = $stats['profit_factor'] === null && (float) $pos['s'] > 0;

        $r = $qa("SELECT AVG(CASE WHEN $rValid THEN r_multiple END) AS avg_r, SUM(CASE WHEN $rValid THEN 1 ELSE 0 END) AS n,
                         SUM(CASE WHEN $rValid AND r_multiple_source='estimated' THEN 1 ELSE 0 END) AS est
                  FROM trades $where AND $closedFilter", $p)[0];
        $stats['r_count'] = (int) $r['n'];
        $stats['avg_r'] = $stats['r_count'] ? round((float) $r['avg_r'], 4) : null;
        $stats['r_estimated_pct'] = $stats['r_count'] ? round((int) $r['est'] / $stats['r_count'] * 100, 1) : 0;
        $stats['scope'] = ['challenge_id' => $chId ?: null, 'challenge_name' => $ch['name'] ?? null];

        $stats['by_session']   = $qa("SELECT session,COUNT(*) as trades,SUM(CASE WHEN result='Win' THEN 1 ELSE 0 END) as wins,COALESCE(SUM(net_pnl),0) as pnl FROM trades $where AND session IS NOT NULL AND $closedFilter GROUP BY session", $p);
        $fib = $this->getFibBreakdown($where, $p, $closedFilter);
        $stats['by_fib']       = $fib['buckets'];
        $stats['fib_coverage'] = $fib['coverage'];
        $stats['by_pair']      = $qa("SELECT pair,COUNT(*) as trades,SUM(CASE WHEN result='Win' THEN 1 ELSE 0 END) as wins,COALESCE(SUM(net_pnl),0) as pnl FROM trades $where AND pair IS NOT NULL AND $closedFilter GROUP BY pair", $p);
        $stats['by_direction'] = $qa("SELECT direction,COUNT(*) as trades,SUM(CASE WHEN result='Win' THEN 1 ELSE 0 END) as wins,COALESCE(SUM(net_pnl),0) as pnl FROM trades $where AND direction IS NOT NULL AND $closedFilter GROUP BY direction", $p);
        $stats['by_exit_reason'] = $qa("SELECT exit_reason,COUNT(*) as trades,AVG(CASE WHEN $rValid THEN r_multiple END) as avg_r,SUM(CASE WHEN $rValid THEN r_multiple END) as total_r,SUM(CASE WHEN $rValid THEN 1 ELSE 0 END) as r_n,COALESCE(SUM(net_pnl),0) as pnl FROM trades $where AND exit_reason IS NOT NULL AND $closedFilter GROUP BY exit_reason", $p);
        $stats['exit_reason_excludes_funding'] = round($adjIncluded, 2);

        $stats['size_integrity'] = $this->getSizeIntegrity($where, $p, $closedFilter, $rValid);

        // Curve in close order; under a month filter it is seeded with earlier closed trades so drawdown is from real equity.
        $order = "ORDER BY COALESCE(time_out, trade_date), id";
        $starting_bal = floatval($ch['starting_balance'] ?? 10000);
        $curveRows = $qa("SELECT net_pnl, trade_date AS date FROM trades $where AND $closedFilter $order", $p);
        $seed = $monthOn ? array_column($qa("SELECT net_pnl FROM trades $whereNoMonth AND $closedFilter AND $closeDate < ? $order", array_merge($pNoMonth, [$monthStart])), 'net_pnl') : [];
        $cum = statsCurve($curveRows, $seed, $starting_bal);
        $stats['cumulative'] = $cum;
        $stats['max_drawdown_pct'] = count($cum) > 0 ? max(array_column($cum, 'drawdown')) : 0;

        // "Now" is account-level: no month, no strategy filter. Static reads the live balance, trailing the closed-equity peak.
        $drawdownType = $ch['drawdown_type'] ?? 'static';
        $stats['drawdown_type'] = $drawdownType;
        $accountSeq = array_column($qa("SELECT net_pnl FROM trades $base AND $closedFilter $order", $baseP), 'net_pnl');
        $stats['current_drawdown_pct'] = $drawdownType === 'trailing'
            ? statsDrawdownAt($accountSeq, $starting_bal, 'trailing')
            : round(staticDrawdownPct($ch ?? []), 2);
        // End-of-month drawdown from real equity (closed trades up to month end; undated funding left out).
        $stats['month_end_drawdown_pct'] = $monthOn
            ? statsDrawdownAt(array_column($qa("SELECT net_pnl FROM trades $base AND $closedFilter AND $closeDate <= ? $order", array_merge($baseP, [$monthEnd])), 'net_pnl'), $starting_bal, $drawdownType)
            : null;

        // Streak, hours and calendar follow the same month + strategy filter as everything above.
        $all_results = $qa("SELECT result FROM trades $where AND result IN ('Win','Loss') $order", $p);
        $max_win = 0; $max_loss = 0; $tmp = 0; $tmp_type = '';
        foreach ($all_results as $t) {
            if ($t['result'] === $tmp_type) { $tmp++; } else { $tmp = 1; $tmp_type = $t['result']; }
            if ($tmp_type === 'Win' && $tmp > $max_win) $max_win = $tmp;
            if ($tmp_type === 'Loss' && $tmp > $max_loss) $max_loss = $tmp;
        }
        $last = end($all_results);
        $stats['streak'] = ['current' => $last ? $tmp : 0, 'type' => $last ? $last['result'] : '', 'max_win' => $max_win, 'max_loss' => $max_loss];
        $stats['by_hour']   = $qa("SELECT HOUR(time_in) as hour, COUNT(*) as trades, SUM(CASE WHEN result='Win' THEN 1 ELSE 0 END) as wins, COALESCE(SUM(net_pnl),0) as pnl FROM trades $where AND time_in IS NOT NULL GROUP BY HOUR(time_in) ORDER BY hour", $p);
        $stats['calendar']  = $qa("SELECT trade_date, COALESCE(SUM(net_pnl),0) as pnl, COUNT(*) as trades FROM trades $where GROUP BY trade_date ORDER BY trade_date", $p);

        // Daily loss check: account-wide live risk control, never filtered.
        $today_pnl = $qv("SELECT COALESCE(SUM(net_pnl),0) FROM trades WHERE user_id=? AND (challenge_id=? OR challenge_id IS NULL) AND source != 'backtest' AND trade_date=CURDATE()", [$this->uid, $chId]);
        $daily_limit = floatval($ch['daily_loss_limit'] ?? 500);
        $stats['today_pnl'] = $today_pnl;
        $stats['daily_limit_pct'] = $daily_limit > 0 ? abs(min(0, $today_pnl)) / $daily_limit * 100 : 0;
        $stats['dd_pct'] = staticDrawdownPct($ch ?? []);

        jsonResponse($stats);
    }

    /**
     * v3.28.0 — resolves the strategy_filter GET param into a SQL fragment + params, plus
     * a small caption object the frontend renders (js/stats.js / js/dashboard.js, both via
     * renderScopeCaption()). Every $where/$chWhere-based query in getStats() reads this
     * once and gets filtered identically -- performance figures only, by construction:
     * this never touches challengeBalance() (not even called from this file), dd_pct/
     * current_drawdown_pct (both read the challenge row via staticDrawdownPct($ch) or, for
     * a trailing challenge, $whereNoStrategy -- see that block's own comment), the risk
     * ladder (CalculatorController, a different file entirely), or today's daily-loss
     * check (its own inline, always-unfiltered query).
     *
     * 'all' (default, or anything unrecognised/empty) -> no filter.
     * 'none' -> only trades with no strategy_id at all.
     * a numeric id -> only that strategy (validId()'d; an id for a strategy that doesn't
     * exist, or belongs to a different user, isn't checked here -- it would just match
     * zero rows, same as any other filter value with nothing to show. strategyName()
     * below returns null in that case, so the caption just omits a name rather than
     * showing a wrong one).
     * 'exclude:<id>' -> every trade NOT tagged with that strategy, INCLUDING untagged
     * ones -- "all except Signal-follow" must still show a trader's own FSA trades that
     * have no strategy set at all, not just ones tagged with some OTHER strategy.
     */
    private function strategyFilterClause(string $raw): array {
        $raw = trim($raw);
        if ($raw === '' || $raw === 'all') return ['', [], ['mode' => 'all', 'strategy_id' => null, 'strategy_name' => null]];

        if ($raw === 'none') return [' AND strategy_id IS NULL', [], ['mode' => 'none', 'strategy_id' => null, 'strategy_name' => null]];

        if (preg_match('/^exclude:(\d+)$/', $raw, $m)) {
            $excludeId = validId($m[1]);
            if ($excludeId) {
                return [
                    ' AND (strategy_id IS NULL OR strategy_id <> ?)', [$excludeId],
                    ['mode' => 'exclude', 'strategy_id' => $excludeId, 'strategy_name' => $this->strategyName($excludeId)],
                ];
            }
        }

        $onlyId = validId($raw);
        if ($onlyId) {
            return [
                ' AND strategy_id = ?', [$onlyId],
                ['mode' => 'only', 'strategy_id' => $onlyId, 'strategy_name' => $this->strategyName($onlyId)],
            ];
        }

        return ['', [], ['mode' => 'all', 'strategy_id' => null, 'strategy_name' => null]];
    }

    private function strategyName(int $id): ?string {
        $s = $this->db->prepare("SELECT name FROM strategies WHERE id=? AND user_id=?");
        $s->execute([$id, $this->uid]);
        $name = $s->fetchColumn();
        return $name !== false ? $name : null;
    }

    /**
     * Size Integrity. $/R uses resolved trades (TP/SL exits) that have a valid R. Ladder figures are computed live
     * from each trade's entry, stop and size against the challenge's current active ladder, not the stored columns.
     */
    private function getSizeIntegrity($where, $p, $closedFilter, $rValid) {
        $NA = 'UNAVAILABLE';
        $resolved = "$closedFilter AND exit_reason IN ('Take Profit','Stop Loss') AND $rValid";

        $byResult = [];
        $stmt = $this->db->prepare("SELECT result, COALESCE(SUM(net_pnl),0) AS dollars, COALESCE(SUM(r_multiple),0) AS r FROM trades $where AND $resolved GROUP BY result");
        $stmt->execute($p);
        foreach ($stmt->fetchAll() as $row) $byResult[$row['result']] = $row;
        $rcStmt = $this->db->prepare("SELECT COUNT(*) FROM trades $where AND $resolved");
        $rcStmt->execute($p);
        $resolvedN = (int) $rcStmt->fetchColumn();

        $winDollars = (float) ($byResult['Win']['dollars'] ?? 0);
        $winR       = (float) ($byResult['Win']['r'] ?? 0);
        $lossDollars = abs((float) ($byResult['Loss']['dollars'] ?? 0));
        $lossR       = abs((float) ($byResult['Loss']['r'] ?? 0));
        $dprWinners = $winR > 0 ? round($winDollars / $winR, 2) : null;
        $dprLosers  = $lossR > 0 ? round($lossDollars / $lossR, 2) : null;
        $sizeSkew   = ($dprWinners !== null && $dprWinners > 0 && $dprLosers !== null) ? round($dprLosers / $dprWinners, 3) : null;

        $s = $this->db->prepare("SELECT id, challenge_id, trade_date, entry_price, stop_loss, lot_size FROM trades $where
                                 AND entry_price IS NOT NULL AND stop_loss IS NOT NULL AND lot_size IS NOT NULL ORDER BY trade_date, id");
        $s->execute($p);
        $byChallenge = [];
        foreach ($s->fetchAll() as $t) $byChallenge[(int) $t['challenge_id']][] = $t;
        $rows = [];
        foreach ($byChallenge as $cid => $sized) {
            if (!$cid) { foreach ($sized as $t) $rows[] = ['trade_date' => $t['trade_date'], 'deviation_pct' => null]; continue; }
            $cs = $this->db->prepare("SELECT starting_balance FROM challenges WHERE id=? AND user_id=?");
            $cs->execute([$cid, $this->uid]);
            $starting = (float) $cs->fetchColumn();
            $ts = $this->db->prepare("SELECT lower_balance, upper_balance, risk_pct FROM risk_ladder_tiers WHERE challenge_id=? AND active=1");
            $ts->execute([$cid]);
            $cn = $this->db->prepare("SELECT trade_date, net_pnl FROM trades WHERE challenge_id=? AND user_id=? AND source != 'backtest' AND $closedFilter");
            $cn->execute([$cid, $this->uid]);
            $rows = array_merge($rows, statsLadderSizing($sized, $cn->fetchAll(), $starting, $ts->fetchAll()));
        }
        $ns = $this->db->prepare("SELECT COUNT(*) FROM trades $where AND $closedFilter AND stop_loss IS NULL");
        $ns->execute($p);
        $ladder = statsLadderSummary($rows, (int) $ns->fetchColumn());

        return [
            'dollars_per_R_winners' => $dprWinners ?? $NA,
            'dollars_per_R_losers'  => $dprLosers ?? $NA,
            'size_skew'             => $sizeSkew ?? $NA,
            'resolved_n'            => $resolvedN,
            'ladder_adherence_rate' => $ladder['ladder_adherence_rate'] ?? $NA,
            'tier_breach_count'     => $ladder['tier_breach_count'] ?? $NA,
            'worst_deviation'       => $ladder['worst_deviation'] ?? $NA,
            'deviation_by_month'    => $ladder['deviation_by_month'],
            'sized_n'               => $ladder['sized_n'],
            'no_tier_n'             => $ladder['no_tier_n'],
            'no_sl_closed_n'        => $ladder['no_sl_closed_n'],
            'breach_threshold_pct'  => $ladder['breach_threshold_pct'],
        ];
    }

    /**
     * "Win Rate by Fib Level" breakdown — sourced from trade_variables, not the legacy
     * trades.fib_level column, since as of v3.9.2 the dynamic strategy system carries the
     * real Fib answers (18 of 26 closed trades) while the legacy column only covers 8, and
     * the two never overlap (confirmed live 2026-09-14, post the v3.8.0 remap — see
     * CLAUDE.md for why the pre-remap v3.9.1 investigation got this wrong).
     *
     * The variable is resolved by label ("Fib Level"), not a hardcoded id — a strategy
     * edit/rename must not silently break this the way v3.9.1 found trades.fib_level had.
     * A user can have more than one strategy with its own Fib Level variable (different
     * ids), so every matching id across all of this user's strategies is included. If none
     * exists, the breakdown degrades to the legacy column alone rather than erroring.
     *
     * Per trade: the dynamic answer wins if a trade_variables row exists with a non-blank
     * value; trades.fib_level is the fallback for trades with no dynamic answer at all,
     * which is exactly the legacy-only trade set (confirmed non-overlapping). A recorded
     * but blank answer is treated the same as no row at all — "asked, left blank" is
     * absence of information, not a category, and must not render as its own bucket (a
     * single blank trade rendering as a 100%-confident bar was exactly the artifact the
     * sample-size guard exists to prevent, just via a different mechanism). Total coverage
     * (trades that DID resolve to a value vs. all closed trades in scope) is returned
     * separately so that can be stated as a line under the chart instead.
     */
    private function getFibBreakdown($where, $p, $closedFilter) {
        $varStmt = $this->db->prepare(
            "SELECT sv.id FROM strategy_variables sv
             JOIN strategies s ON s.id = sv.strategy_id
             WHERE s.user_id = ? AND LOWER(sv.label) = 'fib level'"
        );
        $varStmt->execute([$this->uid]);
        $fibVarIds = array_map('intval', array_column($varStmt->fetchAll(), 'id'));

        if ($fibVarIds) {
            $ph = implode(',', array_fill(0, count($fibVarIds), '?'));
            // NULLIF(tv.value,'') folds a blank-string answer into NULL so it's excluded by
            // the same "IS NOT NULL" filter as a trade with no row at all — one filter, one
            // meaning of absence, not two.
            $fibExpr = "CASE WHEN tv.trade_id IS NOT NULL THEN NULLIF(tv.value,'') ELSE trades.fib_level END";
            // GROUP BY / ORDER BY / the coverage query below all repeat this CASE rather
            // than referencing the "fib_level" alias — that alias name collides with the
            // real trades.fib_level column used inside the same CASE, and leaning on
            // engine-specific alias-vs-column resolution there isn't worth the risk when
            // repeating the expression is cheap and unambiguous everywhere.
            $sql = "SELECT
                        $fibExpr AS fib_level,
                        COUNT(*) AS trades,
                        SUM(CASE WHEN trades.result='Win' THEN 1 ELSE 0 END) AS wins,
                        COALESCE(SUM(trades.net_pnl),0) AS pnl
                    FROM trades
                    LEFT JOIN trade_variables tv ON tv.trade_id = trades.id AND tv.variable_id IN ($ph)
                    $where AND $closedFilter AND $fibExpr IS NOT NULL
                    GROUP BY $fibExpr ORDER BY $fibExpr";
            // Placeholder order must match the SQL text: the IN(...) in the JOIN clause
            // is written before $where's placeholders, so fibVarIds goes first here too —
            // PDO binds positionally, not by array key.
            $params = array_merge($fibVarIds, $p);

            $coverageSql = "SELECT COUNT(*) AS total, SUM(CASE WHEN $fibExpr IS NOT NULL THEN 1 ELSE 0 END) AS covered
                             FROM trades
                             LEFT JOIN trade_variables tv ON tv.trade_id = trades.id AND tv.variable_id IN ($ph)
                             $where AND $closedFilter";
            $covStmt = $this->db->prepare($coverageSql);
            $covStmt->execute($params);
            $cov = $covStmt->fetch();
            $coverage = ['recorded' => (int)($cov['covered'] ?? 0), 'total' => (int)($cov['total'] ?? 0)];
        } else {
            $sql = "SELECT fib_level, COUNT(*) as trades, SUM(CASE WHEN result='Win' THEN 1 ELSE 0 END) as wins, COALESCE(SUM(net_pnl),0) as pnl
                    FROM trades $where AND fib_level IS NOT NULL AND $closedFilter
                    GROUP BY fib_level ORDER BY fib_level";
            $params = $p;

            $covStmt = $this->db->prepare("SELECT COUNT(*) AS total, SUM(CASE WHEN fib_level IS NOT NULL THEN 1 ELSE 0 END) AS covered FROM trades $where AND $closedFilter");
            $covStmt->execute($p);
            $cov = $covStmt->fetch();
            $coverage = ['recorded' => (int)($cov['covered'] ?? 0), 'total' => (int)($cov['total'] ?? 0)];
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $row['based_on_n'] = (int)$row['trades'];
            $row['conclusive'] = $row['based_on_n'] >= self::MIN_BREAKDOWN_SAMPLE;
        }
        unset($row);

        return ['buckets' => $rows, 'coverage' => $coverage];
    }
}
