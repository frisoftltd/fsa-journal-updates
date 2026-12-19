<!-- ── HYRO PASTE IMPORTER ── -->
<div class="page" id="page-hyroimport">
  <div style="max-width:960px;margin:0 auto">
    <div class="card" style="margin-bottom:16px">
      <div class="card-title">HyroTrader import — paste from Hyro's own terminal</div>
      <div style="font-size:12px;color:var(--text2);line-height:1.7">
        Firm: <strong>HyroTrader</strong> only. In the Hyro terminal, open the <strong>Trade History</strong> table (required), and optionally
        <strong>Order History</strong> and the trade's <strong>Details</strong> panel, select the text, copy and paste it below.
        Bitfunded pastes are rejected here — use the <strong>Import</strong> page for Bitfunded.<br>
        Times in Hyro's tables are read in the source timezone below and stored in <strong>UTC</strong>. Nothing is written until you confirm.
        Your own stop, target, strategy, notes and journal are never changed; a match only fills in the execution data.
      </div>
    </div>

    <div class="card" style="margin-bottom:16px">
      <div class="card-title">1. Challenge and timezone</div>
      <div class="form-group"><label>Import into</label><select id="hy-challenge-select" style="width:100%"></select></div>
      <div class="form-group" style="margin-top:10px">
        <label>Source timezone of the pasted times</label>
        <input type="text" id="hy-source-tz" list="hy-tz-list" value="Africa/Kigali" autocomplete="off" style="width:100%">
        <datalist id="hy-tz-list">
          <option value="Africa/Kigali"></option><option value="UTC"></option><option value="Europe/London"></option>
          <option value="Europe/Berlin"></option><option value="America/New_York"></option><option value="Asia/Dubai"></option>
        </datalist>
        <div style="font-size:11px;color:var(--text3);margin-top:4px">Default Africa/Kigali (what Hyro's terminal shows). The preview shows both the pasted and the stored UTC time.</div>
      </div>
    </div>

    <div class="card" style="margin-bottom:16px">
      <div class="card-title">2. Trade History — required</div>
      <div style="font-size:12px;color:var(--text2);line-height:1.6;margin-bottom:10px">
        Hyro terminal → <strong>Trade History</strong>: columns <code>Closed · Symbol · Direction · Qty · Entry · Close · ROE · Realized P&amp;L</code>.
      </div>
      <textarea id="hy-trade-history" rows="6" placeholder="Paste the Trade History table here…" class="hy-paste"></textarea>
    </div>

    <div class="card" style="margin-bottom:16px">
      <div class="card-title">3. Order History — optional</div>
      <div style="font-size:12px;color:var(--text2);line-height:1.6;margin-bottom:10px">
        Hyro terminal → <strong>Order History</strong>: gives the opening time (to the second) and the exit reason (stop loss / take profit / manual).
      </div>
      <textarea id="hy-order-history" rows="5" placeholder="Paste the Order History table here… (optional)" class="hy-paste"></textarea>
    </div>

    <div class="card" style="margin-bottom:16px">
      <div class="card-title">4. Trade Details — optional, recommended</div>
      <div style="font-size:12px;color:var(--text2);line-height:1.6;margin-bottom:10px">
        The Details panel of the closed trade: gives the closing order ID (an exact identity, so a re-paste can never duplicate it), commissions and funding.
        Without it, a synthetic key built from symbol, side, size, prices and close minute is used instead.
      </div>
      <textarea id="hy-details" rows="5" placeholder="Paste the Details panel text here… (optional)" class="hy-paste"></textarea>
    </div>

    <div class="card" style="margin-bottom:16px">
      <div class="card-title">5. Positions — optional, ignored</div>
      <div style="font-size:12px;color:var(--text2);line-height:1.6;margin-bottom:10px">
        Nothing is imported from this table. If you paste it, it is only used to count the still-open positions that are skipped.
      </div>
      <textarea id="hy-positions" rows="3" placeholder="Paste the Positions table here… (optional)" class="hy-paste"></textarea>
    </div>

    <div style="display:flex;gap:10px;margin-bottom:8px">
      <button class="btn btn-primary" style="flex:1" onclick="hyPreview()">Preview</button>
      <button class="btn btn-success" style="flex:1" id="hy-confirm-btn" onclick="hyConfirm()" disabled>Confirm Import</button>
    </div>
    <div id="hy-confirm-hint" style="font-size:12px;color:var(--text3);margin-bottom:16px;min-height:16px"></div>

    <div id="hy-error" class="card" style="display:none;border-color:var(--red);margin-bottom:16px">
      <div style="color:var(--red);font-size:13px;line-height:1.6" id="hy-error-text"></div>
    </div>

    <div id="hy-preview-result" style="display:none">
      <div class="card" style="margin-bottom:16px">
        <div class="card-title">Preview — writes nothing</div>
        <div id="hy-summary" style="font-size:13px;line-height:2;font-family:var(--font-mono,monospace)"></div>
        <div id="hy-warnings" style="margin-top:8px;font-size:12px;line-height:1.7;color:var(--orange)"></div>
      </div>
      <div id="hy-rows"></div>
    </div>

    <div id="hy-confirm-result" class="card" style="display:none">
      <div class="card-title">Import complete</div>
      <div id="hy-confirm-summary" style="font-size:13px;line-height:2;font-family:var(--font-mono,monospace)"></div>
      <button class="btn btn-primary" style="margin-top:10px" onclick="showPage('trades')">Go to Trade Log →</button>
    </div>
  </div>
</div>
<style>
  .hy-paste{width:100%;font-family:var(--font-mono,monospace);font-size:11px;background:var(--bg3);border:1px solid var(--border);border-radius:8px;color:var(--text);padding:10px;resize:vertical}
  .hy-row{margin-bottom:12px}
  .hy-badge{display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:10px;border:1px solid currentColor;margin-left:8px;vertical-align:middle}
  .hy-grid{display:grid;grid-template-columns:150px 1fr;gap:4px 12px;font-size:12px;line-height:1.7;margin:8px 0}
  .hy-grid dt{color:var(--text3)}
  .hy-grid dd{margin:0;font-family:var(--font-mono,monospace)}
  .hy-choices{margin-top:10px;border-top:1px solid var(--border);padding-top:10px;font-size:12px;line-height:1.6}
  .hy-choice{display:flex;gap:8px;align-items:flex-start;justify-content:flex-start;padding:5px 0;font-size:12px;color:var(--text);text-transform:none;letter-spacing:normal;text-align:left;cursor:pointer}
  .hy-choice input{width:auto;flex:none;margin-top:3px;padding:0;accent-color:var(--blue)}
  .hy-choice span{flex:1}
  .hy-choice.disabled{opacity:.55}
  .hy-note{font-size:11px;color:var(--text3)}
</style>
