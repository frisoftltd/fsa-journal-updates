<?php
// HyroImportController self-test against a throwaway MariaDB it starts itself (never the live DB).
// Run: php app/tests/hyro_import_controller_test.php   (set HYRO_TEST_MARIADB_BIN to the MariaDB bin dir if not default)

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/controllers/HyroImportController.php';
$F = require __DIR__ . '/fixtures/hyro_sample.php';
extract($F);

$pass = 0; $fail = 0;
function check(string $name, $actual, $expected): void {
    global $pass, $fail;
    $ok = (is_float($expected) && is_numeric($actual)) ? abs((float) $actual - $expected) < 0.00005 : $actual === $expected;
    if ($ok) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
}
function throwsImport(string $name, callable $fn, string $needle): void {
    try { $fn(); check("$name (should throw)", 'no exception', 'exception'); }
    catch (HyroImportException | HyroParseException $e) {
        $ok = stripos($e->getMessage(), $needle) !== false;
        check($name, $ok, true);
        if (!$ok) fwrite(STDERR, "  message: " . $e->getMessage() . "\n");
    }
}

// ---- static checks (no database)
$ctl = file_get_contents(__DIR__ . '/../includes/controllers/HyroImportController.php');
foreach (['funding_adjustment', 'UPDATE challenges', 'stop_loss=?', 'take_profit=?', 'strategy_id=?', 'notes=?', 'trade_date=?', 'DELETE', 'trade_journal', 'trade_variables'] as $needle) {
    check("controller never contains \"$needle\"", str_contains($ctl, $needle), false);
}
$router = file_get_contents(__DIR__ . '/../includes/router.php');
check('router: preview route', str_contains($router, "'preview_hyro_import'   => ['HyroImportController', 'preview']"), true);
check('router: confirm route', str_contains($router, "'confirm_hyro_import'   => ['HyroImportController', 'confirm']"), true);
$api = file_get_contents(__DIR__ . '/../includes/api.php');
check('api.php runs csrfCheck() before the router', strpos($api, 'csrfCheck();') !== false && strpos($api, 'csrfCheck();') < strpos($api, "require_once 'router.php'"), true);
check('api.php requires login first', strpos($api, 'requireLogin();') < strpos($api, 'csrfCheck();'), true);

// ---- throwaway database
function rrmdir(string $d): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) as $f) { if ($f === '.' || $f === '..') continue; is_dir("$d/$f") ? rrmdir("$d/$f") : @unlink("$d/$f"); }
    @rmdir($d);
}
function startTestDb(): array {
    $bin = rtrim(getenv('HYRO_TEST_MARIADB_BIN') ?: 'C:/Program Files/MariaDB 12.3/bin', '/\\');
    foreach (['mariadbd.exe', 'mariadb-install-db.exe', 'mariadb-admin.exe'] as $exe) {
        if (!is_file("$bin/$exe")) return [null, null, "MariaDB binaries not found in $bin"];
    }
    $dir = sys_get_temp_dir() . '/hyro-test-db-' . getmypid() . '-' . uniqid();
    mkdir("$dir/data", 0777, true);
    exec(escapeshellarg("$bin/mariadb-install-db.exe") . ' --datadir=' . escapeshellarg("$dir/data") . ' 2>&1', $o, $rc);
    if ($rc !== 0) { rrmdir($dir); return [null, null, 'mariadb-install-db failed: ' . implode(' ', array_slice($o, -3))]; }
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(stream_socket_get_name($s, false), strrpos(stream_socket_get_name($s, false), ':') + 1);
    fclose($s);
    $proc = proc_open([
        "$bin/mariadbd.exe", '--no-defaults', "--datadir=$dir/data", "--port=$port", '--bind-address=127.0.0.1',
        '--skip-grant-tables', '--skip-name-resolve', '--console', '--innodb-buffer-pool-size=64M', '--max-connections=20',
    ], [0 => ['pipe', 'r'], 1 => ['file', "$dir/out.log", 'w'], 2 => ['file', "$dir/err.log", 'w']], $pipes);
    $cleanup = function () use ($proc, $bin, $port, $dir) {
        static $done = false;
        if ($done) return;
        $done = true;
        exec(escapeshellarg("$bin/mariadb-admin.exe") . " --no-defaults -h127.0.0.1 -P$port -uroot shutdown 2>&1");
        usleep(500000);
        if (is_resource($proc)) { $st = proc_get_status($proc); if ($st['running']) proc_terminate($proc); proc_close($proc); }
        usleep(300000);
        rrmdir($dir);
    };
    register_shutdown_function($cleanup);
    for ($i = 0; $i < 80; $i++) {
        try {
            $pdo = new PDO("mysql:host=127.0.0.1;port=$port", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('CREATE DATABASE hyro_test CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
            $pdo = new PDO("mysql:host=127.0.0.1;port=$port;dbname=hyro_test;charset=utf8mb4", 'root', '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
            ]);
            return [$pdo, $cleanup, null];
        } catch (Throwable $e) { usleep(500000); }
    }
    $cleanup();
    return [null, null, 'MariaDB did not start in time'];
}

// ---- HYRO_TEST_DSN mode: scratch databases on a server you name; the named database itself is never written.
// Returns an error string when the DSN is not acceptable, else null.
function dsnGuard(string $dsn): ?string {
    if (stripos($dsn, 'mysql:') !== 0) return 'DSN must start with "mysql:".';
    $kv = [];
    foreach (explode(';', substr($dsn, 6)) as $part) {
        if (trim($part) === '') continue;
        $eq = strpos($part, '=');
        if ($eq === false) return 'Malformed DSN part "' . $part . '".';
        $k = strtolower(trim(substr($part, 0, $eq)));
        if (isset($kv[$k])) return "DSN repeats \"$k\".";
        $kv[$k] = trim(substr($part, $eq + 1));
    }
    $name = $kv['dbname'] ?? '';
    if ($name === '') return 'DSN must name a database (dbname=...).';
    if (strtolower($name) === 'fundedcontrol') return 'Refusing: "fundedcontrol" is the live database.';
    if (!preg_match('/(check|test)$/', $name)) return "Refusing: database \"$name\" does not end in check or test.";
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) return 'Refusing: database name has unexpected characters.';
    return null;
}
foreach ([
    ['mysql:host=127.0.0.1;dbname=fc_hyro_check', null], ['mysql:host=127.0.0.1;port=3306;dbname=fc_hyro_test', null],
    ['mysql:host=127.0.0.1;dbname=fchyrocheck', null], ['mysql:host=127.0.0.1;dbname=fchyrotest', null], ['mysql:host=127.0.0.1;dbname=fundedcontrolcheck', null],
    ['mysql:host=127.0.0.1;dbname=fundedcheckmate', 'does not end'], ['mysql:host=127.0.0.1;dbname=checkpoint', 'does not end'],
    ['mysql:host=127.0.0.1;dbname=fundedcontrol', 'live'], ['mysql:host=127.0.0.1;dbname=FundedControl', 'live'],
    ['mysql:host=127.0.0.1;dbname=fc_hyro', 'does not end'], ['mysql:host=127.0.0.1;dbname=fc_check_backup', 'does not end'],
    ['mysql:host=127.0.0.1', 'must name'], ['mysql:host=127.0.0.1;dbname=', 'must name'],
    ['mysql:host=127.0.0.1;dbname=fc_check;dbname=fundedcontrol', 'repeats'], ['pgsql:dbname=x_check', 'must start'],
    ['mysql:host=127.0.0.1;dbname=fc check_check', 'unexpected'],
] as [$dsn, $needle]) {
    $r = dsnGuard($dsn);
    check("dsn guard: $dsn", $needle === null ? $r : ($r !== null && stripos($r, $needle) !== false), $needle === null ? null : true);
}

