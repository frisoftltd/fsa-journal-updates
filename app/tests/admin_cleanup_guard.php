<?php
/**
 * FundedControl — safe delete, view-as and read-only guard self-test (v3.39.0).
 * Pure rules, the real AdminController delete flow against a scripted fake database, the real
 * session switch-back, and static checks on the wiring. No real DB, no network.
 * Run: `php app/tests/admin_cleanup_guard.php`
 */
$pass = 0; $fail = 0;
function check(string $label, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $label — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
}

// ── scripted fake database ──
class FakeStmt {
    public function __construct(private FakeDb $db, private string $sql) {}
    public function execute($p = []) { $this->db->log[] = [$this->sql, $p]; $this->p = $p; if (str_contains($this->sql, 'DELETE FROM users')) $this->db->deleted[] = $p[0]; return true; }
    public $p = [];
    private function s(): string { return $this->sql; }
    public function fetchColumn() {
        $s = $this->sql;
        if (str_contains($s, 'SELECT is_admin FROM users')) return 1;
        if (str_contains($s, "CONSTRAINT_NAME = 'fk_aal_target'")) return $this->db->fkPresent ? 1 : 0;
        if (str_contains($s, "COLUMN_NAME = 'target_username'")) return $this->db->snapshotCols ? 1 : 0;
        if (str_contains($s, 'SELECT COUNT(*) FROM `')) { preg_match('/FROM `(\w+)`/', $s, $m); return $this->db->counts[$m[1]] ?? 0; }
        return false;
    }
    public function fetch() { return str_contains($this->sql, 'FOR UPDATE') ? ($this->db->users[$this->p[0]] ?? false) : false; }
    public function fetchAll() { return str_contains($this->sql, 'UNION') ? [['t' => 'trades', 'c' => 'user_id'], ['t' => 'challenges', 'c' => 'user_id'], ['t' => 'users', 'c' => 'id'], ['t' => 'admin_audit_log', 'c' => 'target_user_id']] : []; }
}
class FakeDb {
    public array $log = [], $deleted = [], $users = [], $counts = []; public bool $fkPresent = false, $snapshotCols = true; public string $tx = 'none';
    public function prepare($s) { return new FakeStmt($this, $s); }
    public function query($s) { $st = new FakeStmt($this, $s); $st->execute(); return $st; }
    public function beginTransaction() { $this->tx = 'open'; } public function commit() { $this->tx = 'committed'; }
    public function rollBack() { $this->tx = 'rolledback'; } public function inTransaction() { return $this->tx === 'open'; }
    public function audits(): array { return array_values(array_filter($this->log, fn($l) => str_contains($l[0], 'INSERT INTO admin_audit_log'))); }
}
$GLOBALS['__db'] = new FakeDb();
function getDB() { return $GLOBALS['__db']; }
function uid() { return 1; }

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/controllers/AdminController.php';

// ── delete eligibility (pure) ──
$u = fn($status, $admin = 0, $id = 9) => ['id' => $id, 'status' => $status, 'is_admin' => $admin];
check('delete: pending ok', AdminController::deleteSkipReason($u('pending'), 1), null);
check('delete: rejected ok', AdminController::deleteSkipReason($u('rejected'), 1), null);
check('delete: approved refused', AdminController::deleteSkipReason($u('approved'), 1), 'only pending or rejected users can be deleted');
check('delete: suspended refused', AdminController::deleteSkipReason($u('suspended'), 1), 'only pending or rejected users can be deleted');
check('delete: admin refused', AdminController::deleteSkipReason($u('rejected', 1), 1), 'admin account');
check('delete: self refused', AdminController::deleteSkipReason($u('rejected', 0, 1), 1), 'your own account');
check('delete: unknown id refused', AdminController::deleteSkipReason(null, 1), 'not found');
check('delete: no data = allowed', AdminController::deleteBlockedReason(['trades' => 0]), null);
check('delete: data blocks and names tables', AdminController::deleteBlockedReason(['trades' => 3, 'challenges' => 1, 'x' => 0]), 'has data: trades (3), challenges (1)');
// ── audit snapshot ──
$p = AdminController::deleteAuditParams(1, ['id' => 9, 'username' => 'bot9', 'email' => 'b@x.io', 'status' => 'rejected', 'password' => 'HASH']);
check('audit snapshot: action, ids, username and email', [$p[0], $p[1], $p[2], $p[4], $p[5]], [1, 9, 'delete_user', 'bot9', 'b@x.io']);
check('audit snapshot: never carries the password', str_contains(json_encode($p), 'HASH'), false);
// ── view-as eligibility ──
check('view as: approved non-admin ok', AdminController::impersonateBlockReason($u('approved'), 1), null);
check('view as: another admin refused', AdminController::impersonateBlockReason($u('approved', 1), 1), 'You cannot view as another admin.');
check('view as: self refused', AdminController::impersonateBlockReason($u('approved', 0, 1), 1), 'You cannot view as yourself.');
check('view as: pending refused', AdminController::impersonateBlockReason($u('pending'), 1), 'Only approved users can be viewed.');
check('view as: suspended refused', AdminController::impersonateBlockReason($u('suspended'), 1), 'Only approved users can be viewed.');
check('view as: unknown refused', AdminController::impersonateBlockReason(null, 1), 'User not found.');

