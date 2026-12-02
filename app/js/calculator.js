
/**
 * FundedControl — Auto Risk Calculator (v3.17.0)
 * Stop loss % is the only required input. Balance, risk %, margin-in-use and the trade-
 * limits status strip all come from CalculatorController (auto_risk_preview /
 * get_risk_status) — nothing here is hardcoded, and there is no Calculate button:
 * scheduleCalcUpdate() debounces a live recompute on every relevant input change.
 */

let _calcChallenges = [];

// v3.32.0 — "Custom capital" lives at the bottom of the Challenge dropdown, separated
// from the real challenges by a disabled divider option. Its own typed capital is
// remembered across visits via this localStorage key (scoped to this app, never sent to
// the server/DB).
const CALC_CUSTOM_VALUE = '__custom__';
const CALC_CUSTOM_CAPITAL_KEY = 'fc_calc_custom_capital';

// v3.33.0 — Custom capital's own risk ladder/flat % are fully independent of any real
// challenge's risk_ladder_tiers (never borrowed from one, unlike v3.32.0). Persisted the
// same way as the capital figure above — calculator-only, never sent anywhere but this
// one preview call.
const CALC_CUSTOM_LADDER_KEY = 'fc_calc_custom_ladder';
const CALC_CUSTOM_FLAT_RISK_KEY = 'fc_calc_custom_flat_risk';
const CALC_DEFAULT_LADDER = [{from:0, risk_pct:0.25}, {from:9250, risk_pct:0.5}, {from:9500, risk_pct:1}];
const CALC_CUSTOM_LADDER_EMPTY_TEXT = 'No custom ladder entered — add tiers above, or type a flat risk % to use for every balance.';

let _calcCustomLadderRows = [{from:'', risk_pct:''}];

function loadCalcCustomLadderFromStorage(){
    try {
        const raw = localStorage.getItem(CALC_CUSTOM_LADDER_KEY);
        if (!raw) return [{from:'', risk_pct:''}];
        const parsed = JSON.parse(raw);
        if (!Array.isArray(parsed) || !parsed.length) return [{from:'', risk_pct:''}];
        return parsed.map(r => ({from: r.from ?? '', risk_pct: r.risk_pct ?? ''}));
    } catch (e) {
        return [{from:'', risk_pct:''}];
    }
}

function saveCalcCustomLadderToStorage(){
    const toSave = _calcCustomLadderRows.filter(r => r.from !== '' || r.risk_pct !== '');
    try { localStorage.setItem(CALC_CUSTOM_LADDER_KEY, JSON.stringify(toSave)); } catch (e) { /* ignore -- ladder just won't persist across reloads */ }
}

// Only called on a structural change (add/remove/load default) — rebuilding every row's
// DOM node on every keystroke drops focus mid-type (same bug class as v3.29.1's tile
// grid). A plain keystroke goes through updateCalcCustomLadderRow() instead, which only
// mutates state.
function renderCalcCustomLadderRows(){
    const wrap = document.getElementById('calc-custom-ladder-rows');
    wrap.innerHTML = _calcCustomLadderRows.map((row, i) => `
        <div style="display:flex;gap:8px;align-items:center">
            <input type="number" step="0.01" placeholder="From $" value="${row.from}" oninput="updateCalcCustomLadderRow(${i},'from',this.value)" style="flex:1">
            <input type="number" step="0.01" placeholder="Risk %" value="${row.risk_pct}" oninput="updateCalcCustomLadderRow(${i},'risk_pct',this.value)" style="flex:1">
            <button type="button" class="btn" style="padding:4px 10px" onclick="removeCalcCustomLadderRow(${i})" title="Remove tier">×</button>
        </div>
    `).join('');
}

function updateCalcCustomLadderRow(idx, field, value){
    if (!_calcCustomLadderRows[idx]) return;
    _calcCustomLadderRows[idx][field] = value;
    scheduleCalcUpdate();
}

function addCalcCustomLadderRow(){
    _calcCustomLadderRows.push({from:'', risk_pct:''});
    renderCalcCustomLadderRows();
    scheduleCalcUpdate();
}

// Minimum one tier (per the briefing) — removing the last row just clears it instead of
// leaving an empty list with no way to start typing again without "+ Add tier".
function removeCalcCustomLadderRow(idx){
    if (_calcCustomLadderRows.length <= 1) {
        _calcCustomLadderRows = [{from:'', risk_pct:''}];
    } else {
        _calcCustomLadderRows.splice(idx, 1);
    }
    renderCalcCustomLadderRows();
    scheduleCalcUpdate();
}

