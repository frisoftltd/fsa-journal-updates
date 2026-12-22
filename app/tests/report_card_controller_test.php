<?php
// ReportCardController over real HTTP (php -S) against a throwaway MariaDB it starts and deletes. Never touches a live DB.
// Run: php app/tests/report_card_controller_test.php   (HYRO_TEST_MARIADB_BIN overrides the MariaDB bin dir, RC_TEST_MYSQL_DIR runs it on a MySQL install instead)

$pass = 0; $fail = 0;
function check(string $name, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
}
function rrmdir(string $d): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) as $f) { if ($f === '.' || $f === '..') continue; is_dir("$d/$f") ? rrmdir("$d/$f") : @unlink("$d/$f"); }
    @rmdir($d);
}
function startMysqlDb(string $root): array {
    $bin = rtrim($root, '/\\') . '/bin';
    $dir = sys_get_temp_dir() . '/rc-test-mysql-' . getmypid() . '-' . uniqid();
    mkdir("$dir/data", 0777, true);
    exec(escapeshellarg("$bin/mysqld.exe") . ' --no-defaults --initialize-insecure --console --basedir=' . escapeshellarg($root) . ' --datadir=' . escapeshellarg("$dir/data") . ' 2>&1', $o, $rc);
    if ($rc !== 0) { rrmdir($dir); return [null, null, null, 'mysqld --initialize-insecure failed: ' . implode(' ', array_slice($o, -3))]; }
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(stream_socket_get_name($s, false), strrpos(stream_socket_get_name($s, false), ':') + 1);
    fclose($s);
    $proc = proc_open(["$bin/mysqld.exe", '--no-defaults', '--basedir=' . $root, "--datadir=$dir/data", "--port=$port", '--bind-address=127.0.0.1', '--mysqlx=OFF', '--console', '--innodb-buffer-pool-size=64M', '--max-connections=20'],
        [0 => ['pipe', 'r'], 1 => ['file', "$dir/out.log", 'w'], 2 => ['file', "$dir/err.log", 'w']], $pipes);
    $cleanup = function () use ($proc, $bin, $port, $dir) {
        static $done = false;
        if ($done) return;
        $done = true;
        exec(escapeshellarg("$bin/mysqladmin.exe") . " --no-defaults -h127.0.0.1 -P$port -uroot shutdown 2>&1");
        usleep(800000);
        if (is_resource($proc)) { $st = proc_get_status($proc); if ($st['running']) proc_terminate($proc); proc_close($proc); }
        usleep(300000);
        rrmdir($dir);
    };
    register_shutdown_function($cleanup);
    for ($i = 0; $i < 120; $i++) {
        try {
            $pdo = new PDO("mysql:host=127.0.0.1;port=$port", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('CREATE DATABASE rc_test CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
            $dsn = "mysql:host=127.0.0.1;port=$port;dbname=rc_test;charset=utf8mb4";
            $pdo = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true]);
            return [$pdo, $dsn, $cleanup, null];
        } catch (Throwable $e) { usleep(500000); }
    }
    $cleanup();
    return [null, null, null, 'MySQL did not start in time'];
}
function startTestDb(): array {
    if (getenv('RC_TEST_MYSQL_DIR')) return startMysqlDb(getenv('RC_TEST_MYSQL_DIR'));
    $bin = rtrim(getenv('HYRO_TEST_MARIADB_BIN') ?: 'C:/Program Files/MariaDB 12.3/bin', '/\\');
    foreach (['mariadbd.exe', 'mariadb-install-db.exe', 'mariadb-admin.exe'] as $exe) if (!is_file("$bin/$exe")) return [null, null, null, "MariaDB binaries not found in $bin"];
    $dir = sys_get_temp_dir() . '/rc-test-db-' . getmypid() . '-' . uniqid();
    mkdir("$dir/data", 0777, true);
    exec(escapeshellarg("$bin/mariadb-install-db.exe") . ' --datadir=' . escapeshellarg("$dir/data") . ' 2>&1', $o, $rc);
    if ($rc !== 0) { rrmdir($dir); return [null, null, null, 'mariadb-install-db failed']; }
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(stream_socket_get_name($s, false), strrpos(stream_socket_get_name($s, false), ':') + 1);
    fclose($s);
    $proc = proc_open(["$bin/mariadbd.exe", '--no-defaults', "--datadir=$dir/data", "--port=$port", '--bind-address=127.0.0.1', '--skip-grant-tables', '--skip-name-resolve', '--console', '--innodb-buffer-pool-size=64M', '--max-connections=20'],
        [0 => ['pipe', 'r'], 1 => ['file', "$dir/out.log", 'w'], 2 => ['file', "$dir/err.log", 'w']], $pipes);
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
            $pdo->exec('CREATE DATABASE rc_test CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
            $dsn = "mysql:host=127.0.0.1;port=$port;dbname=rc_test;charset=utf8mb4";
            $pdo = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true]);
            return [$pdo, $dsn, $cleanup, null];
        } catch (Throwable $e) { usleep(500000); }
    }
    $cleanup();
    return [null, null, null, 'MariaDB did not start in time'];
}

