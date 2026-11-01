<?php
/**
 * FundedControl — BitfundedImportController sign-consistency guard self-test (v3.31.1).
 *
 * signMismatchReason() is pure logic (no $this->db access at all) living on a class whose
 * constructor requires a real DB (getDB()/uid()) — so this instantiates via
 * ReflectionClass::newInstanceWithoutConstructor() and calls the private method via
 * Reflection, the same "runs standalone, no DB, no network" convention as
 * includes/backtest_engine.php and tests/gate1_parity.js.
 *
 * Run: `php app/tests/bitfunded_import_sign_guard.php`
 */
require_once __DIR__ . '/../includes/controllers/BitfundedImportController.php';

$pass = 0; $fail = 0;
function check(string $label, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $label — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
}

$refClass = new ReflectionClass('BitfundedImportController');
$instance = $refClass->newInstanceWithoutConstructor();
$method = $refClass->getMethod('signMismatchReason');
$method->setAccessible(true);
$signMismatchReason = fn(string $result, float $net, ?float $r) => $method->invoke($instance, $result, $net, $r);

// v3.31.1 — the real case this release closes: BTCUSDT row 122, Win, fees 19.9488,
// net -9.18. Fees alone did this; must never be flagged.
check('Win + negative net (fees-only, row 122 shape): not flagged', $signMismatchReason('Win', -9.18, null), null);
check('Win + negative net + positive R (fees ate a winning R too): not flagged', $signMismatchReason('Win', -5.00, 1.2), null);

// Still always flagged — nothing legitimate produces these.
check('Loss + positive net: flagged', $signMismatchReason('Loss', 36.45, null) !== null, true);
check('negative R + positive net: flagged', $signMismatchReason('Win', 10.00, -0.5) !== null, true);

// Unchanged, unaffected cases.
check('Win + positive net: not flagged', $signMismatchReason('Win', 10.00, null), null);
check('Loss + negative net: not flagged', $signMismatchReason('Loss', -10.00, null), null);
check('Break Even + small negative net (fees only): not flagged', $signMismatchReason('Break Even', -0.01, null), null);
check('positive R + positive net: not flagged', $signMismatchReason('Win', 10.00, 1.5), null);
check('negative R + negative net: not flagged', $signMismatchReason('Loss', -10.00, -1.5), null);

fwrite(STDOUT, "bitfunded_import_sign_guard.php self-test: $pass passed, $fail failed\n");
if ($fail > 0) exit(1);