function loadCalcCustomDefaultLadder(){
    _calcCustomLadderRows = CALC_DEFAULT_LADDER.map(t => ({from: t.from, risk_pct: t.risk_pct}));
    renderCalcCustomLadderRows();
    scheduleCalcUpdate();
}

async function loadCalculator(){
    _calcChallenges = await api('get_challenges');
    const sel = document.getElementById('calc-challenge');
    sel.innerHTML = _calcChallenges.map(c => `<option value="${c.id}" ${c.is_active==1?'selected':''}>${c.name}</option>`).join('')
        + `<option disabled>──────────</option><option value="${CALC_CUSTOM_VALUE}">Custom capital</option>`;

    const active = _calcChallenges.find(c => c.is_active == 1) || _calcChallenges[0];
    if (active && active.default_leverage !== null && active.default_leverage !== undefined) {
        document.getElementById('calc-leverage').value = active.default_leverage;
    }

    runCalcUpdate();
}

// Switching challenges resets the leverage field to that challenge's own default (only
// when the field is still whatever the previous challenge defaulted to left blank —
// simplest correct rule: always reset on switch, since a leverage typed for one
// challenge's margin requirements has no reason to carry over to a different one).
function onCalcChallengeChange(){
    const id = document.getElementById('calc-challenge').value;
    const customCapitalWrap = document.getElementById('calc-custom-capital-wrap');
    const customExtraWrap = document.getElementById('calc-custom-extra-wrap');
    const customLadderWrap = document.getElementById('calc-custom-ladder-wrap');

    if (id === CALC_CUSTOM_VALUE) {
        customCapitalWrap.style.display = 'block';
        customExtraWrap.style.display = 'grid';
        customLadderWrap.style.display = 'block';
        const saved = localStorage.getItem(CALC_CUSTOM_CAPITAL_KEY);
        if (saved) document.getElementById('calc-custom-capital').value = saved;
        let savedFlat = '';
        try { savedFlat = localStorage.getItem(CALC_CUSTOM_FLAT_RISK_KEY) || ''; } catch (e) { savedFlat = ''; }
        document.getElementById('calc-custom-flat-risk').value = savedFlat;
        _calcCustomLadderRows = loadCalcCustomLadderFromStorage();
        renderCalcCustomLadderRows();
        document.getElementById('calc-leverage').value = '';
        document.getElementById('calc-risk-pct-manual').value = '';
        scheduleCalcUpdate();
        return;
    }

    customCapitalWrap.style.display = 'none';
    customExtraWrap.style.display = 'none';
    customLadderWrap.style.display = 'none';
    const ch = _calcChallenges.find(c => c.id == id);
    document.getElementById('calc-leverage').value = (ch && ch.default_leverage !== null && ch.default_leverage !== undefined) ? ch.default_leverage : '';
    // v3.27.2 — a manual risk % typed for one challenge's missing ladder has no reason
    // to carry over to a different challenge, same reasoning as the leverage reset above.
    document.getElementById('calc-risk-pct-manual').value = '';
    scheduleCalcUpdate();
}

let _calcTimer = null;
function scheduleCalcUpdate(){
    clearTimeout(_calcTimer);
    _calcTimer = setTimeout(runCalcUpdate, 250);
}

function fmtNum(n){
    return parseFloat(n).toLocaleString(undefined, {minimumFractionDigits:0, maximumFractionDigits:2});
}

// null/undefined limit -> not tracked, no styling. At-or-past the limit -> red. Exactly
// one below -> amber. Only meaningful for the three count-based limits (trades today/
// week, losses today) — see renderCalcStatus() for how Daily P&L, a dollar figure, gets
// its own (separately documented) threshold-based styling instead.
function limitStyle(count, limit){
    if (limit === null || limit === undefined) return '';
    if (count >= limit) return 'color:var(--red);font-weight:700';
    if (count === limit - 1) return 'color:var(--orange)';
    return '';
}

