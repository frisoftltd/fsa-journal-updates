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

    /** Stat cards, the 10 newest signups and the 10 latest audit rows for the landing view. */
    public function getOverview() {
        $counts = $this->statusCounts();
        $row = $this->db->query("SELECT
            SUM(created_at >= (NOW() - INTERVAL 7 DAY)) AS signups_7d,
            SUM(last_login_at >= (NOW() - INTERVAL 7 DAY)) AS active_7d
            FROM users")->fetch();
        $recent = $this->db->query("SELECT id, username, email, status, is_admin, email_verified, created_at FROM users ORDER BY created_at DESC, id DESC LIMIT 10")->fetchAll();
        foreach ($recent as &$u) { $u['id'] = (int) $u['id']; $u['is_admin'] = (int) $u['is_admin']; $u['email_verified'] = (int) $u['email_verified']; }
        unset($u);
        jsonResponse([
            'counts' => $counts,
            'total' => array_sum($counts),
            'signups_7d' => (int) ($row['signups_7d'] ?? 0),
            'active_7d' => (int) ($row['active_7d'] ?? 0),
            'recent_signups' => $recent,
            'recent_audit' => $this->auditRows(10),
        ]);
    }

    /** Full audit log view, newest first (default 200 rows, at most 500). */
    public function getAudit() {
        $limit = max(1, min(500, (int) ($_GET['limit'] ?? 200)));
        jsonResponse(['audit' => $this->auditRows($limit)]);
    }

    /**
     * Rejects many pending users at once. One transaction, one 'bulk_reject' audit row per
     * user actually rejected; no rejection email is sent. Anything else is skipped and reported.
     */
    public function bulkReject() {
        $d = jsonInput();
        $ids = array_values(array_unique(array_filter(array_map('validId', (array) ($d['ids'] ?? [])))));
        if (!$ids) jsonError('No users selected.');
        if (count($ids) > 100) jsonError('Select at most 100 users at a time.');
        $reason = trim((string) ($d['reason'] ?? ''));
        $detail = $reason !== '' ? substr('bulk: ' . $reason, 0, 255) : 'bulk';

        $sel = $this->db->prepare("SELECT id, status, is_admin FROM users WHERE id = ?");
        $upd = $this->db->prepare("UPDATE users SET status = 'rejected' WHERE id = ? AND status = 'pending'");
        $rejected = 0; $skipped = [];
        $this->db->beginTransaction();
        try {
            foreach ($ids as $id) {
                $sel->execute([$id]);
                $why = self::bulkRejectSkipReason($sel->fetch() ?: null, $this->uid);
                if ($why !== null) { $skipped[] = ['id' => $id, 'reason' => $why]; continue; }
                $upd->execute([$id]);
                $this->logAudit('bulk_reject', $id, $detail);
                $rejected++;
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Bulk reject failed: ' . $e->getMessage());
            jsonError('Bulk reject failed. Nothing was changed.');
        }
        jsonResponse(['success' => true, 'rejected' => $rejected, 'skipped' => $skipped]);
    }

    /** Why a bulk-reject candidate must be left alone, or null when it may be rejected. */
    public static function bulkRejectSkipReason(?array $row, int $actingUserId): ?string {
        if (!$row) return 'not found';
        if ((int) $row['id'] === $actingUserId) return 'your own account';
        if ((int) ($row['is_admin'] ?? 0) === 1) return 'admin account';
        if (($row['status'] ?? '') !== 'pending') return 'not pending';
        return null;
    }

    /** The signed-in admin's own details, for the admin Profile page (read-only). */
    public function getMe() {
        $q = $this->db->prepare("SELECT username, display_name, email, created_at, last_login_at FROM users WHERE id = ?");
        $q->execute([$this->uid]);
        jsonResponse(['me' => $q->fetch() ?: null]);
    }

    /** Switches the session to an approved, non-admin user. The api.php guard then makes it read-only for 30 minutes. */
    public function impersonate() {
        $targetId = validId($this->bodyId());
        if (!$targetId) jsonError('Invalid user id.');
        $q = $this->db->prepare("SELECT id, username, status, is_admin FROM users WHERE id = ?");
        $q->execute([$targetId]);
        $row = $q->fetch() ?: null;
        $why = self::impersonateBlockReason($row, $this->uid);
        if ($why !== null) jsonError($why);
        auditLogWrite($this->db, $this->uid, $targetId, 'impersonate_start', null);
        session_regenerate_id(true);
        $_SESSION['impersonator_admin_id'] = $this->uid;
        $_SESSION['impersonation_started_at'] = time();
        $_SESSION['user_id'] = $targetId;
        $_SESSION['username'] = $row['username'];
        jsonResponse(['success' => true, 'redirect' => 'index.php']);
    }

    public static function impersonateBlockReason(?array $row, int $actingUserId): ?string {
        if (!$row) return 'User not found.';
        if ((int) $row['id'] === $actingUserId) return 'You cannot view as yourself.';
        if ((int) ($row['is_admin'] ?? 0) === 1) return 'You cannot view as another admin.';
        if (($row['status'] ?? '') !== 'approved') return 'Only approved users can be viewed.';
        return null;
    }

    /** Deletes one pending or rejected user that owns no data at all. */
    public function deleteUser() {
        $id = validId($this->bodyId());
        if (!$id) jsonError('Invalid user id.');
        $r = $this->deleteOne($id);
        if (!$r['ok']) jsonError($r['reason']);
        jsonResponse(['success' => true]);
    }

    /** Safe bulk delete: ineligible users are skipped and reported with the reason. */
    public function bulkDelete() {
        $d = jsonInput();
        $ids = array_values(array_unique(array_filter(array_map('validId', (array) ($d['ids'] ?? [])))));
        if (!$ids) jsonError('No users selected.');
        if (count($ids) > 100) jsonError('Select at most 100 users at a time.');
        $deleted = 0; $skipped = [];
        foreach ($ids as $id) {
            $r = $this->deleteOne($id);
            if ($r['ok']) $deleted++; else $skipped[] = ['id' => $id, 'reason' => $r['reason']];
        }
        jsonResponse(['success' => true, 'deleted' => $deleted, 'skipped' => $skipped]);
    }

    public static function deleteSkipReason(?array $row, int $actingUserId): ?string {
        if (!$row) return 'not found';
        if ((int) $row['id'] === $actingUserId) return 'your own account';
        if ((int) ($row['is_admin'] ?? 0) === 1) return 'admin account';
        if (!in_array($row['status'] ?? '', ['pending', 'rejected'], true)) return 'only pending or rejected users can be deleted';
        return null;
    }

    /** $counts is table => rows for the tables that hold data for this user (zero rows omitted). */
    public static function deleteBlockedReason(array $counts): ?string {
        $counts = array_filter($counts, fn($n) => (int) $n > 0);
        if (!$counts) return null;
        $parts = [];
        foreach ($counts as $t => $n) $parts[] = "$t ($n)";
        return 'has data: ' . implode(', ', $parts);
    }

    /** What the delete_user audit row stores, since the user row will be gone: a username/email snapshot, never the password. */
    public static function deleteAuditParams(int $adminId, array $user): array {
        return [$adminId, (int) $user['id'], 'delete_user', 'status was ' . ($user['status'] ?? '?'), (string) $user['username'], $user['email'] ?? null];
    }

    private function deleteOne(int $id): array {
        if (!$this->auditCascadeRemoved()) return ['ok' => false, 'reason' => 'run the pending database migration first (the audit log would lose its history)'];
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare("SELECT id, username, email, status, is_admin FROM users WHERE id = ? FOR UPDATE");
            $q->execute([$id]);
            $row = $q->fetch() ?: null;
            $why = self::deleteSkipReason($row, $this->uid);
            if ($why === null) $why = self::deleteBlockedReason($this->userDataCounts($id));
            if ($why !== null) { $this->db->rollBack(); return ['ok' => false, 'reason' => $why]; }
            $this->db->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
            $this->db->prepare("INSERT INTO admin_audit_log (admin_user_id, target_user_id, action, detail, target_username, target_email) VALUES (?,?,?,?,?,?)")
                ->execute(self::deleteAuditParams($this->uid, $row));
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('Delete user failed: user_id=' . $id . ' ' . $e->getMessage());
            return ['ok' => false, 'reason' => 'delete failed, nothing was changed'];
        }
        $this->removeUploads($id);
        return ['ok' => true];
    }

    /** Every (table, column) that points at a user, found from the live schema: columns named user_id plus real foreign keys to users.id. */
    private function userDataColumns(): array {
        $rows = $this->db->query("SELECT c.TABLE_NAME AS t, c.COLUMN_NAME AS c FROM information_schema.COLUMNS c
                JOIN information_schema.TABLES x ON x.TABLE_SCHEMA = c.TABLE_SCHEMA AND x.TABLE_NAME = c.TABLE_NAME AND x.TABLE_TYPE = 'BASE TABLE'
                WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME = 'user_id'
            UNION
            SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'users' AND REFERENCED_COLUMN_NAME = 'id'")->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            if (in_array($r['t'], ['users', 'admin_audit_log'], true) || !preg_match('/^\w+$/', $r['t']) || !preg_match('/^\w+$/', $r['c'])) continue;
            $out[$r['t'] . '.' . $r['c']] = [$r['t'], $r['c']];
        }
        return array_values($out);
    }

    private function userDataCounts(int $id): array {
        $counts = [];
        foreach ($this->userDataColumns() as [$t, $c]) {
            $q = $this->db->prepare("SELECT COUNT(*) FROM `$t` WHERE `$c` = ?");
            $q->execute([$id]);
            $n = (int) $q->fetchColumn();
            if ($n > 0) $counts[$t] = ($counts[$t] ?? 0) + $n;
        }
        return $counts;
    }

    /** True once migration 2026_12_11_0001 ran: the cascade is gone and the snapshot columns exist. */
    private function auditCascadeRemoved(): bool {
        $fk = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_audit_log' AND CONSTRAINT_NAME = 'fk_aal_target'")->fetchColumn();
        return $fk === 0 && $this->auditHasSnapshot();
    }

    private function auditHasSnapshot(): bool {
        return (int) $this->db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_audit_log' AND COLUMN_NAME = 'target_username'")->fetchColumn() > 0;
    }

    /** Removes media/uploads/<id>/ (the id is cast to int, so no path can escape); symlinks are unlinked, never followed. */
    private function removeUploads(int $id): void {
        $dir = dirname(__DIR__, 2) . '/media/uploads/' . basename((string) $id);
        if (is_link($dir)) { @unlink($dir); return; }
        if (!is_dir($dir)) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) { ($f->isDir() && !$f->isLink()) ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
        @rmdir($dir);
    }

    private function statusCounts(): array {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->query("SELECT status, COUNT(*) AS n FROM users GROUP BY status")->fetchAll() as $r) {
            if (isset($counts[$r['status']])) $counts[$r['status']] = (int) $r['n'];
        }
        return $counts;
    }

    private function auditRows(int $limit): array {
        $limit = max(1, min(500, $limit));
        $snap = $this->auditHasSnapshot() ? 'a.target_username AS target_snapshot, a.target_email AS target_snapshot_email' : 'NULL AS target_snapshot, NULL AS target_snapshot_email';
        return $this->db->query("SELECT a.id, a.action, a.detail, a.created_at, au.username AS admin_username, tu.username AS target_username, {$snap}
            FROM admin_audit_log a
            LEFT JOIN users au ON au.id = a.admin_user_id
            LEFT JOIN users tu ON tu.id = a.target_user_id
            ORDER BY a.id DESC LIMIT {$limit}")->fetchAll();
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