function connectViaDsn(string $dsn): array {
    $err = dsnGuard($dsn);
    if ($err) return [null, null, $err, null];
    $user = getenv('HYRO_TEST_USER') !== false ? getenv('HYRO_TEST_USER') : 'root';
    $pass = getenv('HYRO_TEST_PASS') !== false ? getenv('HYRO_TEST_PASS') : '';
    $opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true];
    try { $named = new PDO($dsn . ';charset=utf8mb4', $user, $pass, $opt); } catch (Throwable $e) { return [null, null, 'Cannot connect: ' . $e->getMessage(), null]; }
    $nameNow = $named->query('SELECT DATABASE()')->fetchColumn();
    if (dsnGuard('mysql:dbname=' . $nameNow) !== null) return [null, null, "Connected database \"$nameNow\" failed the guard.", null];

    $scratch = 'hyro_scratch_' . bin2hex(random_bytes(4)) . '_test';
    $shape = $scratch . '_shape_test';
    $made = [];
    $cleanup = function () use ($named, &$made) {
        foreach (array_reverse($made) as $n) { try { $named->exec("DROP DATABASE IF EXISTS `$n`"); } catch (Throwable $e) { fwrite(STDERR, "Could not drop scratch database $n: " . $e->getMessage() . "\n"); } }
        $made = [];
    };
    register_shutdown_function($cleanup);
    try {
        foreach ([$scratch, $shape] as $n) {
            $named->exec("CREATE DATABASE `$n` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
            $made[] = $n;
        }
        // Real trades table structure of the named database, copied into a scratch database (structure only, no rows).
        $hasTrades = $named->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='trades'")->fetchColumn() > 0;
        if ($hasTrades) $named->exec("CREATE TABLE `$shape`.trades LIKE trades");
        $dsnScratch = preg_replace('/(^|;)dbname=[^;]*/i', '$1dbname=' . $scratch, $dsn);
        $db = new PDO($dsnScratch . ';charset=utf8mb4', $user, $pass, $opt);
        $db->exec("SET SESSION sql_mode=CONCAT(@@sql_mode, ',STRICT_ALL_TABLES')");
        $dsnShape = preg_replace('/(^|;)dbname=[^;]*/i', '$1dbname=' . $shape, $dsn);
        $dbShape = $hasTrades ? new PDO($dsnShape . ';charset=utf8mb4', $user, $pass, $opt) : null;
    } catch (Throwable $e) {
        $cleanup();
        return [null, null, 'Could not create scratch databases (needs CREATE/DROP on hyro_scratch_*): ' . $e->getMessage(), null];
    }
    return [$db, $cleanup, null, ['named' => $nameNow, 'shape' => $dbShape, 'scratch' => $scratch]];
}

$dsnEnv = getenv('HYRO_TEST_DSN');
$dsnInfo = null;
if ($dsnEnv !== false && $dsnEnv !== '') {
    [$db, $cleanup, $why, $dsnInfo] = connectViaDsn($dsnEnv);
    if (!$db) { fwrite(STDERR, "HYRO_TEST_DSN mode refused/failed: $why\n(dsn guard tests: $pass passed, $fail failed)\n"); exit(2); }
} else {
    [$db, $cleanup, $why] = startTestDb();
    if (!$db) {
        fwrite(STDOUT, "DB-backed tests SKIPPED ($why).\nhyro_import_controller_test.php: $pass passed, $fail failed (static checks only)\n");
        exit($fail ? 1 : 0);
    }
}

$ENG = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci';
$db->exec("CREATE TABLE challenges (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, name VARCHAR(100), prop_firm VARCHAR(100), challenge_phase VARCHAR(30),
  starting_balance DECIMAL(14,2) NOT NULL DEFAULT 0, max_drawdown_pct DECIMAL(8,3), daily_loss_limit DECIMAL(14,2), risk_per_trade_pct DECIMAL(8,3),
  profit_target_pct DECIMAL(8,3), funding_adjustment DECIMAL(12,4) NOT NULL DEFAULT 0, max_loss_amt DECIMAL(14,2) NULL, profit_target_amt DECIMAL(14,2) NULL, is_active TINYINT DEFAULT 1) $ENG");