function renderCalcStatus(status){
    const L = status.limits;
    const dayEl = document.getElementById('cs-trades-day');
    dayEl.textContent = `Today ${status.trades_today}/${L.max_trades_day ?? '—'}`;
    dayEl.style.cssText = limitStyle(status.trades_today, L.max_trades_day);

    const weekEl = document.getElementById('cs-trades-week');
    weekEl.textContent = `Week ${status.trades_week}/${L.max_trades_week ?? '—'}`;
    weekEl.style.cssText = limitStyle(status.trades_week, L.max_trades_week);

    const lossEl = document.getElementById('cs-losses-day');
    lossEl.textContent = `Losses today ${status.losses_today}/${L.max_losses_day ?? '—'}`;
    lossEl.style.cssText = limitStyle(status.losses_today, L.max_losses_day);

    // Daily P&L is a dollar figure, not a count, so "one below the limit" doesn't apply
    // literally — red once the loss reaches the configured daily_loss_usd threshold,
    // amber inside the last 20% of room before it. A derived interpretation, not a
    // formula the briefing specified; documented here and in CLAUDE.md for that reason.
    const pnlEl = document.getElementById('cs-daily-pnl');
    pnlEl.textContent = `Daily P&L ${fmt(status.daily_pnl)}`;
    let pnlStyle = '';
    if (L.daily_loss_usd !== null) {
        if (status.daily_pnl <= -L.daily_loss_usd) pnlStyle = 'color:var(--red);font-weight:700';
        else if (status.daily_pnl <= -0.8 * L.daily_loss_usd) pnlStyle = 'color:var(--orange)';
    }
    pnlEl.style.cssText = pnlStyle;

    const stopEl = document.getElementById('calc-status-stop');
    const normalEl = document.getElementById('calc-status-normal');
    if (status.stopped) {
        stopEl.textContent = `STOP — ${status.reason}`;
        stopEl.style.display = 'block';
        normalEl.style.display = 'none';
    } else {
        stopEl.style.display = 'none';
        normalEl.style.display = 'flex';
    }
}

// v3.17.1 §3 — always rendered, including during a STOP: this is exactly what
// margin_in_use above sums, so a trader can see WHY available margin is what it is, not
// just the total. No positions -> a plain "no open positions" line, not an empty card.
function renderOpenPositions(positions, emptyText){
    const wrap = document.getElementById('calc-open-positions');
    if (!positions || !positions.length) {
        wrap.innerHTML = `<div style="color:var(--text3);font-size:12px;padding:8px 0">${emptyText || 'No open positions.'}</div>`;
        return;
    }
    wrap.innerHTML = `<div style="display:flex;flex-direction:column;gap:6px">` + positions.map(p => {
        const dirColor = p.direction === 'Long' ? 'var(--green)' : 'var(--red)';
        const margin = p.planned_margin != null ? '$' + p.planned_margin.toFixed(2) : '—';
        return `<div style="display:flex;justify-content:space-between;align-items:center;background:var(--bg3);border-radius:6px;padding:8px 12px;font-size:12px">
            <span><span style="color:${dirColor};font-weight:600">${p.direction}</span> ${p.pair} <span style="color:var(--text3)">— ${p.trade_date}</span></span>
            <span style="font-family:var(--font-head)">${margin}</span>
        </div>`;
    }).join('') + `</div>`;
}

// Replaces the three hardcoded Recovery/Normal/Passing cards — those showed a ladder that
// didn't match this challenge's real one (see CLAUDE.md v3.17.0). Rendered straight from
// risk_ladder_tiers via get_risk_status; the current tier (matching today's balance) is
// highlighted, nothing else is inferred.
function renderLadderTiers(tiers, emptyText){
    const wrap = document.getElementById('calc-ladder-tiers');
    if (!tiers || !tiers.length) {
        wrap.innerHTML = `<div style="color:var(--text3);font-size:12px;padding:8px 0">${emptyText || 'No ladder configured for this challenge yet — set one in Edit Challenge → Risk Ladder, or enter Risk % manually below.'}</div>`;
        return;
    }
    wrap.innerHTML = tiers.map(t => {
        const range = t.upper_balance === null ? `$${fmtNum(t.lower_balance)}+` : `$${fmtNum(t.lower_balance)}–$${fmtNum(t.upper_balance)}`;
        return `<div style="background:${t.is_current?'var(--blue)':'var(--bg3)'};color:${t.is_current?'#fff':'var(--text)'};border-radius:8px;padding:12px;text-align:center">
            <div style="font-size:10px;text-transform:uppercase;letter-spacing:1px;margin-bottom:6px;opacity:0.85">${range}</div>
            <div style="font-family:var(--font-head);font-size:18px">${t.risk_pct}%</div>
            ${t.is_current ? '<div style="font-size:10px;margin-top:4px;opacity:0.9">← Current tier</div>' : ''}
        </div>`;
    }).join('');
}

