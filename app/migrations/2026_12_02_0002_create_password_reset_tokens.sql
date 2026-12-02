-- v3.35.0 — password reset (forgot-password.php / reset-password.php). Only the token's
-- SHA-256 hash is ever stored, never the plaintext token itself -- the plaintext exists
-- only in the one email it's sent in and the reset link the trader clicks, same convention
-- as users.verification_token except hashed (a verification token is single-use the moment
-- it's consumed too, but it isn't security-sensitive the same way a password-reset token
-- is: whoever holds it can set a NEW password outright).
--
-- "Newest token only" (the briefing's own requirement) is enforced in code, not schema --
-- includes/auth.php::createPasswordResetToken() deletes every existing unused row for that
-- user_id before inserting the new one, so there is never more than one valid row per user
-- at a time; this table does not need a UNIQUE(user_id) to express that, since a USED or
-- EXPIRED row deliberately stays (a thin audit trail of past resets), only ever one
-- *unused, unexpired* row can exist per user by construction.
--
-- CREATE TABLE IF NOT EXISTS only -- brand-new table, no MariaDB-only conditional-DDL
-- clause needed (CLAUDE.md §3A step 2a).
CREATE TABLE IF NOT EXISTS password_reset_tokens (
  id          INT NOT NULL AUTO_INCREMENT,
  user_id     INT NOT NULL,
  token_hash  CHAR(64) NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at  DATETIME NOT NULL,
  used_at     DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_prt_user_id (user_id),
  KEY idx_prt_token_hash (token_hash),
  CONSTRAINT fk_prt_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Rollback (manual, not run by migrate.php): DROP TABLE password_reset_tokens; -- safe,
-- nothing else in the schema references this table.
