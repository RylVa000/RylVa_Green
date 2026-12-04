# Paket UAT hosting dengan akun sendiri

**Aktivasi pemilik berhasil:** installer melaporkan rilis
20261127_062701_339ab190 terpasang dan backup publik tersimpan. Jangkar pertama
dibuat dengan valid true/checked 0/anchor absent, lalu verifikasi normal valid
true/checked 0/anchor used. Bukti terminal disimpan sebagai laporan ringkas
hosting-owner-installation.json. Agen tidak melakukan deployment remote.
Pemeriksaan halaman melalui PHP-FPM/HTTPS masih menunggu pemilik; cron
terjadwal, UAT login/MFA dan AUTH email belum dilaporkan. Flag deployed:false
dalam laporan builder tetap menjelaskan proses build lokal, bukan status
instalasi pemilik yang kini sudah berhasil.

**Pemeriksaan PHP pemilik lulus:** JSON readOnly/valid true, checked 0,
lastId/reason/brokenAtId NULL, anchor absent, productionAuditIsolation false.
Pencarian chain-anchor.json di folder releases tidak menghasilkan baris.
Rantai kosong sekarang terbukti terbaca melalui PDO dengan env payload paket.
Aktivasi installer, jangkar pertama dan verifikasi normal menjadi langkah
berikutnya; belum ada laporan pelaksanaan ketiganya atau perubahan gateway baru.

**Postflight pemilik:** metadata migrasi 0002–0005 seluruhnya PRESENT dengan
jumlah objek 4/1/9/5; enam jumlahMasalah stok tetap 0. Audit masih kosong dengan
ketiga nilai ID/hash NULL. Tiga trigger, audit_append dan vw_log_audit memakai
definer berryl_rylva_green@localhost; procedure/view bertipe DEFINER.
Migrasi telah dijalankan pemilik, tanpa eksekusi SQL hosting oleh agen.
Rilis PHP belum diaktifkan. Pemeriksaan read-only PDO/rantai melalui paket dan
inventaris jangkar lama menjadi tahap berikutnya sebelum aktivasi.

**Tahap migrasi:** pemilik telah melaporkan export backup dan mengonfirmasi HTTP
503. Paket `uat-migrations-20261127_062701_339ab190-r1.zip` disiapkan offline,
SHA-256 `4ffd4168f75481bcdf7d381bf7152fcd3e65cf1acb62470e991df20b9f33eae5`.
SQL 0003–0005 memakai schema eksplisit dan DEFINER bawaan akun pemilik.
Generator membandingkan statement sumber/turunan setelah melepas qualification
dan menolak perubahan logika. Uji lokal terbaru 49 pemeriksaan per engine;
ketiga turunan berjalan dengan information_schema aktif, termasuk verifikasi
hash v2 setelah append nyata pada fixture. Paket memuat preflight r2 dan README,
tanpa environment/password. ZIP aplikasi tetap utuh. Belum ada laporan migrasi
hosting dijalankan atau aktivasi kode baru; HTTP 503 harus dipertahankan.

**Hasil preflight hosting telah diterima dari screenshot pemilik:** 0002
PRESENT 4/4; 0003, 0004, 0005 MISSING. Semua enam hitungan masalah stok 0.
Tiga trigger audit lama memakai definer akun pemilik. auditEntries 0 serta
lastAuditId/lastAuditHash NULL. Backup final dan HTTP 503 maintenance belum
dilaporkan; migrasi dan aktivasi baru belum dilakukan. Bukti ringkas ada di
`storage/reports/staging/manual/hosting-preflight-owner.json`.

**Koreksi preflight:** pemilik melaporkan #1109 Unknown table stok_varian_produk
in information_schema. Kueri tanpa schema direproduksi gagal dengan error yang
sama ketika information_schema aktif. Versi sumber diperbaiki menjadi r2:
nama tabel bisnis dan filter metadata memakai schema eksplisit. Lima SELECT
diuji satu per satu pada koneksi baru dengan information_schema aktif, juga
tanpa database default. Uji lokal terbaru masing-masing 48 pemeriksaan lulus.

Gunakan `preflight-hosting-uat-20261127_062701_339ab190-r2.sql` sebagai pengganti
SQL mandiri/SQL preflight di dalam ZIP rilis di bawah, sebelum dan sesudah DDL.
ZIP dan SQL r1 yang sudah diserahkan dipertahankan utuh. Ralat ini hanya kueri
pemeriksaan, tidak mengganti migrasi/installer atau mengubah data hosting.
Hasil inventaris hosting belum diterima; kode/DB baru belum diaktifkan.

