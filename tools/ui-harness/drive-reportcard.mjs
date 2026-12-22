// Report Card session timer, autosave and finalize UI. Standalone like drive-screenshots.mjs: the real pages/reportcard.php markup
// and the real js/report-card.js run against an in-page stub API (the server rules are tested in app/tests/report_card_controller_test.php).
import { chromium } from 'playwright';
import { fileURLToPath } from 'url';
import path from 'path';
import fs from 'fs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const APP_ROOT = path.join(path.resolve(__dirname, '..', '..'), 'app');
const OUT_DIR = path.join(__dirname, 'out-reportcard');
fs.mkdirSync(OUT_DIR, { recursive: true });
const read = (...p) => fs.readFileSync(path.join(APP_ROOT, ...p), 'utf8');
const appJs = read('js', 'app.js');
const escStart = appJs.indexOf('function escapeHtml');
const escSrc = appJs.slice(escStart, appJs.indexOf('\n}\n', escStart) + 3);

const stub = `
const S = sessionStorage;
const __realNow = Date.now.bind(Date);
window.__base = +(S.getItem('base') || Date.parse('2026-12-22T08:30:00Z')); window.__rs = __realNow();
window.__clockErr = +(S.getItem('err') || 0);
window.__true = () => window.__base + (__realNow() - window.__rs);
window.__setTrue = (iso) => { window.__base = Date.parse(iso); window.__rs = __realNow(); S.setItem('base', window.__base); };
window.__setErr = (ms) => { window.__clockErr = ms; S.setItem('err', ms); };
Date.now = () => window.__true() + window.__clockErr;
${escSrc}
window.__toasts = []; window.__saves = []; window.__beeps = 0; window.__saveDelay = 0; window.__confirms = [];
function toast(m, t){ window.__toasts.push([m, t || '']); }
window.confirm = (m) => { window.__confirms.push(m); return window.__confirmAnswer !== false; };
window.AudioContext = class { constructor(){ this.currentTime = 0; this.destination = {}; } createOscillator(){ window.__beeps++; return { frequency:{}, connect(){}, start(){}, stop(){} }; } createGain(){ return { gain:{}, connect(){} }; } };
var currentUser = {id: 7}; var charts = {}; window.Chart = class { constructor(){} };
function destroyCharts(){} function chartOpts(){return {};} function fmt(n){return String(n);} function resultBadge(r){return r;} function pnlCls(){return '';}
const fmtTs = (ms) => new Date(ms).toISOString().slice(0, 19).replace('T', ' ');
function win(date, s, e) { return [date + ' ' + s, date + ' ' + e]; }
function mkBlocks(date) {
  const d = [[1,'Prep','06:00:00','07:00:00','08:00','09:00'],[2,'London','07:00:00','11:00:00','09:00','13:00'],[3,'NY open','12:00:00','15:00:00','14:00','17:00'],[4,'Review','19:00:00','19:30:00','21:00','21:30']];
  return d.map(([id,label,s,e,sl,el]) => { const [ws,we] = win(date, s, e); return {id: id + (date.endsWith('21') ? 10 : 0), label, start_utc:s, end_utc:e, start_local:sl, end_local:el, window_start_utc:ws, window_end_utc:we, market_session:'none', grade:null, started_at:null, ended_at:null, overlaps:false, trades:[], playbook_only:0, in_my_favor:0, sizing:null, comments:null}; });
}
const preview = { formula_version:1, weights:{blocks:50,mantras:20,discipline:20,adherence:10}, bands:{A:90,B:75,C:60,D:45}, score:82, grade:'B',
  components:{blocks:{applies:true,weight:50,effective_weight:50,fraction:0.9,points:45,note:'4 graded block(s)'},mantras:{applies:true,weight:20,effective_weight:20,fraction:1,points:20,note:'2 of 2 ticked'},discipline:{applies:true,weight:20,effective_weight:20,fraction:0.75,points:15,note:'1 trade(s) outside every block'},adherence:{applies:false,weight:10,effective_weight:0,fraction:0,points:0,note:'timer not used'}} };
function seed() {
  const mk = (date, status, extra) => Object.assign({id: +date.slice(-2), card_date: date, status, locked: status === 'complete', migration_pending:false, overall_grade:null, pnl:null, pnl_auto:null, morning_temperature:null, sleep_quality:null,
    primary_goal:'', learned:'', changes_needed:'', easiest_money_trade:'', overview:'', wins:'', finalized_at:null, computed_score:null, computed_grade:null, alignment_rule_score:null, grade_snapshot:null, grade_preview:null, alignment_preview:null,
    blocks: mkBlocks(date), mantras:[{id:1,text:'Wait for the close',checked:true}], tickers:[], unassigned_trades:[], trade_count_guard:null, timezone:'Africa/Kigali', today_kigali:'2026-12-22'}, extra);
  return { '2026-12-22': mk('2026-12-22', 'draft', {grade_preview: preview, alignment_preview:{score:67,trades:3,trades_in_blocks:2,guard_exceeded:false}}),
           '2026-12-21': mk('2026-12-21', 'draft', {grade_preview: preview, alignment_preview:{score:null,trades:0,trades_in_blocks:0,guard_exceeded:false}}),
           '2026-12-20': mk('2026-12-20', 'complete', {overall_grade:'D', primary_goal:'g', finalized_at:'2026-12-20 20:00:00', grade_snapshot: Object.assign({computed_at:'2026-12-20 20:00:00', alignment:{score:80}}, preview), computed_grade:'B', computed_score:82}),
           '2026-12-19': mk('2026-12-19', 'complete', {overall_grade:'B', primary_goal:'g'}) };
}
function srv() { const j = S.getItem('srv'); if (j) return JSON.parse(j); const s = seed(); S.setItem('srv', JSON.stringify(s)); return s; }
function save(s) { S.setItem('srv', JSON.stringify(s)); }
function missingOf(c) { const m = []; if (!String(c.primary_goal || '').trim()) m.push('Primary goal'); c.blocks.forEach(b => { if (!b.grade) m.push('Grade for block "' + b.label + '" (' + b.start_local + '-' + b.end_local + ')'); }); return m; }
function out(c) { const x = JSON.parse(JSON.stringify(c)); x.server_now_ms = window.__true(); x.missing = x.locked ? [] : missingOf(x); return x; }
async function api(action, method, data) {
  const [name, qs] = action.split('&'); const s = srv(); const q = qs ? Object.fromEntries(new URLSearchParams(qs)) : {};
  const find = (id) => { for (const c of Object.values(s)) { const b = c.blocks.find(x => x.id === id); if (b) return [c, b]; } return [null, null]; };
  if (name === 'get_report_card') { if (!s[q.date]) { s[q.date] = JSON.parse(JSON.stringify(s['2026-12-22'])); s[q.date].card_date = q.date; save(s); } return out(s[q.date]); }
  if (name === 'get_report_card_templates' || name === 'get_ai_reviews') return [];
  if (name === 'save_report_card') {
    window.__saves.push(JSON.parse(JSON.stringify(data)));
    if (window.__saveDelay) await new Promise(r => setTimeout(r, window.__saveDelay));
    const c = s[data.card_date]; if (c.locked) return {error:'This card is finalized. Reopen it to edit.', locked:true};
    Object.assign(c, {overall_grade:data.overall_grade || null, primary_goal:data.primary_goal, overview:data.overview, learned:data.learned}); save(s); return out(c);
  }
  if (name === 'start_report_card_block') {
    const [c, b] = find(data.id); const now = window.__true();
    if (c.card_date !== '2026-12-22') return {error:"Start is only available on today's card."};
    if (now >= Date.parse(b.window_end_utc.replace(' ','T') + 'Z')) return {error:"This block's window has already ended."};
    const run = c.blocks.find(x => x.id !== b.id && x.started_at && !x.ended_at && now < Date.parse(x.window_end_utc.replace(' ','T') + 'Z'));
    if (run && !data.stop_current) return {error:'Another block is running.', running_block:{id:run.id,label:run.label}};
    if (run) run.ended_at = fmtTs(now);
    b.started_at = fmtTs(now); b.ended_at = null; save(s); return out(c);
  }
  if (name === 'stop_report_card_block') { const [c, b] = find(data.id); b.ended_at = fmtTs(Math.min(window.__true(), Date.parse(b.window_end_utc.replace(' ','T') + 'Z'))); save(s); return out(c); }
  if (name === 'finalize_report_card') { window.__fins = (window.__fins || 0) + 1;
    const c = Object.values(s).find(x => x.id === data.card_id); const m = missingOf(c); if (m.length) return {error:'The card is not complete yet.', missing:m};
    c.status = 'complete'; c.locked = true; c.finalized_at = fmtTs(window.__true()); c.grade_snapshot = Object.assign({computed_at:c.finalized_at, alignment:{score:67}}, preview); c.grade_preview = null; save(s); return out(c);
  }
  if (name === 'reopen_report_card') { const c = Object.values(s).find(x => x.id === data.card_id); c.status = 'draft'; c.locked = false; c.finalized_at = null; c.grade_snapshot = null; c.grade_preview = preview; save(s); return out(c); }
  if (name === 'toggle_report_card_mantra_check') return {success:true};
  if (name === 'get_report_card_history') return { streak: 2, cards: [
    { id: 1, card_date: '2026-12-22', status: 'complete', status_label: 'final', missing_hint: null, missing: [], effective_grade: 'B', effective_grade_source: 'manual', pnl: null, pnl_auto: 5, block_count: 4, alignment_score: null },
    { id: 2, card_date: '2026-12-21', status: 'draft', status_label: 'draft', missing_hint: '3 blocks ungraded', missing: ['Grade for block "London" (09:00-13:00)'], effective_grade: null, effective_grade_source: null, pnl: null, pnl_auto: 0, block_count: 4, alignment_score: null },
    { id: 3, card_date: '2026-12-20', status: 'draft', status_label: 'draft', missing_hint: 'no goal', missing: ['Primary goal'], effective_grade: null, effective_grade_source: null, pnl: null, pnl_auto: 0, block_count: 4, alignment_score: null },
    { id: 4, card_date: '2026-12-19', status: 'draft', status_label: 'empty', missing_hint: null, missing: ['Primary goal'], effective_grade: null, effective_grade_source: null, pnl: null, pnl_auto: 0, block_count: 4, alignment_score: null },
    { id: 5, card_date: '2026-12-18', status: 'draft', status_label: 'draft', missing_hint: 'ready to finalize', missing: [], effective_grade: null, effective_grade_source: null, pnl: null, pnl_auto: 0, block_count: 4, alignment_score: null }] };
  if (name === 'get_report_card_review') {
    (window.__reviews = window.__reviews || []).push(data); const c = Object.values(s).find(x => x.id === data.card_id);
    return { computed_from: 'Computed from your current data', card_date: c.card_date, locked: !!c.locked,
      summary: { grade_source: 'snapshot', score: 77, grade: 'B', manual_grade: 'D', alignment_rule: 67, trades: { with_time: 3, in_blocks: 2, outside: 1, no_entry_time: 1 } },
      went_well: [{ key: 'a', text: '3 of 4 blocks graded <b>bold</b>' }], needs_attention: [{ key: 'b', text: '1 trade outside every block' }], not_filled: [],
      compared: { dates: ['2026-12-21'], findings: [{ key: 't', text: 'Computed score 77 against 70' }] }, next_action: { key: 'loss_blocks', text: 'Review block "London"' }, notes: ['Grade comes from the snapshot'] };
  }
  return {success:true};
}
`;