function renderCalcOutputs(r){
    const el = document.getElementById('calc-results-inner');
    if (!r) {
        el.innerHTML = '<div style="color:var(--text3);text-align:center;padding:30px 0">Enter a stop loss % to see position sizing</div>';
        return;
    }
    if (r.margin_ok === false) {
        el.innerHTML = `<div style="color:var(--red);font-family:var(--font-head);font-size:16px;text-align:center;padding:20px 0">
            STOP — not enough margin
            <div style="font-size:12px;color:var(--text3);font-family:var(--font-body);margin-top:6px">Needed $${r.margin_usd.toFixed(2)} vs. available $${r.available_margin.toFixed(2)}</div>
        </div>`;
        return;
    }
    el.innerHTML = `
        <div style="margin-bottom:12px"><div style="font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px">Risk${(r.risk_pct_source==='manual'||r.risk_pct_source==='flat')?` <span style="color:var(--orange)">(${r.risk_pct_source==='flat'?'flat %':'manual %'})</span>`:''}</div><div style="font-family:var(--font-head);font-size:28px;color:var(--red)">${r.risk_usd!=null?'$'+r.risk_usd.toFixed(2):'—'}</div></div>
        <div style="height:1px;background:var(--border);margin:12px 0"></div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;text-align:left">
            <div style="background:var(--bg3);border-radius:8px;padding:12px"><div style="font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px">Position</div><div style="font-family:var(--font-head);font-size:20px;color:var(--green)">${r.position_usd!=null?'$'+r.position_usd.toFixed(2):'—'}</div></div>
            <div style="background:var(--bg3);border-radius:8px;padding:12px"><div style="font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px">Margin</div><div style="font-family:var(--font-head);font-size:20px;color:var(--orange)">${r.margin_usd!=null?'$'+r.margin_usd.toFixed(2):'—'}</div></div>
            ${r.quantity!=null?`<div style="background:var(--bg3);border-radius:8px;padding:12px"><div style="font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px">Quantity</div><div style="font-family:var(--font-head);font-size:20px;color:var(--blue2)">${r.quantity}</div></div>`:''}
            <div style="background:var(--bg3);border-radius:8px;padding:12px"><div style="font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px">Available Margin</div><div style="font-family:var(--font-head);font-size:20px">$${r.available_margin.toFixed(2)}</div></div>
            <div style="background:var(--bg3);border-radius:8px;padding:12px"><div style="font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px">Room to Fail</div><div style="font-family:var(--font-head);font-size:20px">${r.room_usd!=null?'$'+r.room_usd.toFixed(2):'—'}</div></div>
            <div style="background:var(--bg3);border-radius:8px;padding:12px"><div style="font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px">Stops to Fail</div><div style="font-family:var(--font-head);font-size:20px;color:var(--purple)">${r.stops_to_fail!=null?r.stops_to_fail:'—'}</div></div>
        </div>
        ${r.margin_usd!=null?`<button class="btn btn-success" style="width:100%;margin-top:14px" onclick="useCalcMarginInTradeForm(${r.margin_usd})">Use in Trade Form →</button>`:''}
    `;
}

// v3.17.0 — hands the computed margin_usd off to the trade form as a one-shot
// sessionStorage value; openTradeModal() (js/trades.js) picks it up for a brand-new trade
// only, never for an edit. Navigates straight to a fresh Add Trade — the user already
// sized this deliberately here, so re-running the pre-trade checklist gate adds a step
// without adding information the gate itself would ever reject on.
function useCalcMarginInTradeForm(marginUsd){
    sessionStorage.setItem('fc_pending_planned_margin', marginUsd.toFixed(2));
    showPage('trades');
    openTradeModal();
}

// v3.32.0 — Custom capital has no challenge/trades/trade-limits behind it at all, so the
// header strip and open-positions panel (both always-visible pieces per v3.17.1 §3) show
// placeholders instead of stale numbers from whatever challenge was selected before.
function renderCalcCustomPlaceholders(){
    document.getElementById('cs-trades-day').textContent = 'Today —';
    document.getElementById('cs-trades-day').style.cssText = '';
    document.getElementById('cs-trades-week').textContent = 'Week —';
    document.getElementById('cs-trades-week').style.cssText = '';
    document.getElementById('cs-losses-day').textContent = 'Losses today —';
    document.getElementById('cs-losses-day').style.cssText = '';
    document.getElementById('cs-daily-pnl').textContent = 'Daily P&L —';
    document.getElementById('cs-daily-pnl').style.cssText = '';
    document.getElementById('calc-status-stop').style.display = 'none';
    document.getElementById('calc-status-normal').style.display = 'flex';
    renderOpenPositions([], 'No open positions — Custom capital has no linked challenge.');
}