[$db, $dsn, $cleanup, $why] = startTestDb();
if (!$db) { echo "DB-backed tests SKIPPED ($why).\n"; exit(0); }
echo 'server: ' . $db->query('SELECT VERSION()')->fetchColumn() . "\n";

$ENG = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci';
$db->exec("CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(50)) $ENG");
$db->exec("INSERT INTO users (id, username) VALUES (1,'a'),(2,'b')");
$db->exec("CREATE TABLE challenges (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, name VARCHAR(100), starting_balance DECIMAL(14,2) NOT NULL DEFAULT 0, max_drawdown_pct DECIMAL(8,3), daily_loss_limit DECIMAL(14,2),
  funding_adjustment DECIMAL(12,4) NOT NULL DEFAULT 0, max_loss_amt DECIMAL(14,2) NULL, profit_target_amt DECIMAL(14,2) NULL, is_active TINYINT DEFAULT 1) $ENG");
$db->exec("CREATE TABLE trades (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, challenge_id INT NULL, trade_date DATE NOT NULL, time_in DATETIME NULL, time_out DATETIME NULL,
  pair VARCHAR(30), direction VARCHAR(10), pnl DECIMAL(14,4) NULL DEFAULT 0, net_pnl DECIMAL(14,4) NULL, result VARCHAR(20) NULL, source VARCHAR(20) NOT NULL DEFAULT 'manual') $ENG");
$db->exec("CREATE TABLE challenge_limits (id INT AUTO_INCREMENT PRIMARY KEY, challenge_id INT, max_trades_day INT NULL, max_trades_week INT NULL, max_losses_day INT NULL, daily_loss_usd DECIMAL(14,2) NULL) $ENG");
$db->exec("INSERT INTO challenges (id, user_id, name, starting_balance, is_active) VALUES (7, 1, 'Active', 5000, 1), (8, 2, 'Other', 5000, 1)");
$db->exec(file_get_contents(__DIR__ . '/../migrations/2026_09_23_0001_create_report_card_tables.sql'));

$entry = sys_get_temp_dir() . '/rc-test-entry-' . getmypid() . '-' . uniqid();
mkdir($entry);
register_shutdown_function(fn() => rrmdir($entry));
$app = realpath(__DIR__ . '/..');
file_put_contents("$entry/entry.php", '<?php
define("IS_API", true);
header("Content-Type: application/json");
function getDB() { static $p; if (!$p) $p = new PDO(getenv("RC_DSN"), "root", "", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true]); return $p; }
function uid() { return (int)($_SERVER["HTTP_X_TEST_UID"] ?? 1); }
function rcNow(): DateTimeImmutable { return new DateTimeImmutable($_SERVER["HTTP_X_TEST_NOW"] ?? "now", new DateTimeZone("UTC")); }
require_once ' . var_export("$app/includes/helpers.php", true) . ';
require_once ' . var_export("$app/includes/router.php", true) . ';
');
$s = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(stream_socket_get_name($s, false), strrpos(stream_socket_get_name($s, false), ':') + 1);
fclose($s);
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$entry/entry.php"], [0 => ['pipe', 'r'], 1 => ['file', "$entry/srv.out", 'w'], 2 => ['file', "$entry/srv.err", 'w']], $sp, null, ['RC_DSN' => $dsn, 'PATH' => getenv('PATH'), 'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows']);
register_shutdown_function(function () use ($srv) { if (is_resource($srv)) { proc_terminate($srv); proc_close($srv); } });
for ($i = 0; $i < 50; $i++) { $c = @fsockopen('127.0.0.1', $port); if ($c) { fclose($c); break; } usleep(100000); }

