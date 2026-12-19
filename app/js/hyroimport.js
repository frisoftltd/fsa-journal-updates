/**
 * FundedControl — HyroTrader Paste Importer page.
 * Preview writes nothing; confirm re-sends the same pasted text plus one decision per row.
 * Only the decision keys (match/insert/skip) go up with the paste, never trade values.
 */

let hyRows = [];
let hyDecisions = {};
let hyStale = false;

async function loadHyroImport() {
    document.getElementById('hy-error').style.display = 'none';
    document.getElementById('hy-preview-result').style.display = 'none';
    document.getElementById('hy-confirm-result').style.display = 'none';
    hyRows = []; hyDecisions = {}; hyStale = false;
    hyUpdateConfirm();

    const challenges = allChallenges && allChallenges.length ? allChallenges : await api('get_challenges');
    allChallenges = challenges;
    const isHyro = ch => /hyro/i.test(ch.prop_firm || '');
    const pick = challenges.find(c => isHyro(c) && c.is_active == 1) || challenges.find(isHyro) || challenges.find(c => c.is_active == 1);
    document.getElementById('hy-challenge-select').innerHTML = challenges.map(ch =>
        `<option value="${ch.id}" ${pick && pick.id == ch.id ? 'selected' : ''}>${escapeHtml(ch.name)}${ch.prop_firm ? ' — ' + escapeHtml(ch.prop_firm) : ''}</option>`
    ).join('');

    if (!loadHyroImport._wired) {
        loadHyroImport._wired = true;
        ['hy-challenge-select', 'hy-source-tz', 'hy-trade-history', 'hy-order-history', 'hy-details', 'hy-positions'].forEach(id => {
            const el = document.getElementById(id);
            el.addEventListener('input', hyMarkStale);
            el.addEventListener('change', hyMarkStale);
        });
    }
}

function hyShowError(msg) {
    document.getElementById('hy-confirm-result').style.display = 'none';
    const box = document.getElementById('hy-error');
    box.style.display = 'block';
    document.getElementById('hy-error-text').textContent = msg;
    hyUpdateConfirm();
}

function hyPayload() {
    return {
        challenge_id: document.getElementById('hy-challenge-select').value,
        source_tz: document.getElementById('hy-source-tz').value.trim() || 'Africa/Kigali',
        trade_history: document.getElementById('hy-trade-history').value,
        order_history: document.getElementById('hy-order-history').value,
        details: document.getElementById('hy-details').value,
        positions: document.getElementById('hy-positions').value,
    };
}

function hyMarkStale() {
    if (!hyRows.length || hyStale) return;
    hyStale = true;
    hyUpdateConfirm();
}

function hyNum(n, dp = 2) { return n === null || n === undefined ? '—' : Number(n).toFixed(dp); }
function hyMoney(n) { return n === null || n === undefined ? '—' : fmt(n); }
function hyTime(local, utc, tz) {
    if (!local) return '—';
    return `${escapeHtml(local)} <span class="hy-note">${escapeHtml(tz)}</span> → <strong>${escapeHtml(utc)}</strong> <span class="hy-note">UTC</span>`;
}

const HY_STATUS = {
    candidate:          { label: 'one match found',        color: 'var(--blue2)' },
    ambiguous:          { label: 'several matches — choose', color: 'var(--orange)' },
    new:                { label: 'no match — new trade',   color: 'var(--green)' },
    possible_duplicate: { label: 'possible duplicate',     color: 'var(--orange)' },
    already_imported:   { label: 'already imported',       color: 'var(--text3)' },
    flagged:            { label: 'cannot be imported',     color: 'var(--red)' },
};

function hyNeedsChoice(row) { return ['candidate', 'ambiguous', 'new', 'possible_duplicate'].includes(row.status); }

async function hyPreview() {
    document.getElementById('hy-error').style.display = 'none';
    if (!document.getElementById('hy-trade-history').value.trim()) { hyShowError('Paste Hyro\'s Trade History first.'); return; }
    const r = await api('preview_hyro_import', 'POST', hyPayload());
    if (r.error) { hyShowError(r.error); return; }

    hyRows = r.rows;
    hyDecisions = {};
    hyStale = false;
    hyRows.forEach((row, i) => {
        // One clean candidate is pre-selected; it still needs the Confirm click.
        if (row.status === 'candidate' && row.candidates.length === 1 && !row.candidates[0].sign_reason) {
            hyDecisions[i] = { action: 'match', trade_id: row.candidates[0].id };
        }
    });
    hyRenderPreview(r);
    document.getElementById('hy-preview-result').style.display = 'block';
    document.getElementById('hy-confirm-result').style.display = 'none';
    hyUpdateConfirm();
}

