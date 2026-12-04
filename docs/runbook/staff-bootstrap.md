# Dua SuperAdmin awal

Pembaruan 27 November 2026: alur pelanggan dan tiga pemeriksaan keamanan akun
telah lulus menurut pemilik. Berikutnya pemeriksaan hosting MFA-01; bootstrap
hosting belum dilaporkan dilakukan. Konfigurasi pemegang lokal kembali lulus
--check-owners: dua pemegang, alamat berbeda, tanpa DB/jaringan/pengiriman.
File privat ini tidak ikut ZIP; gunakan rilis yang benar-benar aktif ketika
menempatkannya pada hosting. Hasil manual dicatat di
[panduan tes](../testing/manual-hosting-uat.md). Hasil hosting terbaru pada rilis
20261127_131630_65b3ca3d menunjukkan configurationValid true, ownerCount 2,
existingSuperAdmins 0 dan initialBootstrapAvailable false: setidaknya satu
alamat pemegang sudah digunakan akun lain. Diagnosis selanjutnya menunjukkan
kedua slot adalah CUSTOMER AKTIF. Ini hasil sebelum konversi. Pemilik kemudian
melaporkan konversi kedua akun berhasil, audit valid checked 2/lastId 2/anchor
used, dan worker memproses dua undangan. Kedua akun kemudian dikonfirmasi
sudah aktif. Berikutnya MFA-03 login staf dengan sandi/TOTP dan pembacaan audit.

**Keputusan terbaru pemilik:** gunakan kedua akun yang sekarang dan siapkan
konversi ke SuperAdmin. Ikuti [runbook konversi khusus](initial-superadmin-conversion.md)
sesuai [ADR-008](../adr/ADR-008-initial-superadmin-customer-conversion.md).
Konfigurasi email tidak perlu diganti. Langkah bootstrap biasa berikut tetap
berlaku untuk dua alamat yang belum terdaftar, bukan untuk kasus konversi ini.

Catatan implementasi awal 24 November 2026. Memenuhi kebutuhan dua pemegang akun D-18/13.2 tanpa
meninggalkan sandi bawaan. Prosedur hanya melalui CLI; tidak ada endpoint web
yang dapat membuat SuperAdmin. Hosting memakai konversi khusus di atas;
bootstrap normal tidak dijalankan untuk mengubah kedua akun yang sudah ada.

Konfigurasi pemilik telah diisi dan diperiksa lokal pada 24 November 2026:
tepat dua nama/email valid dengan alamat berbeda. Identitas tidak dicetak pada
laporan. Ini belum membuat akun atau mengirim undangan.

## Pemeriksaan awal pada hosting

Jalankan blok hanya baca berikut melalui Web Terminal. Blok ini membaca ID
gateway aktif, lalu menjalankan --check jika file pemegang sudah tersedia.
Tidak ada pembuatan akun, perubahan DB atau pengiriman undangan:

```bash
releaseMarker="$(grep -oE '/releases/[0-9]{8}_[0-9]{6}_[a-f0-9]{8}' \
  /home/berryl/public_html/rylvagreen.biz.id/index.php | sort -u)"
releaseId="${releaseMarker#/releases/}"
if [[ "$releaseId" =~ ^[0-9]{8}_[0-9]{6}_[a-f0-9]{8}$ ]]
then
  releaseRoot="/home/berryl/public_html/_rylva_green_private/releases/$releaseId"
  printf 'ACTIVE_RELEASE=%s\n' "$releaseId"
  if [ -f "$releaseRoot/config/staff-bootstrap.local.json" ]
  then
    RYLVA_ENV_FILE="$releaseRoot/config/.env" \
      /usr/bin/php "$releaseRoot/bin/staff-bootstrap.php" --check
  else
    printf 'OWNER_CONFIG=MISSING\nUPLOAD_TO=%s/config/staff-bootstrap.local.json\n' "$releaseRoot"
  fi
else
  printf 'ACTIVE_RELEASE=UNRESOLVED; periksa gateway atau maintenance terlebih dahulu.\n'
fi
```

