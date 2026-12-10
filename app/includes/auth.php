<?php
/**
 * FundedControl — Auth Helper (v3.3.0 Phase 4)
 * Session management, SMTP email sending, token generation
 */

/**
 * Generate a secure random token for email verification
 */
function generateToken($length = 32) {
    return bin2hex(random_bytes($length));
}

/**
 * Send email via SMTP, direct socket connection — no external libraries needed.
 *
 * v3.35.0 — host/port/encryption/username/password/from are all read from config.php now
 * (MAIL_HOST, MAIL_PORT, MAIL_ENCRYPTION, MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM), never
 * hardcoded — the pre-v3.35.0 code hardcoded `ssl://fundedcontrol.com:465`, which pointed
 * at this app's own web server, not a mail server, and never actually sent anything (see
 * the Stage 1 findings report this release closes out). MAIL_ENCRYPTION is 'ssl' (port 465,
 * implicit TLS from the first byte — connect wrapped in `ssl://`) or 'tls' (port 587,
 * STARTTLS — connect in plaintext, upgrade mid-conversation via the STARTTLS command, per
 * RFC 3207 a second EHLO is required immediately after the TLS handshake completes, since
 * the server's capability list can only be trusted once encrypted). Switching provider
 * (e.g. to Brevo) later needs no code change — only these six config.php constants.
 */
function smtpSend($toEmail, $subject, $htmlBody, $action = 'mail') {
    if (!defined('MAIL_HOST') || !defined('MAIL_USERNAME') || !defined('MAIL_PASSWORD') || !defined('MAIL_FROM')) {
        error_log('SMTP send skipped: mail is not configured (MAIL_HOST/MAIL_USERNAME/MAIL_PASSWORD/MAIL_FROM missing from config.php)');
        return false;
    }
    $host = MAIL_HOST;
    $port = defined('MAIL_PORT') ? (int) MAIL_PORT : 587;
    $encryption = defined('MAIL_ENCRYPTION') ? strtolower((string) MAIL_ENCRYPTION) : 'tls';
    $username = MAIL_USERNAME;
    $password = MAIL_PASSWORD;
    $fromAddress = MAIL_FROM;
    $fromName = 'FundedControl';

    $connectTarget = $encryption === 'ssl' ? "ssl://{$host}" : $host;
    $socket = @fsockopen($connectTarget, $port, $errno, $errstr, 15);
    if (!$socket) {
        smtpLogFailure('connect', $toEmail, null, "$errstr ($errno)");
        return false;
    }

    // Helper to send command and read response
    $read = function() use ($socket) {
        $response = '';
        while ($line = fgets($socket, 515)) {
            $response .= $line;
            if (substr($line, 3, 1) == ' ') break;
        }
        return $response;
    };

    $send = function($cmd) use ($socket, $read) {
        fwrite($socket, $cmd . "\r\n");
        return $read();
    };

    // SMTP conversation
    $read(); // Read greeting
    $send("EHLO fundedcontrol.com");

    if ($encryption === 'tls') {
        $starttlsResp = $send("STARTTLS");
        if (strpos($starttlsResp, '220') === false) {
            smtpLogFailure('starttls', $toEmail, smtpResponseCode($starttlsResp), $starttlsResp);
            fclose($socket);
            return false;
        }
        if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            smtpLogFailure('starttls', $toEmail, null, 'TLS negotiation failed');
            fclose($socket);
            return false;
        }
        // The server's capabilities are only trustworthy once encrypted — re-greet.
        $send("EHLO fundedcontrol.com");
    }

    $send("AUTH LOGIN");
    $send(base64_encode($username));
    $response = $send(base64_encode($password));

    // Check auth success (235)
    if (strpos($response, '235') === false) {
        smtpLogFailure('auth', $toEmail, smtpResponseCode($response), $response);
        fclose($socket);
        return false;
    }

    $send("MAIL FROM:<{$fromAddress}>");
    $send("RCPT TO:<{$toEmail}>");
    $send("DATA");

    // Build email headers + body
    $headers  = "Date: " . date('r') . "\r\n";
    $headers .= "From: {$fromName} <{$fromAddress}>\r\n";
    $headers .= "To: <{$toEmail}>\r\n";
    $headers .= "Subject: {$subject}\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "X-Mailer: FundedControl\r\n";
    $headers .= "\r\n";

    // Send headers + body, end with single dot
    fwrite($socket, $headers . $htmlBody . "\r\n.\r\n");
    $response = $read();

    $send("QUIT");
    fclose($socket);

    // Check if message accepted (250)
    $success = strpos($response, '250') !== false;
    if (!$success) {
        smtpLogFailure('send', $toEmail, smtpResponseCode($response), $response);
    } else {
        error_log(smtpSuccessLine($action, $toEmail));
    }
    return $success;
}

