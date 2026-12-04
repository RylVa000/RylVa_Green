# Aktivasi backend akun

Status 22 November 2026: pemilik telah memasang rilis manual `20261122_062933_d10ba851` melalui File Manager dan Web Terminal. Backend akun aktif di staging yang masih dilindungi akses peninjau. Sembilan pemeriksaan API HTTPS mengonfirmasi PDO, sesi, cookie aman, CSRF, penolakan profil anonim dan versi kebijakan. Ini belum menyatakan seluruh M1 atau provider email/CAPTCHA selesai.

Percobaan FTP paket awal `20261122_055422_88e7c55e` tertahan transfer data. Pemilik kemudian memasang [ZIP manual](manual-file-manager-deployment.md), yang mencadangkan berkas publik ke `_rylva_green_private/manual-backups/20261122_062933_d10ba851`. Tidak ada impor SQL ulang.

Setelah instalasi, koneksi akun sempat gagal dengan PDO 2002 karena `DB_HOST` memakai IP publik server. Pemilik membuktikan `127.0.0.1` dan `localhost` berhasil dari terminal. `DB_HOST` rilis aktif serta konfigurasi deployment lokal telah diselaraskan ke `127.0.0.1`; konfigurasi privat dicadangkan dan checksum sebelum/sesudah perubahan diverifikasi. Transfer berkas konfigurasi kecil ini berhasil melalui FTP. Tidak ada sandi atau kunci yang diganti. Host loopback ini berlaku dari lingkungan hosting, bukan koneksi MySQL jarak jauh dari komputer pengembangan.

1. **Kebijakan final sudah ditetapkan.** Pemilik menyetujui naskah pada 22 November 2026 dan memilih versi privasi terbaru. Tanggal pembaruan dokumen adalah 18 Oktober 2026, sehingga `policyVersion` privat menggunakan `2026-10-18`. Manifest `config/policy-release.php` mengikatnya pada isi privasi dan ketentuan. `TEST-v1` hanya fixture. Untuk rilis kebijakan berikutnya, ubah versi dokumen setelah persetujuan pemilik dan jalankan `php tools/maintenance/prepare-policy-release.php YYYY-MM-DD` dengan tanggal persetujuan sebenarnya; tool menolak penggantian isi dengan versi lama yang sama.
2. **Selesaikan dan tinjau perubahan M1.** Jalankan tes terkait dan CI pada revisi yang akan dipasang. UI pelanggan yang tersedia mencakup alur email/password, profil dasar dan sesi. Fitur lain tetap dinonaktifkan secara jujur melalui capability.
3. **Delta database sudah dikonfirmasi.** Impor awal hosting berisi 68 tabel, 10 view, 23 trigger dan tujuh tabel inti pada MariaDB 11.8.6. Pada 22 November pemilik mengirim hasil pemeriksaan database `berryl_rylva_green`: keempat kolom runtime berstatus `Tersedia`, dengan tipe bigint/int/datetime/mediumblob yang sesuai. Jangan mengulang migrasi atau impor awal.

Kueri pemeriksaan ada di `docs/runbook/hosting-security-runtime-readonly.sql`; nama database ditetapkan secara eksplisit dan setiap kolom memiliki status. Akses PDO dan payload sesi kini juga terverifikasi melalui endpoint bisnis permanen di HTTPS. Delta tidak menghapus baris atau membuat akun contoh.

4. **Verifikasi layanan dari lingkungan hosting.** SMTP telah lolos TLS/autentikasi dari pengembangan, tanpa pesan. Uji SMTP hosting, cron email akun tiap menit, DNS pengiriman dan penerimaan pada alamat uji yang diizinkan pemilik. Turnstile memerlukan hostname/action yang sesuai dan tantangan manusia; tes fixture bukan bukti kelulusan provider nyata.
5. **Pasang rilis yang telah ditinjau dan uji jalur bisnis nyata.** Pemilik meminta deployment ketika siap; berkas rahasia tetap privat dan backend diaktifkan terkoordinasi. Query routing `index.php?route=...` tetap digunakan. Login/config/profil nyata menjadi jalur pemeriksaan koneksi PDO; tidak menambahkan endpoint diagnosis publik. Jangan aktifkan registrasi sebelum versi kebijakan tersedia atau menyatakan semua M1 selesai karena UI dapat dibuka.

Email pertama dicoba setelah transaksi tersimpan dan kunci sesi dilepas. Pada PHP-FPM, dispatcher berjalan setelah respons melalui `fastcgi_finish_request`; lingkungan lain memakai pengiriman langsung dengan batas waktu. Dispatcher hanya mengambil ID outbox dari tindakan yang baru selesai. Kegagalan tetap tersimpan untuk worker retry, tanpa mengubah hasil transaksi menjadi kegagalan semu.

Worker privat: `php /jalur-rilis-privat/bin/cron/notification-retry.php`, dengan `RYLVA_ENV_FILE` mengarah pada konfigurasi privat rilis aktif. Jalur absolut hosting dan fasilitas cron perlu dicocokkan pada panel; jangan mengarang lokasi sistem dari jalur FTP virtual. Cron tetap dibutuhkan untuk memulihkan kegagalan pengiriman, meskipun percobaan pertama tidak menunggu cron.

Perbaikan kinerja 27 November: khusus kirim ulang kode registrasi dan perubahan
email, respons HTTP kini hanya menerima antrean; pengiriman dilakukan worker
terjadwal. Cron tiap menit harus aktif dan menunjuk rilis baru setelah update.
Pengiriman pertama tetap mengikuti dispatcher sebelumnya. Lihat
[bukti kinerja resend](../coverage/auth-resend-performance-2026-11-27.md).

Tes SMTP tanpa pesan: `php tools/maintenance/check-smtp-connection.php`. Laporannya hanya memuat status, tanpa host, username, password atau respons server mentah. Tool ini dijalankan di komputer pengembangan dan tidak dikemas sebagai endpoint hosting.