const css = read('css', 'style.css');
const page_ = read('pages', 'reportcard.php');
const html = `<!DOCTYPE html><html><head><meta charset="utf-8"><style>${css}</style><style>.page{display:block!important}body{padding:16px}html{scroll-behavior:auto!important}</style></head><body>${page_}
<script>${stub}</script><script>${read('js', 'report-card.js')}</script></body></html>`;
fs.writeFileSync(path.join(OUT_DIR, 'fixture.html'), html);

let pass = 0, fail = 0;
function check(label, actual, expected) {
    const ok = JSON.stringify(actual) === JSON.stringify(expected);
    if (ok) { pass++; console.log(`  PASS: ${label}`); } else { fail++; console.log(`  FAIL: ${label} -- expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`); }
}
const near = (v, target, tol = 4) => Math.abs(v - target) <= tol;

const browser = await chromium.launch();
async function newPage(opts = {}) {
    const ctx = await browser.newContext({ viewport: { width: 1100, height: 1400 }, ...opts });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', e => errors.push(String(e)));
    await page.route('http://rc.test/**', r => r.fulfill({ contentType: 'text/html', body: html }));
    await page.goto('http://rc.test/');
    page.__errors = errors;
    return page;
}
const secs = async (page, id) => {
    const t = await page.locator(`.rc-block[data-id="${id}"] .rc-clock-time`).first().textContent();
    const [h, m, s] = t.trim().split(':').map(Number); return h * 3600 + m * 60 + s;
};
const clockText = (page, id) => page.locator(`.rc-block[data-id="${id}"] .rc-block-clock`).first().textContent().then(t => t.replace(/\s+/g, ' ').trim());
const load = (page, date) => page.evaluate((d) => loadReportCard(d), date);

