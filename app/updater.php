<?php
/**
 * FundedControl — updater endpoint (v3.38.0). Admin only; the UI lives in admin.php#updates.
 * All logic is in includes/updater_core.php. Changing actions are POST + JSON only.
 */
session_start();
require_once 'includes/config.php';
require_once 'includes/helpers.php';
if (!defined('IS_API')) define('IS_API', true);
requireLogin();
requireAdmin();

define('LOCAL_VERSION_FILE', __DIR__ . '/version.json');
define('GITHUB_VERSION_URL', 'https://raw.githubusercontent.com/frisoftltd/fsa-journal-updates/main/version.json');
define('GITHUB_BASE_URL',    'https://raw.githubusercontent.com/frisoftltd/fsa-journal-updates/main/app');
define('BACKUP_DIR',         __DIR__ . '/backups/');
define('UPDATE_LOG_FILE',    BACKUP_DIR . 'update_log.json');
require_once __DIR__ . '/includes/updater_core.php';

$action = $_GET['action'] ?? '';
if ($action === '') { header('Location: admin.php#updates'); exit; }
header('Content-Type: application/json');

function updaterJson($data, int $code = 200): void { http_response_code($code); echo json_encode($data); exit; }

function fetchUrl($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'FundedControl-Updater/3']);
    $result = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($result !== false && $code === 200) ? $result : false;
}

function updaterLocalVersion(): array {
    $d = is_file(LOCAL_VERSION_FILE) ? json_decode((string) file_get_contents(LOCAL_VERSION_FILE), true) : null;
    return is_array($d) && updaterVersionValid($d['current_version'] ?? null) ? $d : ['current_version' => '0.0.0', 'release_date' => null];
}

function updaterRemoteVersion() {
    $c = fetchUrl(GITHUB_VERSION_URL . '?cb=' . time() . mt_rand(100, 999));
    $d = $c === false ? null : json_decode($c, true);
    return is_array($d) ? $d : null;
}

function updaterCtx(array $extra = []): array {
    $me = currentUser();
    return $extra + ['dir' => __DIR__, 'backup_dir' => BACKUP_DIR, 'log_file' => UPDATE_LOG_FILE, 'base_url' => GITHUB_BASE_URL,
        'from_version' => updaterLocalVersion()['current_version'], 'fetch' => 'fetchUrl', 'prune' => true,
        'admin_name' => $me['username'] ?? '', 'opcache' => function () {
            return function_exists('opcache_reset') && @opcache_reset();
        }];
}

$mutating = in_array($action, ['apply', 'rollback', 'run_migrations'], true);
$input = [];
if ($mutating) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') updaterJson(['error' => 'POST required'], 405);
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) updaterJson(['error' => 'JSON request required'], 400);
    $input = json_decode((string) file_get_contents('php://input'), true) ?: [];
    ignore_user_abort(true);
    @set_time_limit(240);
}

try {
    switch ($action) {
        case 'check':
            $local = updaterLocalVersion();
            $remote = updaterRemoteVersion();
            $out = ['local_version' => $local['current_version'], 'local_date' => $local['release_date'] ?? null,
                'remote_version' => $remote['current_version'] ?? null, 'release_date' => $remote['release_date'] ?? null,
                'changelog' => $remote['changelog'] ?? [], 'release_notes' => $remote['release_notes'] ?? '',
                'file_count' => is_array($remote['files'] ?? null) ? count($remote['files']) : 0,
                'inline_migrations_ignored' => is_array($remote['db_migrations'] ?? null) ? count($remote['db_migrations']) : 0,
                'remote_error' => $remote ? null : 'Cannot reach GitHub or its version.json is unreadable.',
                'has_update' => $remote && updaterVersionValid($remote['current_version'] ?? null) && version_compare($remote['current_version'], $local['current_version'], '>'),
                'log' => array_slice(updaterLogRead(UPDATE_LOG_FILE), 0, 10), 'backups' => array_values(getBackups())];
            try { $out['migrations'] = updaterMigrationState(getDB(), __DIR__ . '/migrations'); }
            catch (Throwable $e) { error_log('Updater migration status failed: ' . $e->getMessage()); $out['migrations'] = null; $out['migrations_error'] = 'Could not read migration status.'; }
            updaterJson($out);

        case 'apply':
            $remote = updaterRemoteVersion();
            if (!$remote) updaterJson(['error' => 'Cannot reach GitHub.']);
            updaterJson(updaterApply($remote, updaterCtx(['force' => !empty($input['force'])])));

        case 'rollback':
            updaterJson(updaterRollback($input['backup'] ?? '', updaterCtx()));

        case 'run_migrations':
            updaterJson(updaterRunMigrations(getDB(), __DIR__ . '/migrations'));

        case 'list_backups':
            updaterJson(['backups' => array_values(getBackups())]);

        case 'log':
            updaterJson(['log' => updaterLogRead(UPDATE_LOG_FILE)]);

        default:
            updaterJson(['error' => 'Unknown action'], 404);
    }
} catch (Throwable $e) {
    error_log('Updater error: ' . $e->getMessage());
    updaterJson(['error' => 'The updater hit an unexpected error. Check the server log.'], 500);
}
