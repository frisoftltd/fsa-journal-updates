<?php
/**
 * FundedControl — Super Admin Controller (v3.36.0)
 * Handles: get_admin_users, admin_approve_user, admin_reject_user, admin_suspend_user,
 * admin_reactivate_user
 *
 * requireAdmin() (helpers.php) runs in the constructor — router.php always does
 * `new $controllerName()` before calling the routed method, so every action in this
 * class is gated before it can run anything, with no way for a future action to be
 * added here and forget the check (the same reasoning TradeController's own ownership
 * gate was built on, v3.34.0).
 *
 * Deliberately NOT built this release, per the briefing's own "I'll decide" on hard
 * delete: there is no delete action here at all. See CLAUDE.md for the cascade
 * write-up (trades/challenges/strategies/backtests/uploads a hard delete would touch)
 * and the proposed safe approach — this is a decision for Acrob, not a feature to ship
 * ahead of that decision.
 */
class AdminController {
    private $db;
    private $uid;

    const STATUSES = ['pending', 'approved', 'rejected', 'suspended'];

    public function __construct() {
        requireAdmin();
        $this->db = getDB();
        $this->uid = uid();
    }

    /**
     * Columns per the briefing: id, username, email, status, verified, created date,
     * last login, trade and challenge counts. Trade/challenge counts are one extra
     * query per row (N+1) — accepted for a small-group admin list, not worth a JOIN's
     * complexity at this scale.
     */
    public function getUsers() {
        $status = $_GET['status'] ?? 'all';
        $sql = "SELECT id, username, email, status, is_admin, email_verified, created_at, last_login_at FROM users";
        $params = [];
        if (in_array($status, self::STATUSES, true)) {
            $sql .= " WHERE status = ?";
            $params[] = $status;
        }
        $sql .= " ORDER BY created_at DESC";
        $s = $this->db->prepare($sql);
        $s->execute($params);
        $users = $s->fetchAll();

        $tc = $this->db->prepare("SELECT COUNT(*) FROM trades WHERE user_id = ?");
        $cc = $this->db->prepare("SELECT COUNT(*) FROM challenges WHERE user_id = ?");
        foreach ($users as &$u) {
            $u['id'] = (int) $u['id'];
            $u['is_admin'] = (int) $u['is_admin'];
            $u['email_verified'] = (int) $u['email_verified'];
            $tc->execute([$u['id']]);
            $u['trade_count'] = (int) $tc->fetchColumn();
            $cc->execute([$u['id']]);
            $u['challenge_count'] = (int) $cc->fetchColumn();
        }
        unset($u);

        $counts = $this->db->query("SELECT status, COUNT(*) AS n FROM users GROUP BY status")->fetchAll();
        $countsByStatus = array_fill_keys(self::STATUSES, 0);
        foreach ($counts as $row) {
            if (isset($countsByStatus[$row['status']])) $countsByStatus[$row['status']] = (int) $row['n'];
        }

        jsonResponse(['users' => $users, 'counts' => $countsByStatus]);
    }

    /**
     * Sets approved, mints a fresh verification token (the account's own signup-time
     * token, if there ever was one, is irrelevant — see register.php v3.36.0), and
     * sends the approval-framed email. Reuses smtpSend() (via sendApprovalEmail()) —
     * no second mail path. A failed send is logged and reported back in the response,
     * never silently swallowed, but doesn't undo the approval itself — the account is
     * approved either way; the admin can always trigger another send by rejecting then
     * re-approving if needed, since this always mints a fresh token.
     */
    public function approve() {
        $targetId = validId($this->bodyId());
        if (!$targetId) jsonError('Invalid user id.');
        $u = $this->db->prepare("SELECT id, username, email FROM users WHERE id = ?");
        $u->execute([$targetId]);
        $user = $u->fetch();
        if (!$user) jsonError('User not found.');

        $token = generateToken();
        $this->db->prepare("UPDATE users SET status = 'approved', verification_token = ?, verification_sent_at = NOW() WHERE id = ?")
            ->execute([$token, $targetId]);

        $sent = false;
        if ($user['email']) {
            $sent = sendApprovalEmail($user['email'], $user['username'], $token);
            if (!$sent) error_log("Approval email failed to send: user_id={$targetId}");
        }

        $this->logAudit('approve', $targetId, null);
        jsonResponse(['success' => true, 'email_sent' => $sent]);
    }

