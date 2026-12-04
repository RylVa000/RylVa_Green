# Upload gabungan M1 untuk UAT — 28 November 2026

Rilis baru **20261128_094629_352d216d**, menggantikan rilis aktif yang terakhir
dikonfirmasi **20261128_040027_3f2d8f20**. Paket mencakup koreksi Google/profil
pelanggan, parameter sistem dan profil/keamanan staf. Paket UI 045552 sudah
digantikan; satu paket ini mencakup seluruh pembaruan tersebut.

M1 **belum ditutup 100%**. Fitur inti tersedia dan lulus lokal, tetapi PARAM,
STAF dan koreksi UI terbaru masih menunggu hasil hosting. AC-40 menyeluruh
menunggu pembuatan pesanan backend; mengubah P-01 saja tidak membuktikan
pesanan baru memakai jendela baru. [Matriks penerimaan](../coverage/m1-acceptance-2026-11-28.md).
Ini pemasangan UAT shared-account yang sudah dipakai proyek.

## Berkas

[ZIP privat](../../storage/reports/staging/manual/rylva-manual-deploy-20261128_094629_352d216d.zip),
31.541.861 byte, 806 berkas payload/811 entri arsip.
[Checksum](../../storage/reports/staging/manual/rylva-manual-deploy-20261128_094629_352d216d.zip.sha256).

```text
dd8566ecc3feb26c3ffdf92fd83cebaf8ada3aa2fc9ad9745a6de36a5b64c4d0
```

ZIP berisi `.env` dan rahasia aplikasi/provider. Simpan dan ekstrak hanya di
folder privat berikut, di luar folder domain. Jangan unggah ke folder
`rylvagreen.biz.id` atau membagikan ZIP sebagai laporan tes.

```text
/home/berryl/public_html/_rylva_green_private
```

## 1. Upload, ekstrak dan preflight

Upload ZIP ke folder privat tersebut. Sebelum ekstrak, periksa checksum dari
Web Terminal:

```bash
cd /home/berryl/public_html/_rylva_green_private
printf '%s\n' 'dd8566ecc3feb26c3ffdf92fd83cebaf8ada3aa2fc9ad9745a6de36a5b64c4d0  rylva-manual-deploy-20261128_094629_352d216d.zip' | sha256sum -c -
```

Harapan `OK`. Ekstrak ZIP melalui File Manager di folder privat yang sama.
Folder hasil ekstrak bernama `rylva-deploy-20261128_094629_352d216d`.

Jalankan pemeriksaan parameter memakai kode baru dan env rilis aktif:

```bash
cd /home/berryl/public_html/_rylva_green_private/rylva-deploy-20261128_094629_352d216d
RYLVA_ENV_FILE=/home/berryl/public_html/_rylva_green_private/releases/20261128_040027_3f2d8f20/config/.env /usr/bin/php payload/private/bin/system-parameters.php --check
```

Harapan: `configurationValid: true`, `parameters: 46`, `databaseChanges: 0`.
`persisted` boleh 0; parameter yang belum tersimpan memakai baseline server.
Jika pemeriksaan gagal, berhenti sebelum pemasangan dan kirim pesan singkatnya.
Format tabel historis tidak ditimpa otomatis. Jangan menghapus data atau memakai
`--initialize` sebagai jalan pintas untuk melewati kegagalan.

## 2. Cadangan dan jeda cron

Ekspor database terbaru melalui phpMyAdmin dan simpan privat. Updater juga
mencadangkan gateway, jangkar, konfigurasi pemegang dan berkas publik.
Pembaruan ini tidak menjalankan SQL migrasi atau membuat akun baru.

Buka `crontab -e`. Tambahkan `#` di awal dua baris bermarker
`RYLVA_GREEN_ACCOUNT_EMAIL` dan `RYLVA_GREEN_AUDIT`. Pertahankan job lain.
Biarkan job yang sedang berjalan selesai sebelum melanjutkan. Updater menolak
dua job aplikasi yang masih aktif.

