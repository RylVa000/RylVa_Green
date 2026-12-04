-- Apply once after 0003 with a migration account, after the read-only preflight.
-- Existing negative balances, duplicate NULL variants or invalid pairs must be reconciled first.
-- No row is deleted or merged by this migration. Keep the initial schema dump unchanged.
ALTER TABLE varian_produk
  ADD UNIQUE KEY uk_varian_produk_pasangan (id, produk_id);

ALTER TABLE stok_varian_produk
  ADD COLUMN varian_kunci BIGINT UNSIGNED GENERATED ALWAYS AS (COALESCE(varian_produk_id, 0)) VIRTUAL,
  ADD UNIQUE KEY uk_stok_lokasi_varian_null (produk_id, varian_kunci, lokasi_stok_id),
  ADD CONSTRAINT chk_stok_lokasi_nonnegatif CHECK (jumlah_stok_saldo >= 0 AND jumlah_stok_direservasi >= 0),
  ADD CONSTRAINT fk_stok_pasangan_varian FOREIGN KEY (varian_produk_id, produk_id)
    REFERENCES varian_produk (id, produk_id);

ALTER TABLE batch_persediaan
  ADD COLUMN varian_kunci BIGINT UNSIGNED GENERATED ALWAYS AS (COALESCE(varian_produk_id, 0)) VIRTUAL,
  ADD UNIQUE KEY uk_batch_lokasi_varian_null (produk_id, varian_kunci, lokasi_stok_id, nomor_kode_batch),
  ADD CONSTRAINT chk_batch_sisa_nonnegatif CHECK (jumlah_tersisa_batch >= 0),
  ADD CONSTRAINT fk_batch_pasangan_varian FOREIGN KEY (varian_produk_id, produk_id)
    REFERENCES varian_produk (id, produk_id);