Jika OWNER_CONFIG=MISSING, unggah file pemegang yang sudah divalidasi ke
UPLOAD_TO pada config privat rilis tersebut, kemudian ulangi blok. Jangan
menimpa file yang sudah ada atau menaruhnya di folder domain. Jika rilis tidak
teridentifikasi, periksa gateway; jangan memilih ZIP terbaru sebagai pengganti
bukti rilis aktif.

Nilai initialBootstrapAvailable true dengan existingSuperAdmins 0 menjadi
prasyarat bootstrap awal. Jika false, periksa akun yang sudah ada atau benturan
alamat email pemegang; jangan menghapus akun atau mengubah peran CUSTOMER lewat
SQL untuk melewati pemeriksaan. Keluaran --check tidak menampilkan alamat,
sandi atau token dan dapat dipakai untuk menentukan langkah berikutnya.

## Diagnosis alamat pemegang yang sudah terpakai

Gunakan releaseRoot yang sudah diperiksa di atas. Blok ini hanya menampilkan
nomor pemegang, peran dan status akun yang sudah memakai alamat tersebut;
alamat, nama, sandi dan token tidak dicetak. Tidak ada perubahan DB/email:

```bash
cd "$releaseRoot" &&
RYLVA_ENV_FILE="$PWD/config/.env" /usr/bin/php <<'PHP'
<?php
try
{
  require 'vendor/autoload.php';
  RylvaGreen\Config\AppConfig::boot(getenv('RYLVA_ENV_FILE'));
  $source = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents('config/staff-bootstrap.local.json'));
  $input = json_decode($source, true, 8, JSON_THROW_ON_ERROR);
  $owners = RylvaGreen\Domain\Accounts\Services\InitialStaffOwners::validate($input['owners'] ?? []);
  $read = RylvaGreen\Infrastructure\Database\DatabaseConnection::get()->prepare(
    'SELECT peran, status_akun FROM akun_pengguna WHERE email = ?'
  );
  foreach ($owners as $index => $owner)
  {
    $read->execute([$owner['email']]);
    $account = $read->fetch(PDO::FETCH_ASSOC);
    echo json_encode([
      'ownerNumber' => $index + 1,
      'available' => $account === false,
      'existingRole' => $account['peran'] ?? null,
      'existingStatus' => $account['status_akun'] ?? null,
    ], JSON_THROW_ON_ERROR), PHP_EOL;
  }
}
catch (Throwable)
{
  fwrite(STDERR, "Owner diagnosis unavailable. No configuration values were printed.\n");
  exit(1);
}
PHP
```

Untuk bootstrap biasa, slot available false memerlukan alamat pemegang lain
yang dapat diakses dan belum dipakai akun. Pengecualian yang disetujui pemilik
untuk dua CUSTOMER AKTIF saat ini memakai tool konversi terpisah pada runbook
di atas. Jangan memakai UPDATE peran/hapus akun untuk melewati guard bootstrap.

## Persiapan pemilik

Untuk hasil hosting saat ini, pertahankan dua alamat pada konfigurasi privat
dan gunakan runbook konversi yang telah disetujui. --check/--apply pada CLI
bootstrap biasa tidak dipakai untuk mengonversi akun terdaftar. Panduan
persiapan berikut menjelaskan konfigurasi untuk bootstrap normal di lingkungan
yang belum memiliki akun dengan email pemegang tersebut.

Isi dua `name` dan `email` berbeda dalam `config/staff-bootstrap.local.json`,
mengikuti template `config/staff-bootstrap.example.json`. Pemegang akun
cadangan harus orang yang ditetapkan pemilik dan dapat mengakses email serta
aplikasi autentikatornya sendiri. Berkas privat ini diabaikan Git dan tidak
otomatis masuk ZIP. Saat deployment batch siap, tempatkan berkas tersebut
pada `config/` rilis privat yang aktif, bukan folder domain publik.

