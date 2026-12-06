-- Jalankan sekali pada database yang sudah memiliki cache_ongkir versi kode pos.
-- Baris lama tetap tersedia untuk rollback dan tidak dipakai ulang sebagai tarif per area.

CREATE TABLE IF NOT EXISTS cache_area_ongkir (
  kode_pos CHAR(5) NOT NULL PRIMARY KEY COMMENT 'Kode pos yang dicari di RajaOngkir',
  daftar_area_json LONGTEXT NOT NULL COMMENT 'Daftar ID dan nama wilayah hasil pencarian kode pos',
  kedaluwarsa_pada DATETIME NOT NULL COMMENT 'Waktu UTC saat daftar area harus dimuat ulang'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Cache pilihan wilayah RajaOngkir per kode pos';

ALTER TABLE cache_ongkir
  ADD COLUMN id_area_asal BIGINT UNSIGNED NULL COMMENT 'ID area asal RajaOngkir, NULL untuk cache sebelum resolver area',
  ADD COLUMN id_area_tujuan BIGINT UNSIGNED NULL COMMENT 'ID area tujuan RajaOngkir, NULL untuk cache sebelum resolver area',
  ADD UNIQUE KEY uq_cache_ongkir_area (id_area_asal, id_area_tujuan, berat_kg, kode_kurir);
