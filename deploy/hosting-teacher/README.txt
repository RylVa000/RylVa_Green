Berkas untuk Bapak/Ibu guru: kebutuhan administrasi server, bukan instalasi proyek.

1. pesan-guru.txt: pesan siap kirim.
2. nginx-rewrite.conf.example: contoh fallback untuk digabungkan ke vhost yang ada.

3. kebutuhan-server.md: pembagian pekerjaan dan kebutuhan yang perlu dikonfirmasi.

Guru diminta membantu bagian konfigurasi/hak server yang tidak dapat dilakukan
melalui akun panel pemilik. Yang sudah tersedia cukup dikonfirmasi.
Pemilik/pengembang tetap memasang aplikasi, environment, migrasi dan cron.
Tidak ada password, API key, environment privat atau ZIP aplikasi di paket ini.

Contoh bukan pengganti seluruh konfigurasi Nginx. Pertahankan root, TLS/ACME
dan handler PHP-FPM yang sekarang. Sesuaikan hanya handler location terkait,
periksa nginx -t, lalu reload bila sukses.

Paket aplikasi yang sudah diberikan tetap sama dan masih mendukung mode query.
Rewrite memungkinkan URL langsung mencapai aplikasi; tautan dalam paket yang
masih memakai index.php?route=... tetap dapat dipakai.
