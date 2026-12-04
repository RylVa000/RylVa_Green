# Pembagian pekerjaan untuk hosting RylVa Green

Domain: `rylvagreen.biz.id`. Proyek memakai PHP Native dan database yang sudah
ada. Berkas ini meminta ketersediaan fasilitas/hak server, bukan meminta guru
memasang proyek atau menjalankan semua migrasi.

| Kebutuhan | Dikerjakan pemilik/pengembang | Bantuan guru bila diperlukan |
| --- | --- | --- |
| Rewrite Nginx | Menyiapkan contoh dan menguji URL aplikasi | Menggabungkan aturan vhost, nginx -t dan reload |
| PHP web/CLI 8.2+ dan ekstensi | Memilih versi/setting yang tersedia di panel | Mengaktifkan ekstensi/versi yang tidak tersedia bagi akun panel |
| Folder privat dan open_basedir | Menempatkan file di luar document root dan mengatur izin milik akun sendiri | Mengubah pembatasan FPM/open_basedir atau ownership/ACL yang hanya dapat diubah admin |
| Migrasi tabel/procedure/trigger/view | Menyiapkan SQL, preflight dan menjalankannya dengan hak yang diizinkan | Mengizinkan atau membantu operasi terbatas jika akun panel tidak memiliki hak yang diperlukan |
| Definer dan akun database audit | Menyiapkan rencana grant serta memeriksa hasil | Pembuatan akun/ACCOUNT LOCK/DEFINER/grant khusus yang dibatasi administrator database |
| Cron email dan audit | Memasang perintah, jadwal, environment dan memeriksa hasil | Mengaktifkan akses cron/terminal bila belum tersedia |
| Pemisahan hak tulis jangkar audit | Menempatkan jangkar privat dan menyimpan salinan tepercaya | User/ACL OS terpisah jika tidak dapat diatur oleh pemilik melalui panel |
| SMTP TLS dan HTTPS keluar | Mengisi konfigurasi serta menguji provider | Membuka kebijakan egress bila diblokir dan memberi informasi proxy tepercaya |

PHP memerlukan `pdo_mysql`, `mbstring`, `openssl`, `json`. Kode/vendor/config
berada di `_rylva_green_private` di luar document root domain. Database audit
membutuhkan writer yang hanya INSERT, verifier read-only dan definer terkunci;
bukan pemberian root/SUPER kepada akun aplikasi.

Rewrite bukan prasyarat untuk mode query `index.php?route=...` yang sudah
disertakan. Dukungan privilege audit perlu dikonfirmasi sebelum aktivasi kode
baru. Kemampuan akun hosting saat ini belum membuktikan bahwa seluruh operasi
definer/ACCOUNT LOCK/grant atau pemisahan user OS dapat dilakukan sendiri.

Semua fasilitas yang sudah tersedia cukup dikonfirmasi. Jika ada operasi yang
tidak dapat didelegasikan, pemilik akan menyiapkan SQL/perintah konkret untuk
ditinjau dan dijalankan administrator hanya pada bagian yang dibatasi.