SMTP, `BACKEND_ENABLED`, APP_KEY dan SESSION_SECRET harus benar pada `.env`
rilis tersebut. Jangan mengganti kunci aplikasi lama untuk menjalankan
bootstrap. Pastikan worker email akun tersedia. Catat penanggung jawab kedua
akun dalam register akses internal; jangan menaruh kode cadangan di repo.

## Pemeriksaan dan penerapan

Validasi nama/email di komputer pengembangan, tanpa memuat `.env`, mengakses
database atau jaringan:

```sh
php bin/staff-bootstrap.php --check-owners
```

Jalankan dari direktori rilis privat yang aktif. `RYLVA_ENV_FILE` dapat dipakai
untuk menentukan `.env` lain secara eksplisit; tanpa variabel itu CLI memakai
`config/.env` di rilis yang sama.

```sh
php bin/staff-bootstrap.php --check
```

Mode default/`--check` hanya membaca. Keluaran berisi jumlah pemilik,
jumlah SuperAdmin yang sudah ada dan ketersediaan bootstrap, tanpa email,
sandi, token atau secret. Pemeriksaan tidak mengirim email atau menulis DB.

Setelah nama/email dan database tujuan sudah diperiksa:

```sh
php bin/staff-bootstrap.php --apply
php bin/cron/notification-retry.php
```

`--apply` mengunci bootstrap per database. Satu transaksi membuat tepat dua
SuperAdmin berstatus belum terverifikasi dan mengantrekan dua undangan
terenkripsi beserta log keamanan. Tidak ada sandi atau akses aktif yang
dibuat. Benturan email pemilik kedua membatalkan seluruh transaksi pertama.
CLI hanya melaporkan email diantrekan, bukan telah diterima.

Kedua pemilik membuka email masing-masing, membuat kata sandi, mendaftarkan
TOTP memakai kunci manual yang ditampilkan lalu membuktikan kode. Setelah
berhasil, simpan sepuluh kode cadangan
yang hanya diperlihatkan sekali, lalu masuk melalui login staf dan MFA.
Aktivasi tidak otomatis membuat sesi login. Undangan berlaku 24 jam.

## Pemulihan undangan yang belum aktif

Jika belum diterima/kedaluwarsa, pertahankan dua email pemilik awal dan jalankan:

```sh
php bin/staff-bootstrap.php --resend-pending
php bin/cron/notification-retry.php
```

Hanya akun awal yang masih belum terverifikasi, tanpa sandi dan tanpa MFA
yang dapat menerima undangan baru. Token lamanya dibatalkan. Jika pemilik
pertama sudah aktif, ia dilewati dan seluruh kredensialnya tetap utuh.
Setelah keduanya aktif, bootstrap dan kirim ulang ditutup. Perintah ini
tidak dapat mengganti pemegang akun, menghidupkan akun yang ditangguhkan,
mereset sandi/MFA atau membuat SuperAdmin tambahan.

Jika ada SuperAdmin sebelum prosedur ini, `--apply` ditolak. Gunakan
pengelolaan akun/pemulihan yang berwenang; jangan menghapus akun untuk
mengakali pemeriksaan. Pemulihan MFA SuperAdmin dua akun kini tersedia pada
backend sesuai [ADR-005](../adr/ADR-005-two-owner-superadmin-recovery.md);
pengujian nyata di hosting masih menjadi tahap lanjutan.

## Bukti lokal

`node tools/testing/verify-staff-bootstrap.cjs mysql` dan varian `mariadb`
membuat skema uji terisolasi, memakai email sintetis serta transport lokal.
Tidak ada email nyata atau database hosting yang disentuh. Laporan berada
di `storage/reports/foundation/staff-bootstrap-*.json`. Log keamanan yang
dicatat tidak diklaim sebagai implementasi audit hash-chain lengkap.
