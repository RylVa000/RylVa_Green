# Backend Produk & Varian M2 — 30 November 2026

Koreksi 1 Desember: pemilik menetapkan port 4178 sebagai acuan desain seluruh
frontend. Daftar/detail Produk backend telah memakai kembali template dan
CSS incumbent. Perubahan desain untuk fungsi baru memerlukan izin terlebih
dahulu beserta alasannya, kecuali diminta pemilik. Bukti dan batas pemeriksaan
terbaru: [pengembalian desain Produk](products-design-preservation-2026-12-01.md).

Irisan kedua M2 dikerjakan lokal setelah Kategori & Atribut. Halaman staf kini
memakai PHP dan database untuk produk, SKU, kategori, atribut, harga dan foto.
Perbaikan bersama mencakup Reset filter yang sejajar, ikon menu berbeda dan
logo resmi RylVa Green. Hosting tidak diakses atau diubah; UAT ditunda pemilik.

## Perilaku yang tersedia

- Daftar 20 baris per halaman, pencarian nama/SKU termasuk SKU varian, filter
  status dan kategori utama/sekunder, detail, serta 30 aktivitas audit terakhir.
- Tambah/edit produk dan varian: nama, SKU, slug, jenis, deskripsi, perawatan,
  merek, bahan, spesies, kelengkapan, penanganan, satuan, berat/dimensi kemasan,
  status dan ambang stok rendah. SKU unik lintas produk/varian, termasuk nonaktif.
- Satu kategori utama di antara kategori yang dipilih; definisi dan induk aktif
  diperiksa di server. Atribut deskriptif mengikuti enam tipe skema. Pembeda
  varian memakai pilihan tunggal terkontrol; kombinasi harus unik dan memakai
  kelompok atribut yang sama. Maksimal 100 varian, 50 atribut produk, 15 pembeda
  per varian dan 30 kategori. Pemilih mendukung 1.000 kategori/500 atribut;
  kapasitas berlebih ditolak dengan pesan, bukan dipotong diam-diam.
- Harga rupiah bilangan bulat, diskon di bawah harga normal dengan periode
  valid. Form menampilkan WIB; penyimpanan memakai UTC. Perubahan melewati
  P-24, termasuk perubahan periode diskon besar, membutuhkan konfirmasi tambahan.
  N-19 dicatat sebagai notifikasi internal dan email terenkripsi pada outbox
  dalam transaksi yang sama. Worker `notification-retry.php --scope=account-email`
  yang sudah ada mengirim email; tidak ada SMTP di request simpan. Daftar produk
  menampilkan peringatan internal milik aktor. Halaman Pusat Notifikasi penuh
  masih prototipe. Peringatan ini bukan persetujuan harga oleh akun kedua.
- Jumlah pesanan Menunggu Pembayaran ditampilkan. Pengeditan katalog tidak
  mengubah snapshot pesanan. Saldo, reservasi dan tersedia dibaca dari
  `StockLedgerService`; form tidak menerima mutasi/counter stok.
- SKU/satuan/kebijakan persediaan dan kombinasi varian berreferensi dilindungi.
  ID varian, foto yang sudah terkait varian, dan varian utama aktif dipertahankan
  saat edit metadata. Varian tersimpan tidak boleh dihilangkan lewat payload
  edit; gunakan nonaktif atau hapus terkontrol. Hapus permanen hanya SuperAdmin
  untuk produk/varian tanpa saldo atau referensi, termasuk buku besar,
  transaksi, reservasi dan komponen. Alasan tindakan wajib 5–500 karakter.

Aktivasi buket kustom dan paket dengan stok dari komponen ditolak sampai
resep/BOM dan reservasi atomik tersedia. Draft nonaktif dapat disimpan.
Kolom lama di luar whitelist editor dipertahankan. Pengaturan foto khusus
varian dan pilihan varian utama belum memiliki kontrol baru; edit biasa
mempertahankan hubungan yang sudah tersimpan.

