<?php
// Before/after Statistics figures per challenge and month, from a DUMP of the live DB loaded into a throwaway local MariaDB.
// Usage: php tools/stats-compare/compare.php <dump.sql> <user_id> [old_ref=HEAD, the last release commit] > report.md   (never connects to live)
if ($argc < 3) { fwrite(STDERR, "usage: php compare.php <dump.sql> <user_id> [old_tag]\n"); exit(2); }
[$_, $dump, $uid] = $argv;
$oldTag = $argv[3] ?? 'HEAD';
$uid = (int) $uid;
$repo = realpath(__DIR__ . '/../..');
$app = "$repo/app";
if (!is_file($dump)) { fwrite(STDERR, "dump not found: $dump\n"); exit(2); }

function rrmdir(string $d): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) as $f) { if ($f === '.' || $f === '..') continue; is_dir("$d/$f") ? rrmdir("$d/$f") : @unlink("$d/$f"); }
    @rmdir($d);
}
function freePort(): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $n = stream_socket_get_name($s, false); fclose($s); return (int) substr($n, strrpos($n, ':') + 1); }

// 1. Throwaway MariaDB, dump imported into db `fc_copy`.
$bin = rtrim(getenv('HYRO_TEST_MARIADB_BIN') ?: 'C:/Program Files/MariaDB 12.3/bin', '/\\');
$dir = sys_get_temp_dir() . '/stats-compare-' . getmypid() . '-' . uniqid();
mkdir("$dir/data", 0777, true);
exec(escapeshellarg("$bin/mariadb-install-db.exe") . ' --datadir=' . escapeshellarg("$dir/data") . ' 2>&1', $o, $rc);
if ($rc !== 0) { fwrite(STDERR, "mariadb-install-db failed\n"); exit(1); }
$port = freePort();
$proc = proc_open(["$bin/mariadbd.exe", '--no-defaults', "--datadir=$dir/data", "--port=$port", '--bind-address=127.0.0.1', '--skip-grant-tables', '--console', '--max-connections=20'],
    [0 => ['pipe', 'r'], 1 => ['file', "$dir/out.log", 'w'], 2 => ['file', "$dir/err.log", 'w']], $pipes);
register_shutdown_function(function () use ($proc, $bin, $port, $dir) {
    exec(escapeshellarg("$bin/mariadb-admin.exe") . " --no-defaults -h127.0.0.1 -P$port -uroot shutdown 2>&1");
    usleep(500000);
    if (is_resource($proc)) { $st = proc_get_status($proc); if ($st['running']) proc_terminate($proc); proc_close($proc); }
    rrmdir($dir);
});
$pdo = null;
for ($i = 0; $i < 80 && !$pdo; $i++) { try { $pdo = new PDO("mysql:host=127.0.0.1;port=$port", 'root', ''); } catch (Throwable $e) { usleep(500000); } }
if (!$pdo) { fwrite(STDERR, "MariaDB did not start\n"); exit(1); }
$pdo->exec('CREATE DATABASE fc_copy CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
exec(escapeshellarg("$bin/mariadb.exe") . " --no-defaults -h127.0.0.1 -P$port -uroot --force fc_copy < " . escapeshellarg($dump) . ' 2>&1', $io, $rc);
$dsn = "mysql:host=127.0.0.1;port=$port;dbname=fc_copy;charset=utf8mb4";
$db = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
if ($io) fwrite(STDERR, "import messages (first 5):\n  " . implode("\n  ", array_slice($io, 0, 5)) . "\n");

// 2. Old controller from git, renamed; both served by one php -S entry.
$entry = "$dir/entry";
mkdir($entry);
$old = shell_exec('git -C ' . escapeshellarg($repo) . ' show ' . escapeshellarg("$oldTag:app/includes/controllers/StatsController.php"));
if (!$old) { fwrite(STDERR, "cannot read StatsController.php at $oldTag\n"); exit(1); }
file_put_contents("$entry/OldStats.php", str_replace('class StatsController', 'class StatsControllerOld', $old));
file_put_contents("$entry/entry.php", '<?php
define("IS_API", true);
function getDB() { static $p; if (!$p) $p = new PDO(getenv("FC_DSN"), "root", "", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true]); return $p; }
function uid() { return (int) $_GET["uid"]; }
require_once ' . var_export("$app/includes/helpers.php", true) . ';
require_once ' . var_export("$app/includes/controllers/StatsController.php", true) . ';
require_once __DIR__ . "/OldStats.php";
$c = $_GET["which"] === "old" ? new StatsControllerOld() : new StatsController();
$c->getStats();
');
$sport = freePort();
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$sport", "$entry/entry.php"], [0 => ['pipe', 'r'], 1 => ['file', "$entry/srv.out", 'w'], 2 => ['file', "$entry/srv.err", 'w']], $sp, null,
    ['FC_DSN' => $dsn, 'PATH' => getenv('PATH'), 'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows']);