$db->exec("CREATE TABLE trades (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, challenge_id INT NULL, trade_date DATE NOT NULL, session VARCHAR(20) NULL,
  time_in DATETIME NULL, time_out DATETIME NULL, pair VARCHAR(30), direction VARCHAR(10), entry_price DECIMAL(20,12) NULL, stop_loss DECIMAL(20,12) NULL,
  take_profit DECIMAL(20,12) NULL, exit_price DECIMAL(20,12) NULL, lot_size DECIMAL(24,8) NULL, risk_amount DECIMAL(14,4) NULL, fees DECIMAL(12,4) NULL,
  funding DECIMAL(12,4) NULL, pnl DECIMAL(14,4) NULL DEFAULT 0, net_pnl DECIMAL(14,4) NULL, r_multiple DECIMAL(10,4) NULL, result VARCHAR(20) NULL,
  confidence INT NULL, exec_score INT NULL, fib_level VARCHAR(20) NULL, fsa_rules VARCHAR(100) NULL, notes TEXT NULL, screenshot VARCHAR(255) NULL,
  screenshots TEXT NULL, strategy_id INT NULL, emotion_tag VARCHAR(30) NULL, setup_grade VARCHAR(5) NULL, note_saw TEXT NULL, note_why TEXT NULL,
  note_unsure TEXT NULL, source ENUM('manual','import','backtest') NOT NULL DEFAULT 'manual', r_multiple_source ENUM('recorded','estimated') NULL,
  exit_reason VARCHAR(40) NULL, balance_at_entry DECIMAL(14,2) NULL, planned_risk_pct DECIMAL(8,3) NULL, actual_risk_pct DECIMAL(8,3) NULL,
  risk_deviation_pct DECIMAL(8,2) NULL, clean_rep TINYINT NOT NULL DEFAULT 0, balance_at_day_start DECIMAL(14,2) NULL, target_r DECIMAL(8,2) NULL,
  exit_quality VARCHAR(30) NULL, planned_margin DECIMAL(14,2) NULL, leverage DECIMAL(8,2) NULL) $ENG");
$db->exec("CREATE TABLE risk_ladder_tiers (id INT AUTO_INCREMENT PRIMARY KEY, challenge_id INT, lower_balance DECIMAL(14,2), upper_balance DECIMAL(14,2) NULL, risk_pct DECIMAL(8,3), active TINYINT DEFAULT 1) $ENG");
$db->exec("CREATE TABLE trade_journal (id INT AUTO_INCREMENT PRIMARY KEY, trade_id INT, phase VARCHAR(20), emotion_code VARCHAR(30), note TEXT) $ENG");
$db->exec("CREATE TABLE trade_variables (id INT AUTO_INCREMENT PRIMARY KEY, trade_id INT, variable_id INT, value VARCHAR(100)) $ENG");
$db->exec(file_get_contents(__DIR__ . '/../migrations/2026_12_18_0001_add_trades_external_id.sql'));
$cols = array_column($db->query("SHOW COLUMNS FROM trades")->fetchAll(), 'Field');
check('real migration applied: external_source and external_id exist', [in_array('external_source', $cols, true), in_array('external_id', $cols, true)], [true, true]);
$idx = $db->query("SHOW INDEX FROM trades WHERE Key_name='uq_trades_external'")->fetchAll();
check('real migration applied: unique index on (challenge_id, external_source, external_id)', [count($idx), (int) ($idx[0]['Non_unique'] ?? 1)], [3, 0]);
$fidx = $db->query("SHOW INDEX FROM trades WHERE Key_name='idx_trades_external_fingerprint'")->fetchAll();
check('real migration applied: fingerprint column and a NON-unique index on it', [in_array('external_fingerprint', $cols, true), count($fidx), (int) ($fidx[0]['Non_unique'] ?? 0)], [true, 3, 1]);
if ($dsnInfo && $dsnInfo['shape']) {
    $sdb = $dsnInfo['shape'];
    try { $sdb->exec(file_get_contents(__DIR__ . '/../migrations/2026_12_18_0001_add_trades_external_id.sql')); }
    catch (Throwable $e) { check('structure copy: migration applies (error: ' . $e->getMessage() . ')', 'failed', 'applied'); }
    $sc = array_column($sdb->query('SHOW COLUMNS FROM trades')->fetchAll(), 'Field');
    $si = array_column($sdb->query('SHOW INDEX FROM trades')->fetchAll(), 'Key_name');
    check('structure copy of the named database trades table: migration applies cleanly', [in_array('external_source', $sc, true), in_array('external_id', $sc, true), in_array('external_fingerprint', $sc, true), in_array('uq_trades_external', $si, true), in_array('idx_trades_external_fingerprint', $si, true)], [true, true, true, true, true]);
    check('structure copy: re-running the migration is refused (columns exist), so it cannot silently run twice', (function () use ($sdb) { try { $sdb->exec(file_get_contents(__DIR__ . '/../migrations/2026_12_18_0001_add_trades_external_id.sql')); return 'ran'; } catch (Throwable $e) { return 'refused'; } })(), 'refused');
} elseif ($dsnInfo) {
    fwrite(STDOUT, "note: named database has no trades table; structure-copy migration check skipped\n");
}

$NOW = new DateTimeImmutable('2026-12-18 12:00:00', new DateTimeZone('UTC'));
$KEY = '382b05b9-fc30-4997-b40f-28a3bb60981d';
const ALLOWED_CHANGES = ['exit_price', 'lot_size', 'pnl', 'fees', 'funding', 'net_pnl', 'time_in', 'time_out', 'exit_reason', 'result', 'external_source', 'external_id', 'external_fingerprint',
    'source', 'r_multiple', 'risk_amount', 'r_multiple_source', 'actual_risk_pct', 'risk_deviation_pct', 'target_r', 'clean_rep', 'exit_quality'];

function ctl(PDO $db, int $uid): HyroImportController {
    $r = new ReflectionClass('HyroImportController');
    $i = $r->newInstanceWithoutConstructor();
    foreach (['db' => $db, 'uid' => $uid] as $p => $v) { $prop = $r->getProperty($p); $prop->setAccessible(true); $prop->setValue($i, $v); }
    return $i;
}
function tradeRow(PDO $db, int $id): ?array { $s = $db->prepare('SELECT * FROM trades WHERE id=?'); $s->execute([$id]); return $s->fetch() ?: null; }
function sig(PDO $db): string { return md5(json_encode($db->query('SELECT * FROM trades ORDER BY id')->fetchAll())) . '#' . count($db->query('SELECT id FROM trades')->fetchAll()); }
function sigAll(PDO $db): string {
    $o = [];
    foreach (['trades', 'challenges', 'trade_journal', 'trade_variables', 'risk_ladder_tiers'] as $t) $o[$t] = $db->query("SELECT * FROM $t ORDER BY id")->fetchAll();
    return md5(json_encode($o));
}
function changedCols(array $before, array $after): array { return array_keys(array_filter($after, fn($v, $k) => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH)); }