// ── Kigali date for "today", whatever the browser timezone is ────────────────────
for (const [tz, trueIso, want, note] of [['America/Los_Angeles', '2026-12-22T22:30:00Z', '2026-12-23', 'browser still on the 22nd, Kigali already the 23rd'], ['Pacific/Kiritimati', '2026-12-22T12:00:00Z', '2026-12-22', 'browser already on the 23rd, Kigali still the 22nd'], ['Africa/Kigali', '2026-12-22T08:30:00Z', '2026-12-22', 'same zone']]) {
    const p = await newPage({ timezoneId: tz });
    await p.evaluate((iso) => window.__setTrue(iso), trueIso);
    check(`rcToday() is the Kigali date (${note})`, await p.evaluate(() => rcToday()), want);
    await p.context().close();
}

const page = await newPage({ timezoneId: 'America/Los_Angeles' });
await load(page, '2026-12-22');
check('first load: idle blocks show a Start button, no clock', [await page.locator('.rc-block').count(), await page.locator('.rc-block-act button:has-text("Start")').count(), await page.locator('.rc-block-clock:not(:empty)').count()], [4, 4, 0]);
check('Start is disabled on the block whose window has passed (Prep)', [await page.locator('.rc-block[data-id="1"] .rc-block-act button').isDisabled(), await page.locator('.rc-block[data-id="2"] .rc-block-act button').isDisabled()], [true, false]);

