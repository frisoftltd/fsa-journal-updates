<?php
/**
 * FundedControl — admin approval system self-test (v3.36.0).
 *
 * Covers exactly what the briefing asked for: status transitions (via the pure
 * loginBlockReason() helper — pending/rejected/suspended/approved-unverified/approved-
 * verified), the requireAdmin() guard (a non-admin cannot reach an admin action), and
 * the admin's own self-protection rule (adminSelfActionBlocked()). No real database, no
 * network. requireAdmin() is tested in its own PHP CLI subprocess — same reasoning as
 * app/tests/trade_ownership_guard.php — so its real `exit` actually runs rather than
 * being approximated by an in-process exception.
 *
 * Run: `php app/tests/admin_approval_guard.php`
 */

if (($argv[1] ?? '') === '--worker') {
    runWorker((int) ($argv[2] ?? 0));
    exit;
}

// ══════════════════════════════════════════════════════════════════
// PARENT
// ══════════════════════════════════════════════════════════════════

$pass = 0; $fail = 0;
function check(string $label, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $label — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
}

// ── Status transitions: login.php's own decision, via the pure helper it calls ──────
require_once __DIR__ . '/../includes/helpers.php';

check('pending: blocked with the awaiting-approval message', loginBlockReason('pending', true, false)['message'], 'Your account is awaiting approval.');
check('pending: never offers a resend link', loginBlockReason('pending', true, false)['resend'], false);
check('rejected: blocked with the generic contact-support message', loginBlockReason('rejected', true, true)['message'], 'Please contact support.');
check('suspended: blocked with the SAME generic message as rejected', loginBlockReason('suspended', true, true)['message'], 'Please contact support.');
check('rejected and suspended messages are identical (neither reveals which)', loginBlockReason('rejected', true, false)['message'], loginBlockReason('suspended', true, false)['message']);
check('approved + unverified: blocked, offers a resend link', loginBlockReason('approved', true, false), ['message' => 'Please verify your email before signing in. Check your inbox.', 'resend' => true]);
check('approved + verified: login proceeds (null)', loginBlockReason('approved', true, true), null);
check('approved + no email on file + "verified" flag false: proceeds (legacy no-email account)', loginBlockReason('approved', false, false), null);

// ── Admin self-protection: pure rule, no DB ─────────────────────────────────────────
check('admin suspending themselves is blocked', adminSelfActionBlocked(7, 7, 'suspend'), true);
check('admin rejecting themselves is blocked', adminSelfActionBlocked(7, 7, 'reject'), true);
check('admin suspending a DIFFERENT user is allowed', adminSelfActionBlocked(7, 8, 'suspend'), false);
check('admin reactivating themselves is allowed (not in the blocked list)', adminSelfActionBlocked(7, 7, 'reactivate'), false);
check('admin approving themselves is allowed (not in the blocked list)', adminSelfActionBlocked(7, 7, 'approve'), false);

// ── requireAdmin(): real guard, real exit, in its own subprocess ───────────────────
function runCase(int $n): string {
    $cmd = 'php ' . escapeshellarg(__FILE__) . ' --worker ' . $n . ' 2>&1';
    return (string) shell_exec($cmd);
}

$nonAdminOutput = runCase(1);
check('non-admin: requireAdmin() blocks before reaching the action', str_contains($nonAdminOutput, 'ADMIN_CHECK_PASSED'), false);
check('non-admin: gets a 403-shaped response', str_contains($nonAdminOutput, '403 Forbidden') || str_contains($nonAdminOutput, 'Admin access required'), true);

$adminOutput = runCase(2);
check('admin: requireAdmin() returns normally, the action is reached', str_contains($adminOutput, 'ADMIN_CHECK_PASSED'), true);

fwrite(STDOUT, "admin_approval_guard.php self-test: $pass passed, $fail failed\n");
if ($fail > 0) exit(1);

// ══════════════════════════════════════════════════════════════════
// WORKER — case 1: non-admin, case 2: admin
// ══════════════════════════════════════════════════════════════════

class FakeAdminCheckStmt {
    public function execute($params = []) { return true; }
    public function fetchColumn() { return $GLOBALS['__TEST_IS_ADMIN']; }
}
class FakeAdminCheckDb {
    public function prepare($sql) { return new FakeAdminCheckStmt(); }
}
function getDB() { return new FakeAdminCheckDb(); }
function uid() { return 1; }

function runWorker(int $case): void {
    $GLOBALS['__TEST_IS_ADMIN'] = ($case === 2) ? 1 : 0;
    require_once __DIR__ . '/../includes/helpers.php';
    requireAdmin(); // exits here for a non-admin (case 1) -- the line below never runs.
    echo "ADMIN_CHECK_PASSED\n";
}