register_shutdown_function(function () use ($srv) { if (is_resource($srv)) { proc_terminate($srv); proc_close($srv); } });
for ($i = 0; $i < 50; $i++) { $c = @fsockopen('127.0.0.1', $sport); if ($c) { fclose($c); break; } usleep(100000); }
function stats(string $which, int $uid, ?string $ym): array {
    global $sport;
    $q = "which=$which&uid=$uid" . ($ym ? '&month=' . (int) substr($ym, 5, 2) . '&year=' . substr($ym, 0, 4) : '');
    $raw = (string) file_get_contents("http://127.0.0.1:$sport/?$q", false, stream_context_create(['http' => ['ignore_errors' => true]]));
    $j = json_decode(trim($raw), true);
    if (!is_array($j)) { fwrite(STDERR, "bad response ($which $ym): " . substr($raw, 0, 300) . "\n"); return []; }
    return $j;
}

// 3. Same figures the page shows, old vs new. Only this throwaway copy's is_active is switched, to pick each challenge.
$m2 = fn($v) => $v === null || $v === '' ? '—' : number_format((float) $v, 2, '.', '');
$pct = fn($v) => $v === null || $v === 'UNAVAILABLE' ? '—' : number_format((float) $v, 2, '.', '') . '%';
function rows(array $o, array $n, callable $m2, callable $pct): array {
    $oSi = $o['size_integrity'] ?? []; $nSi = $n['size_integrity'] ?? [];
    $streak = fn($s) => ($s['streak']['current'] ?? 0) . ' ' . ($s['streak']['type'] ?? '') . ' / max W ' . ($s['streak']['max_win'] ?? 0) . ' L ' . ($s['streak']['max_loss'] ?? 0);
    return [
        ['Total trades', $o['total_trades'] ?? '—', $n['total_trades'] ?? '—'],
        ['Closed / Wins / Losses', ($o['closed_trades'] ?? '') . ' / ' . ($o['wins'] ?? '') . ' / ' . ($o['losses'] ?? ''), ($n['closed_trades'] ?? '') . ' / ' . ($n['wins'] ?? '') . ' / ' . ($n['losses'] ?? '')],
        ['Win rate', $pct($o['win_rate'] ?? null), $pct($n['win_rate'] ?? null)],
        ['Gross P&L', $m2($o['gross_pnl'] ?? null), $m2($n['gross_pnl'] ?? null)],
        ['Fees', $m2($o['total_fees'] ?? null), $m2($n['total_fees'] ?? null)],
        ['Net P&L row (before: sum of net, after: gross - fees)', $m2($o['net_pnl'] ?? null), $m2($n['net_before_funding'] ?? null)],
        ['Funding', $m2(-abs((float) ($o['funding_adjustment'] ?? 0))), $m2(-($n['funding_total'] ?? 0))],
        ['Net after funding', $m2($o['net_pnl_after_funding'] ?? null), $m2($n['net_pnl_after_funding'] ?? null)],
        ['Avg win / Avg loss', $m2($o['avg_win'] ?? null) . ' / ' . $m2($o['avg_loss'] ?? null), $m2($n['avg_win'] ?? null) . ' / ' . $m2($n['avg_loss'] ?? null)],
        ['Profit factor', (string) ($o['profit_factor'] ?? '—'), $n['profit_factor'] ?? (($n['profit_factor_infinite'] ?? false) ? '∞' : '—')],
        ['Avg R', $m2($o['avg_r'] ?? null), $m2($n['avg_r'] ?? null) . ' (' . ($n['r_count'] ?? 0) . ' with R)'],
        ['Max drawdown', $pct($o['max_drawdown_pct'] ?? null), $pct($n['max_drawdown_pct'] ?? null)],
        ['Drawdown end of month', '—', $pct($n['month_end_drawdown_pct'] ?? null)],
        ['Current drawdown (now)', $pct($o['current_drawdown_pct'] ?? null), $pct($n['current_drawdown_pct'] ?? null)],
        ['Streak', $streak($o), $streak($n)],
        ['Ladder adherence', $pct($oSi['ladder_adherence_rate'] ?? null) . ' of ' . ($oSi['sized_n'] ?? 0), $pct($nSi['ladder_adherence_rate'] ?? null) . ' of ' . ($nSi['sized_n'] ?? 0)],
        ['Tier breaches', (string) ($oSi['tier_breach_count'] ?? '—'), (string) ($nSi['tier_breach_count'] ?? '—')],
        ['Worst deviation', $pct($oSi['worst_deviation'] ?? null), $pct($nSi['worst_deviation'] ?? null)],
        ['Sized no tier / closed no SL', '—', ($nSi['no_tier_n'] ?? 0) . ' / ' . ($nSi['no_sl_closed_n'] ?? 0)],
        ['Deviation by month (signed)', implode(', ', array_map(fn($r) => "{$r['month']} {$r['avg_deviation_pct']}%", $oSi['deviation_by_month'] ?? [])),
            implode(', ', array_map(fn($r) => "{$r['month']} {$r['avg_deviation_pct']}% (|{$r['avg_abs_deviation_pct']}|%)", $nSi['deviation_by_month'] ?? []))],
        ['$/R winners / losers', $m2(is_numeric($oSi['dollars_per_R_winners'] ?? null) ? $oSi['dollars_per_R_winners'] : null) . ' / ' . $m2(is_numeric($oSi['dollars_per_R_losers'] ?? null) ? $oSi['dollars_per_R_losers'] : null),
            $m2(is_numeric($nSi['dollars_per_R_winners'] ?? null) ? $nSi['dollars_per_R_winners'] : null) . ' / ' . $m2(is_numeric($nSi['dollars_per_R_losers'] ?? null) ? $nSi['dollars_per_R_losers'] : null)],
    ];
}

