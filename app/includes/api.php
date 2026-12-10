<?php
/**
 * FundedControl — API Entry Point v3.0.0
 * This file is now a thin wrapper. All logic lives in controllers.
 */
define('IS_API', true);
header('Content-Type: application/json');

require_once 'config.php';
require_once 'helpers.php';
requireLogin();
$__imp = impersonationState($_SESSION);
if ($__imp && $__imp['expired']) {
    impersonationEnd('expired');
    http_response_code(401);
    echo json_encode(['error' => 'Your 30-minute viewing session ended. Open the admin page again.', 'redirect' => 'admin.php']);
    exit;
}
// v3.36.0 — a suspended (or otherwise no-longer-approved) account's session is killed
// here, on every single API call, not just at next login — this is what makes a
// suspension take effect immediately rather than waiting for the session to expire.
if (!enforceActiveSession()) {
    http_response_code(403);
    echo json_encode(['error' => 'Your account is no longer active. Please contact support.']);
    exit;
}
if (($__block = impersonationApiBlock($__imp, $_GET['action'] ?? '')) !== null) {
    http_response_code(403);
    echo json_encode(['error' => $__block]);
    exit;
}
csrfCheck();

require_once 'router.php';
