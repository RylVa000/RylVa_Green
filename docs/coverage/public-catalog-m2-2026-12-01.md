# Katalog publik M2 — 1 Desember 2026

## Koreksi setelah review pemilik

Tautan Admin lokal sebelumnya salah menuju prototipe port 4178. Formulir itu
tidak menulis DB. Akses Admin yang membaca/menulis database katalog kini
tersedia pada port 4186; lihat [panduan lokal](../runbook/local-catalog-review.md).
Tidak ada impor otomatis atas produk prototipe atau perubahan akun hosting.

Menu lengkap dan delapan kategori beranda dipertahankan walaupun suatu
kelompok belum memiliki produk. Filter/direktori tetap memakai kategori DB;
menu kelompok memakai enum `domain`, mencakup kategori utama dan sekunder.
Kelompok kosong tidak menampilkan produk dari kelompok lain. Pupuk memiliki
kelompok sendiri, terpisah dari Media Tanam. Terrarium memakai kategori DB
yang sesuai bila ada, atau pencarian terrarium bila belum didefinisikan.

Ikon Wishlist/Keranjang dikembalikan. Wishlist guest menyimpan ID sementara
di tab dan memuat ulang hanya produk publik yang cocok lewat `ids`; kosong
tetap kosong dan produk nonpublik tetap tersembunyi. Storage terpisah dari
simulasi akun/prototipe. Tindakan keranjang belum membuat transaksi atau
mutasi stok; tombol tambah yang tersedia memberikan penjelasan.

Badge stok dipindahkan ke sudut bawah foto, badge diskon di kiri atas.
Judul mendapat ruang penuh. Header hijau besar tambahan pada Koleksi Baru
dan Promo Spesial dihapus; keduanya memakai breadcrumb/judul katalog ringkas.
Urutan default Koleksi Baru adalah Terbaru; pilihan harga/nama tetap bekerja.
Produk tanpa stok tetap menampilkan harga promo yang memang berlaku.

Tes baru `verify-catalog-admin-public.cjs` membuat produk melalui formulir
PHP, mengunggah foto, menyimpan harga Rp10.000 dengan promo Rp8.000/periode
WIB, lalu memeriksa ID/nama/foto/harga coret/badge 20% pada katalog, Koleksi
Baru dan Promo Spesial. Router review diperiksa menolak flag nonaktif,
permintaan lintas situs dan akses staf anonim. Hasil koreksi final ada di
`storage/reports/foundation/public-catalog/corrections-summary.json`.
Tabel hasil lama di bawah merupakan bukti sebelum koreksi, bukan angka tes
terbaru. ZIP review 104046 belum memuat perubahan ini.

Verifikasi koreksi akhir: layanan **50 per engine** MySQL/MariaDB; browser
routing query **61 per engine**, MariaDB direct **60**; alur formulir Admin
ke publik **18 per engine**. Regresi prototipe katalog/detail/beranda
**19/13/6** kelompok, lint **272 PHP** dan pemeriksaan workflow lulus.
Checksum 24 sumber pada setiap laporan browser cocok dengan berkas akhir.
Tersedia 40 screenshot otomatis; beberapa render desktop/mobile diperiksa
langsung oleh agent yang sama, tanpa klaim reviewer independen/perangkat asli.

Beranda, katalog, kategori, Koleksi Baru, Promo Spesial dan detail produk kini
membaca database yang sama dengan halaman Produk & Varian staf. Desain yang
ada dipertahankan. Ini irisan pembacaan katalog; keranjang, checkout, kuotasi
ongkir serta mutasi stok belum dihubungkan oleh perubahan ini. Hosting dan
provider nyata tidak diakses. UAT tetap ditunda pemilik.

## Perilaku dan sumber data

- Produk hanya tampil jika aktif, periode mulai tayang sudah tercapai dan
  periode akhir belum tercapai. Batas akhir bersifat eksklusif, menggunakan
  waktu UTC server. Kategori utama beserta rantai induknya harus aktif dan
  tidak bersiklus. Produk bervarian tanpa SKU aktif tidak ditampilkan.
- Harga, satuan dan ketersediaan kartu berasal dari satu SKU yang memenuhi
  filter. SKU termurah yang cocok menjadi pilihan kartu; tautan detail membawa
  identitas varian itu. SKU nonaktif tidak dapat menurunkan harga publik.
- Diskon berlaku hanya ketika harga diskon di bawah normal dan periode UTC
  valid sedang berlangsung. Harga, diskon, stok dan atribut harus cocok pada
  SKU yang sama. Contoh: SKU murah yang habis tidak dapat memakai stok SKU
  mahal untuk lolos filter Tersedia.
