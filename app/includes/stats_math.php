<?php
// Statistics page math (v3.45.0): pure functions, no DB. Tested by tests/stats_math_test.php.
const STATS_LADDER_BREACH_PCT = 15.0;

/** Live sizing per trade: balance = starting + closed net_pnl dated before the trade (undated funding left out). */
function statsLadderSizing(array $sized, array $closedNet, float $starting, array $tiers): array {
    $out = [];
    foreach ($sized as $t) {
        $bal = $starting;
        foreach ($closedNet as $c) if ($c['trade_date'] < $t['trade_date']) $bal += (float) $c['net_pnl'];
        $planned = $tiers ? tierRiskPctForBalance($tiers, $bal) : null;
        $actual = $bal > 0 ? abs((float) $t['entry_price'] - (float) $t['stop_loss']) * (float) $t['lot_size'] / $bal * 100 : null;
        $dev = ($actual !== null && $planned !== null && $planned > 0) ? ($actual / $planned - 1) * 100 : null;
        $out[] = ['id' => (int) $t['id'], 'trade_date' => $t['trade_date'], 'balance' => round($bal, 2), 'planned_risk_pct' => $planned,
            'actual_risk_pct' => $actual === null ? null : round($actual, 3), 'deviation_pct' => $dev === null ? null : round($dev, 2)];
    }
    return $out;
}

/** One threshold: |deviation| <= breach% is adherent, more than breach% above the tier is a breach. */
function statsLadderSummary(array $rows, int $noSlClosed, float $breachPct = STATS_LADDER_BREACH_PCT): array {
    $withTier = array_values(array_filter($rows, fn($r) => $r['deviation_pct'] !== null));
    $n = count($withTier);
    $within = count(array_filter($withTier, fn($r) => abs($r['deviation_pct']) <= $breachPct));
    $breaches = count(array_filter($withTier, fn($r) => $r['deviation_pct'] > $breachPct));
    $months = [];
    foreach ($withTier as $r) $months[substr($r['trade_date'], 0, 7)][] = $r['deviation_pct'];
    ksort($months);
    $byMonth = [];
    foreach ($months as $m => $d) {
        $byMonth[] = ['month' => $m, 'n' => count($d), 'avg_deviation_pct' => round(array_sum($d) / count($d), 2),
            'avg_abs_deviation_pct' => round(array_sum(array_map('abs', $d)) / count($d), 2)];
    }
    return [
        'ladder_adherence_rate' => $n ? round($within / $n * 100, 1) : null,
        'tier_breach_count' => $n ? $breaches : null,
        'worst_deviation' => $n ? round(max(array_map(fn($r) => abs($r['deviation_pct']), $withTier)), 2) : null,
        'sized_n' => $n,
        'no_tier_n' => count($rows) - $n,
        'no_sl_closed_n' => $noSlClosed,
        'breach_threshold_pct' => $breachPct,
        'deviation_by_month' => $byMonth,
    ];
}

/** Drawdown % of starting balance at the end of an ordered closed-trade sequence: static (below start) or trailing (below peak). */
function statsDrawdownAt(array $netSeq, float $starting, string $type): float {
    if ($starting <= 0) return 0.0;
    $run = 0.0; $peak = 0.0;
    foreach ($netSeq as $n) { $run += (float) $n; if ($run > $peak) $peak = $run; }
    $dd = $type === 'trailing' ? $peak - $run : max(0.0, -$run);
    return round($dd / $starting * 100, 2);
}

/** Cumulative curve; $seed is the closed net before the period, so drawdown is measured from real equity. */
function statsCurve(array $trades, array $seedSeq, float $starting): array {
    $run = 0.0; $peak = 0.0;
    foreach ($seedSeq as $n) { $run += (float) $n; if ($run > $peak) $peak = $run; }
    $base = $run; $cum = [];
    foreach ($trades as $i => $t) {
        $run += (float) $t['net_pnl'];
        if ($run > $peak) $peak = $run;
        $dd = $starting > 0 ? ($peak - $run) / $starting * 100 : 0;
        $cum[] = ['trade' => $i + 1, 'net_pnl' => round((float) $t['net_pnl'], 2), 'cumulative' => round($run - $base, 2), 'drawdown' => round($dd, 2), 'date' => $t['date']];
    }
    return $cum;
}

/** Gross profit / gross loss by net sign; null when there is no loss (the page shows ∞ or —). */
function statsProfitFactor(float $grossProfit, float $grossLoss): ?float {
    return $grossLoss > 0 ? round($grossProfit / $grossLoss, 2) : null;
}
