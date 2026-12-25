/**
 * FundedControl — Core App Module (v3.0.0 Phase 2)
 * API helper, formatters, toast, nav router, init
 * All other logic lives in separate JS modules
 */
const API = 'includes/api.php';
let charts = {}, allTrades = [], allPairs = [], currentUser = {}, stratTrades = [], allReviews = [], allChallenges = [];

// ── HELPERS ──────────────────────────────────────────────
async function api(action, method='GET', data=null, isForm=false) {
    const opts = { method, headers: isForm ? {} : {'Content-Type':'application/json'} };
    if (data) opts.body = isForm ? data : JSON.stringify(data);
    const res = await fetch(`${API}?action=${action}`, opts);
    return res.json();
}
function fmt(n,prefix='$'){
    if(n===null||n===undefined||n==='') return '—';
    const v=parseFloat(n); return (v>=0?prefix:'-'+prefix)+Math.abs(v).toFixed(2);
}
function fmtPct(n){return parseFloat(n).toFixed(1)+'%';}
// Profit factor from get_stats: null means no losing trade (∞ if there was profit, else —).
function fmtPF(s){return s.profit_factor===null||s.profit_factor===undefined?(s.profit_factor_infinite?'∞':'—'):parseFloat(s.profit_factor).toFixed(2);}
function fmtR(n){if(n===null||n===undefined||n===''||isNaN(parseFloat(n)))return '—';return parseFloat(n).toFixed(2)+'R';}
// Named fmtTradePrice (not fmtPrice) to avoid colliding with chart.js's own global
// fmtPrice() -- same plain-global-scope hazard scan-duplicate-names.mjs checks for.
// A fixed .toFixed(2)/.toFixed(4) renders a micro-cap coin's price (e.g. PEPEUSDT
// 0.0000037719) as a flat "0.00"/"0.0000" -- not wrong data, just invisible on screen.
// Scales decimals down with magnitude instead of a single fixed count.
function fmtTradePrice(n){
    if(n===null||n===undefined||n==='') return '—';
    const v=parseFloat(n);
    if(isNaN(v)) return '—';
    const abs=Math.abs(v);
    const dp = abs>=100 ? 2 : abs>=1 ? 4 : abs>=0.01 ? 6 : abs>=0.0001 ? 8 : 10;
    return v.toFixed(dp);
}
// v3.28.0 — shared by dashboard.js and stats.js, same reason renderScopeCaption() below
// is shared: both pages read get_stats() and both need the same strategy_filter options.
// Preserves whatever's already selected (same pattern as trades.js's own loadPairs())
// rather than resetting to "All trades" every reload.
// v3.29.0 — options are now scoped to the active challenge (req #5): a strategy assigned
// only to a different challenge is left out entirely, same `valid_for_challenge` flag
// the trade form and bulk action read (get_strategies&challenge_id=X, never a second
// endpoint). "All trades"/"No strategy" are always offered regardless, since neither
// means a specific strategy.
async function populateStrategyFilterSelect(selectId){
    const sel = document.getElementById(selectId);
    if(!sel) return;
    const cur = sel.value;
    const ch = await api('get_active_challenge');
    const chId = ch && ch.id ? ch.id : 0;
    const all = await api('get_strategies' + (chId ? '&challenge_id=' + chId : ''));
    const strategies = all.filter(s=>s.is_active==1 && (!chId || s.valid_for_challenge));
    const opts = ['<option value="">All trades</option>', '<option value="none">No strategy</option>'];
    strategies.forEach(s=>{
        opts.push(`<option value="${s.id}">${s.name}</option>`);
        opts.push(`<option value="exclude:${s.id}">All except "${s.name}"</option>`);
    });
    sel.innerHTML = opts.join('');
    if(cur) sel.value = cur;
}

