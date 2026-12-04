# Pengembalian desain Produk — 1 Desember 2026

Pemilik menetapkan seluruh frontend pada port 4178 sebagai acuan yang sudah
disetujui. Menghubungkan backend tidak memberi izin menyederhanakan desain.
Jika fungsi memerlukan perubahan frontend, izin harus diperoleh terlebih
dahulu dengan alasan dan bagian yang terdampak, kecuali pemilik meminta
perubahan itu langsung. Aturan tersimpan di `AGENTS.md` dan `DESIGN.md`.

Versi backend Produk sebelumnya mengganti daftar dengan tabel generik.
Pemulihan saat ini memakai template `public/pages/staff/products.html` dan
CSS Produk existing. Berkas acuan prototipe, tema, foto sumber, tipografi
dan susunan tujuh kolom tidak didesain ulang.

- `products-entry.js` menyimpan template sebelum menampilkan loading.
- `products-catalog-view.js` mengisi empat ringkasan, tiga tab kerja, pencarian,
  filter, pengurutan, kategori, thumbnail, rentang harga, badge dan rincian SKU.
  Detail kembali memakai identitas produk, foto besar, facts dan empat tab.
- `StaffCatalogProjection` memasok data baca nyata: SKU aktif, harga efektif,
  saldo/reservasi/tersedia pada lokasi terpilih, kategori dan foto. Per SKU
  memakai ambang stok yang tersimpan. Ringkasan tidak mengambil angka contoh.
- Ringkasan menjadi filter dan tabel SKU dapat diperluas. Lokasi berasal dari
  database; pilihan Semua lokasi mencakup saldo agregat. Produk tanpa varian
  dihitung sebagai satu SKU, bukan menghitung counter induk sekali lagi.
- Tab mutasi/persetujuan tetap memakai wadah existing dan menjelaskan layanan
  yang belum terhubung. Tidak ada mutasi stok, persetujuan palsu atau angka
  antrean contoh. Endpoint tulis stok tidak ditambahkan oleh perubahan ini.
- Penyimpanan katalog, foto, SKU, audit, konflik, CSRF dan MFA tetap melalui
  layanan yang sudah tersedia. Parameter role pada URL tidak memberi hak akses.

Pengembalian ini berfokus pada daftar dan detail Produk yang dilaporkan
pemilik. Formulir backend yang telah ada tidak dirancang ulang pada sesi ini;
jangan mengartikan laporan ini sebagai pengesahan bahwa semua formulir dan
seluruh halaman backend sudah identik dengan prototipe. Setiap integrasi
selanjutnya wajib memakai desain port 4178 dan memeriksa perbedaan sebelum
mengubah frontend, termasuk bila API membutuhkan isian tambahan.

Verifikasi MariaDB: 59 pemeriksaan layanan, 49 pemeriksaan browser Produk,
serta 18 pemeriksaan Admin-ke-publik lulus. Lint 273 PHP dan workflow lulus.
Browser memeriksa ringkasan kosong nyata, tab/tujuh kolom, desktop/mobile,
foto detail besar, CRUD, konflik, kegagalan ambigu, CSRF, MFA, audit dan
penyimpanan sampai tampil pada katalog publik. Laporan serta checksum akhir:
`storage/reports/foundation/products/design-preservation-summary.json`.
Render diperiksa oleh agent pelaksana; tidak mengklaim reviewer independen.

Setup fixture untuk satu engine harus dijalankan berurutan. Runner schema
memakai penunjuk fixture bersama; menjalankannya serentak dapat membuat
migrasi fixture bertabrakan. Ini tidak mengubah database review pemilik.

Hosting, akun SuperAdmin hosting, konfigurasi provider dan ZIP deployment
tidak diubah. Server PHP 4186/MariaDB 13368 tetap tersedia untuk review;
port 4178 tetap acuan desain prototipe.
