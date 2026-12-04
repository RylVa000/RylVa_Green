# Profil & keamanan staf M1 — 28 November 2026

Profil staf kini memakai layanan nyata untuk Admin dan SuperAdmin. Perubahan
ini tersedia lokal dan menunggu satu paket gabungan sesuai permintaan pemilik.
Hosting tetap `20261128_040027_3f2d8f20`. Tidak ada migrasi, operasi hosting,
konversi akun, aktivasi atau reset MFA pada pekerjaan ini.

## Perilaku

| Endpoint | Perilaku |
| --- | --- |
| GET `/staff/me` | Identitas staf yang sedang masuk, versi profil, perangkat/sesi sendiri yang masih aktif dan lulus MFA, serta hingga 30 aktivitas keamanan akun sendiri. Jaringan ditampilkan sebagai prefiks, tanpa ID sesi mentah atau hash kredensial. |
| PATCH `/staff/me` | Ubah nama dan nomor HP sendiri. Nomor Indonesia dinormalisasi; nomor boleh dikosongkan. Email, peran dan ID target buatan ditolak. |
| POST `/staff/me/password` | Konfirmasi sandi saat ini, sandi baru 12–128 karakter, konfirmasi cocok dan pemeriksaan sandi umum/bocor. Sandi baru harus berbeda. Sesi lain dicabut, sesi ini dipertahankan, N-17 diantrekan. |
| POST `/staff/me/sessions/revoke` | Konfirmasi sandi dan cabut sesi staf aktif milik sendiri yang dipilih. Sesi akun lain, sesi pelanggan, sesi kedaluwarsa, sesi belum lulus MFA dan sesi yang sedang digunakan tidak dapat menjadi target. Sesi ini memakai Keluar. |

Semua endpoint memerlukan sesi STAF aktif yang lulus MFA. Versi profil wajib
dibawa pada mutasi; perubahan yang bertabrakan ditolak 409. Identitas/peran
diambil dari sesi dan diperiksa ulang terhadap database, termasuk sesaat
sebelum mutasi. Terdapat CSRF, batas body 8 KB, pembatasan request dan blok
konfirmasi keamanan setelah lima sandi salah dalam 15 menit.

Satu mutasi menyimpan perubahan, pencabutan sesi, kenaikan versi, notifikasi
bila diperlukan dan audit BERHASIL dalam satu transaksi AuditLogService.
Penolakan layanan dicatat DITOLAK. Profil menyimpan nilai sebelum/sesudah;
perubahan sandi hanya mencatat fakta perubahan dan jumlah sesi yang dicabut.
Sandi, hash, kode MFA dan bukti kredensial tidak menjadi muatan audit.
Kegagalan audit membatalkan perubahan beserta outbox dan pencabutan sesi.

Pemeriksaan sandi bocor dan hashing selesai sebelum kunci transaksi diperoleh.
Controller menutup sesi PHP sebelum mengambil kunci audit/akun. Pengiriman
SMTP dilakukan worker yang sudah ada, sehingga request perubahan sandi tidak
menunggu pengiriman email. Pesan N-17 terenkripsi di outbox dan memiliki kunci
idempotensi berbasis akun/revisi. Tautan bantuannya menuju jalur staf.

Email dan peran tetap melalui prosedur akun staf. Autentikator/kode cadangan
tetap berlaku setelah ganti sandi; halaman tidak menawarkan penonaktifan MFA.
Pemulihan SuperAdmin tetap mengikuti alur dua akun yang telah disetujui.

## Penguatan pencabutan dan login

- Upsert handler sesi tidak mengisi kembali muatan atau mengganti pemilik baris
  yang sudah dicabut saat request lama terlambat menyelesaikan penulisannya.
- Bukti sandi pada tantangan MFA dibandingkan dengan kredensial terbaru di
  bawah kunci akun. Tantangan dari sebelum perubahan sandi ditolak tanpa
  mengonsumsi TOTP/kode cadangan.
