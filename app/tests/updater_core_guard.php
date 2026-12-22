<?php
/**
 * FundedControl — updater core + admin gate self-test (v3.38.0).
 * Real updaterApply()/updaterRollback() against a temp folder with a fake GitHub fetcher, and
 * updater.php itself run in subprocesses as admin / non-admin. No network, no DB.
 * Run: `php app/tests/updater_core_guard.php`
 */
$pass = 0; $fail = 0;
function check(string $label, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $label — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
}
function rrm(string $d): void { if (!is_dir($d)) return; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $i) { $i->isDir() ? rmdir($i->getPathname()) : unlink($i->getPathname()); } rmdir($d); }
function put(string $f, string $c): void { @mkdir(dirname($f), 0755, true); file_put_contents($f, $c); }

$app = realpath(__DIR__ . '/..');
define('BACKUP_DIR', sys_get_temp_dir() . '/fc-upd-backups-' . uniqid() . '/');
require_once $app . '/includes/updater_core.php';

// ── pure helpers ──
foreach (['includes/auth.php', 'a.php', 'js/app.js', 'migrations/2026_12_02_0003_x.sql'] as $p) check("safe path: $p", updaterSafePath($p), true);
foreach (['../x.php', '/etc/passwd', 'a/../b.php', '.htaccess', 'a/.env', 'a//b.php', 'C:\\x.php', 'a\\b.php', '', "a\0b.php", 'a b.php'] as $p) check('unsafe path: ' . json_encode($p), updaterSafePath($p), false);
check('protected: config.php', updaterIsProtected('includes/config.php'), true);
check('protected: config.php any case', updaterIsProtected('Includes/Config.php'), true);
check('protected: version.json', updaterIsProtected('version.json'), true);
check('protected: backups/', updaterIsProtected('backups/x.php'), true);
check('not protected: auth.php', updaterIsProtected('includes/auth.php'), false);
check('order: updater last, core before it', updaterOrderPaths(['updater.php', 'a.php', 'includes/updater_core.php', 'b.php']), ['a.php', 'b.php', 'includes/updater_core.php', 'updater.php']);
check('content: valid php ok', updaterContentError('a.php', '<?php echo 1;'), null);
check('content: php syntax error refused', str_starts_with((string) updaterContentError('a.php', '<?php if ('), 'PHP syntax error'), true);
check('content: empty refused', updaterContentError('a.js', ''), 'empty download');
check('content: bad json refused', updaterContentError('a.json', '{nope'), 'invalid JSON');
check('backup name: valid', updaterBackupNameValid('backup_v3.36.1_20261210_155615'), true);
check('backup name: traversal refused', updaterBackupNameValid('backup_v1_20261210_155615/../../x'), false);
check('migrations: split respects quotes and strips comments', updaterSplitSql("-- c\nSELECT 'a;b'; # x\nSELECT 2;"), ["SELECT 'a;b'", 'SELECT 2']);
check('migrations: ddl detected', updaterContainsDdl(['ALTER TABLE t ADD c INT']), true);
check('migrations: dml not ddl', updaterContainsDdl(['UPDATE t SET a=1']), false);
$cl = updaterClassifyMigrations(['a.sql' => 'h1', 'b.sql' => 'h2', 'c.sql' => 'h3', 'd.sql' => 'h4'], [
    'b.sql' => ['status' => 'applied', 'checksum' => 'h2'], 'c.sql' => ['status' => 'applied', 'checksum' => 'CHANGED'],
    'd.sql' => ['status' => 'failed', 'checksum' => 'h4', 'error_message' => 'boom']]);
check('migrations: never-run and failed are pending', array_keys($cl['pending']), ['a.sql', 'd.sql']);
check('migrations: failed keeps its error', $cl['pending']['d.sql'], ['attempted' => true, 'error' => 'boom']);
check('migrations: changed applied file is a mismatch', $cl['mismatches'], ['c.sql']);
check('migrations: matching applied is settled', $cl['settled'], ['b.sql']);

