<?php
/**
 * FundedControl — Create/Reset the Super Admin Account (v3.36.0)
 *
 * CLI-only, run once on the server over SSH. Lives under app/cli/ specifically so the
 * same nginx-level `deny` rule already protecting that path (see
 * docs/backtesting-pipeline.md and bybit_client.php::backtestRequireCli()'s own
 * docblock) covers this script too — it would be catastrophic if a script that can
 * create/reset the one super admin account were reachable over HTTP, so this doesn't
 * rely on the PHP-level guard below alone.
 *
 * Contains no password anywhere in its own source — it generates a fresh random one at
 * runtime, stores only its bcrypt hash, and prints the plaintext to the terminal exactly
 * once. Never writes it to a file, never passes it to error_log() or any other logging
 * call. Copy it straight into a password manager; it cannot be recovered from this
 * script or the database afterward (only --reset can issue a new one).
 *
 * Usage (from the site root, over SSH):
 *   php cli/create_super_admin.php            # creates it; refuses if it already exists
 *   php cli/create_super_admin.php --reset    # issues a brand-new password for it
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "403 Forbidden — this script is CLI-only.\n";
    exit(1);
}

require_once __DIR__ . '/../includes/config.php';

const SUPER_ADMIN_EMAIL = 'fundedcontroll@gmail.com';
const SUPER_ADMIN_USERNAME = 'superadmin';

$reset = in_array('--reset', $argv, true);

$db = getDB();

$existingByEmail = $db->prepare("SELECT id, username, is_admin FROM users WHERE email = ?");
$existingByEmail->execute([SUPER_ADMIN_EMAIL]);
$byEmail = $existingByEmail->fetch();

// Strong, random, high-entropy — 32 hex characters (128 bits), well over the "at least
// 20 characters" requirement. Exists only in memory until the bcrypt hash below is
// computed, then is only ever echoed once, right before the script exits.
$password = bin2hex(random_bytes(16));
$hash = password_hash($password, PASSWORD_DEFAULT);

function printPasswordOnce(string $email, string $username, string $password, string $verb): void {
    echo "\nSuper admin account {$verb}.\n";
    echo "  Username: {$username}\n";
    echo "  Email:    {$email}\n";
    echo "  Password: {$password}\n";
    echo "\nCopy this password into your password manager now — it will not be shown again";
    echo " and is not stored anywhere in plaintext (only its bcrypt hash is kept).\n\n";
}

if ($byEmail) {
    $isAdmin = (int) $byEmail['is_admin'] === 1;

    if ($isAdmin && !$reset) {
        fwrite(STDERR, "A super admin account already exists for " . SUPER_ADMIN_EMAIL . " (user id {$byEmail['id']}).\n");
        fwrite(STDERR, "Run with --reset to issue it a new password instead.\n");
        exit(1);
    }

    // Either --reset on an existing admin, or upgrading a pre-existing non-admin row
    // with this exact email (e.g. it was once a normal signup) — both just need the
    // password hash (re)set and admin/approved/verified flags turned on; nothing else
    // about the row is touched.
    $db->prepare("UPDATE users SET password = ?, status = 'approved', email_verified = 1, is_admin = 1 WHERE id = ?")
        ->execute([$hash, $byEmail['id']]);
    printPasswordOnce(SUPER_ADMIN_EMAIL, $byEmail['username'], $password, $isAdmin ? 'password reset' : 'upgraded to admin');
    exit(0);
}

// No row at all for this email yet — inserting a brand-new one. Guard against the
// username already being taken by a completely different account first, so this fails
// loudly instead of hitting a UNIQUE constraint error (or worse, succeeding against the
// wrong assumption, if this table doesn't enforce uniqueness).
$existingByUsername = $db->prepare("SELECT id, email FROM users WHERE username = ?");
$existingByUsername->execute([SUPER_ADMIN_USERNAME]);
$byUsername = $existingByUsername->fetch();
if ($byUsername) {
    fwrite(STDERR, "Username '" . SUPER_ADMIN_USERNAME . "' is already taken by a different account (user id {$byUsername['id']}, email {$byUsername['email']}).\n");
    fwrite(STDERR, "Resolve that conflict by hand before running this script.\n");
    exit(1);
}

$db->prepare(
    "INSERT INTO users (username, email, password, display_name, avatar_color, status, email_verified, is_admin, created_at)
     VALUES (?, ?, ?, ?, ?, 'approved', 1, 1, NOW())"
)->execute([
    SUPER_ADMIN_USERNAME,
    SUPER_ADMIN_EMAIL,
    $hash,
    SUPER_ADMIN_USERNAME,
    '#' . substr(md5(SUPER_ADMIN_USERNAME), 0, 6),
]);

printPasswordOnce(SUPER_ADMIN_EMAIL, SUPER_ADMIN_USERNAME, $password, 'created');
