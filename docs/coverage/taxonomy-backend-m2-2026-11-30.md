# Backend Kategori & Atribut M2 — 30 November 2026

Delta lanjutan tanggal yang sama: Reset filter live/preview kini sejajar dengan
input/select; logo resmi dan ikon tujuan berbeda diterapkan melalui shell
bersama. Backend Produk & Varian telah diselesaikan sebagai irisan terpisah,
sehingga pernyataan produk belum tersedia di bagian riwayat di bawah tidak
lagi menjadi status keseluruhan proyek. [Cakupan produk](products-backend-m2-2026-11-30.md).
Regresi kategori 36 browser per engine kembali lulus setelah koreksi shell.
Laporan produk memuat screenshot kategori live/preview dan regresi terbaru.

Lingkup: irisan pertama M2, dikerjakan lokal atas permintaan pemilik setelah
tes hosting ditunda. Tidak ada akses/perubahan hosting atau migrasi baru.
Status produk/varian dan katalog publik tetap terpisah dari penyelesaian ini.

## Perilaku yang tersedia

- Daftar kategori/atribut dari database: pencarian literal nama/kode, filter
  status, urutan nama/pemakaian dan pagination 20 baris di server.
- Detail, pemakaian produk utama/sekunder serta nilai atribut produk/varian,
  daftar pilihan dan 30 aktivitas audit terbaru. Pemakaian tampil maksimal
  50 produk, sementara jumlah serta penjagaan mencakup seluruh referensi.
- Kategori: nama, kode, slug, kelompok domain sesuai enum, induk, deskripsi,
  urutan dan status. Induk bersiklus atau induk nonaktif untuk anak aktif
  ditolak. Kode dan slug kategori terpakai dipertahankan.
- Atribut: enam tipe skema, satuan, pembeda varian, filter katalog, urutan dan
  status. Pembeda varian dibatasi Pilihan tunggal sesuai relasi pilihan wajib
  pada `nilai_atribut_varian`. Atribut deskriptif tidak membuat SKU otomatis.
- Pilihan terkontrol: tambah/edit/hapus, kode/nama unik dalam satu atribut,
  status dan urutan. Atribut pilihan baru disimpan nonaktif; setelah ada
  pilihan aktif, atribut dapat diaktifkan. Pilihan aktif terakhir dilindungi.
- Nama/kode/slug unik termasuk definisi nonaktif. Definisi terpakai tidak
  dihapus; definisi yang digunakan produk aktif tidak dinonaktifkan.
  Identitas/tipe/satuan/fungsi atribut dan pilihan yang sudah dipakai dilindungi.
- Penghapusan definisi yang belum dipakai tersedia dengan alasan wajib.
  Kategori beranak tidak dihapus; pilihan yang dipakai varian juga dilindungi.

Skema kanonis tidak memiliki relasi kategori–definisi atribut atau deskripsi
atribut. Kontrol contoh tersebut tidak disimpan sebagai data rekaan. Form
backend mengikuti kolom aktual; kategori tetap memiliki deskripsi.
Banner kategori yang sudah ada tidak ditimpa; pengunggahan gambarnya belum
termasuk lingkup ini. Pilihan dibatasi 100 per atribut. Pemilih induk saat ini
mendukung sampai 1.000 kategori; bila melebihi, layanan memberi pesan kapasitas
dan tidak memotong daftar secara diam-diam. Batas ini perlu diperluas melalui
pemilih bertahap ketika katalog sebesar itu dibutuhkan.

## PHP, endpoint dan transaksi

- `src/Domain/Catalog/TaxonomyInput.php`: validasi tipe, enum dan field yang boleh diubah.
- `TaxonomyRepository.php`: pembacaan konsisten, pemakaian dan versi definisi.
- `TaxonomyService.php`: aturan domain, otorisasi ulang serta audit atomik.
- `src/Http/Controllers/Staff/CategoryAndAttributeController.php`: sesi, CSRF,
  pembatasan request dan pemetaan respons. Kerangka lama diganti implementasi.

| Metode | Endpoint | Fungsi |
| --- | --- | --- |
| GET | `/api/staff/taxonomy` | `kind=categories/attributes`, `q`, `status`, `sort`, `page`; `id` untuk detail |
| POST | `/api/staff/taxonomy/save` | Tambah/ubah definisi |
| POST | `/api/staff/taxonomy/delete` | Hapus definisi tanpa pemakaian |
| POST | `/api/staff/taxonomy/option-save` | Tambah/ubah pilihan atribut |
| POST | `/api/staff/taxonomy/option-delete` | Hapus pilihan tanpa pemakaian |

Hanya Admin/SuperAdmin aktif dengan MFA dan sesi STAF yang masih sah boleh
mengakses. Mutasi memeriksa ulang akun/sesi dengan kunci baris sesudah kunci
PHP session dilepas; sesi yang sudah dicabut tidak dapat melanjutkan mutasi.
URL `role` tidak memberi hak. CSRF dan Origin diperiksa, body dibatasi 16 KB,
mutasi dibatasi 60/jam/akun di samping pembatas umum. Tidak ada SMTP dalam
request atau kredensial provider baru.

