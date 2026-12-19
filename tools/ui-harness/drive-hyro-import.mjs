// Hyro importer page (pages/hyroimport.php + js/hyroimport.js). No DB/PHP: a standalone page is built at run
// time from the REAL page, JS, CSS and app.js's own fmt()/escapeHtml(); api() is mocked with fixtures/hyro-preview.json,
// which holds output captured from the real HyroImportController (see that file's scenarios).
import { chromium } from 'playwright';
import { fileURLToPath } from 'url';
import path from 'path';
import fs from 'fs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const APP = path.resolve(__dirname, '..', '..', 'app');
const OUT = path.join(__dirname, 'out-hyro');
fs.mkdirSync(OUT, { recursive: true });
const fixture = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixtures', 'hyro-preview.json'), 'utf8'));

function extractFn(src, name) {
    const i = src.indexOf('function ' + name + '(');
    if (i < 0) throw new Error('missing ' + name);
    let d = 0, j = src.indexOf('{', i);
    for (let k = j; k < src.length; k++) { if (src[k] === '{') d++; else if (src[k] === '}') { d--; if (d === 0) return src.slice(i, k + 1); } }
    throw new Error('unbalanced ' + name);
}
const appJs = fs.readFileSync(path.join(APP, 'js', 'app.js'), 'utf8');
const sharedFns = ['fmt', 'escapeHtml'].map(n => extractFn(appJs, n)).join('\n');
const pageHtml = fs.readFileSync(path.join(APP, 'pages', 'hyroimport.php'), 'utf8');
if (pageHtml.includes('<?')) throw new Error('page unexpectedly contains PHP');
const pageJs = fs.readFileSync(path.join(APP, 'js', 'hyroimport.js'), 'utf8');

const html = `<!DOCTYPE html><html><head><meta charset="utf-8">
<link rel="stylesheet" href="file:///${APP.replace(/\\/g, '/')}/css/style.css">
<link rel="stylesheet" href="file:///${APP.replace(/\\/g, '/')}/css/brand.css"></head>
<body><div class="app"><div class="main" style="margin-left:0;padding:24px">
<style>.page{display:block !important}</style>
${pageHtml}
</div></div>
<script>
let allChallenges = [
  {id:6,name:'Bitfunded Altcoin',prop_firm:'Bitfunded',is_active:1},
  {id:7,name:'hyro - buy my First Land',prop_firm:'HyroTrader',is_active:0},
  {id:9,name:'Bitfunded BTC',prop_firm:'Bitfunded',is_active:0}];
window.__calls = []; window.__scenario = 'mixed'; window.__confirmReply = null; window.__dashboardLoads = 0;
${sharedFns}
async function api(action, method, data) {
  window.__calls.push({action, method, data: data ? JSON.parse(JSON.stringify(data)) : null});
  if (action === 'preview_hyro_import') return JSON.parse(JSON.stringify(window.__fixture.scenarios[window.__scenario]));
  if (action === 'confirm_hyro_import') return window.__confirmReply;
  return [];
}
function showPage() {}
function loadDashboard() { window.__dashboardLoads++; }
${pageJs}
</script></body></html>`;
const htmlPath = path.join(OUT, 'page.html');
fs.writeFileSync(htmlPath, html);

let pass = 0, fail = 0;
const check = (name, ok, extra = '') => { if (ok) pass++; else { fail++; console.error('FAIL:', name, extra); } };

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1100, height: 900 } });
const pageErrors = [];
page.on('pageerror', e => pageErrors.push(String(e)));
await page.goto('file:///' + htmlPath.replace(/\\/g, '/'));
await page.evaluate(f => { window.__fixture = f; }, fixture);
const dialogs = [];
page.on('dialog', d => { dialogs.push(d.message()); d.accept(); });

const reset = async (scenario) => {
    await page.evaluate(s => { window.__scenario = s; window.__calls = []; window.__confirmReply = null; }, scenario);
    await page.evaluate(() => loadHyroImport());
    await page.fill('#hy-trade-history', fixture.paste.trade_history);
    await page.fill('#hy-positions', fixture.paste.positions);
};
const confirmDisabled = () => page.$eval('#hy-confirm-btn', b => b.disabled);
const hint = () => page.$eval('#hy-confirm-hint', e => e.textContent);
const calls = () => page.evaluate(() => window.__calls);