function manual(PDO $db, array $o): void {
    $d = array_merge([
        'user_id' => 1, 'challenge_id' => 7, 'trade_date' => '2026-12-16', 'session' => 'London', 'pair' => 'SOLUSDT', 'direction' => 'Short',
        'entry_price' => 55.61, 'stop_loss' => 56.8, 'take_profit' => 52.0, 'notes' => 'hand note', 'strategy_id' => 5, 'screenshot' => 'a.png',
        'screenshots' => '["a.png"]', 'note_saw' => 'saw', 'note_why' => 'why', 'note_unsure' => 'unsure', 'confidence' => 4, 'exec_score' => 3,
        'fib_level' => '0.618', 'fsa_rules' => '1,2,3', 'emotion_tag' => 'settled', 'setup_grade' => 'A', 'planned_margin' => 230.78, 'leverage' => 10,
        'planned_risk_pct' => 1.0, 'pnl' => 0, 'source' => 'manual',
    ], $o);
    $db->prepare('INSERT INTO trades (' . implode(',', array_keys($d)) . ') VALUES (' . implode(',', array_fill(0, count($d), '?')) . ')')->execute(array_values($d));
}
function seed(PDO $db): void {
    foreach (['trade_variables', 'trade_journal', 'trades', 'risk_ladder_tiers', 'challenges'] as $t) $db->exec("DELETE FROM $t");
    $ins = $db->prepare('INSERT INTO challenges (id, user_id, name, prop_firm, challenge_phase, starting_balance, max_drawdown_pct, daily_loss_limit, risk_per_trade_pct) VALUES (?,?,?,?,?,?,?,?,?)');
    $ins->execute([7, 1, 'hyro - buy my First Land', 'HyroTrader', 'Phase 1', 5000, 5, 150, 1]);
    $ins->execute([8, 2, 'Someone else', 'HyroTrader', 'Phase 1', 5000, 5, 150, 1]);
    $ins->execute([9, 1, 'Bitfunded BTC', 'Bitfunded', 'Phase 1', 10000, 10, 500, 0.5]);
    foreach ([7, 8, 9] as $c) $db->exec("INSERT INTO risk_ladder_tiers (challenge_id, lower_balance, upper_balance, risk_pct, active) VALUES ($c, 0, NULL, 1.0, 1)");
    manual($db, ['id' => 326]);
    manual($db, ['id' => 328, 'pair' => 'LTCUSDT', 'direction' => 'Long', 'entry_price' => 40.09, 'stop_loss' => 38.5, 'take_profit' => 44.0, 'trade_date' => '2026-12-17']);
    $db->exec("INSERT INTO trade_journal (trade_id, phase, emotion_code, note) VALUES (326, 'pre_entry', 'settled', 'wrong if it closes above 56.8')");
    $db->exec("INSERT INTO trade_variables (trade_id, variable_id, value) VALUES (326, 1, '1')");
}
function req(array $extra = []): array {
    global $TH, $OH, $DET, $POS;
    return array_merge(['challenge_id' => 7, 'trade_history' => $TH, 'order_history' => $OH, 'details' => $DET, 'positions' => $POS], $extra);
}
function rowOf(array $preview, ?string $key = null): array { return $key ? array_values(array_filter($preview['rows'], fn($r) => $r['key'] === $key))[0] : $preview['rows'][0]; }

// ============ 1. ownership, input validation, wrong firm ============
seed($db);
$before = sigAll($db);
throwsImport('wrong-owner challenge rejected (preview)', fn() => ctl($db, 2)->handlePreview(req(), $NOW), 'Challenge not found');
throwsImport('wrong-owner challenge rejected (confirm)', fn() => ctl($db, 2)->handleConfirm(req(['decisions' => [$KEY => ['action' => 'match', 'trade_id' => 326]]]), $NOW), 'Challenge not found');
throwsImport('another user cannot use this user\'s challenge either', fn() => ctl($db, 1)->handlePreview(req(['challenge_id' => 8]), $NOW), 'Challenge not found');
throwsImport('missing challenge', fn() => ctl($db, 1)->handlePreview(req(['challenge_id' => 0]), $NOW), 'Select a challenge');
throwsImport('nonexistent challenge', fn() => ctl($db, 1)->handlePreview(req(['challenge_id' => 999]), $NOW), 'Challenge not found');
throwsImport('empty trade history', fn() => ctl($db, 1)->handlePreview(req(['trade_history' => '  ']), $NOW), 'Trade History');
throwsImport('Bitfunded paste rejected as Trade History (preview)', fn() => ctl($db, 1)->handlePreview(req(['trade_history' => $BF]), $NOW), 'Bitfunded');
throwsImport('Bitfunded paste rejected as Trade History (confirm)', fn() => ctl($db, 1)->handleConfirm(req(['trade_history' => $BF]), $NOW), 'Bitfunded');
throwsImport('Bitfunded paste rejected as Order History', fn() => ctl($db, 1)->handlePreview(req(['order_history' => $BF]), $NOW), 'Bitfunded');
throwsImport('Bitfunded paste rejected as Details', fn() => ctl($db, 1)->handlePreview(req(['details' => $BF]), $NOW), 'Bitfunded');
throwsImport('unknown source timezone', fn() => ctl($db, 1)->handlePreview(req(['source_tz' => 'Mars/Olympus']), $NOW), 'timezone');
check('rejections wrote nothing', sigAll($db), $before);

// ============ 2. preview is read-only and reports the right thing ============
seed($db);
$before = sigAll($db);
$p = ctl($db, 1)->handlePreview(req(), $NOW);
check('preview: database unchanged', sigAll($db), $before);
$r = rowOf($p);
check('preview: one row, status candidate', [count($p['rows']), $r['status']], [1, 'candidate']);
check('preview: key is the closing order ID', $r['key'], $KEY);
check('preview: single candidate 326 with its stop and R', [count($r['candidates']), $r['candidates'][0]['id'], $r['candidates'][0]['stop_loss'], $r['candidates'][0]['r_multiple']], [1, 326, 56.8, -1.0]);
check('preview: candidate not contested', $r['candidates'][0]['contested'], false);
check('preview: both times shown (local and UTC)', [$r['time_in_local'], $r['time_in_utc'], $r['time_out_local'], $r['time_out_utc']], ['2026-12-16 08:11:02', '2026-12-16 06:11:02', '2026-12-17 12:30:30', '2026-12-17 10:30:30']);
check('preview: net/fees/funding', [$r['net_pnl'], $r['fees'], $r['funding'], $r['pnl'], $r['exit_reason']], [-51.11, 1.87, -0.14, -49.39, 'Stop Loss']);
check('preview: open positions skipped count', $p['skipped_open_positions'], 2);
check('preview: no firm warning for a HyroTrader challenge', $p['warnings'], []);
$p9 = ctl($db, 1)->handlePreview(req(['challenge_id' => 9]), $NOW);
check('preview: non-Hyro challenge warns but does not block', [count($p9['warnings']), count($p9['rows'])], [1, 1]);
check('preview: counts', [$p['counts']['total'], $p['counts']['candidate']], [1, 1]);
$pu = ctl($db, 1)->handlePreview(req(['source_tz' => 'UTC']), $NOW);
check('preview: source zone override shifts stored times', [rowOf($pu)['time_in_utc'], $pu['source_tz']], ['2026-12-16 08:11:02', 'UTC']);

