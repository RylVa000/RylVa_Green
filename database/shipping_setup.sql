CREATE TABLE IF NOT EXISTS cache_ongkir (
  id INT AUTO_INCREMENT PRIMARY KEY COMMENT 'Identitas unik baris cache ongkir',
  kode_pos_asal VARCHAR(10) NOT NULL COMMENT 'Kode pos lokasi asal paket',
  kode_pos_tujuan VARCHAR(10) NOT NULL COMMENT 'Kode pos lokasi tujuan paket',
  id_area_asal BIGINT UNSIGNED NULL COMMENT 'ID area asal RajaOngkir, NULL untuk cache sebelum resolver area',
  id_area_tujuan BIGINT UNSIGNED NULL COMMENT 'ID area tujuan RajaOngkir, NULL untuk cache sebelum resolver area',
  berat_kg INT NOT NULL COMMENT 'Berat gabungan paket dalam kilogram setelah dibulatkan ke atas',
  kode_kurir VARCHAR(20) NOT NULL COMMENT 'Kode ekspedisi pada API RajaOngkir',
  respons_json LONGTEXT NOT NULL COMMENT 'Respons JSON penyedia yang berisi pilihan tarif dan layanan',
  kedaluwarsa_pada DATETIME NOT NULL COMMENT 'Batas masa berlaku cache dalam waktu UTC',
  dibuat_pada TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT 'Waktu baris cache dibuat',
  INDEX idx_cache_ongkir_rute (kode_pos_asal, kode_pos_tujuan, berat_kg, kode_kurir, kedaluwarsa_pada),
  UNIQUE KEY uq_cache_ongkir_area (id_area_asal, id_area_tujuan, berat_kg, kode_kurir)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Cache tarif pengiriman per rute, berat dan kurir';

CREATE TABLE IF NOT EXISTS cache_area_ongkir (
  kode_pos CHAR(5) NOT NULL PRIMARY KEY COMMENT 'Kode pos yang dicari di RajaOngkir',
  daftar_area_json LONGTEXT NOT NULL COMMENT 'Daftar ID dan nama wilayah hasil pencarian kode pos',
  kedaluwarsa_pada DATETIME NOT NULL COMMENT 'Waktu UTC saat daftar area harus dimuat ulang'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Cache pilihan wilayah RajaOngkir per kode pos';

-- Aktifkan bagian berikut sekali untuk Lacak Resi. Lewati untuk Cek Ongkir saja.
-- Skema RylVa menyimpan nomor resi per pengiriman, termasuk pengiriman ulang.
-- ALTER TABLE pengiriman
--   ADD COLUMN status_pelacakan_terakhir VARCHAR(30) NOT NULL DEFAULT 'PENDING'
--     COMMENT 'Status paket terakhir yang dilaporkan penyedia pelacakan',
--   ADD COLUMN riwayat_pelacakan_json LONGTEXT NULL
--     COMMENT 'Riwayat perjalanan paket terakhir yang diterima dari penyedia',
--   ADD COLUMN terakhir_dilacak_pada DATETIME NULL
--     COMMENT 'Waktu UTC pemeriksaan resi terakhir yang berhasil';
