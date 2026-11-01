-- FundedControl — v3.31.0 data repair
-- Fixes: the live ENAUSDT trade closed 2026-10-30 was imported with a false margin-era
-- funding figure (funding=-82.50, net_pnl=+36.45 on a card that actually lost -46.04) --
-- bf_find_open_position_rows() (bitfunded_parser.php) matched Open Position fills by
-- exact-second equality only, and ENAUSDT's own fills landed on two different seconds
-- (14:24:19 / 14:24:20). The exact-match branch found the :19 fill, returned
-- immediately, and never reached the fallback that could have caught :20 too -- see
-- CLAUDE.md v3.31.0 for the full diagnosis and the fix (now a flat +/-5s window).
--
-- The WHERE clause below is deliberately narrow -- pair, trade_date, AND the exact
-- symptomatic funding/net_pnl pair, each within a tight tolerance -- so this can never
-- touch any other ENAUSDT trade, and re-running it after the row is already fixed (by
-- this migration, or by re-pasting the same import once v3.31.0 is live) is a no-op, not
-- a second, wrong correction.
--
-- funding is set to 0, not NULL, on Acrob's own confirmation that the real account has
-- no meaningful funding cost on this specific trade once both fills are counted
-- (CLAUDE.md's own NULL-means-unrecorded/0-means-measured convention still applies
-- elsewhere -- this is the one case where 0 is the actual measured answer). -46.04 is
-- Acrob's own figure from Bitfunded's Position History card for this trade; re-running
-- the Bitfunded import for this date (now fixed) will produce the exact-to-4-decimals
-- figure and silently supersede this approximate correction when it's matched and
-- updated again, which is fine -- this migration does not need to be the last word.
--
-- ⚠ BACK UP THE trades TABLE BEFORE mode=run.
--   mysqldump -u <user> -p fundedcontrol trades > trades_backup_2026_11_01.sql
--
-- **Audit query — run this by hand first (phpMyAdmin or mysql CLI), NOT part of this
-- file** (migrate.php executes every statement via PDO and never renders a SELECT's
-- result set, same reason the 2026_09_24_0001 migration's own preview query is also
-- hand-run-only). Lists every OTHER Bitfunded-imported trade whose funding looks like it
-- came from the same margin-gap mechanism -- large relative to whichever of pnl/funding
-- itself is bigger, the same ratio bf_reconcile_trade_funding()'s own v3.31.0 sanity
-- guard now uses. Nothing this query finds should be modified until Acrob reviews and
-- approves each one individually -- this is a list to look at, not a list to fix in bulk:
--
--   SELECT id, challenge_id, pair, direction, trade_date, pnl, fees, funding, net_pnl,
--          ROUND(ABS(funding) / GREATEST(ABS(pnl), 5), 4) AS funding_to_pnl_ratio
--   FROM trades
--   WHERE source = 'import' AND funding IS NOT NULL
--     AND ABS(funding) > GREATEST(ABS(pnl) * 0.20, 5)
--   ORDER BY funding_to_pnl_ratio DESC, trade_date;
--
UPDATE trades
SET funding = 0, net_pnl = -46.04
WHERE pair = 'ENAUSDT'
  AND trade_date = '2026-10-30'
  AND ABS(funding - (-82.50)) < 0.01
  AND ABS(net_pnl - 36.45) < 0.01;
