<?php
/**
 * FundedControl — Super Admin Dashboard (v3.39.0)
 * Standalone page on the main app's own sidebar/topbar/cards (css/style.css + brand.css).
 * requireAdmin() gates the page and, again, every API action it calls (AdminController).
 */
require_once 'includes/config.php';
require_once 'includes/helpers.php';
requireLogin();
requireAdmin();
$u = currentUser();
$__assetVer = 'dev';
$__versionData = is_file(__DIR__ . '/version.json') ? json_decode((string) file_get_contents(__DIR__ . '/version.json'), true) : null;
if (is_array($__versionData) && !empty($__versionData['current_version'])) $__assetVer = $__versionData['current_version'];
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
$__name = $u['display_name'] ?? $u['username'];
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>FundedControl — Admin</title>
<link rel="icon" type="image/x-icon" href="favicon.ico">
<link rel="apple-touch-icon" sizes="180x180" href="favicon-180.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="css/style.css?v=<?= urlencode($__assetVer) ?>">
<link rel="stylesheet" href="css/brand.css?v=<?= urlencode($__assetVer) ?>">
<style>
.adm-view{display:none}.adm-view.active{display:block}
.adm-kpis{grid-template-columns:repeat(4,1fr)}
.adm-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.adm-toolbar{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px}
.adm-toolbar input[type=search]{flex:1;min-width:180px;max-width:320px}
.adm-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px}
.adm-tabs button.active{background:var(--blue);color:#fff;border-color:var(--blue)}
.adm-count{margin-left:6px;opacity:.75}
th.sortable{cursor:pointer;user-select:none}
th.sortable.sorted::after{content:' ▲'}th.sortable.sorted.desc::after{content:' ▼'}
.adm-list{list-style:none}
.adm-list li{display:flex;align-items:center;gap:10px;justify-content:space-between;padding:9px 0;border-bottom:1px solid var(--border);flex-wrap:wrap}
.adm-list li:last-child{border-bottom:none}
.adm-sub{font-size:11px;color:var(--text3)}
.adm-act{display:flex;gap:4px;flex-wrap:wrap}
.adm-badge-suspended{background:var(--bg3);color:var(--text3);border:1px solid var(--border)}
.adm-tag{font-size:10px;border-radius:4px;padding:1px 5px;margin-left:4px;font-weight:600;background:var(--bg3);color:var(--text3)}
.adm-bulk{display:none;align-items:center;gap:10px;padding:8px 12px;margin-bottom:12px;background:var(--bg3);border:1px solid var(--border);border-radius:var(--radius-sm);font-size:13px}
.adm-bulk.show{display:flex}
.adm-empty{text-align:center;color:var(--text3);padding:26px}
.adm-modal textarea{width:100%;min-height:70px}
.adm-nav-badge{display:none;margin-left:auto;background:var(--orange,#F59E0B);color:#fff;border-radius:10px;padding:1px 7px;font-size:11px;font-weight:600}
body.sidebar-collapsed .adm-nav-badge{display:none!important}
@media(max-width:900px){.adm-kpis{grid-template-columns:repeat(2,1fr)}.adm-grid{grid-template-columns:1fr}}
</style>
</head>
<body>
<script>if (localStorage.getItem('fc_sidebar_collapsed') === '1') document.body.classList.add('sidebar-collapsed');</script>
<div class="app">

<aside class="sidebar" id="adm-sidebar">
  <div class="sidebar-logo">
    <img src="media/fc-logo.png" alt="FC" style="height:32px;width:auto;border-radius:6px">
    <div>
      <h1>FundedControl</h1>
      <p>Get Funded. Stay Funded.</p>
    </div>
    <button class="sidebar-collapse-btn" id="sidebar-collapse-btn" onclick="toggleSidebarCollapse()" title="Collapse sidebar">‹</button>
  </div>
  <div class="sidebar-scroll">
  <nav class="nav">
    <div class="nav-section">Admin</div>
    <a href="#dashboard" data-view="dashboard"><span class="icon">📊</span><span class="nav-label">Dashboard</span></a>
    <a href="#users" data-view="users"><span class="icon">👥</span><span class="nav-label">Users</span><span class="adm-nav-badge" id="nav-pending-badge"></span></a>
    <a href="#updates" data-view="updates"><span class="icon">🔄</span><span class="nav-label">Updates</span></a>
    <a href="#audit" data-view="audit"><span class="icon">📜</span><span class="nav-label">Audit Log</span></a>
    <div class="nav-section">Account</div>
    <a href="#profile" data-view="profile"><span class="icon">👤</span><span class="nav-label">Profile</span></a>
    <a href="logout.php"><span class="icon">🚪</span><span class="nav-label">Logout</span></a>
  </nav>
  <div class="sidebar-bottom">
    <div class="sidebar-user" data-tooltip="<?= htmlspecialchars($__name) ?>">
      <div class="avatar" style="background:<?= htmlspecialchars($u['avatar_color'] ?? '#4f7cff') ?>"><?= htmlspecialchars(strtoupper(substr($__name, 0, 1))) ?></div>
      <div class="user-info">
        <div class="user-name"><?= htmlspecialchars($__name) ?></div>
        <div class="user-role">Super admin</div>
      </div>
    </div>
  </div>
  </div>
</aside>

<main class="main">
  <div class="topbar">
    <div style="display:flex;align-items:center;gap:12px">
      <button class="hamburger" id="hamburger-btn" aria-label="Menu">☰</button>
      <h2 id="adm-title">Dashboard</h2>
    </div>
    <div class="topbar-right">
      <button class="btn btn-ghost btn-sm" onclick="refreshAll()">↻ Refresh</button>
    </div>
  </div>

  <!-- DASHBOARD -->
  <div class="page adm-view" id="view-dashboard">
    <div class="kpi-grid adm-kpis">
      <div class="kpi"><div class="kpi-label">Total users</div><div class="kpi-val blue" id="k-total">—</div></div>
      <div class="kpi"><div class="kpi-label">Pending approval</div><div class="kpi-val orange" id="k-pending">—</div></div>
      <div class="kpi"><div class="kpi-label">Approved</div><div class="kpi-val green" id="k-approved">—</div></div>
      <div class="kpi"><div class="kpi-label">Rejected</div><div class="kpi-val red" id="k-rejected">—</div></div>
      <div class="kpi"><div class="kpi-label">Suspended</div><div class="kpi-val red" id="k-suspended">—</div></div>
      <div class="kpi"><div class="kpi-label">Signups, last 7 days</div><div class="kpi-val" id="k-signups">—</div></div>
      <div class="kpi"><div class="kpi-label">Active, last 7 days</div><div class="kpi-val" id="k-active">—</div></div>
    </div>
    <div class="adm-grid">
      <div class="card">
        <div class="card-title">Recent signups</div>
        <ul class="adm-list" id="recent-signups"><li class="adm-empty">Loading…</li></ul>
      </div>
      <div class="card">
        <div class="card-title">Recent activity <a href="#audit" style="font-size:10px">View all</a></div>
        <ul class="adm-list" id="recent-audit"><li class="adm-empty">Loading…</li></ul>
      </div>
    </div>
  </div>

  <!-- USERS -->
  <div class="page adm-view" id="view-users">
    <div class="adm-tabs" id="adm-tabs">
      <button class="btn btn-ghost btn-sm" data-status="pending">Pending<span class="adm-count" id="c-pending">0</span></button>
      <button class="btn btn-ghost btn-sm" data-status="approved">Approved<span class="adm-count" id="c-approved">0</span></button>
      <button class="btn btn-ghost btn-sm" data-status="rejected">Rejected<span class="adm-count" id="c-rejected">0</span></button>
      <button class="btn btn-ghost btn-sm" data-status="suspended">Suspended<span class="adm-count" id="c-suspended">0</span></button>
      <button class="btn btn-ghost btn-sm" data-status="all">All<span class="adm-count" id="c-all">0</span></button>
    </div>
    <div class="adm-toolbar">
      <input type="search" id="adm-search" placeholder="Search username or email" autocomplete="off">
    </div>
    <div class="adm-bulk" id="adm-bulk">
      <span id="adm-bulk-n">0 selected</span>
      <button class="btn btn-danger btn-sm" id="adm-bulk-btn">Reject all selected</button>
      <button class="btn btn-danger btn-sm" id="adm-bulk-del" style="display:none">Delete selected</button>
      <button class="btn btn-ghost btn-sm" id="adm-bulk-clear">Clear</button>
    </div>
    <div class="card" style="padding:0">
      <div class="table-wrap">
        <table>
          <thead><tr>
            <th><input type="checkbox" id="adm-sel-all" title="Select all pending in view"></th>
            <th class="sortable" data-sort="id">ID</th>
            <th class="sortable" data-sort="username">Username</th>
            <th class="sortable" data-sort="email">Email</th>
            <th class="sortable" data-sort="status">Status</th>
            <th class="sortable" data-sort="email_verified">Verified</th>
            <th class="sortable" data-sort="created_at">Created</th>
            <th class="sortable" data-sort="last_login_at">Last login</th>
            <th class="sortable" data-sort="trade_count">Trades</th>
            <th class="sortable" data-sort="challenge_count">Challenges</th>
            <th>Actions</th>
          </tr></thead>
          <tbody id="users-tbody"><tr><td colspan="11" class="adm-empty">Loading…</td></tr></tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- UPDATES -->
  <div class="page adm-view" id="view-updates">
    <div class="adm-grid">
      <div class="card">
        <div class="card-title">Version</div>
        <div id="up-versions" class="adm-sub">Checking…</div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
          <button class="btn btn-primary" id="up-apply" style="display:none">Update now</button>
          <button class="btn btn-ghost" id="up-force" title="Re-download and re-check every file of the current version">Re-apply current version</button>
          <button class="btn btn-ghost" id="up-check">Check again</button>
        </div>
        <div class="card-title" style="margin-top:18px">What's new</div>
        <ul class="adm-list" id="up-changelog"></ul>
        <div class="adm-sub" id="up-notes" style="margin-top:8px"></div>
      </div>
      <div class="card">
        <div class="card-title">Database migrations</div>
        <div id="up-mig" class="adm-sub">Checking…</div>
        <button class="btn btn-primary" id="up-mig-run" style="display:none;margin-top:12px">Run migrations</button>
      </div>
    </div>
    <div class="card" style="margin-top:14px">
      <div class="card-title">Latest run <span id="up-run-meta" class="adm-sub"></span></div>
      <div id="up-run-msg" style="margin-bottom:8px"></div>
      <div class="table-wrap"><table>
        <thead><tr><th>File</th><th>Result</th><th>Detail</th></tr></thead>
        <tbody id="up-files"><tr><td colspan="3" class="adm-empty">No update has been run yet.</td></tr></tbody>
      </table></div>
    </div>
    <div class="adm-grid" style="margin-top:14px">
      <div class="card"><div class="card-title">History</div><ul class="adm-list" id="up-history"></ul></div>
      <div class="card"><div class="card-title">Backups</div><ul class="adm-list" id="up-backups"></ul></div>
    </div>
  </div>

  <!-- PROFILE -->
  <div class="page adm-view" id="view-profile">
    <div class="card" style="max-width:520px">
      <div class="card-title">Your admin account</div>
      <div id="profile-body" class="adm-sub">Loading…</div>
    </div>
  </div>

  <!-- AUDIT -->
  <div class="page adm-view" id="view-audit">
    <div class="card" style="padding:0">
      <div class="table-wrap">
        <table>
          <thead><tr><th>When</th><th>Admin</th><th>Action</th><th>User</th><th>Detail</th></tr></thead>
          <tbody id="audit-tbody"><tr><td colspan="5" class="adm-empty">Loading…</td></tr></tbody>
        </table>
      </div>
    </div>
  </div>
</main>
</div>

<div class="modal-overlay" id="cf-overlay">
  <div class="modal adm-modal" style="width:440px">
    <h3 id="cf-title">Confirm</h3>
    <p id="cf-msg" style="margin-bottom:12px;color:var(--text2)"></p>
    <div id="cf-reason-wrap" style="display:none"><textarea id="cf-reason" placeholder="Optional reason (kept in the audit log only)" maxlength="240"></textarea></div>
    <div class="form-actions">
      <button class="btn btn-ghost" id="cf-cancel">Cancel</button>
      <button class="btn btn-danger" id="cf-ok">Confirm</button>
    </div>
  </div>
</div>

<script>
const CURRENT_USER_ID = <?= (int) uid() ?>;
const VIEW_TITLES = { dashboard: 'Dashboard', users: 'Users', updates: 'Updates', audit: 'Audit Log', profile: 'Profile' };
let allUsers = [], counts = {}, statusFilter = 'pending', sortKey = 'created_at', sortDir = 'desc', selected = new Set();

async function adminApi(action, method = 'GET', data = null) {
    const opts = { method, headers: { 'Content-Type': 'application/json' } };
    if (data) opts.body = JSON.stringify(data);
    const res = await fetch('includes/api.php?action=' + action, opts);
    return res.json();
}
function escapeHtml(s) { const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML; }
function fmt(t) { return t ? escapeHtml(String(t).slice(0, 16)) : '—'; }

function toggleSidebarCollapse() {
    const c = document.body.classList.toggle('sidebar-collapsed');
    localStorage.setItem('fc_sidebar_collapsed', c ? '1' : '0');
    const b = document.getElementById('sidebar-collapse-btn');
    if (b) b.title = c ? 'Expand sidebar' : 'Collapse sidebar';
}

// ── Confirm dialog (Reject / Suspend / Approve / Resend / Bulk) ──
function adminConfirm({ title, message, okLabel = 'Confirm', danger = true, reason = false }) {
    return new Promise(resolve => {
        const ov = document.getElementById('cf-overlay'), ok = document.getElementById('cf-ok'), no = document.getElementById('cf-cancel');
        document.getElementById('cf-title').textContent = title;
        document.getElementById('cf-msg').textContent = message;
        document.getElementById('cf-reason-wrap').style.display = reason ? '' : 'none';
        document.getElementById('cf-reason').value = '';
        ok.textContent = okLabel;
        ok.className = 'btn ' + (danger ? 'btn-danger' : 'btn-primary');
        ov.classList.add('open');
        const done = v => { ov.classList.remove('open'); ok.onclick = no.onclick = ov.onclick = null; resolve(v); };
        ok.onclick = () => done({ reason: document.getElementById('cf-reason').value.trim() });
        no.onclick = () => done(null);
        ov.onclick = e => { if (e.target === ov) done(null); };
    });
}

// ── Views ──
function showView(v) {
    if (!VIEW_TITLES[v]) v = 'dashboard';
    document.querySelectorAll('.adm-view').forEach(e => e.classList.toggle('active', e.id === 'view-' + v));
    document.querySelectorAll('.nav a[data-view]').forEach(a => a.classList.toggle('active', a.dataset.view === v));
    document.getElementById('adm-title').textContent = VIEW_TITLES[v];
    document.getElementById('adm-sidebar').classList.remove('open');
    if (v === 'dashboard') loadOverview();
    if (v === 'users') loadUsers();
    if (v === 'audit') loadAudit();
    if (v === 'updates') loadUpdates();
    if (v === 'profile') loadProfile();
}
function currentView() { return (location.hash.replace('#', '').split(':')[0]) || 'dashboard'; }
function refreshAll() { showView(currentView()); }
window.addEventListener('hashchange', () => showView(currentView()));

function setPendingBadge(n) {
    const b = document.getElementById('nav-pending-badge');
    b.textContent = n; b.style.display = n > 0 ? 'inline-block' : 'none';
}

// ── Dashboard ──
function actionButtons(u) {
    const self = u.id === CURRENT_USER_ID, a = [];
    if (u.status === 'pending') {
        a.push(`<button class="btn btn-success btn-sm" onclick="doApprove(${u.id})">Approve</button>`);
        if (!self) a.push(`<button class="btn btn-danger btn-sm" onclick="doReject(${u.id})">Reject</button>`);
    }
    if (u.status === 'approved' && !self) {
        a.push(`<button class="btn btn-danger btn-sm" onclick="doSuspend(${u.id})">Suspend</button>`);
        if (!u.email_verified && u.email) a.push(`<button class="btn btn-primary btn-sm" onclick="doResend(${u.id})">Resend activation email</button>`);
    }
    if (u.status === 'approved' && !self && !u.is_admin) a.push(`<button class="btn btn-ghost btn-sm" onclick="doViewAs(${u.id})">View as</button>`);
    if (u.status === 'rejected' || u.status === 'suspended') a.push(`<button class="btn btn-primary btn-sm" onclick="doReactivate(${u.id})">Reactivate</button>`);
    if ((u.status === 'pending' || u.status === 'rejected') && !self && !u.is_admin) a.push(`<button class="btn btn-ghost btn-sm" onclick="doDelete(${u.id})">Delete</button>`);
    return a.join('');
}
function statusBadge(s) {
    const cls = { approved: 'badge-win', pending: 'badge-be', rejected: 'badge-loss', suspended: 'adm-badge-suspended' }[s] || 'badge-be';
    return `<span class="badge ${cls}">${escapeHtml(s)}</span>`;
}
async function loadOverview() {
    const r = await adminApi('get_admin_overview');
    if (r.error) { alert(r.error); return; }
    const c = r.counts;
    const set = (id, v) => document.getElementById(id).textContent = v;
    set('k-total', r.total); set('k-pending', c.pending); set('k-approved', c.approved); set('k-rejected', c.rejected);
    set('k-suspended', c.suspended); set('k-signups', r.signups_7d); set('k-active', r.active_7d);
    setPendingBadge(c.pending);
    document.getElementById('recent-signups').innerHTML = r.recent_signups.length ? r.recent_signups.map(u =>
        `<li><div><strong>${escapeHtml(u.username)}</strong> ${statusBadge(u.status)}<div class="adm-sub">${escapeHtml(u.email || '—')} · ${fmt(u.created_at)}</div></div><div class="adm-act">${u.status === 'pending' ? actionButtons(u) : ''}</div></li>`
    ).join('') : '<li class="adm-empty">No users yet.</li>';
    document.getElementById('recent-audit').innerHTML = auditList(r.recent_audit);
}
function auditTarget(a) {
    if (a.target_username) return escapeHtml(a.target_username);
    if (a.target_snapshot) return escapeHtml(a.target_snapshot) + ' <span class="adm-tag">deleted</span>' + (a.target_snapshot_email ? ' <span class="adm-sub">' + escapeHtml(a.target_snapshot_email) + '</span>' : '');
    return '?';
}
async function loadProfile() {
    const r = await adminApi('get_admin_me');
    const m = r.me;
    document.getElementById('profile-body').innerHTML = m ? `<p><strong>${escapeHtml(m.display_name || m.username)}</strong> <span class="adm-tag">super admin</span></p>
        <p>Username: ${escapeHtml(m.username)}</p><p>Email: ${escapeHtml(m.email || '—')}</p>
        <p>Member since: ${fmt(m.created_at)}</p><p>Last sign-in: ${fmt(m.last_login_at)}</p>` : 'Not available.';
}
function auditList(rows) {
    return rows.length ? rows.map(a =>
        `<li><div><strong>${escapeHtml(a.action.replace(/_/g, ' '))}</strong> → ${auditTarget(a)}<div class="adm-sub">by ${escapeHtml(a.admin_username || '?')} · ${fmt(a.created_at)}${a.detail ? ' · ' + escapeHtml(a.detail) : ''}</div></div></li>`
    ).join('') : '<li class="adm-empty">No admin actions yet.</li>';
}

// ── Users ──
async function loadUsers() {
    const r = await adminApi('get_admin_users&status=all');
    if (r.error) { alert(r.error); return; }
    allUsers = r.users; counts = r.counts;
    ['pending', 'approved', 'rejected', 'suspended'].forEach(s => document.getElementById('c-' + s).textContent = counts[s] ?? 0);
    document.getElementById('c-all').textContent = allUsers.length;
    setPendingBadge(counts.pending ?? 0);
    const live = new Set(allUsers.filter(u => u.status === 'pending' || u.status === 'rejected').map(u => u.id));
    selected = new Set([...selected].filter(id => live.has(id)));
    renderUsers();
}
function visibleUsers() {
    const q = document.getElementById('adm-search').value.trim().toLowerCase();
    let rows = allUsers.filter(u => (statusFilter === 'all' || u.status === statusFilter) &&
        (!q || (u.username || '').toLowerCase().includes(q) || (u.email || '').toLowerCase().includes(q)));
    const dir = sortDir === 'asc' ? 1 : -1;
    rows.sort((a, b) => {
        let x = a[sortKey], y = b[sortKey];
        if (x == null && y == null) return 0;
        if (x == null) return 1;
        if (y == null) return -1;
        if (typeof x === 'string') { x = x.toLowerCase(); y = String(y).toLowerCase(); }
        return (x < y ? -1 : x > y ? 1 : 0) * dir;
    });
    return rows;
}
function selectable(u) { return (u.status === 'pending' || u.status === 'rejected') && !u.is_admin && u.id !== CURRENT_USER_ID && (statusFilter === 'rejected' ? u.status === 'rejected' : u.status === 'pending'); }
function renderUsers() {
    document.querySelectorAll('#adm-tabs button').forEach(b => b.classList.toggle('active', b.dataset.status === statusFilter));
    document.querySelectorAll('th.sortable').forEach(th => {
        th.classList.toggle('sorted', th.dataset.sort === sortKey);
        th.classList.toggle('desc', th.dataset.sort === sortKey && sortDir === 'desc');
    });
    const rows = visibleUsers();
    document.getElementById('users-tbody').innerHTML = rows.length ? rows.map(u => `<tr>
        <td>${selectable(u) ? `<input type="checkbox" class="adm-sel" data-id="${u.id}" ${selected.has(u.id) ? 'checked' : ''}>` : ''}</td>
        <td>${u.id}</td>
        <td>${escapeHtml(u.username)}${u.is_admin ? ' <span class="adm-tag">admin</span>' : ''}${u.id === CURRENT_USER_ID ? ' <span class="adm-tag">you</span>' : ''}</td>
        <td>${escapeHtml(u.email || '—')}</td>
        <td>${statusBadge(u.status)}</td>
        <td>${u.email_verified ? 'Yes' : 'No'}</td>
        <td>${fmt(u.created_at)}</td><td>${fmt(u.last_login_at)}</td>
        <td>${u.trade_count}</td><td>${u.challenge_count}</td>
        <td><div class="adm-act">${actionButtons(u)}</div></td></tr>`).join('')
        : '<tr><td colspan="11" class="adm-empty">No users match.</td></tr>';
    const pick = rows.filter(selectable);
    document.getElementById('adm-sel-all').checked = pick.length > 0 && pick.every(u => selected.has(u.id));
    document.getElementById('adm-bulk').classList.toggle('show', selected.size > 0);
    document.getElementById('adm-bulk-n').textContent = selected.size + ' selected';
    document.getElementById('adm-bulk-btn').style.display = statusFilter === 'rejected' ? 'none' : '';
    document.getElementById('adm-bulk-del').style.display = statusFilter === 'rejected' ? '' : 'none';
}

// ── Actions ──
async function run(action, id, okMsg) {
    const r = await adminApi(action, 'POST', { id });
    if (r.error) { alert(r.error); return false; }
    if (r.email_sent === false) alert('Done, but the email failed to send. Check the server log.');
    else if (okMsg) alert(okMsg);
    refreshAll();
    return true;
}
async function doApprove(id) {
    if (await adminConfirm({ title: 'Approve user', message: 'They will receive an activation email.', okLabel: 'Approve', danger: false })) run('admin_approve_user', id);
}
async function doReject(id) {
    const c = await adminConfirm({ title: 'Reject user', message: 'This user will not be able to sign in.', okLabel: 'Reject', reason: true });
    if (!c) return;
    const r = await adminApi('admin_reject_user', 'POST', { id, reason: c.reason });
    if (r.error) { alert(r.error); return; }
    refreshAll();
}
async function doSuspend(id) {
    if (await adminConfirm({ title: 'Suspend user', message: 'Their session ends immediately and they cannot sign in until reactivated.', okLabel: 'Suspend' })) run('admin_suspend_user', id);
}
async function doReactivate(id) { run('admin_reactivate_user', id); }
async function doResend(id) {
    if (await adminConfirm({ title: 'Resend activation email', message: 'Send a new activation email to this user?', okLabel: 'Send', danger: false })) run('admin_resend_activation', id, 'Activation email sent.');
}
async function doDelete(id) {
    if (await adminConfirm({ title: 'Delete user', message: 'Permanently delete this user. This only works if they own no data at all, and cannot be undone.', okLabel: 'Delete' })) run('admin_delete_user', id, 'User deleted.');
}
async function doBulkDelete() {
    const ids = [...selected];
    const c = await adminConfirm({ title: 'Delete ' + ids.length + ' users', message: 'Users that own any data, are admins, or are not pending/rejected are skipped and listed. Deleted users cannot be restored.', okLabel: 'Delete ' + ids.length });
    if (!c) return;
    const r = await adminApi('admin_bulk_delete', 'POST', { ids });
    if (r.error) { alert(r.error); return; }
    selected.clear();
    alert('Deleted ' + r.deleted + (r.skipped.length ? '. Skipped ' + r.skipped.length + ': ' + r.skipped.map(s => '#' + s.id + ' (' + s.reason + ')').join('; ') : '.'));
    refreshAll();
}
async function doViewAs(id) {
    const c = await adminConfirm({ title: 'View as this user', message: 'You will see the app as this user, read-only, for up to 30 minutes. The start and end are recorded in the audit log.', okLabel: 'View as', danger: false });
    if (!c) return;
    const r = await adminApi('admin_impersonate_start', 'POST', { id });
    if (r.error) { alert(r.error); return; }
    location.href = r.redirect;
}
async function doBulkReject() {
    const ids = [...selected];
    const c = await adminConfirm({ title: 'Reject ' + ids.length + ' users', message: 'Each selected pending user will be rejected and logged. No email is sent.', okLabel: 'Reject ' + ids.length, reason: true });
    if (!c) return;
    const r = await adminApi('admin_bulk_reject', 'POST', { ids, reason: c.reason });
    if (r.error) { alert(r.error); return; }
    selected.clear();
    alert('Rejected ' + r.rejected + (r.skipped.length ? '. Skipped ' + r.skipped.length + ': ' + r.skipped.map(s => '#' + s.id + ' (' + s.reason + ')').join(', ') : '.'));
    refreshAll();
}

// ── Updates ──
async function updaterApi(action, body) {
    const opts = body === undefined ? {} : { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) };
    const res = await fetch('updater.php?action=' + action, opts);
    return res.json();
}
let upStatus = null;
function runBadge(s) {
    const cls = { written: 'badge-win', success: 'badge-win', skipped: 'badge-be', failed: 'badge-loss', mismatch: 'badge-loss' }[s] || 'badge-be';
    return `<span class="badge ${cls}">${escapeHtml(s)}</span>`;
}
function showRun(run) {
    if (!run) return;
    document.getElementById('up-run-meta').textContent = `${run.kind} · ${run.time} · ${run.admin || ''}${run.backup ? ' · ' + run.backup : ''}${run.opcache_reset ? ' · opcache cleared' : ''}`;
    document.getElementById('up-run-msg').innerHTML = (run.status === 'success' ? '<span class="badge badge-win">success</span> ' : '<span class="badge badge-loss">failed</span> ')
        + escapeHtml(run.error || (run.kind === 'update' ? `Updated to v${run.to}.` : 'Rollback complete.'));
    document.getElementById('up-files').innerHTML = (run.files || []).length ? run.files.map(f =>
        `<tr><td>${escapeHtml(f.path)}</td><td>${runBadge(f.status)}</td><td>${escapeHtml(f.detail || '')}</td></tr>`).join('')
        : '<tr><td colspan="3" class="adm-empty">No files were processed.</td></tr>';
}
async function loadUpdates() {
    const r = await updaterApi('check');
    if (r.error) { alert(r.error); return; }
    upStatus = r;
    document.getElementById('up-versions').innerHTML = `Installed <strong>v${escapeHtml(r.local_version)}</strong>${r.local_date ? ' (' + escapeHtml(r.local_date) + ')' : ''}<br>Latest on GitHub <strong>${r.remote_version ? 'v' + escapeHtml(r.remote_version) : 'unknown'}</strong>${r.release_date ? ' (' + escapeHtml(r.release_date) + ')' : ''}`
        + (r.remote_error ? `<br><span style="color:var(--red)">${escapeHtml(r.remote_error)}</span>` : (r.has_update ? '<br><span style="color:var(--green)">An update is available.</span>' : '<br>You are up to date.'));
    document.getElementById('up-apply').style.display = r.has_update ? '' : 'none';
    document.getElementById('up-apply').textContent = r.has_update ? 'Update to v' + r.remote_version : '';
    document.getElementById('up-changelog').innerHTML = (r.changelog || []).map(c => `<li>${escapeHtml(c)}</li>`).join('') || '<li class="adm-sub">No changelog.</li>';
    document.getElementById('up-notes').textContent = r.release_notes || '';
    const m = r.migrations, box = document.getElementById('up-mig'), btn = document.getElementById('up-mig-run');
    if (!m) { box.textContent = r.migrations_error || 'Unavailable.'; btn.style.display = 'none'; }
    else {
        const pend = Object.keys(m.pending || {});
        let h = `${m.settled_count} applied.`;
        if (m.mismatches.length) h += `<br><span style="color:var(--red)">Blocked: these applied files changed on disk: ${m.mismatches.map(escapeHtml).join(', ')}</span>`;
        h += pend.length ? `<br>${pend.length} pending:<ul class="adm-list">${pend.map(f => `<li>${escapeHtml(f)}${m.pending[f].error ? `<div class="adm-sub" style="color:var(--red)">Failed before: ${escapeHtml(m.pending[f].error)}</div>` : ''}</li>`).join('')}</ul>` : '<br>Nothing pending.';
        if (r.inline_migrations_ignored) h += `<br><span class="adm-sub">The manifest has ${r.inline_migrations_ignored} inline db_migrations; they are ignored.</span>`;
        box.innerHTML = h;
        btn.style.display = pend.length && !m.mismatches.length ? '' : 'none';
    }
    document.getElementById('up-history').innerHTML = (r.log || []).map((l, i) =>
        `<li><div>${runBadge(l.status)} <strong>${escapeHtml(l.kind)}</strong> ${l.kind === 'update' ? 'v' + escapeHtml(l.from || '?') + ' → v' + escapeHtml(l.to || '?') : ''}<div class="adm-sub">${escapeHtml(l.time)} · ${escapeHtml(l.admin || '')}</div></div><button class="btn btn-ghost btn-sm" onclick="showRun(upStatus.log[${i}])">View</button></li>`).join('') || '<li class="adm-sub">No runs yet.</li>';
    document.getElementById('up-backups').innerHTML = (r.backups || []).slice(0, 10).map(b =>
        `<li><div>${escapeHtml(b.name)}<div class="adm-sub">${new Date(b.date * 1000).toISOString().slice(0, 16).replace('T', ' ')}</div></div><button class="btn btn-danger btn-sm" data-backup="${escapeHtml(b.name)}">Roll back</button></li>`).join('') || '<li class="adm-sub">No backups.</li>';
    if (r.log && r.log[0]) showRun(r.log[0]);
}
async function doUpdate(force) {
    const c = await adminConfirm({ title: force ? 'Re-apply current version' : 'Update to v' + upStatus.remote_version,
        message: 'Every changed file is backed up first, checked against GitHub afterwards, and version.json only changes if all of them match.', okLabel: force ? 'Re-apply' : 'Update', danger: false });
    if (!c) return;
    document.getElementById('up-run-msg').textContent = 'Updating… do not close this page.';
    const r = await updaterApi('apply', { force: !!force });
    if (r.error && !r.files) { alert(r.error); return; }
    showRun(r); loadUpdates();
}
async function doRollback(name) {
    const c = await adminConfirm({ title: 'Roll back', message: 'Restore the files saved in ' + name + '? Files that update added are removed.', okLabel: 'Roll back' });
    if (!c) return;
    const r = await updaterApi('rollback', { backup: name });
    if (r.error && !r.files) { alert(r.error); return; }
    showRun(r); loadUpdates();
}
async function doRunMigrations() {
    const c = await adminConfirm({ title: 'Run migrations', message: 'Back up the database first. Pending migrations run in order and stop at the first failure.', okLabel: 'Run', danger: false });
    if (!c) return;
    const r = await updaterApi('run_migrations', {});
    if (r.error) { alert(r.error); return; }
    alert(r.blocked ? 'Blocked: an applied migration file has changed.' : (r.results.map(x => x.filename + ': ' + x.status + (x.error ? ' (' + x.error + ')' : '')).join('\n') || 'Nothing to run.'));
    loadUpdates();
}

// ── Audit ──
async function loadAudit() {
    const r = await adminApi('get_admin_audit');
    if (r.error) { alert(r.error); return; }
    document.getElementById('audit-tbody').innerHTML = r.audit.length ? r.audit.map(a =>
        `<tr><td>${fmt(a.created_at)}</td><td>${escapeHtml(a.admin_username || '?')}</td><td>${escapeHtml(a.action.replace(/_/g, ' '))}</td><td>${auditTarget(a)}</td><td>${escapeHtml(a.detail || '')}</td></tr>`
    ).join('') : '<tr><td colspan="5" class="adm-empty">No admin actions yet.</td></tr>';
}

// ── Wiring ──
document.getElementById('adm-tabs').addEventListener('click', e => {
    const b = e.target.closest('button[data-status]'); if (!b) return;
    statusFilter = b.dataset.status; selected.clear(); renderUsers();
});
document.querySelector('#view-users thead').addEventListener('click', e => {
    const th = e.target.closest('th.sortable'); if (!th) return;
    sortDir = (sortKey === th.dataset.sort && sortDir === 'asc') ? 'desc' : 'asc';
    sortKey = th.dataset.sort; renderUsers();
});
document.getElementById('adm-search').addEventListener('input', renderUsers);
document.getElementById('users-tbody').addEventListener('change', e => {
    if (!e.target.classList.contains('adm-sel')) return;
    const id = parseInt(e.target.dataset.id, 10);
    e.target.checked ? selected.add(id) : selected.delete(id); renderUsers();
});
document.getElementById('adm-sel-all').addEventListener('change', e => {
    visibleUsers().filter(selectable).forEach(u => e.target.checked ? selected.add(u.id) : selected.delete(u.id)); renderUsers();
});
document.getElementById('adm-bulk-btn').addEventListener('click', doBulkReject);
document.getElementById('adm-bulk-del').addEventListener('click', doBulkDelete);
document.getElementById('up-apply').addEventListener('click', () => doUpdate(false));
document.getElementById('up-force').addEventListener('click', () => doUpdate(true));
document.getElementById('up-check').addEventListener('click', loadUpdates);
document.getElementById('up-mig-run').addEventListener('click', doRunMigrations);
document.getElementById('up-backups').addEventListener('click', e => { const b = e.target.closest('button[data-backup]'); if (b) doRollback(b.dataset.backup); });
document.getElementById('adm-bulk-clear').addEventListener('click', () => { selected.clear(); renderUsers(); });
document.getElementById('hamburger-btn').addEventListener('click', () => document.getElementById('adm-sidebar').classList.toggle('open'));
document.addEventListener('click', e => {
    const sb = document.getElementById('adm-sidebar');
    if (sb.classList.contains('open') && !sb.contains(e.target) && !e.target.closest('#hamburger-btn')) sb.classList.remove('open');
});
const cb = document.getElementById('sidebar-collapse-btn');
if (cb && document.body.classList.contains('sidebar-collapsed')) cb.title = 'Expand sidebar';
showView(currentView());
</script>
</body>
</html>