$chs = $db->prepare('SELECT id, name, is_active FROM challenges WHERE user_id=? ORDER BY id');
$chs->execute([$uid]);
$challenges = $chs->fetchAll();
$origActive = array_column($challenges, 'is_active', 'id');
echo "# Statistics before ($oldTag) and after, user $uid\n\nGenerated " . gmdate('Y-m-d H:i') . " UTC from a dump; live was not contacted. Old months go by open date, new by close date.\n";
foreach ($challenges as $c) {
    $db->prepare('UPDATE challenges SET is_active = (id = ?) WHERE user_id = ?')->execute([$c['id'], $uid]);
    $ms = $db->prepare("SELECT DISTINCT DATE_FORMAT(d, '%Y-%m') AS ym FROM (SELECT trade_date AS d FROM trades WHERE challenge_id=? AND source <> 'backtest'
                        UNION SELECT DATE(time_out) FROM trades WHERE challenge_id=? AND source <> 'backtest' AND time_out IS NOT NULL) x ORDER BY ym");
    $ms->execute([$c['id'], $c['id']]);
    foreach (array_merge([null], array_column($ms->fetchAll(), 'ym')) as $ym) {
        $o = stats('old', $uid, $ym); $n = stats('new', $uid, $ym);
        echo "\n## {$c['name']} (#{$c['id']}) — " . ($ym ?? 'All months') . "\n\n| Figure | Before | After |\n|---|---|---|\n";
        foreach (rows($o, $n, $m2, $pct) as [$k, $a, $b]) echo "| $k | $a | $b" . ((string) $a !== (string) $b ? ' **(changed)**' : '') . " |\n";
    }
}
foreach ($origActive as $id => $a) $db->prepare('UPDATE challenges SET is_active=? WHERE id=?')->execute([$a, $id]);