- Stok tersedia memakai counter buku besar dikurangi reservasi ACTIVE yang
  belum kedaluwarsa, per produk tanpa varian atau per SKU. Respons detail tidak
  memakai saldo agregat produk sebagai stok setiap varian. Pembacaan tidak
  menulis buku besar, reservasi atau audit bisnis. Rate limiter tetap mencatat
  hit HTTP seperti layanan lain.
- Pencarian literal nama/SKU induk/SKU aktif; `%` dan `_` bukan wildcard dari
  pengguna. Kategori utama/sekunder dan turunannya didukung. Filter atribut
  pilihan, boolean, teks serta angka tepat mengikuti definisi aktif yang
  ditandai dapat difilter. Atribut yang juga diizinkan sebagai pembeda SKU
  tetap dapat dicari sebagai spesifikasi deskriptif produk.
- Urutan default memakai unit terjual tercatat lalu ID sebagai pembeda tetap;
  harga terendah/tertinggi, nama dan terbaru tersedia. Koleksi Baru mengurutkan
  waktu pembuatan, tanpa mengarang umur koleksi atau tanggal peluncuran. Promo
  Spesial hanya memuat SKU dengan diskon yang sedang berlaku.
- Pagination server: default 6, maksimal 24 produk/request. Infinite scroll dan
  tombol Muat Produk Lainnya mengambil halaman berikutnya. Konteks URL
  mempertahankan filter dan jumlah yang dimuat; pemulihan otomatis dibatasi
  120 produk agar tautan lama tidak memicu ribuan request. Halaman API di luar
  jangkauan mengembalikan daftar kosong, bukan mengulang halaman terakhir.
- Detail berisi foto, deskripsi, perawatan, spesifikasi, merek/bahan/peringatan
  yang tersedia, serta SKU/harga/satuan/stok sesuai pilihan. Tidak ada petunjuk
  perawatan atau klaim ramah hewan yang dibuat dari nama tanaman saja.
  Jika foto lama belum tersedia, logo menjadi placeholder berlabel jelas.
- Foto produk nonaktif/terjadwal/berakhir atau foto khusus SKU nonaktif tidak
  disajikan kepada publik. Berkas yang dipakai beberapa produk tetap boleh
  dibaca jika setidaknya satu hubungan produknya memang publik. Hak baca staf
  terhadap foto nonpublik tetap melalui sesi staf yang sah.
- Metadata HTML pada routing query memakai nama/deskripsi dan canonical
  produk/kategori DB sebelum JavaScript berjalan. Canonical tidak membawa
  jumlah, varian, pencarian atau tracking. Produk yang hilang/nonpublik tidak
  menghidupkan metadata contoh dan diberi noindex. Gangguan DB tidak menampilkan
  detail kegagalan privat. Jalur direct tetap memiliki metadata statis pada
  server fixture; deployment saat ini menggunakan routing query.

Beranda tidak menyebut data ini sebagai tren mingguan terukur. Harga promo
statis contoh disembunyikan pada mode aktif. Foto banner/kategori merupakan
ilustrasi; foto dan harga produk berasal dari katalog. Filter rekomendasi
berdasarkan klaim tanaman contoh disembunyikan sampai ada data yang mendukung.

## Endpoint dan batas keamanan

| Metode | Endpoint | Fungsi |
| --- | --- | --- |
| GET/HEAD | `/api/catalog` | Daftar, filter, pagination dan metadata kategori/atribut |
| GET/HEAD | `/api/catalog/product?slug=…` | Detail produk publik |
| GET | `/catalog/image?key=…` | Foto katalog dengan pemeriksaan publikasi |

Parameter daftar: `q`, `category` (slug dipisahkan koma), `domain` (enum kelompok),
`ids` (maksimal 100 ID produk publik untuk Wishlist guest), `minPrice`,
`maxPrice`, `discount`, `available=0/1`, `sort`, `page`, `limit`,
`collection=all/new/offers`, dan `attributes[ID]=nilai`. Pilihan atribut memakai
satu ID pilihan; angka/boolean/teks memakai nilai tepat. Maksimal 30 kategori
dan 15 filter atribut per request. Metadata mendukung 1.000 kategori dan 500
atribut; kapasitas berlebih memberi 503, bukan pemotongan diam-diam.

Semua query terparameterisasi kecuali pilihan urutan/identifier yang ditetapkan
kode. Field tidak dikenal, bentuk array yang salah dan nilai di luar batas
ditolak. Pembacaan memakai transaksi snapshot dengan satu waktu acuan per
request. Daftar/detail memproyeksikan hanya field publik; versi edit staf,
riwayat audit, jumlah pesanan tertunda, pelaku dan proof unggahan tidak dikirim.
Endpoint JSON tidak membuat sesi atau meminta login; batasnya 120/menit/IP.
Respons `no-store` menghindari harga/stok kedaluwarsa. Endpoint staf tetap
memerlukan sesi/MFA/peran; mengakses katalog tidak memberi kewenangan staf.

