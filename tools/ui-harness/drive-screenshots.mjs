// Trade modal chart screenshots: 6 slots, Middle label, merge hints, x removal, cap, payload.
// Standalone like drive-v3300.mjs: the slot markup comes from the real modals/trade-modal.php
// (rendered by php) and the logic from the real js/trades.js; no DB or stub server needed.
import { chromium } from 'playwright';
import { execSync } from 'child_process';
import { fileURLToPath } from 'url';
import path from 'path';
import fs from 'fs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const APP_ROOT = path.join(path.resolve(__dirname, '..', '..'), 'app');
const OUT_DIR = path.join(__dirname, 'out-screenshots');
fs.mkdirSync(OUT_DIR, { recursive: true });

const modalPhp = fs.readFileSync(path.join(APP_ROOT, 'modals', 'trade-modal.php'), 'utf8');
const start = modalPhp.indexOf('<div class="section-label">Chart Screenshots');
const end = modalPhp.indexOf('<div class="form-group full"><label>Notes');
if (start === -1 || end === -1) throw new Error('Could not locate the screenshots block in trade-modal.php');
const tpl = path.join(OUT_DIR, '_render.php');
fs.writeFileSync(tpl, `<?php require ${JSON.stringify(path.join(APP_ROOT, 'includes', 'screenshots.php').replace(/\\/g, '/'))}; ?>\n` + modalPhp.slice(start, end));
const slotHtml = execSync(`php "${tpl}"`, { encoding: 'utf8' });
const tradesJs = fs.readFileSync(path.join(APP_ROOT, 'js', 'trades.js'), 'utf8');
const appJsEscape = `function escapeHtml(s){return String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}`;

const html = `<!DOCTYPE html><html><head><meta charset="utf-8">
<link rel="stylesheet" href="file://${path.join(APP_ROOT, 'css', 'style.css').replace(/\\/g, '/')}">
<style>body{max-width:640px;margin:0 auto;padding:24px}</style></head><body>
<div id="view-trade-modal"><div id="view-trade-title"></div><div id="view-trade-content"></div></div>
<div id="trade-modal" class="open"><form id="trade-form"><input type="hidden" id="trade-id" value="">
<input id="f-trade_date"><input id="f-planned-entry"><input id="f-planned-lot"><input id="f-planned_margin"><input id="f-stop_loss"><input id="f-take_profit"><button type="button" id="save-trade-btn"></button><div id="strategy-vars-fields"></div>
${slotHtml}
</form></div>
<script>
${appJsEscape}
window.__toasts = []; window.__reqs = []; window.__alerts = 0; window.alert = () => { window.__alerts++; };
function toast(m, t){ window.__toasts.push([m, t || '']); }
async function api(action, method, data){ window.__reqs.push({kind:'json', action, data}); return {success:true}; }
window.fetch = async (url, opts) => { const b = opts.body; window.__reqs.push({kind:'form', url, remove: b.get('remove_screenshots'), labels: [1,2,3,4,5,6].map(i => b.get('label_'+i)), files: [1,2,3,4,5,6].map(i => { const f = b.get('screenshot_'+i); return f && f.name ? f.name : null; }), existing: b.get('existing_screenshots')}); return {json: async () => ({success:true})}; };
var API = 'api.php'; var currentUser = {id: 7}; var allTrades = [];
function loadPairs(){} function populateStrategySelect(){} function initJournalSections(){} function renderExecutionSummary(){}
function selectGrade(){} function resultBadge(r){return r;} function fmt(n){return String(n);} function fmtTradePrice(n){return String(n);} function fmtPct(n){return String(n);} function fmtR(n){return String(n);} function formatCheckinTime(t){return t;} function renderJournalView(){return '';} function emotionLabel(c){return c;} function pnlCls(){return '';} function loadTrades(){} function loadDashboard(){}
</script>
<script>${tradesJs}</script>
<script>
for (const n of ['collectTradeVariables','collectTradeJournal']) window[n] = () => [];
for (const n of ['loadPairs','populateStrategySelect','initJournalSections','renderExecutionSummary','selectGrade','loadTrades','loadDashboard']) window[n] = () => {};
</script></body></html>`;
const fixture = path.join(OUT_DIR, 'fixture.html');
fs.writeFileSync(fixture, html);

let pass = 0, fail = 0;
function check(label, actual, expected) {
    const ok = JSON.stringify(actual) === JSON.stringify(expected);
    if (ok) { pass++; console.log(`  PASS: ${label}`); }
    else { fail++; console.log(`  FAIL: ${label} -- expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`); }
}
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
const pick = (page, slot, name = `s${slot}.png`) => page.setInputFiles(`#f-screenshot_${slot}`, { name, mimeType: 'image/png', buffer: PNG });
const sel = (page, slot, v) => page.selectOption(`#f-label_${slot}`, v);

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 760, height: 1300 } });
const errors = [];
page.on('pageerror', e => errors.push(String(e)));
await page.goto('file://' + fixture);

