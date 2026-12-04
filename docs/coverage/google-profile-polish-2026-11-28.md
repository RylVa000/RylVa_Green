# CAPTCHA awal, penautan Google dan pembaruan profil otomatis

28 November 2026, Asia/Jakarta. Pemilik melaporkan tombol penautan menempel
pada field sandi, CAPTCHA baru muncul setelah submit, respons sandi salah
terasa lambat, serta kontrol profil terlalu banyak. Pemilik juga mengonfirmasi
hanya `GOOGLE_ENABLED` yang diubah menjadi `true` pada `.env` hosting.

## Perubahan

- Form penautan Google memakai jarak konsisten antara field, CAPTCHA dan submit.
  CAPTCHA dipasang sejak pemuatan form; tombol sandi menunggu token siap.
- Login sandi pelanggan juga memasang CAPTCHA sejak awal, termasuk saat kembali
  dari pembatalan Google. Kode pemeriksaan server, biaya hash dan batas percobaan
  tidak diturunkan. Persyaratan server setelah gagal tetap ditegakkan.
- Pemeriksaan sandi Google langsung menampilkan status proses. Kesalahan yang
  diterima server ditampilkan tanpa menunggu pemeriksaan CAPTCHA berikutnya.
  Tidak ada pengiriman ulang sandi atau mutasi otomatis. Durasi hosting belum
  diukur; perubahan ini tidak menjamin latensi provider/hosting tertentu.
- Profil menggunakan satu tombol Edit profil untuk nama/telepon dan Ubah email
  pada baris email. Tombol Atur Keamanan yang menduplikasi tab dihapus.
- Tombol rutin Perbarui Informasi dan Perbarui Aktivitas dihapus. Data dibaca
  saat halaman dimuat, secara berkala setiap 60 detik ketika terlihat, serta
  saat kembali atau berpindah bagian dengan jeda minimal lima detik dari data
  terakhir. Pembacaan berhenti saat offline, rate limit, formulir terbuka,
  operasi berlangsung atau pencarian sedang diketik.
- Snapshot yang sama tidak menggambar ulang kontrol. Pembacaan lama dibatalkan
  ketika pengguna menyimpan perubahan. Draf, tinjauan konflik dan CSRF tetap
  dipertahankan; mutasi tidak diputar ulang. Tombol coba lagi tetap ada pada
  kegagalan nyata. Timer dihentikan saat keluar halaman dan dipulihkan dari cache.
- Aktivitas login menampilkan nama browser/sistem yang mudah dibaca alih-alih
  seluruh user-agent. IP dan hak sesi tetap berasal dari server.

Lima sumber UI berubah. Tidak ada perubahan PHP runtime, migrasi, sandi, akun,
MFA atau kunci. Flag sumber privat lokal diselaraskan menjadi `true` sesuai
konfirmasi pemilik; seluruh nilai konfigurasi lainnya dipertahankan.

## Pengujian

| Pemeriksaan | Hasil |
| --- | --- |
| Google browser, MySQL/query | 31 lulus; 10 screenshot |
| Regresi browser akun, MySQL/query | 97 lulus |
| Updater privat | 19 lulus |
| Instalasi dan rollback ZIP akhir | 33 lulus |

Google browser mencakup CAPTCHA sebelum percobaan pertama, geometri jarak
form, status sandi sebelum respons, penolakan sandi, consent, OTP/offline,
pembatalan, pembaruan otomatis, kontrol stabil dan perlindungan draf.
Tampilan profil, keamanan dan form diperiksa pada 1440 dan 390 px.
Regresi akun mencakup CSRF, penyimpanan, sandi, perubahan email dan logout.
Fixture memakai akun/provider sintetis dan database loopback; bukan Google nyata.

Laporan Google mengikat checksum lima sumber pada arsip sumber final.
Arsip privat dibandingkan dengan parent 040027: 333 runtime dan empat migrasi
identik. Perbedaan `.env` terhadap ZIP parent hanya `GOOGLE_ENABLED=false` ke
`true`, sama dengan perubahan hosting yang dikonfirmasi pemilik. Hash gerbang
peninjauan yang dihasilkan ulang dikecualikan dari perbandingan runtime.
Updater tetap memeriksa kecocokan `.env` aktual sebelum memasang.

- [Google browser](../../storage/reports/staging/manual/google-profile-evidence-20261128_045552_522a9649/google-browser/tests.json)
- [Regresi akun](../../storage/reports/staging/manual/google-profile-evidence-20261128_045552_522a9649/auth-browser.json)
- [Updater](../../storage/reports/staging/manual/google-profile-evidence-20261128_045552_522a9649/ui-updater-tests.json)
- [Instalasi/rollback](../../storage/reports/staging/manual/tests-20261128_045552_522a9649.json)
- [Kompatibilitas](../../storage/reports/staging/manual/google-profile-update-compatibility-20261128_045552_522a9649.json)

## Paket dan UAT

Kandidat `20261128_045552_522a9649`, 31.503.669 byte, 798 payload/803 entri.
[ZIP privat](../../storage/reports/staging/manual/rylva-manual-deploy-20261128_045552_522a9649.zip).
SHA-256 `59e865ef67d2bf9ca87941214a3b7a1d28183da47f345641529a7bd2d44ba82d`.
Belum dipasang pada hosting. Parent aktif tetap `20261128_040027_3f2d8f20`.
Ikuti [panduan update](../runbook/google-profile-ui-update-2026-11-28.md).

Penautan akun Google lama dan profil tertaut terlihat pada screenshot pemilik.
Pesan pembatalan juga terlihat. Akun baru sempat macet pada persetujuan
Google dan dilaporkan Error 400. Pemilik kemudian menyatakan sudah fix dan
menunjukkan formulir Buat Akun dengan Google di RylVa. Hambatan masuk ke form
diterima selesai menurut pemilik; penyebab verifikasi internal Google hanya
dugaan pemilik. Pemilik kemudian melaporkan akun terbuat, logout kembali ke
login dan login Google ulang berhasil; screenshot profil Google-only diberikan.
GOOGLE-03 dicatat lulus menurut pemilik; akses URL privat langsung setelah
logout belum dilaporkan terpisah. [Penerimaan](../../storage/reports/staging/manual/hosting-owner-google-registration-acceptance.json).
Pemulihan dan kelulusan tersebut terjadi sebelum pemasangan kandidat UI ini.
[Bukti pemilik](../../storage/reports/staging/manual/hosting-owner-google-uat-2026-11-28.json).
