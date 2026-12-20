<?php
/**
 * FundedControl — trade screenshot labels, cap and merge rules (pure, no DB, no config).
 * Tested by tests/trade_screenshots_test.php.
 */

const SCREENSHOT_MAX = 6;
const SCREENSHOT_MAX_BYTES = 1048576;

// Trade screenshot labels in timeline order; the key is what gets stored.
function screenshotLabels(): array {
    return ['4H' => '4H Context', '1H' => '1H Setup', '15M' => '15M Entry', 'Entry' => 'Entry',
            'Middle' => 'Middle', 'Exit' => 'Exit', 'Other' => 'Other'];
}

// A trade's stored screenshots; a legacy single-file row reads as one "Chart" image.
function screenshotStored(array $row): array {
    $out = [];
    if (!empty($row['screenshots'])) {
        foreach ((json_decode($row['screenshots'], true) ?: []) as $img) {
            if (is_array($img) && !empty($img['file'])) {
                $out[] = ['file' => basename((string)$img['file']), 'label' => (string)($img['label'] ?? 'Chart')];
            }
        }
    } elseif (!empty($row['screenshot'])) {
        $out[] = ['file' => basename((string)$row['screenshot']), 'label' => 'Chart'];
    }
    return $out;
}

// Validates the posted screenshot slots; returns ['uploads'=>[...], 'error'=>?string], moves nothing.
function screenshotCollect(array $files, array $post): array {
    $labels = screenshotLabels();
    $uploads = [];
    for ($i = 1; $i <= SCREENSHOT_MAX; $i++) {
        $f = $files["screenshot_$i"] ?? null;
        $err = $f['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_NO_FILE) continue;
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return ['uploads' => [], 'error' => "Screenshot $i exceeds 1MB limit"];
        if ($err !== UPLOAD_ERR_OK) return ['uploads' => [], 'error' => "Screenshot $i failed to upload (code $err)"];
        if ($f['size'] <= 0) continue;
        if ($f['size'] > SCREENSHOT_MAX_BYTES) {
            return ['uploads' => [], 'error' => "Screenshot $i exceeds 1MB limit (" . round($f['size'] / 1048576, 1) . "MB)"];
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $f['tmp_name']);
        finfo_close($finfo);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            return ['uploads' => [], 'error' => "Screenshot $i is not a valid image"];
        }
        $label = (string)($post["label_$i"] ?? '');
        if (!isset($labels[$label])) return ['uploads' => [], 'error' => "Screenshot $i has an unknown label"];
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION) ?: 'png');
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) $ext = 'png';
        $uploads[] = ['slot' => $i, 'label' => $label, 'tmp' => $f['tmp_name'],
                      'file' => 'trade_' . time() . '_' . bin2hex(random_bytes(8)) . '.' . $ext];
    }
    return ['uploads' => $uploads, 'error' => null];
}

// Merges uploads into a trade's stored set; pure, so a rejected save has touched nothing yet.
function screenshotPlan(array $existing, array $uploads, array $remove, int $max = SCREENSHOT_MAX): array {
    $stored = array_column($existing, 'file');
    $removeSet = array_values(array_intersect(array_map('strval', $remove), $stored));
    if (!$uploads && !$removeSet) return ['error' => null, 'changed' => false, 'final' => $existing, 'delete' => []];
    $final = array_values(array_filter($existing, fn($e) => !in_array($e['file'], $removeSet, true)));
    $delete = $removeSet;
    $seen = [];
    foreach ($uploads as $u) {
        if ($u['label'] === 'Other') continue;
        if (isset($seen[$u['label']])) {
            return ['error' => "Two uploads in this save use the label \"{$u['label']}\". Pick a different label for one.", 'changed' => false, 'final' => $existing, 'delete' => []];
        }
        $seen[$u['label']] = true;
    }
    foreach ($uploads as $u) {
        $entry = ['file' => $u['file'], 'label' => $u['label']];
        $hit = $u['label'] === 'Other' ? false : array_search($u['label'], array_column($final, 'label'), true);
        if ($hit === false) { $final[] = $entry; continue; }
        $delete[] = $final[$hit]['file'];
        $final[$hit] = $entry;
    }
    if (count($final) > $max) {
        return ['error' => "A trade can hold at most $max screenshots; this save would leave " . count($final) . ". Remove some with × first.",
                'changed' => false, 'final' => $existing, 'delete' => []];
    }
    $order = array_flip(array_keys(screenshotLabels()));
    usort($final, fn($a, $b) => ($order[$a['label']] ?? -1) <=> ($order[$b['label']] ?? -1));
    return ['error' => null, 'changed' => true, 'final' => $final, 'delete' => array_values(array_unique($delete))];
}

// Moves collected uploads into $dir via $mover; on any failure removes what it already moved.
function screenshotMove(array $uploads, string $dir, callable $mover): array {
    $moved = [];
    foreach ($uploads as $u) {
        if (!$mover($u['tmp'], $dir . $u['file'])) {
            screenshotDeleteFiles($dir, $moved);
            return ['error' => "Failed to save screenshot {$u['slot']}", 'moved' => []];
        }
        $moved[] = $u['file'];
    }
    return ['error' => null, 'moved' => $moved];
}

function screenshotDeleteFiles(string $dir, array $files): void {
    foreach ($files as $f) {
        $p = $dir . basename((string)$f);
        if (is_file($p)) @unlink($p);
    }
}