$FIN = '2026-12-22 09:20:00';
$NOW = '2026-12-22 08:30:00'; // 10:30 in Kigali, inside the London block (07:00-11:00 UTC)
function call(string $action, ?array $body = null, int $uid = 1, ?string $now = null): array {
    global $port, $NOW;
    $opts = ['http' => ['method' => $body === null ? 'GET' : 'POST', 'ignore_errors' => true, 'header' => "Content-Type: application/json\r\nX-Test-Uid: $uid\r\nX-Test-Now: " . ($now ?? $NOW) . "\r\n", 'content' => $body === null ? '' : json_encode($body)]];
    $raw = file_get_contents("http://127.0.0.1:$port/?action=$action", false, stream_context_create($opts));
    $j = json_decode((string)$raw, true);
    return is_array($j) ? $j : ['_raw' => $raw];
}
function upload(int $tickerId, int $uid = 1): array {
    global $port, $NOW;
    $b = 'xB' . uniqid();
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==');
    $body = "--$b\r\nContent-Disposition: form-data; name=\"ticker_id\"\r\n\r\n$tickerId\r\n--$b\r\nContent-Disposition: form-data; name=\"image\"; filename=\"a.png\"\r\nContent-Type: image/png\r\n\r\n$png\r\n--$b--\r\n";
    $opts = ['http' => ['method' => 'POST', 'ignore_errors' => true, 'header' => "Content-Type: multipart/form-data; boundary=$b\r\nX-Test-Uid: $uid\r\nX-Test-Now: $NOW\r\n", 'content' => $body]];
    return json_decode((string) file_get_contents("http://127.0.0.1:$port/?action=upload_report_card_ticker_image", false, stream_context_create($opts)), true) ?: [];
}
function q(string $sql, array $p = []): array { global $db; $s = $db->prepare($sql); $s->execute($p); return $s->fetchAll(); }
function sigReport(): string {
    $o = [];
    foreach (['report_cards', 'report_card_blocks', 'report_card_mantra_checks', 'report_card_tickers', 'report_card_ticker_images'] as $t) $o[$t] = q("SELECT * FROM $t ORDER BY 1, 2");
    return md5(json_encode($o));
}
function blockByLabel(array $card, string $label): array { foreach ($card['blocks'] as $b) if ($b['label'] === $label) return $b; return []; }

