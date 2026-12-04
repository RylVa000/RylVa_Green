# Login Google pelanggan pada hosting

28 November 2026, Asia/Jakarta. Rilis aktif yang telah diterima pemilik:
`20261128_040027_3f2d8f20`. Aktivasi dan kedua login MFA staf, identitas lintas
menu serta logout profil lulus menurut pemilik. Lanjutkan memakai akun Google
CUSTOMER lain, sebab Google tidak membuka kanal Admin/SuperAdmin.

Handler, tombol dan alur penautan sudah ada dalam rilis ini. Aktivasi awal tidak
memerlukan ZIP, migrasi atau konfigurasi Nginx baru. Pemilik kemudian mengonfirmasi
flag Google true dan penautan pelanggan lama terlihat berhasil pada screenshot.
Akun Google baru sempat menemui Error 400; pemilik kemudian menyatakan fix dan
mencapai form pendaftaran RylVa. Pembuatan akun, logout ke login dan login
Google ulang kemudian juga dikonfirmasi lulus oleh pemilik.
Sumber lokal sudah diselaraskan true. Agen tidak mengoperasikan hosting.

Koreksi UI berikutnya tersedia pada [panduan update](google-profile-ui-update-2026-11-28.md).
Langkah aktivasi di bawah disimpan sebagai riwayat; tidak perlu mengaktifkan ulang
flag yang telah true atau mengganti client/secret tanpa diagnosis.

## 1. Periksa rilis aktif tanpa menampilkan key

Jalankan pada terminal hosting. Hasil hanya boolean; jangan mencetak seluruh
`.env` atau respons `/auth/config`, karena yang terakhir juga membawa token CSRF.

```bash
cd /home/berryl/public_html/_rylva_green_private/releases/20261128_040027_3f2d8f20 && /usr/bin/php <<'PHP'
<?php
declare(strict_types=1);

require getcwd() . '/vendor/autoload.php';

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Config\IntegrationConfiguration;
use RylvaGreen\Infrastructure\Security\PolicyRelease;

AppConfig::boot(getcwd() . '/config/.env');
$settings = IntegrationConfiguration::fromEnvironment();
$google = $settings['google'];
$expectedCallback = 'https://rylvagreen.biz.id/index.php?route=%2Fauth%2Fgoogle%2Fcallback';

echo json_encode([
  'configurationValid' => true,
  'backendEnabled' => AppConfig::boolean('BACKEND_ENABLED'),
  'googleEnabled' => $google['enabled'],
  'clientIdPresent' => $google['clientId'] !== '',
  'clientSecretPresent' => $google['clientSecret'] !== '',
  'callbackMatches' => $google['redirectUri'] === $expectedCallback,
  'policyPresent' => PolicyRelease::activeVersion(
    getcwd(),
    AppConfig::get('POLICY_VERSION', '')
  ) !== '',
], JSON_THROW_ON_ERROR) . PHP_EOL;
PHP
```

Harapan semua `true`, kecuali `googleEnabled` yang boleh masih `false`.
Ini memeriksa konfigurasi, bukan menguji penerimaan client secret oleh Google.
Jika ada error/nilai lain, selesaikan temuan itu sebelum mengaktifkan fitur.
Jangan menimpa konfigurasi dengan nilai contoh.

## 2. Periksa Google Console

