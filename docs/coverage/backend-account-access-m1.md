# Lanjutan backend akun dan persiapan layanan

23 November 2026. Permintaan mencakup integrasi seluruh modul berikutnya,
dengan informasi prasyarat terlebih dahulu. Pekerjaan ini belum menandai M1,
M2 atau transaksi produksi selesai. Deployment tetap ditunda untuk satu batch.

Delta 28 November: pengaturan sistem terhubung lokal dengan register 46,
operasional editable 28, reauth/MFA dan audit atomik. Batas alamat kini membaca
P-26 (baseline 5). Masing-masing engine lulus layanan 42, CLI 3 dan browser 29;
regresi akun/query 97 serta Google/query 31 lulus. Profil/keamanan staf kemudian
diimplementasikan dengan edit nama/nomor, sandi, pencabutan sesi dan aktivitas
nyata; [cakupan terbaru](staff-profile-security-m1-2026-11-28.md).
Google nyata sudah diterima untuk jalur yang dilaporkan pemilik;
catatan flag nonaktif di snapshot awal di bawah bersifat historis.
[Cakupan parameter](system-parameters-m1-2026-11-28.md),
[peta milestone](milestone-status-2026-11-28.md). Hosting tetap 040027;
paket UI 045552 tidak perlu dipasang terpisah, menunggu paket gabungan.

Lanjutan 27 November: [penguatan audit berversi dan privilege](audit-hardening-m1-2026-11-27.md)
tersedia lokal, termasuk gateway atomik pada transaksi bisnis dan jangkar cron
yang tidak diinisialisasi ulang otomatis. Migrasi/grant/UAT hosting masih terpisah.

## Keputusan pemilik

- Pembayaran: Midtrans Sandbox. Produksi tetap nonaktif.
- Kurir: simulasi lokal Rp0. Tidak membuat panggilan API ongkir berbayar.
- Pemilik menyiapkan Midtrans dahulu; Google menyusul. Field key baru ada pada
  `config/integrations.local.json`, yang dikecualikan dari Git. Tidak ada key
  yang dicetak atau dipindahkan ke frontend.
- SMTP, Turnstile dan kunci aplikasi yang sudah terisi dipertahankan. Pemeriksa
  kelengkapan tidak mengklaim validasi provider dan tidak menghubungi jaringan.
- Prasyarat, sumber harga resmi dan petunjuk pengisian ada di
  [runbook layanan](../runbook/service-setup.md).

## Implementasi yang tersedia secara lokal

| Area | Perilaku server dan UI |
| --- | --- |
| Login staf | UI memakai cookie/CSRF kanal staf tersendiri; kredensial menghasilkan tahap MFA, bukan akses akun. Config yang diminta serentak menggunakan satu permintaan. Nama/peran pada hasil login berasal dari server. Logout mencabut sesi. |
| TOTP dan kode cadangan | Counter TOTP tidak dapat dipakai ulang. SuperAdmin dapat memakai kode cadangan berentropi 80 bit yang hanya disimpan sebagai hash; kode dikonsumsi di dalam transaksi dengan kunci baris. Admin tidak mendapat akses ini. |
| Undangan dan aktivasi | Endpoint undangan hanya menerima SuperAdmin yang sudah melewati MFA dan membuktikan kata sandi saat ini. Akun baru selalu Admin, tanpa sandi awal. Token HMAC berlaku 24 jam. Kata sandi dan kunci pendaftaran ditahan di sesi server sampai TOTP benar; rahasia MFA terenkripsi. Lima kode salah membatalkan token. Token aktivasi dibersihkan dari URL dan tidak dapat dipakai ulang. |
| Enrollment SuperAdmin | CLI bootstrap atomik membuat tepat dua pemilik bernama tanpa sandi bawaan. Mode default hanya memeriksa. Penguncian database mencegah dua bootstrap bersamaan; email yang sudah digunakan tidak dinaikkan perannya. Kirim ulang hanya untuk pemilik awal yang belum aktif; akun aktif tidak diubah. Sepuluh kode cadangan muncul sekali setelah aktivasi MFA. Endpoint undangan Admin tidak dapat meningkatkan peran. |
| Buku alamat | Tambah/ubah, alamat utama, hapus lunak, maksimal lima alamat aktif. Semua mutasi mengunci pemilik dan memeriksa versi profil; alamat milik akun lain tidak dapat diakses. Alamat manual berfungsi tanpa key Maps. Snapshot alamat pesanan lama tidak ditulis ulang. |
| Perubahan email | Reautentikasi, OTP email baru, jeda 60 detik, lima pengiriman/jam per akun dan sepuluh/IP, kedaluwarsa sepuluh menit dan lima kesalahan. Email lama tetap dipakai sebelum verifikasi, N-17 dikirim ke email lama setelah berhasil, sesi lain dicabut. Konflik email dan versi tidak menimpa data. |
| Status pengiriman OTP | `sent` berarti sudah dikirim; `deliveryStatus` memisahkan antrean, terkirim, retry dan gagal. `verificationAvailable` membolehkan kode yang diterima setelah respons PHP-FPM selesai tanpa perlu memuat ulang. Gangguan provider tidak dinyatakan sebagai pengiriman berhasil. |
| Google OIDC | Authorization code dengan state, nonce dan PKCE; token RSA diverifikasi melalui pustaka JWT dan key publik Google. Pelanggan baru wajib persetujuan kebijakan; email yang cocok dengan akun lokal wajib bukti kata sandi atau kode email. Staf/akun nonaktif ditolak. UI OTP otomatis, retry/offline, CAPTCHA dan routing query diuji lokal. Flag Google tetap nonaktif dan UAT provider nyata belum dilakukan. |

