<?php
// Shared setup for the Report Card controller tests: throwaway DB, report-card schema, real router over php -S, call()/q() helpers.
// A test may set $RC_PHP_ARGS (extra php -d flags for the server) before requiring this.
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
if (isset($_GET["rcprobe"])) { echo json_encode(["curl" => function_exists("curl_init"), "fsockopen" => function_exists("fsockopen"), "url_fopen" => (bool)ini_get("allow_url_fopen")]); exit; }
function getDB() { static $p; if (!$p) $p = new PDO(getenv("RC_DSN"), "root", "", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true]); return $p; }
function uid() { return (int)($_SERVER["HTTP_X_TEST_UID"] ?? 1); }
function rcNow(): DateTimeImmutable { return new DateTimeImmutable($_SERVER["HTTP_X_TEST_NOW"] ?? "now", new DateTimeZone("UTC")); }
require_once ' . var_export("$app/includes/helpers.php", true) . ';
require_once ' . var_export("$app/includes/router.php", true) . ';
');
$s = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(stream_socket_get_name($s, false), strrpos(stream_socket_get_name($s, false), ':') + 1);
fclose($s);
$srv = proc_open(array_merge([PHP_BINARY], $RC_PHP_ARGS ?? [], ['-S', "127.0.0.1:$port", "$entry/entry.php"]), [0 => ['pipe', 'r'], 1 => ['file', "$entry/srv.out", 'w'], 2 => ['file', "$entry/srv.err", 'w']], $sp, null, ['RC_DSN' => $dsn, 'PATH' => getenv('PATH'), 'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows']);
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
