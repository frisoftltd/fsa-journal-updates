<?php
/**
 * FundedControl — updater core (v3.38.0)
 * Everything updater.php does, as plain functions with injectable I/O so it can be tested
 * without GitHub or a database. updater.php is only the admin-gated HTTP wrapper.
 */

const UPDATER_LOG_CAP = 30;

// ── paths ────────────────────────────────────────────────────────────────

/** A manifest path we are willing to touch: relative, no traversal, no dotfiles. */
function updaterSafePath($p): bool {
    if (!is_string($p) || $p === '' || strlen($p) > 200) return false;
    if (!preg_match('#^[A-Za-z0-9._/-]+$#', $p) || $p[0] === '/') return false;
    foreach (explode('/', $p) as $seg) {
        if ($seg === '' || $seg[0] === '.') return false;
    }
    return true;
}

/** Paths a manifest may never overwrite, whatever its "critical" flag says. */
function updaterIsProtected(string $p): bool {
    $l = strtolower($p);
    return $l === 'includes/config.php' || $l === 'version.json' || strpos($l, 'backups/') === 0;
}

/** Manifest order, except the updater itself goes last so a half-finished run keeps a working one. */
function updaterOrderPaths(array $paths): array {
    $tail = ['includes/updater_core.php', 'updater.php'];
    $head = array_values(array_filter($paths, fn($p) => !in_array($p, $tail, true)));
    foreach ($tail as $t) if (in_array($t, $paths, true)) $head[] = $t;
    return $head;
}

/** Null when the downloaded content is fit to write, else the reason it is not. */
function updaterContentError(string $path, string $content): ?string {
    if ($content === '') return 'empty download';
    if (substr($path, -4) === '.php') {
        try { token_get_all($content, TOKEN_PARSE); }
        catch (ParseError $e) { return 'PHP syntax error: ' . $e->getMessage(); }
    }
    if (substr($path, -5) === '.json' && json_decode($content) === null && json_last_error() !== JSON_ERROR_NONE) return 'invalid JSON';
    return null;
}

/** Write via a temp file in the same folder and rename over the target, so a reader never sees half a file. */
function updaterWriteAtomic(string $dest, string $content): bool {
    $dir = dirname($dest);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
    $tmp = $dest . '.tmp' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $content) === false) { @unlink($tmp); return false; }
    if (is_file($dest)) @chmod($tmp, fileperms($dest) & 0777);
    if (@rename($tmp, $dest)) return true;
    $ok = @copy($tmp, $dest);
    @unlink($tmp);
    return $ok;
}

function updaterVersionValid($v): bool {
    return is_string($v) && preg_match('/^\d+(\.\d+){1,3}$/', $v) === 1;
}

function updaterBackupNameValid($n): bool {
    return is_string($n) && preg_match('/^backup_v[0-9A-Za-z.]+_\d{8}_\d{6}(_[a-z0-9]+)?$/', $n) === 1;
}

// ── run log (survives a reload) ─────────────────────────────────────────

function updaterLogRead(string $file): array {
    if (!is_file($file)) return [];
    $d = json_decode((string) @file_get_contents($file), true);
    return is_array($d) ? $d : [];
}

