# ADR-007 — Persiapan UAT pada akun hosting sendiri

Tanggal: 27 November 2026, Asia/Jakarta. Status: paket/persiapan lokal;
belum ada pemasangan kode atau migrasi aplikasi baru pada hosting.

Pemilik meminta menganggap bantuan rewrite Nginx dan pemisahan akun/definer
audit ditolak. Pemilik menguji hosting secara manual dan melaporkan seluruh
hasil probe DB: OBJECTS, ROLLBACK, CHAIN_COMMIT, CLEANUP dan PROBE bernilai OK.
Ini bukti kemampuan objek percobaan dengan akun sendiri. Metadata struktur
aplikasi, rantai audit lama dan migrasi yang sudah terpasang masih perlu diperiksa.

## Keputusan terbatas untuk UAT

- Tetap gunakan routing query dan akses peninjau staging. Builder manual
  menyediakan profil eksplisit `--profile=shared-account-uat`; default tetap
  `isolated-audit`. Profil UAT mensyaratkan APP_ENV staging pada paket.
- Migrasi 0005 dan layanan audit tetap dipakai. Dalam profil ini, procedure/view/
  trigger baru dibuat oleh akun pemilik tanpa definer akun lain. Transaksi,
  serialisasi GET_LOCK dan hash v2 tidak diganti. Kode lama tidak diaktifkan
  bersama skema/izin yang tidak cocok.
- Pisahkan inventaris hanya-baca, backup, maintenance, pemeriksaan rantai,
  migrasi yang belum ada, aktivasi file dan uji aplikasi. Installer tidak
  melakukan SQL. Jangan mengulang baseline atau migrasi yang sudah ditemukan.
- Pemeriksa `check-uat-audit.php` hanya membaca dalam transaksi konsisten;
  jangkar eksplisit yang tidak ada/rusak ditolak. Tanpa jangkar, hasil ditandai
  absent dan tidak membuktikan riwayat bebas pemotongan. Pemeriksa menolak
  APP_ENV production dan tidak menggantikan pemeriksa privilege.

## Batas penerimaan

ADR-006 dan persyaratan audit produksi tetap berlaku. Akun yang memiliki DDL
dapat melewati trigger melalui perubahan struktur. Kode/env/jangkar yang dapat
diganti proses web juga belum independen. Gate privilege produksi harus tetap
menolak akun luas, meskipun rantai audit internal lolos pemeriksaan.

Rilis diberi `deploymentProfile: shared-account-uat` dan
`productionAuditIsolation: false`. Keberhasilan tes lokal/paket atau probe DB
hosting tidak menyatakan toko siap produksi. Provider, PHP-FPM, akses privat,
cron aplikasi dan modul bisnis yang masih pratinjau tetap mengikuti statusnya.

## Bukti dan kelanjutan

Uji lokal MySQL/MariaDB masing-masing 42 pemeriksaan, termasuk inventaris
sebelum/sesudah migrasi, deteksi DDL parsial, append v2 dengan akun schema,
pemeriksaan jangkar, exit code kegagalan dan larangan penggunaan pemeriksa UAT
sebagai gate produksi. Pengujian paket instalasi/rollback dilakukan terpisah
dan terikat pada checksum ZIP hasil build.

Pemilik berikutnya menjalankan `deploy/hosting-self-service/preflight-hosting-uat.sql`
melalui tab SQL phpMyAdmin. Hasil menentukan rencana migrasi; belum ada SQL
migrasi, aktivasi, perubahan grant atau pengiriman pesan yang dilakukan agen.
