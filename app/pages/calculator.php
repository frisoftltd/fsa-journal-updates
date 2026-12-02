
<!-- ── AUTO RISK CALCULATOR (v3.17.0, amended v3.17.1) ──
     Stop loss % is the only required input — balance, risk %, and the margin/limit
     bookkeeping all come from the active challenge and trades already taken. No Calculate
     button: js/calculator.js recomputes live (debounced) on every input change via
     CalculatorController::autoRiskPreview()/getRiskStatus().

     v3.17.1 STOP-state amendment: balance, margin in use, available margin, the open-
     positions list, and the status strip stay visible even when a trade limit is
     reached — only the stop%-dependent sizing numbers (risk/position/margin/quantity)
     and "Use in Trade Form →" disappear, inside #calc-results-inner. Those five always-
     visible pieces live outside that container specifically so js/calculator.js never
     has to touch them when rendering a STOP state. -->
<div class="page" id="page-calculator">
  <div style="max-width:900px;margin:0 auto">

    <!-- Live status strip — replaces the old static "Max 2 trades/day | ..." notice bar.
         Every number here comes from CalculatorController::getRiskStatus(); nothing is
         hardcoded. Always visible, including during a STOP. -->
    <div class="card" id="calc-status-strip" style="margin-bottom:16px;padding:10px 14px">
      <div id="calc-status-normal" style="display:flex;gap:16px;flex-wrap:wrap;font-size:12px;font-family:var(--font-mono);align-items:center">
        <span id="cs-trades-day">Today —/—</span>
        <span id="cs-trades-week">Week —/—</span>
        <span id="cs-losses-day">Losses today —/—</span>
        <span id="cs-daily-pnl">Daily P&amp;L —</span>
      </div>
      <div id="calc-status-stop" style="display:none;color:var(--red);font-family:var(--font-head);font-size:13px;text-align:center;padding:4px 0"></div>
    </div>

    <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">
      <div class="card">
        <div class="card-title">Inputs</div>
        <div class="form-group" style="margin-bottom:14px">
          <label>Challenge</label>
          <select id="calc-challenge" onchange="onCalcChallengeChange()" style="width:100%"></select>
        </div>
        <!-- v3.32.0 — Custom capital mode: sizes against a typed capital figure with no
             challenge behind it at all. Hidden unless "Custom capital" is the selected
             option (appended after the real challenges in js/calculator.js). -->
        <div class="form-group" id="calc-custom-capital-wrap" style="display:none;margin-bottom:14px">
          <label>Capital ($) <span style="color:var(--red)">*</span></label>
          <input type="number" id="calc-custom-capital" step="0.01" placeholder="e.g. 10000" oninput="scheduleCalcUpdate()">
          <div id="calc-custom-capital-hint" style="font-size:10px;color:var(--text3);margin-top:4px;display:none">Enter a positive capital amount to see outputs.</div>
        </div>
        <div id="calc-custom-extra-wrap" style="display:none;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:14px">
          <div class="form-group" style="margin-bottom:0">
            <label>Margin already in use ($) <span style="font-weight:400;color:var(--text3)">— optional</span></label>
            <input type="number" id="calc-custom-margin-in-use" step="0.01" placeholder="0" oninput="scheduleCalcUpdate()">
          </div>
          <div class="form-group" style="margin-bottom:0">
            <label>Max Drawdown ($) <span style="font-weight:400;color:var(--text3)">— optional, for Room to Fail</span></label>
            <input type="number" id="calc-custom-max-drawdown" step="0.01" placeholder="optional" oninput="scheduleCalcUpdate()">
          </div>
        </div>
        <!-- v3.33.0 — Custom capital's own risk ladder, fully independent of any real
             challenge's risk_ladder_tiers rows. "From balance" only — each tier's upper
             bound is implicitly the next tier's own From, so there's no gap/overlap to
             create. Flat risk % is the shortcut when the ladder below is left empty. -->
        <div id="calc-custom-ladder-wrap" style="display:none;margin-bottom:14px">
          <div class="form-group" style="margin-bottom:10px">
            <label>Flat risk % <span style="font-weight:400;color:var(--text3)">— used only if the ladder below is empty</span></label>
            <input type="number" id="calc-custom-flat-risk" step="0.01" placeholder="e.g. 0.5" oninput="scheduleCalcUpdate()">
          </div>
          <label>Custom risk ladder <span style="font-weight:400;color:var(--text3)">— optional, wins over flat % when filled in</span></label>
          <div id="calc-custom-ladder-rows" style="display:flex;flex-direction:column;gap:6px;margin:6px 0"></div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button type="button" class="btn" onclick="addCalcCustomLadderRow()">+ Add tier</button>
            <button type="button" class="btn" onclick="loadCalcCustomDefaultLadder()">Load default ladder</button>
          </div>
          <div id="calc-custom-ladder-hint" style="font-size:10px;color:var(--text3);margin-top:8px;display:none"></div>
        </div>
        <!-- Balance/Margin in Use/Available Margin — always visible, even during a
             trade-limits STOP (v3.17.1 §3). Risk % is stop%-independent too (ladder tier
             only needs balance), so it stays here rather than inside the STOP-hidden
             outputs card. -->
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:14px">
          <div>
            <div style="font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px">Balance (current)</div>
            <div id="calc-balance-display" style="font-family:var(--font-head);font-size:16px">—</div>
            <!-- v3.22.0 — the ladder's own tier is deliberately locked to the start-of-day
                 balance for the whole session (so an earlier trade closing today can't
                 flip which tier the NEXT one is measured against); shown small here so
                 that's visible without it being mistaken for the trader's actual balance,
                 which is the figure above. -->
            <div id="calc-balance-day-start-display" style="font-size:10px;color:var(--text3);margin-top:2px">Start of day (tier basis): —</div>
          </div>
          <div>
            <div id="calc-risk-pct-label" style="font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px">Risk % (ladder, auto)</div>
            <div id="calc-risk-pct-display" style="font-family:var(--font-head);font-size:16px">—</div>
            <!-- v3.27.2 — Calculator fallback for a challenge with no active ladder tier
                 (every challenge except Bitfunded Altcoin, until its own ladder is set in
                 Edit Challenge → Risk Ladder): a clearly-labelled, editable Risk % input
                 instead of leaving every output blank. Never persisted — same one-shot,
                 typed-fresh convention as Leverage/Entry Price above. -->
            <div id="calc-risk-pct-manual-wrap" style="display:none;margin-top:4px">
              <div style="font-size:9px;color:var(--orange);margin-bottom:2px">⚠ No ladder set for this challenge — enter Risk % manually</div>
              <input type="number" id="calc-risk-pct-manual" step="0.01" placeholder="e.g. 0.5" oninput="scheduleCalcUpdate()" style="width:100%;font-size:13px;padding:4px 6px">
            </div>
          </div>
          <div>
            <div style="font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px">Margin in Use</div>
            <div id="calc-margin-in-use-display" style="font-family:var(--font-head);font-size:16px;color:var(--orange)">—</div>
          </div>
          <div>
            <div style="font-size:10px;color:var(--text3);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px">Available Margin</div>
            <div id="calc-available-margin-display" style="font-family:var(--font-head);font-size:16px;color:var(--green)">—</div>
          </div>
        </div>
        <div class="form-group" style="margin-bottom:14px"><label>Stop Loss (%) <span style="color:var(--red)">*</span></label><input type="number" id="calc-stop-pct" step="0.01" placeholder="e.g. 1.61" oninput="scheduleCalcUpdate()"></div>
        <div class="form-group" style="margin-bottom:14px"><label>Leverage (x)</label><input type="number" id="calc-leverage" step="0.01" placeholder="e.g. 5" oninput="scheduleCalcUpdate()"></div>
        <div class="form-group" style="margin-bottom:0"><label>Entry Price <span style="font-weight:400;color:var(--text3)">— optional, only for quantity</span></label><input type="number" id="calc-entry" step="0.0001" placeholder="optional" oninput="scheduleCalcUpdate()"></div>
      </div>
      <div class="card" id="calc-results" style="display:flex;flex-direction:column;justify-content:center">
        <div class="card-title">Live Outputs</div>
        <div id="calc-results-inner" style="color:var(--text3);text-align:center;padding:30px 0">Enter a stop loss % to see position sizing</div>
      </div>
    </div>

    <!-- Open Positions — always visible, including during a STOP (v3.17.1 §3). Each
         row's planned_margin is what margin_in_use above sums. -->
    <div class="card" style="margin-top:16px">
      <div class="card-title">Open Positions</div>
      <div id="calc-open-positions">
        <div style="color:var(--text3);font-size:12px;padding:8px 0">Loading…</div>
      </div>
    </div>

    <div class="card" style="margin-top:16px">
      <div class="card-title">Risk Rules</div>
      <div id="calc-ladder-tiers" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px">
        <div style="color:var(--text3);font-size:12px;padding:8px 0">Loading ladder…</div>
      </div>
    </div>

  </div>
</div>
