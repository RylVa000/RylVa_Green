# Pemasangan UAT dengan akun hosting sendiri

Rilis: `__RELEASE_ID__`. Domain: `rylvagreen.biz.id`. Profil:
`shared-account-uat`. Paket memakai PHP 8.2+, routing query dan akses peninjau.
Pemilik melaporkan lima pemeriksaan database percobaan lulus pada hosting.
Rewrite Nginx dan pemisahan akun/definer audit diasumsikan tidak tersedia.

Ini paket demo/UAT. Pencatatan audit, hash v2, transaksi, trigger, verifikasi
rantai dan autentikasi tetap aktif. Isolasi akun audit dan jangkar dari proses
web belum terpenuhi. Gate privilege produksi tetap menolak akun luas; paket ini
tidak menyatakan gate tersebut lulus. Modul bisnis yang masih pratinjau tetap
mengikuti status proyek, termasuk pembayaran sandbox.

**ZIP berisi konfigurasi rahasia.** Upload/ekstrak hanya pada
`/home/berryl/public_html/_rylva_green_private`, di luar seluruh folder domain.
Jangan membagikan ZIP, `.env`, password atau kunci provider. Konfigurasi di dalam
paket memakai akun database pemilik yang sudah diisi; tidak ada akun baru,
perubahan grant atau instalasi Nginx oleh installer.

## 1. Persiapan dan inventaris

Jika hosting sudah memiliki 0002–0005 dan jangkar valid, pembaruan tanpa migrasi dapat
memakai `update-existing-uat.sh` dari folder paket dengan argumen folder akun
dan ID rilis lama. Script memeriksa checksum sendiri, kesamaan env/migrasi,
jangkar lama serta koneksi paket; mencadangkan gateway/jangkar, mengonfirmasi
HTTP 503, memanggil installer, menyalin jangkar lama dan memverifikasi normal.
Preflight parameter membaca database tanpa mengubahnya. Installer pada jalur
pembaruan ini menunda aktivasi gateway sampai konfigurasi dua pemegang,
jangkar dan parameter rilis baru selesai diperiksa. Hasil akhir `UPDATE_UAT=OK`.
Script tidak menjalankan migrasi SQL atau --initialize-anchor. Jika gagal sesudah
maintenance, gateway yang masih dikenali dipertahankan pada HTTP 503.

Jika cron aplikasi sudah dipasang, jeda kedua job email/audit terlebih dahulu
melalui `crontab -e` dengan menambahkan `#` pada awal barisnya. Pertahankan job
lain. Updater menolak job aplikasi yang masih aktif agar pemindahan jangkar
tidak berjalan bersamaan dengan jadwal lama. Setelah pembaruan berhasil,
buat `storage/logs/cron` privat pada rilis baru, ganti jalur kedua job ke ID
rilis baru, lalu aktifkan kembali. Jangan meninggalkan job yang mengikat rilis
lama atau memasang job ganda. Kirim ulang kode diproses oleh worker tiap menit;
formulir menerima hasil antrean tanpa menunggu SMTP, sedangkan waktu penerimaan
email masih bergantung pada siklus worker dan penyedia email.

```sh
bash rylva-deploy-__RELEASE_ID__/update-existing-uat.sh /home/berryl/public_html ID_RILIS_LAMA
```

Bagian inventaris/migrasi berikut berlaku bila skema belum sesuai. Jangan
mengulang migrasi yang sudah terpasang hanya untuk mengganti aset UI.

1. Pada phpMyAdmin pilih `berryl_rylva_green`. Tempel seluruh isi
   `payload/private/deploy/hosting-self-service/preflight-hosting-uat.sql`
   pada tab SQL. Simpan hasilnya. Skrip hanya membaca.
2. `PRESENT` hanya inventaris nama objek, bukan verifikasi struktur lengkap.
   Jangan ulang migrasi yang sudah ada. Jika `PARTIAL`, berhenti dan tinjau
   objek yang sudah terpasang. Semua enam nilai `jumlahMasalah` stok harus 0
   sebelum 0004; jangan menghapus atau menggabungkan baris otomatis.
3. Tahap ini belum mengizinkan installer dijalankan. Cocokkan inventaris dan
   rencana migrasi terlebih dahulu. 0002 pernah dikonfirmasi terpasang.
4. Siapkan salinan privat file situs/rilis lama serta export database lengkap
   dengan struktur, data, trigger dan routine. Unduh backup ke komputer sendiri,
   catat checksum dan uji restore pada database terpisah. Simpan jangkar audit
   lama beserta snapshot audit di luar akses akun web.

## 2. Maintenance sebelum migrasi

1. Sepakati waktu berhenti uji dengan semua pemegang akses peninjau. Hentikan
   job aplikasi terkait; simpan `crontab -l` dan pertahankan job lain.
2. Cadangkan `rylvagreen.biz.id/index.php` ke folder privat. Ganti gateway
   tersebut dengan isi `payload/private/deploy/hosting-self-service/maintenance-gateway.php`.
   Simpan melalui File Manager/rename atomik dan periksa akses query beranda
   serta API sama-sama mendapat HTTP 503. Gateway maintenance tidak membuka
   sesi atau koneksi database.
3. Periksa jalur PHP lain yang dapat menulis langsung serta request/worker
   yang masih berjalan. Jangan migrasi selama masih ada penulis. Buat export
   final setelah penulis berhenti; backup saat trafik aktif bukan snapshot final.
