# Kemampuan panel — hasil manual 27 November 2026

Pemilik menjalankan tes melalui Web Terminal/phpMyAdmin dan mengirim hasil.
Pemilik meminta tidak menggunakan computer-use untuk melanjutkan tes hosting;
agent menyiapkan instruksi dan menilai hasil manual. Belum ada instalasi rilis
baru, DDL migrasi atau perubahan grant hosting.

Pemilik kemudian meminta menganggap rewrite Nginx dan akun/definer khusus
ditolak. Jalur berikutnya adalah demo/UAT dengan routing query dan akun sendiri
di `deploy/hosting-self-service/`. Pemilik kemudian melaporkan kelima hasil
probe DB hosting seluruhnya OK. Uji lokal dasar masing-masing 15 pemeriksaan
lulus; uji persiapan UAT lanjutan masing-masing 42 pada MySQL/MariaDB.
Inventaris/migrasi aplikasi berikutnya belum dijalankan pada hosting.
Jangan menganggap metadata privilege atau probe dasar sebagai bukti isolasi
audit produksi.

| Pemeriksaan | Hasil terverifikasi |
| --- | --- |
| Akun terminal | `berryl`, UID/GID 1043, grup `berryl`, home `/home/berryl` |
| Sudo | `user berryl may not run sudo on hosting-panel` |
| PHP CLI | `/usr/bin/php`, versi 8.2.33 |
| Ekstensi CLI | PDO/pdo_mysql, mbstring, openssl, json, curl, sodium, fileinfo, Phar, zip, zlib tersedia |
| Folder publik | Pemilik/grup `berryl`, mode `drwxr-xr-x+` |
| Folder privat | Pemilik/grup `berryl`, mode `drwxrwxr-x+` |
| Cron | Binary `/usr/bin/crontab`; belum ada crontab untuk berryl, exit 1 |
| Uji cron nyata | Pemilik melaporkan INSTALL=OK, EXECUTION=OK, CLEANUP=OK |
| Uji DB dengan akun sendiri | Pemilik melaporkan OBJECTS, ROLLBACK, CHAIN_COMMIT, CLEANUP dan PROBE semuanya OK |
| Proses cron | `ps -eo comm` menampilkan proses `cron` |
| open_basedir CLI | Kosong pada `php -r`; bukan bukti setting PHP-FPM sama |
| cURL CLI | `/usr/bin/curl` tersedia |
| HTTPS keluar | Google token 404, Google certs 200, Turnstile 405, Midtrans Snap/Core 404, HIBP 200 |
| SMTP keluar | Brevo port 587 STARTTLS tersambung, TLS 1.3, Verification OK dan peer name sesuai; QUIT mendapat 221 Bye |
| Database | MariaDB 11.8.6, akun `berryl_rylva_green@localhost` |
| Global yang terlihat | USAGE |
| Schema `berryl_rylva_green` | 20 privilege; seluruh IS_GRANTABLE = NO |

Privilege schema: ALTER, ALTER ROUTINE, CREATE, CREATE ROUTINE, CREATE TEMPORARY
TABLES, CREATE VIEW, DELETE, DELETE HISTORY, DROP, EVENT, EXECUTE, INDEX, INSERT,
LOCK TABLES, REFERENCES, SELECT, SHOW CREATE ROUTINE, SHOW VIEW, TRIGGER, UPDATE.

IS_GRANTABLE = NO berarti privilege dapat digunakan tetapi tidak diberikan ke
akun lain melalui GRANT. Ini bukan penolakan hak operasi pada baris tersebut.
Rujukan: [MariaDB SCHEMA_PRIVILEGES](https://mariadb.com/docs/server/reference/system-tables/information-schema/information-schema-tables/information-schema-schema_privileges-table).

Pemilik dapat menangani DDL biasa di schema proyek setelah backup/preflight dan
maintenance. Definer akun sendiri berbeda dari definer khusus pada akun lain.
Grant ke akun runtime/writer/owner/verifier terpisah memerlukan jalur admin atau
fasilitas panel yang sah; SQL konkret disiapkan pengembang. Jangan memberi
root/SUPER kepada akun aplikasi. Sudo ditolak; perubahan/reload Nginx memerlukan
admin atau fasilitas panel khusus. Mode query tetap tersedia tanpa rewrite.

Tes HTTPS adalah HEAD tanpa kredensial; tes SMTP tidak melakukan AUTH atau
mengirim email. Respons tersebut membuktikan koneksi, bukan UAT autentikasi/
fungsi provider. Tidak ada alasan meminta pembukaan egress pada tujuan yang lulus.

Pemasangan, eksekusi PHP dan pembersihan cron sudah lulus berdasarkan hasil
manual pemilik. Jangan meminta aktivasi cron/PHP/ekstensi CLI atau pembukaan
egress yang telah lulus. open_basedir web/ACL efektif, identitas PHP-FPM serta
isolasi kode verifier/jangkar dari user web tetap belum terverifikasi. Kode,
environment dan parent directory juga perlu dilindungi, bukan hanya satu file
jangkar. Kemampuan isolasi ini diminta sebagai konfirmasi penguatan produksi.

Helper CLI `storage/reports/staging/manual/tes-cron-hosting.sh` disiapkan untuk
tes manual pemilik. Helper menambahkan satu job PHP tanpa email/database,
menunggu maksimal sekitar 130 detik, lalu menghapus hanya marker uji dan
mempertahankan jadwal lain. Hasil akhirnya telah diterima dan lulus. Ini belum
menguji worker aplikasi sebenarnya dan tidak mengirim email atau mengubah DB.

Salah satu hasil DATABASE() menunjukkan information_schema. Filter schema
eksplisit pada kueri privilege tetap menunjuk proyek. Sebelum DDL, pilih dan
verifikasi schema tujuan. Peringatan unique column phpMyAdmin hanya mengenai
pengeditan grid hasil metadata, bukan bukti primary key bisnis hilang.
