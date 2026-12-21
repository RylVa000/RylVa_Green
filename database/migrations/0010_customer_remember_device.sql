CREATE TABLE IF NOT EXISTS perangkat_pelanggan_diingat (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  sesi_login_id BIGINT UNSIGNED NOT NULL,
  hash_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  waktu_kedaluwarsa DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_perangkat_diingat_sesi (sesi_login_id),
  UNIQUE KEY uq_perangkat_diingat_token (hash_token),
  CONSTRAINT fk_perangkat_diingat_sesi FOREIGN KEY (sesi_login_id)
    REFERENCES sesi_login (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
