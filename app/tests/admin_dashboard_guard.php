<?php
/**
 * FundedControl — admin dashboard redesign self-test (v3.37.0).
 * Pure helpers, route wiring, and the AlertController no-challenge fix (own subprocess, so the
 * real exit in jsonResponse() runs). No DB, no network. Run: `php app/tests/admin_dashboard_guard.php`
 */
if (($argv[1] ?? '') === '--alert-worker') { runAlertWorker(); exit; }

$pass = 0; $fail = 0;
function check(string $label, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $label — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
}

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/controllers/AdminController.php';

// ── landing page after sign-in ──
check('landing: admin goes to admin.php', loginLandingPage(['is_admin' => 1]), 'admin.php');
check('landing: admin flag as string "1"', loginLandingPage(['is_admin' => '1']), 'admin.php');
check('landing: regular user goes to index.php', loginLandingPage(['is_admin' => 0]), 'index.php');
check('landing: missing is_admin (pre-migration row) goes to index.php', loginLandingPage([]), 'index.php');

// ── bulk reject eligibility ──
$ok = ['id' => 9, 'status' => 'pending', 'is_admin' => 0];
check('bulk: pending regular user is rejectable', AdminController::bulkRejectSkipReason($ok, 1), null);
check('bulk: unknown id is skipped', AdminController::bulkRejectSkipReason(null, 1), 'not found');
check('bulk: own account is skipped', AdminController::bulkRejectSkipReason(['id' => 1, 'status' => 'pending', 'is_admin' => 0], 1), 'your own account');
check('bulk: another admin is skipped', AdminController::bulkRejectSkipReason(['id' => 2, 'status' => 'pending', 'is_admin' => 1], 1), 'admin account');
foreach (['approved', 'rejected', 'suspended'] as $st) {
    check("bulk: $st user is skipped", AdminController::bulkRejectSkipReason(['id' => 3, 'status' => $st, 'is_admin' => 0], 1), 'not pending');
}

// ── wiring ──
$router = file_get_contents(__DIR__ . '/../includes/router.php');
foreach (['get_admin_overview' => 'getOverview', 'get_admin_audit' => 'getAudit', 'admin_bulk_reject' => 'bulkReject'] as $route => $method) {
    check("router: $route -> $method", str_contains($router, "'$route'") && str_contains($router, "['AdminController', '$method']"), true);
    check("controller: $method exists", method_exists('AdminController', $method), true);
}
$ctl = file_get_contents(__DIR__ . '/../includes/controllers/AdminController.php');
check('controller: gate stays in the constructor', str_contains($ctl, "public function __construct() {\n        requireAdmin();") || str_contains($ctl, "public function __construct() {\r\n        requireAdmin();"), true);
check('bulk: audit action fits VARCHAR(30)', strlen('bulk_reject') <= 30, true);
check('bulk: one audit row per rejected user (logAudit inside the loop)', preg_match('/\$upd->execute\(\[\$id\]\);\s*\$this->logAudit\(\'bulk_reject\', \$id/', $ctl) === 1, true);
check('login.php uses loginLandingPage()', str_contains(file_get_contents(__DIR__ . '/../login.php'), "loginLandingPage(\$u)"), true);

// ── AlertController: a user with no challenge gets an empty list, not a TypeError ──
$out = trim((string) shell_exec('php ' . escapeshellarg(__FILE__) . ' --alert-worker 2>&1'));
check('alerts: no challenge returns []', $out, '[]');

fwrite(STDOUT, "admin_dashboard_guard.php self-test: $pass passed, $fail failed\n");
exit($fail > 0 ? 1 : 0);

function runAlertWorker(): void {
    function getDB() { return new class { public function prepare($s) { throw new Exception('DB must not be reached'); } }; }
    function uid() { return 1; }
    function getActiveChallenge() { return null; }
    function jsonResponse($d) { echo json_encode($d); exit; }
    function staticDrawdownPct(array $c): float { return 0.0; }
    require __DIR__ . '/../includes/controllers/AlertController.php';
    (new AlertController())->getAlerts();
}
