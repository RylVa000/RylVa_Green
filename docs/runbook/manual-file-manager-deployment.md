# Pemasangan manual melalui File Manager dan Web Terminal

**Rujukan hasil tes terbaru:** gunakan
[panduan dan jurnal tes manual hosting](../testing/manual-hosting-uat.md).
Migrasi 0002–0005, pemasangan awal dan jangkar sudah dikerjakan pemilik;
registrasi/verifikasi/login serta ganti email telah dilaporkan lulus.
Instruksi inventaris/migrasi historis di bawah bukan alasan mengulang DDL,
installer atau inisialisasi jangkar hanya untuk menjalankan tes akun berikutnya.

**Jalur UAT terbaru:** bantuan Nginx/akun audit khusus diasumsikan ditolak atas
permintaan pemilik. Probe DB akun sendiri dilaporkan seluruhnya OK. Gunakan
[paket UAT 20261127_062701_339ab190](../coverage/hosting-shared-account-uat-2026-11-27.md)
dan README di dalamnya. Profil shared-account-uat mempertahankan audit tetapi
belum memenuhi isolasi produksi. Langkah berikutnya inventaris hanya-baca;
belum ada migrasi/aktivasi baru. Batch dan instruksi admin berikut historis.

**Batch terbaru 27 November 2026:** pemilik meminta berkas untuk hosting dan
pesan administrator. [Paket rilis 20261127_022341_216d7855](../coverage/hosting-batch-2026-11-27.md)
sudah dibangun dan lulus 27 pemeriksaan instalasi/rollback lokal. Ada ZIP privat
khusus pemilik serta ZIP administrator tanpa rahasia. Migrasi 0003–0005, grant
audit dan penyesuaian runtime wajib ditangani pada satu maintenance window.
Belum ada upload atau aktivasi hosting oleh agen. Rincian ZIP 22–23 November
di bawah adalah riwayat; gunakan README paket baru untuk cutover saat ini.

Delta 26 November 2026: batch berikutnya memerlukan peninjauan migrasi
`0003_customer_deletion_request.sql` dan `0004_stock_balance_guards.sql`.
Jalankan preflight hanya baca `docs/runbook/stock-guards-preflight.sql` sebelum
0004 pada data yang sudah ada; jangan mengimpor ulang dump awal. Installer ZIP
tetap tidak menjalankan SQL. Migrasi baru saat ini hanya diuji lokal; paket lama
di bawah tidak memuat seluruh perubahan ini. Lihat
[review implementasi](../coverage/account-lifecycle-and-stock-review-2026-11-26.md).

Catatan batch 23 November 2026: pemilik meminta deployment ditunda agar digabung.
Rancangan [akses, akun dan katalog](../coverage/access-catalog-flows.md) yang dibuat
setelah ZIP `20261123_052706_59595c23` belum dikemas atau dipasang. Detail paket di
bawah menjelaskan ZIP pemulihan sebelumnya; bangun dan uji paket baru ketika batch
berikutnya siap, tanpa menimpa arsip atau mengubah identitas rilis hosting.

Disiapkan 22 November 2026 atas permintaan pemilik. Jalur ini menggantikan kebutuhan transfer FTP untuk pemasangan paket; tidak mengubah Nginx atau mengimpor database. Rilis online belum diganti oleh pembuatan arsip lokal.

Status terbaru: pemilik sudah memasang rilis `20261122_105340_9cd8b287`. Backup berada pada `_rylva_green_private/manual-backups/20261122_105340_9cd8b287`. Setelah pemasangan, 14 pemeriksaan API/render HTTPS lulus; tiga checksum aset autentikasi online cocok dengan paket. Paket terbaru sudah memakai `DB_HOST=127.0.0.1`. Koreksi host secara manual sebelumnya hanya berlaku pada rilis `20261122_062933_d10ba851`; jangan memakai ulang ZIP lama untuk memperbarui aplikasi.

## Berkas yang diserahkan

Paket aktual dan checksum berada pada `storage/reports/staging/manual/`. `package.json` menunjuk ZIP terbaru, release ID, SHA-256, ukuran dan status konfigurasi; `tests.json` mengikat hasil pengujian pada checksum ZIP yang sama. ZIP terbaru ialah `rylva-manual-deploy-20261123_052706_59595c23.zip`, berisi koreksi kartu hasil, navigasi logout, ikon pesanan, template email, OTP dan metadata. Paket ini belum dipasang di hosting. Rilis online tetap `20261122_105340_9cd8b287`. Nilai `deployed: false` dalam laporan pembuatan paket berarti builder lokal tidak melakukan deployment. Rincian perubahan ada pada [cakupan akun dan email](../coverage/auth-otp-email-polish.md) dan [metadata](../coverage/page-metadata.md).

ZIP memuat folder `rylva-deploy-<releaseId>/` dengan `README.md` yang sudah diisi nama rilis, installer terminal `install.php`, `manifest.json`, `SHA256SUMS`, serta payload privat dan publik. Vendor Composer dan penyesuaian 116 skrip/54 dokumen untuk routing query sudah tersedia. Backend akun aktif pada konfigurasi paket, dengan versi kebijakan `2026-10-18`; modul bisnis lain tetap mengikuti status proyek.

Paket 23 November memuat 709 berkas payload/713 entri ZIP, berukuran 26.303.761 byte.
SHA-256: `4c67a62037633c6c9fe3c357dc1b0316e0a5ef80ad9155c4344e55e8378b29b2`.

