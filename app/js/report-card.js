/**
 * FundedControl — Daily Report Card (v3.18.0)
 * Card view (header, mantras, dynamic session blocks + drag-reorder, free text, tickers,
 * AI review panel), History view (streak + alignment chart), Templates view (CRUD).
 *
 * Fixed CAT (UTC+2, no DST) offset for local<->UTC time conversion, matching
 * ReportCardController::REPORT_CARD_TZ — see that file's docblock for why this isn't a
 * per-user setting yet.
 */
const RC_TZ_OFFSET_MIN = 120;
let rcCard = null;
let rcCurrentDate = null;
let rcTemplates = [];

// escapeHtml() moved to js/app.js (v3.22.3) -- was independently duplicated here and in
// js/backtest.js; see app.js's own comment for why that's a real bug in a shared global
// scope, not two harmless coincidences.
const RC_HEADER_FIELDS = ['rc-overall-grade', 'rc-pnl', 'rc-morning-temp', 'rc-sleep-quality', 'rc-primary-goal', 'rc-learned', 'rc-changes-needed', 'rc-easiest-money', 'rc-overview', 'rc-wins'];
let rcClockOffsetMs = 0; // server clock minus browser clock, from the last payload
let rcDirty = false, rcSaveInFlight = null, rcSaveAgain = false, rcSaveTimer = null, rcInited = false, rcAiAlignment = null;
const rcPrevState = {};
function rcNowMs() { return Date.now() + rcClockOffsetMs; }
function rcKigaliParts(ms) { return new Date(ms + RC_TZ_OFFSET_MIN * 60000); }
function rcToday() {
    const k = rcKigaliParts(rcNowMs());
    return `${k.getUTCFullYear()}-${String(k.getUTCMonth() + 1).padStart(2, '0')}-${String(k.getUTCDate()).padStart(2, '0')}`;
}
function rcParseUtc(s) { return s ? Date.parse(String(s).replace(' ', 'T') + 'Z') : null; }
function rcFmtHMS(ms, up) {
    const t = Math.max(0, up ? Math.ceil(ms / 1000) : Math.floor(ms / 1000));
    return [Math.floor(t / 3600), Math.floor(t / 60) % 60, t % 60].map(n => String(n).padStart(2, '0')).join(':');
}
/** Pure: where a block's session timer stands at nowMs, from stored timestamps only. */
function rcBlockClock(b, nowMs) {
    const ws = rcParseUtc(b.window_start_utc), we = rcParseUtc(b.window_end_utc);
    const st = rcParseUtc(b.started_at), en = rcParseUtc(b.ended_at);
    if (st === null) return { state: 'idle' };
    const spentMs = Math.max(0, Math.min(en !== null ? en : nowMs, we) - Math.max(st, ws));
    if (en !== null) return { state: 'stopped', spentMs };
    if (nowMs >= we) return { state: 'ended', spentMs };
    if (nowMs < ws) return { state: 'waiting', remainingMs: ws - nowMs, spentMs: 0 };
    return { state: 'running', remainingMs: we - nowMs, spentMs };
}
function rcCanStart(b) {
    return !!rcCard && !rcCard.locked && !rcCard.migration_pending && rcCard.card_date === rcToday() && rcNowMs() < rcParseUtc(b.window_end_utc);
}
function rcUtcToLocalHHMM(utcHms) {
    const [h, m] = utcHms.split(':').map(Number);
    let total = (h * 60 + m + RC_TZ_OFFSET_MIN) % 1440;
    if (total < 0) total += 1440;
    return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`;
}
function rcLocalToUtcHHMMSS(localHm) {
    const [h, m] = (localHm || '00:00').split(':').map(Number);
    let total = (h * 60 + m - RC_TZ_OFFSET_MIN) % 1440;
    if (total < 0) total += 1440;
    return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}:00`;
}

// ── VIEW SWITCH ──────────────────────────────────────────
function showRcView(view) {
    ['card', 'history', 'templates'].forEach(v => {
        document.getElementById('rc-view-' + v).classList.toggle('active', v === view);
        const tab = document.getElementById('rc-tab-' + v);
        tab.className = v === view ? 'btn btn-sm' : 'btn btn-ghost btn-sm';
    });
    if (view === 'history') loadRcHistory();
    if (view === 'templates') loadRcTemplates();
}

async function loadReportCard(date) {
    rcInitOnce();
    if (rcCard && (rcDirty || rcSaveInFlight)) await saveReportCardHeader();
    rcCurrentDate = date || rcToday();
    document.getElementById('rc-date-input').value = rcCurrentDate;
    rcCard = await api('get_report_card&date=' + rcCurrentDate);
    rcClockOffsetMs = rcCard.server_now_ms - Date.now();
    renderReportCard();
    resetRcInternalReview();
    await loadRcTemplates();
    loadRcReviews();
    refreshReportCardDot();
}
function rcShiftDay(delta) {
    const [y, m, dd] = rcCurrentDate.split('-').map(Number);
    const d = new Date(Date.UTC(y, m - 1, dd + delta));
    loadReportCard(`${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, '0')}-${String(d.getUTCDate()).padStart(2, '0')}`);
}

