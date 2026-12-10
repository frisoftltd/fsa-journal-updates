<?php
/**
 * FundedControl — Super Admin Dashboard (v3.36.0)
 * Standalone page (not part of the index.php SPA, same pattern as login.php/register.php)
 * — requireAdmin() (helpers.php) gates the page itself here, and gates every one of its
 * own API actions again independently (AdminController's constructor) — hiding the nav
 * link alone would never be enough on its own.
 */
require_once 'includes/config.php';
require_once 'includes/helpers.php';
requireLogin();
requireAdmin();
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>FundedControl — Admin</title>
<link rel="icon" type="image/x-icon" href="favicon.ico">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{background:#FAFBFC;color:#0B1D3A;font-family:'Outfit',sans-serif;padding:32px}
.wrap{max-width:1200px;margin:0 auto}
.topbar{display:flex;align-items:center;justify-content:space-between;margin-bottom:24px}
h1{font-size:22px;font-weight:600}
.topbar a{color:#1A56DB;text-decoration:none;font-size:13px;font-weight:500}
.topbar a:hover{text-decoration:underline}
.tabs{display:flex;gap:8px;margin-bottom:18px;flex-wrap:wrap}
.tabs button{
    background:#FFFFFF;border:1px solid #E2E8F0;border-radius:8px;padding:8px 14px;
    font-family:'Outfit',sans-serif;font-size:13px;font-weight:500;color:#6C7A8D;cursor:pointer;
}
.tabs button.active{background:#1A56DB;color:#FFFFFF;border-color:#1A56DB}
.tabs button .badge{
    display:inline-block;margin-left:6px;background:#F59E0B;color:#FFFFFF;border-radius:10px;
    padding:1px 7px;font-size:11px;font-weight:600;
}
.tabs button.active .badge{background:rgba(255,255,255,0.25)}
.card{background:#FFFFFF;border:1px solid #E2E8F0;border-radius:12px;overflow:hidden}
table{width:100%;border-collapse:collapse;font-size:13px}
th{text-align:left;padding:10px 12px;background:#F1F5F9;color:#6C7A8D;font-size:11px;text-transform:uppercase;letter-spacing:0.5px;white-space:nowrap}
td{padding:10px 12px;border-top:1px solid #F1F5F9;vertical-align:middle;white-space:nowrap}
tr:hover td{background:#FAFBFC}
.empty td{text-align:center;color:#6C7A8D;padding:30px;white-space:normal}
.status-pending{color:#F59E0B;font-weight:600}
.status-approved{color:#0FA958;font-weight:600}
.status-rejected{color:#DC3545;font-weight:600}
.status-suspended{color:#DC3545;font-weight:600}
.tag-admin,.tag-you{font-size:10px;border-radius:4px;padding:1px 5px;margin-left:4px;font-weight:600}
.tag-admin{background:#E3EEFF;color:#1A56DB}
.tag-you{background:#F1F5F9;color:#6C7A8D}
.actions button{
    background:#F1F5F9;border:1px solid #E2E8F0;border-radius:6px;padding:5px 10px;
    font-family:'Outfit',sans-serif;font-size:12px;font-weight:500;cursor:pointer;margin-right:4px;
}
.actions button:hover{background:#E2E8F0}
.actions button.approve{background:#0FA958;color:#FFFFFF;border-color:#0FA958}
.actions button.reject,.actions button.suspend{background:#DC3545;color:#FFFFFF;border-color:#DC3545}
.actions button.reactivate{background:#1A56DB;color:#FFFFFF;border-color:#1A56DB}
</style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <h1>Admin — User Approvals</h1>
    <a href="index.php">← Back to app</a>
  </div>

  <div class="tabs">
    <button data-status="pending">Pending <span class="badge" id="count-pending">0</span></button>
    <button data-status="approved">Approved <span class="badge" id="count-approved">0</span></button>
    <button data-status="rejected">Rejected <span class="badge" id="count-rejected">0</span></button>
    <button data-status="suspended">Suspended <span class="badge" id="count-suspended">0</span></button>
    <button data-status="all">All</button>
  </div>

  <div class="card">
    <table>
      <thead>
        <tr>
          <th>ID</th><th>Username</th><th>Email</th><th>Status</th><th>Verified</th>
          <th>Created</th><th>Last Login</th><th>Trades</th><th>Challenges</th><th>Actions</th>
        </tr>
      </thead>
      <tbody id="users-tbody"><tr class="empty"><td colspan="10">Loading…</td></tr></tbody>
    </table>
  </div>
</div>

<script>
const CURRENT_USER_ID = <?= (int) uid() ?>;
let currentStatus = 'pending';

async function adminApi(action, method = 'GET', data = null) {
    const opts = { method, headers: { 'Content-Type': 'application/json' } };
    if (data) opts.body = JSON.stringify(data);
    const res = await fetch('includes/api.php?action=' + action, opts);
    return res.json();
}

function escapeHtml(s) {
    const d = document.createElement('div');
    d.textContent = s ?? '';
    return d.innerHTML;
}

async function loadUsers(status) {
    currentStatus = status;
    document.querySelectorAll('.tabs button').forEach(b => b.classList.toggle('active', b.dataset.status === status));
    const r = await adminApi('get_admin_users&status=' + encodeURIComponent(status));
    if (r.error) { alert(r.error); return; }
    renderCounts(r.counts);
    renderTable(r.users);
}

function renderCounts(counts) {
    document.getElementById('count-pending').textContent = counts.pending ?? 0;
    document.getElementById('count-approved').textContent = counts.approved ?? 0;
    document.getElementById('count-rejected').textContent = counts.rejected ?? 0;
    document.getElementById('count-suspended').textContent = counts.suspended ?? 0;
}

// Actions offered per row are a function of status only (plus self-protection for
// reject/suspend) — mirrors AdminController's own server-side rules exactly, but this
// is UX convenience only, never the real gate: every button's own click handler still
// hits a server action that re-checks ownership/self-protection independently.
function renderTable(users) {
    const tbody = document.getElementById('users-tbody');
    if (!users.length) { tbody.innerHTML = '<tr class="empty"><td colspan="10">No users in this view.</td></tr>'; return; }
    tbody.innerHTML = users.map(u => {
        const isSelf = u.id === CURRENT_USER_ID;
        const actions = [];
        if (u.status === 'pending') {
            actions.push(`<button class="approve" onclick="approveUser(${u.id})">Approve</button>`);
            if (!isSelf) actions.push(`<button class="reject" onclick="rejectUser(${u.id})">Reject</button>`);
        }
        if (u.status === 'approved' && !isSelf) {
            actions.push(`<button class="suspend" onclick="suspendUser(${u.id})">Suspend</button>`);
            if (!u.email_verified && u.email) actions.push(`<button class="approve" onclick="resendActivation(${u.id})">Resend activation email</button>`);
        }
        if (u.status === 'rejected' || u.status === 'suspended') {
            actions.push(`<button class="reactivate" onclick="reactivateUser(${u.id})">Reactivate</button>`);
        }
        return `<tr>
            <td>${u.id}</td>
            <td>${escapeHtml(u.username)}${u.is_admin ? ' <span class="tag-admin">admin</span>' : ''}${isSelf ? ' <span class="tag-you">you</span>' : ''}</td>
            <td>${escapeHtml(u.email || '—')}</td>
            <td><span class="status-${u.status}">${escapeHtml(u.status)}</span></td>
            <td>${u.email_verified ? 'Yes' : 'No'}</td>
            <td>${escapeHtml(u.created_at || '—')}</td>
            <td>${escapeHtml(u.last_login_at || '—')}</td>
            <td>${u.trade_count}</td>
            <td>${u.challenge_count}</td>
            <td class="actions">${actions.join('')}</td>
        </tr>`;
    }).join('');
}

async function approveUser(id) {
    if (!confirm('Approve this user? They will receive an activation email.')) return;
    const r = await adminApi('admin_approve_user', 'POST', { id });
    if (r.error) { alert(r.error); return; }
    if (r.email_sent === false) alert('User approved, but the activation email failed to send — check the server log.');
    loadUsers(currentStatus);
}
async function resendActivation(id) {
    if (!confirm('Send a new activation email to this user?')) return;
    const r = await adminApi('admin_resend_activation', 'POST', { id });
    if (r.error) { alert(r.error); return; }
    alert('Activation email sent.');
    loadUsers(currentStatus);
}
async function rejectUser(id) {
    const reason = prompt('Optional reason (recorded in the audit log only):') || '';
    const r = await adminApi('admin_reject_user', 'POST', { id, reason });
    if (r.error) { alert(r.error); return; }
    loadUsers(currentStatus);
}
async function suspendUser(id) {
    if (!confirm('Suspend this user? Their session will be ended on their next request.')) return;
    const r = await adminApi('admin_suspend_user', 'POST', { id });
    if (r.error) { alert(r.error); return; }
    loadUsers(currentStatus);
}
async function reactivateUser(id) {
    const r = await adminApi('admin_reactivate_user', 'POST', { id });
    if (r.error) { alert(r.error); return; }
    loadUsers(currentStatus);
}

document.querySelectorAll('.tabs button').forEach(b => b.addEventListener('click', () => loadUsers(b.dataset.status)));
loadUsers('pending');
</script>
</body>
</html>
