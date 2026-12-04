# Cakupan backend stok M2: layanan buku besar stok

Pembaruan 26 November 2026. Layanan dari sesi sebelumnya telah diperiksa dan
diperbaiki; pengujian lokal MySQL dan MariaDB lulus. Hasil dan batas terhadap
spesifikasi dirangkum pada [review akun/audit/stok](account-lifecycle-and-stock-review-2026-11-26.md).
Ini fondasi M2, belum integrasi katalog/checkout/stok produksi.

Pembaruan bukti hosting 28 November: migrasi 0004 sudah diterapkan dan enam
pemeriksaan integritas pascamigrasi bernilai 0 menurut hasil pemilik. Catatan
belum diterapkan pada snapshot 26 November di bawah sudah digantikan bukti ini.
Controller, CRUD dan integrasi katalog/stok tetap belum selesai.

Delta pengaturan M1 28 November: batas penyesuaian sekarang dibaca dari P-23,
dengan baseline 20 bila belum tersimpan. Uji perubahan menjadi 1 membuktikan
mutasi 2 ditolak dan 1 diterima. Regresi stok 57 serta konkurensi 9 kembali
lulus pada masing-masing MySQL/MariaDB. Alur persetujuan di atas batas masih
belum tersedia; ID penyetuju sembarang tetap ditolak. [Cakupan parameter](system-parameters-m1-2026-11-28.md).

## Yang dibangun

`src/Domain/Stock/Services/StockLedgerService.php` menjadi satu-satunya jalur perubahan stok
barang dagangan (backlog M2 nomor 8). Satu mutasi menulis dalam satu transaksi:

- saldo lokasi `stok_varian_produk`,
- counter ringkasan `varian_produk.jumlah_stok_varian` dan `produk.jumlah_stok_jual`,
- satu baris buku besar append-only `riwayat_perubahan_stok_produk`,
- sisa `batch_persediaan` bila batch dicatat (wajib bila `wajib_pencatatan_batch = 1`).

Metode: `record()` (idempoten lewat `kunci_idempotensi`), `availability()` (sama dengan
`vw_stok_tersedia_checkout`), `verifyIntegrity()` (counter, saldo lokasi, buku besar).
Pelayanan reservasi, komit COD, dan alokasi FEFO (`StockReservationService`,
`CodStockCommitService`, `FefoBatchAllocatorService`) masih kosong.

## Keputusan desain dan asumsi

- **Baris `produk` dikunci lebih dulu** (`SELECT ... FOR UPDATE`) pada setiap mutasi. Ini
  menyerialkan semua mutasi satu produk. Migrasi `0004_stock_balance_guards.sql`
  menambah CHECK saldo/sisa batch nonnegatif, keunikan varian NULL per lokasi,
  dan foreign key pasangan produk–varian. Kode checkout/reservasi yang akan
  datang wajib mengunci baris produk yang sama sebelum mengubah reservasi.
- Stok tersedia = saldo counter − reservasi `ACTIVE` yang belum kedaluwarsa. Komit
  (`PENJUALAN`, `KOMIT_COD`) hanya boleh memotong stok reservasinya sendiri
  ketika `reservationId`, pesanan, metode, produk/varian, lokasi dan kuantitas
  sesuai. Reservasi menjadi COMMITTED dalam transaksi yang sama. Semua mutasi
  pengurangan tetap melindungi reservasi milik pesanan lain, termasuk per lokasi.
- `saldo_setelah_mutasi` diartikan saldo **lokasi** setelah mutasi.
- Produk dengan varian: counter produk adalah jumlah seluruh varian, sehingga selalu ikut
  berubah. Ini pemetaan komentar kolom total saldo pada skema kanonis;
  `saldo_setelah_mutasi` eksplisit menyebut saldo produk/varian di lokasi tersebut.
- `stok_varian_produk.jumlah_stok_direservasi` dan `produk.jumlah_unit_terjual` tidak disentuh;
  reservasi dihitung dari `reservasi_stok_pesanan`.
- Deadlock InnoDB (SQLSTATE 40001) diulang sampai tiga kali pada transaksi milik layanan;
  batas waktu kunci tidak diulang diam-diam.
- Bila pemanggil sudah membuka transaksi, mutasi ikut transaksi itu dan pemanggil yang commit.
  Savepoint membatalkan perubahan parsial milik mutasi ketika terjadi kegagalan,
  termasuk bila pemanggil menangkap error lalu mengomit transaksi luarnya.
  Untuk snapshot lama pada transaksi pemanggil, MariaDB dapat mengembalikan
  error 1020; layanan menolaknya sebagai `409 STOCK_SNAPSHOT_STALE` dan pemanggil
  wajib mengulang seluruh transaksi. Tidak ada pengurangan yang memakai saldo lama.
- Batch ditarik/kedaluwarsa tidak dapat dijual. Alokasi FEFO otomatis tetap belum tersedia.
- Penyesuaian manual di atas baseline P-23 (20 unit) ditolak sampai workflow
  persetujuan stok besar tersambung; `approverId` saja tidak menjadi izin.

## Belum dilakukan

- Penerapan migrasi 0004 pada hosting. Jalankan
  `docs/runbook/stock-guards-preflight.sql` sebelum migrasi pada database berisi data.
  Migrasi tidak menghapus atau menggabungkan duplikasi secara otomatis.
- Controller/endpoint stok dan katalog, repository katalog, CRUD dan izin staf.
- Reservasi, komit COD, FEFO, resep buket, dan stok bahan produksi
  (`stok_bahan_produksi`, `riwayat_perubahan_stok_bahan`).

## Pengujian

Hasil 26 November 2026: layanan **57 pemeriksaan lulus** dan konkurensi
**9 pemeriksaan lulus**, masing-masing pada MySQL dan MariaDB. Tidak ada
database produksi atau inventaris nyata yang disentuh.

```powershell
node tools/testing/verify-stock-ledger.cjs mysql
node tools/testing/verify-stock-ledger.cjs mariadb
node tools/testing/verify-stock-concurrency.cjs mysql
node tools/testing/verify-stock-concurrency.cjs mariadb
```

`verify-stock-ledger.cjs` menjalankan `tests/integration/stock-ledger.php` (idempotensi, stok
terakhir, reservasi, varian NULL, pasangan produk–varian, batch, trigger buku besar, rollback
transaksi pemanggil, dan deteksi ketidakcocokan).
`verify-stock-concurrency.cjs` memakai proses PHP terpisah (16 penjualan serentak untuk 5 unit,
12 penerimaan serentak untuk lokasi tanpa baris saldo, 8 permintaan dengan satu kunci idempotensi,
dan campuran penjualan/penerimaan). Jalankan runner database satu per satu.
