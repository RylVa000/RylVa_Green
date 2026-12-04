# Penerimaan M1 — 28 November 2026

Status **belum selesai 100%; fitur inti siap UAT hosting**. Rujukan tahap adalah
A.12 spesifikasi v2.6. Lulus lokal, diterima pemilik dan gerbang produksi adalah
bukti yang berbeda. Rilis aktif terakhir 040027; paket gabungan 094629 belum
dinyatakan dipasang hanya karena sudah dibangun.

| Kriteria M1 | Bukti tersedia | Yang belum ditutup |
| --- | --- | --- |
| AC-05–09: registrasi, OTP, pembatasan, Google, pemulihan sandi | Suite HTTP/browser lokal lulus. Pemilik menerima email/verifikasi, ganti email, reset, penolakan sandi lama/token bekas, serta Google baru/logout/login ulang. | Kasus negatif provider nyata dan pencabutan sesi perangkat lain setelah reset pelanggan belum seluruhnya dilaporkan terpisah. Koreksi GOOGLE-05 menunggu upload. |
| AC-36: audit | Penulis tunggal, transaksi atomik, rantai v2/jangkar, viewer dan penolakan diuji lokal; viewer/rantai hosting sudah diterima untuk jalur yang dicatat. | Eksekusi audit cron harian terjadwal belum diamati. Isolasi akun/definer/berkas produksi belum terpenuhi pada profil shared-account-uat. |
| AC-37–38: otorisasi, MFA, penonaktifan | Dua SuperAdmin aktif dan login/MFA/dashboard/logout diterima. Layanan manajemen/pemulihan diuji lokal; profil/perangkat baru lulus lokal. Pemilik kemudian mengonfirmasi pencabutan sesi STAF-03 berhasil. | STAF-01–02 dan STAF-04–05 menunggu hasil UAT. Kode cadangan/pemulihan dua akun dan penonaktifan Admin di hosting memerlukan kasus terkontrol, bukan reset kedua pemegang. |
| AC-40: parameter | Register 46, operasional editable 28, validasi/hak akses/reauth/MFA/audit/revisi dan riwayat lulus lokal. P-26/P-23 terhubung ke layanan nyata. | PARAM-01–06 menunggu UAT. Bukti pesanan baru memakai batas pembayaran 30 menit menunggu backend pesanan; AC-40 menyeluruh belum lulus. |
| AC-46–48, 52, 54, 57: SQLi/XSS/CSRF, rahasia, sesi, mass assignment/IDOR/rentang | Tes fondasi/autentikasi, profil/sesi, CSRF, batas, kepemilikan dan paket lokal lulus. Perubahan baru memperkuat pencabutan sesi serta bukti kredensial MFA. | Penerimaan seluruh permukaan aplikasi mengikuti implementasi modulnya. Workflow CI sudah diperbarui, tetapi run GitHub Actions untuk snapshot terbaru belum dijalankan. |

Latihan restore hosting tetap menjadi gerbang kesiapan produksi yang belum
dibuktikan. Hal itu tidak menghalangi upload paket UAT tanpa migrasi.

## Paket dan langkah berikut

Paket **20261128_094629_352d216d** menggabungkan koreksi UI pelanggan,
parameter dan profil/keamanan staf. [Panduan upload](../runbook/m1-combined-uat-update-2026-11-28.md).
Updater memeriksa parameter tanpa menulis database dan menunda aktivasi
gateway sampai jangkar/konfigurasi diperiksa. Semua empat migrasi tetap sama
dengan parent 040027; env cocok dengan konfigurasi Google-enabled yang
sebelumnya disetujui. Pemeriksaan env aktual tetap dilakukan di hosting.
Paket final lulus 23 skenario updater serta 37 pemeriksaan pemasangan/rollback
lokal, termasuk gateway yang tetap maintenance sampai pemeriksaan selesai.

Setelah paket dipasang, catat hasil PARAM/STAF/GOOGLE-05 dan operasi cron.
Pertahankan hasil manual lama yang sudah diterima. AC-40 lintas pesanan tetap
ditandai menunggu ketergantungan, bukan diubah menjadi lulus karena panel
settings berhasil menyimpan angka.
