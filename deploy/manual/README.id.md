# Paket manual RylVa Green

Rilis: `__RELEASE_ID__`. Domain: `rylvagreen.biz.id`. PHP 8.2 atau lebih baru. Paket sudah menyertakan vendor Composer, aset, HTML, routing query, dan konfigurasi backend yang telah diisi pemilik. Modul bisnis di luar akun masih mengikuti status pratinjau proyek.

**Paket ini memuat konfigurasi rahasia. Upload dan ekstrak di folder privat di luar semua folder domain.** Pada panel pemilik, label `public_html` memuat beberapa folder domain; gunakan `_rylva_green_private` yang sejajar dengan folder-domain tersebut. Jangan membagikan ZIP atau isi `payload/private/config/.env`. File konfigurasi FTP dan sandi peninjau dalam bentuk teks tidak disertakan; akses peninjau memakai hash yang sudah disiapkan.

## Wajib sebelum aktivasi batch 27 November

**Jangan memasang pada situs terbuka sebelum administrator siap menangani
migrasi, grant dan konfigurasi runtime dalam satu maintenance window.**
Installer tidak menjalankan SQL, membuat akun database atau mengubah Nginx.

1. Administrator menutup trafik/penulis/cron, membuat backup file/database dan
   menyimpan jangkar audit tepercaya. Catat migrasi yang sudah terpasang; 0002
   pernah dikonfirmasi pada hosting dan tidak boleh diulang begitu saja.
2. Pada folder hasil ekstrak, jalankan preflight read-only di
   `payload/private/docs/runbook/stock-guards-preflight.sql` dan
   `payload/private/docs/runbook/audit-hardening-preflight.sql` dengan akun admin.
   Rekonsiliasi temuan stok sebelum 0004; jangan menghapus data otomatis.
3. Administrator menerapkan hanya migrasi yang belum ada: 0003, 0004, 0005 dari
   `payload/private/database/migrations/`, lalu memasang akun dan definer audit
   sesuai `payload/private/docs/runbook/audit-hardening-and-cutover.md`.
   Jangan mengimpor `database/schema/rylva-staging-structure.sql` ke database
   yang sudah berisi data; file itu diperlukan generator grant sebagai acuan.
4. Setelah pemasangan file di bawah, **tetap maintenance**. Ubah hanya kredensial
   DB pada `_rylva_green_private/releases/__RELEASE_ID__/config/.env` menjadi
   akun runtime baru dari administrator. Konfigurasi paket masih memakai akun
   database yang sebelumnya diisi pemilik. Pertahankan APP_KEY, SESSION_SECRET,
   pengaturan provider dan sandi peninjau; jangan melakukan rotasi tak terencana.
5. Jalankan gate runtime/verifier, verifikasi rantai dengan jangkar lama,
   siapkan cron pada rilis ini, dan lakukan smoke test sebelum membuka trafik.
   Jangkar lama tidak boleh dibuat ulang saat cutover. Inisialisasi eksplisit
   hanya untuk baseline pertama yang telah ditinjau.

Generator, pemeriksa privilege, migrasi dan kedua cron disertakan dalam rilis
privat. Nama akun contoh perlu disesuaikan ke prefix/batas nama panel hosting.
Jika host tidak mendukung definer atau grant terperinci, hentikan cutover;
jangan mengaktifkan kode baru dengan asumsi audit kompatibel dengan skema lama.

## Pemasangan lewat File Manager dan Web Terminal

1. Buka folder akun yang memuat folder `rylvagreen.biz.id` dan `_rylva_green_private` sebagai saudara. Gunakan path aktual yang ditampilkan panel; path FTP virtual bukan jaminan path sistem Linux.
2. Masuk ke `_rylva_green_private`, upload `__ARCHIVE_NAME__` lalu ekstrak. Akan muncul folder `rylva-deploy-__RELEASE_ID__`. Rilis online belum berubah saat ZIP diekstrak.
3. Buka Web Terminal pada folder `_rylva_green_private` yang sama, lalu jalankan:

```sh
php rylva-deploy-__RELEASE_ID__/install.php ..
```

Argumen `..` menunjuk folder induk yang memuat domain. Jika terminal berada pada folder hasil ekstrak di dalam `_rylva_green_private`, perintahnya adalah `php install.php ../..`. Installer menolak folder yang tidak cocok. Jika PHP CLI panel masih di bawah 8.2, pilih executable PHP 8.2 dari panel lalu gunakan executable tersebut sebagai pengganti `php`.

Installer hanya berjalan lewat terminal. Ia memeriksa seluruh checksum, menolak symlink pada jalur target, menyalin rilis privat baru, memeriksa konfigurasi/versi kebijakan, lalu mencadangkan setiap berkas publik yang akan diganti. Aset dan konfigurasi publik dipasang sebelum `index.php` diganti terakhir secara atomik. Berkas tambahan, `.well-known`, domain lain, rilis lama dan database tidak dihapus atau diimpor ulang. Jika tahap publik gagal, installer mencoba memulihkan backup secara otomatis.