- Registrasi sesi staf memeriksa kembali kredensial/status/MFA di bawah kunci
  akun. Jika perubahan sandi terjadi setelah verifikasi MFA tetapi sebelum
  registrasi selesai, sesi yang terlambat tersebut dicabut sebelum diterima.
  Transaksi ini berbagi urutan serialisasi dengan perubahan sandi.

## Antarmuka

Tab Profil, Keamanan, Perangkat & sesi dan Aktivitas membaca server. Edit
profil, konfirmasi pencabutan dan perubahan sandi memakai form nyata.
Sandi dikosongkan setelah percobaan; draf nama/nomor dipertahankan pada konflik.
CSRF, konflik atau hasil yang belum pasti meminta GET dan tinjauan versi
eksplisit sebelum pengiriman berikutnya. Mutasi tidak diulang otomatis.

Pembacaan otomatis diperiksa setiap 60 detik saat halaman terlihat/online,
ada interaksi pengguna dalam satu menit terakhir dan tidak sedang mengedit,
sibuk atau memakai kontrol halaman. Timer saat idle tidak mengirim request
yang memperpanjang sesi staf; batas idle server tetap berlaku. Pemeriksaan ulang
identitas yang sama tidak mengganti kontrol. Form kosong dapat dibatalkan
langsung; isian yang berubah mendapat perlindungan buang draf. Tab mengikuti
komponen yang sudah ada, kontrol mobile minimal 44 px dan nama perangkat
ditampilkan sebagai browser/platform. Tombol Keluar memakai kontrol shell.

## Pemeriksaan dan penerimaan

Runner layanan: `tools/testing/verify-staff-profile.cjs mysql|mariadb`.
Runner browser/HTTP: `tools/testing/verify-staff-profile-browser.cjs mysql|mariadb`.
Laporan tersimpan pada `storage/reports/foundation/staff-profile/`; browser
merekam screenshot desktop/mobile dan checksum sumber. Layanan mencakup
46 pemeriksaan, termasuk IDOR, rollback audit, privasi sesi, notifikasi,
TOTP/bukti sandi lama dan hasil MFA yang terlambat.

MySQL dan MariaDB masing-masing lulus 46 tes layanan dan 47 tes HTTP/browser.
Browser memeriksa draf/CSRF/konflik, password baru dan lama, dua perangkat nyata
terisolasi, penolakan akses akun lain, pembatasan reauth, email melalui worker,
serta 11 screenshot pada lebar 1440/390/320 px. Regresi identitas/logout di 19
halaman lulus 58 pemeriksaan per engine. HTTP autentikasi 149 per engine,
akun/query 97, Google/query 31, parameter/query 29 dan lint seluruh 255 berkas
PHP lulus. Pemeriksaan idle menegaskan timer tanpa interaksi tidak mengirim
request yang mempertahankan sesi. Ringkasan akhir dan checksum sumber ada di
`storage/reports/foundation/staff-profile/summary.json`.
Tes replay TOTP HTTP kini memakai ulang kode pertama yang benar-benar dipakai,
sehingga pergantian interval 30 detik tidak keliru dianggap replay diterima.

Arsip staging pemeriksaan lokal berisi 801 berkas dan tanpa env privat.
Ini bukan ZIP manual gabungan final untuk dipasang. Hasil regresi tambahan
dicatat pada laporan akhir; kelulusan lokal tetap terpisah dari hosting.

Kasus manual [STAF-01–STAF-05](../testing/manual-hosting-uat.md#13-profil-dan-keamanan-staf-staf)
baru dijalankan setelah paket gabungan dipasang. Provider SMTP/Google nyata
tidak diuji oleh runner lokal. Workflow CI menyertakan kedua runner;
eksekusi GitHub Actions tetap terpisah dari verifikasi lokal.

M1 masih dikerjakan. Berikutnya petakan dan tutup sisa penerimaan M1, terutama
kasus pemulihan/pencabutan yang belum diamati di hosting serta bukti operasi
cron/audit dan latihan pemulihan. [Peta milestone](milestone-status-2026-11-28.md).