// ============ 3. confirm needs an explicit decision ============
seed($db);
$before = sigAll($db);
$c = ctl($db, 1)->handleConfirm(req(), $NOW);
check('no decision: nothing written', [sigAll($db), $c['no_decision'], $c['matched'], $c['inserted']], [$before, 1, 0, 0]);
$c = ctl($db, 1)->handleConfirm(req(['decisions' => [$KEY => ['action' => 'skip']]]), $NOW);
check('skip decision: nothing written', [sigAll($db), $c['skipped']], [$before, 1]);
throwsImport('decision for a row not in the paste', fn() => ctl($db, 1)->handleConfirm(req(['decisions' => ['nope' => ['action' => 'skip']]]), $NOW), 'not in this paste');
throwsImport('unknown decision action', fn() => ctl($db, 1)->handleConfirm(req(['decisions' => [$KEY => ['action' => 'overwrite']]]), $NOW), 'Unknown decision');
check('rejected decisions wrote nothing', sigAll($db), $before);

// ============ 4. matching writes only execution fields; protected fields untouched ============
seed($db);
$b326 = tradeRow($db, 326);
$b328 = tradeRow($db, 328);
$beforeOther = [$db->query('SELECT * FROM trade_journal')->fetchAll(), $db->query('SELECT * FROM trade_variables')->fetchAll(), $db->query('SELECT * FROM challenges ORDER BY id')->fetchAll()];
$c = ctl($db, 1)->handleConfirm(req([
    'decisions' => [$KEY => ['action' => 'match', 'trade_id' => 326, 'net_pnl' => 5, 'stop_loss' => 1]],
    'net_pnl' => 9999, 'pnl' => 1, 'stop_loss' => 1, 'trades' => [['pair' => 'EVIL']], 'external_id' => 'forged',
]), $NOW);
check('match: counted', [$c['matched'], $c['inserted'], $c['flagged_for_review']], [1, 0, []]);
$a326 = tradeRow($db, 326);
check('match: execution fields written', [$a326['exit_price'] + 0, $a326['lot_size'] + 0, $a326['pnl'] + 0, $a326['fees'] + 0, $a326['funding'] + 0, $a326['net_pnl'] + 0], [56.8, 41.5, -49.39, 1.87, -0.14, -51.11]);
check('match: times stored in UTC', [$a326['time_in'], $a326['time_out']], ['2026-12-16 06:11:02', '2026-12-17 10:30:30']);
check('match: exit reason, result, source, external id', [$a326['exit_reason'], $a326['result'], $a326['source'], $a326['external_source'], $a326['external_id']], ['Stop Loss', 'Loss', 'import', 'hyro', $KEY]);
check('match: R and risk amount from the stop already on the row', [$a326['r_multiple'] + 0, $a326['risk_amount'] + 0, $a326['r_multiple_source']], [-1.0, 49.385, 'recorded']);
check('match: derived risk fields', [$a326['actual_risk_pct'] + 0, $a326['target_r'] + 0, (int) $a326['clean_rep'], $a326['exit_quality']], [0.988, 3.03, 1, 'stopped_valid']);
check('match: posted values were ignored (net_pnl, external_id)', [$a326['net_pnl'] + 0, $a326['external_id']], [-51.11, $KEY]);
foreach (['stop_loss', 'take_profit', 'strategy_id', 'notes', 'screenshot', 'screenshots', 'note_saw', 'note_why', 'note_unsure', 'trade_date', 'entry_price', 'session',
          'confidence', 'exec_score', 'fib_level', 'fsa_rules', 'emotion_tag', 'setup_grade', 'planned_margin', 'leverage', 'planned_risk_pct', 'balance_at_day_start', 'user_id', 'challenge_id', 'pair', 'direction'] as $col) {
    check("match: protected column $col untouched", $a326[$col], $b326[$col]);
}
check('match: only allowed columns changed', array_values(array_diff(changedCols($b326, $a326), ALLOWED_CHANGES)), []);
check('match: other manual trade untouched', tradeRow($db, 328), $b328);
check('match: journal, variables, challenges (funding_adjustment) untouched',
    [$db->query('SELECT * FROM trade_journal')->fetchAll(), $db->query('SELECT * FROM trade_variables')->fetchAll(), $db->query('SELECT * FROM challenges ORDER BY id')->fetchAll()], $beforeOther);

// ============ 5. idempotent re-run ============
$sigAfter = sigAll($db);
$again = ctl($db, 1)->handleConfirm(req(['decisions' => [$KEY => ['action' => 'match', 'trade_id' => 326]]]), $NOW);
check('re-run: no-op (database identical)', sigAll($db), $sigAfter);
check('re-run: reported as already imported', [$again['already_imported'], $again['matched'], $again['inserted']], [1, 0, 0]);
$pAgain = ctl($db, 1)->handlePreview(req(), $NOW);
check('re-run: preview shows already_imported with the row id', [rowOf($pAgain)['status'], rowOf($pAgain)['existing_trade_id']], ['already_imported', 326]);
$pNoDet = ctl($db, 1)->handlePreview(req(['details' => '']), $NOW);
check('re-run without Details: still recognised (by fingerprint), pointing at the same row', [rowOf($pNoDet)['status'], rowOf($pNoDet)['existing_trade_id']], ['already_imported', 326]);
$cNoDet = ctl($db, 1)->handleConfirm(req(['details' => '', 'decisions' => [rowOf($pNoDet)['key'] => ['action' => 'insert']]]), $NOW);
check('re-run without Details: no duplicate inserted, database identical', [sigAll($db), $cNoDet['inserted'], $cNoDet['already_imported']], [$sigAfter, 0, 1]);

