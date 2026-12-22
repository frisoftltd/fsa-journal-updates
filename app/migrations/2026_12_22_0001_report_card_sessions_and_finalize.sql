-- v3.42.0: Report Card session timer and finalize. Seven nullable columns, no backfill, no existing row changes.
-- report_card_blocks: started_at, ended_at (UTC) record when the trader pressed Start and Stop on a block.
-- report_cards: finalized_at plus a grade snapshot (computed_score, computed_grade, grade_breakdown, alignment_rule_score).
-- The snapshot is written once at Finalize and never recomputed while the card is locked.
-- Existing cards keep NULL in every new column, so their status, manual grade and block grades are untouched.
-- Same information_schema check plus PREPARE/EXECUTE pattern as the other guarded ALTERs (MySQL 8.4 has no ADD COLUMN IF NOT EXISTS).
-- Export the database before running this, DDL cannot be rolled back.

SET @c1 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'report_card_blocks' AND COLUMN_NAME = 'started_at');
SET @s1 = IF(@c1 = 0, 'ALTER TABLE report_card_blocks ADD COLUMN started_at DATETIME NULL DEFAULT NULL AFTER comments', 'SELECT 1');
PREPARE p1 FROM @s1;
EXECUTE p1;
DEALLOCATE PREPARE p1;

SET @c2 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'report_card_blocks' AND COLUMN_NAME = 'ended_at');
SET @s2 = IF(@c2 = 0, 'ALTER TABLE report_card_blocks ADD COLUMN ended_at DATETIME NULL DEFAULT NULL AFTER started_at', 'SELECT 1');
PREPARE p2 FROM @s2;
EXECUTE p2;
DEALLOCATE PREPARE p2;

SET @c3 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'report_cards' AND COLUMN_NAME = 'finalized_at');
SET @s3 = IF(@c3 = 0, 'ALTER TABLE report_cards ADD COLUMN finalized_at DATETIME NULL DEFAULT NULL AFTER status', 'SELECT 1');
PREPARE p3 FROM @s3;
EXECUTE p3;
DEALLOCATE PREPARE p3;

SET @c4 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'report_cards' AND COLUMN_NAME = 'computed_score');
SET @s4 = IF(@c4 = 0, 'ALTER TABLE report_cards ADD COLUMN computed_score TINYINT UNSIGNED NULL DEFAULT NULL AFTER finalized_at', 'SELECT 1');
PREPARE p4 FROM @s4;
EXECUTE p4;
DEALLOCATE PREPARE p4;

SET @c5 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'report_cards' AND COLUMN_NAME = 'computed_grade');
SET @s5 = IF(@c5 = 0, 'ALTER TABLE report_cards ADD COLUMN computed_grade ENUM(''A'',''B'',''C'',''D'',''F'') NULL DEFAULT NULL AFTER computed_score', 'SELECT 1');
PREPARE p5 FROM @s5;
EXECUTE p5;
DEALLOCATE PREPARE p5;

SET @c6 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'report_cards' AND COLUMN_NAME = 'grade_breakdown');
SET @s6 = IF(@c6 = 0, 'ALTER TABLE report_cards ADD COLUMN grade_breakdown JSON NULL DEFAULT NULL AFTER computed_grade', 'SELECT 1');
PREPARE p6 FROM @s6;
EXECUTE p6;
DEALLOCATE PREPARE p6;

SET @c7 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'report_cards' AND COLUMN_NAME = 'alignment_rule_score');
SET @s7 = IF(@c7 = 0, 'ALTER TABLE report_cards ADD COLUMN alignment_rule_score TINYINT UNSIGNED NULL DEFAULT NULL AFTER grade_breakdown', 'SELECT 1');
PREPARE p7 FROM @s7;
EXECUTE p7;
DEALLOCATE PREPARE p7;

-- Rollback (manual, not run by migrate.php): ALTER TABLE report_card_blocks DROP COLUMN started_at, DROP COLUMN ended_at;
-- then ALTER TABLE report_cards DROP COLUMN finalized_at, DROP COLUMN computed_score, DROP COLUMN computed_grade, DROP COLUMN grade_breakdown, DROP COLUMN alignment_rule_score;
-- Dropping them discards recorded session times and the grade snapshots. Prefer rolling back only the code (the pre-v3.42.0 code never reads them).
