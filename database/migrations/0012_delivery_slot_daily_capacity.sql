CREATE TABLE IF NOT EXISTS kapasitas_slot_tanggal (
  tanggal_pengiriman DATE NOT NULL,
  slot_pengiriman_id BIGINT UNSIGNED NOT NULL,
  kapasitas_pesanan INT UNSIGNED NOT NULL,
  PRIMARY KEY (tanggal_pengiriman, slot_pengiriman_id),
  CONSTRAINT fk_kapasitas_tanggal_slot FOREIGN KEY (slot_pengiriman_id)
    REFERENCES slot_pengiriman (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
