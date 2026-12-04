-- Apply once with a migration account while application writers and cron are stopped.
-- Verify and preserve the existing external anchor BEFORE this nontransactional DDL.
-- Existing rows keep version 1 and their original hashes; every new row is version 2.
-- Complete the separate audit privilege plan before reopening the application.
ALTER TABLE log_audit
  ADD COLUMN versi_hash TINYINT UNSIGNED NOT NULL DEFAULT 1,
  ADD CONSTRAINT chk_log_audit_versi_hash CHECK (versi_hash IN (1, 2));

DROP TRIGGER trg_log_audit_sebelum_insert;

DELIMITER $$
CREATE TRIGGER trg_log_audit_sebelum_insert BEFORE INSERT ON log_audit FOR EACH ROW
BEGIN
  DECLARE previousHash CHAR(64) DEFAULT NULL;
  DECLARE chainLock VARCHAR(64);
  SET chainLock = CONCAT('rylva-audit-', LEFT(SHA2(DATABASE(), 256), 40));
  IF COALESCE(IS_USED_LOCK(chainLock), 0) <> CONNECTION_ID() THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'AUDIT_CHAIN_LOCK_REQUIRED';
  END IF;
  SELECT hash_entri INTO previousHash FROM log_audit ORDER BY id DESC LIMIT 1;
  SET NEW.versi_hash = 2;
  SET NEW.hash_sebelumnya = COALESCE(previousHash, REPEAT('0', 64));
  -- N is SQL NULL, S followed by uppercase UTF-8 hex is a string, including empty.
  -- Hex contains no separator, so delimiters inside values cannot collide.
  SET NEW.hash_entri = SHA2(CONCAT(
    'RV-AUDIT-V2|',
    'S', HEX(NEW.hash_sebelumnya), '|',
    COALESCE(CONCAT('S', HEX(DATE_FORMAT(NEW.waktu_kejadian, '%Y-%m-%d %H:%i:%s'))), 'N'), '|',
    COALESCE(CONCAT('S', HEX(NEW.jenis_pelaku)), 'N'), '|',
    COALESCE(CONCAT('S', HEX(CAST(NEW.pelaku_akun_id AS CHAR CHARACTER SET utf8mb4))), 'N'), '|',
    COALESCE(CONCAT('S', HEX(NEW.peran_pelaku)), 'N'), '|',
    COALESCE(CONCAT('S', HEX(NEW.kode_tindakan)), 'N'), '|',
    COALESCE(CONCAT('S', HEX(NEW.jenis_objek)), 'N'), '|',
    COALESCE(CONCAT('S', HEX(NEW.id_objek)), 'N'), '|',
    COALESCE(CONCAT('S', HEX(CAST(NEW.nilai_sebelum_json AS CHAR CHARACTER SET utf8mb4))), 'N'), '|',
    COALESCE(CONCAT('S', HEX(CAST(NEW.nilai_sesudah_json AS CHAR CHARACTER SET utf8mb4))), 'N'), '|',
    COALESCE(CONCAT('S', HEX(NEW.alasan_tindakan)), 'N'), '|',
    COALESCE(CONCAT('S', HEX(NEW.hasil_tindakan)), 'N'), '|',
    COALESCE(CONCAT('S', HEX(NEW.alamat_ip_pelaku)), 'N'), '|',
    COALESCE(CONCAT('S', HEX(NEW.id_permintaan)), 'N')
  ), 256);
END$$

CREATE PROCEDURE audit_append(
  IN actorType VARCHAR(32),
  IN actorId BIGINT UNSIGNED,
  IN actorRole VARCHAR(32),
  IN actionCode VARCHAR(100),
  IN objectType VARCHAR(64),
  IN objectId VARCHAR(64),
  IN beforeJson LONGTEXT CHARACTER SET utf8mb4,
  IN afterJson LONGTEXT CHARACTER SET utf8mb4,
  IN actionReason VARCHAR(500) CHARACTER SET utf8mb4,
  IN actionResult VARCHAR(16),
  IN actorIp VARCHAR(45),
  IN requestId VARCHAR(64)
)
SQL SECURITY DEFINER
MODIFIES SQL DATA
BEGIN
  -- No transaction control: the insert participates in the caller's transaction.
  INSERT INTO log_audit (
    waktu_kejadian, jenis_pelaku, pelaku_akun_id, peran_pelaku, kode_tindakan,
    jenis_objek, id_objek, nilai_sebelum_json, nilai_sesudah_json, alasan_tindakan,
    hasil_tindakan, alamat_ip_pelaku, id_permintaan, hash_sebelumnya, hash_entri
  ) VALUES (
    UTC_TIMESTAMP(), actorType, actorId, actorRole, actionCode,
    objectType, objectId, beforeJson, afterJson, actionReason,
    actionResult, actorIp, requestId, REPEAT('0', 64), REPEAT('0', 64)
  );
END$$
DELIMITER ;

-- TEMPTABLE makes the view non-updatable; runtime receives SELECT only.
CREATE ALGORITHM = TEMPTABLE SQL SECURITY DEFINER VIEW vw_log_audit AS
SELECT id, waktu_kejadian, jenis_pelaku, pelaku_akun_id, peran_pelaku, kode_tindakan,
  jenis_objek, id_objek, nilai_sebelum_json, nilai_sesudah_json, alasan_tindakan,
  hasil_tindakan, alamat_ip_pelaku, id_permintaan, hash_sebelumnya, hash_entri, versi_hash
FROM log_audit;
