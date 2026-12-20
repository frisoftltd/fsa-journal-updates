<?php
/**
 * FundedControl — trade screenshot merge/cap/label self-test.
 *
 * Pure rules (includes/screenshots.php) run in-process. Each save scenario runs the real
 * TradeController add()/update() in its own PHP subprocess against a fake PDO and a temp
 * upload dir, so the real exit() in jsonError()/jsonResponse() behaves as in production.
 * No database, no network, no config.php.
 *
 * Run: `php app/tests/trade_screenshots_test.php`
 */

require_once __DIR__ . '/../includes/screenshots.php';

const PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

if (($argv[1] ?? '') === '--worker') {
    runWorker($argv[2]);
    exit;
}

$pass = 0; $fail = 0;
function check(string $label, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $label\n");
}


function runCase(array $sc): array {
    $f = tempnam(sys_get_temp_dir(), 'shotsc');
    file_put_contents($f, json_encode($sc));
    exec('php ' . escapeshellarg(__FILE__) . ' --worker ' . escapeshellarg($f) . ' 2>&1', $lines, $code);
    $lines = array_values(array_filter($lines, 'strlen'));
    @unlink($f);
    return ['resp' => json_decode($lines[0] ?? '', true), 'dbg' => json_decode($lines[1] ?? '', true), 'code' => $code, 'raw' => $lines];
}
function tradeUpdateCalls(array $r): array {
    return array_values(array_filter($r['dbg']['calls'] ?? [], fn($c) => str_starts_with($c[0], 'UPDATE trades SET')));
}
function savedJson(array $r): ?array {
    $c = tradeUpdateCalls($r)[0] ?? null;
    if (!$c) return null;
    $p = $c[1];
    $j = $p[count($p) - 3]; // params end: screenshot, screenshots, id, user_id
    return $j === null ? [] : json_decode($j, true);
}
function labelsOf(?array $imgs): array { return array_column($imgs ?? [], 'label'); }

$S = ['4h' => 'old4h.png', '1h' => 'old1h.png', 'entry' => 'oldentry.png', 'exit' => 'oldexit.png'];
$stored = fn(array $pairs) => array_map(fn($p) => ['file' => $p[0], 'label' => $p[1]], $pairs);
$base4 = $stored([[$S['4h'], '4H'], [$S['1h'], '1H'], [$S['entry'], 'Entry']]);

// ── Pure rules ────────────────────────────────────────────────────────────────
check('cap constant is 6', SCREENSHOT_MAX === 6);
check('label list is in timeline order, Middle before Exit before Other',
    array_keys(screenshotLabels()) === ['4H', '1H', '15M', 'Entry', 'Middle', 'Exit', 'Other']);
check('stored: JSON column is read as is', screenshotStored(['screenshots' => json_encode($base4), 'screenshot' => $S['4h']]) === $base4);
check('stored: legacy-only row reads as one Chart image', screenshotStored(['screenshots' => null, 'screenshot' => 'leg.png']) === [['file' => 'leg.png', 'label' => 'Chart']]);
check('stored: empty row reads as nothing', screenshotStored(['screenshots' => null, 'screenshot' => null]) === []);
$u = fn(string $label, string $file) => ['slot' => 1, 'label' => $label, 'file' => $file, 'tmp' => '/x'];
$p = screenshotPlan($base4, [$u('Middle', 'n.png')], []);
check('plan: Middle added after Entry, nothing deleted', labelsOf($p['final']) === ['4H', '1H', 'Entry', 'Middle'] && $p['delete'] === []);
$p = screenshotPlan($base4, [$u('Entry', 'n.png')], []);
check('plan: same label replaces only that image', count($p['final']) === 3 && $p['delete'] === [$S['entry']]);
$p = screenshotPlan($base4, [$u('Other', 'a.png'), ['slot' => 2] + $u('Other', 'b.png')], []);
check('plan: Other always adds, twice in one save too', count($p['final']) === 5 && $p['delete'] === [] && $p['error'] === null);
$p = screenshotPlan($base4, [$u('Exit', 'a.png'), ['slot' => 2] + $u('Exit', 'b.png')], []);
check('plan: same label twice in one save is rejected', $p['error'] !== null && !$p['changed']);
$p = screenshotPlan($base4, [], []);
check('plan: no uploads and no removals changes nothing', !$p['changed'] && $p['error'] === null);
$p = screenshotPlan($base4, [], ['ghost.png', '../../etc/passwd']);
check('plan: removing a file that is not on the trade is ignored', !$p['changed'] && $p['delete'] === []);
$six = $stored([['a', '4H'], ['b', '1H'], ['c', '15M'], ['d', 'Entry'], ['e', 'Middle'], ['f', 'Exit']]);
$p = screenshotPlan($six, [$u('Other', 'n.png')], []);
check('plan: 7th image rejected with a clear message', $p['error'] !== null && str_contains($p['error'], 'at most 6'));
$p = screenshotPlan($six, [$u('Other', 'n.png')], ['a']);
check('plan: removing one makes room for another', $p['error'] === null && count($p['final']) === 6 && $p['delete'] === ['a']);
$p = screenshotPlan($six, [$u('Exit', 'n.png')], []);
check('plan: replacing at the cap is allowed', $p['error'] === null && count($p['final']) === 6);
$p = screenshotPlan($stored([['x', 'Exit'], ['y', '4H']]), [], []);
check('plan: unchanged set keeps its stored order', $p['final'] === $stored([['x', 'Exit'], ['y', '4H']]));

