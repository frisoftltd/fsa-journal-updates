-- Exact external identity for imported trades (source stays 'import'; external_source='hyro').
-- NULL = no external id (manual/Bitfunded rows); NULLs never collide in the UNIQUE index.
--
-- ROLLBACK (manual, not part of the migration):
--   ALTER TABLE trades
--     DROP INDEX uq_trades_external,
--     DROP COLUMN external_id,
--     DROP COLUMN external_source;

ALTER TABLE trades
    ADD COLUMN external_source VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER source,
    ADD COLUMN external_id VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL DEFAULT NULL AFTER external_source,
    ADD UNIQUE KEY uq_trades_external (challenge_id, external_source, external_id);
