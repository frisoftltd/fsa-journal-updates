-- v3.45.0: trades.r_multiple defaults to NULL instead of 0.00, so a trade saved without an R stores "no R", not 0R.
-- Changes the column definition only. No existing row is updated (the 0.00 values stay until a separate, approved cleanup).
-- Keeps the column's current type and comment, read from information_schema, and does nothing if it is already NULL DEFAULT NULL.
-- MySQL 8.4 safe: no IF EXISTS forms, guarded PREPARE/EXECUTE as in 2026_10_28_0001.

SET @r_type = (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trades' AND COLUMN_NAME = 'r_multiple');
SET @r_done = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trades' AND COLUMN_NAME = 'r_multiple'
    AND IS_NULLABLE = 'YES' AND (COLUMN_DEFAULT IS NULL OR COLUMN_DEFAULT = 'NULL'));
SET @r_comment = (SELECT COLUMN_COMMENT FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trades' AND COLUMN_NAME = 'r_multiple');
SET @r_sql = IF(@r_type IS NOT NULL AND @r_done = 0,
  CONCAT('ALTER TABLE trades MODIFY COLUMN r_multiple ', @r_type, ' NULL DEFAULT NULL',
         IF(@r_comment IS NOT NULL AND @r_comment <> '', CONCAT(' COMMENT ', QUOTE(@r_comment)), '')),
  'SELECT 1');
PREPARE r_stmt FROM @r_sql;
EXECUTE r_stmt;
DEALLOCATE PREPARE r_stmt;

-- Rollback (manual, not run by migrate.php): ALTER TABLE trades ALTER COLUMN r_multiple SET DEFAULT 0.00