Perubahan memakai `AuditLogService::run()`: kunci audit diambil sebelum
transaksi, lalu validasi versi/pemakaian, perubahan DB dan audit dilakukan
atomik. Kegagalan audit membatalkan perubahan. Penolakan layanan dicatat
`DITOLAK` melalui penulis audit yang sama. Snapshot audit pilihan mencakup
pilihan sebelum perubahan serta hasil/ID pilihan, tanpa rahasia sesi.

Versi opaque berasal dari keadaan baris/pilihan dan ID audit berhasil
terakhir. Kembali ke nilai lama tidak menghidupkan versi lama. Penyimpanan
bersamaan dengan versi sama menghasilkan satu sukses dan satu konflik.
Pembacaan detail memakai satu transaksi konsisten agar versi baru tidak
dipasangkan dengan nilai lama.

Semua penulis katalog berikutnya wajib mengikuti urutan kunci audit sebelum
transaksi dan memvalidasi definisi aktif dalam transaksi yang sama. CRUD
produk/varian belum tersedia; jangan menambahkan penulis yang melewati jalur
ini karena pemeriksaan pemakaian harus konsisten dengan perubahan produk.
Keunikan nama dijaga layanan; kode/slug juga memakai indeks skema yang ada.

## Antarmuka

`public/assets/js/staff/catalog/taxonomy-backend.js` membaca endpoint PHP dan
memakai shell/tabel/form yang ada. Prototipe tetap tersedia ketika backend
dimatikan; mode backend tidak menginisialisasi fixture taxonomy, menampilkan
kontrol pratinjau atau memakai data contoh saat layanan gagal.

Form mempertahankan draf pada validasi, CSRF, konflik dan kegagalan jaringan.
Konflik/hasil ambigu menghentikan submit sampai pengguna memilih Periksa data
terbaru. Pembacaan itu tidak mengirim mutasi; draf dibuang hanya setelah
konfirmasi pengguna dan pembacaan berhasil. Pembatalan dan keluar halaman
melindungi isian berubah. Data server dirender sebagai teks, termasuk nama
atau alasan yang menyerupai HTML. Label audit ditambahkan pada viewer bersama.
Dialog memakai area gulir dan fokus keyboard; form/list diperiksa pada lebar
320, 390 dan 1440 px.

## Verifikasi lokal

Hasil akhir pada masing-masing MySQL 8.4.3 dan MariaDB 11.8.6:

| Pemeriksaan | Hasil |
| --- | --- |
| Layanan/transaksi/audit/konkurensi | 52 lulus per engine |
| Browser/HTTP melalui routing query | 36 lulus per engine |
| Bukti tampilan | 6 screenshot per engine, lebar 320/390/1440 px |
| Checksum sumber pada laporan browser | 11 cocok per engine |
| Regresi shell staf MySQL/query | 58 lulus pada 19 halaman |
| Sintaks PHP | 259 berkas lulus |
| Validasi workflow CI | Lulus lokal |

Kedua fixture database milik sesi dihentikan sesudah pengujian. ZIP M1 094629
tetap memiliki checksum semula; fitur baru ini belum dimasukkan ke paket
manual/deploy. Tidak ada operasi hosting atau pengiriman email provider nyata.

Runner:

```powershell
node tools/testing/verify-taxonomy.cjs mysql
node tools/testing/verify-taxonomy.cjs mariadb
node tools/testing/verify-taxonomy-browser.cjs mysql
node tools/testing/verify-taxonomy-browser.cjs mariadb
```

Jalankan terhadap fixture terisolasi loopback yang sudah disiapkan proyek,
bukan env/DB hosting. Tes layanan mencakup otorisasi/sesi dicabut, mass
assignment, enum/batas, hierarki, referensi varian, opsi terakhir, versi ABA,
pagination/sort/search, rollback audit serta dua proses penulis serentak.
Tes browser memakai sesi/MFA nyata pada fixture dan routing query, termasuk
konflik, CSRF, respons ambigu, offline, XSS literal dan CRUD persisten.

Hasil akhir, checksum sumber, screenshot dan regresi berada di
`storage/reports/foundation/taxonomy/summary.json`, laporan per engine dan
subfolder browser. CI sudah mencantumkan runner baru; eksekusi CI remote
tidak dilakukan dalam sesi ini. UAT hosting tetap ditunda atas arahan pemilik.

## Yang belum termasuk

CRUD produk/varian, penerapan atribut ke produk melalui UI, katalog/detail
publik dari database, gambar, stok API, reservasi, FEFO, checkout dan pembayaran
belum diselesaikan oleh irisan ini. Produk & Varian masih memiliki prototipe;
daftar Pemakaian pada halaman ini menampilkan data DB dan tidak mengarahkan
ke detail produk contoh yang kebetulan memiliki ID sama. Langkah selanjutnya
adalah backend produk/varian yang memakai master kategori/atribut ini.
