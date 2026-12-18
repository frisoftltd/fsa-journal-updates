-- Exact external identity for imported trades (source stays 'import'; external_source='hyro').
-- external_id is unique per challenge; external_fingerprint is a non-unique duplicate-detection key.
-- NULL = not imported from an external system; NULLs never collide in the UNIQUE index.
--
-- ROLLBACK (manual, not part of the migration):
--   ALTER TABLE trades
--     DROP INDEX idx_trades_external_fingerprint,
--     DROP INDEX uq_trades_external,
--     DROP COLUMN external_fingerprint,
--     DROP COLUMN external_id,
--     DROP COLUMN external_source;

ALTER TABLE trades
    ADD COLUMN external_source VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER source,
    ADD COLUMN external_id VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER external_source,
    ADD COLUMN external_fingerprint VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER external_id,
    ADD UNIQUE KEY uq_trades_external (challenge_id, external_source, external_id),
    ADD KEY idx_trades_external_fingerprint (challenge_id, external_source, external_fingerprint);