// ── apply: fixture ──
$remoteFiles = ['includes/auth.php' => '<?php // new auth', 'register.php' => '<?php // new register', 'admin.php' => '<?php // new admin', 'includes/updater_core.php' => '<?php // core', 'updater.php' => '<?php // updater'];
function fixture(array &$ctx, array $remoteFiles, ?callable $fetchOverride = null): array {
    $root = sys_get_temp_dir() . '/fc-upd-' . uniqid();
    put("$root/includes/auth.php", '<?php // old auth'); put("$root/register.php", '<?php // old register');
    put("$root/includes/config.php", '<?php // SECRET'); put("$root/version.json", '{"current_version":"3.0.0"}');
    $fetch = $fetchOverride ?? function ($url) use ($remoteFiles) {
        $p = explode('?', substr($url, strlen('https://gh/app/')))[0];
        return $remoteFiles[$p] ?? false;
    };
    $ctx = ['dir' => $root, 'backup_dir' => "$root/backups", 'log_file' => "$root/backups/update_log.json", 'base_url' => 'https://gh/app',
        'from_version' => '3.0.0', 'fetch' => $fetch, 'admin_name' => 'acrob', 'now' => 1800000000, 'opcache' => function () { $GLOBALS['__opc'] = ($GLOBALS['__opc'] ?? 0) + 1; return true; }];
    return [$root, $fetch];
}
function remote(array $files, string $v = '3.1.0', array $extra = []): array {
    return ['current_version' => $v, 'release_date' => '2026-12-10', 'changelog' => ['x'], 'files' => array_map(fn($p) => ['path' => $p, 'critical' => false], array_keys($files))] + $extra;
}

// success
[$root] = [null]; $ctx = []; [$root] = fixture($ctx, $remoteFiles);
$r = updaterApply(remote($remoteFiles + ['includes/config.php' => 'EVIL']), $ctx);
check('apply ok: status success', $r['status'], 'success');
check('apply ok: new content written', file_get_contents("$root/includes/auth.php"), '<?php // new auth');
check('apply ok: new file created', file_get_contents("$root/admin.php"), '<?php // new admin');
check('apply ok: config.php untouched even though listed', file_get_contents("$root/includes/config.php"), '<?php // SECRET');
$cfg = array_values(array_filter($r['files'], fn($f) => $f['path'] === 'includes/config.php'));
check('apply ok: config.php reported as skipped', $cfg[0]['status'] ?? null, 'skipped');
check('apply ok: version bumped', json_decode(file_get_contents("$root/version.json"), true)['current_version'], '3.1.0');
check('apply ok: every written file matches GitHub', count(array_filter($r['files'], fn($f) => $f['status'] === 'written')), 5);
$written = array_column(array_filter($r['files'], fn($f) => $f['status'] === 'written'), 'path');
check('apply ok: updater.php is written last', end($written), 'updater.php');
check('apply ok: opcache reset requested', $r['opcache_reset'], true);
$b = "$root/backups/{$r['backup']}";
check('apply ok: old file backed up', file_get_contents("$b/includes/auth.php"), '<?php // old auth');
check('apply ok: version.json backed up', file_get_contents("$b/version.json"), '{"current_version":"3.0.0"}');
check('apply ok: backup manifest lists created files', in_array('admin.php', json_decode(file_get_contents("$b/_manifest.json"), true)['created'], true), true);
check('apply ok: temp files left behind', glob("$root/{,includes/}*.tmp*", GLOB_BRACE) ?: [], []);
check('apply ok: run survives in the log file', updaterLogRead($ctx['log_file'])[0]['id'], $r['id']);
$again = updaterApply(remote($remoteFiles), ['from_version' => '3.1.0'] + $ctx);
check('apply: same version without force is refused', $again['error'], 'Already up to date.');
$forced = updaterApply(remote($remoteFiles), ['from_version' => '3.1.0', 'force' => true, 'now' => 1800000100] + $ctx);
check('apply: force re-applies the same version', $forced['status'], 'success');
// rollback
$rb = updaterRollback($r['backup'], $ctx);
check('rollback: status success', $rb['status'], 'success');
check('rollback: old file restored', file_get_contents("$root/includes/auth.php"), '<?php // old auth');
check('rollback: version.json restored', json_decode(file_get_contents("$root/version.json"), true)['current_version'], '3.0.0');
check('rollback: file the update created is removed', is_file("$root/admin.php"), false);
check('rollback: logged', updaterLogRead($ctx['log_file'])[0]['kind'], 'rollback');
check('rollback: unknown/unsafe backup refused', updaterRollback('backup_v1_20261210_155615/../..', $ctx)['error'], 'Backup not found.');
rrm($root);