`commerceAvailable=false` dan `purchasable=false` menyatakan kemampuan aktual.
Kontrol pembelian, wishlist contoh dan kuotasi pengiriman disembunyikan pada
enam halaman yang dihubungkan. Pengunjung tetap dapat memilih varian dan
menjelajahi detail. Tidak ada produk DB yang dimasukkan ke keranjang simulasi.
Halaman modul lain yang masih prototipe tetap memiliki batasnya sendiri.

## Implementasi

- `src/Domain/Catalog/PublicCatalogQuery.php`: bentuk dan batas parameter.
- `PublicCatalogRepository.php`: snapshot, publikasi, harga efektif, stok,
  relasi/filter dan proyeksi publik. Pilihan atribut dan atribut varian dibaca
  secara batch untuk menghindari satu query per pilihan/SKU.
- `CatalogController.php` dan `ProductDetailController.php`: endpoint publik,
  limiter dan respons. Route didaftarkan di aplikasi dan fixture HTTP.
- `ProductAdminController.php`: pemeriksaan publikasi foto bersama.
- `PageMetadata.php`: metadata produk/kategori DB pada mode aktif.
- `public-catalog-adapter.js`: pembacaan API, URL foto yang mendukung query
  routing, serta adapter detail/beranda. `public-catalog.js`: daftar/filter dan
  kategori nyata. Prototipe lama berhenti pada mode backend, tetap berjalan
  untuk preview. Tidak ada fallback diam-diam ke fixture saat layanan gagal.

Permintaan baca lama dibatalkan/diabaikan ketika filter berubah. Kegagalan
menjaga filter URL dan menyediakan Coba Lagi. UI tidak otomatis mengulang
mutasi. Tautan nama produk tetap terlihat pada mobile meskipun kontrol
keranjang belum tersedia. Palet, Poppins, galeri, zoom dan perawatan existing
dipertahankan.

## Verifikasi dan status rilis

| Pemeriksaan | Hasil lokal |
| --- | --- |
| Layanan katalog publik | 40 lulus per engine MySQL 8.4.3 / MariaDB 11.8.6 |
| Browser publik, routing query | 47 lulus per engine; tanpa exception JS |
| Browser publik, rute direct MariaDB | 46 lulus; tanpa exception JS |
| Regresi layanan Produk & Varian | 52 lulus per engine |
| Regresi browser Produk & Varian | 43 lulus per engine |
| Regresi autentikasi HTTP | 149 lulus per engine |
| Prototipe katalog/detail/beranda | 19 / 13 / 6 kelompok lulus, tanpa exception JS |
| Metadata statis | 911 pemeriksaan pada 54 halaman lulus |
| Sintaks PHP dan workflow | 271 berkas PHP dan workflow lulus lokal |

Sepuluh screenshot per konfigurasi browser mencakup katalog/detail pada
320/390/1440 px, sheet spesifikasi mobile, promo, direktori kategori dan
beranda. Dua puluh satu checksum sumber dicatat pada tiap laporan. Hasil visual
ditinjau sendiri; tidak mengklaim reviewer independen atau perangkat fisik.
Tes prototipe detail juga menyelaraskan ekspektasi lama dengan keputusan
keranjang awal kosong: menambah tiga unit menghasilkan tiga, bukan empat.

Runner layanan dan browser:

```powershell
node tools/testing/verify-public-catalog.cjs mysql
node tools/testing/verify-public-catalog.cjs mariadb
node tools/testing/verify-public-catalog-browser.cjs mysql
node tools/testing/verify-public-catalog-browser.cjs mariadb
node tools/testing/verify-public-catalog-browser.cjs mariadb --direct
node tools/testing/verify-catalog-admin-public.cjs mysql
node tools/testing/verify-catalog-admin-public.cjs mariadb
```

Gunakan fixture loopback yang dijaga proyek, bukan env/DB hosting. Hasil akhir,
checksum sumber, regresi dan screenshot tercatat pada
`storage/reports/foundation/public-catalog/summary.json`. CI sudah memasukkan
runner; CI remote tidak dijalankan. Kelulusan lokal tidak menjadi penerimaan
hosting atau klaim P-39 pada jaringan 4G nyata.

Tidak ada migrasi, perubahan env/provider, deployment atau cron hosting baru.
ZIP manual M1 `20261128_094629_352d216d` tetap snapshot lama. Untuk upload nanti
buat paket baru dan periksa parent/env aktual. GD/WebP masih prasyarat upload
foto staf yang perlu diperiksa setelah hosting pulih; membaca WebP tersimpan
tidak memerlukan pemrosesan ulang gambar.

Berikutnya: endpoint dan UI mutasi stok melalui `StockLedgerService`, termasuk
otorisasi, idempotensi dan audit. Approval stok, BOM, kalender, reservasi/FEFO,
keranjang/checkout serta penutupan sisa penerimaan M1 tetap terpisah.