function renderReportCard() {
    const c = rcCard;
    document.getElementById('rc-date-label').textContent = 'Report Card — ' + c.card_date;
    document.getElementById('rc-overall-grade').value = c.overall_grade || '';
    document.getElementById('rc-pnl').value = c.pnl ?? '';
    document.getElementById('rc-pnl-auto').value = c.pnl_auto != null ? fmt(c.pnl_auto) : '—';
    document.getElementById('rc-morning-temp').value = c.morning_temperature || '';
    document.getElementById('rc-sleep-quality').value = c.sleep_quality ?? '';
    document.getElementById('rc-primary-goal').value = c.primary_goal || '';
    document.getElementById('rc-learned').value = c.learned || '';
    document.getElementById('rc-changes-needed').value = c.changes_needed || '';
    document.getElementById('rc-easiest-money').value = c.easiest_money_trade || '';
    document.getElementById('rc-overview').value = c.overview || '';
    document.getElementById('rc-wins').value = c.wins || '';
    rcWarnGoal();

    // §7.4 handoff: a suggested_goal "used" from yesterday's review prefills today's card
    // if nothing has been typed yet — see rcUseSuggestedGoal() below.
    const goalKey = 'rc_suggested_goal_' + c.card_date;
    const stashedGoal = sessionStorage.getItem(goalKey);
    if (!c.primary_goal && stashedGoal) {
        document.getElementById('rc-primary-goal').value = stashedGoal;
        sessionStorage.removeItem(goalKey);
        saveReportCardHeader();
    }

    const guard = c.trade_count_guard;
    const guardBadge = document.getElementById('rc-guard-badge');
    if (guard && guard.exceeded) {
        guardBadge.style.display = 'inline-block';
        guardBadge.textContent = `⚠ ${guard.trades_today}/${guard.max_trades_day ?? '—'} ${c.card_date === c.today_kigali ? 'today' : 'that day'} · ${guard.trades_week}/${guard.max_trades_week ?? '—'} week`;
    } else {
        guardBadge.style.display = 'none';
    }

    renderRcBlocks();
    renderRcMantras();
    renderRcTickers();
    renderRcStatus();

    const unassignedWrap = document.getElementById('rc-unassigned-wrap');
    if (c.unassigned_trades && c.unassigned_trades.length) {
        unassignedWrap.style.display = 'block';
        document.getElementById('rc-unassigned-list').innerHTML = c.unassigned_trades.map(t =>
            `${t.time_in ? t.time_in.slice(11, 16) : '—'} — ${t.pair} ${t.direction} — ${resultBadge(t.result)} ${t.net_pnl != null ? `<span class="${pnlCls(t.net_pnl)}">${fmt(t.net_pnl)}</span>` : ''}`
        ).join('<br>');
    } else {
        unassignedWrap.style.display = 'none';
    }
}

