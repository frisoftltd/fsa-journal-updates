<?php
/**
 * FundedControl — ends a "view as user" session (v3.39.0).
 * Reachable while the session user is the viewed (non-admin) user, so it cannot use requireAdmin();
 * it only works when the session carries impersonator_admin_id, set by AdminController::impersonate().
 */
require_once 'includes/config.php';
require_once 'includes/helpers.php';
requireLogin();
header('Content-Type: application/json');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    http_response_code(400);
    echo json_encode(['error' => 'JSON POST required']);
    exit;
}
if (impersonationEnd('stopped') === null) {
    http_response_code(403);
    echo json_encode(['error' => 'You are not viewing as another user.']);
    exit;
}
echo json_encode(['success' => true, 'redirect' => 'admin.php']);