// ============ 6. ambiguous candidates and explicit choice ============
seed($db);
manual($db, ['id' => 330, 'entry_price' => 55.60]);
$p = ctl($db, 1)->handlePreview(req(), $NOW);
$r = rowOf($p);
check('ambiguous: status and both candidates listed', [$r['status'], array_column($r['candidates'], 'id')], ['ambiguous', [326, 330]]);
$before = sigAll($db);
$c = ctl($db, 1)->handleConfirm(req(), $NOW);
check('ambiguous without a choice: nothing written', [sigAll($db), $c['no_decision']], [$before, 1]);
throwsImport('ambiguous: a trade outside the candidate list is refused', fn() => ctl($db, 1)->handleConfirm(req(['decisions' => [$KEY => ['action' => 'match', 'trade_id' => 328]]]), $NOW), 'not one of the candidates');
throwsImport('ambiguous: a nonexistent trade is refused', fn() => ctl($db, 1)->handleConfirm(req(['decisions' => [$KEY => ['action' => 'match', 'trade_id' => 999]]]), $NOW), 'not one of the candidates');
check('refused choices wrote nothing', sigAll($db), $before);
$c = ctl($db, 1)->handleConfirm(req(['decisions' => [$KEY => ['action' => 'match', 'trade_id' => 330]]]), $NOW);
check('ambiguous: chosen row updated, the other left open', [tradeRow($db, 330)['external_id'], tradeRow($db, 326)['exit_price'], tradeRow($db, 326)['external_id']], [$KEY, null, null]);
check('ambiguous: R used the chosen row\'s own stop', [tradeRow($db, 330)['r_multiple'] + 0], [-1.0]);

// ============ 7. candidate rules: tolerance, date gate, closed, imported, other challenge, no entry ============
seed($db);
$db->exec('DELETE FROM trades WHERE id=326');
manual($db, ['id' => 340, 'entry_price' => 55.665]);
manual($db, ['id' => 341, 'entry_price' => 55.67]);
manual($db, ['id' => 342, 'trade_date' => '2026-12-18']);
manual($db, ['id' => 343, 'exit_price' => 56.8]);
manual($db, ['id' => 344, 'external_source' => 'hyro', 'external_id' => 'zzz']);
manual($db, ['id' => 345, 'entry_price' => null]);
manual($db, ['id' => 346, 'challenge_id' => 9]);
manual($db, ['id' => 347, 'direction' => 'Long']);
manual($db, ['id' => 348, 'pair' => 'ETHUSDT']);
manual($db, ['id' => 349, 'user_id' => 2, 'challenge_id' => 8]);
manual($db, ['id' => 350, 'trade_date' => '2026-12-17']);
$r = rowOf(ctl($db, 1)->handlePreview(req(), $NOW));
check('candidates: only in-tolerance, open, un-imported, same challenge/pair/direction, dated on or before the close', array_column($r['candidates'], 'id'), [340, 350]);
check('candidates: no-entry-price row listed as unmatchable, not matched', $r['unmatchable_open_trade_ids'], [345]);
check('candidates: 0.0989% is inside the 0.1% tolerance, 0.108% is outside', [in_array(340, array_column($r['candidates'], 'id'), true), in_array(341, array_column($r['candidates'], 'id'), true)], [true, false]);
check('candidates: close-date boundary (same day allowed, later day not)', [in_array(350, array_column($r['candidates'], 'id'), true), in_array(342, array_column($r['candidates'], 'id'), true)], [true, false]);
$db->exec('DELETE FROM trades WHERE id IN (340, 350, 345)');
$r = rowOf(ctl($db, 1)->handlePreview(req(), $NOW));
check('no candidate: status new', [$r['status'], $r['candidates']], ['new', []]);

// ============ 8. insert as new ============
seed($db);
$ethTH = "$TH_HEAD 18 Dec, 01:30 ETHUSDT Long 1 \$100.000 \$101.000 10.00% \$1.00";
$ethOH = "$OH_HEAD 17/12, 23:30:00 ETHUSDT Buy Market Market 1 / 1 \$100.000 \$0.00 Filled";
$ethReq = ['trade_history' => $ethTH, 'order_history' => $ethOH, 'details' => '', 'positions' => ''];
$p = ctl($db, 1)->handlePreview(req($ethReq), $NOW);
$ek = rowOf($p)['key'];
check('new: synthetic key, status new', [str_starts_with($ek, 'syn:'), rowOf($p)['status']], [true, 'new']);
$n0 = count($db->query('SELECT id FROM trades')->fetchAll());
$c = ctl($db, 1)->handleConfirm(req($ethReq + ['decisions' => [$ek => ['action' => 'insert']]]), $NOW);
check('new: inserted once', [$c['inserted'], count($db->query('SELECT id FROM trades')->fetchAll()) - $n0], [1, 1]);
$ins = $db->query("SELECT * FROM trades WHERE external_id='$ek'")->fetch();
check('new: trade_date is the Kigali open date, times are UTC', [$ins['trade_date'], $ins['time_in'], $ins['time_out']], ['2026-12-17', '2026-12-17 21:30:00', '2026-12-17 23:30:00']);
check('new: stop and target stay NULL, source import, hyro, owner and challenge', [$ins['stop_loss'], $ins['take_profit'], $ins['source'], $ins['external_source'], (int) $ins['user_id'], (int) $ins['challenge_id']], [null, null, 'import', 'hyro', 1, 7]);
check('new: result, net, planned risk from the ladder', [$ins['result'], $ins['net_pnl'] + 0, $ins['planned_risk_pct'] + 0, $ins['balance_at_day_start'] + 0], ['Win', 1.0, 1.0, 5000.0]);
$sigAfter = sigAll($db);
$c = ctl($db, 1)->handleConfirm(req($ethReq + ['decisions' => [$ek => ['action' => 'insert']]]), $NOW);
check('new: re-run is a no-op (no duplicate)', [sigAll($db), $c['already_imported'], $c['inserted']], [$sigAfter, 1, 0]);
$dup = $db->prepare("INSERT INTO trades (user_id, challenge_id, trade_date, pair, direction, source, external_source, external_id) VALUES (1, 7, '2026-12-17', 'ETHUSDT', 'Long', 'import', 'hyro', ?)");
try { $dup->execute([$ek]); check('unique index refuses a duplicate external id', 'inserted', 'refused'); } catch (PDOException $e) { check('unique index refuses a duplicate external id', 'refused', 'refused'); }