// ── the real delete flow ──
$ref = new ReflectionMethod(AdminController::class, 'deleteOne'); $ref->setAccessible(true);
$ctl = new AdminController();
function fresh(array $users, array $counts = [], bool $fk = false, bool $snap = true): FakeDb { $d = new FakeDb(); $d->users = $users; $d->counts = $counts; $d->fkPresent = $fk; $d->snapshotCols = $snap; $GLOBALS['__db'] = $d; return $d; }
$bot = ['id' => 9, 'username' => 'bot9', 'email' => 'b@x.io', 'status' => 'rejected', 'is_admin' => 0];

$d = fresh([9 => $bot]); $ctl = new AdminController();
$r = $ref->invoke($ctl, 9);
check('flow: empty rejected user is deleted', [$r['ok'], $d->deleted, $d->tx], [true, [9], 'committed']);
check('flow: exactly one delete_user audit row', count($d->audits()), 1);
check('flow: audit row carries the snapshot', array_slice($d->audits()[0][1], 2), ['delete_user', 'status was rejected', 'bot9', 'b@x.io']);
$counted = implode(' ', array_map(fn($l) => $l[0], $d->log));
check('flow: tables come from information_schema, users/audit tables excluded', [str_contains($counted, 'FROM `trades`'), str_contains($counted, 'FROM `challenges`'), str_contains($counted, 'FROM `users`'), str_contains($counted, 'FROM `admin_audit_log`')], [true, true, false, false]);

$d = fresh([9 => $bot], ['trades' => 3]); $ctl = new AdminController();
$r = $ref->invoke($ctl, 9);
check('flow: user with trades is refused with the reason', [$r['ok'], $r['reason']], [false, 'has data: trades (3)']);
check('flow: refused user is NOT deleted and the transaction rolled back', [$d->deleted, $d->tx, count($d->audits())], [[], 'rolledback', 0]);

$d = fresh([9 => $bot], [], true); $ctl = new AdminController();
$r = $ref->invoke($ctl, 9);
check('flow: refuses while the audit cascade still exists', [$r['ok'], $d->deleted, $d->tx], [false, [], 'none']);
$d = fresh([9 => $bot], [], false, false); $ctl = new AdminController();
check('flow: refuses while the snapshot columns are missing', [$ref->invoke($ctl, 9)['ok'], $d->deleted], [false, []]);

$d = fresh([9 => ['status' => 'approved'] + $bot]); $ctl = new AdminController();
check('flow: approved user is refused', [$ref->invoke($ctl, 9)['ok'], $d->deleted], [false, []]);
$d = fresh([9 => ['is_admin' => 1] + $bot]); $ctl = new AdminController();
check('flow: admin is refused', [$ref->invoke($ctl, 9)['ok'], $d->deleted], [false, []]);
$d = fresh([1 => ['id' => 1] + $bot]); $ctl = new AdminController();
check('flow: own account is refused', [$ref->invoke($ctl, 1)['ok'], $d->deleted], [false, []]);

// uploads folder removal
$app = realpath(__DIR__ . '/..');
$up = "$app/media/uploads/9876543";
@mkdir("$up/sub", 0755, true); file_put_contents("$up/sub/shot.png", 'x');
$m = new ReflectionMethod(AdminController::class, 'removeUploads'); $m->setAccessible(true);
$m->invoke($ctl, 9876543);
check('uploads: folder for that user id is removed', is_dir($up), false);
check('uploads: absent folder is fine', $m->invoke($ctl, 9876544), null);
@rmdir("$app/media/uploads"); @rmdir("$app/media");

