<?php
require_once 'includes/config.php';
require_once 'includes/helpers.php';
require_once 'includes/emotion_states.php';
require_once 'includes/journal_taxonomy.php';
requireLogin();
$__imp = impersonationState($_SESSION);
if ($__imp && $__imp['expired']) { impersonationEnd('expired'); header('Location: admin.php'); exit; }
// v3.36.0 — same immediate-suspension check as api.php. Without this, a just-suspended
// user's already-open tab would still render the shell (every API call it then makes
// gets 403'd there instead, but the shell itself would look broken rather than sending
// them straight back to login.php with a real page to look at).
if (!enforceActiveSession()) { header('Location: login.php'); exit; }
$u = currentUser();

// v3.21.3 — the ?v= query-busting below (v3.20.9) only works if the browser actually
// re-fetches THIS document to see the new query string in the first place. Without an
// explicit no-cache header, the HTML response itself (this page) is exactly as cacheable
// as any other GET, so a browser or intermediate proxy holding a stale copy of index.php
// would keep serving old <script src="...?v=OLD"> tags indefinitely, never even
// requesting the new version — silently defeating the whole mechanism below. This is
// suspected to be the actual reason cache-busting the *assets* alone (v3.20.9) still
// wasn't enough to stop a stale-cache report in this series (v3.21.2's replay-speed
// dropdown): confirmed correct in the current source and in a real browser render at
// the time, so if it still looked broken live, the outer page itself was the more likely
// stale layer, not the asset it references.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// v3.20.9 — cache-busting for local JS/CSS, tied to the deployed app version. Without
// this, a browser (or an intermediate proxy/CDN) can keep serving a stale cached copy of
// a JS/CSS file after Update Now replaces it on the server -- exactly the kind of stale-
// asset confusion that already masked whether a fix had actually landed once in this
// release series (see CLAUDE.md v3.20.9). version.json is written into this same
// directory by updater.php's own apply step (LOCAL_VERSION_FILE = __DIR__.'/version.json'
// in updater.php) -- read defensively since it won't exist in a fresh checkout that's
// never been through an Update Now. v3.21.3 re-verified this covers every file in js/
// (all 18, cross-checked against the directory listing) and both local CSS files —
// nothing was actually missing from the list itself.
$__assetVer = 'dev';
$__versionFile = __DIR__ . '/version.json';
if (is_file($__versionFile)) {
    $__versionData = json_decode((string) file_get_contents($__versionFile), true);
    if (is_array($__versionData) && !empty($__versionData['current_version'])) {
        $__assetVer = $__versionData['current_version'];
    }
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0,maximum-scale=1.0">
<title>FundedControl — Professional Trading Journal</title>
<link rel="icon" type="image/x-icon" href="favicon.ico">
<link rel="apple-touch-icon" sizes="180x180" href="favicon-180.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="css/style.css?v=<?= urlencode($__assetVer) ?>">
<link rel="stylesheet" href="css/brand.css?v=<?= urlencode($__assetVer) ?>">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/lightweight-charts@4.1.3/dist/lightweight-charts.standalone.production.js"></script>
</head>
<body>
<script>
// v3.19.2 — applied synchronously, before the sidebar ever paints, so a persisted
// "collapsed" preference from a prior session renders correctly on the very first
// frame instead of flashing full-width and then visibly collapsing (.sidebar/.main's
// own width/margin transitions would otherwise animate that flash on every page load).
if (localStorage.getItem('fc_sidebar_collapsed') === '1') document.body.classList.add('sidebar-collapsed');
</script>
<?php if ($__imp): ?>
<style>
.imp-banner{position:fixed;top:0;left:0;right:0;height:38px;z-index:1000;display:flex;align-items:center;justify-content:center;gap:12px;padding:0 12px;background:var(--orange,#F59E0B);color:#0B1D3A;font-size:13px;font-weight:600}
.imp-banner button{background:#0B1D3A;color:#fff;border:none;border-radius:6px;padding:4px 12px;font-size:12px;font-weight:600;cursor:pointer}
body.imp-active .app{padding-top:38px}
body.imp-active .sidebar{top:38px;height:calc(100vh - 38px)}
</style>
<div class="imp-banner" role="status">
  <span>Viewing as <?= htmlspecialchars($u['username'] ?? '') ?> (read-only). <?= (int) ceil($__imp['remaining'] / 60) ?> min left.</span>
  <button type="button" onclick="returnToAdmin()">Return to admin</button>
</div>
<script>
document.body.classList.add('imp-active');
function returnToAdmin(){
  fetch('impersonate.php',{method:'POST',headers:{'Content-Type':'application/json'},body:'{}'})
    .then(r=>r.json()).then(d=>{location.href=d.redirect||'admin.php';}).catch(()=>{location.href='admin.php';});
}
</script>
<?php endif; ?>
<div class="app">

<!-- ══ SIDEBAR ══ -->
<aside class="sidebar">
  <div class="sidebar-logo">
    <img src="media/fc-logo.png" alt="FC" style="height:32px;width:auto;border-radius:6px">
    <div>
      <h1>FundedControl</h1>
      <p>Get Funded. Stay Funded.</p>
    </div>
    <button class="sidebar-collapse-btn" id="sidebar-collapse-btn" onclick="toggleSidebarCollapse()" title="Collapse sidebar">‹</button>
  </div>
  <!-- Nav and the pinned-looking bottom block share one scroll region (sidebar-scroll)
       so that on a short viewport the balance card/footer never eat fixed space that
       squeezes nav into an undiscoverable sliver — everything scrolls together and
       nothing below the fold is unreachable. On a tall viewport where it all fits,
       this is visually identical to the old separately-pinned layout (nothing to
       scroll either way). -->
  <div class="sidebar-scroll">
  <nav class="nav">
    <div class="nav-section">Main</div>
    <a href="#" data-page="dashboard" onclick="showPage('dashboard');return false;"><span class="icon">📊</span><span class="nav-label">Dashboard</span></a>
    <a href="#" data-page="trades" onclick="showPage('trades');return false;"><span class="icon">📋</span><span class="nav-label">Trade Log</span></a>
    <a href="#" data-page="reportcard" onclick="showPage('reportcard');return false;"><span class="icon">📝</span><span class="nav-label">Report Card</span><span id="reportcard-dot" style="display:none;width:8px;height:8px;border-radius:50%;background:var(--orange, #F59E0B);margin-left:auto"></span></a>
    <a href="#" data-page="stats" onclick="showPage('stats');return false;"><span class="icon">📈</span><span class="nav-label">Statistics</span></a>
    <a href="#" data-page="backtest" onclick="showPage('backtest');return false;"><span class="icon">🕯️</span><span class="nav-label">Backtesting</span></a>
    <a href="#" data-page="saved-backtests" class="nav-sub" onclick="showPage('saved-backtests');return false;"><span class="icon" style="font-size:12px">📂</span><span class="nav-label">Saved Backtests</span></a>
    <div class="nav-section">Tools</div>
    <a href="#" data-page="bfimport" onclick="showPage('bfimport');return false;"><span class="icon">📥</span><span class="nav-label">Import</span></a>
    <a href="#" data-page="hyroimport" class="nav-sub" onclick="showPage('hyroimport');return false;"><span class="icon" style="font-size:12px">📥</span><span class="nav-label">Hyro Import</span></a>
    <a href="#" data-page="calculator" onclick="showPage('calculator');return false;"><span class="icon">🧮</span><span class="nav-label">Risk Calculator</span></a>
    <a href="#" data-page="strategy" onclick="showPage('strategy');return false;"><span class="icon">🧪</span><span class="nav-label">Strategy Tester</span></a>
    <a href="#" data-page="strategies" onclick="showPage('strategies');return false;"><span class="icon">🧩</span><span class="nav-label">Strategies</span></a>
    <a href="#" data-page="leaderboard" onclick="showPage('leaderboard');return false;"><span class="icon">🏅</span><span class="nav-label">Leaderboard</span></a>
    <a href="#" data-page="review" onclick="showPage('review');return false;"><span class="icon">🧭</span><span class="nav-label">Review</span></a>
    <div class="nav-section">Account</div>
    <a href="#" data-page="profile" onclick="showPage('profile');return false;"><span class="icon">👤</span><span class="nav-label">Profile</span></a>
    <a href="#" data-page="challenges" onclick="showPage('challenges');return false;"><span class="icon">🏆</span><span class="nav-label">Challenges</span></a>
    <!-- v3.36.0 — hidden by default; shown only for is_admin=1 by app.js, from get_user's
         own response. Hiding this link is a convenience only, never the real gate —
         admin.php and every one of its own API actions independently enforce
         requireAdmin() server-side regardless of whether this link is visible. -->
    <a href="admin.php" id="admin-nav-link" style="display:none"><span class="icon">🛡️</span><span class="nav-label">Admin</span><span id="admin-pending-badge" style="display:none;margin-left:auto;background:var(--orange,#F59E0B);color:#fff;border-radius:10px;padding:1px 7px;font-size:11px;font-weight:600"></span></a>
    <a href="logout.php"><span class="icon">🚪</span><span class="nav-label">Logout</span></a>
    <a href="admin.php#updates" style="display:none;border-top:1px solid var(--border);color:var(--text3)" id="update-link"><span class="icon">🔄</span><span class="nav-label">Check Update</span> <span id="update-dot" style="display:none;width:8px;height:8px;border-radius:50%;background:var(--green);margin-left:auto"></span></a>
  </nav>
  <div class="sidebar-bottom">
    <!-- Challenge Switcher -->
    <div id="challenge-switcher" style="margin-bottom:8px">
      <select id="sidebar-challenge-select" onchange="switchChallenge(this.value)" style="width:100%;background:var(--bg3);border:1px solid var(--border);border-radius:var(--radius-sm);color:var(--text);padding:7px 10px;font-size:11px;font-family:var(--font-body);cursor:pointer;outline:none">
        <option>Loading...</option>
      </select>
    </div>
    <div class="balance-card">
      <div class="balance-label">Account Balance</div>
      <div class="balance-val" id="sidebar-balance">$<?= number_format($u['account_balance'] ?? 10000, 2) ?></div>
      <div class="dd-bar"><div class="dd-fill" id="dd-fill" style="width:0%"></div></div>
      <div class="dd-label"><span id="dd-label">DD: 0%</span><span id="dd-max-label"><?= $u['max_drawdown_pct'] ?? 10 ?>% max</span></div>
    </div>
    <div class="sidebar-user" data-tooltip="<?= htmlspecialchars($u['display_name'] ?? $u['username']) ?>">
      <div class="avatar" id="sidebar-avatar" style="background:<?= htmlspecialchars($u['avatar_color'] ?? '#4f7cff') ?>"><?= strtoupper(substr($u['display_name'] ?? $u['username'], 0, 1)) ?></div>
      <div class="user-info">
        <div class="user-name" id="sidebar-username"><?= htmlspecialchars($u['display_name'] ?? $u['username']) ?></div>
        <div class="user-role" id="sidebar-prop"><?= htmlspecialchars($u['prop_firm'] ?? '') ?></div>
      </div>
    </div>
  </div>
  </div>
</aside>

<!-- ══ MAIN CONTENT ══ -->
<main class="main">
  <div class="topbar">
    <div style="display:flex;align-items:center;gap:12px">
      <button class="hamburger" id="hamburger-btn">☰</button>
      <h2>Dashboard</h2>
    </div>
    <div class="topbar-right">
      <span style="font-size:11px;color:var(--text3);display:none" id="today-info">Today: <span id="today-pnl" style="color:var(--green)">$0</span></span>
      <button class="btn btn-primary btn-sm" id="topbar-trade-btn" onclick="openTradeModal()">+ Trade</button>
      <button class="btn btn-ghost btn-sm" onclick="exportPDF()">🖨 PDF</button>
    </div>
  </div>

  <?php
  // ── Load each page from its own file ──
  $pages = ['dashboard','trades','reportcard','stats','backtest','backtest-results','saved-backtests','bfimport','hyroimport','calculator','strategy','strategies','leaderboard','review','profile','challenges'];
  foreach ($pages as $p) {
      include "pages/{$p}.php";
  }
  ?>
</main>
</div>

<?php
// ── Load each modal from its own file ──
$modals = ['checklist-modal','trade-modal','trade-view-modal','review-modal','strategy-modal','strategy-builder-modal','pairs-modal','import-modal','challenge-modal','report-card-block-modal','report-card-template-modal'];
foreach ($modals as $m) {
    include "modals/{$m}.php";
}
?>

<div class="toast" id="toast"></div>

<script>
// Single source of truth for emotion codes/labels/descriptions lives in
// includes/emotion_states.php — trades.js reads this, it never hardcodes the list.
// v3.30.0 — one list per journal phase (how a trade feels before entry, while it's
// open, and after close are three different questions); ALL_EMOTION_CODES is every
// code any phase has ever offered, for resolving a stored value that isn't in its own
// phase's current list ("from an older list" — see js/trades.js renderEmotionGrid()).
window.EMOTION_STATES_PRE_ENTRY = <?= json_encode(emotionStates()) ?>;
window.EMOTION_STATES_DURING = <?= json_encode(emotionStatesDuring()) ?>;
window.EMOTION_STATES_POST_CLOSE = <?= json_encode(emotionStatesPostClose()) ?>;
window.ALL_EMOTION_CODES = <?= json_encode(allEmotionCodes()) ?>;
window.LEGACY_EMOTION_LABELS = <?= json_encode(legacyEmotionLabels()) ?>;
// Same single-source-of-truth pattern for the trade journal's other enumerated answers —
// includes/journal_taxonomy.php, never hardcoded in trades.js.
window.JOURNAL_ACTIONS = <?= json_encode(journalActions()) ?>;
window.JOURNAL_EXIT_TYPES = <?= json_encode(journalExitTypes()) ?>;
function filterTrades(q) {
    const f=allTrades.filter(t=>Object.values(t).some(v=>v&&String(v).toLowerCase().includes(q.toLowerCase())));
    renderTradesTable(f);
}
function clearCalcResult(){document.getElementById('calc-results').style.display='none';}
document.querySelectorAll('.modal-overlay').forEach(el=>{
    el.addEventListener('click',e=>{if(e.target===el)el.classList.remove('open');});
});
</script>

<!-- ══ JS MODULES ══ -->
<?php foreach ([
    'app', 'dashboard', 'trades', 'report-card', 'stats', 'chart', 'structure-gate1', 'backtest',
    'backtest-drawings', 'backtest-results', 'saved-backtests', 'calculator', 'strategy', 'strategies',
    'leaderboard', 'review', 'profile', 'challenges', 'import', 'bfimport', 'hyroimport',
] as $__jsModule): ?>
<script src="js/<?= $__jsModule ?>.js?v=<?= urlencode($__assetVer) ?>"></script>
<?php endforeach; ?>
</body>
</html>