## PHP dan endpoint

`src/Domain/Catalog/ProductInput.php`, `ProductRepository.php`,
`ProductRelations.php`, `ProductService.php`, `CatalogStaffAccess.php` dan
`CatalogMediaStorage.php` menangani aturan domain. Controller nyata berada di
`src/Http/Controllers/Staff/ProductAdminController.php`.

| Metode | Endpoint logis | Fungsi |
| --- | --- | --- |
| GET | `/api/staff/products` | `q`, `status`, `category`, `page`; `id` untuk detail |
| POST | `/api/staff/products/save` | Simpan produk beserta relasinya |
| POST | `/api/staff/products/delete` | Hapus produk tanpa pemakaian, SuperAdmin |
| POST | `/api/staff/products/variant-delete` | Hapus varian tanpa pemakaian, SuperAdmin |
| POST | `/api/staff/products/upload` | Body biner foto, CSRF tetap wajib |
| GET | `/catalog/image?key=…` | Foto yang telah terhubung dengan produk DB |

Routing query tetap didukung tanpa rewrite Nginx. Admin/SuperAdmin aktif dengan
MFA dan sesi STAF sah diperlukan. Mutasi memeriksa kembali akun/sesi dengan
kunci baris. CSRF dan Origin diperiksa, payload JSON maksimal 256 KB, mutasi
30/menit/akun dan unggahan 30/jam/akun, di samping pembatas umum. Pembacaan
body HTTP global dibatasi 8 MB; unggahan katalog sendiri tetap maksimal 5 MB.

Semua mutasi memakai kunci audit sebelum transaksi, lalu mengunci produk.
Versi opaque mencakup relasi dan ID audit berhasil terakhir untuk mendeteksi
konflik serta perubahan yang kembali ke nilai lama. Satu dari dua penulis
serentak dengan versi sama berhasil; lainnya mendapat konflik. Kegagalan
audit/notifikasi membatalkan perubahan katalog. Penolakan layanan dicatat
DITOLAK. Audit menyimpan perubahan produk, varian dan nilai atribut;
rahasia sesi serta bukti unggahan tidak dicatat.

## Foto dan operasi penyimpanan

Produk membutuhkan 1–8 foto JPEG/PNG/WebP, maksimal 5 MB dan 4.000 × 4.000
piksel per berkas. **GD dengan dukungan WebP diperlukan** untuk decode dan
encode ulang di server. Nama/MIME dari browser tidak dipercaya. Hasil berupa
WebP dengan nama acak; metadata/byte asli tidak disajikan. Memori decode juga
dibatasi. Tanpa GD, unggahan memberi 503 yang jelas dan tidak menerima berkas
tanpa pemeriksaan. Metadata menyampaikan apakah pemroses tersedia.

Unggahan baru diberi bukti HMAC yang terikat aktor dan kedaluwarsa 24 jam.
Foto produk lain tidak dapat ditempel hanya dengan menebak key. Foto yang
telah disimpan di produk sendiri dapat dipakai kembali. Endpoint foto menolak
key tak tertaut; produk aktif dapat dilihat publik, produk nonaktif memerlukan
sesi staf. Respons bertipe WebP, `nosniff`, dan `private, no-store`.

Folder default berada di luar `public`: pengembangan memakai
`storage/catalog-media`; layout rilis manual memakai
`_rylva_green_private/shared/catalog-media` di luar folder rilis. Pertahankan
folder bersama tersebut saat upgrade dan sertakan dalam backup bersama DB.
Jangan menyalin unggahan ke direktori publik. Fixture memakai folder terisolasi.

`bin/catalog-media-cleanup.php` menghapus hanya WebP yatim berumur lebih dari
48 jam, maksimal 500 penghapusan per proses, melewati symlink dan menjaga foto
yang masih ditautkan DB. Jalankan dengan env rilis aktif jika nanti dijadwalkan;
tidak ada cron hosting yang dipasang oleh sesi ini.