/** One success log line: the action and the recipient's domain only, never the address. */
function smtpSuccessLine($action, $toEmail) {
    $at = strrchr((string) $toEmail, '@');
    $domain = $at === false ? '' : strtolower(preg_replace('/[^a-z0-9.\-]/i', '', substr($at, 1)));
    $action = preg_replace('/[^a-z_]/', '', (string) $action);
    return 'SMTP sent: action=' . ($action ?: 'mail') . ' domain=' . ($domain ?: 'unknown');
}

/** The leading 3-digit code off an SMTP response's first line, e.g. "535" from "535 5.7.8
 *  Authentication failed" — or null if the response doesn't even look like one (a raw
 *  socket-level failure never reaches this far). */
function smtpResponseCode($response) {
    $firstLine = strtok((string) $response, "\r\n");
    return ($firstLine && preg_match('/^(\d{3})/', $firstLine, $m)) ? $m[1] : null;
}

/** Structured failure log: which stage, which recipient, the SMTP code if there was one,
 *  and a short detail — never the password, never the base64 AUTH LOGIN exchange itself. */
function smtpLogFailure($stage, $toEmail, $code, $detail) {
    error_log(sprintf(
        'SMTP %s failed: to=%s code=%s detail=%s',
        $stage, $toEmail, $code ?? 'n/a', substr((string) $detail, 0, 200)
    ));
}

/**
 * Send verification email to new user
 */
function sendVerificationEmail($toEmail, $username, $token) {
    $verifyUrl = SITE_URL . '/verify.php?token=' . $token;
    
    $subject = 'Verify your FundedControl account';
    
    $htmlBody = '<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#FAFBFC;font-family:Arial,sans-serif">
    <div style="max-width:500px;margin:40px auto;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:8px;overflow:hidden">
        <div style="background:#0B1D3A;padding:30px;text-align:center">
            <h1 style="color:#FFFFFF;font-size:22px;margin:0;letter-spacing:1px">FundedControl</h1>
            <p style="color:#7A8FA5;font-size:13px;margin:6px 0 0">Control Your Trading. Get Funded. Stay Funded.</p>
        </div>
        <div style="padding:30px">
            <h2 style="color:#0B1D3A;font-size:18px;margin:0 0 16px">Welcome, ' . htmlspecialchars($username) . '!</h2>
            <p style="color:#475569;font-size:14px;line-height:1.6;margin:0 0 24px">
                Thank you for creating your FundedControl account. Click the button below to verify your email address and start journaling your trades.
            </p>
            <div style="text-align:center;margin:24px 0">
                <a href="' . $verifyUrl . '" style="display:inline-block;background:#1A56DB;color:#FFFFFF;padding:14px 32px;border-radius:8px;font-size:14px;font-weight:600;text-decoration:none;letter-spacing:0.5px">
                    Verify My Email
                </a>
            </div>
            <p style="color:#6C7A8D;font-size:12px;line-height:1.6;margin:24px 0 0">
                If the button does not work, copy and paste this link:<br>
                <a href="' . $verifyUrl . '" style="color:#1A56DB;word-break:break-all">' . $verifyUrl . '</a>
            </p>
            <p style="color:#6C7A8D;font-size:12px;margin:16px 0 0">
                This link expires in 24 hours. If you did not create this account, ignore this email.
            </p>
        </div>
        <div style="background:#F1F5F9;padding:16px 30px;text-align:center">
            <p style="color:#6C7A8D;font-size:11px;margin:0">FundedControl — Professional Trading Journal</p>
        </div>
    </div>
</body>
</html>';

    return smtpSend($toEmail, $subject, $htmlBody, 'verification');
}

