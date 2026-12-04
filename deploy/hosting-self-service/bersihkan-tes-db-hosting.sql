-- Hanya untuk membersihkan objek milik tes-db-hosting.sql bila uji terputus.
-- Boleh dijalankan ulang; tidak menyentuh tabel aplikasi.
USE `berryl_rylva_green`;
DROP VIEW IF EXISTS `rv_host_probe_c2f7151c_view`;
DROP PROCEDURE IF EXISTS `rv_host_probe_c2f7151c_append`;
DROP TABLE IF EXISTS `rv_host_probe_c2f7151c_rows`;
DO RELEASE_LOCK(CONCAT('rv-host-probe-', LEFT(SHA2(DATABASE(), 256), 40)));

SELECT IF(
  (SELECT COUNT(*) = 0 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME IN ('rv_host_probe_c2f7151c_rows', 'rv_host_probe_c2f7151c_view'))
  AND (SELECT COUNT(*) = 0 FROM information_schema.ROUTINES
    WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'rv_host_probe_c2f7151c_append')
  AND (SELECT COUNT(*) = 0 FROM information_schema.TRIGGERS
    WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'rv_host_probe_c2f7151c_rows'),
  'DB_CLEANUP=OK', 'DB_CLEANUP=FAIL'
) AS hasil;