**Prasyarat hosting terbuka:** daftar modul PHP CLI yang dikirim pemilik dahulu
belum memuat GD. Dukungan PHP web perlu diperiksa saat hosting pulih; GD/WebP
harus diaktifkan sebelum UAT unggahan. Tes lokal mengaktifkan DLL GD hanya
untuk proses fixture, tidak mengubah env aplikasi atau pengaturan hosting.

## Antarmuka dan pemulihan

`products-entry.js` memilih backend pada aplikasi aktif dan mempertahankan
prototipe untuk preview lokal. Editor backend tidak menyajikan data stok atau
transaksi contoh. Palet, Poppins dan shell staf yang ada dipertahankan. Logo
SVG berasal dari aset resmi; hanya warna dua path wordmark diubah agar terbaca
pada sidebar terang. Ikon 17 tujuan navigasi berbeda.

Konflik, CSRF dan hasil simpan ambigu menjaga draf serta meminta peninjauan
eksplisit. Tombol peninjauan hanya membaca; tidak mengulang mutasi. Jika simpan
sudah dikonfirmasi tetapi pembacaan detail gagal, UI menyatakan sudah tersimpan
dan menawarkan baca ulang. Pencarian tertunda dibatalkan saat membuka editor;
respons baca lama tidak dapat menimpa layar baru. Form yang belum disimpan
memiliki konfirmasi pembatalan/keluar.

## Verifikasi lokal

| Pemeriksaan | MySQL 8.4.3 | MariaDB 11.8.6 |
| --- | --- | --- |
| Produk: layanan, audit, transaksi, konkurensi | 52 lulus | 52 lulus |
| Produk: HTTP/browser routing query | 43 lulus | 43 lulus |
| Kategori/atribut: browser regresi | 36 lulus | 36 lulus |
| Shell/sesi staf, 19 halaman | 58 lulus | 58 lulus |
| Autentikasi HTTP | 149 lulus | 149 lulus |

Produk memiliki 11 screenshot per engine: daftar, detail, editor pada
320/390/1440 px serta kategori live/preview. Pemeriksaan meliputi logo/ikon,
alignment, sidebar mobile, header tanpa tumpang tindih, persistensi foto,
konflik lintas tab, CSRF, kegagalan simpan/baca, penghapusan terkontrol dan
ketiadaan exception JS. Tes layanan juga memeriksa stok/snapshot tidak berubah,
parameter P-24 dinamis, rollback audit/N-19, bukti foto serta pembersihan yatim.
Tanpa GD diuji terpisah memakai `php -n`. Sintaks 268 PHP dan workflow CI lulus
lokal; CI remote tidak dijalankan. Bukti akhir dan checksum ada di
`storage/reports/foundation/products/summary.json`.

```powershell
node tools/testing/verify-products.cjs mysql
node tools/testing/verify-products.cjs mariadb
node tools/testing/verify-products-browser.cjs mysql
node tools/testing/verify-products-browser.cjs mariadb
```

Gunakan fixture loopback proyek, bukan DB/env hosting. Kedua server fixture
milik sesi dihentikan setelah tes. Tidak ada provider nyata yang dipanggil.

## Sisa M2 dan rilis

Berikutnya: katalog/detail publik membaca sumber DB yang sama, lalu endpoint
mutasi stok melalui `StockLedgerService`. Mutasi/persetujuan stok UI, BOM,
kalender, reservasi/FEFO, keranjang/checkout dan pembayaran belum selesai.
M1 tetap menunggu sisa penerimaan yang terpisah.

Fitur ini **belum ada di ZIP manual M1 20261128_094629_352d216d**. Paket tersebut
dipertahankan dengan checksum semula. Artefak staging baru hanya untuk review,
tanpa env privat dan tanpa deploy. Untuk upload nanti buat paket manual dengan
ID/checksum baru setelah memeriksa parent/env aktual. UAT belum diterima;
gunakan [panduan manual Produk](../testing/manual-products-m2.md).