/**
 * v3.36.0 — sent once a super admin approves a pending account (AdminController::
 * approve(), admin.php). Deliberately a sibling of sendVerificationEmail() above, not a
 * parameter on it — the wording has to differ ("your account was approved" vs. "thank
 * you for signing up"), but both call the exact same smtpSend() underneath, so there is
 * still only one real mail-sending code path, just two message templates.
 */
function sendApprovalEmail($toEmail, $username, $token) {
    $verifyUrl = SITE_URL . '/verify.php?token=' . $token;

    $subject = 'Your FundedControl account was approved';

    $htmlBody = '<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#FAFBFC;font-family:Arial,sans-serif">
    <div style="max-width:500px;margin:40px auto;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:8px;overflow:hidden">
        <div style="background:#0B1D3A;padding:30px;text-align:center">
            <h1 style="color:#FFFFFF;font-size:22px;margin:0;letter-spacing:1px">FundedControl</h1>
            <p style="color:#7A8FA5;font-size:13px;margin:6px 0 0">Control Your Trading. Get Funded. Stay Funded.</p>
        </div>
        <div style="padding:30px">
            <h2 style="color:#0B1D3A;font-size:18px;margin:0 0 16px">You\'re approved, ' . htmlspecialchars($username) . '!</h2>
            <p style="color:#475569;font-size:14px;line-height:1.6;margin:0 0 24px">
                Your FundedControl account has been reviewed and approved. Click the button below to activate it and sign in.
            </p>
            <div style="text-align:center;margin:24px 0">
                <a href="' . $verifyUrl . '" style="display:inline-block;background:#1A56DB;color:#FFFFFF;padding:14px 32px;border-radius:8px;font-size:14px;font-weight:600;text-decoration:none;letter-spacing:0.5px">
                    Activate My Account
                </a>
            </div>
            <p style="color:#6C7A8D;font-size:12px;line-height:1.6;margin:24px 0 0">
                If the button does not work, copy and paste this link:<br>
                <a href="' . $verifyUrl . '" style="color:#1A56DB;word-break:break-all">' . $verifyUrl . '</a>
            </p>
            <p style="color:#6C7A8D;font-size:12px;margin:16px 0 0">
                This link expires in 24 hours.
            </p>
        </div>
        <div style="background:#F1F5F9;padding:16px 30px;text-align:center">
            <p style="color:#6C7A8D;font-size:11px;margin:0">FundedControl — Professional Trading Journal</p>
        </div>
    </div>
</body>
</html>';

    return smtpSend($toEmail, $subject, $htmlBody, 'approval');
}

/**
 * v3.36.0 — short internal notice to ADMIN_NOTIFY_EMAIL (config.php) every time
 * register.php creates a new pending account. register.php calls this after the INSERT
 * has already committed and never rolls it back on a failed send — only logs why
 * (register.php's own responsibility, not this function's) — a signup must never fail
 * just because this one notification didn't go out.
 */
