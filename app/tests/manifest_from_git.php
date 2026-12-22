<?php
// Derives the files a release manifest must list from git history (tests and docs excluded).
// Returns null when git or history is unavailable, so a guard can skip instead of guessing.
function manifestFromGit(string $repoRoot, string $currentVersion): ?array {
    $git = fn(string $args): ?string => (function () use ($repoRoot, $args) {
        $out = []; $rc = 1;
        exec('git -C ' . escapeshellarg($repoRoot) . ' ' . $args . ' 2>&1', $out, $rc);
        return $rc === 0 ? implode("\n", $out) : null;
    })();
    $log = $git('log --format=%H -- version.json');
    if ($log === null || $log === '') return null;
    $base = null;
    foreach (explode("\n", $log) as $h) {
        $v = $git('show ' . $h . ':version.json');
        $j = $v === null ? null : json_decode($v, true);
        if (is_array($j) && ($j['current_version'] ?? null) !== $currentVersion) { $base = $h; break; }
    }
    if ($base === null) return null;
    $changed = $git('diff --name-only ' . $base . ' -- app/');
    $new = $git('ls-files --others --exclude-standard -- app/');
    if ($changed === null || $new === null) return null;
    $files = [];
    foreach (array_filter(array_merge(explode("\n", $changed), explode("\n", $new))) as $p) {
        if (str_starts_with($p, 'app/tests/') || str_starts_with($p, 'app/docs/')) continue;
        $files[substr($p, 4)] = true;
    }
    $paths = array_keys($files); sort($paths);
    return ['base' => $base, 'files' => $paths];
}
