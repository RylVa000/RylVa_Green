-- Hanya baca. Tempel seluruh isi pada tab SQL phpMyAdmin, bukan Import.
-- PRESENT berarti objek metadata ditemukan, bukan bukti migrasi/izin produksi sudah benar.
-- Revisi 2: seluruh target memakai schema eksplisit, tanpa bergantung pada USE/default database.

SELECT DATABASE() AS activeDatabase, 'berryl_rylva_green' AS targetDatabase,
  VERSION() AS databaseVersion, CURRENT_USER() AS databaseAccount;

SELECT CONCAT(migration, '=', CASE
    WHEN objectsPresent = 0 THEN 'MISSING'
    WHEN objectsPresent = expectedObjects THEN 'PRESENT'
    ELSE 'PARTIAL'
  END) AS hasil, objectsPresent, expectedObjects
FROM
(
  SELECT 'M0002' AS migration, 4 AS expectedObjects,
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = 'berryl_rylva_green'
        AND ((TABLE_NAME = 'akun_pengguna' AND COLUMN_NAME IN
          ('counter_mfa_terakhir', 'versi_profil', 'waktu_gagal_login_pertama'))
          OR (TABLE_NAME = 'sesi_login' AND COLUMN_NAME = 'muatan_sesi'))) AS objectsPresent
  UNION ALL
  SELECT 'M0003', 1,
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = 'berryl_rylva_green' AND TABLE_NAME = 'akun_pengguna'
        AND COLUMN_NAME = 'waktu_permintaan_penghapusan')
  UNION ALL
  SELECT 'M0004', 9,
    (SELECT COUNT(DISTINCT TABLE_NAME, INDEX_NAME) FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = 'berryl_rylva_green'
        AND ((TABLE_NAME = 'varian_produk' AND INDEX_NAME = 'uk_varian_produk_pasangan')
          OR (TABLE_NAME = 'stok_varian_produk' AND INDEX_NAME = 'uk_stok_lokasi_varian_null')
          OR (TABLE_NAME = 'batch_persediaan' AND INDEX_NAME = 'uk_batch_lokasi_varian_null')))
    + (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = 'berryl_rylva_green' AND TABLE_NAME IN ('stok_varian_produk', 'batch_persediaan')
        AND COLUMN_NAME = 'varian_kunci')
    + (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = 'berryl_rylva_green'
        AND ((TABLE_NAME = 'stok_varian_produk'
          AND CONSTRAINT_NAME IN ('chk_stok_lokasi_nonnegatif', 'fk_stok_pasangan_varian'))
          OR (TABLE_NAME = 'batch_persediaan'
            AND CONSTRAINT_NAME IN ('chk_batch_sisa_nonnegatif', 'fk_batch_pasangan_varian'))))
  UNION ALL
  SELECT 'M0005', 5,
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = 'berryl_rylva_green' AND TABLE_NAME = 'log_audit' AND COLUMN_NAME = 'versi_hash')
    + (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA = 'berryl_rylva_green' AND TABLE_NAME = 'log_audit'
        AND CONSTRAINT_NAME = 'chk_log_audit_versi_hash')
    + (SELECT COUNT(*) FROM information_schema.ROUTINES
      WHERE ROUTINE_SCHEMA = 'berryl_rylva_green' AND ROUTINE_NAME = 'audit_append' AND ROUTINE_TYPE = 'PROCEDURE')
    + (SELECT COUNT(*) FROM information_schema.VIEWS
      WHERE TABLE_SCHEMA = 'berryl_rylva_green' AND TABLE_NAME = 'vw_log_audit')
    + (SELECT COUNT(*) FROM information_schema.TRIGGERS
      WHERE TRIGGER_SCHEMA = 'berryl_rylva_green' AND EVENT_OBJECT_TABLE = 'log_audit'
        AND TRIGGER_NAME = 'trg_log_audit_sebelum_insert'
        AND LOCATE('RV-AUDIT-V2|', ACTION_STATEMENT) > 0)
) AS migrationInventory
ORDER BY migration;

SELECT 'stok_duplikat' AS pemeriksaan, COUNT(*) AS jumlahMasalah
FROM
(
  SELECT produk_id, varian_produk_id, lokasi_stok_id
  FROM `berryl_rylva_green`.`stok_varian_produk`
  GROUP BY produk_id, varian_produk_id, lokasi_stok_id
  HAVING COUNT(*) > 1
) AS duplicates
UNION ALL
SELECT 'batch_duplikat', COUNT(*)
FROM
(
  SELECT produk_id, varian_produk_id, lokasi_stok_id, nomor_kode_batch
  FROM `berryl_rylva_green`.`batch_persediaan`
  GROUP BY produk_id, varian_produk_id, lokasi_stok_id, nomor_kode_batch
  HAVING COUNT(*) > 1
) AS duplicates
UNION ALL
SELECT 'stok_negatif', COUNT(*) FROM `berryl_rylva_green`.`stok_varian_produk`
WHERE jumlah_stok_saldo < 0 OR jumlah_stok_direservasi < 0
UNION ALL
SELECT 'batch_negatif', COUNT(*) FROM `berryl_rylva_green`.`batch_persediaan` WHERE jumlah_tersisa_batch < 0
UNION ALL
SELECT 'pasangan_varian_stok', COUNT(*)
FROM `berryl_rylva_green`.`stok_varian_produk` AS balance
LEFT JOIN `berryl_rylva_green`.`varian_produk` AS variant
  ON variant.id = balance.varian_produk_id AND variant.produk_id = balance.produk_id
WHERE balance.varian_produk_id IS NOT NULL AND variant.id IS NULL
UNION ALL
SELECT 'pasangan_varian_batch', COUNT(*)
FROM `berryl_rylva_green`.`batch_persediaan` AS batch
LEFT JOIN `berryl_rylva_green`.`varian_produk` AS variant
  ON variant.id = batch.varian_produk_id AND variant.produk_id = batch.produk_id
WHERE batch.varian_produk_id IS NOT NULL AND variant.id IS NULL;

SELECT COUNT(*) AS auditEntries, MIN(id) AS firstAuditId, MAX(id) AS lastAuditId,
  (SELECT hash_entri FROM `berryl_rylva_green`.`log_audit` ORDER BY id DESC LIMIT 1) AS lastAuditHash
FROM `berryl_rylva_green`.`log_audit`;

SELECT 'TRIGGER' AS objectType, TRIGGER_NAME AS objectName, DEFINER AS definerAccount,
  '-' AS securityType
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = 'berryl_rylva_green' AND EVENT_OBJECT_TABLE = 'log_audit'
UNION ALL
SELECT 'PROCEDURE', ROUTINE_NAME, DEFINER, SECURITY_TYPE
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = 'berryl_rylva_green' AND ROUTINE_NAME = 'audit_append'
UNION ALL
SELECT 'VIEW', TABLE_NAME, DEFINER, SECURITY_TYPE
FROM information_schema.VIEWS
WHERE TABLE_SCHEMA = 'berryl_rylva_green' AND TABLE_NAME = 'vw_log_audit';