// ── Start London at 09:30 Kigali (07:30Z). Countdown goes to 13:00 Kigali ────────
await page.evaluate(() => window.__setTrue('2026-12-22T07:30:00Z'));
await page.click('.rc-block[data-id="2"] .rc-block-act button');
await page.waitForSelector('.rc-block[data-id="2"].rc-block-active');
check('Start London at 09:30: shows "Ends in" about 3h30m, row highlighted', [(await clockText(page, 2)).startsWith('Ends in'), near(await secs(page, 2), 12600)], [true, true]);
check('the button became Stop', await page.locator('.rc-block[data-id="2"] .rc-block-act button').textContent(), 'Stop');
check('only the started block is highlighted', await page.locator('.rc-block-active').count(), 1);

// ── Reload, closed tab for 10 minutes, wrong laptop clock ────────────────────────
await page.evaluate(() => window.__setTrue('2026-12-22T07:40:00Z'));
await page.evaluate(() => window.__setErr(3 * 3600 * 1000)); // laptop clock 3 hours fast
await page.reload();
await load(page, '2026-12-22');
check('after a reload, ten minutes later, with the laptop clock 3h wrong: still counts to 13:00 Kigali (3h20m left)', [(await clockText(page, 2)).startsWith('Ends in'), near(await secs(page, 2), 12000)], [true, true]);
await page.evaluate(() => window.__setErr(0));
await page.evaluate(() => rcReloadServerState());

// ── Countdown survives a save ────────────────────────────────────────────────────
await page.fill('#rc-primary-goal', 'Only A+ setups');
await page.evaluate(() => saveReportCardHeader());
await page.waitForFunction(() => window.__saves.length >= 1);
check('after a save the countdown is still running and highlighted', [(await clockText(page, 2)).startsWith('Ends in'), await page.locator('.rc-block[data-id="2"].rc-block-active').count()], [true, 1]);

