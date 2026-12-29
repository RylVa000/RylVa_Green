ALTER TABLE promo_kartu_beranda
  MODIFY COLUMN tema_warna ENUM('sage', 'terracotta', 'forest', 'blush', 'gold', 'botanical_blue', 'custom') NOT NULL DEFAULT 'sage',
  ADD COLUMN warna_latar_hex CHAR(7) NULL AFTER tema_warna,
  ADD COLUMN warna_aksen_hex CHAR(7) NULL AFTER warna_latar_hex,
  ADD COLUMN warna_teks_hex CHAR(7) NULL AFTER warna_aksen_hex;