// Shared by dashboard.js and stats.js — both render get_stats() output and both need to
// disclose the challenge scope + open-trade exclusion, not leave it silent.
function renderScopeCaption(elId, s){
    const el=document.getElementById(elId);
    if(!el) return;
    const scope=s.scope||{};
    const parts=[];
    if(scope.challenge_name) parts.push(`Scoped to "${scope.challenge_name}"`);
    if(s.open_trades) parts.push(`${s.open_trades} open trade${s.open_trades>1?'s':''} excluded from Win Rate & Avg R`);
    // v3.28.0 — strategy_filter's own caption. Performance figures only (win rate, net
    // P&L, profit factor, avg R, streak, every curve/breakdown) -- balance, the drawdown
    // banner, the sidebar and the risk ladder never read this filter, so the caption is
    // worded to make that split explicit rather than implying "everything below" is scoped.
    const strat = s.strategy_scope;
    if(strat && strat.mode !== 'all'){
        if(strat.mode === 'none') parts.push('Performance figures: no strategy only');
        else if(strat.mode === 'only') parts.push(`Performance figures: "${strat.strategy_name||'—'}" only`);
        else if(strat.mode === 'exclude') parts.push(`Performance figures: all except "${strat.strategy_name||'—'}"`);
    }
    if(s.month_scope) parts.push('Month filter by close date');
    el.textContent = parts.join(' · ');
}
function pnlCls(n){return parseFloat(n)>=0?'pnl-pos':'pnl-neg';}
/** v3.22.3 — consolidated here after a duplicate-name scan (tools/ui-harness's own
 *  scan-duplicate-names.mjs, added the same release) found this ALSO independently
 *  declared in both js/backtest.js and js/report-card.js. Every file in app/js/ is a
 *  plain, non-module <script> tag sharing one global scope on every page (index.php's
 *  own module list loads all of them unconditionally) -- two same-named top-level
 *  functions in that scope isn't two independent implementations, it's the LAST one
 *  loaded silently replacing the first with no error. report-card.js loaded after
 *  backtest.js, so its own regex-based version (escapes &<>"', not just &<>) was the
 *  only one ever actually running for EITHER file's call sites -- backtest.js's own
 *  DOM-based version (textContent -> innerHTML, which doesn't reliably escape quotes at
 *  all) had never executed in this app's history. Kept the more complete
 *  implementation, moved here next to this file's other shared helpers (fmt/toast/
 *  pnlCls), removed from both of its old homes -- same fix shape as v3.22.3's own
 *  renderOpenPositions()/renderBtOpenPositions() rename, just "merge to one copy"
 *  instead of "rename" since this one really is the same utility twice, not two
 *  different things that happened to share a name. */
function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
/** v3.24.0 — shared row markup for both pre-trade checklists (trades.js::openChecklist()
 *  and backtest.js::btOpenChecklist()): a short title (`[timeframe] label`) plus the
 *  longer `criteria` text collapsed underneath, opened by its own "▾" affordance that
 *  stops propagation before toggleCheck()/btToggleCheck() ever sees the click — ticking
 *  the box never requires opening the detail first. No detail/expand affordance at all
 *  when criteria is blank or identical to the title (nothing to collapse). `item` is
 *  {label, criteria, timeframe} — the same shape strategy_variables' gate rows already
 *  have; a caller's own synthetic item (e.g. backtest.js's dedicated Gate 1 row) just
 *  needs to match that shape. `toggleFn`/`expandToggleFn` are the caller's own global
 *  function names (different per checklist, since they target different item ids). */
function checkItemHtml(item, toggleFn, extraAttrs) {
    const title = `${item.timeframe ? `[${escapeHtml(item.timeframe)}] ` : ''}${escapeHtml(item.label)}`;
    const detail = (item.criteria && item.criteria.trim() && item.criteria.trim() !== (item.label || '').trim()) ? item.criteria : null;
    return `<div class="check-item"${extraAttrs || ''}>
        <div class="check-item-row" onclick="${toggleFn}(this.parentElement)">
            <input type="checkbox">
            <span class="check-text">${title}</span>
            ${detail ? `<span class="check-expand" onclick="event.stopPropagation(); this.closest('.check-item').classList.toggle('expanded')">▾</span>` : ''}
        </div>
        ${detail ? `<div class="check-detail">${escapeHtml(detail)}</div>` : ''}
    </div>`;
}
function resultBadge(r){
    if(!r) return '—';
    const m={Win:'win',Loss:'loss','Break Even':'be'};
    return `<span class="badge badge-${m[r]||''}">${r}</span>`;
}
// v3.22.3 — found while chasing an intermittent "no toast visible after a close" failure
// in tools/ui-harness/drive-v3223.mjs (Verify 3): two toasts shown within 2.8s of each
// other (e.g. the order-placed toast quickly followed by a trade-closed toast across a
// couple of Next Bar clicks) raced their own hide timers -- the FIRST toast's setTimeout
// was never cancelled, so it could fire AFTER the second toast had already reset
// className to 'show', hiding the second toast's message early/at an unpredictable point
// in its own 2.8s instead of after it. Same bug on live, not just in the harness: any
// two real toasts fired close together have always been able to clip each other this
// way. One pending hide timer at a time now -- a new toast() call cancels whatever hide
// was already scheduled before arming its own.
let toastTimer = null;
function toast(msg,type='success'){
    const t=document.getElementById('toast');
    t.textContent=msg; t.className=`toast ${type} show`;
    if (toastTimer) clearTimeout(toastTimer);
    toastTimer = setTimeout(()=>t.className='toast',2800);
}
function destroyCharts(...keys){keys.forEach(k=>{if(charts[k]){charts[k].destroy();delete charts[k];}});}
function chartOpts(extra={}){
    return {responsive:true,maintainAspectRatio:false,plugins:{legend:{labels:{color:'#6C7A8D',font:{size:11,family:'Outfit'},boxWidth:12}}},scales:{x:{ticks:{color:'#6C7A8D',font:{size:10,family:'Outfit'}},grid:{color:'rgba(0,0,0,0.06)'}},y:{ticks:{color:'#6C7A8D',font:{size:10,family:'Outfit'}},grid:{color:'rgba(0,0,0,0.06)'}}}, ...extra};
}