// ---- load state
await page.evaluate(() => loadHyroImport());
check('Hyro challenge preselected over the active non-Hyro one', await page.$eval('#hy-challenge-select', s => s.value) === '7');
check('source timezone defaults to Africa/Kigali', await page.$eval('#hy-source-tz', i => i.value) === 'Africa/Kigali');
check('header names the firm and format', (await page.textContent('#page-hyroimport .card')).includes('HyroTrader') && (await page.textContent('#page-hyroimport .card')).includes('Trade History'));
check('Trade History is marked required, Positions ignored', (await page.textContent('#page-hyroimport')).includes('Trade History — required') && (await page.textContent('#page-hyroimport')).includes('optional, ignored'));
check('confirm disabled before any preview', await confirmDisabled());
await page.screenshot({ path: path.join(OUT, '1-empty.png'), fullPage: true });

// ---- preview without a paste: error, no request
await page.click('button.btn-primary:text-is("Preview")');
check('empty Trade History is refused client-side', (await page.textContent('#hy-error-text')).includes('Trade History') && (await calls()).length === 0);

// ---- mixed scenario: ambiguous + single candidate + new
await reset('mixed');
await page.click('button.btn-primary:text-is("Preview")');
const c1 = await calls();
check('preview request carries challenge, tz and pastes', c1.length === 1 && c1[0].action === 'preview_hyro_import' && c1[0].data.challenge_id === '7' && c1[0].data.source_tz === 'Africa/Kigali' && c1[0].data.trade_history.includes('SOLUSDT') && c1[0].data.positions.includes('LTCUSDT'));
check('3 rows rendered', (await page.$$('.hy-row')).length === 3);
const row0 = await page.textContent('#hy-row-0');
check('times shown as pasted AND stored UTC', row0.includes('Africa/Kigali') && row0.includes('UTC') && row0.includes('→'));
check('ambiguous row lists both candidates, none pre-selected', (await page.$$('#hy-row-0 input[value^="match:"]')).length === 2 && (await page.$$('#hy-row-0 input:checked')).length === 0);
check('single candidate row has its match pre-selected', await page.$eval('#hy-row-1 input[value="match:328"]', i => i.checked));
check('new row offers insert and skip only, nothing selected', (await page.$$('#hy-row-2 input[type=radio]')).length === 2 && (await page.$$('#hy-row-2 input:checked')).length === 0);
check('confirm disabled while rows lack a choice', await confirmDisabled());
check('hint counts the open rows', (await hint()).includes('2 rows still need a choice'), await hint());
check('candidate details shown (stop and R)', row0.includes('stop 56.800000') && row0.includes('R -1.00'));
check('exit reason column shown', (await page.textContent('#hy-row-1')).includes('Exit reason'));
await page.screenshot({ path: path.join(OUT, '2-preview-mixed.png'), fullPage: true });
await page.check('#hy-row-0 input[value="match:330"]');
check('one choice made, one still open', (await hint()).includes('1 row still need') || (await hint()).includes('1 row'), await hint());
check('still disabled', await confirmDisabled());
await page.check('#hy-row-2 input[value="insert"]');
check('all rows decided: confirm enabled', !(await confirmDisabled()), await hint());
await page.screenshot({ path: path.join(OUT, '3-decided.png'), fullPage: true });

// stale paste disables confirm
await page.fill('#hy-trade-history', fixture.paste.trade_history + ' ');
check('editing the paste after preview disables confirm', await confirmDisabled() && (await hint()).includes('preview again'));
await page.click('button.btn-primary:text-is("Preview")');
check('re-preview keeps nothing from the old decisions but re-preselects the single candidate', await page.$eval('#hy-row-1 input[value="match:328"]', i => i.checked) && (await page.$$('#hy-row-0 input:checked')).length === 0);

