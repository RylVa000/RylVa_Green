CREATE TABLE IF NOT EXISTS profil_resep_buket (
  resep_buket_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  versi INT UNSIGNED NOT NULL DEFAULT 1,
  konfigurasi_json JSON NOT NULL,
  FOREIGN KEY (resep_buket_id) REFERENCES resep_buket(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bahan_konfigurasi_buket (
  resep_buket_id BIGINT UNSIGNED NOT NULL,
  bahan_produksi_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (resep_buket_id, bahan_produksi_id),
  FOREIGN KEY (resep_buket_id) REFERENCES resep_buket(id) ON DELETE CASCADE,
  FOREIGN KEY (bahan_produksi_id) REFERENCES bahan_produksi(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rakitan_buket_keranjang (
  item_keranjang_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  resep_buket_id BIGINT UNSIGNED NOT NULL,
  konfigurasi_json JSON NOT NULL,
  harga_disetujui BIGINT UNSIGNED NOT NULL,
  versi_disetujui INT UNSIGNED NOT NULL,
  FOREIGN KEY (item_keranjang_id) REFERENCES item_keranjang_belanja(id) ON DELETE CASCADE,
  FOREIGN KEY (resep_buket_id) REFERENCES resep_buket(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tindakan_produksi_buket (
  kunci CHAR(36) NOT NULL PRIMARY KEY,
  produksi_buket_id BIGINT UNSIGNED NOT NULL,
  sidik CHAR(64) NOT NULL,
  FOREIGN KEY (produksi_buket_id) REFERENCES produksi_buket_pesanan(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS aksi_rakitan_buket (
  kunci CHAR(36) NOT NULL PRIMARY KEY,
  akun_pengguna_id BIGINT UNSIGNED NOT NULL,
  sidik CHAR(64) NOT NULL,
  dibuat_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (akun_pengguna_id) REFERENCES akun_pengguna(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
