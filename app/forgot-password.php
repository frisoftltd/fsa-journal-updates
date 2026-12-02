<?php
/**
 * FundedControl — Forgot Password (v3.35.0)
 * Requests a reset link. Always shows the same message regardless of whether the
 * account exists, is verified, or anything else — see includes/auth.php for the token
 * lifecycle this hands off to.
 */
require_once 'includes/config.php';
require_once 'includes/auth.php';
if (isset($_SESSION['user_id'])) { header('Location: index.php'); exit; }

$submitted = false;
$lastInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted = true;
    $lastInput = trim($_POST['username'] ?? '');
    if ($lastInput !== '') {
        $db = getDB();
        $s = $db->prepare("SELECT id, username, email, status, email_verified FROM users WHERE username = ? OR email = ?");
        $s->execute([$lastInput, $lastInput]);
        $u = $s->fetch();
        // Unverified accounts get no reset email (per the brief), and as of v3.36.0
        // neither does a pending/rejected/suspended one — only 'approved' and verified
        // can reset a password. Every one of those branches is indistinguishable from
        // "no such account" in what's shown below, on purpose.
        if ($u && $u['email'] && ($u['status'] ?? 'approved') === 'approved' && (int) ($u['email_verified'] ?? 0) === 1) {
            $token = createPasswordResetToken($db, (int) $u['id']);
            sendPasswordResetEmail($u['email'], $u['username'], $token);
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
.btn{width:100%;padding:13px;border-radius:8px;border:none;background:#1A56DB;color:#FFFFFF;font-family:'Outfit',sans-serif;font-size:14px;font-weight:600;cursor:pointer}
.btn:hover{opacity:0.9}
.notice{background:#E3F2E8;border:1px solid #B7E1C7;border-radius:8px;padding:14px;font-size:13px;color:#1B7A3D;margin-bottom:16px;text-align:center;line-height:1.6}
.footer{text-align:center;margin-top:20px;font-size:13px;color:#6C7A8D}
.footer a{color:#1A56DB;text-decoration:none;font-weight:500}
.footer a:hover{text-decoration:underline}
</style>
</head>
<body>
<div class="card">
  <div class="logo"><img src="media/fc-logo.png" alt="FundedControl"></div>
  <h1>Reset your password</h1>

  <?php if ($submitted): ?>
    <div class="notice">If an account exists for that username or email and is verified, we've sent instructions to reset your password.</div>
  <?php else: ?>
    <p class="sub">Enter your username or email and we'll send you a link to choose a new password.</p>
    <form method="POST">
      <div class="form-group">
        <label>Username or Email</label>
        <input type="text" name="username" placeholder="Username or email" required autofocus>
      </div>
      <button type="submit" class="btn">Send Reset Link</button>
    </form>
  <?php endif; ?>

  <div class="footer">
    <a href="login.php">Back to sign in</a>
  </div>
</div>
</body>
</html>
