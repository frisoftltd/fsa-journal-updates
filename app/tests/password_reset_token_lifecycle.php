<?php
/**
 * FundedControl — password reset token lifecycle + resend-throttle self-test (v3.35.0).
 *
 * createPasswordResetToken()/consumePasswordResetToken()/shouldThrottleResend() are plain
 * functions in includes/auth.php (not methods on a DB-constructed class), so this needs
 * no Reflection trick — just a tiny fake PDO standing in for the password_reset_tokens
 * table. No real database, no network, no config.php (auth.php itself requires neither).
 *
 * Run: `php app/tests/password_reset_token_lifecycle.php`
 */
require_once __DIR__ . '/../includes/auth.php';

$pass = 0; $fail = 0;
function check(string $label, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $label — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
}

// ── Fake password_reset_tokens table ────────────────────────────────────────────
class FakeResetStmt {
    private $db; private $sql; private $lastRow = null;
    public function __construct($db, $sql) { $this->db = $db; $this->sql = $sql; }
    public function execute($params = []) {
        $sql = $this->sql;
        $now = date('Y-m-d H:i:s');
        if (str_starts_with($sql, 'DELETE FROM password_reset_tokens')) {
            [$userId] = $params;
            foreach ($this->db->rows as $id => $r) {
                if ($r['user_id'] === $userId && $r['used_at'] === null) unset($this->db->rows[$id]);
            }
        } elseif (str_starts_with($sql, 'INSERT INTO password_reset_tokens')) {
            [$userId, $hash, $ttlSeconds] = $params;
            $id = $this->db->nextId++;
            $this->db->rows[$id] = [
                'id' => $id, 'user_id' => $userId, 'token_hash' => $hash,
                'expires_at' => date('Y-m-d H:i:s', time() + (int) $ttlSeconds),
                'used_at' => null,
            ];
        } elseif (str_starts_with($sql, 'SELECT id, user_id FROM password_reset_tokens')) {
            [$hash] = $params;
            $this->lastRow = null;
            foreach ($this->db->rows as $r) {
                if ($r['token_hash'] === $hash && $r['used_at'] === null && $r['expires_at'] > $now) {
                    $this->lastRow = $r;
                    break;
                }
            }
        } elseif (str_starts_with($sql, 'UPDATE password_reset_tokens SET used_at')) {
            [$id] = $params;
            if (isset($this->db->rows[$id])) $this->db->rows[$id]['used_at'] = $now;
        }
        return true;
    }
    public function fetch() { return $this->lastRow ?? false; }
}
// Extends PDO (overriding the constructor to skip any real connection) rather than
// duck-typing, since createPasswordResetToken()/consumePasswordResetToken() are
// correctly type-hinted `PDO $db` in production and should stay that way — the fake
// needs to satisfy that type, not the other way around.
class FakeResetDb extends PDO {
    public $rows = [];
    public $nextId = 1;
    public function __construct() {}
    public function prepare($sql, $options = []) { return new FakeResetStmt($this, $sql); }
}

// ── Token lifecycle ──────────────────────────────────────────────────────────────

// Valid token: create for user 42, consume once -> that user's id comes back.
$db = new FakeResetDb();
$token = createPasswordResetToken($db, 42);
check('valid token: created exactly one row', count($db->rows), 1);
check('valid token: consuming it returns the right user_id', consumePasswordResetToken($db, $token), 42);

// Reused: the SAME token consumed a second time must fail -- it was marked used above.
check('reused token: a second consume of the same token returns null', consumePasswordResetToken($db, $token), null);

// Wrong token: a token that was never issued at all.
check('wrong token: an unknown token returns null', consumePasswordResetToken($db, bin2hex(random_bytes(32))), null);

// Expired: a negative TTL means expires_at is already in the past the instant it's created.
$db2 = new FakeResetDb();
$expiredToken = createPasswordResetToken($db2, 7, -10);
check('expired token: consuming it returns null', consumePasswordResetToken($db2, $expiredToken), null);

// Newest token only: requesting a second reset for the same user invalidates the first.
$db3 = new FakeResetDb();
$firstToken = createPasswordResetToken($db3, 99);
$secondToken = createPasswordResetToken($db3, 99);
check('newest-token-only: the first (now-superseded) token no longer works', consumePasswordResetToken($db3, $firstToken), null);
check('newest-token-only: the second (newest) token still works', consumePasswordResetToken($db3, $secondToken), 99);

// Different users never collide with each other's tokens.
$db4 = new FakeResetDb();
$tokenA = createPasswordResetToken($db4, 1);
$tokenB = createPasswordResetToken($db4, 2);
check('two different users: token A resolves to user 1', consumePasswordResetToken($db4, $tokenA), 1);
check('two different users: token B resolves to user 2', consumePasswordResetToken($db4, $tokenB), 2);

// ── Resend-verification 5-minute throttle (pure, no DB) ─────────────────────────

$now = time();
check('throttle: never sent before (null) is never throttled', shouldThrottleResend(null, 300, $now), false);
check('throttle: sent 60s ago, 300s window -> throttled', shouldThrottleResend(date('Y-m-d H:i:s', $now - 60), 300, $now), true);
check('throttle: sent exactly 299s ago, 300s window -> still throttled', shouldThrottleResend(date('Y-m-d H:i:s', $now - 299), 300, $now), true);
check('throttle: sent exactly 300s ago, 300s window -> no longer throttled', shouldThrottleResend(date('Y-m-d H:i:s', $now - 300), 300, $now), false);
check('throttle: sent 400s ago, 300s window -> not throttled', shouldThrottleResend(date('Y-m-d H:i:s', $now - 400), 300, $now), false);

fwrite(STDOUT, "password_reset_token_lifecycle.php self-test: $pass passed, $fail failed\n");
if ($fail > 0) exit(1);