// confirm sends only decisions
await page.check('#hy-row-0 input[value="match:326"]');
await page.check('#hy-row-2 input[value="skip"]');
await page.evaluate(() => { window.__calls = []; window.__confirmReply = { success: true, inserted: 0, matched: 2, already_imported: 0, upgraded: 0, skipped: 1, no_decision: 0, flagged_for_review: ['ETHUSDT Long: example reason'], results: [] }; });
await page.click('#hy-confirm-btn');
const c2 = await calls();
const conf = c2.find(c => c.action === 'confirm_hyro_import');
check('confirm dialog summarises the choices', dialogs.length === 1 && dialogs[0].includes('2 matched') && dialogs[0].includes('1 skipped'), dialogs[0]);
const keys = Object.keys(conf.data).sort().join(',');
check('confirm body is only challenge, tz, pasted text and decisions', keys === 'challenge_id,decisions,details,order_history,positions,source_tz,trade_history', keys);
const decVals = Object.values(conf.data.decisions);
check('decisions are action/trade_id only, keyed by the row key', decVals.length === 3 && decVals.every(d => Object.keys(d).every(k => ['action', 'trade_id'].includes(k))) && Object.keys(conf.data.decisions).includes(fixture.scenarios.mixed.rows[0].key));
check('match decision carries the chosen trade id', conf.data.decisions[fixture.scenarios.mixed.rows[0].key].trade_id === 326);
check('result card shown with counts and the review list', (await page.textContent('#hy-confirm-result')).includes('2 matched') && (await page.textContent('#hy-confirm-result')).includes('example reason') && await page.isVisible('#hy-confirm-result'));
check('dashboard refreshed after import', await page.evaluate(() => window.__dashboardLoads) === 1);
check('preview hidden and confirm disabled after import', !(await page.isVisible('#hy-preview-result')) && await confirmDisabled());
await page.screenshot({ path: path.join(OUT, '4-result.png'), fullPage: true });

// server error is shown, nothing else changes
await reset('mixed');
await page.click('button.btn-primary:text-is("Preview")');
await page.check('#hy-row-0 input[value="skip"]'); await page.check('#hy-row-2 input[value="skip"]');
await page.evaluate(() => { window.__confirmReply = { error: 'Import failed, nothing was written. Row SOLUSDT: boom' }; });
await page.click('#hy-confirm-btn');
check('a failed confirm shows the server message', (await page.textContent('#hy-error-text')).includes('nothing was written'));
check('after a failed confirm the preview stays and confirm can be retried', await page.isVisible('#hy-preview-result') && !(await confirmDisabled()));

// ---- duplicate row in paste: flagged, no radios
await reset('with_duplicate_in_paste');
await page.click('button.btn-primary:text-is("Preview")');
const rows4 = await page.$$('.hy-row');
check('flagged duplicate row has no choices and says why', rows4.length === 4 && (await page.$$('#hy-row-3 input')).length === 0 && (await page.textContent('#hy-row-3')).includes('Duplicate of another trade'));
await page.screenshot({ path: path.join(OUT, '5-flagged.png'), fullPage: true });

// ---- already imported with key upgrade
await reset('already_imported_upgrade');
await page.click('button.btn-primary:text-is("Preview")');
const t = await page.textContent('#hy-row-0');
check('already imported row: no choices, upgrade explained, confirm enabled', t.includes('Already imported as trade #326') && t.includes('upgraded') && (await page.$$('#hy-row-0 input')).length === 0 && !(await confirmDisabled()), await hint());
await page.screenshot({ path: path.join(OUT, '6-already-imported.png'), fullPage: true });

// ---- possible duplicate
await reset('possible_duplicate');
await page.click('button.btn-primary:text-is("Preview")');
const pd = await page.textContent('#hy-row-0');
check('possible duplicate lists the rows, offers insert/skip but never match', pd.includes('#801') && pd.includes('#802') && (await page.$$('#hy-row-0 input[value^="match"]')).length === 0 && (await page.$$('#hy-row-0 input[type=radio]')).length === 2);
check('possible duplicate needs a choice', await confirmDisabled());
await page.check('#hy-row-0 input[value="skip"]');
check('possible duplicate skip enables confirm', !(await confirmDisabled()));
await page.screenshot({ path: path.join(OUT, '7-possible-duplicate.png'), fullPage: true });

// ---- wrong firm warning
await reset('wrong_firm');
await page.selectOption('#hy-challenge-select', '9');
await page.click('button.btn-primary:text-is("Preview")');
check('non-Hyro challenge: warning shown, rows still listed', (await page.textContent('#hy-warnings')).includes('does not look like HyroTrader') && (await page.$$('.hy-row')).length === 3);

// ---- markup safety
await page.evaluate(() => { window.__fixture.scenarios.mixed.rows[0].flags = ['<img src=x onerror=window.__xss=1>']; window.__fixture.scenarios.mixed.rows[0].status = 'flagged'; });
await reset('mixed');
await page.click('button.btn-primary:text-is("Preview")');
check('flag text is escaped, not executed', !(await page.evaluate(() => window.__xss)) && (await page.textContent('#hy-row-0')).includes('<img src=x'));

check('no uncaught page errors', pageErrors.length === 0, pageErrors.join('; '));
await browser.close();
console.log(`drive-hyro-import: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
