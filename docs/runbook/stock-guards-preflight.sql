-- Read only. Run on the selected database before migration 0004.
-- Every result must be empty. Reconcile discrepancies through an approved stock review.
SELECT produk_id, varian_produk_id, lokasi_stok_id, COUNT(*) AS jumlah
FROM stok_varian_produk
GROUP BY produk_id, varian_produk_id, lokasi_stok_id
HAVING COUNT(*) > 1;

SELECT produk_id, varian_produk_id, lokasi_stok_id, nomor_kode_batch, COUNT(*) AS jumlah
FROM batch_persediaan
GROUP BY produk_id, varian_produk_id, lokasi_stok_id, nomor_kode_batch
HAVING COUNT(*) > 1;

SELECT id FROM stok_varian_produk WHERE jumlah_stok_saldo < 0 OR jumlah_stok_direservasi < 0;
SELECT id FROM batch_persediaan WHERE jumlah_tersisa_batch < 0;

SELECT s.id FROM stok_varian_produk s
LEFT JOIN varian_produk v ON v.id = s.varian_produk_id AND v.produk_id = s.produk_id
WHERE s.varian_produk_id IS NOT NULL AND v.id IS NULL;

SELECT b.id FROM batch_persediaan b
LEFT JOIN varian_produk v ON v.id = b.varian_produk_id AND v.produk_id = b.produk_id
WHERE b.varian_produk_id IS NOT NULL AND v.id IS NULL;