// ── Half-typed note survives another field autosaving ────────────────────────────
await page.evaluate(() => { window.__saveDelay = 900; window.__saves = []; });
await page.fill('#rc-learned', 'learned a thing');
await page.evaluate(() => { saveReportCardHeader(); });
await page.waitForFunction(() => window.__saves.length >= 1 && !!rcSaveInFlight);
await page.waitForTimeout(150);
check('the save is still in flight while I keep typing', await page.evaluate(() => !!rcSaveInFlight), true);
await page.fill('#rc-overview', 'half typed note, not saved yet');
await page.waitForFunction(() => window.__saves.length >= 1);
await page.waitForTimeout(1300);
check('typed text is not replaced by the older server value when the first save returns', await page.inputValue('#rc-overview'), 'half typed note, not saved yet');
await page.waitForFunction(() => window.__saves.length >= 2, null, { timeout: 5000 });
await page.waitForFunction(() => document.getElementById('rc-save-state').dataset.state === 'saved', null, { timeout: 5000 });
check('the half-typed note was included in the follow-up save', (await page.evaluate(() => window.__saves)).at(-1).overview, 'half typed note, not saved yet');
check('countdown kept running through those saves', (await clockText(page, 2)).startsWith('Ends in'), true);
await page.evaluate(() => { window.__saveDelay = 0; });

// ── beforeunload warns while there are unsaved edits ─────────────────────────────
await page.fill('#rc-wins', 'unsaved');
const prevented = await page.evaluate(() => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; });
check('leaving with unsaved changes is warned about', [prevented, await page.getAttribute('#rc-save-state', 'data-state')], [true, 'unsaved']);
await page.evaluate(() => saveReportCardHeader());
await page.waitForFunction(() => document.getElementById('rc-save-state').dataset.state === 'saved');
check('no warning once everything is saved', await page.evaluate(() => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; }), false);

// ── Only one block runs: starting NY before its window opens asks first ──────────
page.on('dialog', d => d.accept());
await page.evaluate(() => { window.__confirms = []; });
await page.click('.rc-block[data-id="3"] .rc-block-act button');
await page.waitForFunction(() => document.querySelector('.rc-block[data-id="3"] .rc-clock-label')?.textContent === 'Starts in');
const confirmMsg = await page.evaluate(() => window.__confirms.at(-1));
check('starting another block asks whether to stop the running one, naming it', [confirmMsg.includes('"London"'), confirmMsg.includes('Stop it')], [true, true]);
check('NY started before its window opens: "Starts in" until 14:00 Kigali', [(await clockText(page, 3)).startsWith('Starts in'), await page.locator('.rc-block-waiting').count(), await page.locator('.rc-block-active').count()], [true, 1, 0]);
check('London was stopped and shows its time spent (7:30Z to 7:40Z = 10 minutes)', /^Stopped\. Time spent 00:10:0\d$/.test((await clockText(page, 2)).trim()), true);
await page.evaluate(() => { window.__confirmAnswer = false; window.__confirms = []; });
await page.evaluate(() => rcStartBlock(2));
check('declining the question changes nothing', [(await clockText(page, 3)).startsWith('Starts in'), await page.evaluate(() => window.__confirms.length)], [true, 1]);
await page.evaluate(() => { window.__confirmAnswer = true; });

// ── "Starts in" switches to "Ends in" at the window start ────────────────────────
await page.evaluate(() => window.__setTrue('2026-12-22T11:59:57Z'));
await page.waitForFunction(() => document.querySelector('.rc-block[data-id="3"] .rc-clock-label')?.textContent === 'Ends in', null, { timeout: 8000 });
check('at 14:00 Kigali the countdown switches to "Ends in" and the row becomes active', [await page.locator('.rc-block[data-id="3"].rc-block-active').count(), near(await secs(page, 3), 10800, 6)], [1, true]);