// ── viewing-as session rules ──
$now = 1800000000;
check('imp: normal session is not impersonating', impersonationState(['user_id' => 5], $now), null);
$s = ['impersonator_admin_id' => 1, 'impersonation_started_at' => $now - 600];
check('imp: 10 minutes in, 20 left', impersonationState($s, $now), ['admin_id' => 1, 'remaining' => 1200, 'expired' => false]);
check('imp: 1799s in is still valid', impersonationState(['impersonator_admin_id' => 1, 'impersonation_started_at' => $now - 1799], $now)['expired'], false);
check('imp: 30 minutes in is expired', impersonationState(['impersonator_admin_id' => 1, 'impersonation_started_at' => $now - 1800], $now)['expired'], true);
check('imp: missing start time counts as expired', impersonationState(['impersonator_admin_id' => 1], $now)['expired'], true);
$st = impersonationState($s, $now);
check('guard: no impersonation, nothing blocked', impersonationApiBlock(null, 'add_trade'), null);
foreach (['add_trade', 'update_trade', 'delete_trade', 'bulk_set_trade_strategy', 'switch_challenge', 'update_profile', 'update_settings', 'add_challenge', 'import_trades', 'confirm_bitfunded_import',
    'save_report_card', 'backtest_advance', 'delete_backtest_session', 'upload_report_card_ticker_image', 'run_ai_review', 'admin_approve_user', 'admin_delete_user', 'admin_impersonate_start', 'no_such_action', '',
    'get_report_card', 'get_review', 'get_report_card_templates'] as $a) {
    check("guard: '$a' is blocked while viewing as", impersonationApiBlock($st, $a) !== null, true);
}
foreach (['get_user', 'get_trades', 'get_stats', 'get_challenges', 'get_alerts', 'calculate_risk'] as $a) check("guard: '$a' is allowed", impersonationApiBlock($st, $a), null);
$routes = file_get_contents("$app/includes/router.php");
preg_match_all("/'([a-z0-9_]+)'\s*=>\s*\['\w+',\s*'\w+'\]/", $routes, $mm);
check('guard: every allowlisted action is a real route', array_values(array_diff(IMPERSONATION_READ_ACTIONS, $mm[1])), []);
check('guard: allowlist holds no write-style name', array_values(array_filter(IMPERSONATION_READ_ACTIONS, fn($a) => preg_match('/^(add|update|delete|save|create|import|confirm|switch|backtest|run|upload|bulk|admin|apply|reorder|toggle|acknowledge|reset)_/', $a))), []);
check('guard: allowlist excludes the three get_ routes that write', array_values(array_intersect(IMPERSONATION_READ_ACTIONS, ['get_review', 'get_report_card', 'get_report_card_templates'])), []);
$allowed = array_filter($mm[1], fn($a) => impersonationApiBlock($st, $a) === null);
check('guard: every route outside the allowlist is blocked', array_values(array_diff($allowed, IMPERSONATION_READ_ACTIONS)), []);

// ── real switch-back (fake DB answers the admin lookup) ──
class AdminLookup { public $log = []; public function prepare($s) { $o = new class($this, $s) { function __construct(private $d, private $s) {} function execute($p = []) { $this->d->log[] = [$this->s, $p]; return true; } function fetchColumn() { return 'acrob'; } }; return $o; } }
$GLOBALS['__db'] = $lookup = new AdminLookup();
$_SESSION = ['user_id' => 77, 'username' => 'trader', 'impersonator_admin_id' => 1, 'impersonation_started_at' => time()];
$ended = @impersonationEnd('stopped');
check('end: returns the admin id', $ended, 1);
check('end: admin session restored, viewing keys gone', [$_SESSION['user_id'], $_SESSION['username'], isset($_SESSION['impersonator_admin_id']), isset($_SESSION['impersonation_started_at'])], [1, 'acrob', false, false]);
$aud = array_values(array_filter($lookup->log, fn($l) => str_contains($l[0], 'INSERT INTO admin_audit_log')));
check('end: one impersonate_end audit row for the viewed user', [count($aud), $aud[0][1][0] ?? null, $aud[0][1][1] ?? null, $aud[0][1][2] ?? null, $aud[0][1][3] ?? null], [1, 1, 77, 'impersonate_end', 'stopped']);
check('end: nothing to end on a normal session', impersonationEnd('stopped'), null);
$_SESSION = ['user_id' => 77, 'impersonator_admin_id' => 1, 'impersonation_started_at' => time()];
$lookup->log = [];
check('logout: audits the end without restoring', [@impersonationEnd('logout', false), $_SESSION['user_id']], [1, 77]);

