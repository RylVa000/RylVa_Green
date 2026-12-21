CREATE TABLE IF NOT EXISTS profil_bahan_produksi (
  bahan_produksi_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  kelompok_ui VARCHAR(20) NOT NULL,
  lacak_batch TINYINT(1) NOT NULL DEFAULT 0,
  kemasan_json JSON NOT NULL,
  petunjuk_penyimpanan VARCHAR(2000) NOT NULL DEFAULT '',
  catatan_bahan VARCHAR(2000) NOT NULL DEFAULT '',
  CONSTRAINT fk_profil_bahan_master FOREIGN KEY (bahan_produksi_id) REFERENCES bahan_produksi(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS batch_bahan_produksi (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  bahan_produksi_id BIGINT UNSIGNED NOT NULL,
  lokasi_stok_id BIGINT UNSIGNED NOT NULL,
  nomor_batch VARCHAR(64) NOT NULL,
  tanggal_terima DATE NOT NULL,
  tanggal_kedaluwarsa DATE NOT NULL,
  saldo DECIMAL(12,2) NOT NULL DEFAULT 0,
  dialokasikan DECIMAL(12,2) NOT NULL DEFAULT 0,
  UNIQUE KEY uk_batch_bahan_lokasi (bahan_produksi_id, lokasi_stok_id, nomor_batch),
  KEY idx_batch_bahan_expiry (tanggal_kedaluwarsa, bahan_produksi_id),
  CONSTRAINT fk_batch_bahan_master FOREIGN KEY (bahan_produksi_id) REFERENCES bahan_produksi(id) ON DELETE RESTRICT,
  CONSTRAINT fk_batch_bahan_lokasi FOREIGN KEY (lokasi_stok_id) REFERENCES lokasi_stok(id) ON DELETE RESTRICT,
  CONSTRAINT chk_batch_bahan_saldo CHECK (saldo >= 0 AND dialokasikan >= 0 AND dialokasikan <= saldo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alokasi_bahan_produksi (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  bahan_produksi_id BIGINT UNSIGNED NOT NULL,
  lokasi_stok_id BIGINT UNSIGNED NOT NULL,
  batch_bahan_id BIGINT UNSIGNED DEFAULT NULL,
  produksi_buket_pesanan_id BIGINT UNSIGNED NOT NULL,
  kebutuhan_bahan_id BIGINT UNSIGNED DEFAULT NULL,
  jumlah DECIMAL(12,2) NOT NULL,
  terpakai DECIMAL(12,2) NOT NULL DEFAULT 0,
  dilepas DECIMAL(12,2) NOT NULL DEFAULT 0,
  pengaju_akun_id BIGINT UNSIGNED NOT NULL,
  dibuat_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_alokasi_bahan_job (produksi_buket_pesanan_id, bahan_produksi_id),
  CONSTRAINT fk_alokasi_bahan_master FOREIGN KEY (bahan_produksi_id) REFERENCES bahan_produksi(id) ON DELETE RESTRICT,
  CONSTRAINT fk_alokasi_bahan_lokasi FOREIGN KEY (lokasi_stok_id) REFERENCES lokasi_stok(id) ON DELETE RESTRICT,
  CONSTRAINT fk_alokasi_bahan_batch FOREIGN KEY (batch_bahan_id) REFERENCES batch_bahan_produksi(id) ON DELETE RESTRICT,
  CONSTRAINT fk_alokasi_bahan_job FOREIGN KEY (produksi_buket_pesanan_id) REFERENCES produksi_buket_pesanan(id) ON DELETE RESTRICT,
  CONSTRAINT fk_alokasi_bahan_kebutuhan FOREIGN KEY (kebutuhan_bahan_id) REFERENCES kebutuhan_bahan_buket_pesanan(id) ON DELETE RESTRICT,
  CONSTRAINT fk_alokasi_bahan_aktor FOREIGN KEY (pengaju_akun_id) REFERENCES akun_pengguna(id) ON DELETE RESTRICT,
  CONSTRAINT chk_alokasi_bahan_jumlah CHECK (jumlah > 0 AND terpakai >= 0 AND dilepas >= 0 AND terpakai + dilepas <= jumlah)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS detail_mutasi_bahan (
  riwayat_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  jenis_ui VARCHAR(20) NOT NULL,
  batch_bahan_id BIGINT UNSIGNED DEFAULT NULL,
  alokasi_bahan_id BIGINT UNSIGNED DEFAULT NULL,
  referensi_dokumen VARCHAR(100) NOT NULL,
  fingerprint CHAR(64) NOT NULL,
  CONSTRAINT fk_detail_mutasi_bahan_ledger FOREIGN KEY (riwayat_id) REFERENCES riwayat_perubahan_stok_bahan(id) ON DELETE RESTRICT,
  CONSTRAINT fk_detail_mutasi_bahan_batch FOREIGN KEY (batch_bahan_id) REFERENCES batch_bahan_produksi(id) ON DELETE RESTRICT,
  CONSTRAINT fk_detail_mutasi_bahan_alokasi FOREIGN KEY (alokasi_bahan_id) REFERENCES alokasi_bahan_produksi(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