// ── Session ended cue, sound off by default ──────────────────────────────────────
check('sound is off by default', [await page.isChecked('#rc-sound-toggle'), await page.evaluate(() => window.__beeps)], [false, 0]);
await page.evaluate(() => window.__setTrue('2026-12-22T14:59:58Z'));
await page.waitForFunction(() => document.querySelector('.rc-block[data-id="3"] .rc-clock-label')?.textContent === 'Session ended', null, { timeout: 8000 });
check('at zero: "Session ended", visual cue, time spent shown, no sound', [await page.locator('.rc-block[data-id="3"].rc-block-flash').count(), (await clockText(page, 3)).startsWith('Session ended Time spent 03:00:0'), await page.evaluate(() => window.__beeps), (await page.evaluate(() => window.__toasts)).some(t => t[0] === 'Session ended: NY open')], [1, true, 0, true]);
await page.check('#rc-sound-toggle');
check('turning the sound on previews a beep and is remembered', [await page.evaluate(() => window.__beeps), await page.evaluate(() => localStorage.getItem('fc_rc_sound'))], [1, '1']);
await page.evaluate(() => window.__setTrue('2026-12-22T18:59:58Z'));
await page.evaluate(() => rcReloadServerState());
await page.click('.rc-block[data-id="4"] .rc-block-act button');
await page.waitForFunction(() => document.querySelector('.rc-block[data-id="4"] .rc-clock-label')?.textContent === 'Starts in' || document.querySelector('.rc-block[data-id="4"] .rc-clock-label')?.textContent === 'Ends in');
const beepsBefore = await page.evaluate(() => window.__beeps);
await page.evaluate(() => window.__setTrue('2026-12-22T19:29:58Z'));
await page.waitForFunction(() => document.querySelector('.rc-block[data-id="4"] .rc-clock-label')?.textContent === 'Session ended', null, { timeout: 8000 });
check('with sound on, a live session end beeps once', (await page.evaluate(() => window.__beeps)) - beepsBefore, 1);
check('a block that ended before the page loaded shows ended without a cue', await (async () => { await page.evaluate(() => window.__setTrue('2026-12-22T19:45:00Z')); await page.reload(); await load(page, '2026-12-22'); return [(await clockText(page, 4)).startsWith('Session ended'), await page.locator('.rc-block-flash').count()]; })(), [true, 0]);

// ── Start gating ────────────────────────────────────────────────────────────────
await load(page, '2026-12-21');
check("Start is disabled on a card that is not today's", [await page.locator('.rc-block-act button:has-text("Start")').count(), await page.locator('.rc-block-act button:has-text("Start"):not([disabled])').count()], [4, 0]);

// ── Finalize with a missing goal names exactly what is missing ──────────────────
await page.evaluate(() => { const s = JSON.parse(sessionStorage.getItem('srv')); s['2026-12-22'].primary_goal = ''; s['2026-12-22'].blocks.forEach(b => b.grade = b.id === 2 ? null : 'A'); sessionStorage.setItem('srv', JSON.stringify(s)); });
await load(page, '2026-12-22');
check('a draft card lists what is missing before you even try', await page.$$eval('#rc-missing-panel li', l => l.map(x => x.textContent)), ['Primary goal', 'Grade for block "London" (09:00-13:00)']);
await page.evaluate(() => { window.__toasts = []; });
await page.click('#rc-finalize-btn');
await page.waitForFunction(() => window.__toasts.length > 0);
check('Finalize refuses and names the same items', [await page.$$eval('#rc-missing-panel li', l => l.map(x => x.textContent)), await page.getAttribute('#rc-status-badge', 'class'), (await page.evaluate(() => window.__toasts))[0][0].includes('Primary goal; Grade for block "London"')], [['Primary goal', 'Grade for block "London" (09:00-13:00)'], 'badge badge-medium', true]);
check('the grade panel shows live-preview breakdown with each component', [await page.locator('.rc-grade-table tbody tr').count(), (await page.textContent('#rc-grade-panel')).includes('Live preview')], [4, true]);

