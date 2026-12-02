-- v3.35.0 — "Resend verification email" (login.php) needs a per-account timestamp of the
-- last verification email actually attempted, so it can throttle to at most one every 5
-- minutes regardless of whether that attempt succeeded. register.php's own initial send
-- counts too (set at INSERT time), so a resend click seconds after signing up is throttled
-- the same way a second resend click would be -- one timestamp, one rule, not two.
--
-- NULL means "never attempted" (a legacy account from before this release, or one whose
-- very first send somehow didn't run) -- never a reason to block a resend on its own.
--
-- Same information_schema-check + PREPARE/EXECUTE guarded-ALTER pattern as
-- 2026_10_28_0001 (CLAUDE.md §3A step 2a) -- MySQL 8.4 has no ADD COLUMN IF NOT EXISTS.

SET @col_exists = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'verification_sent_at'
);
SET @add_col_sql = IF(@col_exists = 0,
  'ALTER TABLE users ADD COLUMN verification_sent_at DATETIME NULL AFTER verification_token',
  'SELECT 1'
);
PREPARE add_col_stmt FROM @add_col_sql;
EXECUTE add_col_stmt;
DEALLOCATE PREPARE add_col_stmt;

-- Rollback (manual, not run by migrate.php): ALTER TABLE users DROP COLUMN verification_sent_at;
-- -- safe, nothing else in the schema references this column.
