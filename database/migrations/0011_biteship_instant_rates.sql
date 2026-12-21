CREATE TABLE IF NOT EXISTS cache_tarif_biteship (
  kunci CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tarif_json JSON NOT NULL,
  kedaluwarsa_pada DATETIME NOT NULL,
  PRIMARY KEY (kunci),
  KEY idx_tarif_biteship_kedaluwarsa (kedaluwarsa_pada)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
