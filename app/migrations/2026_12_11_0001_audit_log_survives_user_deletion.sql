-- v3.39.0 — admin_audit_log must outlive the users it talks about.
--
-- fk_aal_target (target_user_id -> users.id ON DELETE CASCADE) would erase every audit row
-- about a user the moment that user is deleted, including the deletion record itself. Drop
-- it; target_user_id stays as a plain indexed column. Two snapshot columns hold the
-- username and email as they were at deletion time (written only by delete_user rows).
-- fk_aal_admin is deliberately kept: admin accounts can never be deleted.
--
-- Guarded the same way as every earlier ALTER (CLAUDE.md §3A step 2a): MySQL 8.4 has no
-- IF EXISTS for DROP FOREIGN KEY or ADD COLUMN, so each step is its own information_schema
-- check + PREPARE/EXECUTE and is safe to retry after a partial failure.

SET @fk_exists = (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_audit_log'
    AND CONSTRAINT_NAME = 'fk_aal_target' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @drop_fk_sql = IF(@fk_exists > 0,
  'ALTER TABLE admin_audit_log DROP FOREIGN KEY fk_aal_target',
  'SELECT 1'
);
PREPARE drop_fk_stmt FROM @drop_fk_sql;
EXECUTE drop_fk_stmt;
DEALLOCATE PREPARE drop_fk_stmt;

SET @col_exists1 = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_audit_log' AND COLUMN_NAME = 'target_username'
);
SET @add_col_sql1 = IF(@col_exists1 = 0,
  'ALTER TABLE admin_audit_log ADD COLUMN target_username VARCHAR(100) NULL AFTER detail',
  'SELECT 1'
);
PREPARE add_col_stmt1 FROM @add_col_sql1;
EXECUTE add_col_stmt1;
DEALLOCATE PREPARE add_col_stmt1;

SET @col_exists2 = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_audit_log' AND COLUMN_NAME = 'target_email'
);
SET @add_col_sql2 = IF(@col_exists2 = 0,
  'ALTER TABLE admin_audit_log ADD COLUMN target_email VARCHAR(255) NULL AFTER target_username',
  'SELECT 1'
);
PREPARE add_col_stmt2 FROM @add_col_sql2;
EXECUTE add_col_stmt2;
DEALLOCATE PREPARE add_col_stmt2;

-- Rollback (manual, not run by migrate.php): ALTER TABLE admin_audit_log DROP COLUMN target_email,
-- DROP COLUMN target_username; then re-add the cascade ONLY if no row has a deleted target:
-- ALTER TABLE admin_audit_log ADD CONSTRAINT fk_aal_target FOREIGN KEY (target_user_id)
-- REFERENCES users (id) ON DELETE CASCADE;
