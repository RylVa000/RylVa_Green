-- Tempel seluruh isi berkas pada tab SQL phpMyAdmin di database proyek.
-- Hanya membuat objek percobaan dengan nama tetap di bawah, bukan tabel aplikasi.
-- Bila berhenti karena error, jalankan bersihkan-tes-db-hosting.sql.
USE `berryl_rylva_green`;
SET NAMES utf8mb4;
SET @rvProbePassed = 1;
SET @rvProbeLockName = CONCAT('rv-host-probe-', LEFT(SHA2(DATABASE(), 256), 40));

CREATE TABLE `rv_host_probe_c2f7151c_rows`
(
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  payload TEXT CHARACTER SET utf8mb4 NOT NULL,
  previousHash CHAR(64) CHARACTER SET ascii NOT NULL DEFAULT '',
  entryHash CHAR(64) CHARACTER SET ascii NOT NULL DEFAULT ''
) ENGINE = InnoDB;

DELIMITER $$
CREATE TRIGGER `rv_host_probe_c2f7151c_insert`
BEFORE INSERT ON `rv_host_probe_c2f7151c_rows`
FOR EACH ROW
BEGIN
  DECLARE priorHash CHAR(64) DEFAULT NULL;
  DECLARE lockName VARCHAR(64);
  SET lockName = CONCAT('rv-host-probe-', LEFT(SHA2(DATABASE(), 256), 40));
  IF COALESCE(IS_USED_LOCK(lockName), 0) <> CONNECTION_ID() THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RV_HOST_PROBE_LOCK_REQUIRED';
  END IF;
  SELECT entryHash INTO priorHash FROM `rv_host_probe_c2f7151c_rows` ORDER BY id DESC LIMIT 1;
  SET NEW.previousHash = COALESCE(priorHash, REPEAT('0', 64));
  SET NEW.entryHash = SHA2(CONCAT('RV-HOST-PROBE|', NEW.previousHash, '|', HEX(NEW.payload)), 256);
END$$

CREATE TRIGGER `rv_host_probe_c2f7151c_update`
BEFORE UPDATE ON `rv_host_probe_c2f7151c_rows`
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RV_HOST_PROBE_APPEND_ONLY'$$

CREATE TRIGGER `rv_host_probe_c2f7151c_delete`
BEFORE DELETE ON `rv_host_probe_c2f7151c_rows`
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RV_HOST_PROBE_APPEND_ONLY'$$

CREATE PROCEDURE `rv_host_probe_c2f7151c_append`(IN entryPayload TEXT CHARACTER SET utf8mb4)
SQL SECURITY DEFINER
MODIFIES SQL DATA
BEGIN
  INSERT INTO `rv_host_probe_c2f7151c_rows` (payload) VALUES (entryPayload);
END$$
DELIMITER ;

CREATE ALGORITHM = TEMPTABLE SQL SECURITY DEFINER VIEW `rv_host_probe_c2f7151c_view` AS
SELECT id, payload, previousHash, entryHash FROM `rv_host_probe_c2f7151c_rows`;

SET @rvProbePassed = @rvProbePassed
  AND (SELECT COUNT(*) = 3 FROM information_schema.TRIGGERS
    WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'rv_host_probe_c2f7151c_rows'
      AND DEFINER = CURRENT_USER())
  AND (SELECT COUNT(*) = 1 FROM information_schema.ROUTINES
    WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'rv_host_probe_c2f7151c_append'
      AND DEFINER = CURRENT_USER() AND SECURITY_TYPE = 'DEFINER')
  AND (SELECT COUNT(*) = 1 FROM information_schema.VIEWS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rv_host_probe_c2f7151c_view'
      AND DEFINER = CURRENT_USER() AND SECURITY_TYPE = 'DEFINER' AND IS_UPDATABLE = 'NO');
SELECT IF(@rvProbePassed, 'DB_OBJECTS=OK', 'DB_OBJECTS=FAIL') AS hasil;

SET @rvProbeHasLock = GET_LOCK(@rvProbeLockName, 5);
SET @rvProbePassed = @rvProbePassed AND COALESCE(@rvProbeHasLock, 0) = 1;
START TRANSACTION;
CALL `rv_host_probe_c2f7151c_append`('rollback-test');
SET @rvProbePassed = @rvProbePassed
  AND (SELECT COUNT(*) = 1 FROM `rv_host_probe_c2f7151c_view`);
ROLLBACK;
SET @rvProbePassed = @rvProbePassed
  AND (SELECT COUNT(*) = 0 FROM `rv_host_probe_c2f7151c_view`);
SELECT IF(@rvProbePassed, 'DB_ROLLBACK=OK', 'DB_ROLLBACK=FAIL') AS hasil;

START TRANSACTION;
CALL `rv_host_probe_c2f7151c_append`('RylVa | uji pertama');
CALL `rv_host_probe_c2f7151c_append`('RylVa | bunga 🌱 dan teks é');
COMMIT;
SET @rvProbePassed = @rvProbePassed
  AND (SELECT COUNT(*) = 2 FROM `rv_host_probe_c2f7151c_view`)
  AND (SELECT CAST(previousHash AS BINARY) = CAST(REPEAT('0', 64) AS BINARY)
    FROM `rv_host_probe_c2f7151c_view` ORDER BY id LIMIT 1)
  AND (SELECT COUNT(*) = 2 FROM `rv_host_probe_c2f7151c_view`
    WHERE CAST(entryHash AS BINARY)
      = CAST(SHA2(CONCAT('RV-HOST-PROBE|', previousHash, '|', HEX(payload)), 256) AS BINARY))
  AND (SELECT COUNT(*) = 1
    FROM `rv_host_probe_c2f7151c_rows` AS earlier
    JOIN `rv_host_probe_c2f7151c_rows` AS later
      ON CAST(later.previousHash AS BINARY) = CAST(earlier.entryHash AS BINARY));
SELECT IF(@rvProbePassed, 'DB_CHAIN_COMMIT=OK', 'DB_CHAIN_COMMIT=FAIL') AS hasil;

SET @rvProbeReleased = RELEASE_LOCK(@rvProbeLockName);
SET @rvProbePassed = @rvProbePassed AND COALESCE(@rvProbeReleased, 0) = 1;
DROP VIEW `rv_host_probe_c2f7151c_view`;
DROP PROCEDURE `rv_host_probe_c2f7151c_append`;
-- DROP TABLE juga menghapus ketiga trigger milik tabel percobaan.
DROP TABLE `rv_host_probe_c2f7151c_rows`;

SET @rvProbeClean =
  (SELECT COUNT(*) = 0 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME IN ('rv_host_probe_c2f7151c_rows', 'rv_host_probe_c2f7151c_view'))
  AND (SELECT COUNT(*) = 0 FROM information_schema.ROUTINES
    WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'rv_host_probe_c2f7151c_append')
  AND (SELECT COUNT(*) = 0 FROM information_schema.TRIGGERS
    WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'rv_host_probe_c2f7151c_rows');
SELECT IF(@rvProbeClean, 'DB_CLEANUP=OK', 'DB_CLEANUP=FAIL') AS hasil;
SELECT IF(@rvProbePassed AND @rvProbeClean, 'DB_PROBE=OK', 'DB_PROBE=FAIL') AS hasil;

SET @rvProbePassed = NULL, @rvProbeLockName = NULL, @rvProbeHasLock = NULL,
  @rvProbeReleased = NULL, @rvProbeClean = NULL;