const open = (trade) => page.evaluate((t) => { document.getElementById('trade-id').value = t ? t.id : ''; window.__reqs = []; window.__toasts = []; openTradeModal(t); }, trade);
const existing = (pairs) => pairs.map(([file, label]) => ({ file, label }));
const trade = (id, pairs) => ({ id, user_id: 7, screenshots_data: existing(pairs), pair: 'BTCUSDT', entry_price: null });

// ── Slots, labels, defaults ───────────────────────────────────────────────────────
check('6 upload slots', await page.locator('input[type=file]').count(), 6);
check('each slot offers the 7 labels in timeline order', await page.$$eval('#f-label_1 option', o => o.map(x => x.value)), ['4H', '1H', '15M', 'Entry', 'Middle', 'Exit', 'Other']);
check('default label per slot walks the timeline', await page.$$eval('select[id^=f-label_]', s => s.map(x => x.value)), ['4H', '1H', '15M', 'Entry', 'Middle', 'Exit']);
check('Middle shows as "Middle" in the dropdown', await page.$eval('#f-label_5 option[value=Middle]', o => o.textContent), 'Middle');
check('slots are in a 2-column grid', await page.$eval('#screenshots-area > div', d => getComputedStyle(d).gridTemplateColumns.split(' ').length), 2);
check('section label shows the shared cap', await page.$eval('.section-label', e => e.textContent), 'Chart Screenshots (max 6, 1MB each)');

// ── Existing images: strip, x buttons, helper text ───────────────────────────────
await open(trade(10, [['old4h.png', '4H'], ['old1h.png', '1H']]));
check('current strip shows both saved images', await page.locator('#screenshot-current img').count(), 2);
check('each saved image has an x button', await page.locator('#screenshot-current button').count(), 2);
const helper = await page.textContent('#screenshot-current');
check('helper text explains add vs replace', helper.includes('New images are added') && helper.includes('replaces it'), true);
check('strip uses the stored uid in image paths', await page.$$eval('#screenshot-current img', i => i.map(x => x.getAttribute('src'))), ['media/uploads/7/old4h.png', 'media/uploads/7/old1h.png']);
await page.screenshot({ path: path.join(OUT_DIR, '01-strip.png') });

// ── Hints: add vs replace vs clash ───────────────────────────────────────────────
await pick(page, 3); // 15M
check('hint: new label adds', await page.textContent('#preview-3'), 'Adds a new image.');
await pick(page, 1); // 4H already saved
check('hint: existing label replaces', await page.textContent('#preview-1'), 'Replaces the current "4H Context" image.');
await sel(page, 3, 'Other'); await sel(page, 1, 'Other');
check('hint: Other always adds', [await page.textContent('#preview-1'), await page.textContent('#preview-3')], ['Adds a new image.', 'Adds a new image.']);
await sel(page, 3, '15M'); await sel(page, 1, '15M');
check('hint: same label in two slots is flagged', await page.textContent('#preview-3'), 'Same label as slot 1. Pick another label.');
await page.evaluate(() => saveTrade());
check('save is blocked on a duplicate label, nothing sent', [window_toast(await page.evaluate(() => window.__toasts)), await page.evaluate(() => window.__reqs.length)], [true, 0]);
function window_toast(t) { return t.length === 1 && t[0][0].includes('Two uploads use the label') && t[0][1] === 'error'; }
await page.screenshot({ path: path.join(OUT_DIR, '02-hints.png') });

// ── Middle upload next to saved images: sent as an addition ──────────────────────
await open(trade(10, [['old4h.png', '4H'], ['old1h.png', '1H'], ['oldentry.png', 'Entry']]));
await pick(page, 5, 'mid.png'); // slot 5 defaults to Middle
await page.evaluate(() => saveTrade());
let req = await page.evaluate(() => window.__reqs[0]);
check('Middle upload goes out as multipart with label Middle in slot 5', [req.kind, req.labels[4], req.files[4]], ['form', 'Middle', 'mid.png']);
check('request carries an empty removal list and no stale existing_screenshots', [req.remove, req.existing], ['[]', null]);

// ── x removes, undo restores, removal is sent as its own field ───────────────────
await open(trade(10, [['old4h.png', '4H'], ['old1h.png', '1H']]));
await page.click('#screenshot-current button[data-file="old1h.png"]');
check('x marks the tile removed (button flips to undo)', await page.textContent('#screenshot-current button[data-file="old1h.png"]'), '↩');
await page.click('#screenshot-current button[data-file="old1h.png"]');
check('undo restores it', await page.textContent('#screenshot-current button[data-file="old1h.png"]'), '×');
await page.click('#screenshot-current button[data-file="old1h.png"]');
await pick(page, 1); // 4H
check('hint ignores a removed label (4H still saved, so replaces)', await page.textContent('#preview-1'), 'Replaces the current "4H Context" image.');
await page.click('#screenshot-current button[data-file="old4h.png"]');
check('hint: removing the 4H image turns the replace into an add', await page.textContent('#preview-1'), 'Adds a new image.');
await page.screenshot({ path: path.join(OUT_DIR, '03-removed.png') });
await page.evaluate(() => saveTrade());
req = await page.evaluate(() => window.__reqs[0]);
check('removed filenames go in remove_screenshots', JSON.parse(req.remove).sort(), ['old1h.png', 'old4h.png']);