// ── wiring (static) ──
$read = fn($f) => file_get_contents("$app/$f");
$api = $read('includes/api.php');
check('api.php: guard runs after the login check and before csrfCheck', strpos($api, 'requireLogin();') < strpos($api, 'impersonationApiBlock') && strpos($api, 'impersonationApiBlock') < strpos($api, 'csrfCheck();'), true);
check('api.php: expired viewing session is ended server-side', str_contains($api, "impersonationEnd('expired')"), true);
check('index.php: expiry handled, banner text present', str_contains($read('index.php'), "impersonationEnd('expired')") && str_contains($read('index.php'), 'Viewing as') && str_contains($read('index.php'), '(read-only)') && str_contains($read('index.php'), 'Return to admin'), true);
check('logout.php ends viewing without restoring', str_contains($read('logout.php'), "impersonationEnd('logout', false)"), true);
check('impersonate.php: POST + JSON only', str_contains($read('impersonate.php'), "'POST'") && str_contains($read('impersonate.php'), 'application/json'), true);
$ctlSrc = $read('includes/controllers/AdminController.php');
$impBody = substr($ctlSrc, strpos($ctlSrc, 'public function impersonate()'), 900);
check('view as: never touches last_login_at', str_contains($impBody, 'last_login_at'), false);
check('view as: audit written before the session switches', strpos($impBody, 'impersonate_start') < strpos($impBody, '$_SESSION['), true);
check('controller: gate still in the constructor', (bool) preg_match('/__construct\(\) \{\s*requireAdmin\(\);/', $ctlSrc), true);
foreach (['admin_delete_user' => 'deleteUser', 'admin_bulk_delete' => 'bulkDelete', 'admin_impersonate_start' => 'impersonate', 'get_admin_me' => 'getMe'] as $route => $meth) {
    check("router: $route -> $meth", str_contains($routes, "'$route'") && str_contains($routes, "['AdminController', '$meth']") && method_exists('AdminController', $meth), true);
}
$adm = $read('admin.php');
check('admin.php: no link into the trader app', str_contains($adm, 'index.php'), false);
check('admin.php: no Back to App item', str_contains($adm, 'Back to App'), false);
check('admin.php: Profile and Logout stay', str_contains($adm, 'data-view="profile"') && str_contains($adm, 'href="logout.php"'), true);
check('admin.php: View as only for approved non-admins', str_contains($adm, "u.status === 'approved' && !self && !u.is_admin"), true);
$mig = $read('migrations/2026_12_11_0001_audit_log_survives_user_deletion.sql');
check('migration: drops only the target cascade, guarded', str_contains($mig, 'DROP FOREIGN KEY fk_aal_target') && !str_contains($mig, 'DROP FOREIGN KEY fk_aal_admin') && str_contains($mig, 'information_schema.TABLE_CONSTRAINTS'), true);
check('migration: adds both snapshot columns, guarded', str_contains($mig, 'ADD COLUMN target_username') && str_contains($mig, 'ADD COLUMN target_email'), true);
check('migration: no data-destroying statement', (bool) preg_match('/\b(DELETE|TRUNCATE|DROP TABLE)\b/i', preg_replace('/^--.*$/m', '', $mig)), false);
$vj = json_decode(file_get_contents("$app/../version.json"), true);
$paths = array_column($vj['files'], 'path');
foreach (['impersonate.php', 'logout.php', 'migrations/2026_12_11_0001_audit_log_survives_user_deletion.sql', 'index.php', 'includes/api.php'] as $f) check("repo has $f", is_file("$app/$f"), true);
require_once __DIR__ . '/manifest_from_git.php';
$exp = manifestFromGit(realpath("$app/.."), (string) $vj['current_version']);
if ($exp === null) { fwrite(STDOUT, "SKIP: manifest lists every file changed since the previous release (no git history)\n"); }
else check('manifest lists every file changed since the previous release (' . count($exp['files']) . ')', array_values(array_diff($exp['files'], $paths)), []);

fwrite(STDOUT, "admin_cleanup_guard.php self-test: $pass passed, $fail failed\n");
exit($fail > 0 ? 1 : 0);
