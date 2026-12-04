-- Read-only inventory for the selected database, before and after migration 0005.
-- Run the PHP full-chain verifier with the trusted external anchor separately.
SELECT DATABASE() AS databaseName, VERSION() AS databaseVersion;

SELECT COLUMN_NAME, COLUMN_TYPE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'log_audit'
  AND COLUMN_NAME IN ('versi_hash', 'hash_sebelumnya', 'hash_entri')
ORDER BY ORDINAL_POSITION;

SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION, DEFINER
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'log_audit'
ORDER BY TRIGGER_NAME;

SELECT ROUTINE_NAME, ROUTINE_TYPE, SECURITY_TYPE, DEFINER
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'audit_append';

SELECT TABLE_NAME, SECURITY_TYPE, IS_UPDATABLE, DEFINER
FROM information_schema.VIEWS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vw_log_audit';

SELECT COUNT(*) AS entries, MIN(id) AS firstId, MAX(id) AS lastId
FROM log_audit;

SELECT id, hash_entri
FROM log_audit
ORDER BY id DESC
LIMIT 1;