Buka [Google Auth Platform — Clients](https://console.cloud.google.com/auth/clients)
dan pilih Web application yang client ID-nya sama dengan konfigurasi privat.
Pakai client yang sudah ada. Tambahkan atau pastikan Authorized redirect URI
berikut sama persis; pertahankan URI lain yang masih dipakai:

```text
https://rylvagreen.biz.id/index.php?route=%2Fauth%2Fgoogle%2Fcallback
```

Google mewajibkan kecocokan redirect URI. Aplikasi meminta `openid email profile`;
scope itu sudah ditetapkan kode, tanpa tambahan akses Gmail/Drive. Alur ini
memakai redirect server, sehingga tidak perlu mengaktifkan popup/One Tap.
Lihat [protokol Google](https://developers.google.com/identity/openid-connect/openid-connect).

Periksa Audience sesuai pengguna yang akan diuji. External dapat dipakai akun
Google di luar organisasi; Internal membatasi anggota organisasi. Mode Testing
memiliki pengecualian daftar test users untuk scope identitas dasar tersebut;
kebijakan Workspace atau pembatasan akun tetap dapat berlaku. Tidak perlu
mengubah menjadi In production untuk sekadar uji ini.
[Aturan Audience](https://support.google.com/cloud/answer/15549945?hl=en).

Gate peninjauan hosting tetap dipertahankan. Publikasi/peninjauan branding Google
adalah tahap lain bila Google memintanya, bukan kelulusan otomatis dari uji ini.

## 3. Aktifkan flag pada konfigurasi privat

Sesudah pemeriksaan sebelumnya lulus, tetap di direktori rilis aktif:

```bash
umask 077
cp -p config/.env "config/.env.before-google-$(date -u +%Y%m%d_%H%M%S)"
nano config/.env
```

Ubah hanya assignment berikut:

```dotenv
GOOGLE_ENABLED="true"
```

Simpan Ctrl+O, Enter, Ctrl+X. Jangan mengganti client secret, APP_KEY, sesi,
SMTP, MFA, pembayaran atau kurir. Jalankan ulang pemeriksaan langkah 1;
`googleEnabled` sekarang harus `true`. Bila ada variabel lingkungan proses yang
menimpa nilai file, selesaikan perbedaan itu sebelum melanjutkan.

Sampaikan perubahan flag agar `config/integrations.local.json` diselaraskan
sebelum build berikutnya. Berkas itu bukan pembaca runtime hosting. Updater
memang menolak `.env` rilis lama/baru yang berbeda; jangan melewati penjagaannya.

## 4. Uji login pelanggan

Buka [login pelanggan](https://rylvagreen.biz.id/index.php?route=%2Fpages%2Fauth%2Fcustomer-login.html)
dan Ctrl+F5. Pakai sesi pelanggan yang sudah logout.

1. Pastikan tombol Google tersedia. Pilih akun Google yang dikuasai penguji,
   terpisah dari dua alamat SuperAdmin.
2. Jika email sudah menjadi CUSTOMER aktif, buktikan kepemilikan dengan sandi
   lokal atau kode email sesuai layar. Email yang sama tidak langsung ditautkan.
3. Jika belum terdaftar, periksa nama, setujui kebijakan dan selesaikan CAPTCHA.
   Harapan masuk halaman akun sebagai pelanggan.
4. Logout lalu login Google lagi. Akun yang sama harus dipakai kembali.
5. Uji juga pembatalan sebelum persetujuan; jangan memberi akses akun saat batal.
6. Setelah logout, membuka halaman akun harus kembali meminta login.

Catat GOOGLE-01–04 pada [tes manual](../testing/manual-hosting-uat.md), termasuk
kasus pelanggan baru dan penautan pelanggan lama bila keduanya tersedia.
Jangan menandai keduanya lulus hanya dari satu kasus. Kode email penautan
diproses worker akun yang sudah berjalan setiap menit.

Kirim status singkat atau nama error seperti `redirect_uri_mismatch` atau
`invalid_client`. Jangan mengirim URL callback lengkap, code/state, sandi,
cookie atau client secret. Error dari Google Console diselesaikan pada client
yang sesuai; tidak memerlukan perubahan Nginx.

## 5. Jika perlu menonaktifkan

Pada `.env` aktif, ubah hanya `GOOGLE_ENABLED="false"`, kemudian periksa ulang.
Login sandi pelanggan dan login MFA staf tetap tersedia. Jangan mengembalikan
seluruh `.env` dari backup bila ada perubahan lain sesudahnya.

## Bukti lokal

Pemeriksaan ulang 28 November: protokol OIDC 35, HTTP MySQL 48 dan browser/query
18 lulus memakai key RSA, akun dan provider sintetis. Tidak ada email nyata,
akun Google nyata atau database hosting yang dipakai oleh tes. Keberadaan
client ID/secret lokal dan callback yang cocok bukan bukti kredensial valid.

- [Protokol](../../storage/reports/google-oidc-contract.json)
- [HTTP](../../storage/reports/foundation/google-http-mysql.json)
- [Browser](../../storage/reports/foundation/google-browser/tests.json)