// ============ 9. never assign one manual row twice ============
seed($db);
$twoTH = "$TH_HEAD 17 Dec, 12:30 SOLUSDT Short 41.5 \$55.610 \$56.800 -22.15% -\$51.11 18 Dec, 09:00 SOLUSDT Short 10 \$55.600 \$55.000 1.08% \$6.00";
$twoReq = ['trade_history' => $twoTH, 'order_history' => '', 'details' => '', 'positions' => ''];
$p = ctl($db, 1)->handlePreview(req($twoReq), $NOW);
check('contested: both rows list 326, flagged as contested', [count($p['rows']), $p['rows'][0]['candidates'][0]['id'], $p['rows'][0]['candidates'][0]['contested'], $p['rows'][1]['candidates'][0]['contested']], [2, 326, true, true]);
$k1 = $p['rows'][0]['key']; $k2 = $p['rows'][1]['key'];
$before = sigAll($db);
throwsImport('contested: choosing 326 for both rows fails', fn() => ctl($db, 1)->handleConfirm(req($twoReq + ['decisions' => [$k1 => ['action' => 'match', 'trade_id' => 326], $k2 => ['action' => 'match', 'trade_id' => 326]]]), $NOW), 'more than one row');
check('contested: failure rolled back (first row not written either)', sigAll($db), $before);
$c = ctl($db, 1)->handleConfirm(req($twoReq + ['decisions' => [$k1 => ['action' => 'match', 'trade_id' => 326], $k2 => ['action' => 'insert']]]), $NOW);
check('contested: one matched, the other inserted as new', [$c['matched'], $c['inserted'], tradeRow($db, 326)['external_id'] === $k1], [1, 1, true]);

// ============ 10. rollback on failure ============
seed($db);
$longSym = 'FAILFAILFAILFAILFAILFAILFAILUSDT'; // 32 chars, pair column is 30: a real insert error without a trigger
$failTH = "$TH_HEAD 17 Dec, 12:30 SOLUSDT Short 41.5 \$55.610 \$56.800 -22.15% -\$51.11 17 Dec, 13:00 $longSym Long 1 \$10.000 \$11.000 10.00% \$1.00";
$failReq = ['trade_history' => $failTH, 'order_history' => '', 'details' => '', 'positions' => ''];
$p = ctl($db, 1)->handlePreview(req($failReq), $NOW);
$fk1 = $p['rows'][0]['key']; $fk2 = $p['rows'][1]['key'];
$before = sigAll($db);
try {
    ctl($db, 1)->handleConfirm(req($failReq + ['decisions' => [$fk1 => ['action' => 'match', 'trade_id' => 326], $fk2 => ['action' => 'insert']]]), $NOW);
    check('rollback: should throw', 'no exception', 'exception');
} catch (HyroImportException $e) {
    check('rollback: message says nothing was written and names the failing row', [str_contains($e->getMessage(), 'nothing was written'), str_contains($e->getMessage(), $longSym), stripos($e->getMessage(), 'too long') !== false], [true, true, true]);
}
check('rollback: the earlier matched row was rolled back, database identical', sigAll($db), $before);
check('rollback: connection is no longer inside a transaction', $db->inTransaction(), false);

// ============ 11. flagged rows and the sign guard ============
seed($db);
$badDet = str_replace('Funding Fee +0.14', 'Funding Fee +1.00', $DET);
$p = ctl($db, 1)->handlePreview(req(['details' => $badDet]), $NOW);
check('flagged: row that does not reconcile is flagged, not offered a candidate', [rowOf($p)['status'], count(rowOf($p)['candidates']) === 0], ['flagged', true]);
$before = sigAll($db);
$c = ctl($db, 1)->handleConfirm(req(['details' => $badDet, 'decisions' => [$KEY => ['action' => 'insert']]]), $NOW);
check('flagged: an explicit decision still writes nothing and is reported', [sigAll($db), count($c['flagged_for_review']), $c['inserted']], [$before, 1, 0]);
$posTH = str_replace('-$51.11', '$8.74', $TH);
$posDet = str_replace(['Total Net PnL -51.11', 'Funding Fee +0.14'], ['Total Net PnL 8.74', 'Funding Fee +60.00'], $DET);
$p = ctl($db, 1)->handlePreview(req(['trade_history' => $posTH, 'details' => $posDet]), $NOW);
check('sign guard: preview shows the Loss-with-positive-net reason on the candidate', str_contains((string) rowOf($p)['candidates'][0]['sign_reason'], 'Loss'), true);
$before = sigAll($db);
$c = ctl($db, 1)->handleConfirm(req(['trade_history' => $posTH, 'details' => $posDet, 'decisions' => [rowOf($p)['key'] => ['action' => 'match', 'trade_id' => 326]]]), $NOW);
check('sign guard: nothing written, reported for review', [sigAll($db), count($c['flagged_for_review']), $c['matched']], [$before, 1, 0]);
$c = ctl($db, 1)->handleConfirm(req(['trade_history' => $posTH, 'details' => $posDet, 'decisions' => [rowOf($p)['key'] => ['action' => 'insert']]]), $NOW);
check('sign guard also blocks inserting as new', [sigAll($db), count($c['flagged_for_review'])], [$before, 1]);

// ============ 12. fingerprint: same trade with and without the Details panel ============
seed($db);
$pD = ctl($db, 1)->handlePreview(req(), $NOW);
$pN = ctl($db, 1)->handlePreview(req(['details' => '']), $NOW);
$fp = rowOf($pD)['fingerprint'];
check('fingerprint identical with and without Details', [rowOf($pN)['fingerprint'], str_starts_with($fp, 'syn:')], [$fp, true]);
check('keys differ: order id vs synthetic', [rowOf($pD)['key'], rowOf($pN)['key']], [$KEY, $fp]);
$pS = ctl($db, 1)->handlePreview(req(['order_history' => '', 'details' => '', 'positions' => '']), $NOW);
check('fingerprint ignores seconds, fees, gross, net (Trade History alone gives the same one)', rowOf($pS)['fingerprint'], $fp);

// 12a. Details first, then no Details
$c = ctl($db, 1)->handleConfirm(req(['decisions' => [$KEY => ['action' => 'match', 'trade_id' => 326]]]), $NOW);
$r326 = tradeRow($db, 326);
check('fingerprint stored on a matched row next to the order id', [$r326['external_id'], $r326['external_fingerprint']], [$KEY, $fp]);
$sigA = sigAll($db);
$p = ctl($db, 1)->handlePreview(req(['details' => '']), $NOW);
check('Details then no Details: recognised via fingerprint', [rowOf($p)['status'], rowOf($p)['existing_trade_id'], rowOf($p)['upgrade_external_id']], ['already_imported', 326, false]);
$c = ctl($db, 1)->handleConfirm(req(['details' => '', 'decisions' => [$fp => ['action' => 'insert']]]), $NOW);
check('Details then no Details: confirm is a no-op, never a duplicate', [sigAll($db), $c['inserted'], $c['already_imported']], [$sigA, 0, 1]);