function hyRenderPreview(r) {
    const c = r.counts;
    const part = (n, label, color) => n ? `<span style="color:${color}">${n} ${label}</span><br>` : '';
    document.getElementById('hy-summary').innerHTML =
        `Found ${c.total} closed trade${c.total == 1 ? '' : 's'} (source timezone ${escapeHtml(r.source_tz)})<br>` +
        part(c.candidate, 'with one matching open trade', 'var(--blue2)') +
        part(c.ambiguous, 'with several matching open trades — you choose', 'var(--orange)') +
        part(c.new, 'with no match — can be added as new', 'var(--green)') +
        part(c.possible_duplicate, 'possible duplicate(s) — you choose', 'var(--orange)') +
        part(c.already_imported, 'already imported — nothing to do', 'var(--text3)') +
        part(c.flagged, 'cannot be imported — see the reason on the row', 'var(--red)') +
        (r.skipped_open_positions ? `<span style="color:var(--text3)">${r.skipped_open_positions} open position${r.skipped_open_positions == 1 ? '' : 's'} in the Positions paste skipped</span>` : '');
    document.getElementById('hy-warnings').innerHTML = (r.warnings || []).map(w => '⚠ ' + escapeHtml(w)).join('<br>');
    document.getElementById('hy-rows').innerHTML = r.rows.map((row, i) => hyRenderRow(row, i, r.source_tz)).join('');
}

function hyRenderRow(row, i, tz) {
    const st = HY_STATUS[row.status] || { label: row.status, color: 'var(--text3)' };
    const dirColor = row.direction === 'Long' ? 'var(--green)' : 'var(--red)';
    const result = row.result === 'Win' ? 'var(--green)' : (row.result === 'Loss' ? 'var(--red)' : 'var(--text2)');
    let h = `<div class="card hy-row" id="hy-row-${i}" style="border-left:3px solid ${st.color}">
        <div><strong>${escapeHtml(row.symbol)}</strong> <span style="color:${dirColor}">${escapeHtml(row.direction)}</span>
        <span class="hy-note">qty ${escapeHtml(row.qty)}</span><span class="hy-badge" style="color:${st.color}">${st.label}</span></div>
        <dl class="hy-grid">
          <dt>Opened</dt><dd>${hyTime(row.time_in_local, row.time_in_utc, tz)}</dd>
          <dt>Closed</dt><dd>${hyTime(row.time_out_local, row.time_out_utc, tz)}</dd>
          <dt>Trade date</dt><dd>${escapeHtml(row.trade_date)} <span class="hy-note">(Kigali open date, used only for a new row)</span></dd>
          <dt>Entry → exit</dt><dd>${escapeHtml(row.entry_price)} → ${escapeHtml(row.exit_price)}</dd>
          <dt>Gross / fees / funding</dt><dd>${hyMoney(row.pnl)} / ${hyMoney(row.fees)} / ${hyMoney(row.funding)}</dd>
          <dt>Net P&amp;L</dt><dd style="color:${result}"><strong>${hyMoney(row.net_pnl)}</strong> ${escapeHtml(row.result)}</dd>
          <dt>Exit reason</dt><dd>${row.exit_reason ? escapeHtml(row.exit_reason) : '<span class="hy-note">unknown (paste Order History)</span>'}</dd>
          <dt>Identity</dt><dd>${row.external_id_kind === 'order_id' ? 'closing order ID' : 'synthetic key (no Details pasted)'}</dd>
        </dl>`;

    (row.flags || []).forEach(f => { h += `<div style="color:var(--red);font-size:12px">✕ ${escapeHtml(f)}</div>`; });
    (row.warnings || []).forEach(w => { h += `<div style="color:var(--text3);font-size:12px">ℹ ${escapeHtml(w)}</div>`; });

    if (row.status === 'already_imported') {
        h += `<div class="hy-choices" style="color:var(--text2)">Already imported as trade #${row.existing_trade_id} — nothing will be written.` +
            (row.upgrade_external_id ? ` Its stored key will be upgraded to this paste's real order ID on confirm.` : '') + `</div>`;
    } else if (row.status === 'flagged') {
        h += `<div class="hy-choices" style="color:var(--red)">Not imported. Fix the paste (usually paste the Details panel too) and preview again.</div>`;
    } else if (hyNeedsChoice(row)) {
        h += `<div class="hy-choices">`;
        if (row.status === 'possible_duplicate') {
            h += `<div style="color:var(--orange);margin-bottom:6px">This looks like trade${row.possible_duplicate_ids.length > 1 ? 's' : ''} ` +
                row.possible_duplicate_ids.map(id => '#' + id).join(', ') + ` (same symbol, side, size, prices and close minute). Nothing is merged automatically.</div>`;
        }
        (row.candidates || []).forEach(cand => {
            const bad = !!cand.sign_reason;
            h += hyChoice(i, 'match:' + cand.id, bad,
                `Match your open trade <strong>#${cand.id}</strong> — ${escapeHtml(cand.trade_date)}, entry ${hyNum(cand.entry_price, 6)} (${hyNum(cand.entry_diff_pct, 4)}% off), ` +
                `stop ${cand.stop_loss === null ? 'none' : hyNum(cand.stop_loss, 6)}, R ${cand.r_multiple === null ? '—' : hyNum(cand.r_multiple, 2)}` +
                (cand.contested ? ` <span style="color:var(--orange)">· also a candidate for another row</span>` : '') +
                (bad ? `<br><span style="color:var(--red)">Blocked: ${escapeHtml(cand.sign_reason)}</span>` : '') +
                `<br><span class="hy-note">Fills in exit, size, P&amp;L, fees, times and exit reason. Stop, target, strategy, notes and trade date stay yours.</span>`);
        });
        const blocked = !!row.sign_reason;
        h += hyChoice(i, 'insert', blocked,
            (row.status === 'possible_duplicate' ? 'Insert as a separate new trade (it really is a different trade)' : 'Insert as a new trade') +
            ` — stop and target left empty` + (blocked ? `<br><span style="color:var(--red)">Blocked: ${escapeHtml(row.sign_reason)}</span>` : ''));
        h += hyChoice(i, 'skip', false, 'Skip this row');
        if ((row.unmatchable_open_trade_ids || []).length) {
            h += `<div class="hy-note" style="margin-top:6px">Open trade${row.unmatchable_open_trade_ids.length > 1 ? 's' : ''} ` +
                row.unmatchable_open_trade_ids.map(id => '#' + id).join(', ') + ` have no entry price, so they can't be matched automatically.</div>`;
        }
        h += `</div>`;
    }
    return h + `</div>`;
}