function updaterLogAppend(string $file, array $run): void {
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $fh = @fopen($file, 'c+');
    if (!$fh) { error_log('Updater: cannot open the update log'); return; }
    flock($fh, LOCK_EX);
    $cur = json_decode((string) stream_get_contents($fh), true);
    $cur = is_array($cur) ? $cur : [];
    array_unshift($cur, $run);
    $cur = array_slice($cur, 0, UPDATER_LOG_CAP);
    ftruncate($fh, 0); rewind($fh);
    fwrite($fh, json_encode($cur, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    fflush($fh); flock($fh, LOCK_UN); fclose($fh);
}

// ── apply ────────────────────────────────────────────────────────────────

/**
 * Applies a remote manifest. $ctx: dir, backup_dir, log_file, base_url, from_version, fetch(url): string|false,
 * and optional force, admin_name, now, opcache(): bool, prune.
 * Nothing is written unless every download passed its checks and every backup copy verified.
 * version.json is bumped only when every file was written and matches GitHub's copy.
 */
function updaterApply($remote, array $ctx): array {
    $now = $ctx['now'] ?? time();
    $dir = rtrim($ctx['dir'], '/\\');
    $bdir = rtrim($ctx['backup_dir'], '/\\');
    $fetch = $ctx['fetch'];
    $run = ['id' => bin2hex(random_bytes(6)), 'kind' => 'update', 'time' => date('Y-m-d H:i:s', $now),
        'admin' => $ctx['admin_name'] ?? '', 'from' => $ctx['from_version'], 'to' => is_array($remote) ? ($remote['current_version'] ?? null) : null,
        'forced' => !empty($ctx['force']), 'status' => 'failed', 'error' => null, 'backup' => null,
        'files' => [], 'opcache_reset' => false];
    $end = function (?string $err = null) use (&$run, $ctx) {
        $run['error'] = $err;
        updaterLogAppend($ctx['log_file'], $run);
        return $run;
    };

    if (!is_array($remote) || !updaterVersionValid($remote['current_version'] ?? null) || !is_array($remote['files'] ?? null) || !$remote['files']) {
        return $end('The remote version.json is missing, unreadable or has no file list.');
    }
    if (empty($ctx['force']) && version_compare($remote['current_version'], $ctx['from_version'], '<=')) {
        return $end('Already up to date.');
    }

    // Plan: anything unsafe aborts the whole run before a single byte is touched.
    $todo = [];
    foreach ($remote['files'] as $f) {
        $p = is_array($f) ? ($f['path'] ?? null) : null;
        if (!updaterSafePath($p)) { $run['files'][] = ['path' => is_string($p) ? $p : '?', 'status' => 'failed', 'detail' => 'unsafe path in manifest']; return $end('The manifest contains an unsafe path. Nothing was changed.'); }
        if (isset($todo[$p])) continue;
        if (updaterIsProtected($p) || !empty($f['critical'])) { $run['files'][] = ['path' => $p, 'status' => 'skipped', 'detail' => 'protected']; $todo[$p] = null; continue; }
        $todo[$p] = true;
    }
    $paths = updaterOrderPaths(array_keys(array_filter($todo)));

    // Download and check everything first.
    $content = []; $bad = false; $cb = $now . mt_rand(100, 999);
    foreach ($paths as $p) {
        $c = $fetch($ctx['base_url'] . '/' . $p . '?cb=' . $cb);
        $err = $c === false ? 'download failed' : updaterContentError($p, $c);
        if ($err !== null) { $bad = true; $run['files'][] = ['path' => $p, 'status' => 'failed', 'detail' => $err]; continue; }
        $content[$p] = $c;
    }
    if ($bad) {
        foreach ($paths as $p) if (isset($content[$p])) $run['files'][] = ['path' => $p, 'status' => 'skipped', 'detail' => 'not written: another file failed its checks'];
        return $end('Some files could not be downloaded or failed their checks. Nothing was changed.');
    }

    // Back up every file we are about to replace, plus version.json, and prove the copies.
    $name = 'backup_v' . preg_replace('/[^0-9A-Za-z.]/', '', (string) $ctx['from_version']) . '_' . date('Ymd_His', $now);
    while (is_dir($bdir . '/' . $name)) $name .= '_b';
    $bpath = $bdir . '/' . $name;
    $existing = []; $created = [];
    foreach ($paths as $p) { is_file($dir . '/' . $p) ? $existing[] = $p : $created[] = $p; }
    $toBack = $existing; if (is_file($dir . '/version.json')) $toBack[] = 'version.json';
    if (!is_dir($bdir)) @mkdir($bdir, 0755, true);
    if (!is_file($bdir . '/.htaccess')) @file_put_contents($bdir . '/.htaccess', "Require all denied\nDeny from all\n");
    foreach ($toBack as $p) {
        $src = file_get_contents($dir . '/' . $p);
        if ($src === false || !updaterWriteAtomic($bpath . '/' . $p, $src) || hash_file('sha256', $bpath . '/' . $p) !== hash('sha256', $src)) {
            $run['files'][] = ['path' => $p, 'status' => 'failed', 'detail' => 'could not back up'];
            return $end('The backup could not be completed. Nothing was changed.');
        }
    }
    updaterWriteAtomic($bpath . '/_manifest.json', json_encode(['from' => $ctx['from_version'], 'to' => $remote['current_version'], 'time' => $run['time'],
        'files' => $existing, 'created' => $created, 'has_version_json' => in_array('version.json', $toBack, true)]));
    $run['backup'] = $name;

    // Write, then confirm each file on disk is what we downloaded.
    $written = [];
    foreach ($paths as $p) {
        $want = hash('sha256', $content[$p]);
        if (!updaterWriteAtomic($dir . '/' . $p, $content[$p])) { $run['files'][] = ['path' => $p, 'status' => 'failed', 'detail' => 'could not write (check folder permissions)']; continue; }
        if (@hash_file('sha256', $dir . '/' . $p) !== $want) { $run['files'][] = ['path' => $p, 'status' => 'failed', 'detail' => 'file on disk differs from what was downloaded']; continue; }
        $written[$p] = $want;
    }
    if (!empty($ctx['opcache'])) $run['opcache_reset'] = (bool) ($ctx['opcache'])();

    // Compare each written file with a fresh copy from GitHub (cache-busted).
    $cb2 = $now . mt_rand(100, 999);
    foreach ($written as $p => $hash) {
        $again = $fetch($ctx['base_url'] . '/' . $p . '?cb=' . $cb2);
        if ($again === false) $run['files'][] = ['path' => $p, 'status' => 'mismatch', 'detail' => 'could not re-fetch the GitHub copy to compare', 'sha256' => $hash];
        elseif (hash('sha256', $again) !== $hash) $run['files'][] = ['path' => $p, 'status' => 'mismatch', 'detail' => 'differs from the GitHub copy', 'sha256' => $hash];
        else $run['files'][] = ['path' => $p, 'status' => 'written', 'detail' => 'matches GitHub', 'sha256' => $hash];
    }

    $ok = count($written) === count($paths);
    foreach ($run['files'] as $f) if (in_array($f['status'], ['failed', 'mismatch'], true)) $ok = false;
    if ($ok) {
        if (updaterWriteAtomic($dir . '/version.json', json_encode($remote, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))) {
            $run['status'] = 'success';
            if (!empty($ctx['prune']) && function_exists('pruneOldBackups')) pruneOldBackups(20, $name);
            return $end(null);
        }
        return $end('Every file was written, but version.json could not be updated.');
    }
    return $end('Some files failed or do not match GitHub. version.json was NOT updated. Use Roll back to return to the previous state.');
}

/** Restores a backup: its files, version.json when it holds one, and removes files the update created. */
function updaterRollback($name, array $ctx): array {
    $now = $ctx['now'] ?? time();
    $dir = rtrim($ctx['dir'], '/\\'); $bdir = rtrim($ctx['backup_dir'], '/\\');
    $run = ['id' => bin2hex(random_bytes(6)), 'kind' => 'rollback', 'time' => date('Y-m-d H:i:s', $now), 'admin' => $ctx['admin_name'] ?? '',
        'from' => $ctx['from_version'] ?? null, 'to' => null, 'forced' => false, 'status' => 'failed', 'error' => null, 'backup' => $name, 'files' => [], 'opcache_reset' => false];
    $end = function (?string $err = null) use (&$run, $ctx) { $run['error'] = $err; updaterLogAppend($ctx['log_file'], $run); return $run; };

    if (!updaterBackupNameValid($name) || !is_dir($bdir . '/' . $name)) return $end('Backup not found.');
    $bpath = $bdir . '/' . $name;
    $m = is_file($bpath . '/_manifest.json') ? json_decode((string) file_get_contents($bpath . '/_manifest.json'), true) : null;
    $restore = []; $remove = [];
    if (is_array($m)) {
        $restore = $m['files'] ?? []; if (!empty($m['has_version_json'])) $restore[] = 'version.json';
        $remove = $m['created'] ?? [];
        $run['to'] = $m['from'] ?? null;
    } else {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($bpath, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) if ($f->isFile()) $restore[] = str_replace('\\', '/', substr($f->getPathname(), strlen($bpath) + 1));
    }
    foreach ($restore as $p) {
        $src = $bpath . '/' . $p;
        if (!updaterSafePath($p) || strtolower($p) === 'includes/config.php' || !is_file($src)) { $run['files'][] = ['path' => (string) $p, 'status' => 'failed', 'detail' => 'not restorable']; continue; }
        $c = file_get_contents($src);
        if ($c !== false && updaterWriteAtomic($dir . '/' . $p, $c) && @hash_file('sha256', $dir . '/' . $p) === hash('sha256', $c)) $run['files'][] = ['path' => $p, 'status' => 'written', 'detail' => 'restored'];
        else $run['files'][] = ['path' => $p, 'status' => 'failed', 'detail' => 'could not restore'];
    }
    foreach ($remove as $p) {
        if (!updaterSafePath($p) || updaterIsProtected($p)) continue;
        if (!is_file($dir . '/' . $p)) { $run['files'][] = ['path' => $p, 'status' => 'skipped', 'detail' => 'already absent']; continue; }
        $run['files'][] = @unlink($dir . '/' . $p) ? ['path' => $p, 'status' => 'written', 'detail' => 'removed (added by that update)'] : ['path' => $p, 'status' => 'failed', 'detail' => 'could not remove'];
    }
    if (!empty($ctx['opcache'])) $run['opcache_reset'] = (bool) ($ctx['opcache'])();
    $ok = true; foreach ($run['files'] as $f) if ($f['status'] === 'failed') $ok = false;
    $run['status'] = $ok ? 'success' : 'failed';
    return $end($ok ? null : 'Some files could not be restored.');
}

// ── backups (moved here unchanged from updater.php v3.22.10) ────────────────

function getBackups() {
    if (!is_dir(BACKUP_DIR)) return [];
    $dirs = glob(BACKUP_DIR . 'backup_*', GLOB_ONLYDIR);
    $out  = [];
    foreach ($dirs as $d) {
        $name = basename($d);
        $out[$name] = ['name' => $name, 'date' => filemtime($d), 'path' => $d];
    }
    uasort($out, fn($a, $b) => $b['date'] <=> $a['date']);
    return $out;
}

/** Keeps only the newest $keep backups; never deletes $justCreated or anything resolving outside BACKUP_DIR. */
function pruneOldBackups(int $keep, string $justCreated = ''): array {
    $backups = getBackups();
    $realBackupDir = realpath(BACKUP_DIR);
    $removed = [];
    $i = 0;
    foreach ($backups as $name => $info) {
        $i++;
        if ($i <= $keep) continue;
        if ($name === $justCreated) continue;
        $realPath = realpath($info['path']);
        if ($realBackupDir === false || $realPath === false || strpos($realPath, $realBackupDir . DIRECTORY_SEPARATOR) !== 0) continue;
        deleteDirRecursive($realPath);
        $removed[] = $name;
    }
    return $removed;
}

function deleteDirRecursive(string $dir): void {
    if (!is_dir($dir)) return;
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

// ── database migrations (mirrors migrate.php's runner and its schema_migrations table) ──

/** Pure: sorts migration files into pending / checksum-mismatched / settled. $rows is schema_migrations keyed by filename. */
function updaterClassifyMigrations(array $checksums, array $rows): array {
    $pending = []; $mismatch = []; $settled = [];
    foreach ($checksums as $file => $sum) {
        $row = $rows[$file] ?? null;
        if ($row === null) { $pending[$file] = ['attempted' => false, 'error' => null]; continue; }
        if ($row['status'] === 'failed') { $pending[$file] = ['attempted' => true, 'error' => $row['error_message'] ?? null]; continue; }
        if (!hash_equals((string) $row['checksum'], $sum)) { $mismatch[] = $file; continue; }
        $settled[] = $file;
    }
    return ['pending' => $pending, 'mismatches' => $mismatch, 'settled' => $settled];
}

function updaterEnsureMigrationsTable(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        id INT AUTO_INCREMENT PRIMARY KEY, filename VARCHAR(255) NOT NULL UNIQUE, checksum CHAR(64) NOT NULL,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, execution_ms INT NULL,
        status ENUM('applied','failed','baselined') NOT NULL DEFAULT 'applied', error_message TEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

function updaterMigrationState(PDO $db, string $dir): array {
    updaterEnsureMigrationsTable($db);
    $files = glob($dir . '/*.sql') ?: []; sort($files, SORT_STRING);
    $sums = [];
    foreach ($files as $f) $sums[basename($f)] = hash('sha256', file_get_contents($f));
    $rows = [];
    $st = $db->query("SELECT * FROM schema_migrations");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[$r['filename']] = $r;
    $st->closeCursor();
    $c = updaterClassifyMigrations($sums, $rows);
    $c['settled_count'] = count($c['settled']); unset($c['settled']);
    return $c;
}

/** Same behaviour as migrate.php mode=run: refuses on a checksum mismatch, stops at the first failure, records every attempt. */
function updaterRunMigrations(PDO $db, string $dir): array {
    $state = updaterMigrationState($db, $dir);
    if ($state['mismatches']) return ['blocked' => true, 'mismatches' => $state['mismatches'], 'results' => []];
    $results = [];
    foreach (array_keys($state['pending']) as $filename) {
        $sql = file_get_contents($dir . '/' . $filename);
        $statements = updaterSplitSql($sql);
        $checksum = hash('sha256', $sql);
        $dml = !updaterContainsDdl($statements);
        $start = microtime(true); $err = null;
        try {
            if ($dml) $db->beginTransaction();
            foreach ($statements as $s) { $q = $db->query($s); $q->closeCursor(); }
            if ($dml) $db->commit();
        } catch (PDOException $e) {
            if ($dml && $db->inTransaction()) $db->rollBack();
            $err = $e->getMessage();
        }
        $ms = (int) round((microtime(true) - $start) * 1000);
        updaterRecordMigration($db, $filename, $checksum, $err === null ? 'applied' : 'failed', $ms, $err);
        $results[] = $err === null ? ['filename' => $filename, 'status' => 'applied', 'execution_ms' => $ms] : ['filename' => $filename, 'status' => 'failed', 'error' => $err];
        if ($err !== null) break;
    }
    return ['blocked' => false, 'mismatches' => [], 'results' => $results];
}

function updaterRecordMigration(PDO $db, string $filename, string $checksum, string $status, ?int $ms, ?string $err): void {
    $db->prepare("INSERT INTO schema_migrations (filename, checksum, execution_ms, status, error_message) VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE checksum = VALUES(checksum), applied_at = CURRENT_TIMESTAMP, execution_ms = VALUES(execution_ms), status = VALUES(status), error_message = VALUES(error_message)")
        ->execute([$filename, $checksum, $ms, $status, $err]);
}

/** Splits SQL on ';' outside quotes and strips -- and # comments (same rules as migrate.php). */
function updaterSplitSql(string $sql): array {
    $out = []; $cur = ''; $len = strlen($sql); $in = null;
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        if ($in !== null) { $cur .= $ch; if ($ch === $in && ($sql[$i - 1] ?? '') !== '\\') $in = null; continue; }
        if ($ch === "'" || $ch === '"' || $ch === '`') { $in = $ch; $cur .= $ch; continue; }
        if (($ch === '-' && ($sql[$i + 1] ?? '') === '-') || $ch === '#') { while ($i < $len && $sql[$i] !== "\n") $i++; continue; }
        if ($ch === ';') { if (trim($cur) !== '') $out[] = trim($cur); $cur = ''; continue; }
        $cur .= $ch;
    }
    if (trim($cur) !== '') $out[] = trim($cur);
    return $out;
}

function updaterContainsDdl(array $statements): bool {
    return (bool) preg_match('/\b(CREATE|ALTER|DROP|RENAME|TRUNCATE)\b/i', implode("\n", $statements));
}
