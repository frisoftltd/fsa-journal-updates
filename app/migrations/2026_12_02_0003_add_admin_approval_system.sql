-- v3.36.0 — approval-based registration + super admin dashboard.
--
-- status DEFAULTs to 'pending' for every row the ALTER touches (existing AND any new
-- row inserted before the grandfather UPDATE below runs) — new signups go through
-- register.php, which sets status='pending' explicitly anyway, so this default only
-- actually matters for the grandfather step itself: it's the "everyone starts pending"
-- baseline the UPDATE then narrows down from, not a value anything reads as final.
--
-- Grandfather rule (exact, from the briefing): every existing user with email_verified=1,
-- OR with no email at all, becomes 'approved'. Everyone else (an existing, never-verified
-- account — e.g. the bot-style signups already observed in this table) is left at the
-- 'pending' default untouched — there is deliberately no second UPDATE for that half; it
-- falls out of the DEFAULT by construction, nothing to get out of sync.
--
-- Same information_schema-check + PREPARE/EXECUTE guarded-ALTER pattern as every prior
-- ALTER in this migrations folder (CLAUDE.md §3A step 2a) — MySQL 8.4 has no ADD COLUMN
-- IF NOT EXISTS. Three separate guards, not one combined ALTER, so a partial-failure
-- retry (§3A's own "accept every state a retry can leave things in" rule) only ever
-- re-attempts whichever column is actually still missing.

SET @col_exists1 = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'status'
);
SET @add_col_sql1 = IF(@col_exists1 = 0,
  'ALTER TABLE users ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT ''pending'' AFTER email_verified',
  'SELECT 1'
);
PREPARE add_col_stmt1 FROM @add_col_sql1;
EXECUTE add_col_stmt1;
DEALLOCATE PREPARE add_col_stmt1;

SET @col_exists2 = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_admin'
);
SET @add_col_sql2 = IF(@col_exists2 = 0,
  'ALTER TABLE users ADD COLUMN is_admin TINYINT(1) NOT NULL DEFAULT 0 AFTER status',
  'SELECT 1'
);
PREPARE add_col_stmt2 FROM @add_col_sql2;
EXECUTE add_col_stmt2;
DEALLOCATE PREPARE add_col_stmt2;

-- Not asked for by name, but "last login (if tracked)" in the dashboard's own column
-- list implies it should be, since it currently isn't tracked anywhere at all — a plain
-- two-line addition (this column + one UPDATE in login.php on successful sign-in) makes
-- that dashboard column real instead of permanently blank.
SET @col_exists3 = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'last_login_at'
);
SET @add_col_sql3 = IF(@col_exists3 = 0,
  'ALTER TABLE users ADD COLUMN last_login_at DATETIME NULL AFTER is_admin',
  'SELECT 1'
);
PREPARE add_col_stmt3 FROM @add_col_sql3;
EXECUTE add_col_stmt3;
DEALLOCATE PREPARE add_col_stmt3;

UPDATE users SET status = 'approved' WHERE email_verified = 1 OR email IS NULL OR email = '';

-- CREATE TABLE IF NOT EXISTS only -- brand-new table, no MariaDB-only conditional-DDL
-- clause needed (CLAUDE.md §3A step 2a).
CREATE TABLE IF NOT EXISTS admin_audit_log (
  id              INT NOT NULL AUTO_INCREMENT,
  admin_user_id   INT NOT NULL,
  target_user_id  INT NOT NULL,
  action          VARCHAR(30) NOT NULL,
  detail          VARCHAR(255) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_aal_admin (admin_user_id),
  KEY idx_aal_target (target_user_id),
  CONSTRAINT fk_aal_admin FOREIGN KEY (admin_user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_aal_target FOREIGN KEY (target_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Rollback (manual, not run by migrate.php): DROP TABLE admin_audit_log; then
-- ALTER TABLE users DROP COLUMN last_login_at, DROP COLUMN is_admin, DROP COLUMN status;
-- -- safe in that order, nothing else in the schema references any of these yet.