Implementasi memakai tabel dan kolom baseline/delta 0002 yang sudah tersedia;
tidak ada migrasi baru pada penambahan akun ini. Katalog notifikasi N-01 dipakai
untuk verifikasi/aktivasi email, N-17 untuk pemberitahuan keamanan. Token dan
kode mentah tidak menjadi kolom kode verifikasi; body email berada di outbox
terenkripsi sampai pengiriman selesai.

## Bukti pemeriksaan

- `verify-service-readiness.cjs`: sembilan pemeriksaan, termasuk konfigurasi
  rusak, callback dengan kredensial, pemisahan sandbox, larangan biaya kurir dan
  ketiadaan nilai rahasia pada laporan.
- `verify-auth-http.cjs`: transaksi nyata pada MySQL dan MariaDB terisolasi;
  laporan pada `storage/reports/foundation/auth-http-*.json`. Jumlah akhir
  mengikuti laporan terbaru, bukan jumlah snapshot lama.
- `verify-auth-browser.cjs --query`: formulir staf, enrollment, kode cadangan,
  logout, alamat manual, reload, salah OTP dan perubahan email diuji melalui
  server PHP dengan routing query. Pengiriman email dan CAPTCHA hanya memakai
  adapter pengujian lokal; bukan bukti UAT provider nyata.
- Review gambar backend pada
  `storage/reports/foundation/auth-browser/query/`: `staff-authenticated.png`,
  `account-address-live.png` dan `account-email-live.png`.
- Lint PHP dan sintaks JavaScript dijalankan. Tidak ada push atau run CI remote.
- Pembaruan 24 November: pemetaan konfigurasi privat memiliki 24 pemeriksaan
  tanpa jaringan. Bootstrap lulus 28 pemeriksaan pada masing-masing
  MySQL/MariaDB terisolasi, termasuk
  rollback, penguncian koneksi bersamaan, token sekali pakai, pengiriman ulang
  pemilik yang tertunda serta aktivasi kedua pemilik. Jumlah akhir mengikuti
  laporan `foundation/staff-bootstrap-*.json`. Regresi akun lulus 145
  pemeriksaan pada masing-masing engine. Lint lulus untuk 212 berkas PHP.
  Regresi rancangan akses/katalog lulus 101 pemeriksaan dan 54 screenshot;
  gambar desktop MFA serta mobile kode cadangan diperiksa kembali.
- Midtrans native Sandbox menerima Server Key dan membuat satu sesi Snap uji
  Rp1.000; tidak ada pembayaran atau uang berpindah. Client Key dan Signature
  Secret Key masih belum tervalidasi provider. Laporan terpisah:
  `storage/reports/midtrans-sandbox-live.json`.

## Pekerjaan yang tetap terbuka

- Pelaksanaan bootstrap pada hosting untuk dua pemegang yang sudah divalidasi,
  antarmuka pengelolaan undangan, reset MFA dengan
  verifikasi identitas/persetujuan kedua, serta audit append-only berantai.
  Log peristiwa keamanan yang ditambahkan bukan pengganti audit tersebut.
- UAT Google OIDC dengan akun Google nyata, pemrosesan penghapusan/anonimisasi
  akun dan pengujian SMTP/Turnstile pada batch hosting. Implementasi serta
  bukti lokal Google berada pada [catatan OIDC](../architecture/google-oidc.md).