// ── NAV ──────────────────────────────────────────────────
// v3.20.11 — `param` carries a sub-identifier for a page that needs one to fully
// restore, currently only Backtesting's own open session id (#backtest:42). Every other
// page ignores it. Called both from onclick handlers (no param) and from URL-hash
// restoration (see _restoreFromHash() below), which is what makes a refresh or a copied
// link land back on the exact same session, not just the same page.
function showPage(id, param) {
    if(id==='settings') id='profile';
    document.querySelectorAll('.page').forEach(p=>p.classList.remove('active'));
    document.querySelectorAll('.nav a').forEach(a=>a.classList.remove('active'));
    const pg = document.getElementById('page-'+id);
    if(pg) pg.classList.add('active');
    const lnk = document.querySelector(`[data-page="${id}"]`);
    if(lnk) lnk.classList.add('active');
    const titles={dashboard:'Dashboard',trades:'Trade Log',reportcard:'Report Card',stats:'Statistics',backtest:'Backtesting','backtest-results':'Backtest Results','saved-backtests':'Saved Backtests',review:'Review',strategy:'Strategy Tester',strategies:'Strategy Lab',leaderboard:'Leaderboard',calculator:'Risk Calculator',profile:'Profile Settings',challenges:'Challenges',bfimport:'Import',hyroimport:'Hyro Import'};
    document.querySelector('.topbar h2').textContent = titles[id]||id;
    document.querySelector('.sidebar').classList.remove('open');
    // v3.20.1 — body.backtest-active (dark topbar, full-bleed .main, no page padding —
    // css/style.css's "BACKTESTING" block) is no longer tied to the Backtesting PAGE as
    // a whole: Screens A (new-session form) and C (saved backtests) are normal
    // light-themed content like every other page. Only Screen B (the actual replay
    // window) is dark/full-bleed, so js/backtest.js::showBacktestScreen() toggles this
    // class itself, exactly when entering/leaving that one screen — not here.
    if(id!=='backtest') document.body.classList.remove('backtest-active');
    _setUrlHash(id, param);
    if(id==='dashboard') loadDashboard();
    if(id==='trades') { loadPairs(); loadTrades(); }
    if(id==='reportcard') loadReportCard();
    if(id==='stats') loadStats();
    if(id==='backtest') loadBacktest(param);
    if(id==='backtest-results') loadBacktestResults(param);
    if(id==='saved-backtests') loadSavedBacktests();
    if(id==='review') loadReviewEngine();
    if(id==='strategy') loadStrategyTrades();
    if(id==='strategies') loadStrategies();
    if(id==='leaderboard') loadLeaderboard();
    if(id==='calculator') loadCalculator();
    if(id==='profile') loadProfile();
    if(id==='challenges') loadChallenges();
    if(id==='bfimport') loadBfImport();
    if(id==='hyroimport') loadHyroImport();
}