// ── Finalize, locked UI, manual grade kept beside the computed one ───────────────
await page.fill('#rc-primary-goal', 'Only A+ setups');
await page.selectOption('#rc-overall-grade', 'D');
await page.evaluate(() => { const s = JSON.parse(sessionStorage.getItem('srv')); s['2026-12-22'].blocks.forEach(b => b.grade = 'A'); sessionStorage.setItem('srv', JSON.stringify(s)); });
await page.evaluate(() => saveReportCardHeader());
await load(page, '2026-12-22');
await page.click('#rc-finalize-btn');
try { await page.waitForFunction(() => document.getElementById('rc-status-badge').textContent === 'final', null, { timeout: 4000 }); }
catch (e) { console.log('DEBUG', JSON.stringify(await page.evaluate(() => ({ toasts: window.__toasts, missing: rcCard.missing, goal: document.getElementById('rc-primary-goal').value, blocks: rcCard.blocks.map(b => b.grade), badge: document.getElementById('rc-status-badge').textContent })))); throw e; }
const locked = await page.evaluate(() => ({ inputs: RC_HEADER_FIELDS.map(id => document.getElementById(id).disabled), banner: document.getElementById('rc-lock-banner').style.display, fin: document.getElementById('rc-finalize-btn').style.display, reopen: document.getElementById('rc-reopen-btn').style.display, starts: document.querySelectorAll('.rc-block-act button:not([disabled])').length, edits: [...document.querySelectorAll('#rc-blocks-list button')].filter(b => b.textContent === 'Edit').length }));
check('finalized card: every field disabled, banner shown, Reopen shown, Finalize hidden, no Start or Edit', [locked.inputs.every(Boolean), locked.banner, locked.fin, locked.reopen, locked.starts, locked.edits], [true, 'block', 'none', '', 0, 0]);
const gp = await page.textContent('#rc-grade-panel');
check('grade panel shows my grade D next to the computed grade, from the snapshot', [gp.includes('Your grade'), gp.includes('Computed grade'), gp.includes('Snapshot taken when this card was finalized'), await page.inputValue('#rc-overall-grade')], [true, true, true, 'D']);
check('typing into a locked field does not trigger a save', await (async () => { await page.evaluate(() => { window.__saves = []; document.getElementById('rc-overview').dispatchEvent(new Event('input')); }); await page.waitForTimeout(1800); return page.evaluate(() => window.__saves.length); })(), 0);

// ── Internal review: works on a locked card, shows what it computed, saves nothing ──
await page.evaluate(() => { window.__saves = []; window.__reviews = []; });
check('Run Review is enabled on a finalized, locked card', await page.evaluate(() => !document.getElementById('rc-run-internal-review-btn').disabled), true);
await page.click('#rc-run-internal-review-btn');
await page.waitForFunction(() => document.getElementById('rc-internal-review-panel').textContent.includes('What went well'));
const rv = await page.evaluate(() => ({ text: document.getElementById('rc-internal-review-panel').textContent, html: document.getElementById('rc-internal-review-panel').innerHTML, req: window.__reviews, saves: window.__saves.length, btn: document.getElementById('rc-run-internal-review-btn').textContent, off: document.getElementById('rc-run-internal-review-btn').disabled }));
check('review shows every section, the source line and "nothing is saved"', ['What went well', 'What needs attention', 'Not filled in yet', 'Compared with recent days', 'One suggested next action', 'Computed from your current data', 'Nothing is saved'].every(t => rv.text.includes(t)), true);
check('review shows the grade, your grade, rule alignment and the trade counts', ['Grade: 77 / 100 (B)', 'Your grade: D', 'Alignment (rules): 67 / 100', '3 timed, 2 in a block, 1 outside, 1 with no entry time'].every(t => rv.text.includes(t)), true);
check('review text is escaped, not injected as HTML', [rv.html.includes('<b>bold</b>'), rv.text.includes('<b>bold</b>')], [false, true]);
check('review sends only the card id, saves nothing, and the button comes back', [rv.req.length, Object.keys(rv.req[0]), rv.saves, rv.btn, rv.off], [1, ['card_id'], 0, 'Run Review', false]);
await page.evaluate(() => rcShiftDay(-1));
await page.waitForFunction(() => document.getElementById('rc-date-input').value === '2026-12-21');
check('moving to another day clears the review so it is never shown against the wrong card', await page.evaluate(() => document.getElementById('rc-internal-review-panel').textContent.includes('What went well')), false);
await load(page, '2026-12-22');
await page.waitForFunction(() => document.getElementById('rc-status-badge').textContent === 'final');

// ── Guard badge: "today" only on today's card, "that day" on any other date ──
const badge = await page.evaluate(() => {
  const g = { trades_today: 4, trades_week: 9, max_trades_day: 2, max_trades_week: 40, exceeded: true };
  const read = (date) => { rcCard.card_date = date; rcCard.trade_count_guard = g; renderReportCard(); const b = document.getElementById('rc-guard-badge'); return [b.style.display, b.textContent]; };
  const real = rcCard.card_date, today = rcCard.today_kigali;
  const out = { today: read(today), past: read('2026-12-20') };
  rcCard.card_date = real; rcCard.trade_count_guard = null; renderReportCard();
  return out;
});
check('guard badge on today\'s card says "today"', [badge.today[0], badge.today[1].includes('4/2 today'), badge.today[1].includes('that day')], ['inline-block', true, false]);
check('guard badge on a past card says "that day", never "today"', [badge.past[0], badge.past[1].includes('4/2 that day'), badge.past[1].includes('today')], ['inline-block', true, false]);

