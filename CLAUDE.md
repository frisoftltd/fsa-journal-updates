# CLAUDE.md — FundedControl Project Context
## Complete Reference for Claude Code (AI Development Assistant)

**Product:** FundedControl (formerly FSA Trading Journal)
**Developer:** Acrob — Solo developer, crypto trader, Kigali, Rwanda
**Experience:** 10 years PHP
**Last Updated:** 2026-12-25 (v3.45.0 — Statistics fixes, missing R stored as NULL)

> **Per-release history lives in `docs/CHANGELOG-archive.md`**, not here. Every dated
> "what changed and why" writeup (v3.9.x through v3.22.10, plus some retired reference
> material) was moved there verbatim on 2026-10-03 to keep this file under 600 lines.
> This file only documents **current state** — what's true right now, not how it got
> that way. If you need the story behind a design decision, check the archive first.

## 1. PROJECT OVERVIEW

### What Is FundedControl?

A professional trading journal SaaS for **prop firm traders** — trade logging, challenge
progress tracking, risk-limit enforcement, and performance review in one disciplined tool.

**Core problem it solves:** prop firm traders fail challenges because they have no
structured accountability system. FundedControl gives them real-time risk alerts, rule
enforcement, and performance analytics designed around prop firm rules.

### Live Details

| Field | Value |
|-------|-------|
| Live URL | https://www.fundedcontrol.com/ |
| Updater | https://www.fundedcontrol.com/updater.php |
| GitHub Repo | https://github.com/frisoftltd/fsa-journal-updates (the old `acrobcrypto250` name is stale in `updater.php` and the git remote URL, but GitHub redirects it, so it still works) |
| DB Name | `fundedcontrol` — MySQL 8.4 on the Hetzner VPS in §1A below |
| Current Version | v3.45.0 (repo/tag version — not confirmed to match `updater.php`'s own `local_version` on live; see "Deploy & Release Workflow" below for why that gap can happen) |

### Tech Stack

| Layer | Technology |
|-------|-----------|
| Backend | PHP 8.1 |
| Database | MySQL 8.4 (PDO, prepared statements) |
| Frontend | Vanilla JS + Chart.js + TradingView Lightweight Charts (backtesting chart) |
| Hosting | Hetzner VPS, CloudPanel, nginx + PHP-FPM — see §1A |
| No frameworks | No Laravel, no React, no Composer |

### §1A. Server Environment

| Field | Value |
|-------|-------|
| Provider | Hetzner CX23 VPS, Helsinki |
| OS | Ubuntu 24.04 |
| IP | 77.42.125.97 |
| Panel | CloudPanel |
| Web server | nginx + PHP-FPM |
| Site root | `/home/fundedcontrol/htdocs/fundedcontrol.com` |
| Site user | `fundedcontrol` |
| Database | **MySQL 8.4** (real MySQL, not MariaDB) — db `fundedcontrol`, user `fundedcontrol`, host `127.0.0.1:3306` |

**MySQL, not MariaDB, matters for every migration you write** — MariaDB-only conditional
DDL (`ADD COLUMN IF NOT EXISTS` and friends) errors outright on MySQL. See §3A below.

### Backtesting Pipeline

`app/cli/{backfill,update,verify,repair}.php` pull OHLCV candles from Bybit v5
`/v5/market/kline` into `symbols`/`candles`/`candle_sync` via `includes/bybit_client.php`.
CLI-only (`backtestRequireCli()` 403s any non-CLI SAPI; nginx also denies `/cli/`
outright). `cli/update.php` runs every 15 minutes via a CloudPanel Cron Job, logging to
`/home/fundedcontrol/htdocs/backtesting-logs/` (a sibling of this site's own document
root, so a direct request 404s). `ChartController.php` reads candles only from MySQL —
nothing in a page request calls Bybit directly. Full runbook:
`app/docs/backtesting-pipeline.md` (deployed on purpose, unlike every other repo-root
`docs/` file).

### Backtesting Replay Engine

Sidebar module **"Backtesting"** (`pages/backtest.php`/`js/backtest.js`) — session-based
replay, not plain browsing. Reuses `js/chart.js`'s candlestick/volume rendering.
`backtest_sessions` (fully custom challenge rules per session, never FK'd to
`challenges`), `backtest_pending_orders` (resting limit orders), `trades.source='backtest'`
+ `backtest_session_id`. A backtest trade's `challenge_id` is always `NULL`, so
`source != 'backtest'` is added explicitly everywhere the usual
`(challenge_id=? OR challenge_id IS NULL)` scoping pattern appears.

Equity/peak-equity are **always derived live from `trades`**
(`BacktestController::computeSessionState()`), never stored — same "derive, don't store"
rule as `challenges.current_balance` (dropped for the same reason, see archive v3.13.0).
`BacktestController::getCandles()` clamps every response to `replay_cursor_ms`
server-side — the browser is never trusted to hide future candles on its own. Pure
fill/P&L/drawdown math lives in `includes/backtest_engine.php`, self-tested via
`php includes/backtest_engine.php`.

The backtesting UI (order ticket, drawing tools, live trade display, price-axis
auto-scale) has gone through many fix releases — see the archive's v3.21.x–v3.22.10
entries for the full story if something there looks surprising. Drawing tools: 7 total —
`position_long`/`position_short`/`fib_retracement`/`trend_line`/`horizontal_line`/
`horizontal_ray`/`rectangle` (`BacktestDrawingController::TOOLS`), each rendered/hit-tested/
dragged in `js/backtest-drawings.js` on one shared `<canvas id="bt-draw-overlay">`.

**Risk ladder (v3.22.10).** When `use_flat_risk=0`, orders size from `sessionSummary()`'s
`ladder_risk_pct` — `backtestLadderTier()` (`backtest_engine.php`) against **start-of-day
equity** (closed equity at the current UTC day's first bar, floating P&L excluded), not
the instant's equity — a same-day loss can't flip the tier until the NEXT replay day. A
limit order's tier is fixed at placement via `ladderInfoAsOf()`, re-derived from
closed-trade history as of `placed_at_bar_time` rather than a new stored column. Never
blocks off-ladder — only records `trades.planned_risk_pct`/`actual_risk_pct`/
`balance_at_day_start`/`risk_deviation_pct` (reused v3.15/v3.16 columns).

**Gate checklist (v3.23.0).** `backtest_sessions.strategy_id` (nullable FK to
`strategies`, `ON DELETE SET NULL`) is optional — a session created without one behaves
exactly as every pre-v3.23.0 session does. When set and that strategy has active
`role='gate'` `strategy_variables`, `sessionSummary()` carries them as `gate_variables`
(`BacktestController::getActiveGateVariables()`, the same `role='gate' AND is_active=1`
filter the live journal's own `openChecklist()` uses client-side, moved server-side) and
the order ticket shows a pre-order checklist before submitting
(`js/backtest.js::btOpenChecklist()`/`btChecklistProceed()`, mirroring
`trades.js::openChecklist()`'s own checked/total score and override-confirm UX). The
trader's aggregate answer is recorded as `gates_passed` (TINYINT(1): 1 = every gate
checked, 0 = overridden, NULL = no checklist applicable) on `backtest_pending_orders` for
a limit order and carried to the `trades` row on fill, same carry-through convention as
`planned_risk_pct`. Never blocks a trade — this was the plumbing v3.24.0's own gate-1
structure indicator builds on.

**FSA Gate 1 structure indicator (v3.24.0).** `app/js/structure-gate1.js` — exact port of
`app/docs/reference/FSA_Structure_Gate1.pine` v4.2 (ATR(14) Wilder RMA, hidden zigzag,
swing labeling, the BOS/CHoCH `st`/`pendRef` state machine). Pure, incremental, no DOM:
`createGate1Engine({atrLen,atrMult}).push({t,o,h,l,c})` (t = UTC seconds) consumes exactly
one already-closed 4H candle per call — there is no "recompute over the full array" path,
so lookahead is impossible by construction. The feed (`js/backtest.js`,
`btRebuildGate1FromScratch()`/`btAdvanceGate1IfNeeded()`) reuses the existing
`get_backtest_candles` endpoint at `timeframe=4H` with `before` set to the start of the
4H bucket containing the replay cursor — this alone skips `getCandles()`'s own
still-forming-bar synthesis (`backtestAggregateCandles()`), so every candle the engine
ever sees is already real and closed; no new endpoint, no custom aggregation. 500-candle
warm-up on every session open/resume; a rewind does `reset()` then replays from the
warm-up start through the new cursor — it never patches swings/events in place. Rendered
on the existing `#bt-draw-overlay` canvas (`js/backtest-drawings.js::
btRenderGate1Overlay()`, reusing `btTimeToX`/`btPriceToY`) plus a real DOM badge
(`#bt-gate1-badge`) with the exact Pine badge text; toggleable (default on) from the draw
toolbar — the toggle only ever hides/shows rendering, the engine and order recording keep
running regardless. `gate1_auto_state` (the engine's `state`, -2..2) is sent on **every**
order unconditionally; `gate1_agree` (1/0) only when the v3.23.0 checklist actually opens
— it gets one extra, always-present "Gate 1 (Structure)" row pre-checked per state+
direction, which the trader can override, same non-enforcing `gates_passed` pattern.
Mandatory parity tests (`app/tests/gate1_parity.js`, fixtures in
`app/tests/fixtures/gate1/`) pass exactly against all 4 real Pine-exported fixtures
(BTC/LINK/LIT/PUMPFUN) as of v3.24.1 — a real tie-breaking bug in `hiSince`/`loSince`
(forward-scan-from-range-start instead of Pine's actual backward-scan-from-the-confirming-
candle) was caught and fixed by LINKUSDT's own fixture. Still outstanding: a live BTC 4H
side-by-side against the real TradingView chart (no browser access from this
environment).

**FSA Gate 1 settings dialog (v3.25.0).** Gear icon next to the toolbar toggle, or
double-click the badge — `js/backtest.js::btOpenGate1Settings()`, 3 tabs mirroring
`FSA_Structure_Gate1.pine`'s own inputs block (`docs/reference/...`, lines 14-21):
Inputs (swing size × ATR 14, 0.5–10 in 0.5 steps; show swings/breaks/levels/badge), Style
(bullish/bearish/unclear colour, label size), Visibility (which `Viewing` timeframe the
overlay draws on — the engine always runs on 4H regardless; the badge is never
timeframe-gated). `gate1Settings` is loaded once per session open
(`loadGate1Settings()`); only an `atrMult` change triggers a real rebuild
(`btRebuildGate1FromScratch()` — `createGate1Engine()`'s `atrMult` is fixed at
construction, so this always builds a fresh engine instance rather than calling the old
one's `reset()`), every other field just re-renders/redraws. Persisted server-side,
per-user, via a new table (`user_indicator_settings`, not `user_drawing_defaults` — see
that migration's own doc comment for why) and `Gate1SettingsController`
(`get_gate1_settings`/`save_gate1_settings`), which validates every field strictly and
refuses anything unrecognised — a saved default becomes every future session's starting
point. `structure-gate1.js` gained two read-only snapshot fields,
`protectedLevelBar`/`bosLevelBar` (bookkeeping only, no engine rule changed — mirrors
Pine's own continuously-replotted "protected level"/"BOS level" lines, lines 205-206, not
previously rendered at all before this release). New column `gate1_atr_mult`
(`trades`/`backtest_pending_orders`) carries the swing size through to a limit order's
fill exactly like `gate1_auto_state`/`gate1_agree` already do; existing rows stay `NULL`
(they were all run at the old hardcoded 2.0, but this is **not** backfilled) — the
Results/Saved-Backtests gate-1 agreement breakdown is grouped by `gate1_atr_mult` (a
`NULL` row groups under its own `'unset'`/"legacy" bucket) so a session with orders at
more than one swing size never reports one combined number blending them. Not yet
verified from this environment: the exact badge text at 3.0 vs 2.0 against a real BTC 4H
replay side-by-side with the real TradingView indicator (same standing limitation as
v3.24.0/v3.24.1), and a real browser login/logout settings-persistence round trip — the
harness's own proof (`drive-v3250.mjs`) is a full page reload against the mock, which
exercises the same server-round-trip mechanism but isn't a real login.

**Fixed-spacing replay chart + auto-follow (v3.26.0).** Fixes candle spacing changing
mid-replay. Root cause wasn't drift during a plain, hands-off Play/Next Bar (a direct
30-bar probe against the pre-fix code showed bar spacing already numerically stable
there) — it was that the per-step `setVisibleLogicalRange()` call (`btSetVisibleRange()`,
removed this release) had no notion of the trader having manually zoomed/panned, so the
very next step yanked the view straight back to the fixed window, which is what actually
reads as "stretching." `btApplyFixedTimeScaleOnce()` now sets `barSpacing`/`rightOffset`
as real `timeScale` options exactly once, on session open/resume/rewind/display-timeframe
switch (`btLoadCandleWindow()`'s new `resetView` param — `false`, the default, on a plain
`btAdvance()`); every step after that only ever calls `btScrollToLive()`
(`scrollToPosition(BT_RIGHT_MARGIN_BARS, …)` — confirmed directly against this exact
Lightweight Charts build that a POSITIVE value is "margin to the right of the latest bar"
and that `scrollPosition()`'s own zero is flush against the edge, NOT already offset by
`rightOffset`), and only while `btAutoFollow` is true. Panning/zooming the chart by hand
sets `btAutoFollow = false` (`btOnVisibleRangeChange()`, subscribed once — comparing
`scrollPosition()`/`barSpacing` against their own just-applied targets, same inference
technique `btMaybeNudgeAutoScale()` already established for the price axis); a step while
paused leaves the view untouched. The reintroduced "Jump to Latest" button
(`pages/backtest.php`, removed in v3.20.11 on since-invalidated reasoning) resumes it —
deliberately an instant `scrollToPosition(…, false)`, not animated: an animated scroll
fires the same range-change event on every in-between frame, each of which would
otherwise read as "not at the live edge" and re-pause auto-follow mid-animation, fighting
the button that's supposed to resume it. Also fixed in the same release: a resize-
ordering bug where `resizeTvChart()` ran AFTER the first fixed-spacing computation on
session open (so that computation could read a stale/transitional container width, then
the canvas resized afterward without re-fitting); a `toggleBtAutoplay()` race where two
overlapping `btAdvance()` calls under real latency could render an earlier window after a
later one; and `chart.js`'s own plain-browsing `loadOlderCandles()` pagination no longer
fires during an active backtest session, where it isn't replay-aware and could grow/
corrupt the fixed lead-in window. Investigated and confirmed already correct, no change
needed: drawing anchors (`{time, price}`, converted to pixels fresh every render via
`btTimeToX()`/`btPriceToY()`, never pixels, never clamped off-screen); future candles are
never in the dataset (`BacktestController::getCandles()`'s own `replay_cursor_ms` clamp);
the price axis's `autoscaleInfoProvider` already derives its natural range from
Lightweight Charts' own visible-bars computation. Not yet verified from this environment:
a real mouse-driven pan/zoom in an actual browser (the dev-time probes drove the
Lightweight Charts API directly, not real pointer events) and the full acceptance
scenario (BTCUSDT 1H at Apr 08 18:00, Play at 1x for 30 bars) against live data.

**Double-click re-fit fix (v3.26.1).** A real-browser Playwright re-verification of
v3.26.0 found a second trigger for the same "chart stretches" symptom that release's own
audit missed: `js/chart.js`'s `initTvChart()` wires `container.addEventListener('dblclick',
…)` unconditionally on `#tv-chart`, calling `fitContent()` — reachable during an active
backtest session (the container is shared), and never gated the way the file's
`subscribeVisibleLogicalRangeChange` handler already was. Fixed: the handler now checks
the same `window.btFetchCandlesOverride` signal and calls `btJumpToLatest()` instead
during an active session — restores the fixed bar spacing, resumes auto-follow, scrolls
to the live edge, never fits. Falls through to the original `fitContent()` otherwise.
Full audit of every other `fitContent()`/`setVisibleLogicalRange()`/`setVisibleRange()`
call site in `chart.js` (per the briefing): all of them — `loadInitialWindow()`'s own
`fitContent()`, `resetChartZoom()`, `onChartTimeframeChange()`'s `setVisibleRange()`
fallback, `onChartTimezoneChange()`'s `fitContent()` — belong to this file's own
standalone "Chart" page, which has had **zero** route/button/element wiring to reach it
since the v3.20.0 Chart→Backtesting rename (confirmed by tracing every caller, not
assumed — `resetChartZoom()` specifically has zero callers anywhere in the repo). No
change needed there. Verified via new `tools/ui-harness/drive-v3261.mjs` (real mouse
events): double-click on empty chart area is a no-op on spacing; double-click after a
manual pan acts exactly like Jump to Latest; double-click on an existing drawing still
opens its settings popover (pre-existing `btOnDrawDblClick()` `stopPropagation()`
precedence, untouched). The next, separate piece of the original briefing — letting the
trader scroll back through real history during replay without a tick discarding what's
already loaded — is deliberately **not** part of this release; see that section's own
notes once it ships.

**1H replay history scroll-back (v3.27.0).** This is that promised separate release.
`btLoadCandleWindow(resetView)` now branches: `true` (open/resume/rewind/display-
timeframe switch) still does the original full replace; `false` (a plain advance) fetches
just `BT_TAIL_FETCH_BARS=5` candles and merges them into the EXISTING
`chartState.candles` via `btMergeCandleTail()` (a fetched row's time equal to the current
last loaded candle replaces it in place — the still-forming display-timeframe bar filling
in further, matching `BacktestController::getCandles()`'s own partial-bar synthesis
exactly — a greater time appends it) instead of discarding everything the trader has
scrolled back to on every single tick. `js/chart.js`'s `loadOlderCandles()` (scroll-back
pagination, disabled entirely for an active session in v3.26.0) is re-enabled — it
already routed through `window.btFetchCandlesOverride` → `get_backtest_candles`, so
re-enabling it is exactly "scroll-back loading, still clamped server-side to the replay
cursor" with no new endpoint needed. `btEnforceCandleCap()` (5000-bar cap) trims from the
front only when safely outside the current visible range (visible `from` minus a 50-bar
buffer) — unconditionally safe during an active Play run (old history is always
off-screen), computes a safe trim of 0 and defers while the trader has scrolled back into
real history, never disturbing what's on screen. The price axis's existing "no vertical
bounce" widen-only stabilizer (`btInstallPriceRangeStabilizer()`, v3.20.10) now only
applies while `btAutoFollow` is true — panned away, it passes Lightweight Charts' own
natural per-frame autoscale straight through instead of holding a range built from a
different part of history, and `btResetPriceRangeStabilizer()` fires on every transition
back to following so the next live-edge view starts clean. Root-caused the reported
"blank 1H view after ~900 bars" via a direct Lightweight Charts repro, not guessed: a DST
"fall back" transition in the trader's own display timezone (e.g. America/New_York every
November) makes `toDisplaySeconds()` (`js/chart.js`) produce the identical shifted second
for two different real UTC candles — confirmed to throw inside `series.setData()` and
blank the chart entirely. Fixed in `candlesToSeriesData()`, the one place every candle
array converts before `setData()` — each shifted second is clamped to strictly exceed the
previous one. A competing theory (a sparse/gapped server response collapsing the chart)
was investigated and ruled out by reading `BacktestController::fetchStoredCandles()`'s
actual SQL — it's a row-count `LIMIT`, not a time-window one, so a real data gap just
reaches further back in calendar time for the same row count. Verified end-to-end
(`tools/ui-harness/drive-v3270.mjs`, 12 pre-existing drivers unedited): Play ~900 bars
with bar spacing/auto-follow sampled at every 100-bar checkpoint, a real mouse-drag
scroll-back far enough to actually trigger `loadOlderCandles()`, a drawing's anchors
confirmed byte-identical and still rendering over its own real candles throughout, the
price axis confirmed in the same ballpark as the actually-visible candles, and Jump to
Latest confirmed still working afterward. Not yet verified from this environment: a real
double-click/drag against real BTCUSDT 1H data on the live site.

### Risk Ladder Editor (v3.27.2)

Before this release, `risk_ladder_tiers` was write-only through hand-run migrations —
`ChallengeController::add()` never inserted a row for a new challenge, and no controller
or UI ever wrote to the table at all, which is why only challenge 6 (Bitfunded Altcoin)
ever had an active ladder and every other challenge's Risk Calculator showed `—` for
Risk %/Risk $/Position/Margin/Stops to Fail (all cascade from
`helpers.php::ladderTierForBalance()` returning `null` on zero active rows for that
`challenge_id`). Fixed on both ends:

**New challenge creation** now requires one typed risk % — no hidden default —
seeded as a single `$0+` open-ended tier in the same transaction as the `challenges`
insert (`ChallengeController::add()`). A challenge can no longer exist with zero ladder
rows.

**Risk Ladder editor** (`modals/challenge-modal.php`'s `#ch-ladder-editor-wrap`, shown
only when editing an existing challenge — a brand-new one shows the single required-%
field instead, `#ch-seed-ladder-wrap`) — add/remove tiers via `+ Add Tier`/🗑;
`lower_balance` is never typed, it's always derived from the previous tier's
`upper_balance` (`js/challenges.js::renderLadderEditorRows()`), which makes a gap or
overlap impossible to create in the UI rather than just caught on save.
`ChallengeController::saveLadder()` validates server-side too
(`validateLadderTiers()`): no gaps, no overlaps, first tier starts at exactly `$0`, only
the last tier may be open-ended, `0 < risk_pct <= 10`. Saving deactivates the previous
active rows and inserts the new ones — same `active=0` history pattern challenge 6's own
rows 1-3 already established by hand — and never touches any other challenge's rows.
An empty tier list is a valid, deliberate "clear the ladder back to unconfigured" save,
not an error.

**Calculator fallback** (`CalculatorController::autoRiskPreview()`'s new
`manual_risk_pct` param, `js/calculator.js`) — when a challenge has zero active tiers,
the Risk % field becomes a clearly-labelled, editable input instead of staying blank
forever; typed fresh every time, same one-shot convention as Leverage/Entry Price on the
same panel, never persisted to `risk_ladder_tiers`. A real ladder tier always takes
priority when one exists — `risk_pct_source` (`'ladder'`/`'manual'`/`null`) in the
response is what the "(manual %)" tag on the Risk output reads.

Deliberately **not** done this release: hyrotrader trial, Bitfunded BTC, and Bitfunded
tradefi were NOT auto-filled with any ladder — their tiers stay empty until set through
this editor. Challenge 6's own $9,250/$9,500 thresholds (tied to Altcoin's specific
balance/drawdown limits) were not copied onto any other challenge.

**Migration-runner note from the same investigation**: `migrate.php`'s `mode=run` was
already confirmed correct on both counts the briefing suspected — it never marks a
migration `applied` unless every statement in it succeeded, and a SQL error was already
captured in `schema_migrations.error_message` and shown in that run's own result list.
The real, narrower gap: a migration that failed on a *previous* run showed as plain
"pending" on every *later* `mode=status` check, with no sign anything had gone wrong.
Fixed directly — `mode=status` now shows "failed previously — retryable" plus the
recorded error inline for exactly that case (`$pendingDetail` in `migrate.php`). Also
confirmed independently: the live `risk_ladder_tiers` rows for challenge 6 (`$0–9,250 /
$9,250–9,500 / $9,500+`) don't match the only migration that seeds them
(`2026_09_19_0001`, which seeds `$0–9,500 / $9,500–10,000 / $10,000+`) — someone
hand-corrected the live ladder at some point, bypassing migrations entirely, the same
pattern as the `2026_10_19_0001` `lot_size` ALTER that had to be run by hand in
phpMyAdmin. No migration file in this repo reproduces the live ladder's real thresholds.

### Bitfunded Transaction History: margin-era funding double-count (v3.27.3)

Bitfunded's Transaction History paste comes in two formats, and which one a given account
uses is a fact about the data, never a hardcoded date. **Margin era**: Open Position
carries the real margin as a negative Amount; Close Position returns margin+PnL with
funding already netted out of it; Funding Fee rows in this era are informational and don't
move the Balance column. **Zero era**: Open Position is always `0.0000`, Close Position
carries only realised PnL, and Funding Fee rows move the balance directly. Before this
release `parseTransactionHistory()` (`includes/bitfunded_parser.php`) summed every Funding
Fee row into the challenge-level total regardless of era — on a ledger spanning both (the
Bitfunded "15 Minutes Entry" challenge's full history), this double-counted the margin-era
rows already folded into their own Close Position's returned amount, a real 17.45
overcount. Bitfunded Altcoin never showed this because its entire history is zero-era.

**Fix**: `bf_era_cutover_timestamp()` pairs each symbol's Open/Close Position rows FIFO in
chronological order (ties on an identical Time broken by paste order, so the real ledger's
same-timestamp double-fill case collapses into one open slot) to find, for every Close,
whether its own Open had a non-zero Amount. The cutover is the latest such Close's own
Time — margin-era Funding Fee rows at or before it are excluded from
`parseTransactionHistory()`'s `funding_total` (still what `confirm()` writes wholesale to
`challenges.funding_adjustment`, replacing it each import as before); rows after it are
counted exactly as before this fix. A paste with no non-zero Open Position row at all (every
pre-fix ledger) gets a null cutover and is completely unchanged. `bf_attribute_funding()`
(the per-trade, display-only `trades.funding` figure) now branches the same way: the
existing open-margin/returned-margin/pnl formula for a margin-era position, a sum of
Funding Fee rows inside the position's own open→close window for a zero-era one (Funding
Fee rows carry no symbol at all, so this is a time-window sum, not a per-symbol one — a
non-issue for correctness since this value never feeds `net_pnl` or `funding_adjustment`,
same v3.18.1 division as before).

`parseTransactionHistory()`'s return gained `funding_excluded_count`/`funding_excluded_total`/
`funding_counted_count`/`funding_counted_total`/`era_cutover_time`, surfaced in the Bitfunded
import preview (`js/bfimport.js`) as an explicit "N funding rows excluded as margin-era"
line so the rule applied is visible, not trusted blind. No schema change — this is parsing
logic only, no migration shipped or needed.

Verified against the real ledger this was built for (`ledger-15min-entry.txt`, 876 rows,
not committed to this repo): cutover `2026-01-26 23:36:16`, 201 Funding Fee rows excluded
(`-17.4617`), 188 counted (`+4.5880`); Recharge + every Open/Close Position amount + every
fee + only the counted funding rows = `9240.3604` against the ledger's own final Balance
column `9240.3514` (0.009 off, inside the $0.05 tolerance) — the pre-fix sum would have been
`9222.8987`, wrong by 17.45, matching the incident exactly.

**This release's own stated "margin-era funding lives inside each affected trade's own
`net_pnl`" turned out to be false on live — fixed in v3.27.4 below.** v3.27.3 correctly
excluded margin-era funding from `challenges.funding_adjustment`, but never actually
routed it anywhere else: `confirm()` still computed every trade's `net_pnl` from Position
History's own gross `pnl - fees`, and that `pnl` is gross of the exact same funding margin
era already nets out of Close Position's own returned amount. The money didn't double
count — it just vanished. Acrob caught this immediately on the first live re-import (a
real $17.66 "flagged" mismatch in the import preview that should have reconciled).

### Margin-era funding attribution, per trade (v3.27.4)

Closes the gap above. `bf_reconcile_trade_funding()` (`includes/bitfunded_parser.php`) is
the new single entry point `BitfundedImportController::preview()`/`confirm()` call per
position instead of a direct `bf_attribute_funding()` call. For a margin-era position
(every matched Open Position row's Amount non-zero): `realised_pnl` is read straight off
the ledger — Close Position's own Amount plus the SUM of every matched Open Position row's
own Amount (`bf_find_open_position_rows()`, new — a same-symbol, same-exact-second group of
Open rows, the real ledger's documented double-fill case, is summed as multiple fills of
one position, never picked or averaged) — exact to 4 decimals, no dependence on whatever
Bitfunded's own card rounds "Realized PnL" to. `funding = cardPnl - realised_pnl`.
`net_pnl = realised_pnl - fees` for these trades now, not `cardPnl - fees`. `trades.pnl`
itself is left untouched regardless of era — `matchAll()`'s own re-import matching compares
an incoming paste's `pnl` against the STORED `trades.pnl` within a tight 0.01 tolerance;
writing the ledger figure there instead would make every margin-era trade fail its own
re-import match by the full funding amount. Zero era (or ledger rows not found/ambiguous
for a position) is unchanged — `realised_pnl` falls back to `cardPnl`, funding falls back
to `bf_attribute_funding()`'s own existing zero-era window-sum. Deliberately **not** done
this release: the same ledger-exact treatment for zero-era trades too (would close the
remaining ~0.2 cent-rounding gap between Bitfunded's card PnL and the ledger's own Close
Position amount) — judged lower-priority/more invasive than this release's actual bug, left
as-is per the briefing's own explicit permission to do so.

`challenges.funding_adjustment` is unaffected by this release — it's still
`parseTransactionHistory()`'s own counted (post-cutover) `funding_total`, entirely separate
from this per-trade figure. Margin-era funding now lives inside each affected trade's own
`net_pnl`; zero-era funding lives in `funding_adjustment`; the two never overlap. Re-running
the same import twice is idempotent by construction — every value here is a deterministic
function of the pasted data, nothing is additive or stateful across imports (`confirm()`
still *replaces* `funding_adjustment` wholesale, as before). Import preview gained a
`margin_era_funding` count/total and a "Margin-era funding attributed to N trades" line
(`js/bfimport.js`); the Trade Log table and trade detail panel both gained a `Funding`
field (`pages/trades.php`, `js/trades.js`) — previously written to `trades.funding` but
never shown anywhere in the UI.

Verified structurally against the real ledger (not the real Position History cards, which
aren't available in this environment): the exact TRX figure already verified in v3.27.3/
v3.17.3 (open margin 3488.4954, returned 3394.5281, card loss 91.288 → funding 2.6793) is
reproduced bit-for-bit by the new function; a synthetic double-fill fixture modeled on the
real ledger's own documented case confirms two same-second Open rows are summed, not
picked; and every one of the real ledger's 56 actual margin-era positions (FIFO-paired the
same way `bf_era_cutover_timestamp()` already does) resolves to the margin branch through
the real `bf_find_open_position_rows()`/`bf_find_position_row()` matching path, not a
hand-picked example. The full aggregate acceptance numbers from the briefing (margin-era
funding ≈ `-17.4617` across the real 120 cards, final balance `9240.36`) need Acrob's real
Position History paste to confirm independently of the live re-import already planned as
this release's own after-the-fact check.

### Strategy/tag filter + bulk tagging + drawdown fixes (v3.28.0)

Built for the "signal-follow" use case: a trader wants a group of real, balance-counting
trades (e.g. 12 copied from a YouTuber's signals, not his own FSA five-gate rules) excluded
from his own performance stats without touching the challenge's account-level truths.

**Bulk "Set Strategy"** (`TradeController::bulkSetStrategy()`, `bulk_set_trade_strategy`) —
checkboxes + a "Set Strategy (N)" button in the Trade Log (`pages/trades.php`,
`js/trades.js`), the same single-field write the pencil-icon edit form already made one
trade at a time (`trades.strategy_id`, never touched by the Bitfunded importer — confirmed
re-import-safe before this release even started). `challenge_id` is an **exact match**
(never the `(challenge_id=? OR challenge_id IS NULL)` reading pattern) so a legacy
no-challenge trade can never be bulk-touched by accident; an id that doesn't belong to the
submitted user+challenge is silently excluded, not an error — the response's `updated`
count can be lower than the selection if it went stale. `confirm()` before running shows
how many trades will change.

**Strategy filter on Statistics/Dashboard** (`StatsController::strategyFilterClause()`,
`get_stats`'s new `strategy_filter` param — `all` default, `none`, a numeric strategy id,
or `exclude:<id>`) — reuses the existing `trades.strategy_id`/`strategies` mechanism, no
new tagging concept. Applied to `$where`/`$chWhere` uniformly, so it covers every
performance figure (win rate, net P&L, profit factor, avg R, streak, the cumulative/
drawdown curve, every breakdown table) by construction. **Deliberately excluded**:
`challengeBalance()` (not even called from this file), `dd_pct`/`current_drawdown_pct`
(read the challenge row via `staticDrawdownPct($ch)` — a 'trailing'-type challenge's own
banner is recomputed from `$whereNoStrategy`, a second, pre-filter-only cumulative pass,
specifically so it can't be changed by tagging), the risk ladder (a different controller
entirely), and today's daily-loss check (its own always-separate inline query). Dropdown
UI (`js/app.js::populateStrategyFilterSelect()`, shared by `stats.php`/`dashboard.php`)
lists "All trades" / "No strategy" / each strategy / "All except \<strategy\>" for each
one. `renderScopeCaption()` states the active filter so what's shown never looks silently
narrowed.

**Drawdown curve no longer flatlines on an all-losses stretch** —
`StatsController::getStats()`'s per-trade `$cum[]` (`:121`, used for both the dashboard
curve and `max_drawdown_pct`) guarded `$dd`'s computation on `$peak > 0`, not just
`$starting_bal > 0`. `$peak` starts at 0 and only rises on a profitable stretch; an
all-losses account (confirmed live: TradeFI, 12 trades, -884.42) never has one, so `$peak`
stayed exactly 0 forever and every single row's `$dd` was forced to 0 despite real, growing
losses. Fixed by dropping the `$peak > 0` half of the guard — `$peak === 0` ("never been
above the starting point") is a legitimate state, not a divide-by-zero. `max_drawdown_pct`
needed no separate fix; it's `max(array_column($cum,'drawdown'))` over the same corrected
array.

**Sidebar "DD: X%" badge no longer stuck at its placeholder** — `index.php` hardcodes
`dd-fill`/`dd-label`/`dd-max-label` to a literal 0%, and the only code that ever set them
to a real number was `dashboard.js::loadDashboard()`, which only runs once the Dashboard
page itself loads. A session that opened on any other page first (e.g. Trade Log) showed
the dead placeholder the whole time. Fixed by adding the same `dd_pct` figure (via
`ProfileController::getUser()`'s new field, `staticDrawdownPct($ch)` — the same helper
`StatsController`'s own figure already used, one implementation) to
`js/challenges.js::updateSidebarFromUser()`, which already runs on every page load
(`app.js`'s `DOMContentLoaded`, right after `get_user` resolves). `dashboard.js`'s own
pre-existing (and now redundant, but harmless and consistent with how `sidebar-balance` is
already set in two places) copy was left as-is rather than removed, to keep this release's
blast radius to exactly what was asked.

No schema change, no migration. Verified with a disposable local integration test (not
committed — needs a local MySQL/MariaDB instance, which this environment happened to have
one of, confirmed unrelated to this project before use, dropped again at the end): 29/29
assertions against the real controllers over a real HTTP loopback (`php -S`, needed because
CLI SAPI has no `php://input` at all for `bulkSetStrategy`'s real `jsonInput()`) — the
8.8442% drawdown figure (matching the account-level banner, not 0) on an all-losses 12-trade
series; the strategy filter's 12/0 split before and after tagging; `challengeBalance()` and
`dd_pct`/`current_drawdown_pct` genuinely unchanged by both tagging and every filter value;
`strategy_id` surviving a re-import-shaped matched-row `UPDATE`; and re-tagging the same
trades twice being idempotent.

### Strategies become assignable to specific challenges (v3.29.0)

Closes the gap the v3.28.0 work above exposed: a strategy belonged to the user, not a
challenge, so every strategy showed up in every challenge's dropdown — nothing stopped a
TradeFI signal-follow trade being tagged with an FSA strategy, or the reverse.

`strategies.applies_all_challenges` (new column, `TINYINT(1) NOT NULL DEFAULT 1`) plus a
new `strategy_challenges` link table (`strategy_id`, `challenge_id`, unique pair, `ON
DELETE CASCADE` both directions). **"All challenges" is explicit, never inferred from
zero assignment rows** — inferring it would mean a strategy deliberately scoped to one
challenge silently becomes "all challenges" the instant that challenge is deleted
(`strategy_challenges`'s own cascade removes its last row). A strategy stays scoped even
when every one of its assigned challenges is gone; it just has zero rows AND flag=0, so
it matches neither half of the validity rule for any challenge and appears nowhere until
reassigned — no extra code needed to detect that state, it falls straight out of the
rule. `helpers.php::strategyValidForChallenge()` is the one implementation of that rule
(`applies_all_challenges=1`, OR an explicit row for that exact challenge).

**Every existing strategy keeps working everywhere** — the guarded `ALTER TABLE`'s
`DEFAULT 1` means this is true immediately on migration, zero rows written to
`strategy_challenges` for anything that existed before this release. No trade's
`strategy_id`, no challenge's balance/drawdown figures, are touched by the migration.

**`StrategyBuilderController::getAll()`** (`get_strategies`) is the one endpoint every
caller still uses, now branching on an optional `?challenge_id=`: omitted (Strategy Lab,
backtest session setup, the Leaderboard — all deliberately unscoped per the briefing),
every strategy comes back unfiltered, each with its own `applies_all_challenges`/
`challenge_ids` so the Lab can render "All challenges" or the real names. Supplied (trade
form, bulk "Set Strategy", the Statistics/Dashboard filter), the same full list gains a
`valid_for_challenge` flag per strategy — callers filter their own dropdown to that flag,
except the trade form, which also always keeps a trade's own already-set strategy
visible even when invalid (never silently blanked), labelled "(not assigned to this
challenge)".

**`add_strategy`/`update_strategy`** accept `applies_all_challenges` (defaults true when
omitted — req #1's new-strategy default) and `challenge_ids` (only written when scoped).
Switching to "all challenges" clears any stale `strategy_challenges` rows for that
strategy, rather than leaving them to misleadingly suggest a scoped set later.

**The Phase-0 follow-up check**: `challenges.default_strategy_id` (the Pre-Trade
Checklist's own source) is explicitly **cleared to NULL** — not left pointing at an
invalid strategy — whenever `update_strategy` re-scopes a strategy away from a challenge
that currently defaults to it (`StrategyBuilderController::clearInvalidDefaultStrategyPointers()`,
run after the new assignment set is written, so it reads the post-update state). Chosen
over "keep it working" because a challenge whose own trade-form dropdown no longer
offers that strategy showing its checklist anyway would be the more confusing of the two
inconsistent states.

**Bulk "Set Strategy" now validates server-side too** (req #4) —
`TradeController::bulkSetStrategy()` calls the same `strategyValidForChallenge()` before
touching any row; a mismatch is rejected outright (no partial update across the
selection), not just hidden from the dropdown.

**Deliberately unscoped, per the approved Phase 0 plan**: the Strategy Lab's own list
(shows everything, each card labelled with its real assignment), the Leaderboard (already
had no `challenge_id` filter at all, by original design — cross-challenge performance
ranking), the Pre-Trade Checklist's lookup (resolves one specific id via
`default_strategy_id`, never a dropdown), and the backtest session setup picker
(`backtest_sessions` has no real FK to `challenges` at all, so there's nothing to scope
against).

Migration: `migrations/2026_10_28_0001_create_strategy_challenges.sql` — guarded `ALTER
TABLE` (information_schema check + `PREPARE`/`EXECUTE`, MySQL 8.4 has no `ADD COLUMN IF
NOT EXISTS`) plus a plain `CREATE TABLE IF NOT EXISTS`. Rollback: `DROP TABLE
strategy_challenges;` then `ALTER TABLE strategies DROP COLUMN applies_all_challenges;` —
safe in either order, nothing else in the schema references either object.

Verified against the REAL migration file (not a hand-built equivalent schema) on a
disposable local test database: run against a pre-migration shape with a pre-existing
strategy and trades already carrying its `strategy_id`, confirmed both completely
untouched afterward and the new column defaulting to 1. 30/30 integration assertions
against the real controllers over a real HTTP loopback, including both directions of the
acceptance criteria's own cross-challenge-visibility example, the bulk action's
server-side rejection with zero partial change (both mismatch directions), the
`default_strategy_id` cleanup, switching a strategy to "all challenges" clearing its
stale rows, a new strategy defaulting to all-challenges, and deleting a challenge
removing only its own assignment row (confirmed against a strategy assigned to two
challenges) without touching the strategy itself or any other strategy.

### New/Edit Strategy modal redesign (v3.29.1)

UI-only follow-up to v3.29.0 above — same API contract (`add_strategy`/`update_strategy`
still take exactly `name`/`applies_all_challenges`/`challenge_ids`), same migration,
nothing server-side touched. Replaces the old "Applies to all challenges" checkbox +
checkbox-list-in-a-tiny-scroll-box (`modals/strategy-builder-modal.php`) with a toggle
switch (`#sb-applies-all`, `role="switch"`) and a responsive grid of selectable
challenge tiles (`.sb-challenge-tile`, `role="checkbox"`), per Acrob's screenshot of the
live modal showing every checkbox floating at a different horizontal position with its
label small, grey, all-caps, and wrapping onto two lines.

**The reported "new strategy defaults to unchecked" bug was not in the code** —
`openStrategyModal(data=null)` already set the default true (`data ? ... : true`) in the
shipped v3.29.0 JS, and both real call sites (`pages/strategies.php`'s "+ New Strategy",
`js/strategies.js`'s own empty-state "+ Create Strategy") call it with no arguments. The
live screenshot most likely reflects a deploy/cache gap (see the "Current Version" note
above — a repo/tag bump never guarantees live actually pulled it) rather than a real
regression. The v3.29.1 toggle keeps the same default (`sbAppliesAll = data ? (...) :
true`), confirmed on by default via the new harness driver below.

Toggling "All challenges" off dims/disables the tile grid but **does not clear the
selection** — `sbSelectedChallengeIds` is kept as module state, not re-read from the DOM,
so switching back on then off again restores exactly what was selected before (req #2).
Save is disabled until a name is present and either All is on or ≥1 tile is selected,
with the reason always stated in plain words next to the button
(`updateStrategySaveState()`) — this replaces the old silent-failure path where saving
with nothing selected could create a strategy nobody can see. Edit mode shows a notice
before saving if re-scoping will clear a challenge's `default_strategy_id` (only when it
actually will — `updateStrategyDefaultNotice()`, reusing v3.29.0's own
`clearInvalidDefaultStrategyPointers()` server-side behavior, just surfaced client-side
first). Zero challenges shows the toggle alone with "Create a challenge first..." instead
of an empty grid. Strategy Lab list cards (`strategyChallengeChips()`,
`js/strategies.js`) now render the same "Used on: ..." wording + chip styling as the
modal's own summary line, one wording instead of two (req #9).

One real bug caught during development: re-rendering the whole tile grid on every toggle
replaced every tile's DOM node, which silently dropped keyboard focus (confirmed via the
harness — Space toggled a tile off, but a second Space/Enter right after did nothing).
Fixed in `toggleStrategyChallengeTile()` by mutating only the one affected tile's own
`aria-checked`/check-mark in place instead of calling `renderStrategyChallengeGrid()`
again.

No inner scroll box (`.sb-challenge-grid` has no `overflow-y`) — only `.sb-modal-body`
scrolls, and only if the viewport is short; `.sb-modal-footer` (summary + Save/Cancel) is
a flex-shrink:0 sibling outside the scrolling body, so it always stays visible. 2-column
grid collapses to 1 column under 480px. `prefers-reduced-motion:reduce` strips the
toggle-knob/tile transitions.

Verified via a new driver, `tools/ui-harness/drive-v3291.mjs` — unlike every other driver
in that directory this one needs no DB/PHP stub at all (the modal has zero backend
behavior of its own), so it builds a small standalone HTML fixture at run time by reading
the real current `modals/strategy-builder-modal.php`/`js/strategies.js`/`css/style.css`
directly off disk (plus `git show HEAD:...` of the same three files for the "before"
screenshots) rather than keeping a hand-maintained copy that could drift stale. 26/26
assertions: default-on toggle, dimmed/disabled tiles while All is on, Save
disabled+reasoned (missing name, then no challenge selected), the on/off/on round-trip
selection restore, the keyboard-focus regression above, edit-mode pre-fill, the
cleared-default notice shown/hidden correctly, the zero-challenges empty state, the
360px single-column layout, no independent scrollbar on the tile grid, and the sticky
footer staying inside a short viewport. `php -l`/`node --check` clean; duplicate-name
scan clean; full 13-driver suite passes (one driver hit a transient network-wait timeout
under shared-port contention running all 13 back-to-back, re-ran standalone immediately
after and passed clean — unrelated, no backtest file touched this release).

### Separate feeling lists per trade-journal phase (v3.30.0)

Acrob's point: how a trade feels with money still at risk is not the same set of states
as the reaction once it's closed. Before this release all three journal phases
(`pre_entry`/`during`/`post_close`) rendered the exact same 9-state
`includes/emotion_states.php::emotionStates()` list — confirmed, not assumed:
`journal_taxonomy.php`'s own doc comment said so outright ("the nine states are shared
across all three journal phases, not journal-specific"), and `js/trades.js`'s
`renderEmotionGrid(phase, selectedCode)` took a phase purely to scope DOM ids, reading
the one shared `window.EMOTION_STATES` global for all three.

**Before-Entry is untouched, per the briefing** — `emotionStates()` itself, its 9 codes/
labels/descriptions, and its order are all exactly what they were. **While-Open**
(`emotionStatesDuring()`, 9 new codes: `calm_trusting`/`anxious_stop`/
`hoping_reversal`/`greedy_add`/`wanting_out_early`/`tempted_move_stop`/
`checking_constantly`/`bored_impatient`/`fear_giving_back`) and **After-Close**
(`emotionStatesPostClose()`, 10 new codes: `accepting_plan`/`relieved`/
`satisfied_process`/`frustrated_angry`/`revenge_urge`/`regret_early`/`regret_late`/
`overconfident_win`/`flat_numb`/`eager_rebound`) are brand-new code strings, not reused
or aliased from the old shared list even where a new option is conceptually close to an
old one (e.g. `hoping_reversal` vs. the old shared `hoping`) — the old codes' own
labels/descriptions stay pinned to what Before-Entry has always shown, so they couldn't
be reworded for the new phases without changing what Before-Entry displays too.
`journalEmotionOptions(string $phase): array` is the one dispatcher mapping a phase to
its list, mirrored in JS by `emotionStatesForPhase()`.

**No migration** — both `trade_journal.emotion_code` and `trade_checkins.emotion_code`
are already free-text `VARCHAR(30)` with no server-side whitelist (`TradeController::
saveJournal()`/`saveCheckin()` just `trim()` whatever arrives), so a new phase list is
purely additive from the database's point of view.

**Old stored values are never dropped or silently remapped.** A code saved before this
release (any of the old shared 9, regardless of which phase it was saved under — a
During check-in could have `vengeful` from back when During rendered the same list as
every other phase) that isn't in its own phase's new list renders as one more chip
appended to that phase's grid, pre-selected, built from the exact same pill markup as
every real option — not a separate text-only fallback — with a one-line note identifying
it as "from an older list for this stage." `allEmotionCodes()` (PHP) /
`window.ALL_EMOTION_CODES` (JS, embedded by `index.php` the same way the three phase
lists are) is the merged lookup this resolves against; `emotionLabel()` (both the PHP
and JS copies) was widened from searching `emotionStates()` alone to searching this
merged set, so the read-only Trade Journal panel and the Check-In History timeline
(`js/trades.js`) pick up the fix automatically — one function, not four separately
patched call sites. Picking a different, current option for that phase simply overwrites
the stored code on next save, same as it always has; nothing rewrites existing rows in
bulk.

**Review Engine is unaffected, and was already not reading this data.** Investigated,
not assumed: `ReviewEngineController::ruleEmotionOutcome()`/`ruleNegativeStateFrequency()`
(the only emotion-aware insight rules) read `trades.emotion_tag` — a legacy, single-value
column that nothing has written to since v3.11.0 introduced the three-phase journal
(`TradeController::saveTrade()`'s column whitelist still includes it, but the trade form
has no field for it; `BitfundedImportController` inserts it as `NULL` explicitly). These
rules were already only ever reflecting pre-v3.11.0 trades' emotion data, never
`trade_journal`/`trade_checkins` — a separate, pre-existing gap, flagged for Acrob but
out of scope for this release. Statistics, Report Card, and the Leaderboard reference
neither column at all. `good_process` (the existing "Was this good process, regardless
of outcome?" Yes/No on `post_close`) was kept as-is, not duplicated with a second "Did I
follow my plan?" field, per Acrob's explicit instruction — the two questions already
overlap and the data model has no other natural slot for it without a migration.

Verified via a new standalone Playwright driver, `tools/ui-harness/drive-v3300.mjs` —
same no-DB-needed pattern as `drive-v3291.mjs`, except the embedded option-list globals
come from actually invoking the real `includes/emotion_states.php`/`journal_taxonomy.php`
functions via a generated one-shot `php` script (not hand-copied JSON), so the fixture
can't drift from what the server actually embeds. 15/15 assertions: Before-Entry's 9
codes unchanged, While-Open's 9 and After-Close's 10 new codes in the right order and
mutually disjoint from each other and from the old shared list, info-icon descriptions
render, an old During value (`vengeful`) and an old After-Close value (`invincible`, both
from the pre-v3.30.0 shared list) each show as a real pre-selected extra chip with the
"older list" note, `emotionLabel()` still resolves an old code to its label (the
read-only panel's own code path), selecting a current option clears the note, and a
newly saved After-Close code round-trips through `collectTradeJournal()` and shows
selected again on reopen. `php -l`/`node --check` clean, duplicate-name scan clean, full
14-driver suite passes.

### Bitfunded multi-fill matching + two trade-level sanity guards (v3.31.0)

Real incident: an ENAUSDT trade closed 2026-10-30 imported with `funding=-82.50` and
`net_pnl=+36.45` on a card that actually lost -46.04 — a real `Loss` showing green and
"profitable" on the dashboard.

**Root cause**: `bf_find_open_position_rows()` (`bitfunded_parser.php`) matched a
position's own Open Position fills by exact-second equality, falling back to a single
unambiguous row within 60s only when the exact match found *nothing*. ENAUSDT's own
fills landed on two different seconds (`14:24:19`/`14:24:20`) — the exact-match branch
found the `:19` row, returned immediately, and never reached the fallback that could
have caught `:20` too. The margin-era funding formula (`funding = cardPnl -
(closeAmount + openSum)`) then had an incomplete `openSum`, turning a real -82.50 of
missing margin into a fabricated "funding" number and a sign-flipped `net_pnl`.

**Fix**: `bf_find_open_position_rows()` now matches every Open Position row for the pair
within a flat `±BF_OPEN_FILL_WINDOW_SECONDS` (5s) window around the position's own
Opening Time — wide enough for a multi-second split fill, far narrower than the time gap
between two genuinely different positions of the same pair. Still excludes any candidate
separated from the target time by an intervening Close Position row for the same pair,
so the window can never reach across into an already-closed, unrelated position.
`net_pnl`'s own formula is unchanged (`realised_pnl - fees`, funding still display-only)
— this release fixes what feeds `realised_pnl`, not the formula itself.

**Funding-gap sanity guard** (`bf_reconcile_trade_funding()`): a margin-era funding gap
over `BF_FUNDING_GAP_MAX_PCT` (20%) of whichever is bigger, `|cardPnl|` or `|openSum|`
(floor `BF_FUNDING_GAP_FLOOR`, $5 — a small cardPnl next to a large locked margin is a
normal long-held, funding-dominated trade, not a red flag, confirmed by the pre-existing
SYM1 self-test fixture) now returns `era='flagged'`, `funding=null` (unknown, never a
guessed number), `realised_pnl` falling back to cardPnl, and a `flag_reason` string.
`BitfundedImportController` treats this exactly like an ordinary `matchAll()`
`'attention'` row — nothing is written, the existing attention card surfaces the reason,
no new UI needed.

**Sign-consistency guard** (`BitfundedImportController::signMismatchReason()`, used by
both `preview()` and `confirm()`): a `Win` result with negative `net_pnl`, a `Loss`
result with positive `net_pnl`, or an `r_multiple` whose sign disagrees with `net_pnl`,
is never saved silently — same 'attention' treatment, reason surfaced the same way.
`Break Even` is exempt (its own gross `pnl` is 0 by definition; fees alone routinely push
`net_pnl` slightly negative, which is expected, not a bug). `confirm()`'s response gained
`flagged_for_review` (plain string list) for both guards combined.

No schema change, no migration for the code fix itself — parsing/import logic only.
Self-tested directly against the real ENAUSDT fill-timing shape (`bitfunded_parser.php`'s
own self-test, run via `php includes/bitfunded_parser.php`): both fills found and summed,
a boundary case proving the window never crosses an intervening Close Position into a
different position, and the funding-gap guard firing/not-firing correctly against both a
synthetic bad match and the pre-existing real-ledger fixtures. `BitfundedImportController`
has no standalone self-test (needs a DB) — verified by tracing the exact arithmetic by
hand against the real incident's own reported numbers (see the repair migration below).

**Data repair**: the live ENAUSDT 2026-10-30 row needs correcting directly (not
re-import, which does not apply to this account's own live-only trades.funding
convention automatically — must be confirmed via `migrate.php?mode=run` like any other
data fix) — see `migrations/2026_10_30_0001_fix_enausdt_funding_gap.sql`. A one-time audit
query in that same file lists every other Bitfunded-imported trade whose funding looks
like it came from the same margin-gap mechanism (funding roughly equal to a plausible
Open Position sum rather than a small fee); nothing there is touched automatically —
Acrob reviews and approves each one before any further correction.

### Sign-consistency guard narrowed (v3.31.1)

v3.31.0's guard flagged *any* `Win` with negative `net_pnl`, with no distinction between
"fees alone did this" (normal — fees only ever subtract, so a small gross win can
legitimately net negative) and "something is actually wrong" (ENAUSDT's shape, where a
bogus margin-era `funding` reconciliation was the cause). Caught via a real account's
own ledger reconciliation: BTCUSDT row 122 (2026-06-21), `Win`, fees `19.9488`, net
`-9.18` — gross pnl was `10.7688`, entirely explained by fees, nothing to review. The
guard would have flagged it on every future re-import anyway, pure noise.

`BitfundedImportController::signMismatchReason()` now only flags the direction fees
*can't* produce: `Loss` (or negative R) landing net-POSITIVE — fees only subtract, so
there's no legitimate way for either of those to happen. `Win`-with-negative-net and
positive-R-with-negative-net are no longer flagged at all. The funding-gap guard
(unchanged) still independently catches the real failure mode this was meant to back up
— a large gap between the ledger-reconstructed PnL and the card's own PnL.

New self-test, `app/tests/bitfunded_import_sign_guard.php` (`php app/tests/
bitfunded_import_sign_guard.php`) — `signMismatchReason()` is pure logic on a class
whose constructor needs a real DB, so this instantiates via
`ReflectionClass::newInstanceWithoutConstructor()` and calls the private method via
Reflection, same "no DB, no network" convention as `includes/backtest_engine.php` and
`tests/gate1_parity.js`. 9/9 assertions, including the exact row-122 shape and its
positive-R analogue. No data touched — code-only patch.

### Risk Calculator: "Custom capital" mode (v3.32.0, Risk % reworked in v3.33.0)

New entry at the bottom of the Challenge dropdown (`__custom__`, separated from the real
challenges by a disabled divider option) — sizes a trade against a typed capital figure
with no challenge behind it at all, for "what if my account were $X" questions outside
any real challenge.

**Risk %** — **superseded by v3.33.0 below**: this release borrowed whichever real
challenge had an active ladder (only Bitfunded Altcoin); it no longer does that at all.

**Margin in Use** defaults to `$0` (no challenge, no open trades to sum) with an
optional "Margin already in use ($)" input. **Room to Fail** needed a choice between
hiding it or an optional dollar input — chose the optional **"Max Drawdown ($)" input**:
left blank, Room to Fail/Stops to Fail show `—`; typed, Room to Fail is that figure
directly (there's no trade history in Custom mode to subtract losses from, so the full
typed allowance IS the room) and Stops to Fail divides it by the computed Risk $, same
as every other mode. The **header strip** (Today/Week/Losses today/Daily P&L) and **Open
Positions** panel show dashes/an explanatory empty state instead of whatever the
previously-selected challenge last showed. **"Use in Trade Form →"** needed no change —
it only ever took a computed `margin_usd`, never a `challenge_id`, so it already opens
the trade form against the user's real active challenge with the custom-sized margin
pre-filled.

### Custom capital gets its own independent risk ladder (v3.33.0)

v3.32.0's Custom capital mode borrowed Risk % from whichever real challenge had an
active ladder — Acrob's point: Custom capital should be fully independent, with its own
ladder, not tied to Bitfunded Altcoin's. `CalculatorController::customRiskPreview()` no
longer queries `challenges`/`risk_ladder_tiers` at all (zero DB calls in this method
now) — Risk % comes entirely from a ladder typed in the UI (`js/calculator.js`'s new
`calc-custom-ladder-wrap` block, below the capital inputs) or a flat risk % shortcut used
only when that ladder is left empty. A non-empty ladder always wins over the flat %.

**Ladder editor**: each row is just "From balance ($)" + "Risk %" — the next row's own
From is implicitly the previous tier's upper bound, so there's no gap/overlap to create
in the UI. `+ Add tier` / a `×` remove per row (minimum one row — removing the last one
clears it instead of leaving an empty list), and a `Load default ladder` button that
fills in the 0.25% / 0.5% / 1% template (`CALC_DEFAULT_LADDER` in `calculator.js`) rather
than leaving the ladder blank by default — Acrob's own call, since that's the one real
ladder (Bitfunded Altcoin's) he actually uses most. Typing a row only mutates in-memory
state (`updateCalcCustomLadderRow()`); the row DOM is only rebuilt on add/remove/load-
default, same "don't destroy focus mid-keystroke" fix v3.29.1 already established for
the strategy-challenge tile grid.

**One shared tier-selection rule, not two.** The actual "which tier matches this balance"
logic (highest `lower_balance <= balance`) was extracted into a new pure
`helpers.php::tierRiskPctForBalance(array $tiers, float $balance): ?float`.
`ladderTierForBalance()` (real challenges, DB-backed) now delegates to it instead of its
own copy of the loop — same SQL query, same external behavior, verified unchanged against
Bitfunded Altcoin's documented live thresholds and the three challenges with zero ladder
rows. `ladderTiersForDisplay()` (the Risk Rules panel's own tier-with-`is_current`
renderer) now takes a tier array directly instead of querying DB itself, so Custom
mode's own typed-and-validated ladder can reuse it too; `getRiskStatus()` was updated to
fetch the rows itself first, no behavior change.

**Server-side validation** (`helpers.php::normalizeCustomLadder()`) never rejects a typed
ladder outright — it sorts ascending, clamps a negative "From" or an out-of-0–100-range
Risk % (with a warning), drops an exact duplicate "From" (keeping the first), and forces
the lowest tier to start at `$0` if it doesn't already. A Risk % over 5% is left exactly
as typed but still flagged — valid, just unusual for a prop account. Every fix/flag comes
back as a `warnings` string array, rendered in the ladder editor's own hint line alongside
the "Add a risk % or ladder" message shown when neither a ladder nor a flat % resolves to
anything.

**Verification**: no live MySQL database or real browser is reachable from this
environment. Verified instead with a standalone PHP assertion script (25/25) against the
briefing's own worked example — ladder `0→0.25% / 9250→0.5% / 9500→1%`, capital
5000/9300/10000 → 0.25%/0.5%/1%, Risk $12.50 at 5000 — plus every validation edge case
(shuffled input, negative From, out-of-range %, >5% flag-not-block, duplicate From,
non-zero lowest tier, empty input), and a throwaway `php -S` loopback hitting the real
`customRiskPreview()` method directly (it needs no DB connection at all now) for
ladder-only / flat-only / both-together (ladder wins) / neither / invalid-capital /
margin-and-max-drawdown / high-risk-warning — all matched expected output exactly.
`ladderTierForBalance()`'s own real-challenge behavior was confirmed unchanged by
feeding `tierRiskPctForBalance()`/`ladderTiersForDisplay()` tier rows shaped exactly like
Bitfunded Altcoin's documented live ladder and the three challenges with an empty one —
not a live DB round-trip, since this PHP install has no SQLite driver and no local MySQL
server to stand one up. Acrob should click through all four real challenges plus Custom
mode once deployed.

One new backend action, `custom_risk_preview` (`CalculatorController::customRiskPreview()`),
handles both the always-visible status figures (balance/risk %/margin-in-use/available-
margin/ladder tiers — computed even before a stop % is typed) and the stop%-dependent
sizing outputs in one call, since there's no real challenge_id to split a status call
from a preview call the way `getRiskStatus()`/`autoRiskPreview()` do for a real
challenge. The last typed capital is remembered via `localStorage` key
`fc_calc_custom_capital` (restored when Custom capital is re-selected) — calculator-only,
nothing written to the database. No schema change, no migration.

### Multi-account hardening, Phase 1 (v3.34.0)

A findings report investigating multi-account support (no code changes, that turn) surfaced
one confirmed, exploitable cross-user bug and a few smaller hygiene gaps. This release fixes
all of them. No schema change, no migration.

**The confirmed bug**: `TradeController::saveTrade()`'s update path (`update_trade`) did the
main row's own `UPDATE trades SET ... WHERE id=? AND user_id=?` correctly, but never checked
whether that UPDATE actually matched anything before continuing — `$finalTradeId` was set to
the submitted id regardless, and everything after it (`trade_variables` delete+insert,
`saveJournal()`'s upsert into `trade_journal`/`trade_checkins`, `persistTradeRiskFields()`'s
own `UPDATE trades`) trusted that id blind. Any logged-in user could tamper with another
user's trade's journal entries, strategy-variable answers, check-ins, and risk/sizing
columns just by submitting a different (easily enumerable, since `trades.id` is one global
auto-increment) trade id. Fixed with one up-front ownership gate (`SELECT id FROM trades
WHERE id=? AND user_id=?`, `jsonError('Trade not found.')` if it doesn't match) before
anything else in that branch runs — same SELECT-then-proceed pattern already used
everywhere else in this codebase (e.g. `ChallengeController::update()`).

**Defense in depth on the two shared helpers**: `helpers.php::persistTradeRiskFields()` now
takes a required `$userId` and scopes its own `UPDATE trades` with `AND user_id=?`; both of
its callers (`TradeController`, `BitfundedImportController::confirm()`) were updated to pass
it — in both cases the id they already pass was genuinely owned by that user before this
change (`BitfundedImportController`'s own ids always come from a challenge already validated
as owned in `parseRequest()`, or from an INSERT it just made with that same user_id), so this
is hardening, not a behavior change for either. `saveJournal()` (private, exactly one call
site) had its own unscoped `SELECT result FROM trades WHERE id=?` scoped by `user_id` too.
Checked every other caller of both — `saveJournal()` has none; `persistTradeRiskFields()`'s
one other caller was already safe — no second instance of the bug exists anywhere else in
this codebase (an extensive audit of every controller found none, written up in the
findings report this release closes out).

**`get_user` no longer returns the account's own password hash** (`ProfileController`) —
confirmed first that nothing in `app/js/` ever read it.

**`BacktestDrawingController::update()`** now verifies `linked_trade_id` (against
`trades.user_id`) and `linked_order_id` (against the drawing's own `backtest_pending_orders.
session_id`) before writing either — previously only `validId()`'s positive-integer check
ran, so a foreign id could be saved (low real-world impact, since nothing reads through that
id to expose another user's data — still worth closing). An id that doesn't resolve is saved
as `null`, not rejected outright, so the rest of a points/settings update in the same call
still goes through.

**Orphan-trade guard**: logging a brand-new trade (`add_trade`) with no active challenge now
fails with `'Create a challenge first — a new trade needs an active challenge to belong to.'`
instead of silently inserting `challenge_id=NULL` — the findings report flagged this as a
real trap: a NULL-challenge trade reads as belonging to EVERY challenge the account ever
creates afterward (the shared `challenge_id=? OR challenge_id IS NULL` scoping rule). Editing
an existing trade is unaffected; this only gates a brand-new insert. The report also asked
for a count of any existing `challenge_id IS NULL` rows across all users — **not run**, no
live database is reachable from this environment; the exact query is in that report for
Acrob to run himself, and no data was touched here either way.

**Tested** via a new `app/tests/trade_ownership_guard.php` self-test (16/16 assertions,
`php app/tests/trade_ownership_guard.php`) — no real database, no network. Each of three
cases (cross-user attempt, the caller's own legitimate update, a nonexistent id) runs the
real `TradeController::update()` in its own PHP CLI subprocess against a tiny fake PDO
(`ReflectionClass::newInstanceWithoutConstructor()` + injecting `$db`/`$uid` directly, same
DB-less convention as `app/tests/bitfunded_import_sign_guard.php`) — run as a real subprocess
specifically so the stubbed `jsonError()`/`jsonResponse()` can call a real `exit()`, matching
production exactly, rather than an in-process exception trick that `saveTrade()`'s own
`catch (Throwable $e)` would otherwise intercept. Proves: a cross-user id is rejected before
the main UPDATE or any side table is touched; the caller's own update still reaches every one
of those writes with the right ids; a nonexistent id is rejected the same way. Could not run
this against a real MySQL server — none reachable from this environment, stated plainly
rather than assumed covered. Regression (creating a trade, editing a trade, saving a journal,
the calculator flow) verified by re-reading the full changed method end to end — every
existing branch is untouched except the new guards, which only add an early, clearly-worded
exit for exactly the cases described above.

### Email: verification resend, password reset, Gmail SMTP, registration gate (v3.35.0)

A Stage 1 read-only diagnosis (that turn, no code changes) found the real reason
verification/reset email never actually sent: `includes/auth.php::smtpSend()` hardcoded
`ssl://fundedcontrol.com:465` — this app's own web server's hostname, resolving to its own
Hetzner IP, not a mail server. Public DNS for `fundedcontrol.com` showed only Namecheap's
free Email Forwarding (MX → `eforward*.registrar-servers.com`, SPF authorizing only that
same forwarding infra, no DMARC, no discoverable DKIM) — nothing capable of outbound
authenticated SMTP existed at all. All three SMTP ports (25/465/587) were confirmed
externally unreachable on the VPS at diagnosis time.

**Sending provider, Acrob's choice**: Gmail SMTP (`smtp.gmail.com:587`, STARTTLS, an app
password), from `fundedcontroll@gmail.com` — not the originally-discussed Namecheap Private
Email, which stays a documented option for later. `smtpSend()` now reads six config.php
constants instead of hardcoding anything, so switching provider (e.g. to Brevo later) needs
zero code changes:

| Constant | Meaning | Current (Gmail) value |
|---|---|---|
| `MAIL_HOST` | SMTP server | `smtp.gmail.com` |
| `MAIL_PORT` | SMTP port | `587` |
| `MAIL_ENCRYPTION` | `'tls'` (STARTTLS, upgrades an initially-plaintext connection — RFC 3207 requires a second EHLO immediately after the handshake, since the server's capability list is only trustworthy once encrypted) or `'ssl'` (implicit TLS from the first byte, port 465) | `tls` |
| `MAIL_USERNAME` | SMTP AUTH LOGIN username | `fundedcontroll@gmail.com` |
| `MAIL_PASSWORD` | SMTP AUTH LOGIN password | (the Gmail app password) |
| `MAIL_FROM` | envelope/header `From:` address | `fundedcontroll@gmail.com` |

`MAIL_USERNAME` and `MAIL_FROM` are deliberately two separate constants even though they're
the same address today — Brevo (and most transactional providers) hand out an SMTP login
that doesn't match the sender address at all, so reusing one constant for both would break
on that switch. Any of `MAIL_HOST`/`MAIL_USERNAME`/`MAIL_PASSWORD`/`MAIL_FROM` missing from
config.php makes `smtpSend()` log and return false immediately, same `defined()`-guard
convention `ReportCardAiController`'s own `ANTHROPIC_API_KEY` check already uses — never a
fatal undefined-constant error. Failures are now logged as `SMTP {stage} failed: to=...
code=... detail=...` — the stage (connect/starttls/auth/send), the recipient, the SMTP
response's own leading 3-digit code pulled out explicitly, and up to 200 chars of the
response text — never the password, never the raw AUTH LOGIN base64 exchange.

**Password reset** (`forgot-password.php`, `reset-password.php`, both new) — generic "if an
account exists and is verified" response either way, reusing `sendPasswordResetEmail()`
unchanged (no second mail path). `includes/auth.php::createPasswordResetToken()`/
`consumePasswordResetToken()` are the whole lifecycle: a random token (`generateToken()`,
same as email verification), only its SHA-256 hash stored (`password_reset_tokens`,
migration `2026_12_02_0002`), 1-hour default expiry, single-use (marked used at the moment
it's looked up — but only once the *new password itself* has already passed validation on
`reset-password.php`'s side, so a mistyped confirmation doesn't burn a link that was never
actually used to reset anything), and "newest token only" (every existing unused row for
that user is deleted before the new one is inserted). The new password is hashed with
`password_hash($password, PASSWORD_DEFAULT)` — the exact same call `register.php` already
uses. The reset link's base URL is `SITE_URL` (existing config constant) — `auth.php`'s
`sendPasswordResetEmail()` already built it this way before this release; it just never had
a real `reset-password.php` to point at. Unverified accounts are never sent a reset email —
same check as the resend-verification feature below.

**Resend verification email** (`login.php`) — a `<details>`-collapsed secondary form (no JS
needed), open automatically when a login attempt itself reveals the account is unverified.
Generic response regardless of whether the account exists, is already verified, or was
throttled. Throttled to one send per account per 5 minutes
(`includes/auth.php::shouldThrottleResend()`, pure/no-DB) against the new
`users.verification_sent_at` column (migration `2026_12_02_0001`) — which `register.php`'s
own initial send now also sets, so a resend click moments after signing up is throttled the
same way a second resend click would be. Reuses the account's existing `verification_token`
rather than minting a new one, so an old, unclicked verification email keeps working after a
resend instead of silently becoming invalid.

**Registration gate** — `REGISTRATION_MODE` (`'closed'` | `'invite'` | `'open'`), read via
`defined()` and defaulting to **`'closed'`** whenever the constant is missing or set to
anything unrecognised — a typo'd config value fails closed, never silently open. Chosen
because the `users` table already showed a bot-style random-username signup (2026-11-09) and
Acrob is running a small group, not open public sign-up (confirmed in conversation — Phase 2
scope was deliberately narrowed on that basis). `'invite'` mode additionally requires
`REGISTRATION_INVITE_CODE` to be set and matched (`hash_equals()`, constant-time compare) —
built but not Acrob's current choice; today's live config needs no new constant at all to
stay closed, since that's the default with nothing set.

**AI review cost cap** (`ReportCardAiController`, the Phase 2 item carried over from the
multi-account hardening work) — `checkAiReviewQuota()` runs, and the slot is reserved (the
`report_card_ai_reviews` row inserted as `'running'`), **before** `callAnthropic()` is ever
called — a request over either cap never reaches the API. `MAX_RUNS_PER_USER_PER_DAY = 3`
(the briefing's own exact number) and `MAX_RUNS_GLOBAL_PER_DAY = 50` (no number was specified
for the global backstop — 50 is a judgment call, cheap to change, not a quoted spec). Both
are plain class constants, matching every other tunable limit already in this codebase
(`MAX_BLOCKS`, `MIN_RANKED_TRADES`, `MAX_SANE_RISK_PCT`, ...) rather than new config.php
constants — config.php is for credentials/infra, not day-to-day product limits. Counts every
row in the rolling 24h window regardless of status (running/complete/failed) — a failed or
still-running row already reserved its slot the moment it was inserted; this is "slot
reserved," not "successful calls only." `runFor()` itself holds this check (not just the two
session-authenticated entry points), so `report_card_cron.php`'s own direct calls respect it
too. A quota rejection returns the same `{status:'failed', error_message}` shape a real
Anthropic API failure already returns — `js/report-card.js` already renders that correctly,
and `report_card_cron.php`'s loop already only reads `$result['status']`, so neither caller
needed a code change for this. One accepted gap: two near-simultaneous requests could both
pass the count check before either INSERTs (a TOCTOU) — acceptable for a feature one person
triggers by clicking one button, not worth a locking transaction for.

**Tested**: `app/tests/password_reset_token_lifecycle.php` (14/14, `php app/tests/
password_reset_token_lifecycle.php`) — no real database, no network (a fake PDO subclass
stands in for `password_reset_tokens`). Covers every case the briefing named by name: a valid
token consumed once, the same token reused a second time (rejected), an unknown/wrong token,
an expired one (negative TTL — already in the past the instant it's created, no clock
mocking needed), newest-token-only (a second request invalidates the first), two different
users' tokens never colliding, and the 5-minute resend throttle at 60s/299s/300s/400s
boundaries. **Could not test the real SMTP send or anything against a real MySQL database**
— neither is reachable from this environment, stated plainly rather than implied; Acrob's own
live check (a reset email to a real inbox, then the full flow) is the real verification this
needs. `php -l` clean on every changed/new file.

### Statistics fixes and missing R (v3.45.0)

- **Funding:** `get_stats` returns `funding_in_net` (`SUM(pnl - fees - net_pnl)`: Hyro and Bitfunded margin-era funding live inside `net_pnl`), `funding_total` (that plus `challenges.funding_adjustment`, positive = cost), `net_before_funding` (gross - fees) and `net_pnl_after_funding`. The account-level total is undated, so it is left out under a month or strategy filter (`funding_account_excluded`). `net_pnl` itself is unchanged (Dashboard KPI).
- **R:** one rule, `helpers.php::TRADE_HAS_R_SQL` / `tradeHasR()` / `avgR()`: an R counts only if stored and the trade has a stop or an importer set `r_multiple_source`. Stats, Review Engine and Strategy Lab averages leave the rest out and return their count (`r_count`, `r_n`, ...). Every trades INSERT writes `r_multiple` NULL explicitly; migration `2026_12_25_0001` sets the column default to NULL (type kept, no rows updated). The 0.00 values on no-stop trades in challenges 8 and 9 are still on live, pending an approved cleanup.
- **Ladder (Statistics page):** computed live (`includes/stats_math.php::statsLadderSizing()`) from entry, stop and size against the current active ladder, balance = starting + closed `net_pnl` before the trade date (undated funding left out). One threshold, `STATS_LADDER_BREACH_PCT` = 15: within ±15% adherent, more than +15% a breach. The stored `planned_risk_pct`/`risk_deviation_pct` are not read here; the Review Engine still reads them with ±20%.
- **Month filter:** by close date (`COALESCE(DATE(time_out), trade_date)`), applied to everything incl. streak, by-hour and calendar. The curve is closed trades in close order, seeded with earlier trades so drawdown is from real equity. `month_end_drawdown_pct` (account-level, static or trailing per challenge) is separate from `current_drawdown_pct` ("now", never filtered).
- **Avg win/loss and profit factor** go by net P&L sign; `profit_factor` is null with no loss (`profit_factor_infinite` when there was profit).
- **Tests:** `php app/tests/stats_math_test.php` (42, pure), `php app/tests/stats_controller_test.php` (38, real HTTP, throwaway MariaDB), `php app/tests/r_multiple_migration_test.php` (14, the real migration). Before/after per challenge: `php tools/stats-compare/compare.php <dump.sql> <user_id> [ref]` loads a dump into a throwaway MariaDB and compares the controller at `ref` (default HEAD) with the working tree; it never contacts live.

### Report Card History explains drafts (v3.44.0)

- **Status label:** `get_report_card_history` rows carry `status_label` (`final` | `draft` | `empty`), `missing_hint` and `missing`, from `includes/report_card_grade.php::rcHistoryStatus()`. A complete card is `final` with no hint. A draft's hint is built from `rcMissingForFinalize()`, the same rule Finalize uses: "no goal", "N blocks ungraded", both, or "ready to finalize". `missing` is the exact Finalize list.
- **empty:** a draft with no trades that day, no filled header field, no manual grade or P&L, no block graded, started or commented, no ticked mantra and no ticker. Display only, the stored `status` stays `draft`, nothing is rewritten.
- **Cost:** one main query plus three grouped reads (blocks, mantra ticks, tickers) for all rows, never one query per row (`tests/report_card_history_test.php` measures it). The row's "ready to finalize" is a link that opens the card scrolled to and focused on the Finalize button (`rcOpenFromHistory(date, true)`); it never finalizes by itself.
- **Block counts differ between days on purpose:** a card's blocks are copied from a template when the card is created (weekday default, else the default template) and are independent copies. They change only through Load template (replaces every block), deleting a block, or adding one.
- **Tests:** `php app/tests/report_card_grade_test.php` (rules), `php app/tests/report_card_history_test.php` (real HTTP, 14), `node tools/ui-harness/drive-reportcard.mjs` (History rows and the link).

### Report Card internal review (v3.43.0)

- **What it is:** `get_report_card_review` (`ReportCardReviewController::run`, rules in `includes/report_card_review.php`) is a rule-based review computed live from the card's data on every call. No outside service, no key, no cap, nothing stored, no migration. The existing AI review (`run_ai_review`, 3 per day) is separate and unchanged. It is named `get_` and is on the View-as read-only list, because it writes nothing (`tests/report_card_review_controller_test.php` proves it).
- **Sections:** went well, needs attention, not filled in yet, compared with the last 5 finalized days, one next action (the largest point loss in the grade breakdown, ties in the order blocks, mantras, discipline, adherence). Every finding states its numbers. Free text is only checked for empty, and for the exact same "Changes I need to make" text across days.
- **Sources:** a finalized card's grade and loss rule come from its stored snapshot (`grade_breakdown`), trade facts are live, and a note says when they differ. An old finalized card with no snapshot says there is no breakdown to rank. The guard is counted for the card's own date and week. Trades with no `time_in` get their own line. "Never started in the timer" is skipped for cards dated before `RC_TIMER_START_DATE` (2026-12-22) and for complete cards with no `finalized_at`. On a card that is not today, one line says the mantra list is today's.
- **Guard date fix:** `tradeLimitStatus($db, $challengeId, ?$date)` takes an optional date (default today, so its other callers are unchanged) and `ReportCardController::buildCardPayload()` passes the card's date. Before this a past card reopened and finalized later took its guard flag from today's counts. Stored snapshots are never rewritten. `tests/report_card_finalize_guard_repro.php` is the regression test.
- **Tests:** `php app/tests/report_card_review_test.php` (rules, no DB), `php app/tests/report_card_review_controller_test.php` (real HTTP with network functions disabled), `php app/tests/report_card_finalize_guard_repro.php`. `tests/rc_test_harness.php` is the shared throwaway-DB setup used by the three controller tests. `tests/manifest_from_git.php` derives the expected manifest from git.

### Report Card: session timer, finalize, computed grade (v3.42.0)

- **Timer:** `start_report_card_block`/`stop_report_card_block` store `started_at`/`ended_at` (UTC). The browser counts down from those and the payload's `server_now_ms` (`js/report-card.js::rcBlockClock()`, pure), never a ticking counter, so reload, a closed tab or a wrong laptop clock cannot skew it. Start is allowed only on today's card (Kigali date) for a block whose window has not ended, and only one block runs at a time (`stop_current` confirms stopping the other). There is no Pause. Time spent = overlap of the run with the block window.
- **Lock:** `status='complete'` (shown as "final") makes the card read-only. `ReportCardController::assertUnlocked()` runs in every write (card, blocks, template apply, mantra tick, tickers, ticker images, start/stop) and answers `{error, locked:true}`. `recomputeStatus()` is gone: status changes only through `finalize_report_card` (needs a goal and every block graded, else `{error, missing:[...]}` naming each item) and `reopen_report_card`. Cards that were already `complete` before v3.42.0 count as final and locked, with no snapshot.
- **Grade:** `includes/report_card_grade.php` holds the weights (blocks 50, mantras 20, discipline 20, timer adherence 10), band cut-offs (A 90, B 75, C 60, D 45), penalties and `RC_FORMULA_VERSION` in one constants block. A component that cannot apply (no mantras, timer unused) gives its weight to block grades, or to discipline when there are no blocks. P&L is not an input. Finalize writes `computed_*` plus `grade_breakdown` (components, weights, bands, version, alignment) and never touches the manual `overall_grade`. A locked card returns only its stored snapshot, a draft returns a live `grade_preview`. Rule-based alignment (share of trades inside a block, minus 20 if the trade guard was exceeded) sits beside the AI score; the AI quota is unchanged.
- **Streak and History:** the streak is still consecutive `complete` days with no grade floor. History shows the effective grade (manual if set, else computed) labelled manual or computed.
- **Page:** header saves update the status and grade panels only and never write server values back into the inputs or rebuild the block list (a rebuild between mouse-down and mouse-up swallowed a Start click). Autosave runs 1.5s after typing, `beforeunload` warns while unsaved. `rcToday()` uses the Kigali date from the server clock.
- **Migration:** `2026_12_22_0001_report_card_sessions_and_finalize.sql` (7 columns, guarded). Until it runs, `columnsReady()` is false: the page works, Start and Finalize answer "Run the pending migration". Inline `db_migrations` in the manifest is ignored by the updater, the migration deploys by being listed in `files` and then shows as pending in Admin > Updates.
- **Tests:** `php app/tests/report_card_grade_test.php` (38), `php app/tests/report_card_controller_test.php` (73, real HTTP and the real migration on a throwaway MariaDB, or MySQL with `RC_TEST_MYSQL_DIR`), `node tools/ui-harness/drive-reportcard.mjs` (36). Not verified: the live database and a real browser session.

### Trade screenshots: merge, Middle label, 6 slots (v3.41.0)

Before this release `update_trade` treated any new upload as the whole set: `saveTrade()` saved only the new images and overwrote `trades.screenshots`, so uploading one image dropped the others (the old files stayed on disk, orphaned). Now `includes/screenshots.php` (pure, no DB) owns the rules and `TradeController::planScreenshots()` applies them:

- **Single source:** `SCREENSHOT_MAX` (6), `SCREENSHOT_MAX_BYTES` (1MB) and `screenshotLabels()` (`4H`, `1H`, `15M`, `Entry`, `Middle`, `Exit`, `Other`, timeline order; the key is what is stored). `modals/trade-modal.php` builds the slots from them and publishes `window.SCREENSHOT_CONFIG`; `js/trades.js` reads that, never its own list.
- **Merge:** the stored set is read from the database (`screenshotStored()`; a legacy `screenshot`-only row reads as one "Chart" image), never from the client. An upload replaces the image with the same label; any other label adds; `Other` always adds. Two uploads with the same non-Other label in one save, an unknown label, or a total over the cap are rejected before any file is saved or deleted. The saved order follows the label order, and only when an edit changes the images.
- **Remove:** the trade form sends `remove_screenshots` (filenames; ignored unless on that trade). Replaced and removed files are deleted only after the `UPDATE trades` succeeds; a failed save removes the files it just wrote.
- **No change, no write:** the screenshot columns are written only when the set changed, so saving a legacy-only trade with no files no longer nulls its image. `trades.screenshot` mirrors the first image.
- **Display:** stored labels are escaped (`escapeHtml`) in the detail view, lightbox and edit strip. Stored labels and existing trades are not rewritten, no migration.
- **Limits:** a 6-image save is about 6.1MB, so live needs PHP `post_max_size` of at least 7M and nginx `client_max_body_size` of at least 7m (not checkable from this repo).

Tests: `php app/tests/trade_screenshots_test.php` (43, real `TradeController` in subprocesses against a fake PDO and temp upload dir), `node tools/ui-harness/drive-screenshots.mjs` (35, real modal markup and `trades.js`, stubbed API). `trade_ownership_guard.php` and `updater_core_guard.php` were updated for the new ownership query and the new helper file. **Not verified:** a real MySQL database and a real browser file picker. The manifest is cumulative back to v3.35.0 (32 files); see the manifest-union note under "version.json".

### HyroTrader paste importer (v3.40.0)

Hyro publishes no API (docs checked 2026-12-18), so this is a manual paste importer modelled on the Bitfunded one, fully separate from it: `includes/hyro_parser.php` (pure functions, no DB), `HyroImportController` (`preview_hyro_import`, `confirm_hyro_import`), `pages/hyroimport.php` + `js/hyroimport.js` (sidebar: Tools → Hyro Import). Bitfunded pastes are rejected with an explanation, and a Hyro paste is rejected by the Bitfunded importer's own checks. Inputs: Trade History (required), Order History, trade Details panel (optional), Positions (ignored, only counts the open positions it skips).

**Matching** (preview never writes; confirm re-parses the paste server-side and ignores any posted trade value — only `challenge_id`, `source_tz`, the pasted text and per-row decisions `match`/`insert`/`skip` are accepted). A pasted trade is first looked up by `external_id`, then by `external_fingerprint` (symbol, side, qty, entry, close price, close minute in UTC — identical with or without the Details panel). A fingerprint hit on a synthetic id is "already imported", and its `external_id` is upgraded to the real closing order ID when the new paste has one; several rows sharing a fingerprint show as `possible_duplicate` (skip or insert only, never merged); two different real order IDs are two trades. Otherwise candidates are the user's open manual rows in that challenge with the same pair and direction, entry within ±0.1%, no exit price, no `external_id`, and `trade_date` on or before the Kigali close date. One candidate is pre-selected, several mean the user chooses, none means insert-as-new or skip. A candidate row cannot be claimed twice, and rows with no entry price are listed as unmatchable, never guessed.

**Writes.** A match writes only `exit_price`, `lot_size`, `pnl`, `fees`, `funding` (display, sign-flipped: Hyro's +0.14 received is stored as -0.14), `net_pnl` (Hyro's stated net, reconciled to 0.02), `time_in`/`time_out` (UTC), `exit_reason`, `result`, `external_*`, `source='import'`, plus R/risk fields derived from the stop already on the row. It never touches `stop_loss`, `take_profit`, `strategy_id`, notes, journal, screenshots, `entry_price` or `trade_date`. A new insert uses the Kigali open date as `trade_date` and leaves stop/target NULL. `challenges.funding_adjustment` is never written. One transaction per confirm, all-or-nothing, with the failing row named; re-running a paste is a no-op. The Bitfunded sign guard (Loss with positive net) is applied and blocks both match and insert.

**Timezone.** Hyro's terminal shows Kigali time. A per-import source zone (default `Africa/Kigali`) converts the pasted times and they are stored in UTC, because the Report Card and backtests treat stored times as UTC. The preview shows both.

**Migration `2026_12_18_0001_add_trades_external_id.sql`** (single `ALTER TABLE`, MySQL 8.4 safe): `external_source`, `external_id`, `external_fingerprint` (all NULL for existing rows), `UNIQUE (challenge_id, external_source, external_id)` and a non-unique fingerprint index. The app code ships without needing it for any other page; only the Hyro importer needs it. Rollback SQL is in the migration's header comment — dropping the columns discards the identity of already-imported trades, so prefer rolling back only the code.

**Tests:** `php app/tests/hyro_parser_test.php` (132, no DB), `php app/tests/hyro_import_controller_test.php` (158 against a throwaway MariaDB it starts and deletes; `HYRO_TEST_DSN` runs it on a named `*check`/`*test` MySQL database using scratch databases only), `node tools/ui-harness/drive-hyro-import.mjs` (38, replays real controller output). **Not verified:** the Details-panel fixture is a screenshot transcription (raw clipboard text never seen); the "manual close" exit-reason inference has only a synthetic test; no run against a real MySQL 8.4 server or live data yet. **Known harness gap:** 13 of the 16 browser drivers have been broken since v3.36.0 (the harness stub config no longer matches `index.php`'s `enforceActiveSession()`/`impersonationState($_SESSION)`), so no browser test loads the real shell; tracked as separate work.

### Safe delete and View as user (v3.39.0)

Admin pages no longer link into the trader app (no Back to App; Profile is an admin-side read-only page). **Delete** works only for `pending`/`rejected`, non-admin, non-self users, and only when they own no data: inside a transaction `AdminController::deleteOne()` finds every table with a `user_id` column or a foreign key to `users.id` from `information_schema` (excluding `users` and `admin_audit_log`), counts rows, and refuses with the table names if any exist; it also refuses until migration `2026_12_11_0001` has dropped `fk_aal_target` (the cascade that would erase audit rows about a deleted user) and added `admin_audit_log.target_username/target_email`. Each deletion writes one `delete_user` row with that snapshot, then removes `media/uploads/<id>/`. Bulk delete (Rejected tab) reports skipped users with the reason. Tables that reference a user without a `user_id` column or a real foreign key cannot be discovered.

**View as** (approved, non-admin users only): `admin_impersonate_start` writes `impersonate_start`, then sets `impersonator_admin_id`, `impersonation_started_at` and `user_id` in the session. It never touches `last_login_at`. `api.php` enforces read-only on the server: while viewing as, only the actions in `IMPERSONATION_READ_ACTIONS` (helpers.php; each traced to contain no database write) are allowed, everything else is refused, including three `get_` routes that write (`get_report_card`, `get_review`, `get_report_card_templates`). 30-minute cap, ended on expiry (api.php/index.php), by `impersonate.php` (Return to admin banner in index.php) or by logout (`impersonate_end` rows). Admin pages return 403 while viewing as, because the session user is not an admin.

### Updates panel and updater rewrite (v3.38.0)

The updater is admin-only: `updater.php` calls `requireLogin()` then `requireAdmin()` before anything else, changing actions (`apply`, `rollback`, `run_migrations`) accept POST with a JSON content type only, and the sidebar "Check Update" link is shown to admins only and opens `admin.php#updates`. All logic is in `includes/updater_core.php`. Before v3.38.0 any logged-in user could open `updater.php` and run Update Now, and the link was in every user's sidebar.

`updaterApply()` downloads every file first (cache-busted `?cb=`, TLS verified, PHP files syntax-checked with `token_get_all`), refuses unsafe paths and `includes/config.php`, `version.json` and `backups/` whatever the manifest says, backs up every file it will replace plus `version.json` (with a `_manifest.json` that lists files the update creates), writes each file atomically (temp file + rename), confirms the disk hash, clears opcache, re-fetches each file from GitHub and compares hashes, and bumps `version.json` only if every file passed. Nothing is written if any download, check or backup fails. Runs are stored in `backups/update_log.json` (last 30). Rollback restores the backup (including `version.json`) and removes files the update added. "Re-apply current version" re-runs the same version to repair a skipped file. Inline manifest `db_migrations` are no longer executed; pending `migrations/*.sql` files are shown in the panel and run with the same `schema_migrations` rules as `migrate.php`. `updater.php` and `includes/updater_core.php` are in the manifest and written last. The repo-root `updater.php` is an old unused copy; the live one is `app/updater.php`.

### Admin dashboard redesign (v3.37.0)

`admin.php` now uses the main app's own `css/style.css` + `css/brand.css`, sidebar/topbar markup and `.kpi`/`.card`/`.table-wrap` classes, with three hash views (`#dashboard`, `#users`, `#audit`) and a pending badge on Users. Users are fetched once (`status=all`) and filtered, searched and sorted client-side; the status tabs are the status filter. Reject, Suspend, Approve, Resend and bulk reject all go through one confirm dialog. `bulkReject()` rejects only pending, non-admin, non-self users in one transaction, writes one `bulk_reject` audit row per user, and sends no email. `login.php` sends `is_admin=1` users to `admin.php` (`loginLandingPage()`); everyone else still lands on `index.php`. `AlertController::getAlerts()` returns `[]` when a user has no active challenge.

### Activation email resend and expiry (v3.36.1)

Verification links expire 24h after `users.verification_sent_at` (`verificationTokenExpired()`, `verify.php`; a null send time is not enforced). Every resend mints a fresh token and timestamp, written only after the send succeeds. Eligibility is one rule, `activationResendState()` (approved, has email, unverified, outside the 5-minute throttle), shared by the login-page form (generic reply, honest only when an eligible send fails) and the admin "Resend activation email" button (`AdminController::resendActivation()`, audit action `resend_activation`). `reactivate()` only sets `status='approved'`: it mints no token and sends no email. `smtpSend()` logs `SMTP sent: action=<name> domain=<domain>` on success, never the address.

### Super admin dashboard, approval-based registration (v3.36.0)

Supersedes v3.35.0's `REGISTRATION_MODE` closed/invite gate outright — that code was
removed from `register.php`, not left dormant alongside the new mechanism, since leaving
two overlapping signup gates would have been confusing with no benefit. Registration is
open to anyone again; the real control is now **approval**: every new signup lands as
`status='pending'` and cannot sign in (or request a password reset) until a super admin
approves it in `admin.php`. This was the direct reason — a bot-style random-username
signup in the `users` table — `REGISTRATION_MODE` existed for in the first place; approval
solves the same problem without having to keep registration closed to real traders too.

**Schema** (migration `2026_12_02_0003`): `users.status` (`pending`/`approved`/`rejected`/
`suspended`, defaults `'pending'`), `users.is_admin`, `users.last_login_at` (not tracked at
all before this — a real admin dashboard column needed it to exist, so `login.php` now
sets it on every successful sign-in), and a new `admin_audit_log` table (`admin_user_id`,
`target_user_id`, `action`, `detail`, `created_at`). **Grandfathering**: every existing
user with `email_verified=1` or no email at all becomes `approved`; everyone else (an
existing, never-verified account — the bot signups included) is left at the `'pending'`
column default — there's deliberately no second `UPDATE` for that half, it falls out of
the `DEFAULT` by construction.

**The two shared gates** (`helpers.php`):
- `requireAdmin()` — called from `AdminController`'s own constructor, so every current
  and future admin action is gated automatically (`router.php` always does
  `new $controllerName()` before the routed method runs) — never a per-method check to
  remember. Plain 403 in both contexts: JSON when `IS_API` is defined (api.php), plain
  text otherwise (`admin.php`'s own page load).
- `enforceActiveSession()` — called from `api.php` and `index.php` right after
  `requireLogin()`, so a suspension (or rejection) takes effect on the very next request
  rather than waiting for the session to expire — destroys the session itself the moment
  `status` isn't `'approved'`, not just reports it, so even a caller that forgot to check
  the return value ends up logged out regardless.

**Extracted as pure, directly-testable logic** rather than inlined in the pages that use
them — both are plain functions taking plain values, no DB:
- `loginBlockReason($status, $hasEmail, $emailVerified)` (`login.php`'s own decision) —
  `pending` → "awaiting approval"; `rejected`/`suspended` → the exact same "contact
  support" wording for both (neither ever reveals which one it is); approved-but-
  unverified → the existing verify-email message plus the resend option; otherwise `null`
  (proceed). A wrong password is still checked first, unconditionally — this function
  only ever runs once the password is already confirmed correct, so a login attempt never
  reveals an account's status to someone who doesn't actually have the password.
- `adminSelfActionBlocked($actingUserId, $targetUserId, $action)` — true only for
  `suspend`/`reject` against yourself. `reactivate`/`approve` on your own account are
  deliberately not blocked — neither is a self-harm or privilege-escalation concern, and
  an admin is approved by construction anyway.

**Approve** (`AdminController::approve()`) mints a fresh `verification_token` (the
signup-time token, if the account ever had one, is irrelevant) and sends
`sendApprovalEmail()` — a new `auth.php` function with its own "you're approved, click to
activate" wording, but calling the exact same `smtpSend()` as every other email in this
app. No second mail path, just a second template. `register.php`'s new
`sendAdminSignupNotification()` (to `ADMIN_NOTIFY_EMAIL`, config.php) works the same way;
a failed send is only ever logged, never blocks or rolls back the account creation that
already happened. `sendRejectionEmail()` exists but is only sent when config.php
explicitly sets `SEND_REJECTION_EMAIL` truthy — off by default per the brief.

**`admin.php`** is a standalone page (same pattern as `login.php`/`register.php`, not part
of the `index.php` SPA) — its own tiny `fetch()`-based JS, no dependency on `js/app.js`.
Tabs/counts for Pending/Approved/Rejected/Suspended/All; columns id/username/email/status/
verified/created/last-login/trade-count/challenge-count (the latter two are one extra
query per row — N+1, accepted at this app's actual scale, not worth a JOIN's complexity).
CSRF: every mutating action here is a JSON POST through the exact same `includes/api.php`
→ `csrfCheck()` path as every other form in this app — confirmed, not assumed; nothing
admin-specific was added or needed. The sidebar's own "Admin" link + pending-count badge
(`index.php`/`js/challenges.js::updateSidebarFromUser()`, fed by `ProfileController::
getUser()`'s new `is_admin`/`pending_user_count` fields) are convenience-only — hiding the
link is not the real gate, `requireAdmin()` is, and stays enforced regardless.

**The one super admin account**: `app/cli/create_super_admin.php`, CLI-only
(`PHP_SAPI !== 'cli'` guard, matching `bybit_client.php::backtestRequireCli()`'s own
convention), deployed under `app/cli/` specifically so the nginx-level `deny` already
protecting that path covers this script too — a script that can create/reset the one
admin account being reachable over HTTP would be a serious hole, and this way it isn't
without Acrob having to add a new server rule by hand. Generates a 32-hex-character
random password at runtime (never hardcoded in the script itself), stores only its bcrypt
hash, prints the plaintext to the terminal exactly once, never to a file or a log. Refuses
to run against an email that's already an admin unless `--reset` is passed; upgrades a
same-email non-admin row in place rather than erroring, since no legitimate case needed
that to fail. Username `superadmin`, email `fundedcontroll@gmail.com` (both fixed in the
script, per the brief — not CLI flags).

**Delete user — deliberately not built this pass**, per the brief's own "I'll decide."
Investigated, not guessed: most of `trades`/`challenges`/`strategies`/`backtest_sessions`/
etc. reference `user_id` as a plain column with no FK back to `users` at all (confirmed by
reading the schema, not assumed) — a hard `DELETE FROM users` would either silently orphan
rows across a dozen tables (the common case) or fail unpredictably depending on which of
the few real FKs *do* exist (`password_reset_tokens`, `admin_audit_log`,
`user_indicator_settings`, all `ON DELETE CASCADE` — which would also silently wipe the
very audit trail of what was done to that user, the opposite of what an audit log is for).
Uploaded media (`media/uploads/{user_id}/`) would become permanently unreferenced disk
usage either way, since nothing currently unlinks it on a user-level delete. Proposed
alternative: `status='suspended'`/`'rejected'` already fully blocks login and is instant
and reversible; if real data erasure is ever genuinely needed (e.g. a GDPR-style request),
that should be a one-off, backed-up-first script against one specific user id, not a
dashboard button that invites being clicked without that care.

**Tested**: `app/tests/admin_approval_guard.php` (16/16,
`php app/tests/admin_approval_guard.php`) — `loginBlockReason()`/`adminSelfActionBlocked()`
tested directly as pure functions, no DB; `requireAdmin()` tested in its own PHP CLI
subprocess (same reasoning as `trade_ownership_guard.php`, v3.34.0) so its real `exit()`
actually runs rather than being approximated by an in-process exception. Reran both prior
releases' own self-tests to check for regressions from this session's edits to
`helpers.php`/`login.php`/`auth.php` — `trade_ownership_guard.php` 16/16,
`password_reset_token_lifecycle.php` 14/14 — **46/46 across all three suites**. **Could not
test the real SMTP send, the real `admin.php` page in a browser, or anything against a
real MySQL database** — none of those are reachable from this environment, stated plainly;
Acrob's own live check is the real verification this needs. `php -l` clean on every
changed/new file; the duplicate-top-level-name scan is clean after the one JS file touched
(`js/challenges.js`).

## 2. ARCHITECTURE — MODULAR BACKEND

### The Core Principle

Every feature is an **independent PHP controller class**. The router maps API actions to
controller methods. Adding a feature = creating a new file + one line in `router.php`.
Zero edits to existing files.

### Request Flow

```
Browser (JS api() call)
    ↓
includes/api.php        ← 14-line thin wrapper
    ↓
includes/config.php     ← DB connection (NEVER in GitHub)
includes/helpers.php    ← Shared utility functions
    ↓ CSRF check + requireLogin()
includes/router.php     ← Maps action → [Controller, method]
    ↓
includes/controllers/   ← Independent controller class
    ↓
JSON Response → Browser
```

### File Structure

```
fundedcontrol.com/
├── index.php                    ← App shell: sidebar + page router
├── login.php / register.php / logout.php
├── updater.php                  ← GitHub auto-updater (DO NOT MODIFY)
├── version.json                 ← Version tracking
├── migrate.php                  ← Migration runner (§3A)
├── report_card_cron.php         ← Token-protected cron entry point
│
├── includes/
│   ├── config.php                ← ⛔ DB CREDENTIALS — NEVER IN GITHUB
│   ├── api.php                   ← Thin API entry (14 lines max)
│   ├── helpers.php                ← Shared functions
│   ├── router.php                 ← Action → controller routing
│   ├── emotion_states.php         ← Emotional state taxonomy (9 codes)
│   ├── journal_taxonomy.php       ← Trade journal action/exit-type codes
│   ├── bitfunded_parser.php       ← Bitfunded paste-import parsing (self-tested)
│   ├── hyro_parser.php            ← HyroTrader paste-import parsing (pure, no DB; tests/hyro_parser_test.php)
│   ├── screenshots.php            ← Trade screenshot labels, cap and merge rules (pure; tests/trade_screenshots_test.php)
│   ├── report_card_review.php     ← Report Card internal review rules (pure; tests/report_card_review_test.php)
│   ├── report_card_grade.php      ← Report Card grade weights/bands (constants block), alignment rule, finalize checklist (pure; tests/report_card_grade_test.php)
│   ├── bybit_client.php           ← Bybit kline client (self-tested)
│   ├── backtest_engine.php        ← Pure fill/P&L/drawdown math (self-tested)
│   └── controllers/               ← One class per feature domain
│
├── pages/        ← HTML only, no logic
├── modals/       ← Modal HTML only
├── js/           ← One file per page, plain global <script> tags (see "Current
│                   Conventions" below — a single shared global scope, not modules)
├── css/          ← style.css (layout, variables, components)
├── cli/          ← Bybit backfill/update/verify/repair, CLI-only
├── migrations/   ← Tracked SQL migrations (§3A)
├── media/uploads/{user_id}/
└── backups/      ← Auto-created by updater
```

Current controllers include `ProfileController`, `ChallengeController`,
`TradeController`, `StatsController`, `AlertController`, `CalculatorController`,
`PairController`, `ImportController`, `StrategyController`, `StrategyBuilderController`,
`ReviewController`, `ReviewEngineController`, `BitfundedImportController`, `HyroImportController`,
`ReportCardController`, `ReportCardAiController`, `BacktestController`,
`BacktestDrawingController`, `Gate1SettingsController`, `ChartController`,
`OnboardingController`, `AdminController`.

## 3. DATABASE SCHEMA (current)

Full column-by-column rationale (why each column exists, NULL-vs-zero conventions, every
backfill formula) lives in `docs/CHANGELOG-archive.md` — this is the structural reference
only. **When in doubt about what a `NULL` vs `0` vs an empty string means on a specific
column, check the archive before guessing** — this schema has a strong "NULL means never
recorded, 0 means measured and genuinely zero" convention that's been hard-won across
several incidents.

```sql
users: id, username, password, display_name, avatar_color, bio, email, email_verified,
  status, is_admin, last_login_at, verification_token, verification_sent_at, created_at,
  onboarding_completed
  -- account_balance/starting_balance/max_drawdown_pct/daily_loss_limit/risk_per_trade_pct/
  -- prop_firm/challenge_phase are legacy; new data uses `challenges`.
  -- verification_sent_at (v3.35.0) — last time a verification email was attempted for
  -- this account (register.php's own initial send counts), regardless of whether it
  -- succeeded — the one thing login.php's "Resend verification email" throttles against
  -- (includes/auth.php::shouldThrottleResend(), 5-minute window). NULL = never attempted.
  -- status (v3.36.0) — 'pending'/'approved'/'rejected'/'suspended', defaults 'pending'.
  -- The real signup gate as of this release (register.php is open to anyone; a pending
  -- account just can't log in yet) and what enforceActiveSession() (helpers.php) checks
  -- on every single authenticated request to make a suspension take effect immediately.
  -- is_admin (v3.36.0) — gates admin.php and every AdminController action via
  -- requireAdmin() (helpers.php). last_login_at (v3.36.0) — set by login.php on every
  -- successful sign-in; not tracked at all before this release.

admin_audit_log: id, admin_user_id, target_user_id, action, detail, created_at (v3.36.0)
  -- Who did what (approve/reject/suspend/reactivate) to whom and when — AdminController's
  -- own logAudit(), called from every one of its mutating actions. `detail` carries an
  -- optional rejection reason; nothing else in the app reads it back, it's audit-trail
  -- only. FK CASCADE on both admin_user_id and target_user_id — deliberately not
  -- something a hard user-delete should ever be allowed to wipe, see the "Delete user"
  -- section above for why that's an argument against building hard delete at all, not a
  -- reason to drop this CASCADE.

password_reset_tokens: id, user_id, token_hash, created_at, expires_at, used_at (v3.35.0)
  -- Only the SHA-256 hash of a reset token is ever stored. "Newest token only" is
  -- enforced in code (includes/auth.php::createPasswordResetToken() deletes every
  -- existing unused row for that user_id before inserting), not by a UNIQUE constraint —
  -- a USED or EXPIRED row deliberately stays as a thin audit trail; only ever one
  -- *unused, unexpired* row can exist per user at a time by construction.

challenges: id, user_id, name, prop_firm, challenge_phase, starting_balance,
  max_drawdown_pct, daily_loss_limit, risk_per_trade_pct, profit_target_pct,
  status, is_active, created_at, default_strategy_id, funding_adjustment,
  profit_target_amt, max_loss_amt, drawdown_type ('static'|'trailing'), default_leverage
  -- NO current_balance column — always derive via helpers.php::enrichChallenge():
  -- starting_balance + SUM(net_pnl closed trades) - funding_adjustment.
  -- profit_target_amt/max_loss_amt (currency) override the _pct columns when set.

trades: id, user_id, challenge_id, trade_date, session, time_in, time_out, pair,
  direction, entry_price, stop_loss, take_profit, exit_price, lot_size, risk_amount,
  fees, pnl, net_pnl, r_multiple, result, confidence, exec_score, fib_level, fsa_rules,
  notes, screenshot, screenshots (JSON, up to SCREENSHOT_MAX = 6), strategy_id, emotion_tag, setup_grade,
  note_saw, note_why, note_unsure (legacy, superseded by trade_journal), source
  ('manual'|'import'), external_source, external_id, external_fingerprint (v3.40.0), r_multiple_source ('recorded'|'estimated'), exit_reason,
  balance_at_entry, planned_risk_pct, actual_risk_pct, risk_deviation_pct, clean_rep,
  balance_at_day_start, target_r, exit_quality, planned_margin, funding, leverage
  -- entry_price/exit_price/stop_loss/take_profit are DECIMAL(20,12) (v3.27.1; range
  -- 0.0000037719–71,968 -- widened from DECIMAL(20,10) as a precision safety margin for
  -- micro-cap coins, not because this account's own range overflowed 10 decimals yet).
  -- lot_size is DECIMAL(24,8) (v3.27.1, widened from a narrower column that overflowed
  -- on a PEPEUSDT position sized in the tens of billions of units — see migration
  -- 2026_10_19_0001).
  -- net_pnl = realised_pnl - fees. realised_pnl is `pnl` itself except for a margin-era
  -- Bitfunded import (bf_reconcile_trade_funding(), bitfunded_parser.php), where it's the
  -- ledger-exact Close+Open Position amount. `funding` is DISPLAY-ONLY, never subtracted
  -- into net_pnl (removed v3.18.1 — see migration 2026_09_24_0001's own doc comment; this
  -- line here was stale from v3.11.0 through v3.31.0, see CLAUDE.md v3.31.0).
  -- source/exit_reason/fees/funding are importer-only — TradeController::saveTrade()
  -- never sets them (division of responsibility: pre-entry fields come from the trade
  -- form, execution fields come from BitfundedImportController/backtest fills). The one
  -- exception is entry_price, readded to the manual form in v3.17.3 so the import
  -- matcher can find an open manually-logged row at all.

pairs: id, user_id, symbol, active
risk_ladder_tiers: id, challenge_id, lower_balance, upper_balance (NULL = "and above"),
  risk_pct, active, created_at — lookup is lower-inclusive, upper-exclusive. Editable via
  ChallengeController::getLadder()/saveLadder() (v3.27.2, see below) — before that
  release this table was write-only through hand-run migrations, which is why only
  challenge 6 ever had rows.
challenge_limits: id, challenge_id, max_trades_day, max_trades_week, max_losses_day,
  daily_loss_usd, created_at — one row per challenge (UNIQUE), every column independently
  nullable ("not tracked", never a zero meaning "no trades allowed").
strategy_tests: legacy sandbox, separate from the Strategy Lab below. Do not merge.
strategies: id, user_id, name, is_active, applies_all_challenges (v3.29.0, DEFAULT 1 —
  explicit "works on every challenge," never inferred from zero strategy_challenges rows,
  see that table's own note below for why), created_at
strategy_challenges: id, strategy_id, challenge_id, created_at (v3.29.0) — UNIQUE
  (strategy_id, challenge_id), FK CASCADE both directions. Only read when
  applies_all_challenges=0; a scoped strategy whose every assigned challenge is deleted
  has zero rows here AND flag=0, so it matches neither half of
  helpers.php::strategyValidForChallenge()'s rule and appears nowhere until reassigned —
  deliberately not "becomes all-challenges by default."
strategy_variables: id, strategy_id, label, input_type (checkbox/scale/select/text),
  options, role ('gate'|'tag'), timeframe, criteria, sort_order, is_active, created_at
trade_variables: id, trade_id, variable_id, value — FK CASCADE from trades, FK RESTRICT
  to strategy_variables (deactivate, don't delete, a variable with existing answers).
trade_journal: id, trade_id, phase ('pre_entry'|'post_close'), emotion_code, note,
  exit_type, good_process, created_at, updated_at — UNIQUE (trade_id, phase). `during` is
  NOT written here anymore (see trade_checkins).
trade_journal_actions: id, journal_id, action_code — historical only, see trade_checkins.
trade_checkins: id, trade_id, checked_at (DATETIME(3)), emotion_code, tempted_text —
  APPEND-ONLY log of "During Open Position" check-ins, no UNIQUE on trade_id (that's the
  whole point — trade_journal's UNIQUE(trade_id,phase) silently overwrote prior During
  check-ins, which is why this is a separate table).
trade_checkin_actions: id, checkin_id, action_code — UNIQUE (checkin_id, action_code).
ai_reviews: id, user_id, challenge_id, period_type, period_start, period_end,
  insights_json, metrics_json, created_at
weekly_reviews: legacy manual review, superseded by ai_reviews for new usage.
daily_limits: user_id, log_date, daily_pnl, trades_count
schema_migrations: id, filename, checksum, applied_at, execution_ms, status, error_message
report_cards / report_card_blocks / report_card_templates / report_card_template_blocks /
  report_card_mantras / report_card_mantra_checks / report_card_tickers /
  report_card_ticker_images / report_card_ai_reviews / report_card_ai_findings —
  full column lists + the AI review payload/tool schema are in the archive (v3.18.0).
  v3.42.0 added (all nullable, no backfill): report_card_blocks.started_at/ended_at (UTC, the
  session timer) and report_cards.finalized_at/computed_score/computed_grade/grade_breakdown
  (JSON snapshot)/alignment_rule_score. `status` stays 'draft'|'complete'; the UI calls complete "final".
backtest_sessions / backtest_pending_orders / backtest_drawings / user_drawing_defaults /
  backtest_exit_time_repairs_log — see the Backtesting Replay Engine section above and
  the archive's v3.19.0–v3.22.10 entries for full column lists and design history.
user_indicator_settings: id, user_id, indicator, settings_json, updated_at —
  UNIQUE(user_id, indicator); FSA Gate 1's own Inputs/Style/Visibility dialog (v3.25.0)
  is the only indicator so far — see the Backtesting Replay Engine section above.
```

### Data Relationships

```
users (1) ──→ (many) challenges
challenges (1) ──→ (many) trades
challenges (many) ──→ (1) strategies              [default_strategy_id]
trades (many) ──→ (1) strategies                  [strategy_id]
strategies (1) ──→ (many) strategy_variables
strategy_variables (1) ──→ (many) trade_variables  [FK RESTRICT]
trades (1) ──→ (many) trade_variables / trade_checkins  [FK CASCADE]
trade_checkins (1) ──→ (many) trade_checkin_actions     [FK CASCADE]
users (1) ──→ (many) pairs / strategy_tests / weekly_reviews / ai_reviews
challenges (1) ──→ (many) risk_ladder_tiers; (1) challenge_limits
```

### Current Conventions (standing rules — always apply these)

- **Challenge Scoping Rule:** all trade queries need
  `WHERE user_id = ? AND (challenge_id = ? OR challenge_id IS NULL)`. Every
  dashboard/stats number is scoped to the *active* challenge, not the user's whole
  history — go through `StatsController::getStats()` for any new stats card so it
  inherits scoping + the "which challenge" caption automatically.
- **Closed-Trades-Only Rule:** any `r_multiple` or win-rate calculation excludes
  `Open` trades — filter `result IN ('Win','Loss','Break Even')`.
- **Emotional State Taxonomy:** `trades.emotion_tag` stores one of 9 codes (`settled`,
  `impatient`, `hesitant`, `chasing`, `hoping`, `wanting_out`, `greedy`, `invincible`,
  `vengeful`) from `includes/emotion_states.php::emotionStates()` — the single source of
  truth for codes/labels/descriptions. **Codes are permanent, labels are not** — never
  change a code once shipped. Legacy 8-state values are never rewritten; render them via
  `emotionLabel()`'s "(legacy)" fallback.
- **Three-Phase Trade Journal:** `pre_entry` (emotion, setup grade, "what would have to
  happen for me to be wrong?"), `during` (optional, goes to `trade_checkins` — its
  absence is itself data, no "skipped" marker), `post_close` (exit type, emotion,
  good-process). Codes (not labels) stored throughout, from
  `includes/journal_taxonomy.php` for journal-specific fields. **Each phase has its own
  emotion option list** (v3.30.0) — `includes/emotion_states.php::journalEmotionOptions($phase)`
  is the one place a phase maps to its list (`emotionStates()` for `pre_entry`, unchanged
  since v3.10.0; `emotionStatesDuring()`/`emotionStatesPostClose()` are new, brand-new
  codes, never aliased onto an old shared-list code even where the concept is similar).
  A stored code no longer in its own phase's list (saved before v3.30.0, when every phase
  rendered the same shared 9) still displays, pre-selected, as an extra chip — never
  dropped, never silently remapped — see that file's own doc comment and
  `js/trades.js::renderEmotionGrid()`/`emotionStatesForPhase()`.
- **Execution data is importer-only.** `TradeController::saveTrade()` never sets
  `pnl`/`fees`/`time_in`/`time_out`/`exit_reason`/`r_multiple`/`risk_amount` —
  those come from `BitfundedImportController`/backtest fills only. The trade form
  captures pre-entry intent (strategy, stop/target, psychology); the importer captures
  what actually happened. `entry_price` is the one exception (v3.17.3).
- **`net_pnl`, never `pnl`, for any performance figure** (expectancy, win rate, profit
  factor) — `pnl` excludes fees/funding and overstates the edge.

## 3A. DATABASE MIGRATIONS

Migration files live in `app/migrations/`, plain `.sql`, one logical change per file.
`migrate.php` scans that directory, compares against a `schema_migrations` tracking
table it creates itself, and applies whatever is pending, in filename order. Every
applied/baselined file has its sha256 checksum recorded — editing an already-applied
file is detected and blocks the runner rather than silently re-running. **DDL commits
implicitly on both MySQL and MariaDB — there is no rollback.** Keep migrations small.

### Naming

`migrations/YYYY_MM_DD_NNNN_short_description.sql` — the filename is the sort order,
sequence number zero-padded and unique for that date.

### Adding a migration

1. Write the `.sql` file — plain SQL, statements separated by `;`, no PHP.
2. **Every `CREATE TABLE` must specify `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=
   utf8mb4_general_ci` explicitly.** Without it, a new table silently falls back to
   `latin1_swedish_ci` and mangles non-Latin1 text. Check this before every `CREATE
   TABLE`, not after (this exact mistake has shipped once already — see archive v3.11.1).
3. **Never write `ADD COLUMN IF NOT EXISTS`, `DROP COLUMN IF EXISTS`, `ADD INDEX IF NOT
   EXISTS`, or `DROP INDEX IF EXISTS`** — MariaDB-only, MySQL 8.4 rejects all of them
   with `ERROR 1064`. `CREATE TABLE IF NOT EXISTS` is fine (standard SQL). For a
   conditional `ALTER TABLE`, query `information_schema.COLUMNS` (`.STATISTICS` for an
   index, `.TABLE_CONSTRAINTS` for a constraint) for existence, then build and run the
   `ALTER` via `PREPARE`/`EXECUTE` only when missing — see any `2026_09_3*`/`2026_09_2*`
   guarded-ALTER migration for the working pattern.
4. Add its path to `version.json`'s `"files"` array
   (`{"path": "migrations/...sql", "critical": false}`) — if it's not in the manifest,
   `updater.php` never deploys it.
5. Bump `current_version`, commit, push, tag, release (see Deploy & Release Workflow
   below).
6. **Export the database before running `?mode=run` on live** — DDL can't be rolled back.
7. Deploy via the normal updater workflow, then hit `migrate.php?mode=run&token=...`.

### Running it

Token-protected via a constant in `includes/config.php` (never in this repo):
- `migrate.php?mode=status&token=...` — lists applied/pending, changes nothing (default).
- `migrate.php?mode=run&token=...` — applies pending, stops at the first failure.
- `migrate.php?mode=baseline&token=...` — records pending as applied **without running
  them** — only ever correct for a migration describing schema that already exists.
  Missing or wrong token → 403, logged via `error_log()`.

### Known operational traps (see archive for the full incidents)

- A `status='failed'` migration is retryable/editable by design — `migrate.php` sends it
  straight back to pending with no checksum check. An `applied`/`baselined` migration is
  checksum-locked. Know which state you're in before deciding whether editing a file is
  safe.
- A pre-flight guard in a retryable migration must accept **every** state the file can
  legitimately leave things in, not just "hasn't run yet" — a guard that only passes
  once will eventually block a real retry. This has recurred multiple times; write
  identity/integrity checks, not progress checks.
- `migrate.php`'s own DB connection needs `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true`
  (confirmed set in `config.php` as of v3.21.11) and every per-statement loop should use
  `$db->query()` + `closeCursor()`, never bare `$db->exec()` — an `EXECUTE` of a
  `SELECT`-shaped prepared statement (the guarded-ALTER no-op branch) can return a real
  resultset and leave the connection unable to run the next native prepared statement.
- A bulk-import/dedup migration needs `(pair, direction)` + a time window **and**
  `entry_price` **and** `pnl` matching before treating two rows as the same execution —
  time proximity alone produces false positives on normal fast re-entries.

## 4. API ENDPOINTS REFERENCE

JS calls the API via `api(action, method, data)` → `includes/api.php?action=...`
(GET params appended to the action string, e.g. `api('get_trades&pair=BTCUSDT')`).
File uploads go through `fetch()` directly with `FormData`.

| Domain | Key actions |
|--------|-------------|
| Profile | `get_user`, `update_profile`, `update_settings` |
| Challenges | `get_challenges`, `get_active_challenge`, `add_challenge`, `update_challenge`, `delete_challenge`, `switch_challenge`, `get_ladder_tiers`, `save_ladder_tiers` |
| Trades | `get_trades`, `add_trade`, `update_trade`, `delete_trade`, `bulk_set_trade_strategy` |
| Stats / Alerts | `get_stats`, `get_alerts` |
| Calculator | `calculate_risk` (legacy, unused by current UI), `size_preview`, `auto_risk_preview`, `get_risk_status` |
| Pairs | `get_pairs`, `add_pair`, `delete_pair` |
| Import | `import_trades` (Excel, max 500), Bitfunded paste import via `BitfundedImportController`, `preview_hyro_import`/`confirm_hyro_import` via `HyroImportController` (v3.40.0) |
| Strategy | `get_strategy_trades`, `get_strategy_stats`, `add_strategy_trade`, `delete_strategy_trade` |
| Reviews | `get_reviews`, `save_review` (legacy); `ReviewEngineController` for the generated insights feed |
| Report Card | `get_report_card`, `save_report_card`, `finalize_report_card`, `reopen_report_card`, `start_report_card_block`, `stop_report_card_block`, `get_report_card_history`, block/template/mantra/ticker CRUD, `run_ai_review`, `run_weekly_ai_review`, `get_ai_reviews`, `acknowledge_ai_finding`, `get_report_card_review` |
| Backtesting | `get_backtest_session`, `get_backtest_results` (metrics/trade-list for the Results page), `get_backtest_candles`, `backtest_advance`, `backtest_rewind`, `backtest_place_order`, `backtest_cancel_order`, `backtest_close_position`, drawing CRUD via `BacktestDrawingController`, `get_gate1_settings`/`save_gate1_settings` via `Gate1SettingsController` |
| Admin (v3.36.0) | `get_admin_users`, `admin_approve_user`, `admin_reject_user`, `admin_suspend_user`, `admin_reactivate_user`, `admin_resend_activation` (v3.36.1), `get_admin_overview`, `get_admin_audit`, `admin_bulk_reject` (v3.37.0), `admin_delete_user`, `admin_bulk_delete`, `admin_impersonate_start`, `get_admin_me` (v3.39.0) — all via `AdminController`, gated by `requireAdmin()` in its constructor |

Full per-action method/controller/description table is in the archive if you need it —
this condensed version is enough to know which controller owns a given feature.

## 5. HELPER FUNCTIONS REFERENCE

### helpers.php
`csrfCheck()`, `num($val, $default)`, `validId($val)`, `safeMediaDir($uid)`,
`handleScreenshot($uid)`, `getActiveChallenge()`, `jsonInput()`, `jsonResponse($data)`,
`jsonError($msg)`, `enrichChallenge()`/`enrichChallenges()`, `computeTradeRiskFields()`,
`ladderTierForBalance()`, `tradeLimitStatus()`, `appTodayKigali()`, `staticDrawdownPct()`,
`failureBalance()`, `weekBounds()`.

### config.php (already exists, never edit)
`getDB()` (PDO connection), `uid()` (current user id from session), `currentUser()`
(full user row), `requireLogin()` (redirect if not authenticated).

## 6. HOW TO ADD A NEW FEATURE

Three steps, zero edits to existing files:

1. **Create controller** (`includes/controllers/FeatureController.php`) —
   `$db = getDB(); $uid = uid();` in the constructor, one public method per action,
   `jsonResponse([...])` to respond.
2. **Add one line to `router.php`**: `'action_name' => ['FeatureController', 'method'],`
3. **Call from JS**: `const data = await api('action_name');`

## 7. SECURITY RULES

| Feature | Implementation |
|---------|---------------|
| CSRF Protection | Origin/Referer validation via `csrfCheck()` |
| Input Validation | All numeric fields through `num()` |
| ID Validation | All IDs through `validId()` |
| Passwords | `password_hash()` + `password_verify()` |
| SQL Injection | Prepared statements with `?` everywhere |
| User Isolation | Every query includes `WHERE user_id=?` |
| File Uploads | 5MB limit, extension whitelist, MIME verification |
| Secure Filenames | `bin2hex(random_bytes(16))` |
| Import Limits | Max 500 trades per batch |
| Error Sanitization | No raw user input in error messages |
| Directory Traversal | `basename()` on all file paths |

## 8. BRAND & UI CONVENTIONS

Brand lives entirely in CSS variables (`css/style.css`) — **never hardcode a color**.

```css
--fc-bg:#FAFBFC; --fc-card:#FFFFFF; --fc-border:#E2E8F0; --fc-sidebar:#0B1D3A;
--fc-primary:#1A56DB; --fc-success:#0FA958; --fc-danger:#DC3545; --fc-warning:#F59E0B;
--fc-text:#0B1D3A; --fc-muted:#6C7A8D;
```

Off-white background, white cards, the sidebar is the **only** dark element. Green only
for profit/wins, red only for loss/danger — never decorative. Full type-scale detail
(font sizes, weights, letter-spacing per element) is in the archive if you're building a
new UI component from scratch; for everyday work just match whatever's already on the
page you're editing.

**Test viewport for any sidebar/layout change: 1366×590 minimum** (a real laptop's usable
height with browser chrome, not a bare 768px/600px headless screenshot — that only
exercises the mobile drawer branch, not the desktop-width-short-height one, and a real
regression shipped once from testing only the former). Also check 1366×768, 1920×1080,
375×600, and just above/below the 900px mobile-drawer breakpoint for anything that
touches that layout.

## 9. KNOWN ISSUES (current, unresolved)

1. **`MEDIA_BASE_DIR` constant bug** (`config.php`, not in this repo): defined using a
   bare `DIR` instead of `__DIR__`. Fix (apply by hand in CloudPanel, since `config.php`
   is never in GitHub): `define('MEDIA_BASE_DIR', __DIR__ . '/../media/uploads/');`
2. **`CalculatorController::calculate()`** (the `calculate_risk` action) is reachable by
   direct API call but nothing in the current UI exercises it — `sizePreview()` and
   `autoRiskPreview()` are separate, newer computations, not built on top of it. Don't
   assume manual testing of the Risk Calculator page exercises `calculate()`.

## 10. DEBUGGING GUIDE

**Backend error:** F12 → Network tab → find the failing API call → check Response. The
error names which controller to open (27–150 lines each).
**Frontend error:** F12 → Console tab → red error shows function name + file. Hard
refresh first (`Ctrl+Shift+R`) — a stale cached JS file is the single most common cause.

| Symptom | Cause | Fix |
|---------|-------|-----|
| "Loading..." in sidebar | No challenges in DB | Create one via Challenges page |
| Function not defined | Browser cache | Hard refresh Ctrl+Shift+R |
| 500 error on API | PHP syntax error | Check cPanel/CloudPanel error log |
| Screenshots not saving | Permission issue | Set `media/uploads/` to 755 |
| "Unknown action" | Route not in router.php | Add route line |

## 11. DEVELOPMENT RULES (ABSOLUTE)

1. **Always give complete files** — never partial code snippets.
2. **Always bump version number** with every update.
3. **Always use the GitHub updater workflow** — never manual file replacement.
4. **`config.php` is NEVER in GitHub** — ever, under any circumstances.
5. **Never put logic in `api.php`** — it's a 14-line wrapper.
6. **Never put logic in `index.php`** — it's an HTML shell.
7. **One controller per domain** — never combine features.
8. **Shared functions go in `helpers.php`** — not duplicated.
9. **Database changes go through tracked migrations** (§3A) — never manual SQL.
10. **Brand lives in CSS variables** — never hardcode colors.
11. **Always test after deploy** — dashboard, add trade, challenges, profile, calculator.
12. **Change the updater only through `includes/updater_core.php`** (v3.38.0 design, tested by `tests/updater_core_guard.php`); `updater.php` is just its admin-gated endpoint.
13. **When a change is agreed, implement it and commit, tag, push, and release in the
    same turn** — do not stop to ask for confirmation. Finish the whole pipeline
    (commit → tag → push → GitHub Release) before ending the turn, not just the code
    change.
14. **Comments are 2 lines maximum.** History, rationale, and the "why" behind a
    decision go in the commit message, not inline in the code. Don't rewrite or expand
    an existing comment unless the code directly under it is changing in this same edit.
15. **Testing cadence:** during development, run only the `tools/ui-harness` suite for
    the feature you're actively touching. Run the **full** suite (every `drive*.mjs`
    driver) plus the duplicate-name scan **once, before release** — not after every
    small change.

## 12. TESTING — UI HARNESS

`tools/ui-harness/` is a DB-free, browser-driven Playwright harness for the Backtesting
UI (`js/backtest.js`/`js/backtest-drawings.js`) — never deployed (not in `version.json`'s
`files`, excluded via its own `.gitignore` for `node_modules/`, `out*/`,
`mock_state.json`). `setup.js` copies `app/` into a fresh OS temp dir, overlays a stub
`includes/config.php`/`includes/api.php` (mocking just enough of the API surface —
stateful for session ids 20/21/22, inert for session 6), vendors the two CDN chart libs
locally, and serves it via `php -S`.

**Drivers** (`drive.mjs`, `drive-v3223.mjs`, `drive-v3225.mjs`, `drive-v3226.mjs`, ...) —
one per release that touched this UI, each left in place and still passing after later
releases (never edit an old driver to "fix" it for new code — add a new one). Every
driver's first assertion is `scan-duplicate-names.mjs` (parses every `app/js/*.js` file's
top-level declarations via a real AST — every file is a plain global `<script>` tag
sharing one scope, so a same-named top-level function/variable in two files means the
second one silently wins, no error).

**Run a single suite** (during development, for the feature you're touching):
```
cd tools/ui-harness
timeout 300 node drive-v3226.mjs
```
**Run everything** (once, before release):
```
for f in drive*.mjs; do timeout 300 node "$f" || break; done
node scan-duplicate-names.mjs
```
Always run under a hard `timeout` — a hung browser/server should fail loudly, not hang
the session. `php -l` on every changed PHP file and `node --check` on every changed JS
file are cheap and worth running alongside the harness, every time.

## 13. DEPLOY & RELEASE WORKFLOW

### Folder structure GitHub expects

```
fsa-journal-updates/          ← Repo root
├── version.json              ← ALWAYS at repo root
└── app/                      ← ALL site files, mirroring the live site
    ├── index.php, login.php, includes/, pages/, modals/, js/, css/, migrations/, cli/
```
`includes/config.php` is **never** in this repo, under any circumstances.
`tools/ui-harness/` lives at the repo root (sibling of `app/`), never inside `app/`.

### version.json

```json
{
    "current_version": "3.3.1",
    "release_date": "2026-03-26",
    "changelog": ["One bullet per fix/feature, specific enough to act on"],
    "release_notes": "Deploy notes: schema changes, what to verify, anything unusual",
    "files": [
        {"path": "includes/controllers/TradeController.php", "critical": false}
    ],
    "db_migrations": []
}
```
- Version always bumped — never the same as previous.
- Only list files that **actually changed** — `updater.php`'s `apply` action downloads
  only what's listed, and does **not** replay older releases' own manifests. A file that
  changed only in a since-superseded release and was never repeated in a later manifest
  is silently never deployed if that release's Update Now click gets skipped — when in
  doubt about what state a live server is actually in, union every manifest since the
  last confirmed-good version rather than guessing. **This happened for real once**: a
  site updated straight from v3.23.0 to v3.24.1, got only v3.24.1's own one-file
  manifest, and silently skipped all of v3.24.0 — fixed by v3.24.2's cumulative
  manifest. `git diff --name-only <old-tag> <new-tag> -- app/` (excluding `app/tests/`
  and `app/docs/`) is the reliable way to build that union — don't reconstruct it from
  memory or from release notes prose.
- `critical: true` means "never auto-overwrite this file" (for something like
  `config.php`) — **not** "this file matters, make sure it deploys." Every real code
  change should be `critical: false`.
- `db_migrations` is the old inline mechanism (still executed by `updater.php`, no
  checksum, no ledger) — always include it, even empty; don't add new work to it, use
  the tracked runner (§3A) instead.

### Release checklist

1. Make the code change. Keep comments to 2 lines max (see Development Rule 14);
   explain the why in the commit message instead.
2. Run the harness suite for the feature you touched (§12).
3. Before tagging: run **every** harness driver + the duplicate-name scan, `php -l` and
   `node --check` on every changed file.
4. Bump `version.json`'s `current_version` + `files` array + `db_migrations` if a
   migration was added. Bump the "Current Version" line in this file too — it appears
   twice: the Live Details table near the top, and the session-starter template below.
5. If a migration was added, document it in `app/migrations/` per §3A and list it in
   `version.json`'s `files`.
6. Commit, tag (`vX.Y.Z`), push **both** `main` and the tag, in the same turn — do not
   stop to ask for confirmation (Development Rule 13).
7. Publish a GitHub release for the tag (`gh release create`), with screenshots if the
   change is visual.
8. Verify the push landed: `git ls-remote origin refs/heads/main refs/tags/vX.Y.Z` —
   both should point at the same commit.
9. If a migration shipped: after Acrob runs Update Now, back up the live DB, then hit
   `migrate.php?mode=run&token=...` — this step is Acrob's to trigger, not something to
   assume happened automatically.
10. Ask Acrob to confirm `updater.php` reports the new version as `local_version` — a
    repo/tag version bump doesn't guarantee the live server actually pulled it (see the
    manifest-union note above for why that can silently diverge).

### Claude Code session starter

```
Project: FundedControl — PHP 8.1 + MySQL 8.4 + Vanilla JS
Live URL: https://www.fundedcontrol.com/
Repo: https://github.com/frisoftltd/fsa-journal-updates
Current Version: v3.45.0
Server: Hetzner CX23 VPS (Helsinki), CloudPanel, nginx + PHP-FPM — see §1A
DB: fundedcontrol on 127.0.0.1:3306
CLAUDE.md is in the repo root — read it for full context; docs/CHANGELOG-archive.md
has the per-release history if you need it.

Task: [describe what you need]
```
GitHub access in this environment is an already-authenticated `gh` CLI — no token needs
pasting. If a fresh environment ever lacks that, `gh auth login` once is sufficient.

*FundedControl — Control Your Trading. Get Funded. Stay Funded.*
*Built by Acrob — a trader who's been in the red and came back disciplined.*