// v3.32.0 — custom_risk_preview handles both the always-visible status figures (balance/
// risk %/margin-in-use/available-margin/ladder tiers, computed even with no stop % typed
// yet) and the stop%-dependent sizing outputs, in one call — there's no separate
// get_risk_status equivalent for a capital with no real challenge_id behind it.
// v3.33.0 — Risk % now comes entirely from the typed ladder/flat % below the capital
// inputs, never from a real challenge's own ladder (see CLAUDE.md v3.33.0 for why).
async function runCustomCalcUpdate(){
    renderCalcCustomPlaceholders();

    const capitalInput = document.getElementById('calc-custom-capital');
    const capitalRaw = capitalInput.value;
    const capital = parseFloat(capitalRaw);
    const valid = capitalRaw !== '' && !isNaN(capital) && capital > 0;
    document.getElementById('calc-custom-capital-hint').style.display = valid ? 'none' : 'block';
    const ladderHint = document.getElementById('calc-custom-ladder-hint');

    if (!valid) {
        document.getElementById('calc-balance-display').textContent = '—';
        document.getElementById('calc-balance-day-start-display').textContent = 'Start of day (tier basis): —';
        document.getElementById('calc-margin-in-use-display').textContent = '—';
        document.getElementById('calc-available-margin-display').textContent = '—';
        document.getElementById('calc-risk-pct-label').textContent = 'Risk %';
        document.getElementById('calc-risk-pct-display').textContent = '—';
        document.getElementById('calc-risk-pct-display').style.display = 'block';
        ladderHint.style.display = 'none';
        renderLadderTiers([], CALC_CUSTOM_LADDER_EMPTY_TEXT);
        renderCalcOutputs(null);
        return;
    }

    localStorage.setItem(CALC_CUSTOM_CAPITAL_KEY, capitalRaw);
    const flatRiskRaw = document.getElementById('calc-custom-flat-risk').value;
    try { localStorage.setItem(CALC_CUSTOM_FLAT_RISK_KEY, flatRiskRaw); } catch (e) { /* ignore -- flat % just won't persist across reloads */ }
    saveCalcCustomLadderToStorage();

    // Only fully-filled rows are sent — normalizeCustomLadder() (helpers.php) still
    // re-validates everything server-side, this just skips a row the trader hasn't
    // finished typing yet.
    const ladderPayload = _calcCustomLadderRows
        .filter(r => r.from !== '' && r.risk_pct !== '' && !isNaN(parseFloat(r.from)) && !isNaN(parseFloat(r.risk_pct)))
        .map(r => ({from: parseFloat(r.from), risk_pct: parseFloat(r.risk_pct)}));

    const payload = {
        capital: capitalRaw,
        margin_in_use: document.getElementById('calc-custom-margin-in-use').value,
        max_drawdown: document.getElementById('calc-custom-max-drawdown').value,
        stop_pct: document.getElementById('calc-stop-pct').value,
        leverage: document.getElementById('calc-leverage').value,
        entry: document.getElementById('calc-entry').value,
        flat_risk_pct: flatRiskRaw,
        ladder: ladderPayload,
    };
    const r = await api('custom_risk_preview', 'POST', payload);
    if (!r || r.error) { renderCalcOutputs(null); return; }

    document.getElementById('calc-balance-display').textContent = '$' + capital.toFixed(2);
    document.getElementById('calc-balance-day-start-display').textContent = 'Start of day (tier basis): $' + capital.toFixed(2);
    document.getElementById('calc-margin-in-use-display').textContent = '$' + r.margin_in_use.toFixed(2);
    document.getElementById('calc-available-margin-display').textContent = '$' + r.available_margin.toFixed(2);

    document.getElementById('calc-risk-pct-label').textContent = r.risk_pct_source === 'flat' ? 'Risk % (flat)' : (r.risk_pct_source === 'ladder' ? 'Risk % (ladder, auto)' : 'Risk %');
    document.getElementById('calc-risk-pct-display').style.display = 'block';
    document.getElementById('calc-risk-pct-display').textContent = r.risk_pct != null ? r.risk_pct + '%' : '—';
    renderLadderTiers(r.ladder_tiers, CALC_CUSTOM_LADDER_EMPTY_TEXT);

    // Combines the "no risk source at all" hint with any non-blocking server-side
    // validation warnings (out-of-range %, auto-fixed $0 floor, etc.) in one place.
    const hints = [];
    if (r.risk_pct == null) hints.push('Add a risk % or ladder');
    if (r.warnings && r.warnings.length) hints.push(...r.warnings);
    if (hints.length) {
        ladderHint.textContent = hints.join(' • ');
        ladderHint.style.color = r.risk_pct == null ? 'var(--text3)' : 'var(--orange)';
        ladderHint.style.display = 'block';
    } else {
        ladderHint.style.display = 'none';
    }

    const stopPct = document.getElementById('calc-stop-pct').value;
    if (!stopPct || parseFloat(stopPct) <= 0) { renderCalcOutputs(null); return; }

    renderCalcOutputs(r);
}

