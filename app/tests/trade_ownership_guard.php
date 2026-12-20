<?php
/**
 * FundedControl — TradeController::update() cross-user ownership guard self-test (v3.34.0).
 *
 * Proves the fix for the confirmed IDOR in saveTrade()'s update path: before this release,
 * update_trade trusted the submitted trade id for trade_variables/trade_journal/
 * trade_checkins/persistTradeRiskFields() regardless of whether the id actually belonged
 * to the caller. No real database, no network, no config.php anywhere in this file.
 *
 * Each of the three cases below runs TradeController::update() in its OWN php CLI
 * subprocess (via exec()) rather than in-process, specifically so the real jsonError()/
 * jsonResponse() stubs can call a real exit() — exactly like production does — without
 * that exit() being intercepted by saveTrade()'s own `catch (Throwable $e)` the way a
 * thrown-exception stand-in would be. Each subprocess instantiates TradeController via
 * ReflectionClass::newInstanceWithoutConstructor() (same convention as
 * app/tests/bitfunded_import_sign_guard.php) and injects a tiny fake PDO + a chosen uid
 * directly onto the private $db/$uid properties, then prints two JSON lines to stdout:
 * the real response, and a debug dump of every SQL call the fake PDO saw (so the parent
 * process can assert not just "it was rejected" but "nothing beyond the ownership check
 * ever ran").
 *
 * Run: `php app/tests/trade_ownership_guard.php`
 */

if (($argv[1] ?? '') === '--worker') {
    runWorker((int) ($argv[2] ?? 0));
    exit;
}

// ══════════════════════════════════════════════════════════════════
// PARENT — spawns one subprocess per case, asserts on its two stdout lines
// ══════════════════════════════════════════════════════════════════

$pass = 0; $fail = 0;
function check(string $label, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $label\n");
}

function runCase(int $n): array {
    $cmd = 'php ' . escapeshellarg(__FILE__) . ' --worker ' . $n . ' 2>&1';
    exec($cmd, $lines, $exitCode);
    $response = isset($lines[0]) ? json_decode($lines[0], true) : null;
    $debug = isset($lines[1]) ? json_decode($lines[1], true) : null;
    return ['response' => $response, 'debug' => $debug, 'exit_code' => $exitCode, 'raw' => $lines];
}

function callsContaining(array $calls, string $needle): array {
    return array_values(array_filter($calls, fn($c) => str_contains($c[0], $needle)));
}

// ── Case 1: user B (uid=2) tries to update user A's trade #100 ──────────────────
$r = runCase(1);
check('case 1 ran without a PHP fatal (exit code 0)', $r['exit_code'] === 0);
check('case 1: cross-user update is rejected with an error', isset($r['response']['error']));
check('case 1: error message is "Trade not found."', ($r['response']['error'] ?? null) === 'Trade not found.');
check('case 1: never reached the main UPDATE trades statement', empty(callsContaining($r['debug']['calls'] ?? [], 'UPDATE trades SET')));
check('case 1: never touched trade_variables', empty(callsContaining($r['debug']['calls'] ?? [], 'trade_variables')));
check('case 1: never touched trade_journal', empty(callsContaining($r['debug']['calls'] ?? [], 'trade_journal')));
check('case 1: never called persistTradeRiskFields()', empty($r['debug']['persist'] ?? ['nonempty']));

// ── Case 2: user A (uid=1) updates their own trade #100 — must still work ───────
$r = runCase(2);
check('case 2 ran without a PHP fatal (exit code 0)', $r['exit_code'] === 0);
check('case 2: same-user update succeeds', ($r['response']['success'] ?? false) === true);
check('case 2: reached the main UPDATE trades statement exactly once', count(callsContaining($r['debug']['calls'] ?? [], 'UPDATE trades SET')) === 1);
check('case 2: touched trade_variables', !empty(callsContaining($r['debug']['calls'] ?? [], 'trade_variables')));
check(
    "case 2: saveJournal()'s own SELECT ran scoped to (id=100, user_id=1)",
    in_array(['SELECT result FROM trades WHERE id=? AND user_id=?', [100, 1]], $r['debug']['calls'] ?? [])
);
check(
    'case 2: persistTradeRiskFields() was called with (tradeId=100, userId=1)',
    ($r['debug']['persist'] ?? null) === [[100, 1]]
);

// ── Case 3: user A tries to update a trade id that doesn't exist at all ─────────
$r = runCase(3);
check('case 3 ran without a PHP fatal (exit code 0)', $r['exit_code'] === 0);
check('case 3: nonexistent trade id is rejected the same way', ($r['response']['error'] ?? null) === 'Trade not found.');
check('case 3: never reached the main UPDATE trades statement', empty(callsContaining($r['debug']['calls'] ?? [], 'UPDATE trades SET')));