// ── Controller scenarios ──────────────────────────────────────────────────────
// A: Middle onto 4H+1H+Entry
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => $S['4h'], 'screenshots' => json_encode($base4)],
    'existing' => [$S['4h'], $S['1h'], $S['entry']], 'uploads' => [['slot' => 5, 'label' => 'Middle']]]);
$j = savedJson($r);
check('A: ran clean', $r['code'] === 0 && ($r['resp']['success'] ?? false) === true);
check('A: 4 images, nothing lost, Middle after Entry', labelsOf($j) === ['4H', '1H', 'Entry', 'Middle']);
check('A: all 3 old files and 1 new file on disk', count($r['dbg']['files']) === 4 && !array_diff([$S['4h'], $S['1h'], $S['entry']], $r['dbg']['files']));
check('A: legacy screenshot column keeps the first image', tradeUpdateCalls($r)[0][1][count(tradeUpdateCalls($r)[0][1]) - 4] === $S['4h']);

// B: Exit replaces Exit; old file deleted after the DB update
$exitTrade = $stored([[$S['4h'], '4H'], [$S['exit'], 'Exit']]);
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => $S['4h'], 'screenshots' => json_encode($exitTrade)],
    'existing' => [$S['4h'], $S['exit']], 'uploads' => [['slot' => 6, 'label' => 'Exit']]]);
$j = savedJson($r);
check('B: still 2 images, Exit replaced', labelsOf($j) === ['4H', 'Exit'] && $j[1]['file'] !== $S['exit']);
check('B: old Exit file deleted, 4H kept, new file present', !in_array($S['exit'], $r['dbg']['files']) && in_array($S['4h'], $r['dbg']['files']) && in_array($j[1]['file'], $r['dbg']['files']));
check('B: old file was still on disk when the UPDATE ran', in_array($S['exit'], $r['dbg']['files_at_update'] ?? []));

// B2: UPDATE fails -> old file kept, new file removed
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => $S['4h'], 'screenshots' => json_encode($exitTrade)],
    'existing' => [$S['4h'], $S['exit']], 'uploads' => [['slot' => 6, 'label' => 'Exit']], 'fail_update' => true]);
check('B2: failed UPDATE reports an error', isset($r['resp']['error']));
check('B2: old Exit file survives, no stray new file', $r['dbg']['files'] === [$S['4h'], $S['exit']]);

// C: Middle and Exit in one save
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => $S['4h'], 'screenshots' => json_encode($base4)],
    'existing' => [$S['4h'], $S['1h'], $S['entry']], 'uploads' => [['slot' => 5, 'label' => 'Middle'], ['slot' => 6, 'label' => 'Exit']]]);
$j = savedJson($r);
check('C: both added, 5 images in timeline order', labelsOf($j) === ['4H', '1H', 'Entry', 'Middle', 'Exit'] && count($r['dbg']['files']) === 5);

// D: exceed the cap
$files6 = ['a.png', 'b.png', 'c.png', 'd.png', 'e.png', 'f.png'];
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => 'a.png', 'screenshots' => json_encode($six)],
    'existing' => $files6, 'uploads' => [['slot' => 1, 'label' => 'Other']]]);
check('D: over the cap gives a clear error', str_contains($r['resp']['error'] ?? '', 'at most 6'));
check('D: no UPDATE ran, no file saved or deleted', !tradeUpdateCalls($r) && $r['dbg']['files'] === $files6);

// E: legacy-only trade, add Exit
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => 'legacy.png', 'screenshots' => null],
    'existing' => ['legacy.png'], 'uploads' => [['slot' => 6, 'label' => 'Exit']]]);
$j = savedJson($r);
check('E: legacy image kept as Chart, Exit added', labelsOf($j) === ['Chart', 'Exit'] && $j[0]['file'] === 'legacy.png');
check('E: legacy file still on disk', in_array('legacy.png', $r['dbg']['files']) && count($r['dbg']['files']) === 2);

