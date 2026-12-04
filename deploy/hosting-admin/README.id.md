# Berkas untuk administrator hosting RylVa Green

Disiapkan 27 November 2026 untuk staging `https://rylvagreen.biz.id`.
Rilis aplikasi: `__RELEASE_ID__`. ZIP aplikasi khusus pemilik:
`__OWNER_ARCHIVE__`, SHA-256 `__OWNER_SHA256__`.

ZIP teknis ini tidak berisi password, API key, kode MFA, konfigurasi FTP atau
environment aktif. `chat-admin.txt` adalah pesan yang dapat diteruskan.
Nama akun pada JSON/SQL contoh perlu dikonfirmasi sesuai prefix/batas panel;
jangan memakai akun administratif sebagai runtime aplikasi.

## Tata letak yang dipertahankan

```text
__FOLDER_AKUN__/
  rylvagreen.biz.id/                 # document root: gateway dan assets
  _rylva_green_private/
    releases/__RELEASE_ID__/        # PHP, HTML, vendor, config, cron, alat SQL
    manual-backups/__RELEASE_ID__/  # backup file oleh installer
    env/audit-verifier.env          # dibuat admin, akun DB verifier terpisah
```

`__FOLDER_AKUN__` dan socket FPM bukan informasi yang diketahui dari root FTP
virtual. Mohon tentukan path Linux sebenarnya dari panel. Jangan menempatkan
ZIP aplikasi atau seluruh repository di document root. Composer/vendor sudah
dibundel; target tidak perlu npm, Composer atau Docker untuk menjalankan aplikasi.

## Urutan cutover

1. Konfirmasi dukungan database untuk definer, routine, akun terkunci dan grant
   terperinci. Hosting sebelumnya teridentifikasi MariaDB 11.8.6; kompatibilitas
   lokal diuji pada versi itu serta MySQL 8.4.3, bukan klaim versi host hari ini.
2. Jadwalkan maintenance, hentikan penulis/cron, backup database/file dan jangkar
   audit. Jalankan `sql/stock-guards-preflight.sql` dan
   `sql/audit-hardening-preflight.sql`. Temuan harus ditinjau sebelum DDL.
3. Periksa status migrasi. 0002 pernah dikonfirmasi; jangan mengulang. Terapkan
   hanya 0003, 0004, 0005 yang belum ada, berurutan, dan hentikan pada error
   pertama. DDL bukan transaksi yang bisa dibatalkan sekaligus. Tidak ada
   impor ulang struktur, penghapusan data atau migrasi otomatis oleh installer.
4. Siapkan runtime/verifier baru tanpa grant global/skema/role, serta dua nama
   definer yang belum ada. File `audit-privileges.proposed.json` sudah menunjuk
   database konfigurasi pemilik, tetapi nama akun dan host masih usulan.
   `privilege-plan-example.sql.txt` hanya bahan review, bukan SQL siap impor.
5. Setelah ZIP pemilik diekstrak PRIVAT, masuk ke `payload/private`. Sesuaikan
   konfigurasi JSON di lokasi privat dan gunakan generator asli yang tersedia:

```sh
mkdir -p storage/reports/setup
php tools/maintenance/prepare-audit-privileges.php --config=/path/privat/audit-privileges.json --output=storage/reports/setup/audit-privileges.sql
```

Generator bekerja offline. Tinjau output lalu terapkan dengan akun admin.
Runtime/verifier harus sudah ada sebagai akun baru dengan password privat;
SQL membuat dua akun definer terkunci dan mengatur grant/objek. Ketiga trigger
dan view memakai definer owner, routine memakai writer yang hanya INSERT audit.
Gunakan `docs/audit-hardening-and-cutover.md` untuk rincian.

6. Pemilik/admin memasang ZIP aplikasi melalui installer CLI sesuai README di
   paket pemilik. Tetap maintenance saat gateway diganti. Sebelum membuka
   trafik, ubah DB_USER/DB_PASSWORD dalam `config/.env` rilis baru ke runtime
   baru. Pertahankan kunci enkripsi/session dan konfigurasi provider yang benar.
7. Buat `.env` verifier di lokasi privat di luar web dengan DB yang sama dan
   akun verifier read-only; APP_ENV/APP_BASE_URL dan konfigurasi minimum sesuai
   aplikasi. `AUDIT_ANCHOR_DIRECTORY` harus di dalam `storage` rilis yang
   dijalankan. Salin jangkar lama tepercaya saat maintenance; jangan rebaseline.
8. Jalankan gate runtime/verifier dan full-chain verifier, periksa definer/izin,
   lalu uji login/MFA, akses audit dan email memakai akun UAT yang disetujui.
   Inisialisasi flag hanya untuk jangkar pertama setelah review.
9. Atur cron dan monitor, validasi Nginx bila diubah, lalu buka trafik setelah
   pemeriksaan sukses. Rollback installer hanya mengembalikan file publik;
   setelah migrasi/grant, rollback kode lama saja dapat tidak kompatibel.

## Nginx, PHP dan filesystem

- Query routing tetap didukung tanpa perubahan Nginx. Contoh fallback pada
  `nginx-routing.conf.example` opsional dan perlu digabung dengan vhost saat
  ini. Jangan mengganti TLS, ACME atau lokasi domain lain. Konfirmasi socket
  FPM, teruskan Authorization dan query string, jangan cache akun/API.
- `php-hardening.ini.example` untuk review PHP-FPM/CLI; `.user.ini` tidak
  membuktikan konfigurasi CLI. Pastikan ekstensi pada `composer.json` dan
  PDO MySQL tersedia. Sesuaikan open_basedir dengan lokasi privat sebenarnya.
- Rilis privat memerlukan ACL baca/traverse untuk proses PHP dan verifier;
  hanya subdirektori runtime yang memerlukan tulis oleh web. Jangan chmod 777.
  Folder jangkar harus dapat ditulis verifier dan tidak oleh web, dengan
  salinan operator terpisah. Jika satu user OS dipakai bersama, laporkan batas
  isolasi itu dan gunakan salinan jangkar eksternal yang dikuasai operator.
- SMTP TLS memakai port konfigurasi privat. HTTPS 443 keluar diperlukan oleh
  provider yang diaktifkan. Jangan menonaktifkan verifikasi sertifikat.
  Informasikan proxy tepercaya yang benar, jangan memakai wildcard.

## Bukti yang diminta setelah konfigurasi

Balas tanpa password/key: versi PHP web/CLI dan ekstensi, path privat/publik,
user/socket FPM, hasil `nginx -t` bila diubah, status migrasi/definer, gate
`safe: true` untuk kedua akun, verifier `valid: true`, jadwal/timezone cron dan
monitor nonzero/missed run. UAT provider dan monitor nyata belum dibuktikan oleh
tes lokal. Rilis ini tetap staging terlindungi, bukan pembukaan toko produksi.

## Referensi resmi

- [Nginx try_files](https://nginx.org/en/docs/http/ngx_http_core_module.html#try_files)
- [FastCGI parameters](https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html#fastcgi_param)
- [PHP .user.ini](https://www.php.net/manual/en/configuration.file.per-user.php)
- [MySQL definer/trigger](https://dev.mysql.com/doc/refman/8.4/en/create-trigger.html)