// ── No files: JSON path, nothing about screenshots changes ───────────────────────
await open(trade(10, [['old4h.png', '4H']]));
await page.evaluate(() => saveTrade());
req = await page.evaluate(() => window.__reqs[0]);
check('no files and no removals: JSON request with an empty removal list', [req.kind, req.data.remove_screenshots, 'existing_screenshots' in req.data], ['json', [], false]);
await open(trade(10, [['old4h.png', '4H']]));
await page.click('#screenshot-current button[data-file="old4h.png"]');
await page.evaluate(() => saveTrade());
req = await page.evaluate(() => window.__reqs[0]);
check('removal without a new file goes through the JSON path', [req.kind, req.data.remove_screenshots], ['json', ['old4h.png']]);

// ── Cap: 6 saved + 1 more is refused client-side with a clear message ────────────
const six = [['a.png', '4H'], ['b.png', '1H'], ['c.png', '15M'], ['d.png', 'Entry'], ['e.png', 'Middle'], ['f.png', 'Exit']];
await open(trade(11, six));
check('6 saved images render with 6 x buttons', await page.locator('#screenshot-current button').count(), 6);
await sel(page, 1, 'Other'); await pick(page, 1);
await page.evaluate(() => saveTrade());
const t6 = await page.evaluate(() => ({ toasts: window.__toasts, reqs: window.__reqs.length }));
check('7th image is refused with a clear message and nothing is sent', [t6.toasts[0]?.[0].includes('at most 6'), t6.reqs], [true, 0]);
await page.click('#screenshot-current button[data-file="a.png"]');
await page.evaluate(() => { window.__toasts = []; saveTrade(); });
check('removing one makes room, request goes out', await page.evaluate(() => window.__reqs.length), 1);
await open(trade(11, six));
await sel(page, 6, 'Exit'); await pick(page, 6);
await page.evaluate(() => saveTrade());
check('replacing a label at the cap is allowed', await page.evaluate(() => window.__reqs.length), 1);

// ── Legacy trade (screenshot column only) renders as one Chart image ─────────────
await open({ id: 12, user_id: 7, screenshot: 'legacy.png', screenshots_data: [] });
check('legacy-only trade shows its image in the strip, labelled Chart', [await page.locator('#screenshot-current img').count(), (await page.textContent('#screenshot-current')).includes('Chart')], [1, true]);
// ── New trade: no strip, no stale removal state ──────────────────────────────────
await open(null);
check('new trade starts with no saved images and no removals', [await page.locator('#screenshot-current img').count(), await page.evaluate(() => window._shotRemoved.size)], [0, 0]);

// ── Stored labels are escaped on every display path (nothing migrated or rewritten) ──
const EVIL = '<img src=x onerror=alert(1)>';
const evilTrade = { id: 99, user_id: 7, pair: 'BTCUSDT', direction: 'Long', result: 'Win', trade_date: '2026-01-01', screenshots_data: existing([['evil1.png', EVIL], ['evil2.png', '1H']]) };
await page.evaluate((t) => { allTrades = [t]; document.getElementById('view-trade-modal').classList.add('open'); viewTrade(99); }, evilTrade);
const view = await page.evaluate(() => ({ imgs: document.querySelectorAll('#view-trade-content img[src="x"]').length, text: document.getElementById('view-trade-content').textContent.includes('<img src=x onerror=alert(1)>'), tabs: [...document.querySelectorAll('.slide-tab')].map(b => b.textContent) }));
check('detail view: label shows as literal text, no injected <img>', [view.imgs, view.text, view.tabs[0]], [0, true, EVIL]);
await page.evaluate(() => openLightbox(0));
const lb = await page.evaluate(() => ({ imgs: document.querySelectorAll('#fc-lightbox img[src="x"]').length, text: document.getElementById('fc-lightbox').textContent.includes('<img src=x onerror=alert(1)>') }));
check('lightbox: header and tabs show the label as text, no injected <img>', [lb.imgs, lb.text], [0, true]);
await open(evilTrade);
const strip = await page.evaluate(() => ({ imgs: document.querySelectorAll('#screenshot-current img[src="x"]').length, text: document.getElementById('screenshot-current').textContent.includes('<img src=x onerror=alert(1)>') }));
check('edit modal strip: label shows as text, no injected <img>', [strip.imgs, strip.text], [0, true]);
await page.waitForTimeout(200);
check('the payload never executed (alert not called)', await page.evaluate(() => window.__alerts), 0);

check('no page errors', errors, []);
console.log(`\n${pass} passed, ${fail} failed`);
await browser.close();
if (fail > 0) process.exit(1);
