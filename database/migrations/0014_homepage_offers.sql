CREATE TABLE IF NOT EXISTS promo_kartu_beranda (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  label_badge VARCHAR(40) NOT NULL,
  judul_promo VARCHAR(80) NOT NULL,
  deskripsi_singkat VARCHAR(180) NOT NULL,
  teks_tombol VARCHAR(32) NOT NULL DEFAULT 'Lihat Promo',
  tema_warna ENUM('sage', 'terracotta', 'forest', 'blush', 'gold', 'botanical_blue') NOT NULL DEFAULT 'sage',
  jenis_tujuan ENUM('PRODUK', 'BUKET_KUSTOM', 'KATEGORI', 'PROMO_SPESIAL', 'KOLEKSI_BARU') NOT NULL DEFAULT 'PRODUK',
  produk_id BIGINT UNSIGNED NULL,
  slug_kategori VARCHAR(180) NULL,
  sumber_gambar ENUM('OTOMATIS_PRODUK', 'BAWAAN', 'UNGGAHAN') NOT NULL DEFAULT 'BAWAAN',
  kunci_gambar_bawaan VARCHAR(120) NULL,
  kunci_gambar_kustom VARCHAR(255) NULL,
  teks_alternatif_gambar VARCHAR(150) NOT NULL DEFAULT '',
  mulai_tayang DATETIME NULL,
  akhir_tayang DATETIME NULL,
  urutan_tampil SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  status_aktif ENUM('AKTIF', 'NONAKTIF') NOT NULL DEFAULT 'AKTIF',
  dibuat_oleh_akun_id BIGINT UNSIGNED NULL,
  diperbarui_oleh_akun_id BIGINT UNSIGNED NULL,
  dibuat_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  diperbarui_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_promo_beranda_tampil (status_aktif, urutan_tampil, id),
  KEY idx_promo_beranda_jadwal (status_aktif, mulai_tayang, akhir_tayang),
  KEY idx_promo_beranda_produk (produk_id),
  KEY idx_promo_beranda_gambar (kunci_gambar_kustom),
  CONSTRAINT fk_promo_beranda_produk FOREIGN KEY (produk_id)
    REFERENCES produk (id) ON DELETE SET NULL,
  CONSTRAINT fk_promo_beranda_pembuat FOREIGN KEY (dibuat_oleh_akun_id)
    REFERENCES akun_pengguna (id) ON DELETE SET NULL,
  CONSTRAINT fk_promo_beranda_pengubah FOREIGN KEY (diperbarui_oleh_akun_id)
    REFERENCES akun_pengguna (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