// ── URL-BASED PAGE PERSISTENCE (v3.20.11) ─────────────────
// Minimal hash router, no server-side routing changes: #<page> or #<page>:<param>. Every
// showPage() call writes the hash; a refresh, a copied link, or the browser's own back/
// forward button all restore the same place via _restoreFromHash(). App-wide, not just
// Backtesting -- the param slot exists only because Backtesting's replay window needs
// one; every other page just uses the bare #<page> form.
function _setUrlHash(page, param) {
    const target = '#' + page + (param ? ':' + param : '');
    if (location.hash === target) return; // avoid pushing a no-op history entry
    location.hash = target;
}
function _parseUrlHash() {
    const raw = location.hash.replace(/^#/, '');
    if (!raw) return null;
    const i = raw.indexOf(':');
    return i === -1 ? { page: raw, param: null } : { page: raw.slice(0, i), param: raw.slice(i + 1) };
}
function _restoreFromHash() {
    const parsed = _parseUrlHash();
    const page = (parsed && document.getElementById('page-' + parsed.page)) ? parsed.page : 'dashboard';
    showPage(page, parsed ? parsed.param : null);
}
// Fires on the browser's back/forward buttons -- and also on location.hash assignments
// we make ourselves inside showPage(), which is why this checks whether anything is
// actually different before re-running a whole page load: without that check, every
// single in-app navigation would trigger a second, redundant showPage() call a moment
// later (setting the hash always fires 'hashchange', regardless of who set it).
window.addEventListener('hashchange', () => {
    const parsed = _parseUrlHash();
    const targetPage = (parsed && document.getElementById('page-' + parsed.page)) ? parsed.page : 'dashboard';
    const targetParam = parsed ? parsed.param : null;
    const activeLink = document.querySelector('.nav a.active');
    const currentPage = activeLink ? activeLink.dataset.page : null;
    const alreadyThere = targetPage === currentPage &&
        (targetPage !== 'backtest' || String(typeof btActiveSessionId !== 'undefined' ? (btActiveSessionId || '') : '') === String(targetParam || ''));
    if (alreadyThere) return;
    showPage(targetPage, targetParam);
});

// ── SIDEBAR COLLAPSE (v3.19.2) ───────────────────────────
// WordPress-admin-style icon rail; css/style.css's body.sidebar-collapsed rules do all
// the actual visual work (width, hidden labels, hover tooltips) — this just flips the
// one class, persists the choice, and updates the toggle button's own tooltip text.
// Applies app-wide (every page uses the same .sidebar/.main), not just the chart page.
function toggleSidebarCollapse(){
    const collapsed = document.body.classList.toggle('sidebar-collapsed');
    localStorage.setItem('fc_sidebar_collapsed', collapsed ? '1' : '0');
    const btn = document.getElementById('sidebar-collapse-btn');
    if(btn) btn.title = collapsed ? 'Expand sidebar' : 'Collapse sidebar';
}

// ── PDF EXPORT ───────────────────────────────────────────
function exportPDF(){ window.print(); }

// ── INIT ─────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded',async()=>{
    currentUser=await api('get_user')||{};
    updateSidebarFromUser();
    await refreshSidebarChallenges();

    document.getElementById('hamburger-btn')?.addEventListener('click',()=>{
        document.querySelector('.sidebar').classList.toggle('open');
    });
    // The collapsed class itself was already applied synchronously (see the inline
    // <script> right after <body>, before the sidebar ever paints) — this just syncs
    // the toggle button's own tooltip text to match on load.
    const collapseBtn = document.getElementById('sidebar-collapse-btn');
    if(collapseBtn && document.body.classList.contains('sidebar-collapsed')) collapseBtn.title = 'Expand sidebar';

    // v3.20.11 — restore whatever page (and, for Backtesting, session) the URL hash
    // says, instead of always landing on the dashboard. A fresh visit with no hash at
    // all falls through to 'dashboard' inside _restoreFromHash() itself.
    _restoreFromHash();
    // v3.17.1 — the topbar "+ Trade" button (#topbar-trade-btn) is present on every page,
    // not just Trades, so its STOP gate needs an initial check here rather than only ever
    // running from loadTrades(). refreshNewTradeGate() lives in js/trades.js.
    refreshNewTradeGate();
    // v3.18.0 — the sidebar's Report Card dot badge (draft after 20:00 local) needs an
    // initial check here too, same reasoning as refreshNewTradeGate() above: it's visible
    // from every page, not just when Report Card itself is open. Lives in js/report-card.js.
    refreshReportCardDot();
});