4. File maintenance adalah backup publik yang akan dicatat installer baru.
   Jika aktivasi gagal, rollback file dapat kembali ke HTTP 503, bukan otomatis
   ke aplikasi lama. Tetap maintenance sampai kode/skema/env cocok.

## 3. Rantai dan migrasi dengan akun sendiri

Folder hasil ekstrak adalah `rylva-deploy-__RELEASE_ID__`. Jalankan semua
pemeriksaan dari folder paket utuh. Jangan mengedit payload karena checksum
installer memverifikasi setiap berkas.

1. Dengan PHP baru dalam paket, verifikasi seluruh rantai lama dan jangkar
   tepercaya sebelum DDL. Gunakan `tools/maintenance/check-uat-audit.php`
   seperti contoh di bawah; hasil harus `valid: true`.
2. Terapkan hanya migrasi yang belum ada, berurutan 0003, 0004, 0005 pada
   database yang benar. Semua berada di `payload/private/database/migrations/`.
   Untuk antarmuka phpMyAdmin yang dapat berpindah konteks database, gunakan
   turunan migrasi dengan schema eksplisit dari `prepare-uat-migrations.php`.
   Generator hanya membaca tiga migrasi yang ditinjau dan menolak perubahan
   SQL selain penambahan schema. Paket mandiri yang sudah disiapkan pemilik
   bernama `uat-migrations-20261127_062701_339ab190-r1.zip`.
   0005 memakai DELIMITER dan harus dijalankan utuh dengan klien yang mendukung.
   DDL tidak atomik; berhenti pada error pertama. Jangan import skema awal.
3. Untuk profil UAT ini, 0005 dibuat oleh akun pemilik dengan DEFINER bawaan
   akun tersebut. Jangan menjalankan rencana pembuatan akun/grant/locked-definer
   produksi. Akun yang membuat objek harus tetap ada dan memiliki hak operasi
   yang diperlukan. Kode layanan audit tidak diganti menjadi INSERT langsung.
4. Jalankan lagi inventaris dan pemeriksaan rantai dengan jangkar yang sama.
   Kolom/objek 0002–0005 harus tersedia, riwayat dan hash lama harus tetap sama.
   Hash v1 tidak melindungi alasan/request ID lama secara retroaktif.

Contoh dari folder hasil ekstrak (ganti jalur jangkar dengan lokasi nyata):

```sh
php payload/private/tools/maintenance/check-uat-audit.php --anchor=/lokasi-privat/jangkar-lama.json
```

Jika belum pernah ada jangkar, jalankan tanpa `--anchor` untuk memeriksa
kesinambungan internal. Hasil `anchor: absent` tidak membuktikan riwayat belum
pernah dipotong. Tinjau backup/riwayat sebelum menetapkan baseline pertama;
jangan membuat ulang jangkar yang hilang atau rusak.

## 4. Aktivasi file dan UAT

Setelah langkah sebelumnya selesai, dari folder privat jalankan:

```sh
php rylva-deploy-__RELEASE_ID__/install.php ..
```

Installer tidak mengubah database. Ia memverifikasi checksum, menyalin rilis
privat baru, mencadangkan file publik yang disentuh dan mengganti `index.php`
terakhir secara atomik. Domain lain, upload dan `.well-known` dipertahankan.
Pengujian installer lokal tidak menggantikan uji PHP-FPM/HTTPS pada hosting.

Buka `https://rylvagreen.biz.id/index.php?route=/pages/public/home.html` dan
halaman akun memakai akses peninjau. Semua link/API harus tetap melewati
routing query. Uji login, MFA, audit reader dan perubahan akun dengan akun uji.
Uji provider/email/CAPTCHA secara manual sesuai akun yang diizinkan.
Jangan membuka toko produksi atau mengaktifkan pembayaran nyata.

Jika masih perlu menutup akses setelah aktivasi, pasang kembali gateway
maintenance. Jangan mengubah versi aplikasi/DB kembali secara sepihak.
Rollback installer hanya memulihkan file publik; sesudah DDL, pemulihan harus
mengembalikan pasangan kode/skema/env yang konsisten dari backup teruji.

## 5. Jangkar dan cron setelah rilis tervalidasi

Rilis baru berada di `_rylva_green_private/releases/__RELEASE_ID__`.
Salin jangkar lama tepercaya ke `storage/audit/chain-anchor.json` rilis baru
ketika job berhenti. Pertahankan checksum, izin privat dan salinan di komputer
sendiri. Jangan memakai `--initialize-anchor` untuk jangkar yang pernah ada.

Jika baseline pertama telah ditinjau dan tidak ada jangkar sebelumnya, gunakan
`bin/cron/audit-chain-verify.php --initialize-anchor` sekali. Jalankan verifikasi
normal setelah itu. Pada profil UAT, verifier memakai env/akun DB pemilik yang
sama; ini bukan akun read-only independen dan tidak kebal terhadap proses web.

Contoh cron audit harian setelah path dan baseline tervalidasi:

```sh
RYLVA_ENV_FILE=/home/berryl/public_html/_rylva_green_private/releases/__RELEASE_ID__/config/.env /usr/bin/php /home/berryl/public_html/_rylva_green_private/releases/__RELEASE_ID__/bin/cron/audit-chain-verify.php
```

Pantau exit code/log dan simpan salinan jangkar terbaru di luar hosting.
Worker `notification-retry.php` dijadwalkan terpisah setelah pengiriman email
UAT diuji dan antrean diperiksa. Jangan mengganti seluruh crontab atau membuat
job duplikat. Aktivasi cron tetap dilakukan pemilik secara manual.