function hyChoice(i, value, disabled, labelHtml) {
    const d = hyDecisions[i];
    const cur = d ? (d.action === 'match' ? 'match:' + d.trade_id : d.action) : null;
    return `<label class="hy-choice${disabled ? ' disabled' : ''}">
        <input type="radio" name="hy-dec-${i}" value="${value}" ${cur === value ? 'checked' : ''} ${disabled ? 'disabled' : ''} onchange="hySetDecision(${i}, this.value)">
        <span>${labelHtml}</span></label>`;
}

function hySetDecision(i, value) {
    if (value.startsWith('match:')) hyDecisions[i] = { action: 'match', trade_id: parseInt(value.slice(6), 10) };
    else hyDecisions[i] = { action: value };
    hyUpdateConfirm();
}

function hyUpdateConfirm() {
    const btn = document.getElementById('hy-confirm-btn');
    const hint = document.getElementById('hy-confirm-hint');
    if (!btn) return;
    if (!hyRows.length) { btn.disabled = true; hint.textContent = ''; return; }
    if (hyStale) { btn.disabled = true; hint.textContent = 'The paste or settings changed since the preview — preview again before confirming.'; return; }
    const need = hyRows.map((r, i) => [r, i]).filter(([r]) => hyNeedsChoice(r));
    const open = need.filter(([, i]) => !hyDecisions[i]).length;
    const upgrades = hyRows.filter(r => r.status === 'already_imported' && r.upgrade_external_id).length;
    if (open) { btn.disabled = true; hint.textContent = `${open} row${open == 1 ? '' : 's'} still need a choice (match, insert new, or skip).`; return; }
    if (!need.length && !upgrades) { btn.disabled = true; hint.textContent = 'Nothing to import from this paste.'; return; }
    btn.disabled = false;
    const n = k => Object.values(hyDecisions).filter(d => d.action === k).length;
    hint.textContent = `Ready: ${n('match')} match, ${n('insert')} new, ${n('skip')} skipped` + (upgrades ? `, ${upgrades} key upgrade${upgrades == 1 ? '' : 's'}` : '') + '.';
}

async function hyConfirm() {
    const n = k => Object.values(hyDecisions).filter(d => d.action === k).length;
    if (!confirm(`Apply this import?\n\n${n('match')} matched (execution data filled in on your existing trades)\n${n('insert')} added as new\n${n('skip')} skipped\n\n` +
        'Your stop, target, strategy, notes and journal are not changed. Everything is saved together or not at all.')) return;
    document.getElementById('hy-error').style.display = 'none';
    document.getElementById('hy-confirm-btn').disabled = true;

    const decisions = {};
    hyRows.forEach((row, i) => { if (hyDecisions[i]) decisions[row.key] = hyDecisions[i]; });
    const r = await api('confirm_hyro_import', 'POST', { ...hyPayload(), decisions });
    if (r.error) { hyShowError(r.error); hyUpdateConfirm(); return; }

    const line = (v, label, color) => v ? `<span style="color:${color}">${v} ${label}</span><br>` : '';
    document.getElementById('hy-confirm-summary').innerHTML =
        line(r.inserted, 'inserted', 'var(--green)') + line(r.matched, 'matched', 'var(--blue2)') +
        line(r.upgraded, 'key upgraded', 'var(--text2)') + line(r.already_imported, 'already imported', 'var(--text3)') +
        line(r.skipped, 'skipped', 'var(--text3)') + line(r.no_decision, 'left without a decision', 'var(--text3)') +
        (r.flagged_for_review && r.flagged_for_review.length
            ? `<br><strong style="color:var(--orange)">Not written — needs review:</strong><br>` + r.flagged_for_review.map(f => `<span style="color:var(--orange)">${escapeHtml(f)}</span>`).join('<br>')
            : '');
    document.getElementById('hy-confirm-result').style.display = 'block';
    document.getElementById('hy-preview-result').style.display = 'none';
    hyRows = []; hyDecisions = {};
    hyUpdateConfirm();
    loadDashboard();
}
