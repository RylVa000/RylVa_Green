# Paket hosting 27 November 2026

Atas permintaan pemilik, paket baru disiapkan untuk pemasangan manual staging.
Tidak ada upload, pengiriman pesan ke administrator, eksekusi SQL hosting atau
penggantian `active-release.json`. Rilis online belum diverifikasi ulang.

**Pembaruan terbaru:** pemilik meminta menganggap kedua bantuan admin ditolak.
Persiapan kini memakai routing query dan probe akun DB sendiri untuk demo/UAT.
Lihat `deploy/hosting-self-service/README.id.md`. Skrip probe hanya membuat dan
membersihkan objek percobaan, bukan memasang migrasi atau mengganti kode situs.
Uji lokal lulus 15 pemeriksaan per engine; hasil hosting masih menunggu pemilik.
ZIP aplikasi di bawah tetap utuh dan belum disesuaikan untuk jalur UAT ini.
Instruksi grant terpisah dalam ZIP tersebut tetap berlaku bagi batch aslinya;
jangan menafsirkan probe sebagai izin mengabaikan gate privilege produksi.
Bagian permintaan bantuan guru berikut menyimpan riwayat keputusan sebelumnya.

Pemilik telah melaporkan seluruh probe DB hosting OK. Batch UAT pengganti yang
terpisah ialah [rilis 20261127_062701_339ab190](hosting-shared-account-uat-2026-11-27.md),
lulus 32 pemeriksaan paket lokal dan dilengkapi preflight hanya-baca.
Inventaris migrasi hosting belum diterima; belum ada migrasi/aktivasi baru.

Lanjutan: pemilik menjalankan tes manual dan meminta berhenti menggunakan
computer-use. [Bukti panel](hosting-panel-capabilities-2026-11-27.md) mengonfirmasi
PHP CLI/ekstensi, penolakan sudo dan hak schema tanpa GRANT OPTION. Kit permintaan
guru dipersempit setelah cron nyata, HTTPS dan SMTP TLS lulus. Guru tidak perlu
mengaktifkan ulang PHP/cron atau membuka egress yang sudah lulus.

**Arahan terbaru pemilik:** administrator adalah guru. Minta seluruh kebutuhan
server yang memang memerlukan admin, sedangkan instalasi/migrasi/environment/
cron proyek dikerjakan sendiri. Jangan menganggap hanya rewrite Nginx yang
memerlukan admin; definer/ACCOUNT LOCK/grant dan pemisahan user/ACL perlu
dikonfirmasi. Gunakan kit hasil tes
`rylva-guru-hasil-tes-20261127_022341_216d7855.zip` dan
`pesan-guru-hasil-tes-20261127_022341_216d7855.txt`. Kit server luas dan Nginx-only
sebelumnya adalah revisi terdahulu. ZIP aplikasi tidak berubah dan belum ada
pesan dikirim. Pemilik sudah mengunggah helper dan menjalankan uji cron; ini
tidak berarti ZIP aplikasi atau migrasi baru sudah dipasang.

Rilis: `20261127_022341_216d7855` dari snapshot working tree. Aplikasi tetap
memakai routing query dan akses peninjau; paket ini bukan pembukaan toko produksi.

| Artefak di `storage/reports/staging/manual/` | Kegunaan |
| --- | --- |
| `rylva-manual-deploy-20261127_022341_216d7855.zip` | Khusus pemilik, 26.514.800 byte; berisi konfigurasi rahasia, vendor, payload privat/publik, installer dan README |
| `rylva-hosting-admin-20261127_022341_216d7855.zip` | Untuk administrator, 23.459 byte; 18 berkas teknis tanpa environment/password/API key |
| `chat-admin-20261127_022341_216d7855.txt` | Pesan siap kirim yang juga ada dalam ZIP admin |
| `*.zip.sha256` | Checksum masing-masing ZIP |
| `package.json`, `tests.json`, `admin-kit.json` | Identitas rilis, bukti pengujian dan pemeriksaan paket |