// 12b. no Details first, then Details (key upgrade)
seed($db);
$c = ctl($db, 1)->handleConfirm(req(['details' => '', 'decisions' => [$fp => ['action' => 'match', 'trade_id' => 326]]]), $NOW);
$r326 = tradeRow($db, 326);
check('no Details first: stored with the synthetic key and fingerprint', [$c['matched'], $r326['external_id'], $r326['external_fingerprint']], [1, $fp, $fp]);
$p = ctl($db, 1)->handlePreview(req(), $NOW);
check('then Details: recognised, flagged as a key upgrade', [rowOf($p)['status'], rowOf($p)['existing_trade_id'], rowOf($p)['upgrade_external_id']], ['already_imported', 326, true]);
$before = sigAll($db);
check('preview does not perform the upgrade', [sigAll($db), tradeRow($db, 326)['external_id']], [$before, $fp]);
$b326 = tradeRow($db, 326);
$c = ctl($db, 1)->handleConfirm(req(), $NOW);
$a326 = tradeRow($db, 326);
check('then Details: external_id upgraded to the order id, nothing inserted', [$a326['external_id'], $a326['external_fingerprint'], $c['upgraded'], $c['inserted'], count($db->query('SELECT id FROM trades')->fetchAll())], [$KEY, $fp, 1, 0, 2]);
check('upgrade changed only external_id', changedCols($b326, $a326), ['external_id']);
$sigU = sigAll($db);
$c = ctl($db, 1)->handleConfirm(req(), $NOW);
check('after the upgrade a re-paste with Details is a no-op', [sigAll($db), $c['upgraded']], [$sigU, 0]);
$c = ctl($db, 1)->handleConfirm(req(['details' => '']), $NOW);
check('and so is a re-paste without Details', [sigAll($db), $c['inserted']], [$sigU, 0]);

// 12c. identical re-paste, both forms
seed($db);
ctl($db, 1)->handleConfirm(req(['decisions' => [$KEY => ['action' => 'match', 'trade_id' => 326]]]), $NOW);
$sigI = sigAll($db);
$c = ctl($db, 1)->handleConfirm(req(['decisions' => [$KEY => ['action' => 'match', 'trade_id' => 326]]]), $NOW);
check('identical re-paste: no-op', [sigAll($db), $c['already_imported'], $c['upgraded']], [$sigI, 1, 0]);

// 12d. two identical closes in the same minute already in the database: ambiguous, never merged
seed($db);
foreach ([['uuid-a', 801], ['uuid-b', 802]] as [$oid, $id]) {
    manual($db, ['id' => $id, 'exit_price' => 56.8, 'source' => 'import', 'external_source' => 'hyro', 'external_id' => $oid, 'external_fingerprint' => $fp]);
}
$pn = ctl($db, 1)->handlePreview(req(['details' => '']), $NOW);
check('same fingerprint on two rows: possible_duplicate listing both', [rowOf($pn)['status'], rowOf($pn)['possible_duplicate_ids'], rowOf($pn)['existing_trade_id']], ['possible_duplicate', [801, 802], null]);
check('possible_duplicate: no candidate is offered to overwrite', rowOf($pn)['candidates'], []);
$before = sigAll($db);
$c = ctl($db, 1)->handleConfirm(req(['details' => '']), $NOW);
check('possible_duplicate without a choice: nothing written', [sigAll($db), $c['no_decision'], $c['upgraded']], [$before, 1, 0]);
$c = ctl($db, 1)->handleConfirm(req(['details' => '', 'decisions' => [$fp => ['action' => 'skip']]]), $NOW);
check('possible_duplicate skip: nothing written', [sigAll($db), $c['skipped']], [$before, 1]);
throwsImport('possible_duplicate: match is not allowed', fn() => ctl($db, 1)->handleConfirm(req(['details' => '', 'decisions' => [$fp => ['action' => 'match', 'trade_id' => 326]]]), $NOW), 'not one of the candidates');
$c = ctl($db, 1)->handleConfirm(req(['details' => '', 'decisions' => [$fp => ['action' => 'insert']]]), $NOW);
check('possible_duplicate insert (explicit choice): one new row, the two existing rows untouched', [$c['inserted'], tradeRow($db, 801)['external_id'], tradeRow($db, 802)['external_id']], [1, 'uuid-a', 'uuid-b']);
$pd = ctl($db, 1)->handlePreview(req(), $NOW);
check('with Details the real order id wins: new key, not a duplicate of uuid-a/uuid-b', rowOf($pd)['status'] === 'already_imported' || rowOf($pd)['status'] === 'candidate' || rowOf($pd)['status'] === 'new', true);

// 12e. same fingerprint but a different real order id is a different trade
seed($db);
manual($db, ['id' => 803, 'exit_price' => 56.8, 'source' => 'import', 'external_source' => 'hyro', 'external_id' => 'uuid-other', 'external_fingerprint' => $fp]);
$p = ctl($db, 1)->handlePreview(req(), $NOW);
check('two real, different order ids with one fingerprint: not treated as a duplicate', rowOf($p)['status'], 'candidate');
$c = ctl($db, 1)->handleConfirm(req(['decisions' => [$KEY => ['action' => 'match', 'trade_id' => 326]]]), $NOW);
check('...and it imports normally', [$c['matched'], tradeRow($db, 803)['external_id']], [1, 'uuid-other']);

// 12f. inserted row stores the fingerprint
seed($db);
$pe = ctl($db, 1)->handlePreview(req($ethReq), $NOW);
ctl($db, 1)->handleConfirm(req($ethReq + ['decisions' => [rowOf($pe)['key'] => ['action' => 'insert']]]), $NOW);
$ins = $db->query("SELECT * FROM trades WHERE pair='ETHUSDT'")->fetch();
check('insert stores the fingerprint', $ins['external_fingerprint'], rowOf($pe)['fingerprint']);

// ---- done
fwrite(STDOUT, "hyro_import_controller_test.php: $pass passed, $fail failed (" . ($dsnInfo ? 'HYRO_TEST_DSN mode, scratch databases on the server of "' . $dsnInfo['named'] . '", server ' : 'throwaway MariaDB ') . $db->query('SELECT VERSION()')->fetchColumn() . ")\n");
$db = null;
$cleanup();
exit($fail ? 1 : 0);