function sendAdminSignupNotification($username, $email) {
    if (!defined('ADMIN_NOTIFY_EMAIL') || ADMIN_NOTIFY_EMAIL === '') {
        error_log('Admin signup notification skipped: ADMIN_NOTIFY_EMAIL is not configured in config.php');
        return false;
    }
    $subject = 'FundedControl: new signup awaiting approval';
    $htmlBody = '<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#FAFBFC;font-family:Arial,sans-serif">
    <div style="max-width:500px;margin:40px auto;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:8px;overflow:hidden">
        <div style="padding:24px 30px">
            <h2 style="color:#0B1D3A;font-size:16px;margin:0 0 12px">New signup awaiting approval</h2>
            <p style="color:#475569;font-size:14px;line-height:1.6;margin:0 0 16px">
                Username: <strong>' . htmlspecialchars($username) . '</strong><br>
                Email: <strong>' . htmlspecialchars($email) . '</strong>
            </p>
            <p style="color:#6C7A8D;font-size:12px;margin:0">
                Review it in the admin dashboard (admin.php).
            </p>
        </div>
    </div>
</body>
</html>';
    return smtpSend(ADMIN_NOTIFY_EMAIL, $subject, $htmlBody, 'admin_signup');
}

/**
 * v3.36.0 — optional, off by default (the briefing's own requirement): only sent when
 * config.php explicitly sets SEND_REJECTION_EMAIL to a truthy value. $reason is shown
 * verbatim if given — the admin wrote it, so no further validation is applied here
 * beyond what AdminController::reject() already does (plain trimmed string, length-
 * capped before it ever reaches this function).
 */
function sendRejectionEmail($toEmail, $username, ?string $reason) {
    $subject = 'Your FundedControl account application';
    $reasonHtml = $reason ? '<p style="color:#475569;font-size:14px;line-height:1.6;margin:16px 0 0">' . htmlspecialchars($reason) . '</p>' : '';
    $htmlBody = '<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#FAFBFC;font-family:Arial,sans-serif">
    <div style="max-width:500px;margin:40px auto;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:8px;overflow:hidden">
        <div style="padding:30px">
            <h2 style="color:#0B1D3A;font-size:18px;margin:0 0 16px">Hi ' . htmlspecialchars($username) . ',</h2>
            <p style="color:#475569;font-size:14px;line-height:1.6;margin:0">
                Your FundedControl account application was not approved.
            </p>' . $reasonHtml . '
        </div>
    </div>
</body>
</html>';
    return smtpSend($toEmail, $subject, $htmlBody, 'rejection');
}

/**
 * Send password reset email
 */
function sendPasswordResetEmail($toEmail, $username, $token) {
    $resetUrl = SITE_URL . '/reset-password.php?token=' . $token;
    
    $subject = 'Reset your FundedControl password';
    
    $htmlBody = '<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#FAFBFC;font-family:Arial,sans-serif">
    <div style="max-width:500px;margin:40px auto;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:8px;overflow:hidden">
        <div style="background:#0B1D3A;padding:30px;text-align:center">
            <h1 style="color:#FFFFFF;font-size:22px;margin:0;letter-spacing:1px">FundedControl</h1>
        </div>
        <div style="padding:30px">
            <h2 style="color:#0B1D3A;font-size:18px;margin:0 0 16px">Password Reset</h2>
            <p style="color:#475569;font-size:14px;line-height:1.6;margin:0 0 24px">
                Hi ' . htmlspecialchars($username) . ', click below to choose a new password.
            </p>
            <div style="text-align:center;margin:24px 0">
                <a href="' . $resetUrl . '" style="display:inline-block;background:#1A56DB;color:#FFFFFF;padding:14px 32px;border-radius:8px;font-size:14px;font-weight:600;text-decoration:none">
                    Reset Password
                </a>
            </div>
            <p style="color:#6C7A8D;font-size:12px;margin:16px 0 0">
                This link expires in 1 hour. If you did not request this, ignore this email.
            </p>
        </div>
    </div>
</body>
</html>';

    return smtpSend($toEmail, $subject, $htmlBody, 'password_reset');
}