function rcWarnGoal() {
    const text = document.getElementById('rc-primary-goal').value;
    const looksLikeOutcome = /\$\s?\d|(?:\bmake\b|\bprofit\b|\bdon'?t lose\b|\bwin\b|\bwinning\b)/i.test(text);
    document.getElementById('rc-goal-warning').style.display = looksLikeOutcome ? 'block' : 'none';
}

function rcReadHeader() {
    return {
        card_date: rcCard.card_date,
        overall_grade: document.getElementById('rc-overall-grade').value,
        pnl: document.getElementById('rc-pnl').value,
        morning_temperature: document.getElementById('rc-morning-temp').value,
        sleep_quality: document.getElementById('rc-sleep-quality').value,
        primary_goal: document.getElementById('rc-primary-goal').value,
        learned: document.getElementById('rc-learned').value,
        changes_needed: document.getElementById('rc-changes-needed').value,
        easiest_money_trade: document.getElementById('rc-easiest-money').value,
        overview: document.getElementById('rc-overview').value,
        wins: document.getElementById('rc-wins').value,
    };
}
function rcSetSaveState(state) {
    const el = document.getElementById('rc-save-state');
    if (!el) return;
    el.textContent = { saved: 'All changes saved', saving: 'Saving…', unsaved: 'Unsaved changes', error: 'Save failed, will retry' }[state] || '';
    el.dataset.state = state;
}
function rcMarkDirty() {
    if (!rcCard || rcCard.locked) return;
    rcDirty = true;
    rcSetSaveState('unsaved');
    clearTimeout(rcSaveTimer);
    rcSaveTimer = setTimeout(saveReportCardHeader, 1500);
}
/** Saves the header fields. Never writes server values back into the inputs, so text typed while a save is in flight survives. */
async function saveReportCardHeader() {
    clearTimeout(rcSaveTimer);
    if (!rcCard || rcCard.locked) return;
    if (rcSaveInFlight) { rcSaveAgain = true; return rcSaveInFlight; }
    rcSaveInFlight = (async () => {
        do {
            rcSaveAgain = false; rcDirty = false;
            rcSetSaveState('saving');
            const r = await api('save_report_card', 'POST', rcReadHeader());
            if (rcHandleLocked(r)) return;
            if (r.error) { rcDirty = true; rcSetSaveState('error'); toast(r.error, 'error'); return; }
            rcMergeServerCard(r, false);
        } while (rcSaveAgain);
        rcSetSaveState(rcDirty ? 'unsaved' : 'saved');
    })();
    try { await rcSaveInFlight; } finally { rcSaveInFlight = null; }
}
async function rcFlushSave() { if (rcDirty || rcSaveInFlight) await saveReportCardHeader(); }

/** Takes the server's view of the card (blocks, status, grade) without touching what is typed in the inputs. */
function rcMergeServerCard(fresh, rerenderBlocks = true) {
    rcCard = fresh;
    rcClockOffsetMs = fresh.server_now_ms - Date.now();
    if (rerenderBlocks) renderRcBlocks();
    renderRcStatus();
}
function rcHandleLocked(r) {
    if (r && r.locked && r.error) {
        toast(r.error, 'warning');
        rcDirty = false;
        loadReportCard(rcCurrentDate);
        return true;
    }
    return false;
}
async function rcReloadServerState() {
    if (!rcCard) return;
    const fresh = await api('get_report_card&date=' + rcCard.card_date);
    if (!fresh.error) rcMergeServerCard(fresh, false);
}

// ── STATUS, LOCK, MISSING LIST, GRADE PANEL ──────────────
function renderRcStatus() {
    const c = rcCard;
    const badge = document.getElementById('rc-status-badge');
    badge.textContent = c.locked ? 'final' : 'draft';
    badge.className = 'badge ' + (c.locked ? 'badge-win' : 'badge-medium');
    RC_HEADER_FIELDS.forEach(id => { document.getElementById(id).disabled = !!c.locked; });
    document.querySelectorAll('#rc-view-card [data-rc-edit]').forEach(el => { el.disabled = !!c.locked; });
    document.getElementById('rc-finalize-btn').style.display = c.locked ? 'none' : '';
    document.getElementById('rc-save-btn').style.display = c.locked ? 'none' : '';
    document.getElementById('rc-reopen-btn').style.display = c.locked ? '' : 'none';
    document.getElementById('rc-save-state').style.display = c.locked ? 'none' : '';
    const banner = document.getElementById('rc-lock-banner');
    banner.style.display = c.locked ? 'block' : 'none';
    banner.textContent = c.locked ? 'This card is finalized' + (c.finalized_at ? ' (' + c.finalized_at + ' UTC)' : '') + ' and locked. Reopen it to edit. The computed grade will be recalculated when you finalize again.' : '';
    const mig = document.getElementById('rc-migration-note');
    mig.style.display = c.migration_pending ? 'block' : 'none';
    const miss = document.getElementById('rc-missing-panel');
    if (!c.locked && c.missing && c.missing.length) {
        miss.style.display = 'block';
        miss.innerHTML = '<strong>To finalize this card you still need:</strong><ul>' + c.missing.map(m => `<li>${escapeHtml(m)}</li>`).join('') + '</ul>';
    } else { miss.style.display = 'none'; miss.innerHTML = ''; }
    renderRcGradePanel();
    renderRcBlockClocks();
}
function rcGradeBadge(g) { return g ? `<span class="badge ${g === 'F' ? 'badge-loss' : (g === 'A' || g === 'B' ? 'badge-win' : 'badge-be')}">${g}</span>` : '—'; }
function renderRcGradePanel() {
    const c = rcCard;
    const el = document.getElementById('rc-grade-panel');
    const g = c.locked ? c.grade_snapshot : c.grade_preview;
    const al = c.locked ? (g && g.alignment) : c.alignment_preview;
    const alignText = al && al.score != null ? al.score + ' / 100' : '—';
    let head = `<div class="rc-grade-row"><div><span class="rc-grade-k">Your grade</span> ${rcGradeBadge(c.overall_grade)}</div>`;
    head += `<div><span class="rc-grade-k">Computed grade</span> ${g ? rcGradeBadge(g.grade) + ' <span class="rc-grade-k">' + g.score + ' / 100</span>' : '—'}</div>`;
    head += `<div><span class="rc-grade-k">Alignment (rule)</span> ${alignText}</div>`;
    head += `<div><span class="rc-grade-k">Alignment (AI)</span> ${rcAiAlignment != null ? rcAiAlignment + ' / 100' : '—'}</div></div>`;
    let body = '';
    if (!g) {
        body = c.locked ? '<div class="rc-grade-note">Finalized before the computed grade existed, so there is no breakdown for this card.</div>' : '';
    } else {
        const names = { blocks: 'Block grades', mantras: 'Mantras', discipline: 'Discipline', adherence: 'Session timer' };
        body = `<div class="rc-grade-note">${c.locked ? 'Snapshot taken when this card was finalized' + (g.computed_at ? ' (' + g.computed_at + ' UTC)' : '') : 'Live preview. It is stored only when you press Finalize.'} Formula v${g.formula_version}.</div>`;
        body += '<table class="rc-grade-table"><thead><tr><th>Component</th><th>Weight</th><th>Score</th><th>Points</th><th>Why</th></tr></thead><tbody>' +
            Object.keys(names).map(k => { const x = g.components[k]; return `<tr class="${x.applies ? '' : 'rc-grade-na'}"><td>${names[k]}</td><td>${x.effective_weight}${x.effective_weight !== x.weight ? ' <span class="rc-grade-k">(of ' + x.weight + ')</span>' : ''}</td><td>${Math.round(x.fraction * 100)}%</td><td>${x.points}</td><td>${escapeHtml(x.note)}</td></tr>`; }).join('') + '</tbody></table>';
        body += `<div class="rc-grade-note">Bands: ${Object.entries(g.bands).map(([k, v]) => k + ' ' + v + '+').join(', ')}, F below ${Math.min(...Object.values(g.bands))}. Your own grade is never overwritten.</div>`;
    }
    el.innerHTML = head + body;
}

async function rcFinalize() {
    await rcFlushSave();
    const r = await api('finalize_report_card', 'POST', { card_id: rcCard.id });
    if (r.error && r.missing) { rcCard.missing = r.missing; renderRcStatus(); document.getElementById('rc-missing-panel').scrollIntoView({ block: 'nearest' }); toast('Cannot finalize yet: ' + r.missing.join('; '), 'warning'); return; }
    if (r.error) { toast(r.error, r.locked ? 'warning' : 'error'); return; }
    rcMergeServerCard(r);
    toast('Card finalized', 'success');
}
async function rcReopen() {
    if (!confirm('Reopen this card for editing? When you finalize it again the computed grade is recalculated and replaces the current snapshot. Your own grade is not changed.')) return;
    const r = await api('reopen_report_card', 'POST', { card_id: rcCard.id });
    if (r.error) { toast(r.error, 'error'); return; }
    rcMergeServerCard(r);
    rcSetSaveState('saved');
}

// ── SESSION TIMER ────────────────────────────────────────
function rcClockHtml(b, now) {
    const k = rcBlockClock(b, now);
    if (k.state === 'waiting') return `<span class="rc-clock-label">Starts in</span> <span class="rc-clock-time">${rcFmtHMS(k.remainingMs, true)}</span>`;
    if (k.state === 'running') return `<span class="rc-clock-label">Ends in</span> <span class="rc-clock-time">${rcFmtHMS(k.remainingMs, true)}</span>`;
    if (k.state === 'ended') return `<span class="rc-clock-label">Session ended</span> <span class="rc-clock-spent">Time spent ${rcFmtHMS(k.spentMs)}</span>`;
    if (k.state === 'stopped') return `<span class="rc-clock-spent">Stopped. Time spent ${rcFmtHMS(k.spentMs)}</span>`;
    return '';
}
function rcActKey(b, now) { return rcBlockClock(b, now).state + (rcCanStart(b) ? '1' : '0'); }
function rcActionHtml(b, now) {
    const k = rcBlockClock(b, now).state;
    if (k === 'waiting' || k === 'running') return `<button class="btn btn-ghost btn-sm" onclick="rcStopBlock(${b.id})">Stop</button>`;
    if (k === 'ended') return '';
    const ok = rcCanStart(b);
    const why = rcCard.locked ? 'Card is finalized' : (rcCard.migration_pending ? 'Run the pending migration first' : (rcCard.card_date !== rcToday() ? "Only today's card can be timed" : (ok ? '' : 'This block\'s window has passed')));
    return `<button class="btn btn-primary btn-sm" ${ok ? '' : 'disabled'} title="${escapeHtml(why)}" onclick="rcStartBlock(${b.id})">${k === 'stopped' ? 'Start again' : 'Start'}</button>`;
}
function renderRcBlockClocks() {
    const now = rcNowMs();
    (rcCard.blocks || []).forEach(b => {
        const row = document.querySelector(`.rc-block[data-id="${b.id}"]`);
        if (!row) return;
        const k = rcBlockClock(b, now);
        row.classList.toggle('rc-block-active', k.state === 'running');
        row.classList.toggle('rc-block-waiting', k.state === 'waiting');
        const prev = rcPrevState[b.id];
        const ended = row.querySelector('.rc-block-clock');
        if (ended) ended.innerHTML = rcClockHtml(b, now);
        const act = row.querySelector('.rc-block-act');
        const key = rcActKey(b, now);
        if (act && act.dataset.state !== key) { act.innerHTML = rcActionHtml(b, now); act.dataset.state = key; }
        if (prev === 'running' && k.state === 'ended') rcSessionEndedCue(b, row);
        rcPrevState[b.id] = k.state;
    });
}
function rcTick() { if (rcCard && document.getElementById('rc-block-list-ready')) renderRcBlockClocks(); }
function rcSessionEndedCue(b, row) {
    row.classList.add('rc-block-flash');
    setTimeout(() => row.classList.remove('rc-block-flash'), 3000);
    toast('Session ended: ' + b.label, 'info');
    if (rcSoundOn()) rcBeep();
}
function rcSoundOn() { return localStorage.getItem('fc_rc_sound') === '1'; }
function rcToggleSound(on) { localStorage.setItem('fc_rc_sound', on ? '1' : '0'); if (on) rcBeep(); }
let rcAudio = null;
function rcBeep() {
    try {
        rcAudio = rcAudio || new (window.AudioContext || window.webkitAudioContext)();
        const o = rcAudio.createOscillator(), g = rcAudio.createGain();
        o.frequency.value = 880; g.gain.value = 0.15;
        o.connect(g); g.connect(rcAudio.destination);
        o.start(); o.stop(rcAudio.currentTime + 0.35);
    } catch (e) { /* sound is optional */ }
}
async function rcStartBlock(id) {
    await rcFlushSave();
    const now = rcNowMs();
    const running = (rcCard.blocks || []).find(x => x.id !== id && ['waiting', 'running'].includes(rcBlockClock(x, now).state));
    let stopCurrent = false;
    if (running) {
        if (!confirm(`"${running.label}" is running. Stop it and start this block?`)) return;
        stopCurrent = true;
    }
    let r = await api('start_report_card_block', 'POST', { id, stop_current: stopCurrent });
    if (r.running_block && !stopCurrent) {
        if (!confirm(`"${r.running_block.label}" is running. Stop it and start this block?`)) return;
        r = await api('start_report_card_block', 'POST', { id, stop_current: true });
    }
    if (rcHandleLocked(r)) return;
    if (r.error) { toast(r.error, 'error'); return; }
    if (rcSoundOn()) rcBeep();
    rcMergeServerCard(r);
}
async function rcStopBlock(id) {
    const r = await api('stop_report_card_block', 'POST', { id });
    if (rcHandleLocked(r)) return;
    if (r.error) { toast(r.error, 'error'); return; }
    rcMergeServerCard(r);
}
function rcInitOnce() {
    if (rcInited) return;
    rcInited = true;
    RC_HEADER_FIELDS.forEach(id => document.getElementById(id).addEventListener('input', rcMarkDirty));
    setInterval(rcTick, 1000);
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') rcTick(); else rcFlushSave(); });
    window.addEventListener('beforeunload', e => { if (rcDirty || rcSaveInFlight) { e.preventDefault(); e.returnValue = ''; } });
    const snd = document.getElementById('rc-sound-toggle');
    if (snd) snd.checked = rcSoundOn();
}

// ── SESSION BLOCKS ───────────────────────────────────────
function renderRcBlocks() {
    const wrap = document.getElementById('rc-blocks-list');
    const blocks = rcCard.blocks || [];
    document.getElementById('rc-blocks-empty').style.display = blocks.length ? 'none' : 'block';
    const gradeBadge = g => g === 'F' ? 'badge-loss' : (g === 'A' || g === 'B' ? 'badge-win' : 'badge-be');
    wrap.innerHTML = '<span id="rc-block-list-ready" style="display:none"></span>' + blocks.map(b => `
        <div class="rc-block ${b.overlaps ? 'overlap' : ''}" draggable="${rcCard.locked ? 'false' : 'true'}" data-id="${b.id}"
             ondragstart="rcBlockDragStart(event)" ondragover="rcBlockDragOver(event)" ondrop="rcBlockDrop(event)" ondragend="rcBlockDragEnd(event)">
          <div class="rc-block-head">
            <div>
              <span class="rc-block-time">${b.start_local}–${b.end_local}</span>
              <strong style="margin-left:8px">${escapeHtml(b.label)}</strong>
              ${b.market_session !== 'none' ? `<span class="badge badge-long" style="margin-left:6px">${b.market_session}</span>` : ''}
              ${b.grade ? `<span class="badge ${gradeBadge(b.grade)}" style="margin-left:6px">${b.grade}</span>` : ''}
              ${b.overlaps ? '<span class="rc-warn" style="margin-left:6px">⚠ overlaps another block</span>' : ''}
            </div>
            <div style="display:flex;gap:6px">
              <span class="rc-block-act" data-state="${rcActKey(b, rcNowMs())}">${rcActionHtml(b, rcNowMs())}</span>
              ${rcCard.locked ? '' : `<button class="btn btn-ghost btn-sm" onclick="openRcBlockModal(${b.id})">Edit</button>
              <button class="btn btn-ghost btn-sm" onclick="deleteRcBlock(${b.id})">✕</button>`}
            </div>
          </div>
          <div class="rc-block-clock">${rcClockHtml(b, rcNowMs())}</div>
          ${(b.sizing || b.playbook_only || b.in_my_favor || b.comments) ? `<div style="margin-top:6px;font-size:12px;color:var(--text2)">
              ${b.playbook_only ? '✅ Playbook only &nbsp; ' : ''}${b.in_my_favor ? '📈 In my favor &nbsp; ' : ''}${b.sizing ? `Sizing: ${escapeHtml(b.sizing)} &nbsp; ` : ''}${escapeHtml(b.comments || '')}
            </div>` : ''}
          ${(b.trades && b.trades.length) ? `<div class="rc-block-trades">${b.trades.map(t => `${t.time_in ? t.time_in.slice(11, 16) : ''} ${t.pair} ${t.direction} — ${t.result || 'Open'} ${t.net_pnl != null ? fmt(t.net_pnl) : ''}`).join('<br>')}</div>` : ''}
        </div>
    `).join('');
}

let rcDragId = null;
function rcBlockDragStart(e) { rcDragId = e.currentTarget.dataset.id; e.currentTarget.classList.add('dragging'); }
function rcBlockDragEnd(e) { e.currentTarget.classList.remove('dragging'); }
function rcBlockDragOver(e) { e.preventDefault(); }
function rcBlockDrop(e) {
    e.preventDefault();
    const targetEl = e.currentTarget;
    if (targetEl.dataset.id === rcDragId) return;
    const wrap = document.getElementById('rc-blocks-list');
    const dragEl = wrap.querySelector(`[data-id="${rcDragId}"]`);
    const rect = targetEl.getBoundingClientRect();
    const before = (e.clientY - rect.top) < rect.height / 2;
    wrap.insertBefore(dragEl, before ? targetEl : targetEl.nextSibling);
    const order = Array.from(wrap.children).map(el => el.dataset.id);
    api('reorder_report_card_blocks', 'POST', { card_id: rcCard.id, order });
}

function openRcBlockModal(id) {
    const b = id ? (rcCard.blocks || []).find(x => x.id === id) : null;
    document.getElementById('rc-block-modal-title').textContent = b ? '✏️ EDIT SESSION BLOCK' : '➕ ADD SESSION BLOCK';
    document.getElementById('rc-block-id').value = b ? b.id : '';
    document.getElementById('rc-block-label').value = b ? b.label : '';
    document.getElementById('rc-block-start').value = b ? rcUtcToLocalHHMM(b.start_utc) : '';
    document.getElementById('rc-block-end').value = b ? rcUtcToLocalHHMM(b.end_utc) : '';
    document.getElementById('rc-block-session').value = b ? b.market_session : 'none';
    document.getElementById('rc-block-grade').value = b ? (b.grade || '') : '';
    document.getElementById('rc-block-sizing').value = b ? (b.sizing || '') : '';
    document.getElementById('rc-block-playbook').checked = !!(b && b.playbook_only);
    document.getElementById('rc-block-favor').checked = !!(b && b.in_my_favor);
    document.getElementById('rc-block-comments').value = b ? (b.comments || '') : '';
    document.getElementById('rc-block-modal').classList.add('open');
}
function closeRcBlockModal() { document.getElementById('rc-block-modal').classList.remove('open'); }

async function saveRcBlock() {
    const id = document.getElementById('rc-block-id').value;
    const label = document.getElementById('rc-block-label').value.trim();
    if (!label) { toast('Block label is required', 'error'); return; }
    const start = document.getElementById('rc-block-start').value;
    const end = document.getElementById('rc-block-end').value;
    if (!start || !end) { toast('Start and end time are required', 'error'); return; }
    const payload = {
        label, start_utc: rcLocalToUtcHHMMSS(start), end_utc: rcLocalToUtcHHMMSS(end),
        market_session: document.getElementById('rc-block-session').value,
        grade: document.getElementById('rc-block-grade').value,
        sizing: document.getElementById('rc-block-sizing').value,
        playbook_only: document.getElementById('rc-block-playbook').checked,
        in_my_favor: document.getElementById('rc-block-favor').checked,
        comments: document.getElementById('rc-block-comments').value,
    };
    let r;
    if (id) { payload.id = id; r = await api('update_report_card_block', 'POST', payload); }
    else { payload.card_id = rcCard.id; r = await api('add_report_card_block', 'POST', payload); }
    closeRcBlockModal();
    if (rcHandleLocked(r)) return;
    loadReportCard(rcCurrentDate);
}
async function deleteRcBlock(id) {
    if (!confirm('Delete this block?')) return;
    const r = await api('delete_report_card_block', 'POST', { id });
    if (rcHandleLocked(r)) return;
    loadReportCard(rcCurrentDate);
}
function rcApplySelectedTemplate() {
    const sel = document.getElementById('rc-apply-template-select');
    const templateId = sel.value;
    if (!templateId) return;
    if (!confirm('Replace today\'s current blocks with this template\'s blocks?')) { sel.value = ''; return; }
    api('apply_report_card_template', 'POST', { card_id: rcCard.id, template_id: templateId }).then(() => {
        sel.value = '';
        loadReportCard(rcCurrentDate);
    });
}
function rcSaveBlocksAsTemplate() {
    const name = prompt('Save these blocks as a template named:');
    if (!name) return;
    api('save_report_card_blocks_as_template', 'POST', { card_id: rcCard.id, name }).then(r => {
        if (r.success === false) { toast(r.error || 'Failed', 'error'); return; }
        toast('Template saved', 'success');
        loadRcTemplates();
    });
}

// ── MANTRAS ──────────────────────────────────────────────
function renderRcMantras() {
    const wrap = document.getElementById('rc-mantras-list');
    const mantras = rcCard.mantras || [];
    wrap.innerHTML = mantras.map(m => `
        <div class="rc-mantra-item">
          <input type="checkbox" ${m.checked ? 'checked' : ''} onchange="toggleRcMantra(${m.id}, this.checked)">
          <span style="flex:1">${escapeHtml(m.text)}</span>
          <button class="btn btn-ghost btn-sm" onclick="deleteRcMantra(${m.id})">✕</button>
        </div>
    `).join('') || '<div style="color:var(--text3);font-size:12px">No standing reminders yet — add one below.</div>';
}
async function addRcMantra() {
    const input = document.getElementById('rc-new-mantra');
    const text = input.value.trim();
    if (!text) return;
    await api('add_report_card_mantra', 'POST', { text });
    input.value = '';
    loadReportCard(rcCurrentDate);
}
async function deleteRcMantra(id) {
    if (!confirm('Remove this reminder for good?')) return;
    await api('delete_report_card_mantra', 'POST', { id });
    loadReportCard(rcCurrentDate);
}
async function toggleRcMantra(id, checked) {
    const r = await api('toggle_report_card_mantra_check', 'POST', { card_id: rcCard.id, mantra_id: id, checked });
    if (rcHandleLocked(r)) return;
    rcReloadServerState();
}

// ── TICKERS ──────────────────────────────────────────────
function renderRcTickers() {
    const wrap = document.getElementById('rc-tickers-list');
    const uid = currentUser.id;
    const tks = rcCard.tickers || [];
    wrap.innerHTML = tks.map(t => `
        <div class="rc-ticker-row" data-id="${t.id}">
          <div class="form-grid-2">
            <div class="form-group"><label>Ticker</label><input type="text" value="${escapeHtml(t.ticker)}" onchange="updateRcTicker(${t.id},'ticker',this.value)"></div>
            <div class="form-group"><label>P&amp;L</label><input type="number" step="0.01" value="${t.pnl != null ? t.pnl : ''}" onchange="updateRcTicker(${t.id},'pnl',this.value)"></div>
            <div class="form-group full"><label>Trade Analysis</label><textarea rows="2" onchange="updateRcTicker(${t.id},'trade_analysis',this.value)">${escapeHtml(t.trade_analysis || '')}</textarea></div>
            <div class="form-group full"><label>Chart Notes</label><textarea rows="2" onchange="updateRcTicker(${t.id},'chart_notes',this.value)">${escapeHtml(t.chart_notes || '')}</textarea></div>
          </div>
          <div class="rc-ticker-imgs">
            ${(t.images || []).map(img => `<img src="media/uploads/${uid}/${img.file_path}" onclick="deleteRcTickerImage(${img.id})" title="Click to delete">`).join('')}
          </div>
          <div style="display:flex;gap:8px;margin-top:8px;align-items:center">
            <input type="file" accept="image/*" onchange="uploadRcTickerImage(${t.id}, this)">
            <button class="btn btn-ghost btn-sm" style="margin-left:auto" onclick="deleteRcTicker(${t.id})">Delete Row</button>
          </div>
        </div>
    `).join('') || '<div style="color:var(--text3);font-size:12px">No tickers yet.</div>';
}
async function addRcTicker() {
    const r = await api('add_report_card_ticker', 'POST', { card_id: rcCard.id, ticker: 'NEW' });
    if (rcHandleLocked(r)) return;
    loadReportCard(rcCurrentDate);
}
async function updateRcTicker(id, field, value) {
    const t = (rcCard.tickers || []).find(x => x.id === id);
    if (!t) return;
    const payload = { id, ticker: t.ticker, pnl: t.pnl, trade_analysis: t.trade_analysis, chart_notes: t.chart_notes };
    payload[field] = value;
    const r = await api('update_report_card_ticker', 'POST', payload);
    if (rcHandleLocked(r)) return;
    t[field] = value;
}
async function deleteRcTicker(id) {
    if (!confirm('Delete this ticker row and its images?')) return;
    await api('delete_report_card_ticker', 'POST', { id });
    loadReportCard(rcCurrentDate);
}
async function uploadRcTickerImage(tickerId, input) {
    if (!input.files.length) return;
    const fd = new FormData();
    fd.append('ticker_id', tickerId);
    fd.append('image', input.files[0]);
    const res = await fetch('includes/api.php?action=upload_report_card_ticker_image', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.success === false) { toast(data.error || 'Upload failed', 'error'); return; }
    loadReportCard(rcCurrentDate);
}
async function deleteRcTickerImage(id) {
    if (!confirm('Delete this image?')) return;
    await api('delete_report_card_ticker_image', 'POST', { id });
    loadReportCard(rcCurrentDate);
}

// ── INTERNAL REVIEW (rule-based, read-only, nothing stored) ──
const RC_REVIEW_IDLE = '<div style="color:var(--text3);font-size:12px">Works on any card, finished or not. It reads your data and applies fixed rules, with no outside service.</div>';
function resetRcInternalReview() {
    const p = document.getElementById('rc-internal-review-panel');
    if (p) p.innerHTML = RC_REVIEW_IDLE;
}
async function runRcInternalReview() {
    if (!rcCard) return;
    const btn = document.getElementById('rc-run-internal-review-btn');
    btn.disabled = true; btn.textContent = 'Running…';
    try {
        const r = await api('get_report_card_review', 'POST', { card_id: rcCard.id });
        renderRcInternalReview(r);
    } finally {
        btn.disabled = false; btn.textContent = 'Run Review';
    }
}
function rcRevSection(title, items, emptyText) {
    const li = (items || []).map(f => `<li>${escapeHtml(f.text)}</li>`).join('');
    return `<div class="rc-rev-h">${escapeHtml(title)}</div>` + (li ? `<ul class="rc-rev-list">${li}</ul>` : `<div style="color:var(--text3);font-size:12px">${escapeHtml(emptyText)}</div>`);
}
function renderRcInternalReview(r) {
    const panel = document.getElementById('rc-internal-review-panel');
    if (!r || r.error) { panel.innerHTML = `<div class="alert alert-danger">${escapeHtml((r && r.error) || 'The review could not run.')}</div>`; return; }
    const s = r.summary;
    const head = [
        `Grade: ${s.score != null ? s.score + ' / 100 (' + s.grade + ')' : 'no breakdown'}`,
        `Your grade: ${s.manual_grade || '—'}`,
        `Alignment (rules): ${s.alignment_rule != null ? s.alignment_rule + ' / 100' : '—'}`,
        `Trades: ${s.trades.with_time} timed, ${s.trades.in_blocks} in a block, ${s.trades.outside} outside` + (s.trades.no_entry_time ? `, ${s.trades.no_entry_time} with no entry time` : ''),
    ].map(t => `<span style="margin-right:18px">${escapeHtml(t)}</span>`).join('');
    let h = `<div style="font-size:11px;color:var(--text3);margin-bottom:8px">${escapeHtml(r.computed_from)}. Nothing is saved.</div><div style="font-size:13px;margin-bottom:4px">${head}</div>`;
    h += rcRevSection('What went well', r.went_well, 'Nothing to report yet.');
    h += rcRevSection('What needs attention', r.needs_attention, 'Nothing flagged.');
    h += rcRevSection('Not filled in yet', r.not_filled, 'Everything is filled in.');
    if (r.compared) h += rcRevSection('Compared with recent days (' + r.compared.dates.length + ' finalized)', r.compared.findings, '');
    h += `<div class="rc-rev-h">One suggested next action</div>` + (r.next_action ? `<div class="rc-rev-next">${escapeHtml(r.next_action.text)}</div>` : '<div style="color:var(--text3);font-size:12px">No grade breakdown to rank.</div>');
    if ((r.notes || []).length) h += `<div style="font-size:11px;color:var(--text3);margin-top:12px">${r.notes.map(n => escapeHtml(n)).join('<br>')}</div>`;
    panel.innerHTML = h;
}

// ── AI REVIEW ────────────────────────────────────────────
async function loadRcReviews() {
    if (!rcCard) return;
    const list = await api('get_ai_reviews&card_id=' + rcCard.id);
    rcAiAlignment = list.length && list[0].alignment_score != null ? list[0].alignment_score : null;
    renderRcGradePanel();
    if (!list.length) { renderRcReviewPanel(null); return; }
    const full = await api('get_ai_review&id=' + list[0].id);
    renderRcReviewPanel(full);
}
async function runRcAiReview() {
    if (!rcCard.locked) { toast('Finalize the card first. It needs a primary goal and every block graded', 'warning'); return; }
    const btn = document.getElementById('rc-run-review-btn');
    btn.disabled = true; btn.textContent = 'Running…';
    document.getElementById('rc-review-panel').innerHTML = '<div style="color:var(--text3);font-size:12px">Running…</div>';
    try {
        const review = await api('run_ai_review', 'POST', { card_id: rcCard.id });
        renderRcReviewPanel(review);
        toast(review.status === 'complete' ? 'AI Review complete' : ('AI Review failed: ' + (review.error_message || review.error || '')), review.status === 'complete' ? 'success' : 'error');
    } finally {
        btn.disabled = false; btn.textContent = 'Run AI Review';
    }
}
function renderRcReviewPanel(review) {
    const panel = document.getElementById('rc-review-panel');
    // A rejected request (e.g. the card wasn't actually complete) comes back as
    // jsonError()'s {error:"..."} shape, not a review row — render it the same way as a
    // failed run rather than falling through to the "complete" branch with undefined scores.
    if (review && review.error && !review.status) review = { status: 'failed', error_message: review.error };
    if (!review) {
        panel.innerHTML = '<div style="color:var(--text3);font-size:12px">No review yet. Complete the card (overall grade, primary goal, every block graded), then run one.</div>';
        return;
    }
    if (review.status === 'running' || review.status === 'pending') {
        panel.innerHTML = '<div style="color:var(--text3);font-size:12px">Running…</div>';
        return;
    }
    if (review.status === 'failed') {
        panel.innerHTML = `<div class="alert alert-danger">AI Review failed: ${escapeHtml(review.error_message || 'unknown error')}</div>
            <button class="btn btn-ghost btn-sm" style="margin-top:8px" onclick="runRcAiReview()">Retry</button>`;
        return;
    }
    const typeLabels = { contradiction: '⚡ Contradiction', behavior_pattern: '📊 Behavior Pattern', thinking_pattern: '🧠 Thinking Pattern', strength: '✅ Strength', risk: '⚠ Risk' };
    const findingsHtml = (review.findings || []).map(f => `
        <div class="rc-finding sev-${f.severity}">
          <div class="rc-finding-title">${typeLabels[f.type] || f.type}: ${escapeHtml(f.title)}</div>
          ${f.detail ? `<div class="rc-finding-detail">${escapeHtml(f.detail)}</div>` : ''}
          ${!f.acknowledged ? `<button class="btn btn-ghost btn-sm" style="margin-top:6px" onclick="acknowledgeRcFinding(${f.id})">Acknowledge</button>` : '<span class="badge badge-win" style="margin-top:6px;display:inline-block">Acknowledged</span>'}
        </div>
    `).join('') || '<div style="color:var(--text3);font-size:12px">No findings.</div>';

    panel.innerHTML = `
        <div style="display:flex;gap:24px;margin-bottom:14px;flex-wrap:wrap">
          <div><div class="kpi-label">Alignment</div><div class="kpi-val">${review.alignment_score}</div></div>
          <div><div class="kpi-label">Discipline</div><div class="kpi-val">${review.discipline_score}</div></div>
        </div>
        ${review.summary ? `<p style="font-size:13px;color:var(--text2);margin-bottom:12px">${escapeHtml(review.summary)}</p>` : ''}
        ${review.one_change ? `<div class="alert alert-info">One change: ${escapeHtml(review.one_change)}</div>` : ''}
        ${review.suggested_goal ? `<div style="margin:10px 0;display:flex;align-items:center;gap:8px;flex-wrap:wrap">
              <span style="font-size:12px;color:var(--text2)">Suggested goal for tomorrow: <em>${escapeHtml(review.suggested_goal)}</em></span>
              <button class="btn btn-ghost btn-sm" onclick="rcUseSuggestedGoal(this.dataset.goal)" data-goal="${escapeHtml(review.suggested_goal)}">Use as tomorrow's primary goal</button>
            </div>` : ''}
        ${findingsHtml}
    `;
}
function rcUseSuggestedGoal(text) {
    const d = new Date(rcCurrentDate + 'T00:00:00');
    d.setDate(d.getDate() + 1);
    const key = 'rc_suggested_goal_' + `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    sessionStorage.setItem(key, text);
    toast('Will prefill tomorrow\'s primary goal', 'success');
}
async function acknowledgeRcFinding(id) {
    await api('acknowledge_ai_finding', 'POST', { id });
    loadRcReviews();
}

// ── HISTORY ──────────────────────────────────────────────
async function loadRcHistory() {
    const data = await api('get_report_card_history&limit=60');
    document.getElementById('rc-history-streak').textContent = data.streak + (data.streak === 1 ? ' day' : ' days');
    const gradeBadge = g => g === 'F' ? 'badge-loss' : (g === 'A' || g === 'B' ? 'badge-win' : 'badge-be');
    document.getElementById('rc-history-body').innerHTML = data.cards.map(c => `
        <tr class="rc-history-row" onclick="rcOpenFromHistory('${c.card_date}')">
          <td>${c.card_date}</td>
          <td>${c.effective_grade ? `<span class="badge ${gradeBadge(c.effective_grade)}">${c.effective_grade}</span> <span class="rc-grade-k">${c.effective_grade_source}</span>` : '—'}</td>
          <td class="${c.pnl >= 0 ? 'pnl-pos' : 'pnl-neg'}">${c.pnl != null ? fmt(c.pnl) : '—'}</td>
          <td>${c.pnl_auto != null ? fmt(c.pnl_auto) : '—'}</td>
          <td>${c.block_count}</td>
          <td><span class="badge ${c.status_label === 'final' ? 'badge-win' : (c.status_label === 'empty' ? 'badge-be' : 'badge-medium')}">${escapeHtml(c.status_label || (c.status === 'complete' ? 'final' : 'draft'))}</span>${c.missing_hint === 'ready to finalize' ? ` <a href="#" class="rc-grade-k" style="color:var(--fc-primary);font-weight:600" onclick="event.preventDefault();event.stopPropagation();rcOpenFromHistory('${c.card_date}', true)">ready to finalize →</a>` : (c.missing_hint ? ` <span class="rc-grade-k" title="${escapeHtml((c.missing || []).join('; '))}">${escapeHtml(c.missing_hint)}</span>` : '')}</td>
          <td>${c.alignment_score != null ? c.alignment_score : '—'}</td>
        </tr>
    `).join('') || '<tr><td colspan="7" style="text-align:center;color:var(--text3)">No cards yet.</td></tr>';

    destroyCharts('rcAlignment');
    const chronological = [...data.cards].reverse().filter(c => c.alignment_score != null);
    charts.rcAlignment = new Chart(document.getElementById('rc-alignment-chart'), {
        type: 'line',
        data: { labels: chronological.map(c => c.card_date), datasets: [{ label: 'Alignment Score', data: chronological.map(c => c.alignment_score), borderColor: '#1A56DB', backgroundColor: 'rgba(26,86,219,0.1)', tension: 0.3, fill: true }] },
        options: chartOpts(),
    });
}
async function rcOpenFromHistory(date, toFinalize) {
    showRcView('card');
    await loadReportCard(date);
    const b = document.getElementById('rc-finalize-btn');
    if (toFinalize && b && b.style.display !== 'none') { b.scrollIntoView({ block: 'center' }); b.focus(); toast('Check the grade, then press Finalize', 'info'); }
}

// ── TEMPLATES ────────────────────────────────────────────
async function loadRcTemplates() {
    rcTemplates = await api('get_report_card_templates');
    if (document.getElementById('rc-view-templates').classList.contains('active')) renderRcTemplatesList();
    const sel = document.getElementById('rc-apply-template-select');
    if (sel) sel.innerHTML = '<option value="">Load template…</option>' + rcTemplates.map(t => `<option value="${t.id}">${escapeHtml(t.name)}</option>`).join('');
}
function renderRcTemplatesList() {
    const wrap = document.getElementById('rc-templates-list');
    const days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    wrap.innerHTML = rcTemplates.map(t => `
        <div class="rc-block">
          <div class="rc-block-head">
            <div><strong>${escapeHtml(t.name)}</strong> ${t.is_default ? '<span class="badge badge-win" style="margin-left:6px">default</span>' : ''} ${t.weekday_default != null ? `<span class="badge badge-long" style="margin-left:6px">${days[t.weekday_default]}</span>` : ''}</div>
            <div style="display:flex;gap:6px">
              <button class="btn btn-ghost btn-sm" onclick="openRcTemplateModal(${t.id})">Edit</button>
              <button class="btn btn-ghost btn-sm" onclick="deleteRcTemplate(${t.id})">Delete</button>
            </div>
          </div>
          <div style="margin-top:6px;font-size:12px;color:var(--text2)">${(t.blocks || []).map(b => `${escapeHtml(b.label)} ${rcUtcToLocalHHMM(b.start_utc)}–${rcUtcToLocalHHMM(b.end_utc)}`).join(' · ') || 'No blocks'}</div>
        </div>
    `).join('') || '<div style="color:var(--text3);font-size:12px">No templates yet.</div>';
}
async function deleteRcTemplate(id) {
    if (!confirm('Delete this template? Existing cards already using its blocks are unaffected.')) return;
    await api('delete_report_card_template', 'POST', { id });
    loadRcTemplates();
}
function openRcTemplateModal(id) {
    const t = id ? rcTemplates.find(x => x.id === id) : null;
    document.getElementById('rc-template-modal-title').textContent = t ? '✏️ EDIT TEMPLATE' : '➕ NEW TEMPLATE';
    document.getElementById('rc-template-id').value = t ? t.id : '';
    document.getElementById('rc-template-name').value = t ? t.name : '';
    document.getElementById('rc-template-weekday').value = (t && t.weekday_default != null) ? t.weekday_default : '';
    document.getElementById('rc-template-default').checked = !!(t && t.is_default);
    const rows = document.getElementById('rc-template-blocks');
    rows.innerHTML = '';
    (t && t.blocks || []).forEach(b => addRcTemplateBlockRow(b));
    document.getElementById('rc-template-modal').classList.add('open');
}
function closeRcTemplateModal() { document.getElementById('rc-template-modal').classList.remove('open'); }
function addRcTemplateBlockRow(b) {
    const rows = document.getElementById('rc-template-blocks');
    const div = document.createElement('div');
    div.style.cssText = 'display:flex;gap:6px;margin-bottom:6px;align-items:center';
    div.innerHTML = `
        <input type="text" placeholder="Label" style="flex:2" class="rc-tb-label" value="${b ? escapeHtml(b.label) : ''}">
        <input type="time" style="flex:1" class="rc-tb-start" value="${b ? rcUtcToLocalHHMM(b.start_utc) : ''}">
        <input type="time" style="flex:1" class="rc-tb-end" value="${b ? rcUtcToLocalHHMM(b.end_utc) : ''}">
        <select style="flex:1" class="rc-tb-session">
          <option value="none">None</option><option value="asia">Asia</option><option value="london">London</option><option value="newyork">NY</option>
        </select>
        <button class="btn btn-ghost btn-sm" onclick="this.parentElement.remove()">✕</button>
    `;
    rows.appendChild(div);
    if (b) div.querySelector('.rc-tb-session').value = b.market_session;
}
function saveRcTemplate() {
    const id = document.getElementById('rc-template-id').value;
    const name = document.getElementById('rc-template-name').value.trim();
    if (!name) { toast('Template name is required', 'error'); return; }
    const weekday = document.getElementById('rc-template-weekday').value;
    const blocks = Array.from(document.getElementById('rc-template-blocks').children).map(row => ({
        label: row.querySelector('.rc-tb-label').value.trim(),
        start_utc: rcLocalToUtcHHMMSS(row.querySelector('.rc-tb-start').value),
        end_utc: rcLocalToUtcHHMMSS(row.querySelector('.rc-tb-end').value),
        market_session: row.querySelector('.rc-tb-session').value,
    })).filter(b => b.label);
    const payload = { name, weekday_default: weekday === '' ? '' : parseInt(weekday, 10), is_default: document.getElementById('rc-template-default').checked, blocks };
    if (id) payload.id = id;
    api(id ? 'update_report_card_template' : 'add_report_card_template', 'POST', payload).then(r => {
        if (r.success === false) { toast(r.error || 'Failed', 'error'); return; }
        closeRcTemplateModal();
        loadRcTemplates();
        toast('Template saved', 'success');
    });
}

// ── SIDEBAR DOT (rule: draft after 20:00 local) ─────────
async function refreshReportCardDot() {
    try {
        const c = rcCard && rcCard.card_date === rcToday() ? rcCard : await api('get_report_card&date=' + rcToday());
        const dot = document.getElementById('reportcard-dot');
        if (dot) dot.style.display = (rcKigaliParts(rcNowMs()).getUTCHours() >= 20 && c.status === 'draft') ? 'inline-block' : 'none';
    } catch (e) { /* non-critical UI affordance — a failed check just leaves the dot as-is */ }
}