// download failure -> nothing written
$ctx = []; [$root] = fixture($ctx, $remoteFiles, fn($u) => str_contains($u, 'register.php') ? false : ($remoteFiles[explode('?', substr($u, 15))[0]] ?? false));
$r = updaterApply(remote($remoteFiles), $ctx);
check('download failure: run failed', $r['status'], 'failed');
check('download failure: nothing written', file_get_contents("$root/includes/auth.php"), '<?php // old auth');
check('download failure: version not bumped', json_decode(file_get_contents("$root/version.json"), true)['current_version'], '3.0.0');
check('download failure: no backup made', $r['backup'], null);
rrm($root);

// php syntax error -> nothing written
$bad = $remoteFiles; $bad['includes/auth.php'] = '<?php if (';
$ctx = []; [$root] = fixture($ctx, $bad);
$r = updaterApply(remote($bad), $ctx);
check('syntax error: run failed', $r['status'], 'failed');
check('syntax error: no file touched', file_get_contents("$root/register.php"), '<?php // old register');
rrm($root);

// unsafe path -> aborts before anything
$ctx = []; [$root] = fixture($ctx, $remoteFiles);
$m = remote($remoteFiles); $m['files'][] = ['path' => '../evil.php'];
$r = updaterApply($m, $ctx);
check('unsafe path: run failed', $r['status'], 'failed');
check('unsafe path: nothing written', file_get_contents("$root/includes/auth.php"), '<?php // old auth');
check('unsafe path: nothing created outside', is_file(dirname($root) . '/evil.php'), false);
rrm($root);

// critical flag respected
$ctx = []; [$root] = fixture($ctx, $remoteFiles);
$m = remote($remoteFiles); $m['files'][0]['critical'] = true;
$r = updaterApply($m, $ctx);
check('critical: flagged file is skipped', file_get_contents("$root/includes/auth.php"), '<?php // old auth');
rrm($root);

// GitHub copy differs on the re-fetch -> flagged, version NOT bumped
$n = 0; $ctx = [];
[$root] = fixture($ctx, $remoteFiles, function ($u) use ($remoteFiles, &$n) {
    $p = explode('?', substr($u, 15))[0];
    if ($p === 'register.php' && ++$n === 2) return '<?php // stale cache copy';
    return $remoteFiles[$p] ?? false;
});
$r = updaterApply(remote($remoteFiles), $ctx);
$mm = array_values(array_filter($r['files'], fn($f) => $f['status'] === 'mismatch'));
check('mismatch: flagged', $mm[0]['path'] ?? null, 'register.php');
check('mismatch: run failed', $r['status'], 'failed');
check('mismatch: version.json NOT bumped', json_decode(file_get_contents("$root/version.json"), true)['current_version'], '3.0.0');
check('mismatch: backup available for rollback', is_dir("$root/backups/{$r['backup']}"), true);
rrm($root);

// write failure (target is a directory) -> failed, version not bumped
$ctx = []; [$root] = fixture($ctx, $remoteFiles + ['blocked.php' => '<?php // x']);
mkdir("$root/blocked.php");
$r = updaterApply(remote($remoteFiles + ['blocked.php' => '<?php // x']), $ctx);
$f = array_values(array_filter($r['files'], fn($f) => $f['path'] === 'blocked.php'));
check('write failure: reported failed', $f[0]['status'] ?? null, 'failed');
check('write failure: version.json NOT bumped', json_decode(file_get_contents("$root/version.json"), true)['current_version'], '3.0.0');
rrm($root);