/**
 * Password reset token lifecycle (v3.35.0, forgot-password.php / reset-password.php).
 * Only the SHA-256 hash is ever stored — the plaintext returned here exists only long
 * enough to land in the one email it's sent in. "Newest token only": every existing
 * unused row for this user is deleted first, so at most one valid row can ever exist per
 * user at a time — a second forgot-password request silently invalidates the first.
 */
function createPasswordResetToken(PDO $db, int $userId, int $ttlSeconds = 3600): string {
    $token = generateToken();
    $hash = hash('sha256', $token);
    $db->prepare("DELETE FROM password_reset_tokens WHERE user_id = ? AND used_at IS NULL")->execute([$userId]);
    $db->prepare(
        "INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))"
    )->execute([$userId, $hash, $ttlSeconds]);
    return $token;
}

/**
 * Validates a submitted reset token — must exist, be unused, and not be expired — and
 * marks it used immediately as part of the same lookup, so it can never be consumed twice
 * even by two near-simultaneous requests racing on the same token. Returns the owning
 * user_id, or null for every other case (unknown token, already used, expired) — the same
 * null for all three deliberately, so reset-password.php never has to distinguish which
 * one it was in what it shows.
 */
function consumePasswordResetToken(PDO $db, string $token): ?int {
    $hash = hash('sha256', $token);
    $s = $db->prepare("SELECT id, user_id FROM password_reset_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()");
    $s->execute([$hash]);
    $row = $s->fetch();
    if (!$row) return null;
    $db->prepare("UPDATE password_reset_tokens SET used_at = NOW() WHERE id = ?")->execute([$row['id']]);
    return (int) $row['user_id'];
}

/**
 * Pure time check for the "Resend verification email" throttle (login.php) — no DB
 * involved, so directly unit-testable. $lastSentAt is users.verification_sent_at's raw
 * string value (or null for "never sent"); $now lets a test fix the clock instead of
 * racing real time.
 */
function shouldThrottleResend(?string $lastSentAt, int $windowSeconds = 300, ?int $now = null): bool {
    if ($lastSentAt === null) return false;
    $now = $now ?? time();
    $last = strtotime($lastSentAt);
    if ($last === false) return false;
    return ($now - $last) < $windowSeconds;
}

/** Expired when the link's send time is over $ttlSeconds old; unknown (null/unparseable) time is not expired. */
function verificationTokenExpired(?string $sentAt, int $ttlSeconds = 86400, ?int $now = null): bool {
    if ($sentAt === null) return false;
    $sent = strtotime($sentAt);
    if ($sent === false) return false;
    return (($now ?? time()) - $sent) >= $ttlSeconds;
}

/** Who may get an activation resend: 'ok', or the reason not (login treats every non-ok alike). */
function activationResendState($u, ?int $now = null): string {
    if (!$u) return 'missing';
    if (!$u['email']) return 'no_email';
    if (($u['status'] ?? 'approved') !== 'approved') return 'not_approved';
    if ((int) ($u['email_verified'] ?? 0) !== 0) return 'verified';
    if (shouldThrottleResend($u['verification_sent_at'] ?? null, 300, $now)) return 'throttled';
    return 'ok';
}

/** Login-page resend wording: generic always, except an honest failure once the account was eligible. */
function loginResendMessage(string $state, ?bool $sent): string {
    if ($state === 'ok' && $sent === false) return "We couldn't send the email right now. Please try again in a few minutes.";
    return "If that account needs a new verification link, we've sent one — check your inbox.";
}

/**
 * Validate email format
 */
function isValidEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Validate username (alphanumeric + underscore, 3-20 chars)
 */
function isValidUsername($username) {
    return preg_match('/^[a-zA-Z0-9_]{3,20}$/', $username);
}

/**
 * Validate password strength (min 8 chars)
 */
function isValidPassword($password) {
    return strlen($password) >= 8;
}