- Katalog/stok dari database yang sama, transaksi stok atomik, keranjang,
  checkout, pesanan dan pemrosesan webhook/refund aplikasi. Adapter Midtrans
  Sandbox sudah dibuat dan memiliki 33 pemeriksaan kontrak tanpa jaringan;
  [rincian](../architecture/midtrans-sandbox.md). Konfigurasi key terisi dan
  pembuatan Snap Sandbox teruji; UAT checkout/webhook aplikasi belum tersedia.
- Data toko nyata, lokasi/area pengiriman dan key
  provider yang diperlukan belum menjadi data operasional terverifikasi.
- Tidak ada akun produksi, email nyata, penautan Google, pembayaran, perubahan
  inventaris nyata atau deployment yang dilakukan oleh tes lokal ini.

## Pembaruan 26 November 2026 — siklus akun dan sambungan UI

UI staf sekarang memakai API server untuk undangan, penonaktifan, aktivasi
kembali dan reset MFA. Pemulihan SuperAdmin dua akun mengikuti keputusan
pemilik [ADR-005](../adr/ADR-005-two-owner-superadmin-recovery.md). Pengajuan
penghapusan serta pemrosesan anonimisasi pelanggan tersedia lokal dengan
migrasi 0003. Audit memeriksa seluruh rantai sekalipun jangkar dipakai.

Laporan terbaru dan pemetaan pasal ada pada
[review spesifikasi 26 November](account-lifecycle-and-stock-review-2026-11-26.md).
Catatan 24 November di bawah adalah riwayat status awal dan telah dilanjutkan
oleh implementasi/pengujian tersebut. M1 produksi tetap terbuka untuk hak akses
database audit, kelengkapan peristiwa audit, UAT provider dan konfigurasi hosting.

## Riwayat 24 November 2026 — fondasi audit berantai

`AuditLogService` dan `AuditChainVerifier` (`src/Domain/Audit/Services/`) serta
`bin/cron/audit-chain-verify.php` kini berisi implementasi. Rantai hash tetap dihitung
oleh trigger `trg_log_audit_sebelum_insert`; layanan menyerialkan penulis dengan
`GET_LOCK` yang dipegang sampai commit, karena trigger tidak melihat baris transaksi
lain yang belum commit. Pemeriksa PHP memakai rumus trigger yang sama dan jangkar
`storage/audit/chain-anchor.json` untuk mendeteksi pemotongan ekor.

**Status bukti:** berkas dan tes (`tests/integration/audit-chain.php`, runner
`tools/testing/verify-audit-chain.cjs`) ditulis tanpa lingkungan PHP/DB sehingga
**belum pernah dijalankan atau di-lint**. Jangan dihitung sebagai bukti sebelum
`node tools/testing/verify-audit-chain.cjs mysql` dan `... mariadb` lulus. Belum ada
alur bisnis yang memanggil layanan ini; log peristiwa keamanan tetap berjalan terpisah.

**Pembaruan lanjutan:** `verify-audit-chain.cjs mysql` dilaporkan lulus 29 pemeriksaan
(MariaDB belum dijalankan). `StaffManagementService` (daftar staf, kirim ulang dan batalkan
undangan, nonaktifkan, aktifkan kembali, reset MFA Admin) dan audit pada `invite()` kini
ditulis dengan tes `tests/integration/staff-management.php` (runner
`tools/testing/verify-staff-management.cjs`). Keduanya lulus di MariaDB (34 pemeriksaan;
`verify-staff-bootstrap` 28 pemeriksaan); hasil MySQL belum dilaporkan. Reset MFA Admin sengaja menghapus
kata sandi dan MFA lalu memakai ulang tautan aktivasi 24 jam; reset MFA SuperAdmin dua
pihak belum dibangun karena penyetuju kedua (D-18) belum ditetapkan.

**Antarmuka HTTP (belum dijalankan):** `StaffUserManagementController` melayani
`GET /api/staff/accounts` dan `POST /api/staff/accounts/{resend-invitation, revoke-invitation,
deactivate, reactivate, reset-mfa}` untuk sesi STAF SuperAdmin ber-MFA, dengan CSRF, batas
8 KB, dan batas 30 perubahan per jam. Rute terdaftar di `config/routes.php` dan
`tests/fixtures/auth-router.php`; uji end-to-end `tools/testing/verify-staff-management-http.cjs`
(perintah kontrol `audit-summary` di `tests/fixtures/auth-control.php`) menunggu dijalankan.
Belum ada UI yang memanggil endpoint ini.

ZIP manual sebelumnya tidak memuat penambahan backend ini. Paket harus dibangun
dan diverifikasi ulang saat batch deployment diminta.
