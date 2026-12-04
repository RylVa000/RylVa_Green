# Google OIDC pelanggan

24 November 2026. Implementasi server dan UI tersedia lokal. Konfigurasi pemilik
tetap `enabled: false`; tidak ada login akun Google nyata, pengiriman email
nyata, bootstrap pemilik atau deployment yang dilakukan oleh tes ini.

Pembaruan 28 November: rilis 20261128_040027_3f2d8f20 sudah dipasang pemilik dan
uji staf selesai. Google masuk tahap [UAT hosting](../runbook/google-login-hosting-uat-2026-11-28.md).
Pemeriksaan ulang lokal lulus protokol 35, HTTP MySQL 48 dan browser query 18;
ini memakai provider sintetis. Pada tahap awal itu flag lokal masih nonaktif.
Pemilik kemudian mengonfirmasi Google true dan screenshot menunjukkan penautan
pelanggan lama berhasil. Sumber lokal telah diselaraskan; hambatan akun Google
baru/Error 400 kemudian dilaporkan fix dan form pendaftaran RylVa dicapai.
Pembuatan akun, logout dan login Google ulang kemudian dikonfirmasi lulus.
Koreksi UI berikutnya
memiliki 31 uji Google/profil dan 97 regresi akun lulus. [Cakupan koreksi](../coverage/google-profile-polish-2026-11-28.md).

## Alur dan batas kepercayaan

- `POST /auth/google/start` memakai sesi/CSRF pelanggan dan mengembalikan URL
  otorisasi Google dengan state, nonce serta PKCE S256. Verifier ditahan di
  sesi server. Tidak ada client secret, sandi atau token pada penyimpanan browser.
- `GET /auth/google/callback` memeriksa state yang berlaku sepuluh menit dan
  mengonsumsinya sebelum pertukaran kode. Pembatalan atau kegagalan tidak
  membuat akun. Nonce harus sama dengan permintaan asal.
- Client server hanya dapat menghubungi dua endpoint HTTPS tetap: token Google
  dan JWKS. Sertifikat diverifikasi, redirect ditolak, timeout/respons dibatasi.
  Key publik di-cache mengikuti max-age; kid baru memicu refresh. Header token
  tidak dapat memilih host, URL atau algoritme lain.
- `firebase/php-jwt` **7.2.2**, BSD-3-Clause, ditambahkan melalui Composer dan
  dikunci di `composer.lock`. `ext-openssl` menjadi kebutuhan runtime eksplisit.
  Pustaka memverifikasi RS256; aplikasi memeriksa issuer, audience/azp, expiry,
  iat, nonce, subject dan boolean email terverifikasi. `tokeninfo` tidak dipakai.
- Subject Google menjadi identitas tetap. Perubahan email Google tidak
  mengganti email akun lokal. Akun staf, akun ditangguhkan/nonaktif dan akun
  yang sedang terkunci tidak mendapat akses melalui Google.

Dasar protokol mengikuti [Google OpenID Connect](https://developers.google.com/identity/openid-connect/openid-connect),
[discovery Google](https://accounts.google.com/.well-known/openid-configuration)
dan [panduan verifikasi backend](https://developers.google.com/identity/sign-in/web/backend-auth).
Pustaka dan lisensi tersedia pada [PHP-JWT](https://github.com/googleapis/php-jwt).

## Persetujuan dan penautan

Identitas yang sudah tertaut masuk ke pelanggan aktif. Pelanggan baru
menyetujui versi kebijakan yang sedang berlaku dan memberikan nama sebelum
akun aktif tanpa sandi dibuat. Parameter email/peran dari browser diabaikan;
nilainya berasal dari token server dan peran selalu CUSTOMER.

Email yang sudah ada tidak ditautkan otomatis. `GET /auth/google/context`
menampilkan keadaan new/link/pending/conflict dari server tanpa token, nonce
atau subject. Akun lokal yang belum terverifikasi harus menyelesaikan
verifikasi RylVa terlebih dahulu. Identitas Google lain yang sudah tertaut
tidak dapat ditimpa.

`POST /auth/google/link` menerima bukti kata sandi lokal atau kode email.
Bukti kata sandi memakai batas RL-01 dan CAPTCHA setelah kegagalan pertama.
Kode purpose `TAUTAN_AKUN_GOOGLE` diikat dengan HMAC ke subject dan flow sesi,
berlaku maksimal sepuluh menit, lima kesalahan, jeda kirim ulang 60 detik,
lima pengiriman/akun/jam dan sepuluh/IP/jam. Pembatalan kode disimpan, termasuk
saat halaman dimuat ulang. Pengiriman ulang membuat bukti baru.

Pembuatan/penautan memakai transaksi dan constraint unik baseline. Bukti kode
dikonsumsi dalam transaksi yang sama dengan identitas baru. N-17 diantrekan
sekali per identitas yang berhasil tertaut; isi kode/body email terenkripsi
sampai dikirim. Sesi diregenerasi saat login dan hanya kanal pelanggan yang
dipakai. Tidak ada migrasi skema baru atau akses Google pada kanal staf.

## UI dan pemulihan

UI memakai shell/artwork botani, logo, field, CAPTCHA dan pola OTP autentikasi
yang sudah tersedia. Nama memiliki label/placeholder; persetujuan wajib dan
tautan kebijakan dapat dibuka. Enam digit diperiksa otomatis, pesan salah
hanya satu dan input tetap dapat diperbaiki. Gangguan offline mempertahankan
kode dan menawarkan retry. Kirim ulang berupa tindakan teks dengan countdown.
Kode terkunci/kedaluwarsa memerlukan kirim ulang; pembatalan kembali ke login.
Route logis dan tujuan kembali pelanggan dibatasi, termasuk pada hosting
tanpa rewrite melalui `index.php?route=...`.

## Bukti pengujian dan UAT tersisa

- `verify-google-oidc.php`: 35 pemeriksaan token RSA, claim, replay, state,
  nonce, PKCE, rotasi key, pembatalan, URL kembali dan kegagalan provider.
- `verify-google-http.cjs`: 48 pemeriksaan pada masing-masing MySQL/MariaDB,
  termasuk consent, batas peran, identitas stabil, proof, kode terkunci,
  pemulihan resend, konflik, N-17 dan bukti database.
- `verify-google-browser.cjs`: routing query, form/consent, OTP otomatis,
  kode salah, ikon sandi, offline/retry, pembatalan, overflow desktop/mobile
  serta exception. Jumlah akhir mengikuti laporan
  `storage/reports/foundation/google-browser/tests.json`; screenshot berada
  pada direktori yang sama dan diperiksa visual.
- Composer platform requirements/audit sudah dijalankan pada PHP 8.2.36;
  hasil tanpa advisori tidak berarti aplikasi sudah lolos audit keamanan lengkap.

Fixture memakai key RSA, akun, alamat email dan transport sintetis di database
uji terisolasi. Akses jaringan Google pada browser diintersep fixture;
key privat pemilik tidak digunakan. Ini bukan bukti OAuth client sudah
diterima Google. Setelah batch hosting dipasang, UAT harus membuktikan redirect
URI, consent/test users, CAPTCHA hostname, email proof, pembatalan dan login
ulang menggunakan akun Google nyata. Flag baru diaktifkan pada konfigurasi
rilis yang memang diperuntukkan bagi UAT tersebut.
