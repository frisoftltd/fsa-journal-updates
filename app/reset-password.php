<?php
/**
 * FundedControl — Reset Password (v3.35.0)
 * Lands from the link in sendPasswordResetEmail(). The token is only actually consumed
 * (single-use) once the new password itself has passed validation — a mistyped
 * confirmation on the first attempt doesn't burn the link, since nothing was reset yet.
 */
require_once 'includes/config.php';
require_once 'includes/auth.php';
if (isset($_SESSION['user_id'])) { header('Location: index.php'); exit; }

$token = trim($_GET['token'] ?? $_POST['token'] ?? '');
$error = '';
$success = false;
$tokenDead = ($token === '');

if (!$tokenDead && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    if (!isValidPassword($password)) {
        $error = 'Password must be at least 8 characters';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match';
    } else {
        $db = getDB();
        $userId = consumePasswordResetToken($db, $token);
        // v3.36.0 — re-checked here, not just at forgot-password.php's own request time:
        // the account could have been suspended in the window between requesting the
        // reset and clicking the link. The token is still consumed either way (single-use
        // holds regardless) — this only decides whether the password actually changes.
        if ($userId !== null) {
            $st = $db->prepare("SELECT status FROM users WHERE id = ?");
            $st->execute([$userId]);
            if (($st->fetchColumn() ?: 'approved') !== 'approved') $userId = null;
        }
        if ($userId === null) {
            $tokenDead = true;
        } else {
            $db->prepare("UPDATE users SET password = ? WHERE id = ?")
                ->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
            $success = true;
        }
    }
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>FundedControl — Reset Password</title>
<link rel="icon" type="image/x-icon" href="favicon.ico">
<link rel="apple-touch-icon" sizes="180x180" href="favicon-180.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{background:#FAFBFC;color:#0B1D3A;font-family:'Outfit',sans-serif;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px}
.card{background:#FFFFFF;border:1px solid #E2E8F0;border-radius:12px;padding:40px;max-width:420px;width:100%;box-shadow:0 4px 12px rgba(0,0,0,0.05)}
.logo{text-align:center;margin-bottom:24px}
.logo img{height:40px;border-radius:8px}
h1{font-size:22px;font-weight:600;margin-bottom:8px;text-align:center}
p.sub{font-size:14px;color:#6C7A8D;line-height:1.6;margin-bottom:24px;text-align:center}
.form-group{margin-bottom:16px}
.form-group label{display:block;font-size:12px;font-weight:500;color:#6C7A8D;text-transform:uppercase;letter-spacing:0.8px;margin-bottom:6px}
.form-group input{width:100%;background:#F1F5F9;border:1px solid #E2E8F0;border-radius:8px;color:#0B1D3A;padding:12px 14px;font-family:'Outfit',sans-serif;font-size:14px;outline:none}
.form-group input:focus{border-color:#1A56DB;box-shadow:0 0 0 3px rgba(26,86,219,0.1)}
.pw-hint{font-size:11px;color:#94A3B8;margin-top:4px}
.btn{width:100%;padding:13px;border-radius:8px;border:none;background:#1A56DB;color:#FFFFFF;font-family:'Outfit',sans-serif;font-size:14px;font-weight:600;cursor:pointer}
.btn:hover{opacity:0.9}
.error{background:#FDEAEA;border:1px solid #F5C6CB;border-radius:8px;padding:10px 14px;font-size:13px;color:#DC3545;margin-bottom:16px;text-align:center}
.notice{background:#E3F2E8;border:1px solid #B7E1C7;border-radius:8px;padding:14px;font-size:13px;color:#1B7A3D;margin-bottom:16px;text-align:center;line-height:1.6}
.footer{text-align:center;margin-top:20px;font-size:13px;color:#6C7A8D}
.footer a{color:#1A56DB;text-decoration:none;font-weight:500}
.footer a:hover{text-decoration:underline}
</style>
</head>
<body>
<div class="card">
  <div class="logo"><img src="media/fc-logo.png" alt="FundedControl"></div>

  <?php if ($success): ?>
    <h1>Password updated</h1>
    <div class="notice">Your password has been changed. You can sign in with it now.</div>
    <div class="footer"><a href="login.php">Sign In →</a></div>

  <?php elseif ($tokenDead): ?>
    <h1>Invalid link</h1>
    <div class="error">This reset link is invalid or has expired.</div>
    <div class="footer"><a href="forgot-password.php">Request a new one</a> &nbsp;·&nbsp; <a href="login.php">Back to sign in</a></div>

  <?php else: ?>
    <h1>Choose a new password</h1>
    <?php if ($error): ?><div class="error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <form method="POST">
      <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
      <div class="form-group">
        <label>New Password</label>
        <input type="password" name="password" placeholder="••••••••" required autofocus>
        <div class="pw-hint">Min 8 characters</div>
      </div>
      <div class="form-group">
        <label>Confirm Password</label>
        <input type="password" name="confirm_password" placeholder="••••••••" required>
      </div>
      <button type="submit" class="btn">Reset Password</button>
    </form>
  <?php endif; ?>
</div>
</body>
</html>