Pemilik meminta menganggap bantuan rewrite Nginx dan pemisahan akun/definer
audit ditolak, lalu melaporkan lima status probe DB hosting seluruhnya OK.
Ini bukti manual pemilik. Agen tidak menjalankan SQL, mengunggah file,
mengaktifkan kode, mengirim email atau mengirim pesan pada hosting.

## Paket baru

Rilis `20261127_062701_339ab190`, profil `shared-account-uat`, routing query,
APP_ENV staging dan akses peninjau. Paket disiapkan dengan konfigurasi privat
pemilik yang ada; tidak ada perubahan kredensial atau grant. ADR-007 mencatat
batas penerimaan UAT. Gate privilege produksi tetap tidak dilonggarkan.

| Artefak di `storage/reports/staging/manual/` | Fungsi |
| --- | --- |
| `rylva-manual-deploy-20261127_062701_339ab190.zip` | ZIP privat pemilik, 26.540.217 byte, 787 payload/791 entri; berisi .env, vendor, installer dan petunjuk UAT |
| `preflight-hosting-uat-20261127_062701_339ab190.sql` | Salinan hanya-baca yang checksum-nya sama dengan payload ZIP; untuk tab SQL phpMyAdmin |
| `package.json`, `tests.json` | Identitas paket terbaru dan 32 pemeriksaan yang terikat pada SHA-256 ZIP tersebut |
| `hosting-owner-probe.json` | Bukti status probe berdasarkan laporan pemilik; inventaris/migrasi aplikasi masih pending |

SHA-256 ZIP:
`5808dbf23ed745f637d38ad7177d4587fb32ecaa65f0066c874006232311e4f2`.
SHA-256 preflight:
`56b433740424717bf1cf0692509089d5deef4bdf2354eb7c3d09df1fec60b458`.

ZIP lama tidak ditimpa. `package-20261127_022341_216d7855.json` dan
`tests-20261127_022341_216d7855.json` mempertahankan bukti batch lama sebelum
laporan latest diperbarui. Kit guru sebelumnya tetap historis dan tidak
diperlukan untuk jalur UAT ini.

## Perubahan dan validasi

Builder manual menerima profil eksplisit; default tetap isolated-audit.
Profil UAT memakai README sendiri dan menolak environment selain staging.
Manifest/laporan menyatakan `productionAuditIsolation: false`. Builder kit
administrator menolak profil UAT agar tidak menerbitkan permintaan akun
terpisah untuk paket tersebut.

Paket menyertakan inventaris hanya-baca status 0002–0005, enam hitungan temuan
stok, metadata definer dan jumlah/ekor audit. PRESENT hanya menyatakan objek
metadata ditemukan. PARTIAL memerlukan pemeriksaan sebelum DDL berikutnya.
Pemeriksa rantai UAT menggunakan transaksi konsisten read-only, menjaga arti
jangkar eksplisit serta menolak environment production. Gateway maintenance
mandiri tidak membuka sesi/DB dan mengembalikan HTTP 503 untuk halaman/API.

MySQL dan MariaDB masing-masing lulus **42 pemeriksaan lokal**: probe dasar,
inventaris sebelum/sesudah migrasi, DDL parsial, seluruh migrasi dengan akun
schema sendiri, hash v2 nyata, jangkar cocok/tidak cocok/hilang, exit code dan
pemeriksaan tanpa penulisan. Fixture dan akun lokal percobaan dibersihkan.

ZIP lulus **32 pemeriksaan instalasi/rollback lokal**, termasuk routing query,
autentikasi peninjau, metadata/aset, kerahasiaan konfigurasi, pengawetan domain
lain/upload/ACME, korupsi payload, konflik rollback, profil UAT dan HTTP 503
GET/POST/HEAD maintenance. Tidak ada kueri DB atau operasi remote pada tes ZIP.

## Langkah berikutnya

Pemilik menjalankan preflight hanya-baca pada phpMyAdmin dan mengirim empat
baris status migrasi, enam nilai jumlahMasalah serta jumlah audit. Belum ada
hasil inventaris hosting terbaru. Jangan memberikan perintah migrasi atau
aktivasi sebelum menilai hasil, backup dan penghentian penulis.

ZIP boleh diunggah/diekstrak pada folder privat untuk persiapan. Installer belum
dijalankan. Urutan berikutnya mengikuti README paket: backup teruji, maintenance,
verifikasi rantai/jangkar, hanya migrasi yang belum ada, pengecekan ulang,
aktivasi file, UAT provider dan penjadwalan worker. SQL tidak dijalankan
otomatis. Pemulihan setelah DDL memerlukan pasangan kode/skema/env yang sesuai;
rollback file saja tidak memulihkan database.