async function runCalcUpdate(){
    const challengeId = document.getElementById('calc-challenge').value;
    if (!challengeId) return;
    if (challengeId === CALC_CUSTOM_VALUE) { await runCustomCalcUpdate(); return; }

    const status = await api('get_risk_status&challenge_id=' + challengeId);
    if (!status || status.error) return;

    // v3.17.1 §3 — these five stay visible in every state, STOP included: status strip,
    // ladder tiers/Risk Rules panel, balance, risk %, margin in use, available margin,
    // and the open-positions list. Nothing below this point touches any of them again.
    renderCalcStatus(status);
    renderLadderTiers(status.ladder_tiers);
    renderOpenPositions(status.open_positions);
    // v3.22.0 — status.balance is now the live current balance (challengeBalance() with
    // no date filter, same figure the sidebar shows); status.balance_at_day_start is kept
    // only as the ladder's own tier basis, shown as a small secondary line so it's never
    // mistaken for the trader's actual balance. See CalculatorController::getRiskStatus()
    // for why these have to be two different numbers.
    document.getElementById('calc-balance-display').textContent = '$' + status.balance.toFixed(2);
    document.getElementById('calc-balance-day-start-display').textContent = 'Start of day (tier basis): $' + status.balance_at_day_start.toFixed(2);
    document.getElementById('calc-margin-in-use-display').textContent = '$' + status.margin_in_use.toFixed(2);
    document.getElementById('calc-available-margin-display').textContent = '$' + status.available_margin.toFixed(2);

    // v3.27.2 — fallback: a challenge with zero active risk_ladder_tiers rows (every
    // challenge except Bitfunded Altcoin, until its own ladder is set) showed "—" here
    // and left every sizing output blank forever. Swap the auto display for a clearly-
    // labelled editable input instead of leaving the trader stuck. A real ladder tier
    // always takes priority — the manual input only appears when there genuinely is none.
    const noLadder = !status.ladder_tiers || !status.ladder_tiers.length;
    const currentTier = (status.ladder_tiers || []).find(t => t.is_current);
    document.getElementById('calc-risk-pct-label').textContent = noLadder ? 'Risk %' : 'Risk % (ladder, auto)';
    document.getElementById('calc-risk-pct-display').style.display = noLadder ? 'none' : 'block';
    document.getElementById('calc-risk-pct-manual-wrap').style.display = noLadder ? 'block' : 'none';
    document.getElementById('calc-risk-pct-display').textContent = currentTier ? currentTier.risk_pct + '%' : '—';

    // §3/§5: any limit reached hides only the stop%-dependent sizing numbers (risk,
    // position, margin, quantity) and "Use in Trade Form →" — everything rendered above
    // this point stays visible. Distinct from the §2 margin-only STOP (rendered inside
    // renderCalcOutputs() via margin_ok): a trade-limits stop is about whether a NEW
    // trade can be logged at all today, not about this specific trade's sizing.
    if (status.stopped) {
        document.getElementById('calc-results-inner').innerHTML =
            `<div style="color:var(--red);font-family:var(--font-head);font-size:14px;text-align:center;padding:30px 0">STOP — ${status.reason}</div>`;
        return;
    }

    const stopPct = document.getElementById('calc-stop-pct').value;
    if (!stopPct || parseFloat(stopPct) <= 0) {
        renderCalcOutputs(null);
        return;
    }

    const leverage = document.getElementById('calc-leverage').value;
    const entry = document.getElementById('calc-entry').value;
    const payload = { challenge_id: challengeId, stop_pct: stopPct, leverage, entry };
    if (noLadder) payload.manual_risk_pct = document.getElementById('calc-risk-pct-manual').value;
    const r = await api('auto_risk_preview', 'POST', payload);
    if (!r || r.error) { renderCalcOutputs(null); return; }
    renderCalcOutputs(r);
}