    /**
     * Sets rejected, with an optional free-text reason (stored only in admin_audit_log —
     * not a users column, since nothing else in the app ever needs to read it back).
     * Rejection email is optional and OFF by default (SEND_REJECTION_EMAIL, config.php).
     */
    public function reject() {
        $d = jsonInput();
        $targetId = validId($d['id'] ?? 0);
        if (!$targetId) jsonError('Invalid user id.');
        if (adminSelfActionBlocked($this->uid, $targetId, 'reject')) jsonError('You cannot reject your own account.');
        $reason = trim((string) ($d['reason'] ?? ''));
        $reason = $reason !== '' ? substr($reason, 0, 255) : null;

        $u = $this->db->prepare("SELECT id, username, email FROM users WHERE id = ?");
        $u->execute([$targetId]);
        $user = $u->fetch();
        if (!$user) jsonError('User not found.');

        $this->db->prepare("UPDATE users SET status = 'rejected' WHERE id = ?")->execute([$targetId]);
        $this->logAudit('reject', $targetId, $reason);

        $sent = null;
        if (defined('SEND_REJECTION_EMAIL') && SEND_REJECTION_EMAIL && $user['email']) {
            $sent = sendRejectionEmail($user['email'], $user['username'], $reason);
            if (!$sent) error_log("Rejection email failed to send: user_id={$targetId}");
        }

        jsonResponse(['success' => true, 'email_sent' => $sent]);
    }

    /** Takes effect on the account's very next request — helpers.php::enforceActiveSession()
     *  (called from api.php and index.php on every request) kills the session the moment
     *  status isn't 'approved' anymore, so this doesn't need to touch any session itself. */
    public function suspend() {
        $targetId = validId($this->bodyId());
        if (!$targetId) jsonError('Invalid user id.');
        if (adminSelfActionBlocked($this->uid, $targetId, 'suspend')) jsonError('You cannot suspend your own account.');
        $u = $this->db->prepare("SELECT id FROM users WHERE id = ?");
        $u->execute([$targetId]);
        if (!$u->fetch()) jsonError('User not found.');

        $this->db->prepare("UPDATE users SET status = 'suspended' WHERE id = ?")->execute([$targetId]);
        $this->logAudit('suspend', $targetId, null);
        jsonResponse(['success' => true]);
    }

    /** Restores 'approved' from suspended or rejected. Not blocked for self (unlike
     *  suspend/reject) — re-approving yourself isn't a privilege-escalation or
     *  self-harm concern, and an admin is approved by construction anyway. */
    public function reactivate() {
        $targetId = validId($this->bodyId());
        if (!$targetId) jsonError('Invalid user id.');
        $u = $this->db->prepare("SELECT id FROM users WHERE id = ?");
        $u->execute([$targetId]);
        if (!$u->fetch()) jsonError('User not found.');

        $this->db->prepare("UPDATE users SET status = 'approved' WHERE id = ?")->execute([$targetId]);
        $this->logAudit('reactivate', $targetId, null);
        jsonResponse(['success' => true]);
    }

    /** Re-sends the approval email to an approved, unverified user: fresh token, 5-minute throttle. */
    public function resendActivation() {
        $targetId = validId($this->bodyId());
        if (!$targetId) jsonError('Invalid user id.');
        $q = $this->db->prepare("SELECT id, username, email, status, email_verified, verification_sent_at FROM users WHERE id = ?");
        $q->execute([$targetId]);
        $user = $q->fetch();
        $state = activationResendState($user);
        $why = [
            'missing' => 'User not found.',
            'no_email' => 'This user has no email address on file.',
            'not_approved' => 'Only approved users can be sent an activation email.',
            'verified' => 'This user is already verified.',
            'throttled' => 'An activation email was sent less than 5 minutes ago. Try again shortly.',
        ];
        if ($state !== 'ok') jsonError($why[$state]);

        $token = generateToken();
        if (!sendApprovalEmail($user['email'], $user['username'], $token)) {
            error_log("Activation resend failed to send: user_id={$targetId}");
            jsonError('The activation email failed to send. Nothing was changed - check the server log.');
        }
        $this->db->prepare("UPDATE users SET verification_token = ?, verification_sent_at = NOW() WHERE id = ?")->execute([$token, $targetId]);
        $this->logAudit('resend_activation', $targetId, null);
        jsonResponse(['success' => true, 'email_sent' => true]);
    }

    private function bodyId() {
        $d = jsonInput();
        return $d['id'] ?? 0;
    }

    private function logAudit(string $action, int $targetId, ?string $detail): void {
        $this->db->prepare("INSERT INTO admin_audit_log (admin_user_id, target_user_id, action, detail) VALUES (?,?,?,?)")
            ->execute([$this->uid, $targetId, $action, $detail]);
    }
}