// F: no files, no removals -> screenshot columns never written (legacy row included)
foreach ([['legacy', ['screenshot' => 'legacy.png', 'screenshots' => null], ['legacy.png']], ['json', ['screenshot' => $S['4h'], 'screenshots' => json_encode($base4)], [$S['4h'], $S['1h'], $S['entry']]]] as [$n, $row, $ex]) {
    $r = runCase(['method' => 'update', 'uid' => 1, 'row' => $row, 'existing' => $ex, 'uploads' => []]);
    $sql = tradeUpdateCalls($r)[0][0] ?? '';
    check("F($n): save with no files succeeds", ($r['resp']['success'] ?? false) === true);
    check("F($n): UPDATE does not mention screenshot columns, files untouched", $sql !== '' && !str_contains($sql, 'screenshot') && count($r['dbg']['files']) === count($ex));
}

// G: remove one with x
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => $S['4h'], 'screenshots' => json_encode($base4)],
    'existing' => [$S['4h'], $S['1h'], $S['entry']], 'uploads' => [], 'remove' => [$S['1h']]]);
$j = savedJson($r);
check('G: only the removed image is gone from the row', labelsOf($j) === ['4H', 'Entry']);
check('G: only the removed file is gone from disk', !in_array($S['1h'], $r['dbg']['files']) && count($r['dbg']['files']) === 2);

// H: new 4H replaces only 4H
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => $S['4h'], 'screenshots' => json_encode($base4)],
    'existing' => [$S['4h'], $S['1h'], $S['entry']], 'uploads' => [['slot' => 1, 'label' => '4H']]]);
$j = savedJson($r);
check('H: 4H replaced, 1H and Entry intact', labelsOf($j) === ['4H', '1H', 'Entry'] && $j[0]['file'] !== $S['4h'] && $j[1]['file'] === $S['1h']);
check('H: old 4H file deleted, 1H and Entry kept', !in_array($S['4h'], $r['dbg']['files']) && in_array($S['1h'], $r['dbg']['files']) && in_array($S['entry'], $r['dbg']['files']));

// I: same label twice in one save
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => $S['4h'], 'screenshots' => json_encode($base4)],
    'existing' => [$S['4h'], $S['1h'], $S['entry']], 'uploads' => [['slot' => 1, 'label' => 'Exit'], ['slot' => 2, 'label' => 'Exit']]]);
check('I: duplicate label in one save rejected, nothing saved', isset($r['resp']['error']) && !tradeUpdateCalls($r) && count($r['dbg']['files']) === 3);

// J: Other twice adds both
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => $S['4h'], 'screenshots' => json_encode($base4)],
    'existing' => [$S['4h'], $S['1h'], $S['entry']], 'uploads' => [['slot' => 1, 'label' => 'Other'], ['slot' => 2, 'label' => 'Other']]]);
check('J: two Other uploads both added', count(savedJson($r) ?? []) === 5);

// K: unknown label, oversize file
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => null, 'screenshots' => null], 'existing' => [], 'uploads' => [['slot' => 1, 'label' => '<b>x</b>']]]);
check('K: unknown label rejected', str_contains($r['resp']['error'] ?? '', 'unknown label') && !tradeUpdateCalls($r));
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => null, 'screenshots' => null], 'existing' => [], 'uploads' => [['slot' => 1, 'label' => 'Entry', 'pad' => 1048577]]]);
check('K: file over 1MB rejected, nothing saved', str_contains($r['resp']['error'] ?? '', '1MB') && $r['dbg']['files'] === []);

// L: removal of a file on disk that is not on this trade is ignored
$r = runCase(['method' => 'update', 'uid' => 1, 'row' => ['screenshot' => $S['4h'], 'screenshots' => json_encode($base4)],
    'existing' => [$S['4h'], $S['1h'], $S['entry'], 'other-trade.png'], 'uploads' => [], 'remove' => ['other-trade.png']]);
check('L: foreign file not deleted, screenshot columns not written', in_array('other-trade.png', $r['dbg']['files']) && !str_contains(tradeUpdateCalls($r)[0][0] ?? 'screenshot', 'screenshot'));

// N: add flow with 3 uploads
$r = runCase(['method' => 'add', 'uid' => 1, 'row' => [], 'existing' => [], 'uploads' => [['slot' => 1, 'label' => '4H'], ['slot' => 3, 'label' => '15M'], ['slot' => 4, 'label' => 'Entry']]]);
$ins = array_values(array_filter($r['dbg']['calls'] ?? [], fn($c) => str_starts_with($c[0], 'INSERT INTO trades')))[0] ?? null;
check('N: add flow saves 3 labelled images', $ins && labelsOf(json_decode($ins[1][count($ins[1]) - 1], true)) === ['4H', '15M', 'Entry'] && count($r['dbg']['files']) === 3);