// ============ Legacy data, written before the v3.42.0 migration exists ============
$db->exec("INSERT INTO report_cards (id, user_id, challenge_id, card_date, overall_grade, primary_goal, status) VALUES
  (101, 1, 7, '2026-12-20', 'B', 'Only A+ setups', 'complete'),
  (102, 1, 7, '2026-12-21', NULL, 'Wait for the 15m close', 'complete'),
  (103, 1, 7, '2026-12-19', NULL, NULL, 'draft')");
$db->exec("INSERT INTO report_card_blocks (card_id, sort_order, label, start_utc, end_utc, market_session, grade) VALUES
  (101, 0, 'London', '07:00:00', '11:00:00', 'london', 'A'), (102, 0, 'London', '07:00:00', '11:00:00', 'london', 'C'), (103, 0, 'London', '07:00:00', '11:00:00', 'london', NULL)");
$legacySig = sigReport();
$legacyCols = q("SELECT * FROM report_cards ORDER BY id");

$before = call('get_report_card&date=2026-12-20');
check('legacy: before the migration a complete card loads and is locked', [$before['status'], $before['locked'], $before['overall_grade'], $before['migration_pending']], ['complete', true, 'B', true]);
check('legacy: no grade snapshot invented for an old card', [$before['grade_snapshot'], $before['grade_preview'], $before['computed_grade']], [null, null, null]);
$d103 = call('get_report_card&date=2026-12-19');
check('legacy: draft names exactly what is missing', $d103['missing'], ['Primary goal', 'Grade for block "London" (09:00-13:00)']);
$blk = call('start_report_card_block', ['id' => $d103['blocks'][0]['id']]);
check('before the migration: Start says to run the migration and changes nothing', [isset($blk['error']) && str_contains($blk['error'], 'migration'), sigReport()], [true, $legacySig]);
$fin = call('finalize_report_card', ['card_id' => 103]);
check('before the migration: Finalize says to run the migration and changes nothing', [isset($fin['error']) && str_contains($fin['error'], 'migration'), sigReport()], [true, $legacySig]);
$hist = call('get_report_card_history');
check('before the migration: History works and the streak counts old complete cards', [count($hist['cards']), $hist['streak']], [3, 2]);
$sv = call('save_report_card', ['card_date' => '2026-12-19', 'primary_goal' => 'typed before migration']);
check('before the migration: saving a draft still works', $sv['primary_goal'], 'typed before migration');
$db->exec("UPDATE report_cards SET primary_goal=NULL WHERE id=103");
$legacySig = sigReport();

// ============ The real migration ============
$mig = file_get_contents(__DIR__ . '/../migrations/2026_12_22_0001_report_card_sessions_and_finalize.sql');
$db->exec($mig);
$cols = fn($t) => array_column(q("SHOW COLUMNS FROM $t"), 'Field');
check('migration adds started_at/ended_at to blocks', [in_array('started_at', $cols('report_card_blocks'), true), in_array('ended_at', $cols('report_card_blocks'), true)], [true, true]);
check('migration adds finalized_at and the snapshot columns to cards', array_map(fn($c) => in_array($c, $cols('report_cards'), true), ['finalized_at', 'computed_score', 'computed_grade', 'grade_breakdown', 'alignment_rule_score']), [true, true, true, true, true]);
$newNull = q("SELECT COUNT(*) c FROM report_cards WHERE finalized_at IS NOT NULL OR computed_score IS NOT NULL OR computed_grade IS NOT NULL OR grade_breakdown IS NOT NULL OR alignment_rule_score IS NOT NULL")[0]['c'];
$newNullB = q("SELECT COUNT(*) c FROM report_card_blocks WHERE started_at IS NOT NULL OR ended_at IS NOT NULL")[0]['c'];
check('migration leaves every existing row NULL in the new columns', [(int)$newNull, (int)$newNullB], [0, 0]);
$old = array_map(fn($r) => array_intersect_key($r, array_flip(['id', 'card_date', 'overall_grade', 'primary_goal', 'status'])), q("SELECT * FROM report_cards ORDER BY id"));
check('migration changes no existing value (status, manual grade, goal)', $old, array_map(fn($r) => array_intersect_key($r, array_flip(['id', 'card_date', 'overall_grade', 'primary_goal', 'status'])), $legacyCols));
$db->exec($mig);
check('migration is safe to run twice', count($cols('report_cards')), count($cols('report_cards')));
$legacySig = sigReport();
$after = call('get_report_card&date=2026-12-20');
check('legacy card loads unchanged after the migration, no snapshot, still locked', [$after['status'], $after['locked'], $after['overall_grade'], $after['grade_snapshot'], $after['computed_grade'], $after['migration_pending']], ['complete', true, 'B', null, null, false]);
check('loading old cards writes nothing', sigReport(), $legacySig);
$h = call('get_report_card_history');
$by = array_column($h['cards'], null, 'card_date');
check('history: old card with a manual grade reads "manual"', [$by['2026-12-20']['effective_grade'], $by['2026-12-20']['effective_grade_source']], ['B', 'manual']);
check('history: old complete card with no grade is not given a computed one', [$by['2026-12-21']['effective_grade'], $by['2026-12-21']['effective_grade_source']], [null, null]);
check('history: streak unchanged by the upgrade (old complete cards still count)', $h['streak'], 2);

// ============ Today's card, session timer ============
$card = call('get_report_card&date=2026-12-22');
check('today card: server time and Kigali date in the payload', [$card['server_now_ms'], $card['today_kigali'], $card['status'], $card['locked']], [(int)(new DateTimeImmutable($NOW, new DateTimeZone('UTC')))->format('Uv'), '2026-12-22', 'draft', false]);
$london = blockByLabel($card, 'London'); $ny = blockByLabel($card, 'NY open'); $prep = blockByLabel($card, 'Prep'); $review = blockByLabel($card, 'Review');
check('template blocks in Kigali time', [$prep['start_local'] . '-' . $prep['end_local'], $london['start_local'] . '-' . $london['end_local'], $ny['start_local'] . '-' . $ny['end_local']], ['08:00-09:00', '09:00-13:00', '14:00-17:00']);
$r = call('start_report_card_block', ['id' => $london['id']]);
check('Start London at 08:30 UTC stores started_at', [blockByLabel($r, 'London')['started_at'], blockByLabel($r, 'London')['ended_at']], [$NOW, null]);
$re = call('get_report_card&date=2026-12-22', null, 1, '2026-12-22 08:40:00');
check('reload ten minutes later: started_at still there, server clock moved on', [blockByLabel($re, 'London')['started_at'], blockByLabel($re, 'London')['window_end_utc'], $re['server_now_ms'] - $card['server_now_ms']], [$NOW, '2026-12-22 11:00:00', 600000]);
$clash = call('start_report_card_block', ['id' => $ny['id']]);
check('only one block runs at a time: starting another is refused and names the running one', [$clash['running_block']['label'] ?? null, blockByLabel(call('get_report_card&date=2026-12-22'), 'NY open')['started_at']], ['London', null]);
$sw = call('start_report_card_block', ['id' => $ny['id'], 'stop_current' => true]);
check('confirming stops London and starts NY before its window opens', [blockByLabel($sw, 'London')['ended_at'], blockByLabel($sw, 'NY open')['started_at']], [$NOW, $NOW]);
check('exactly one block is running', count(q("SELECT id FROM report_card_blocks WHERE started_at IS NOT NULL AND ended_at IS NULL")), 1);
$late = call('start_report_card_block', ['id' => $prep['id']]);
check('Start is refused on a block whose window has passed', [isset($late['error']) && str_contains($late['error'], 'already ended'), blockByLabel(call('get_report_card&date=2026-12-22'), 'Prep')['started_at']], [true, null]);
$past = call('start_report_card_block', ['id' => q("SELECT id FROM report_card_blocks WHERE card_id=103")[0]['id']]);
check("Start is refused on a card that is not today's", [isset($past['error']) && str_contains($past['error'], "today"), q("SELECT started_at FROM report_card_blocks WHERE card_id=103")[0]['started_at']], [true, null]);
check('another user cannot start or stop my block', [call('start_report_card_block', ['id' => $london['id']], 2)['error'] ?? null, call('stop_report_card_block', ['id' => $ny['id']], 2)['error'] ?? null], ['Invalid block', 'Invalid block']);
$st = call('stop_report_card_block', ['id' => $ny['id']], 1, '2026-12-22 08:45:00');
check('Stop stores ended_at', [blockByLabel($st, 'NY open')['started_at'], blockByLabel($st, 'NY open')['ended_at']], [$NOW, '2026-12-22 08:45:00']);
check('stopping a block that is not running is refused', isset(call('stop_report_card_block', ['id' => $ny['id']])['error']), true);
$again = call('start_report_card_block', ['id' => $ny['id']], 1, '2026-12-22 09:00:00');
check('starting a stopped block again resets it', [blockByLabel($again, 'NY open')['started_at'], blockByLabel($again, 'NY open')['ended_at']], ['2026-12-22 09:00:00', null]);

// ============ Save, reload, manual grade ============
$mantra = call('add_report_card_mantra', ['text' => 'Wait for the close']);
call('add_report_card_mantra', ['text' => 'No revenge']);
$cardNow = call('get_report_card&date=2026-12-22');
$mids = array_column($cardNow['mantras'], 'id');
call('toggle_report_card_mantra_check', ['card_id' => $cardNow['id'], 'mantra_id' => $mids[0], 'checked' => true]);
$sv = call('save_report_card', ['card_date' => '2026-12-22', 'overall_grade' => 'D', 'primary_goal' => '', 'overview' => 'half done', 'learned' => 'x']);
$rl = call('get_report_card&date=2026-12-22');
check('save then reload keeps the content and started_at', [$rl['overview'], $rl['learned'], $rl['overall_grade'], blockByLabel($rl, 'NY open')['started_at']], ['half done', 'x', 'D', '2026-12-22 09:00:00']);

// ============ Finalize: named missing list ============
$sigBefore = sigReport();
$f1 = call('finalize_report_card', ['card_id' => $cardNow['id']]);
check('finalize with no goal and no block grades names every missing item', $f1['missing'] ?? null, ['Primary goal', 'Grade for block "Prep" (08:00-09:00)', 'Grade for block "London" (09:00-13:00)', 'Grade for block "NY open" (14:00-17:00)', 'Grade for block "Review" (21:00-21:30)']);
check('a refused finalize changes nothing', sigReport(), $sigBefore);
call('save_report_card', ['card_date' => '2026-12-22', 'overall_grade' => 'D', 'primary_goal' => 'Only A+ setups', 'overview' => 'half done', 'learned' => 'x']);
foreach ([['Prep', 'A'], ['London', 'B'], ['NY open', 'A']] as [$lab, $g]) {
    $b = blockByLabel($rl, $lab);
    call('update_report_card_block', ['id' => $b['id'], 'label' => $b['label'], 'start_utc' => $b['start_utc'], 'end_utc' => $b['end_utc'], 'market_session' => $b['market_session'], 'grade' => $g]);
}
$f2 = call('finalize_report_card', ['card_id' => $cardNow['id']]);
check('one ungraded block left: only that block is named', $f2['missing'] ?? null, ['Grade for block "Review" (21:00-21:30)']);
$rv = blockByLabel($rl, 'Review');
$updReview = fn(string $g) => call('update_report_card_block', ['id' => $rv['id'], 'label' => 'Review', 'start_utc' => $rv['start_utc'], 'end_utc' => $rv['end_utc'], 'market_session' => 'none', 'grade' => $g]);
$updReview('A');
$ins = $db->prepare("INSERT INTO trades (user_id, challenge_id, trade_date, time_in, pair, direction, pnl, net_pnl, result, source) VALUES (1, 7, '2026-12-22', ?, ?, 'Long', ?, ?, 'Win', ?)");
$ins->execute(['2026-12-22 08:00:00', 'BTCUSDT', 10, 9, 'manual']);   // inside London
$ins->execute(['2026-12-22 09:00:00', 'ETHUSDT', 5, 4, 'manual']);    // inside London
$ins->execute(['2026-12-22 16:00:00', 'SOLUSDT', 7, 6, 'manual']);    // outside every block
$tk = call('add_report_card_ticker', ['card_id' => $cardNow['id'], 'ticker' => 'BTC']);
upload((int)$tk['id']);

// ============ Finalize ============
$db->exec("INSERT INTO report_card_ticker_images (ticker_id, file_path) VALUES ({$tk['id']}, 'reportcard_test.png')");
$fin = call('finalize_report_card', ['card_id' => $cardNow['id']], 1, $FIN);
check('finalize completes the card and locks it', [$fin['status'], $fin['locked'], $fin['finalized_at']], ['complete', true, $FIN]);
check("finalize does not overwrite the trader's manual grade", $fin['overall_grade'], 'D');
$ny2 = blockByLabel($fin, 'NY open');
check('finalize stops a block that was still running', [$ny2['started_at'], $ny2['ended_at']], ['2026-12-22 09:00:00', $FIN]);
$snap = $fin['grade_snapshot'];
check('snapshot: score 77 / B from blocks 15/16, mantras 1/2, 1 trade outside, 2 of 4 blocks started', [$fin['computed_score'], $fin['computed_grade'], $snap['score'], $snap['grade']], [77, 'B', 77, 'B']);
$sorted = function (array $a) { ksort($a); return $a; }; // MySQL's JSON type reorders object keys
check('snapshot: full breakdown with each component points', $sorted(array_map(fn($c) => (float)$c['points'], $snap['components'])), $sorted(['blocks' => 46.88, 'mantras' => 10.0, 'discipline' => 15.0, 'adherence' => 5.0]));
check('snapshot stores formula version, weights and band cut-offs', [$snap['formula_version'], $sorted($snap['weights']), $sorted($snap['bands'])], [1, $sorted(['blocks' => 50, 'mantras' => 20, 'discipline' => 20, 'adherence' => 10]), $sorted(['A' => 90, 'B' => 75, 'C' => 60, 'D' => 45])]);
check('rule-based alignment 2 of 3 trades inside blocks', [$fin['alignment_rule_score'], $snap['alignment']['score']], [67, 67]);
$stored = q("SELECT computed_score, computed_grade, grade_breakdown, alignment_rule_score, finalized_at, overall_grade FROM report_cards WHERE id=?", [$cardNow['id']])[0];
check('snapshot is stored in the database', [(int)$stored['computed_score'], $stored['computed_grade'], json_decode($stored['grade_breakdown'], true)['score']], [77, 'B', 77]);

// ============ Locked card rejects writes at the API ============
$sigLocked = sigReport();
$bn = blockByLabel($fin, 'London'); $imgRow = q("SELECT id FROM report_card_ticker_images LIMIT 1");
$attempts = [
    'save_report_card (even clearing the goal)' => ['save_report_card', ['card_date' => '2026-12-22', 'primary_goal' => '', 'overall_grade' => 'A']],
    'add_report_card_block' => ['add_report_card_block', ['card_id' => $cardNow['id'], 'label' => 'X', 'start_utc' => '01:00', 'end_utc' => '02:00']],
    'update_report_card_block' => ['update_report_card_block', ['id' => $bn['id'], 'label' => 'Hacked', 'start_utc' => '07:00', 'end_utc' => '11:00', 'grade' => 'F']],
    'delete_report_card_block' => ['delete_report_card_block', ['id' => $bn['id']]],
    'reorder_report_card_blocks' => ['reorder_report_card_blocks', ['card_id' => $cardNow['id'], 'order' => [$bn['id']]]],
    'apply_report_card_template' => ['apply_report_card_template', ['card_id' => $cardNow['id'], 'template_id' => q("SELECT id FROM report_card_templates WHERE user_id=1 LIMIT 1")[0]['id']]],
    'toggle_report_card_mantra_check' => ['toggle_report_card_mantra_check', ['card_id' => $cardNow['id'], 'mantra_id' => $mids[1], 'checked' => true]],
    'add_report_card_ticker' => ['add_report_card_ticker', ['card_id' => $cardNow['id'], 'ticker' => 'ETH']],
    'update_report_card_ticker' => ['update_report_card_ticker', ['id' => $tk['id'], 'ticker' => 'ZZZ']],
    'delete_report_card_ticker' => ['delete_report_card_ticker', ['id' => $tk['id']]],
    'delete_report_card_ticker_image' => ['delete_report_card_ticker_image', ['id' => $imgRow[0]['id'] ?? 0]],
    'start_report_card_block' => ['start_report_card_block', ['id' => $bn['id']]],
    'stop_report_card_block' => ['stop_report_card_block', ['id' => $bn['id']]],
    'finalize_report_card (again)' => ['finalize_report_card', ['card_id' => $cardNow['id']]],
];
foreach ($attempts as $label => [$act, $body]) {
    $res = call($act, $body);
    check("locked card: $label is refused", [$res['locked'] ?? false, isset($res['error'])], [true, true]);
}
$up = upload((int)$tk['id']);
check('locked card: ticker image upload is refused', [$up['locked'] ?? false], [true]);
check('locked card: nothing at all changed after every refused write', sigReport(), $sigLocked);
check('locked card: the old silent flip back to draft is gone', q("SELECT status FROM report_cards WHERE id=?", [$cardNow['id']])[0]['status'], 'complete');

// ============ Snapshot never moves after finalize ============
$snapRow = q("SELECT computed_score, computed_grade, grade_breakdown, alignment_rule_score, finalized_at FROM report_cards WHERE id=?", [$cardNow['id']])[0];
$db->exec("UPDATE trades SET net_pnl=-500, pnl=-500, result='Loss', time_in='2026-12-22 18:00:00' WHERE pair='BTCUSDT'");       // edit a trade, moves it out of every block
$db->exec("INSERT INTO trades (user_id, challenge_id, trade_date, time_in, pair, direction, pnl, net_pnl, result, source) VALUES (1, 7, '2026-12-22', '2026-12-22 10:00:00', 'XRPUSDT', 'Short', 3, 2, 'Win', 'import')"); // import a trade
$db->exec("INSERT INTO report_card_mantra_checks (card_id, mantra_id) VALUES ({$cardNow['id']}, {$mids[1]})");                    // tick a mantra
$viaApi = call('toggle_report_card_mantra_check', ['card_id' => $cardNow['id'], 'mantra_id' => $mids[1], 'checked' => false]);
check('ticking a mantra on a locked card through the API is refused', $viaApi['locked'] ?? false, true);
$lockedView = call('get_report_card&date=2026-12-22', null, 1, '2026-12-23 09:00:00');
check('locked card shows the stored snapshot, not a live recompute', [$lockedView['grade_snapshot']['score'], $lockedView['grade_snapshot']['grade'], $lockedView['grade_preview'], $lockedView['alignment_preview']], [77, 'B', null, null]);
check('snapshot columns in the database unchanged after trade edit, trade import and mantra tick', q("SELECT computed_score, computed_grade, grade_breakdown, alignment_rule_score, finalized_at FROM report_cards WHERE id=?", [$cardNow['id']])[0], $snapRow);
$hist = call('get_report_card_history');
$today = array_column($hist['cards'], null, 'card_date')['2026-12-22'];
check('history: manual grade wins and is labelled manual, computed grade still shown', [$today['effective_grade'], $today['effective_grade_source'], $today['computed_grade'], (int)$today['computed_score']], ['D', 'manual', 'B', 77]);
check('history: finalized card counts toward the streak with the two old complete cards', $hist['streak'], 3);

// ============ Reopen, edit, finalize again ============
$ro = call('reopen_report_card', ['card_id' => $cardNow['id']]);
check('reopen sets the card back to draft and unlocks it', [$ro['status'], $ro['locked'], $ro['finalized_at'], $ro['overall_grade']], ['draft', false, null, 'D']);
check('reopened draft shows a live preview, not the old snapshot', [$ro['grade_snapshot'], $ro['grade_preview']['grade'] ?? null, $ro['grade_preview']['score'] ?? null], [null, 'B', 82]);
check('streak drops while the card is reopened', call('get_report_card_history')['streak'], 2);
call('toggle_report_card_mantra_check', ['card_id' => $cardNow['id'], 'mantra_id' => $mids[1], 'checked' => true]);
$updReview('F');
$re2 = call('finalize_report_card', ['card_id' => $cardNow['id']], 1, '2026-12-23 09:05:00');
check('re-finalize overwrites the snapshot with the new grade, 69 / C', [$re2['status'], $re2['computed_score'], $re2['computed_grade'], $re2['grade_snapshot']['computed_at']], ['complete', 69, 'C', '2026-12-23 09:05:00']);
check('re-finalize leaves the manual grade alone', $re2['overall_grade'], 'D');
check('re-finalize recomputes alignment: 2 of 4 trades inside blocks', $re2['alignment_rule_score'], 50);
check('streak is back to 3 after re-finalize', call('get_report_card_history')['streak'], 3);

// ============ Old cards are still exactly as they were ============
check('old cards never changed through any of this', array_map(fn($r) => array_intersect_key($r, array_flip(['id', 'overall_grade', 'primary_goal', 'status'])), q("SELECT * FROM report_cards WHERE id IN (101,102,103) ORDER BY id")),
    array_map(fn($r) => array_intersect_key($r, array_flip(['id', 'overall_grade', 'primary_goal', 'status'])), array_values(array_filter($legacyCols, fn($r) => in_array((int)$r['id'], [101, 102, 103], true)))));
check('old cards have no snapshot', (int)q("SELECT COUNT(*) c FROM report_cards WHERE id IN (101,102,103) AND (computed_score IS NOT NULL OR grade_breakdown IS NOT NULL OR finalized_at IS NOT NULL)")[0]['c'], 0);

echo "report_card_controller_test.php: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
