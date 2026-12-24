CREATE TABLE IF NOT EXISTS catatan_pelanggan (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  akun_pelanggan_id BIGINT UNSIGNED NOT NULL,
  penulis_akun_id BIGINT UNSIGNED NOT NULL,
  isi_catatan VARCHAR(1000) NOT NULL,
  perlu_tindak_lanjut TINYINT(1) NOT NULL DEFAULT 0,
  sudah_ditindaklanjuti TINYINT(1) NOT NULL DEFAULT 0,
  hasil_tindak_lanjut VARCHAR(500) NULL,
  diselesaikan_oleh_akun_id BIGINT UNSIGNED NULL,
  waktu_diselesaikan DATETIME NULL,
  status_dianonimkan TINYINT(1) NOT NULL DEFAULT 0,
  dibuat_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_catatan_pelanggan_akun (akun_pelanggan_id, dibuat_pada, id),
  KEY idx_catatan_pelanggan_tindak_lanjut (akun_pelanggan_id, perlu_tindak_lanjut, sudah_ditindaklanjuti),
  CONSTRAINT fk_catatan_pelanggan_akun FOREIGN KEY (akun_pelanggan_id)
    REFERENCES akun_pengguna (id) ON DELETE RESTRICT,
  CONSTRAINT fk_catatan_pelanggan_penulis FOREIGN KEY (penulis_akun_id)
    REFERENCES akun_pengguna (id) ON DELETE RESTRICT,
  CONSTRAINT fk_catatan_pelanggan_penyelesai FOREIGN KEY (diselesaikan_oleh_akun_id)
    REFERENCES akun_pengguna (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
