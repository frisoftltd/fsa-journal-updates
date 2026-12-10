<?php
/**
 * FundedControl — activation resend / expiry / mail-log self-test (v3.36.1).
 * Pure helpers only (no DB, no network). Run: `php app/tests/activation_resend_guard.php`
 */
require_once __DIR__ . '/../includes/auth.php';

$pass = 0; $fail = 0;
function check(string $label, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    fwrite(STDERR, "FAIL: $label — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
}

$now = 1800000000;
$at = fn(int $ago) => date('Y-m-d H:i:s', $now - $ago);

// ── 24-hour expiry ──
check('expiry: sent 1h ago is valid', verificationTokenExpired($at(3600), 86400, $now), false);
check('expiry: sent 86399s ago is valid', verificationTokenExpired($at(86399), 86400, $now), false);
check('expiry: sent exactly 24h ago is expired', verificationTokenExpired($at(86400), 86400, $now), true);
check('expiry: sent 3 days ago is expired', verificationTokenExpired($at(259200), 86400, $now), true);
check('expiry: unknown send time is not enforced', verificationTokenExpired(null, 86400, $now), false);
check('expiry: unparseable send time is not enforced', verificationTokenExpired('not a date', 86400, $now), false);

// ── resend eligibility (shared by login page and admin action) ──
$base = ['email' => 'a@example.com', 'status' => 'approved', 'email_verified' => 0, 'verification_sent_at' => $at(900)];
check('resend: unknown account', activationResendState(false, $now), 'missing');
check('resend: no email on file', activationResendState(array_merge($base, ['email' => null]), $now), 'no_email');
check('resend: pending is not eligible', activationResendState(array_merge($base, ['status' => 'pending']), $now), 'not_approved');
check('resend: suspended is not eligible', activationResendState(array_merge($base, ['status' => 'suspended']), $now), 'not_approved');
check('resend: already verified', activationResendState(array_merge($base, ['email_verified' => 1]), $now), 'verified');
check('resend: sent 60s ago is throttled', activationResendState(array_merge($base, ['verification_sent_at' => $at(60)]), $now), 'throttled');
check('resend: sent 299s ago is throttled', activationResendState(array_merge($base, ['verification_sent_at' => $at(299)]), $now), 'throttled');
check('resend: sent 300s ago is eligible', activationResendState(array_merge($base, ['verification_sent_at' => $at(300)]), $now), 'ok');
check('resend: never sent is eligible', activationResendState(array_merge($base, ['verification_sent_at' => null]), $now), 'ok');

// ── login-page wording: honest only on a failed send for an eligible account ──
$generic = "If that account needs a new verification link, we've sent one — check your inbox.";
check('login msg: eligible and sent = generic', loginResendMessage('ok', true), $generic);
check('login msg: eligible but send failed = honest failure', str_contains(loginResendMessage('ok', false), "couldn't send"), true);
foreach (['missing', 'no_email', 'not_approved', 'verified', 'throttled'] as $st) {
    check("login msg: $st = generic", loginResendMessage($st, null), $generic);
}

// ── success log line: action + domain only ──
$line = smtpSuccessLine('approval', 'Jane.Doe+tag@Example.COM');
check('log: exact format', $line, 'SMTP sent: action=approval domain=example.com');
check('log: no local part', str_contains($line, 'jane') || str_contains($line, 'Jane'), false);
check('log: no @ sign', str_contains($line, '@'), false);
check('log: no domain falls back to unknown', smtpSuccessLine('verification', 'nodomain'), 'SMTP sent: action=verification domain=unknown');
check('log: hostile action is stripped', smtpSuccessLine("x\nSMTP failed", 'a@b.co'), 'SMTP sent: action=xfailed domain=b.co');

// ── wiring ──
$router = file_get_contents(__DIR__ . '/../includes/router.php');
check('router: admin_resend_activation is routed', str_contains($router, "'admin_resend_activation' => ['AdminController', 'resendActivation']"), true);
$ctl = file_get_contents(__DIR__ . '/../includes/controllers/AdminController.php');
check('controller: resendActivation exists', str_contains($ctl, 'public function resendActivation()'), true);
check('controller: audit entry written', str_contains($ctl, "logAudit('resend_activation'"), true);
check('audit action fits VARCHAR(30)', strlen('resend_activation') <= 30, true);

fwrite(STDOUT, "activation_resend_guard.php self-test: $pass passed, $fail failed\n");
exit($fail > 0 ? 1 : 0);
