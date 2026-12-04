# Konversi dua akun yang sudah ada menjadi SuperAdmin awal

Disiapkan 27 November 2026 atas pilihan eksplisit pemilik pada
[ADR-008](../adr/ADR-008-initial-superadmin-customer-conversion.md).
**Konversi hosting berhasil menurut keluaran pemilik:** dua akun dikonversi,
delapan baris sesi dicabut, dua entri audit valid dan worker memproses dua pesan.
Pemilik kemudian mengonfirmasi kedua akun sudah aktif. Tahap konversi dan
aktivasi di bawah menjadi referensi; sekarang uji login staf dan audit pada
MFA-03, tanpa mengulang --apply/aktivasi. Penyimpanan kode cadangan tetap privat.
[Bukti hasil](../../storage/reports/staging/manual/hosting-owner-initial-conversion-result.json).
Pengguna mengoperasikan terminal/panel sendiri. Tidak diperlukan deployment
penuh, perubahan Nginx atau bantuan sudo.

## Hasil yang dituju

Tepat dua akun CUSTOMER AKTIF dari konfigurasi pemegang yang sudah tersedia
berubah menjadi SUPERADMIN BELUM_TERVERIFIKASI. ID dan data profil/alamat tetap
tersimpan. Sandi, MFA, tantangan dan sesi lama dicabut. Setiap pemegang harus
mengaktifkan akses staf memakai undangan baru, sandi dan Google Authenticator
atau pembaca TOTP lain. Kedua akun kemudian digunakan sebagai staf; pengujian
Google untuk pelanggan memakai CUSTOMER lain.

Tool menolak jika sudah ada SuperAdmin, akun tidak sesuai, mempunyai pesanan,
sedang mengajukan penghapusan, konfigurasi tidak siap, atau audit/jangkar tidak
valid. Tidak ada mode paksa. Jangan menghapus akun, pesanan atau audit untuk
melewati penolakan.

## 1. Backup dan unggah satu file

Ekspor database terkini dari phpMyAdmin seperti backup sebelumnya. Simpan
salinan privat jangkar rilis aktif `storage/audit/chain-anchor.json` bersama
backup. Backup lama sebelum migrasi belum mencakup pengujian akun sesudahnya.
Jangan mengunggah backup atau jangkar ke folder domain. Ekspor tidak membuktikan
restore sudah pernah diuji.

Unggah file lokal berikut melalui File Manager:

```text
D:/rylva-green/tools/maintenance/convert-initial-staff-owners.php
```

Tujuan tepat:

```text
/home/berryl/public_html/_rylva_green_private/convert-initial-staff-owners.php
```

File ditempatkan di luar direktori rilis agar manifest rilis tetap utuh.
Jangan menaruhnya pada `rylvagreen.biz.id`. Konfigurasi pemegang dan `.env`
yang sudah ada tetap digunakan. Tidak perlu mengganti email pemegang.

SHA-256 file yang diuji:

```text
b932ff974310b2c136f99cf992db0cd4fb1c6bbcc7659382b590dfd2114425ef
```

Periksa unggahan dengan `sha256sum` dan pastikan sama sebelum menjalankan:

```bash
sha256sum /home/berryl/public_html/_rylva_green_private/convert-initial-staff-owners.php
```

## 2. Periksa, konversi, verifikasi audit dan kirim undangan

Rilis `20261127_131630_65b3ca3d` sudah dikonfirmasi aktif oleh pemilik.
Tool juga memeriksa marker gateway sendiri sebelum mengakses database.
Jalankan blok ini setelah backup dan checksum sesuai:

```bash
releaseRoot='/home/berryl/public_html/_rylva_green_private/releases/20261127_131630_65b3ca3d'
converter='/home/berryl/public_html/_rylva_green_private/convert-initial-staff-owners.php'

/usr/bin/php "$converter" --root="$releaseRoot" --check &&
/usr/bin/php "$converter" --root="$releaseRoot" --apply &&
RYLVA_ENV_FILE="$releaseRoot/config/.env" \
  /usr/bin/php "$releaseRoot/bin/cron/audit-chain-verify.php" &&
RYLVA_ENV_FILE="$releaseRoot/config/.env" \
  /usr/bin/php "$releaseRoot/bin/cron/notification-retry.php"
```

