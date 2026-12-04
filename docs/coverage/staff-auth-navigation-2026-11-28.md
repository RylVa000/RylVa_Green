# Login staf, CAPTCHA dan navigasi dashboard

Pembaruan 28 November 2026, Asia/Jakarta. Kedua SuperAdmin sudah aktif menurut
pemilik. Screenshot hosting berikutnya menunjukkan Akses staf terverifikasi
dan sesi MFA aktif, tetapi hanya menyediakan tombol keluar. Cloudflare juga
dilaporkan baru muncul sesudah submit sehingga kode bisa menua saat menunggu.

## Perubahan

- Turnstile disiapkan saat formulir login/MFA tampil. Pengiriman menunggu
  CAPTCHA selesai; kolom TOTP aktif sesudah token siap. Token kedaluwarsa
  menonaktifkan pengiriman dan kode autentikator lama dibersihkan.
- CSRF diperbarui sebelum POST staf, termasuk setelah pemeriksaan sesi anonim
  mengganti cookie sesudah logout.
- MFA yang diterima diikuti pembacaan sesi dan navigasi dashboard. Gangguan
  pembacaan sesi menyediakan retry GET tanpa mengirim ulang kode MFA.
- Dashboard menunggu sesi server, memakai identitas/peran server, menyediakan
  retry bila layanan terganggu dan logout nyata. Parameter role tidak mengubah
  peran akun yang terautentikasi.
- Fragmen aktivasi ditangani juga pada dokumen login yang sudah terbuka dan
  segera dibersihkan dari URL; tidak bergantung pada pemuatan dokumen baru.
- Updater mempertahankan konfigurasi dua pemegang privat beserta backup-nya,
  selain jangkar audit. File tidak biasa dan konflik tujuan ditolak.

Tidak ada perubahan PHP autentikasi, skema, grant, kunci, akun atau pendaftaran
MFA hosting. Ringkasan pesanan/pembayaran/stok dashboard tetap contoh dengan
pengungkapan yang tersedia. Perubahan menyambungkan akses staf, bukan
menyelesaikan backend modul operasional.

## Verifikasi

Runner terfokus: `tools/testing/verify-staff-auth-navigation.cjs`.
Regresi luas: `tools/testing/verify-auth-browser.cjs`. Keduanya memakai PHP,
database fixture loopback, Chromium headless dan CAPTCHA sintetis. Tidak ada
CAPTCHA nyata yang diselesaikan atau hosting yang dioperasikan agen.

Kasus terfokus mencakup kode salah, CAPTCHA kedaluwarsa, larangan POST tanpa
token, gangguan pembacaan sesi sesudah MFA diterima, retry tanpa MFA ulang,
reload, logout, sesi anonim, peran Admin/SuperAdmin dan parameter peran palsu.
Screenshot 1440, 390 dan 320 px memeriksa urutan CAPTCHA/TOTP dan dashboard.
Hasil serta checksum sumber berada di
`storage/reports/foundation/staff-auth-navigation/<engine>/<mode>/tests.json`.

Hasil akhir:

| Pemeriksaan | Hasil |
| --- | --- |
| Navigasi staf, MySQL dengan routing query | 33 lulus |
| Navigasi staf, MariaDB dengan routing query | 33 lulus |
| Navigasi staf, MariaDB dengan URL langsung | 33 lulus |
| Regresi browser akun luas, MariaDB/query | 96 lulus |
| Updater di folder sintetis | 19 lulus |
| Instalasi/rollback ZIP akhir | 33 lulus |

Updater memiliki 19 skenario lokal, termasuk pelestarian konfigurasi pemegang,
konflik tujuan, perlindungan jangkar, penolakan cron aktif dan maintenance saat
gagal. Regresi paket manual terikat pada checksum ZIP yang diserahkan. Runner
terfokus ditambahkan ke CI; hasil CI remote belum dijalankan.

Paket akhir `20261128_024222_76eaa571`, 31.497.564 byte, 795 payload/800 entri:
[ZIP privat](../../storage/reports/staging/manual/rylva-manual-deploy-20261128_024222_76eaa571.zip).
SHA-256 `6fdfae7c589dd9cb92e89f3248e0a85ac3b8410f4074e0ffa239a88d55bd4ffb`.
Perbandingan terhadap parent membuktikan 333 sumber runtime, empat migrasi
dan `.env` identik; tidak ada perubahan backend/kunci/skema. Isi `.env` tidak
dicetak. Konfigurasi pemegang tidak dibundel; updater menyalin file privat lama.

Bukti: [MySQL/query](../../storage/reports/foundation/staff-auth-navigation/mysql/query/tests.json),
[MariaDB/query](../../storage/reports/foundation/staff-auth-navigation/mariadb/query/tests.json),
[MariaDB/direct](../../storage/reports/foundation/staff-auth-navigation/mariadb/direct/tests.json),
[regresi luas](../../storage/reports/foundation/auth-browser/query/tests.json),
[updater](../../storage/reports/staging/manual/ui-updater-tests.json),
[paket](../../storage/reports/staging/manual/tests-20261128_024222_76eaa571.json),
[kompatibilitas](../../storage/reports/staging/manual/staff-auth-update-compatibility-20261128_024222_76eaa571.json).

## Penerapan dan uji pemilik

Pembaruan bukti: pemilik kemudian menyatakan "sudah semua lanjutkan" untuk
pemasangan rilis 024222 dan pemeriksaan kedua login dashboard, Audit Log,
logout dashboard serta urutan CAPTCHA. Rilis aktif kini 024222. Temuan berikutnya
adalah identitas contoh pada profil/tab lain, ditangani oleh
[koreksi sesi lintas halaman](staff-shell-session-2026-11-28.md) dan MFA-07.
Catatan rilis 131630 serta status belum dipasang berikut adalah riwayat
sebelum konfirmasi tersebut.

Ikuti [panduan update akhir](../runbook/staff-auth-ui-update-2026-11-28.md).
Rilis hosting yang dikonfirmasi tetap `20261127_131630_65b3ca3d` sampai pemilik
melaporkan updater rilis baru berhasil. Gunakan paket privat dan petunjuk
update yang sesuai checksum; jeda hanya dua cron aplikasi, jalankan updater,
lalu arahkan keduanya ke rilis baru. Konfigurasi pemegang dan jangkar tetap
dipertahankan. Konversi atau aktivasi pemegang tidak diulang.

Sesudah pemasangan, jalankan MFA-03/06 pada
[tes manual](../testing/manual-hosting-uat.md). Provider CAPTCHA nyata, login
kedua pemegang sampai dashboard dan pembacaan Audit Log memerlukan hasil
pemilik; screenshot lama membuktikan satu sesi MFA berhasil dan kekurangan
navigasi pada rilis lama.
