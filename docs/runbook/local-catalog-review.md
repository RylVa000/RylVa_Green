# Admin dan katalog lokal pada database yang sama

Diperbarui 2 Desember 2026, Asia/Jakarta.

## Menyalakan lokal

Pada Git Bash di folder proyek:

```bash
cd /d/rylva-green
bash ./start-local.sh
```

Dari PowerShell dapat memakai `./start-local.cmd`. Skrip menyalakan MariaDB
fixture 13368, prototipe desain 4178 dan PHP/database 4186. Server berjalan
di latar belakang sehingga terminal dapat ditutup. Menjalankan ulang memakai
server yang sehat; tidak mematikan proses asing atau membuat ulang database.
Node.js dan runtime PHP lokal proyek harus tersedia.

Untuk login Admin lokal, buka tautan `/__local/catalog-admin` di bawah lalu
tekan **Buka Admin lokal**. Alur ini telah diperiksa tanpa request Cloudflare,
memakai akun fixture serta layanan sandi/TOTP normal. Halaman login biasa pada
server fixture memakai kunci CAPTCHA pengujian; gunakan pintu masuk khusus
ini untuk review Admin. Akun dan konfigurasi keamanan hosting tidak diubah.

Pilihan fixture tersimpan pada `storage/cache/local-review/runtime.json`
(diabaikan Git). Jangan membagikan isi settings fixture. Jika metadata/cache
hilang, skrip berhenti dengan pesan; ia tidak otomatis membuat ulang atau
mengosongkan data. Siapkan kembali metadata ke fixture lokal yang benar
sebelum menjalankan skrip. Jangan arahkan ke env atau database hosting.

## Alamat review

Gunakan alamat berikut selama server review lokal sedang berjalan:

- Admin produk: <http://127.0.0.1:4186/__local/catalog-admin>.
  Tekan **Buka Admin lokal** untuk masuk memakai akun uji yang disiapkan.
- Produk setelah masuk: <http://127.0.0.1:4186/pages/staff/products.html>.
- Kategori dan atribut setelah masuk:
  <http://127.0.0.1:4186/pages/staff/categories-attributes.html>.
- Beranda: <http://127.0.0.1:4186/pages/public/home.html>.
- Katalog: <http://127.0.0.1:4186/pages/public/catalog.html>.
- Koleksi Baru: <http://127.0.0.1:4186/pages/public/new-collection.html>.
- Promo Spesial: <http://127.0.0.1:4186/pages/public/special-offers.html>.

Port **4178 adalah prototipe tampilan**. Formulir Produk di sana hanya
menyimpan perubahan dalam memori halaman. Produk yang dibuat di prototipe
tidak otomatis masuk ke database. Salin isian yang masih terbuka dan simpan
ulang melalui Admin port 4186. Jangan menganggap data prototipe telah diimpor.

Untuk memeriksa penyimpanan, tambah produk dengan kategori utama aktif,
foto, harga dan status **Aktif**. Simpan, muat ulang halaman Admin, lalu cari
nama/SKU yang sama di katalog. Stok awal 0 tetap tampil sebagai **Stok habis**;
jangan mengubah counter stok langsung untuk menghasilkan label Tersedia.

Diskon memerlukan harga diskon di bawah harga normal serta awal/akhir periode
yang meliputi waktu sekarang. Formulir menggunakan WIB; PHP menyimpan dan
mengevaluasi UTC. Periksa harga coret, harga akhir dan badge persentase pada
katalog, Koleksi Baru dan Promo Spesial. Produk bervarian memakai harga SKU
yang cocok dengan filter; diskon satu SKU tidak diterapkan ke seluruh SKU.

Wishlist pada katalog aktif disimpan sementara di tab browser dan membaca
produk publik dari database. Daftar ini terpisah dari Wishlist prototipe.
Ikon keranjang tetap terlihat; integrasi pembelian belum tersedia dan tindakan
tambah memberi penjelasan tanpa membuat pesanan simulasi.

Router `tools/preview/catalog-review-router.php` hanya untuk review lokal.
Ia memerlukan PHP cli-server, flag khusus, alamat/Host loopback yang tepat,
POST dengan Origin sama, serta fixture database uji terisolasi. Akun uji tetap
melewati layanan sandi dan TOTP normal. Tidak ada rute bypass pada kernel
produksi; router, fixture, launcher dan kredensial tidak masuk ZIP staging.
Jika kode TOTP fixture baru saja dipakai pada browser lain, tunggu 30 detik.

Launcher utama: `start-local.sh` / `start-local.cmd` melalui
`tools/preview/start-local.ps1` dan `start-local.cjs`.
Launcher lama yang diabaikan Git: `storage/cache/local-catalog-preview.cjs`.
PID/status tanpa rahasia: `storage/reports/local-catalog-preview.json`.
Jangan menampilkan isi settings fixture atau memakai env/DB hosting untuk
menjalankan launcher ini. Jangan menghentikan port 4186/13368 selama pemilik
masih meninjau hasilnya.