`--check` hanya membaca dan tidak mengirim pesan. Targetnya
`conversionAvailable: true`, `ownerCount: 2`, `existingSuperAdmins: 0`,
kedua owner CUSTOMER/AKTIF, `auditValid: true`, `anchor: used`, `blockers: []`.
Exit code bukan nol menghentikan rangkaian sebelum penerapan.

`--apply` mengulang pemeriksaan di dalam transaksi dengan kunci. Target:
`applied: true`, `convertedAccounts: 2`, `queuedInvitations: 2`,
`auditEntriesWritten: 2`, `accountIdsPreserved: true`,
`requiresActivationAndMfa: true`, `mailSent: false`. Nilai terakhir berarti
pesan baru diantrekan; worker berikutnya yang mengirimnya. Catat auditRequestId.

Verifikasi audit harus `valid: true`, `anchor: used`. Jumlah checked dapat
lebih dari dua karena tindakan akun sebelumnya juga tercatat. Perintah ini
melanjutkan jangkar yang sama; **jangan gunakan --initialize-anchor**.
Worker harus berhasil; processed dapat mencakup pesan tertunda lain. Cron
yang aktif juga dapat lebih dahulu mengirim undangan sehingga processed 0
bukan bukti undangan hilang. Periksa kotak masuk kedua pemegang.

Perintah worker/verifier di atas eksplisit menunjuk rilis aktif. Keselarasan
jalur cron dengan rilis 131630 masih perlu dikonfirmasi terpisah; tool ini tidak
mengubah crontab atau mengganti rilis.

## 3. Aktivasi oleh masing-masing pemegang

1. Buka email undangan milik masing-masing. Tautan berlaku 24 jam.
2. Tetapkan sandi staf, lalu pilih Lanjutkan ke MFA. Pada layar Daftarkan
   autentikator, gunakan Salin kunci. Tambahkan akun secara manual pada aplikasi
   autentikator dengan nama RylVa Green, kunci tersebut dan jenis berbasis waktu
   (TOTP); UI saat ini menampilkan kunci manual. Masukkan enam digit yang
   dihasilkan aplikasi ke situs dan pilih Aktifkan Akun.
3. Simpan sepuluh kode cadangan secara privat saat ditampilkan.
4. Masuk melalui halaman login staf dengan sandi dan TOTP. Aktivasi sendiri
   tidak otomatis membuat sesi login.
5. Uji kedua akun terpisah dan periksa Audit Log. Lanjutkan MFA-03/04 pada
   [tes manual](../testing/manual-hosting-uat.md).

Jangan membagikan tautan aktivasi, QR, secret, TOTP, sandi atau kode cadangan.
Keluaran JSON ringkas CLI dapat dikirim untuk pemeriksaan hasil.

## Jika langkah berhenti

Simpan keluaran ringkas dan hentikan penerapan jika ada blocker/error.
`outcome: unconfirmed` berarti hasil perlu diperiksa, bukan izin mengulang
`--apply` secara buta. Jalankan kembali hanya `--check` untuk mengetahui peran
dan status; SuperAdmin berjumlah dua menandakan konversi tidak boleh diulang.
Kegagalan audit atau owner kedua di dalam transaksi membatalkan seluruh
konversi, undangan dan entri audit transaksi tersebut.

Jika konversi sudah berhasil tetapi worker gagal, perbaiki pengiriman lalu
jalankan worker saja. Jika tautan kedaluwarsa, alur berikut hanya mengirim
ulang untuk pemegang yang masih menunggu aktivasi:

```bash
RYLVA_ENV_FILE="$releaseRoot/config/.env" \
  /usr/bin/php "$releaseRoot/bin/staff-bootstrap.php" --resend-pending &&
RYLVA_ENV_FILE="$releaseRoot/config/.env" \
  /usr/bin/php "$releaseRoot/bin/cron/notification-retry.php"
```

Bootstrap `--check` biasa akan tetap melaporkan initialBootstrapAvailable false
setelah ada dua SuperAdmin. Itu keadaan yang diharapkan; jangan menjalankan
bootstrap `--apply` biasa atau menghapus akun untuk mengulangnya. Tidak ada
rollback otomatis ke CUSTOMER sesudah pemegang mengaktifkan MFA. Setiap
pemulihan selanjutnya perlu mempertimbangkan audit dan perubahan sejak backup;
jangan memulihkan database/jangkar lama secara terpisah.