## 3. Pasang melalui updater

```bash
bash /home/berryl/public_html/_rylva_green_private/rylva-deploy-20261128_094629_352d216d/update-existing-uat.sh /home/berryl/public_html 20261128_040027_3f2d8f20
```

Updater memeriksa env/migrasi, rantai dan parameter. Sesudah HTTP 503
terkonfirmasi, installer menyalin rilis dengan aktivasi gateway ditunda.
Konfigurasi pemegang dan jangkar disalin, lalu rantai/parameter diperiksa lagi.
Gateway baru diaktifkan paling akhir. Tidak ada inisialisasi ulang jangkar,
konversi akun, aktivasi atau pendaftaran MFA ulang.

Hasil penting:

```text
PARAMETERS_PREFLIGHT=OK
MAINTENANCE=OK
GATEWAY_ACTIVATION=DEFERRED
OWNER_CONFIG_PRESERVED=OK
ANCHOR_PRESERVED=OK
PARAMETERS_POSTFLIGHT=OK
UPDATE_UAT=OK
```

`GATEWAY_ACTIVATION=DEFERRED` adalah tahap persiapan; tunggu sampai updater
selesai dan menghasilkan `UPDATE_UAT=OK`. Jika gagal, simpan keluaran yang
tidak memuat rahasia dan hentikan langkah berikutnya. Jangan ulang installer
dengan ID yang sama atau melewati pemeriksaan env. Jika maintenance sudah
dimulai, script mempertahankan HTTP 503 untuk pemeriksaan/rollback terarah.
Gateway yang diedit di luar script tidak ditimpa secara paksa.

## 4. Arahkan dua cron ke rilis baru

Setelah `UPDATE_UAT=OK`:

```bash
mkdir -p -m 700 /home/berryl/public_html/_rylva_green_private/releases/20261128_094629_352d216d/storage/logs/cron
date '+SERVER_TIME=%Y-%m-%d %H:%M:%S %Z %z'
crontab -e
```

Ganti dua baris yang dijeda dengan [cron rilis baru](../../storage/reports/staging/manual/cron-20261128_094629_352d216d.txt).
Masing-masing job cukup satu baris; hapus duplikasi job aplikasi saja.
Jadwal audit 02:15 memakai WIB seperti hasil server sebelumnya. Jika `date`
menunjukkan zona lain, sesuaikan jadwal agar tetap setara 02:15 WIB.

Uji jalur worker rilis baru sekali:

```bash
cd /home/berryl/public_html/_rylva_green_private/releases/20261128_094629_352d216d
RYLVA_ENV_FILE="$PWD/config/.env" /usr/bin/php bin/cron/notification-retry.php
```

`processed: 0` sah bila tidak ada email menunggu. Eksekusi audit harian pada
jadwal sebenarnya tetap dicatat terpisah dari verifikasi manual oleh updater.

## 5. UAT sesudah upload

Ctrl+F5, lalu kerjakan bagian yang baru:

1. **PARAM-01–06:** daftar parameter, draf, sandi/MFA, konflik, riwayat dan
   batas alamat UAT. Pulihkan nilai uji lewat panel.
2. **STAF-01–05:** profil, konflik draf, perangkat, ganti sandi/N-17 dan
   aktivitas. Gunakan akun yang sudah aktif; simpan sandi baru secara privat.
3. **GOOGLE-05:** CAPTCHA awal, jarak tombol, profil pelanggan dan pembacaan
   otomatis. Pendaftaran Google/logout/login ulang yang telah diterima tidak
   perlu diulang sebagai setup.

Langkah rinci dan kolom hasil ada pada [tes manual](../testing/manual-hosting-uat.md).
Catat ID rilis ini dan hasil tiap kasus; jangan mengirim sandi, OTP, cookie,
URL callback lengkap, key atau isi env. M1 baru diperbarui statusnya setelah
bukti penerimaan yang tersisa ditinjau.