SHA-256 aplikasi:
`f1af4b129da6e42c49430bbab4c4598fdf621571d840461b3839161064f3c4a5`.
SHA-256 kit administrator:
`70f9ce0c5c4e4cce9aad7bd9fe291d1a1ff3b5685abd22ecee2ba87cecce915f`.

## Isi dan pemeriksaan

Paket aplikasi memiliki 771 berkas payload/775 entri ZIP. Builder kini memasukkan
cron audit, migrasi 0002–0005, acuan struktur untuk generator, preflight, generator/
pemeriksa privilege dan runbook audit. Seluruhnya berada dalam payload privat.
SQL tidak dijalankan oleh installer; skema awal tidak boleh diimpor ulang.

Tes instalasi/rollback terisolasi PHP 8.2 lulus **27 pemeriksaan**, termasuk
keberadaan artefak migrasi/cron/privilege di luar public root. Tidak ada kueri
database, pengiriman email atau operasi remote selama tes paket. Checksum ZIP
dan semua payload diverifikasi kembali. Kit admin dibangun hanya setelah tes
terikat pada checksum ZIP aplikasi yang sama; isi kit diperiksa terhadap nilai
rahasia yang diketahui dari konfigurasi privat dan dibaca ulang dari arsip.

Kit admin menyertakan usulan identitas akun dengan database konfigurasi pemilik,
bukan password. Host/prefix akun harus dikonfirmasi administrator. SQL contoh
memakai ekstensi `.sql.txt` dan harus ditinjau/digenerasi ulang sebelum dipakai.
Contoh Nginx masih memiliki placeholder socket, belum dijalankan `nginx -t` pada
server tujuan. Template cron perlu path, jadwal/timezone dan monitor yang nyata.

## Langkah pemilik

1. Kirim kit admin dan pesan teks terlebih dahulu; ZIP aplikasi tetap privat.
2. Konfirmasi kemampuan routine/definer/ACCOUNT LOCK/grant terperinci, lokasi
   filesystem, PHP-FPM/CLI dan metode maintenance. Rewrite Nginx opsional untuk
   mode query yang disertakan; kemampuan audit database wajib dituntaskan.
3. Jadwalkan satu maintenance window untuk backup/preflight, migrasi yang belum
   terpasang, grant, pemasangan file dan penyesuaian environment runtime.
4. Upload/ekstrak ZIP aplikasi hanya pada `_rylva_green_private` di luar semua
   document root domain. Ikuti README rilis, bukan instruksi ZIP lama.
5. Sebelum membuka trafik, ubah DB_USER/DB_PASSWORD pada environment rilis baru
   ke akun runtime baru dari admin. Konfigurasi paket masih membawa akun database
   yang sebelumnya diisi pemilik. Pertahankan APP_KEY/SESSION_SECRET dan provider.
6. Buat folder runtime yang diperlukan (logs/cache/uploads) dan folder audit
   dengan pemilik/ACL yang tepat, verifikasi gate kedua akun dan rantai lama,
   pindahkan jangkar tepercaya saat cron berganti rilis, lalu lakukan UAT.
   Periksa juga OPcache/PHP-FPM sesudah pergantian gateway sesuai kebijakan host.

Installer hanya membackup/rollback file publik. Sesudah migrasi/grant, pemulihan
harus meliputi pasangan kode/skema/izin yang konsisten; jangan rollback file
lama sebagai satu-satunya tindakan. Lihat
[runbook cutover audit](../runbook/audit-hardening-and-cutover.md) dan
[pemasangan manual](../runbook/manual-file-manager-deployment.md).

## Pembangunan ulang

```powershell
php tools/maintenance/build-staging.php
php tools/maintenance/prepare-ftp-deployment.php
php tools/maintenance/build-manual-deployment.php
node tools/testing/verify-manual-deployment.cjs
php tools/maintenance/build-hosting-admin-kit.php
```

Pembangunan ulang membuat ID rilis baru. Jangan menimpa ZIP yang sudah diterbitkan
atau mengubah payload sesudah checksum dibuat.