// ── updater.php gate, run for real in subprocesses ──
function runUpdater(int $isAdmin, string $method, string $ctype, string $action): string {
    global $app;
    putenv("T_ADMIN=$isAdmin"); putenv("T_ACTION=$action"); putenv("T_METHOD=$method"); putenv("T_CTYPE=$ctype");
    $t = sys_get_temp_dir() . '/fc-upd-gate-' . uniqid();
    mkdir("$t/includes", 0755, true);
    foreach (['updater.php' => 'updater.php', 'includes/helpers.php' => 'includes/helpers.php', 'includes/screenshots.php' => 'includes/screenshots.php', 'includes/updater_core.php' => 'includes/updater_core.php'] as $f) copy("$app/$f", "$t/$f");
    file_put_contents("$t/includes/config.php", '<?php function requireLogin(){} function uid(){return 1;} function currentUser(){return ["username"=>"t"];}
class FS { function execute($p=[]){return true;} function fetchColumn(){return (int) getenv("T_ADMIN");} }
class FD { function prepare($s){return new FS;} } function getDB(){return new FD;}');
    file_put_contents("$t/run.php", '<?php chdir(__DIR__); $_GET["action"]=getenv("T_ACTION"); $_SERVER["REQUEST_METHOD"]=getenv("T_METHOD"); $_SERVER["CONTENT_TYPE"]=getenv("T_CTYPE"); include "updater.php";');
    $out = (string) shell_exec('php ' . escapeshellarg("$t/run.php") . ' 2>&1');
    rrm($t);
    return $out;
}
$run = 'runUpdater';

check('gate: non-admin is refused on check', str_contains($run(0, 'GET', '', 'check'), 'Admin access required'), true);
check('gate: non-admin is refused on apply', str_contains($run(0, 'POST', 'application/json', 'apply'), 'Admin access required'), true);
check('gate: non-admin is refused on rollback', str_contains($run(0, 'POST', 'application/json', 'rollback'), 'Admin access required'), true);
check('gate: non-admin is refused on run_migrations', str_contains($run(0, 'POST', 'application/json', 'run_migrations'), 'Admin access required'), true);
check('gate: non-admin never reaches the action', str_contains($run(0, 'GET', '', 'list_backups'), '"backups"'), false);
check('gate: admin apply over GET is refused', str_contains($run(1, 'GET', '', 'apply'), 'POST required'), true);
check('gate: admin apply without JSON content type is refused', str_contains($run(1, 'POST', 'text/plain', 'apply'), 'JSON request required'), true);
check('gate: admin unknown action', str_contains($run(1, 'GET', '', 'zzz'), 'Unknown action'), true);
check('gate: admin can list backups', str_contains($run(1, 'GET', '', 'list_backups'), '"backups"'), true);

// ── GitHub URLs ──
$u = file_get_contents("$app/updater.php");
check('urls: version URL points at frisoftltd', str_contains($u, 'raw.githubusercontent.com/frisoftltd/fsa-journal-updates/main/version.json'), true);
check('urls: base URL points at frisoftltd', str_contains($u, 'raw.githubusercontent.com/frisoftltd/fsa-journal-updates/main/app'), true);
check('urls: no acrobcrypto250 left', str_contains($u, 'acrobcrypto250'), false);
$vj = json_decode(file_get_contents("$app/../version.json"), true);
$paths = array_column($vj['files'], 'path');
check('manifest: updater.php exists in the repo', is_file("$app/updater.php"), true);
check('manifest: includes/updater_core.php exists in the repo', is_file("$app/includes/updater_core.php"), true);
check('manifest: never lists config.php', in_array('includes/config.php', $paths, true), false);
require_once __DIR__ . '/manifest_from_git.php';
$exp = manifestFromGit(realpath("$app/.."), (string) $vj['current_version']);
if ($exp === null) { fwrite(STDOUT, "SKIP: manifest equals git diff of previous release (no git history)\n"); }
else { $got = $paths; sort($got); check('manifest: equals the git diff of app/ (no tests/docs) since the previous release', $got, $exp['files']); }

rrm(rtrim(BACKUP_DIR, '/'));
fwrite(STDOUT, "updater_core_guard.php self-test: $pass passed, $fail failed\n");
exit($fail > 0 ? 1 : 0);