Tata letak hasil:

```text
folder-akun/
  rylvagreen.biz.id/
    index.php
    .htaccess
    .user.ini
    assets/
  _rylva_green_private/
    releases/__RELEASE_ID__/
    manual-backups/__RELEASE_ID__/
```

Tidak perlu menjalankan Composer, npm, atau Docker. Perubahan Nginx tidak wajib
untuk mode query; administrator tetap perlu memeriksa maintenance, PHP-FPM,
akses folder privat dan hak database. PHP web perlu membaca kode/config/vendor
privat serta menulis subdirektori runtime yang diperlukan. Jangkar verifier
memerlukan direktori terpisah dari hak tulis akun web. Pemeriksaan ekstensi CLI
tidak menggantikan pemeriksaan PHP web.

## Setelah pemasangan

1. Buka `https://rylvagreen.biz.id/index.php?route=/pages/public/home.html` memakai akun peninjau yang sudah ada. Kredensial peninjau tetap dibaca dari konfigurasi privat lokal pemilik, bukan dari dokumen ini.
2. Buka `https://rylvagreen.biz.id/index.php?route=/pages/auth/customer-register.html`. Pastikan halaman memakai backend, CAPTCHA tampil, dan versi kebijakan sesuai `__POLICY_VERSION__`.
3. Dari komputer proyek, jalankan `node tools/testing/verify-backend-staging.cjs`, dilanjutkan `node tools/testing/verify-ftp-staging.cjs` dan `node tools/testing/verify-query-navigation.cjs`. Dua perintah terakhir memeriksa situs lewat HTTPS; tidak mengunggah melalui FTP.
4. Uji registrasi, email verifikasi, login, profil dan pemulihan password pada alamat yang diizinkan pemilik. Agen belum mengirim email uji atau menyelesaikan CAPTCHA nyata.
5. Atur cron retry email tiap menit pada panel. Gunakan path absolut sebenarnya, yang dapat dilihat dengan `pwd` pada folder akun:

```sh
RYLVA_ENV_FILE=/path-akun/_rylva_green_private/releases/__RELEASE_ID__/config/.env php /path-akun/_rylva_green_private/releases/__RELEASE_ID__/bin/cron/notification-retry.php
```

`/path-akun` adalah placeholder, bukan path yang boleh disalin apa adanya. Email pertama dicoba oleh aplikasi setelah transaksi; cron memulihkan kegagalan pengiriman. Pemasangan tidak menjalankan worker atau mengirim email dengan sendirinya.

6. Atur cron audit harian memakai environment akun verifier read-only terpisah.
   `AUDIT_ANCHOR_DIRECTORY` harus berada di dalam `storage` rilis ini. Saat
   berpindah rilis, hentikan job lama dan salin jangkar tepercaya ke lokasi
   rilis baru dengan pemilik/izin yang benar sebelum memperbarui cron. Simpan
   salinan eksternal. Jangan memakai `--initialize-anchor` pada jadwal rutin.

```sh
RYLVA_ENV_FILE=/path-akun/_rylva_green_private/env/audit-verifier.env php /path-akun/_rylva_green_private/releases/__RELEASE_ID__/bin/cron/audit-chain-verify.php
```

Setelah pemasangan berhasil dan bukti disimpan, hapus ZIP dan folder ekstrak sementara lewat File Manager. Pertahankan rilis aktif serta folder backup privat. Jangan memasukkan paket privat ini ke Git atau menaruhnya pada URL unduhan publik.

## Rollback

**Rollback installer hanya memulihkan file publik, bukan database/grant.**
Setelah 0005 atau grant audit terpasang, kode lama dapat tidak kompatibel.
Tetap maintenance dan ikuti runbook cutover; jangan menjalankan rollback file
sebagai satu-satunya pemulihan migrasi.

Dari folder akun, gunakan folder paket yang masih utuh atau ekstrak kembali ZIP asli di luar folder domain:

```sh
php rylva-deploy-__RELEASE_ID__/install.php --rollback ..
```

Rollback memeriksa checksum backup dan menolak menimpa berkas publik yang telah diedit lagi setelah pemasangan. Berkas yang sebelumnya ada dipulihkan, dan berkas baru yang berasal dari paket ini dihapus secara spesifik. Rilis privat serta backup tetap disimpan. Database tidak berubah. Jangan melakukan rollback paket lama setelah memasang rilis yang lebih baru.

Jika proses terputus sebelum tahap publik dimulai, situs lama masih utuh dan rilis privat yang belum dipakai dapat tetap disimpan untuk pemeriksaan. Jangan menimpa ID rilis yang sudah ada. Jika installer melaporkan konflik atau rollback perlu diperiksa, hentikan percobaan ulang dan simpan pesan kesalahannya tanpa menyalin `.env` atau sandi.