// ── History: Missing hint on draft rows, "empty" for empty days, nothing extra on final rows ──
await page.evaluate(() => showRcView('history'));
await page.waitForFunction(() => document.querySelectorAll('#rc-history-body tr').length === 5);
const rows = await page.evaluate(() => [...document.querySelectorAll('#rc-history-body tr')].map(tr => ({ date: tr.cells[0].textContent, status: tr.cells[5].textContent.trim(), badge: tr.cells[5].querySelector('.badge').textContent, title: (tr.cells[5].querySelector('.rc-grade-k') || {}).title || null, grade: tr.cells[1].textContent.trim() })));
check('final row: "final", no hint, manual grade label kept', [rows[0].badge, rows[0].status, rows[0].grade], ['final', 'final', 'B manual']);
check('draft row with a goal and 1 of 4 graded shows "3 blocks ungraded" and the full list on hover', [rows[1].badge, rows[1].status, rows[1].title], ['draft', 'draft 3 blocks ungraded', 'Grade for block "London" (09:00-13:00)']);
check('draft row with no goal shows "no goal"', [rows[2].badge, rows[2].status], ['draft', 'draft no goal']);
check('empty day shows "empty", not "draft", with no hint', [rows[3].badge, rows[3].status], ['empty', 'empty']);
await page.evaluate(() => window.__saves = []);
await page.click('#rc-history-body tr:nth-child(2)');
await page.waitForFunction(() => document.getElementById('rc-date-input').value === '2026-12-21');
check('clicking a draft row opens that card', [await page.evaluate(() => document.getElementById('rc-view-card').classList.contains('active')), await page.evaluate(() => window.__saves.length)], [true, 0]);
await load(page, '2026-12-22');
await page.waitForFunction(() => document.getElementById('rc-status-badge').textContent === 'final');

// ── Reopen warns, unlocks, leaves my grade alone ─────────────────────────────────
await page.evaluate(() => { window.__confirms = []; });
await page.click('#rc-reopen-btn');
await page.waitForFunction(() => document.getElementById('rc-status-badge').textContent === 'draft');
check('Reopen warns that the grade will be recalculated, then unlocks with my grade intact', [(await page.evaluate(() => window.__confirms.at(-1))).includes('recalculated'), await page.inputValue('#rc-overall-grade'), await page.locator('#rc-overview').isDisabled()], [true, 'D', false]);

// ── "ready to finalize" is a link to the card, scrolled to the Finalize button, not a finalize ──
await page.evaluate(() => { window.__fins = 0; window.__confirms = []; showRcView('history'); });
await page.waitForFunction(() => document.querySelectorAll('#rc-history-body tr').length === 5);
check('the "ready to finalize" row shows a link, other draft hints stay plain text', await page.evaluate(() => [document.querySelectorAll('#rc-history-body a').length, document.querySelector('#rc-history-body a').textContent]), [1, 'ready to finalize →']);
await page.click('#rc-history-body a');
await page.waitForFunction(() => document.getElementById('rc-date-input').value === '2026-12-18' && document.activeElement && document.activeElement.id === 'rc-finalize-btn');
check('the link opens that card with the Finalize button focused, and finalizes nothing', [await page.evaluate(() => document.getElementById('rc-view-card').classList.contains('active')), await page.evaluate(() => window.__fins), await page.evaluate(() => window.__confirms.length)], [true, 0, 0]);

// ── Old locked card: no invented grade ───────────────────────────────────────────
await load(page, '2026-12-19');
check('a card finalized before this release shows its manual grade and says there is no breakdown', [await page.inputValue('#rc-overall-grade'), (await page.textContent('#rc-grade-panel')).includes('no breakdown'), await page.locator('.rc-grade-table').count()], ['B', true, 0]);
check('no page errors', page.__errors, []);

console.log(`\n${pass} passed, ${fail} failed`);
await browser.close();
if (fail > 0) process.exit(1);