// Request size headroom (informational for this machine; live values must be checked on the server)
$ini = fn($k) => ini_get($k);
fwrite(STDOUT, 'local php: upload_max_filesize=' . $ini('upload_max_filesize') . ' post_max_size=' . $ini('post_max_size') . ' max_file_uploads=' . $ini('max_file_uploads') . "\n");

fwrite(STDOUT, "trade_screenshots_test.php: $pass passed, $fail failed\n");
if ($fail > 0) exit(1);

// ══════════════════════════════════════════════════════════════════
// WORKER
// ══════════════════════════════════════════════════════════════════

function runWorker(string $scFile): void {
    $sc = json_decode(file_get_contents($scFile), true);
    $dir = sys_get_temp_dir() . '/shotws_' . bin2hex(random_bytes(4)) . '/';
    mkdir($dir);
    $GLOBALS['__DIR'] = $dir;
    $GLOBALS['__SC'] = $sc;
    foreach ($sc['existing'] as $f) file_put_contents($dir . $f, base64_decode(PNG_B64));

    $_FILES = []; $_POST = ['id' => 100, 'stop_loss' => 100, 'take_profit' => 110];
    foreach ($sc['uploads'] as $up) {
        $tmp = tempnam(sys_get_temp_dir(), 'shotup');
        file_put_contents($tmp, base64_decode(PNG_B64) . str_repeat("\0", $up['pad'] ?? 0));
        $_FILES['screenshot_' . $up['slot']] = ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp)];
        $_POST['label_' . $up['slot']] = $up['label'];
    }
    if (!empty($sc['remove'])) $_POST['remove_screenshots'] = json_encode($sc['remove']);

    $db = new class($sc) {
        public $calls = [];
        public function __construct(public $sc) {}
        public function prepare($sql) { return new FakeShotStmt($this, $sql); }
        public function lastInsertId() { return 555; }
    };
    $GLOBALS['__DBO'] = $db;
    register_shutdown_function('workerDump');

    require_once __DIR__ . '/../includes/controllers/TradeController.php';
    $ref = new ReflectionClass('TradeController');
    $t = $ref->newInstanceWithoutConstructor();
    foreach (['db' => $db, 'uid' => $sc['uid'], 'shotMover' => 'rename'] as $k => $v) {
        $p = $ref->getProperty($k); $p->setAccessible(true); $p->setValue($t, $v);
    }
    $sc['method'] === 'add' ? $t->add() : $t->update();
}

function workerDump(): void {
    $files = array_values(array_diff(scandir($GLOBALS['__DIR']), ['.', '..']));
    sort($files);
    echo "\n" . json_encode(['calls' => $GLOBALS['__DBO']->calls, 'files' => $files, 'files_at_update' => $GLOBALS['__AT_UPDATE'] ?? null]) . "\n";
}
function getActiveChallenge() { return ['id' => 1]; }
function tradeLimitStatus($db, $chId) { return ['stopped' => false, 'reason' => null]; }
function validId($val) { return filter_var($val, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]); }
function jsonInput() { return []; }
function safeMediaDir($uid) { return $GLOBALS['__DIR']; }
function computeTradeRiskFields($db, $tradeId) { return []; }
function persistTradeRiskFields($db, $tradeId, $userId, $fields) {}
function jsonError($msg, $code = 200) { echo json_encode(['error' => $msg]) . "\n"; exit; }
function jsonResponse($data) { echo json_encode($data) . "\n"; exit; }

class FakeShotStmt {
    private $lastFetch = false;
    public function __construct(private $db, private $sql) {}
    public function execute($params = []) {
        $this->db->calls[] = [$this->sql, $params];
        $this->lastFetch = false;
        if (str_starts_with($this->sql, 'SELECT id, screenshot, screenshots FROM trades')) {
            $this->lastFetch = ['id' => 100] + $this->db->sc['row'];
        } elseif (str_starts_with($this->sql, 'SELECT result FROM trades')) {
            $this->lastFetch = 'Open';
        } elseif (str_starts_with($this->sql, 'UPDATE trades SET') || str_starts_with($this->sql, 'INSERT INTO trades')) {
            $GLOBALS['__AT_UPDATE'] = array_values(array_diff(scandir($GLOBALS['__DIR']), ['.', '..']));
            if (!empty($this->db->sc['fail_update'])) throw new RuntimeException('simulated DB failure');
        }
        return true;
    }
    public function fetch() { return $this->lastFetch; }
    public function fetchColumn() { return $this->lastFetch; }
    public function fetchAll() { return []; }
}