fwrite(STDOUT, "trade_ownership_guard.php self-test: $pass passed, $fail failed\n");
if ($fail > 0) exit(1);

// ══════════════════════════════════════════════════════════════════
// WORKER — runs in its own subprocess, one case, prints 2 JSON lines, real exit()
// ══════════════════════════════════════════════════════════════════

function runWorker(int $case): void {
    // Stubs for every global function the reachable code path calls — none of
    // includes/helpers.php is required, so none of this needs getDB()/uid()/config.php.
    $GLOBALS['__CALLS'] = [];
    $GLOBALS['__PERSIST_CALLS'] = [];

    $db = new class {
        public $trades = [100 => ['id' => 100, 'user_id' => 1, 'result' => 'Open']];
        public function prepare($sql) { return new FakeTradeStmt($this, $sql); }
    };

    switch ($case) {
        case 1: $uid = 2; $tradeId = 100; break; // B attacking A's trade
        case 2: $uid = 1; $tradeId = 100; break; // A updating their own trade
        default: $uid = 1; $tradeId = 999; break; // A updating a trade that doesn't exist
    }

    $GLOBALS['__TEST_PAYLOAD'] = [
        'id' => $tradeId, 'stop_loss' => 100, 'take_profit' => 110,
        'trade_journal' => [['phase' => 'pre_entry', 'emotion_code' => 'settled']],
    ];

    require_once __DIR__ . '/../includes/screenshots.php';
    require_once __DIR__ . '/../includes/controllers/TradeController.php';
    $ref = new ReflectionClass('TradeController');
    $instance = $ref->newInstanceWithoutConstructor();
    $dbProp = $ref->getProperty('db'); $dbProp->setAccessible(true); $dbProp->setValue($instance, $db);
    $uidProp = $ref->getProperty('uid'); $uidProp->setAccessible(true); $uidProp->setValue($instance, $uid);

    $GLOBALS['__TEST_DB'] = $db;
    $instance->update(); // jsonError()/jsonResponse() below print both lines and exit().
}

function getActiveChallenge() { return ['id' => 1]; }
function tradeLimitStatus($db, $chId) { return ['stopped' => false, 'reason' => null]; }
function validId($val) { return filter_var($val, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]); }
function jsonInput() { return $GLOBALS['__TEST_PAYLOAD']; }
function safeMediaDir($uid) { return sys_get_temp_dir() . '/'; }
function computeTradeRiskFields($db, $tradeId) {
    return ['balance_at_day_start' => 9000.0, 'planned_risk_pct' => 0.5, 'actual_risk_pct' => 0.5,
            'risk_deviation_pct' => 0.0, 'target_r' => 2.0, 'clean_rep' => 1, 'exit_quality' => 'open'];
}
function persistTradeRiskFields($db, $tradeId, $userId, $fields) {
    $GLOBALS['__PERSIST_CALLS'][] = [$tradeId, $userId];
}
function jsonError($msg, $code = 200) {
    echo json_encode(['error' => $msg]) . "\n";
    echo json_encode(['calls' => $GLOBALS['__TEST_DB']->calls ?? [], 'persist' => $GLOBALS['__PERSIST_CALLS']]) . "\n";
    exit;
}
function jsonResponse($data) {
    echo json_encode($data) . "\n";
    echo json_encode(['calls' => $GLOBALS['__TEST_DB']->calls ?? [], 'persist' => $GLOBALS['__PERSIST_CALLS']]) . "\n";
    exit;
}

class FakeTradeStmt {
    private $db; private $sql; private $lastFetch = null;
    public function __construct($db, $sql) { $this->db = $db; $this->sql = $sql; }
    public function execute($params = []) {
        if (!isset($this->db->calls)) $this->db->calls = [];
        $this->db->calls[] = [$this->sql, $params];
        $this->lastFetch = null;
        if (str_starts_with($this->sql, 'SELECT id, screenshot, screenshots FROM trades WHERE id=? AND user_id=?')) {
            [$id, $userId] = $params;
            $row = $this->db->trades[$id] ?? null;
            $this->lastFetch = ($row && (int) $row['user_id'] === (int) $userId) ? ['id' => $id, 'screenshot' => null, 'screenshots' => null] : false;
        } elseif (str_starts_with($this->sql, 'SELECT result FROM trades WHERE id=? AND user_id=?')) {
            [$id, $userId] = $params;
            $row = $this->db->trades[$id] ?? null;
            $this->lastFetch = ($row && (int) $row['user_id'] === (int) $userId) ? $row['result'] : false;
        }
        return true;
    }
    public function fetch() { return $this->lastFetch === null ? false : $this->lastFetch; }
    public function fetchColumn() { return $this->lastFetch === null ? false : $this->lastFetch; }
}
