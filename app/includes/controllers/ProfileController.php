
<?php
/**
 * FundedControl — Profile Controller
 * Handles: get_user, update_profile, update_settings (backward compat)
 */
class ProfileController {
    private $db;
    private $uid;

    public function __construct() {
        $this->db = getDB();
        $this->uid = uid();
    }

    public function getUser() {
        $u = currentUser();
        $ch = getActiveChallenge();
        $isAdmin = (int) ($u['is_admin'] ?? 0) === 1;

        $response = [
            'id'                  => $u['id'],
            'username'            => $u['username'],
            'display_name'        => $u['display_name'],
            'avatar_color'        => $u['avatar_color'],
            'bio'                 => $u['bio'] ?? '',
            // v3.36.0 — the sidebar's own "Admin" link + pending-count badge read these
            // two; nothing else in the app does, so they're cheap to add here (loaded on
            // every page already, per the dd_pct comment just below) rather than a
            // separate round trip. pending_user_count is a real extra query, but only
            // ever run for an admin — a non-admin's get_user stays exactly as cheap as
            // before.
            'is_admin'            => $isAdmin ? 1 : 0,
            'account_balance'     => $ch['current_balance'] ?? $u['account_balance'] ?? 10000,
            'starting_balance'    => $ch['starting_balance'] ?? $u['starting_balance'] ?? 10000,
            'max_drawdown_pct'    => $ch['max_drawdown_pct'] ?? $u['max_drawdown_pct'] ?? 10,
            // v3.28.0 — same formula StatsController's own sidebar dd_pct already uses
            // (helpers.php::staticDrawdownPct(), one implementation). get_user is loaded
            // on every page via app.js's DOMContentLoaded, unlike get_stats which only
            // ever ran from the Dashboard page — this is what lets the sidebar DD badge
            // refresh everywhere instead of being stuck at index.php's own placeholder
            // until Dashboard happened to load first in the session.
            'dd_pct'              => round(staticDrawdownPct($ch ?: []), 2),
            'daily_loss_limit'    => $ch['daily_loss_limit'] ?? $u['daily_loss_limit'] ?? 500,
            'risk_per_trade_pct'  => $ch['risk_per_trade_pct'] ?? $u['risk_per_trade_pct'] ?? 0.5,
            'prop_firm'           => $ch['prop_firm'] ?? $u['prop_firm'] ?? '',
            'challenge_phase'     => $ch['challenge_phase'] ?? $u['challenge_phase'] ?? '',
            'profit_target_pct'   => $ch['profit_target_pct'] ?? 8,
            'active_challenge_id' => $ch['id'] ?? null,
            'active_challenge_name' => $ch['name'] ?? 'Default',
        ];

        if ($isAdmin) {
            $p = $this->db->query("SELECT COUNT(*) FROM users WHERE status = 'pending'");
            $response['pending_user_count'] = (int) $p->fetchColumn();
        }

        jsonResponse($response);
    }

    public function updateProfile() {
        $d = jsonInput();
        if (!$d) jsonError('Invalid request');

        if (!empty($d['new_password'])) {
            if (empty($d['current_password'])) jsonError('Current password required');
            $u = currentUser();
            if (!password_verify($d['current_password'], $u['password'])) jsonError('Current password is incorrect');
        }

        $this->db->prepare("UPDATE users SET display_name=?, avatar_color=?, bio=? WHERE id=?")
            ->execute([$d['display_name'] ?? null, $d['avatar_color'] ?? '#4f7cff', $d['bio'] ?? '', $this->uid]);

        if (!empty($d['new_password'])) {
            $this->db->prepare("UPDATE users SET password=? WHERE id=?")
                ->execute([password_hash($d['new_password'], PASSWORD_DEFAULT), $this->uid]);
        }
        jsonResponse(['success' => true]);
    }

    /**
     * Backward compatible — updates both profile and active challenge
     */
    public function updateSettings() {
        $d = jsonInput();
        if (!$d) jsonError('Invalid request');

        if (!empty($d['new_password'])) {
            if (empty($d['current_password'])) jsonError('Current password required');
            $u = currentUser();
            if (!password_verify($d['current_password'], $u['password'])) jsonError('Current password is incorrect');
        }

        $this->db->prepare("UPDATE users SET display_name=?, avatar_color=?, bio=? WHERE id=?")
            ->execute([$d['display_name'] ?? null, $d['avatar_color'] ?? '#4f7cff', $d['bio'] ?? '', $this->uid]);

        if (!empty($d['new_password'])) {
            $this->db->prepare("UPDATE users SET password=? WHERE id=?")
                ->execute([password_hash($d['new_password'], PASSWORD_DEFAULT), $this->uid]);
        }

        $ch = getActiveChallenge();
        if ($ch) {
            // account_balance is no longer accepted here — current_balance was dropped in
            // 2026_09_17_0004 and is now always derived from trades (see
            // helpers.php::enrichChallenge()). A value submitted for it is silently
            // ignored rather than written anywhere, the same way a legacy client
            // submitting a field this API no longer has would be.
            $this->db->prepare("UPDATE challenges SET prop_firm=?, challenge_phase=?, starting_balance=?, max_drawdown_pct=?, daily_loss_limit=?, risk_per_trade_pct=? WHERE id=? AND user_id=?")
                ->execute([
                    $d['prop_firm'] ?? $ch['prop_firm'],
                    $d['challenge_phase'] ?? $ch['challenge_phase'],
                    num($d['starting_balance'] ?? $ch['starting_balance']),
                    num($d['max_drawdown_pct'] ?? $ch['max_drawdown_pct']),
                    num($d['daily_loss_limit'] ?? $ch['daily_loss_limit']),
                    num($d['risk_per_trade_pct'] ?? $ch['risk_per_trade_pct']),
                    $ch['id'], $this->uid
                ]);
        }
        jsonResponse(['success' => true]);
    }
}