**ZIP memuat konfigurasi database, email, CAPTCHA dan kunci aplikasi yang telah diisi pemilik. Simpan dan ekstrak di luar semua document root domain.** Pada panel ini gunakan `_rylva_green_private` yang sejajar dengan ketiga folder domain. File konfigurasi FTP dan sandi peninjau dalam bentuk teks tidak disertakan. Akses staging peninjau tetap dipertahankan dengan hash privat. Jangan menaruh ZIP di folder domain, Git atau URL unduhan publik.

## Langkah pemilik pada panel

1. Pada panel pemilik, label `public_html` memuat beberapa folder domain dan `_rylva_green_private` sebagai saudara. Gunakan `_rylva_green_private` untuk ZIP dan hasil ekstrak, di luar ketiga folder domain; jangan menaruh paket pada `rylvagreen.biz.id`.
2. Upload ZIP ke folder privat ini, lalu ekstrak melalui File Manager.
3. Dari Web Terminal yang berada pada home akun, perintah untuk tata letak hosting yang sudah dikonfirmasi adalah:

```sh
cd "$HOME/public_html/_rylva_green_private" &&
php rylva-deploy-20261123_052706_59595c23/install.php ..
```

Argumen `..` menunjuk folder induk yang memuat domain. Jika terminal sudah berada pada `_rylva_green_private`, jalankan hanya baris PHP. Installer memeriksa keberadaan folder domain. PHP CLI harus 8.2 atau lebih baru dengan PDO MySQL, mbstring, OpenSSL dan JSON. Bila panel memiliki beberapa versi, pilih executable PHP CLI yang sesuai dari panel.

Installer memverifikasi payload, menolak symlink pada jalur yang disentuh, mengambil lock pemasangan, menolak pemakaian ulang ID rilis, dan menyalin aplikasi ke `_rylva_green_private/releases/<releaseId>`. Berkas publik lama yang akan diganti dicadangkan ke `_rylva_green_private/manual-backups/<releaseId>`. Aset dan konfigurasi publik disalin terlebih dahulu; gateway `index.php` diganti terakhir dengan rename atomik. File tambahan, upload, `.well-known` dan domain lain dipertahankan. Tidak ada migrasi, kueri database, pengiriman email atau pengambilan dependensi selama instalasi.

Jika pemasangan berhenti sebelum tahap publik, situs lama tetap utuh. Jika tahap publik gagal, installer mencoba rollback otomatis. Rilis privat yang belum dipakai dan backup tetap disimpan untuk pemeriksaan; proses tidak menghapus folder secara rekursif.

## Verifikasi dan pemulihan

Setelah terminal menampilkan `Rilis terpasang`, buka beranda dan halaman akun memakai akses peninjau. Jalankan dari komputer proyek:

```sh
node tools/testing/verify-backend-staging.cjs
node tools/testing/verify-ftp-staging.cjs
node tools/testing/verify-query-navigation.cjs
```

Nama runner kedua mempertahankan sejarah jalur FTP, tetapi verifikasinya menggunakan HTTPS. Pemeriksaan PDO/sesi, SMTP nyata, CAPTCHA manusia dan cron tetap harus diselesaikan dari hosting. Paket lokal yang lulus bukan bukti integrasi provider nyata.

Rollback melalui folder paket yang utuh:

```sh
php rylva-deploy-20261123_052706_59595c23/install.php --rollback ..
```

Rollback memeriksa backup dan menolak konflik ketika berkas telah diedit lagi setelah pemasangan. Ia memulihkan berkas lama dan menghapus hanya berkas baru yang tercatat dalam paket tersebut, tanpa menyentuh database. Jangan menjalankannya untuk paket lama setelah rilis lain dipasang.

Sesudah berhasil, simpan bukti dan hapus ZIP/folder ekstrak sementara dari panel. Pertahankan rilis aktif dan backup. Instruksi cron retry email serta rincian akses tersedia pada README di dalam ZIP dan [runbook akun](backend-account-activation.md).

## Bukti lokal

`node tools/testing/verify-manual-deployment.cjs` lulus **26 pemeriksaan** pada PHP 8.2.36 dengan folder akun terisolasi: ekstraksi ZIP, checksum, pemasangan privat/publik, gateway Basic dan routing query nyata, aset, pengawetan upload/domain lain, larangan menimpa ID rilis, rollback normal/berulang, kegagalan aktivasi terakhir, payload korup, folder tujuan salah, ekstraksi di dalam public root, serta konflik edit pemilik. Tambahan metadata memeriksa HTML kategori sebelum JavaScript, canonical tunggal, header noindex staging dan gambar berbagi 1200 × 630.

Tes lokal memakai konfigurasi paket tanpa koneksi database, pengiriman email, atau akses hosting. Pemilik kemudian menjalankan installer pada Linux hosting dan mengirim hasil sukses. Verifikasi agen dilakukan melalui HTTPS; itu tidak dianggap sebagai latihan rollback langsung di hosting. Payload/konfigurasi uji tetap pada cache privat yang diabaikan Git; laporan tidak memuat nilainya.

Pembangunan ulang lokal: jalankan `tools/maintenance/build-staging.php`, kemudian `prepare-ftp-deployment.php` untuk menyiapkan routing/config tanpa koneksi FTP, lalu `build-manual-deployment.php`. Gunakan PHP CLI proyek. ID rilis baru dibuat oleh builder pertama; arsip manual yang sudah ada tidak ditimpa oleh builder manual.
