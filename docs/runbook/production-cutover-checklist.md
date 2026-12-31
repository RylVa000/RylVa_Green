# Daftar Periksa Cutover Produksi & URL Rewriting — RylVa Green

Dokumen ini menjadi gerbang verifikasi sebelum mempromosikan rilis dari UAT (`uat.rylvagreen.biz.id`) ke produksi (`rylvagreen.biz.id`).

## 1. Gerbang Preflight Otomatis (Wajib Lulus)

Jalankan perintah baca-saja berikut pada rilis kandidat sebelum membuka trafik produksi:

```bash
/usr/bin/php /home/berryl/public_html/_rylva_green_private/releases/<RELEASE_ID>/bin/production-preflight.php \
  --mode=production \
  --web-root=/home/berryl/public_html/rylvagreen.biz.id
```

- **Mode Transisi Midtrans Sandbox Sementara** *(saat dokumen verifikasi produksi Midtrans masih diproses)*: tambahkan flag `--allow-sandbox-payment` agar gerbang tetap memeriksa seluruh syarat keamanan/DB/audit/SEO sambil mencatat status Midtrans Sandbox sebagai `"warn"`:
  ```bash
  /usr/bin/php /home/berryl/public_html/_rylva_green_private/releases/<RELEASE_ID>/bin/production-preflight.php \
    --mode=production --allow-sandbox-payment \
    --web-root=/home/berryl/public_html/rylvagreen.biz.id
  ```
- Kode keluar `0` (`"passed": true`) menandakan seluruh syarat wajib lulus.
- Kode keluar `2` berarti ada item berstatus `"fail"` yang wajib diperbaiki terlebih dahulu.
- Untuk pengecekan UAT, ganti `--mode=staging` dan arahkan `--web-root=/home/berryl/public_html/uat.rylvagreen.biz.id`.

## 2. Pengaktifan URL Rewriting Ramah SEO & Google Search Console

Aplikasi mendukung empat mode melalui variabel `URL_REWRITE_MODE` di `config/.env`:

1. `URL_REWRITE_MODE=pretty` (paling ideal bila server Nginx/Apache meneruskan rewrite penuh):
   - Beranda: `/`
   - Katalog & Produk: `/katalog`, `/produk/{slug}`, `/kategori/{slug}`, `/panduan-perawatan/{slug}`
   - Akun & Belanja: `/masuk`, `/daftar`, `/akun`, `/keranjang`, `/wishlist`, `/checkout`, `/pembayaran`, `/pesanan-saya`, `/pesanan`, `/invoice`
   - Panel Staf: `/staf/masuk`, `/staf`, `/staf/pesanan`, `/staf/produk`, `/staf/pelanggan`, `/staf/keuangan`, dst.
   - Tautan lama (`/index.php?route=%2Fpages%2F...`, `/pages/...html`) otomatis dialihkan permanen (`301`) ke alamat kanonis.
2. `URL_REWRITE_MODE=directory` (bekerja langsung di Nginx shared hosting `try_files $uri $uri/ =404` tanpa akses root):
   - Menghasilkan 50 stub direktori bersih (`/katalog/`, `/produk/?product=...`, `/kategori/?domain=...`, `/akun/`, `/staf/...`) melalui `php bin/sync-directory-routes.php --install <webRoot>`.
   - Jalankan `php bin/cron/generate-seo-files.php --web-root=<webRoot>` saat deploy dan lewat cron harian agar berkas fisik `robots.txt` dan `sitemap.xml` langsung terbaca oleh Google Search Console dengan status HTTP `200`.
3. `URL_REWRITE_MODE=pathinfo`: alamat `/index.php/akun`, `/index.php/katalog`.
4. `URL_REWRITE_MODE=query`: mode cadangan `/index.php?route=...` bila hosting menutup rewrite dan direktori stub.

### Persiapan Google Search Console (Produksi)

- Daftarkan domain produksi **`rylvagreen.biz.id`** (jangan `uat.rylvagreen.biz.id` yang memang ditutup `Disallow: /` & `noindex`).
- Verifikasi kepemilikan paling disarankan melalui **DNS TXT record** pada registrar domain (alternatif: isi `GOOGLE_SITE_VERIFICATION=<token>` di `config/.env`).
- Pastikan `robots.txt` produksi mengizinkan `/api/catalog` dan `/catalog/image` (termasuk varian `/index.php?route=...` pada mode `directory`) agar Googlebot dapat merender daftar produk dan foto secara penuh.
- Kirim peta situs `https://rylvagreen.biz.id/sitemap.xml` di menu **Sitemaps** GSC dan uji halaman Beranda, `/katalog/`, `/kategori/?domain=TANAMAN_HIAS`, `/produk/?product=<slug>`, `/faq/`, dan `/panduan-perawatan/detail/?guide=monstera` lewat **URL Inspection**.
- Disarankan meminta pengelola Nginx menambahkan pengalihan `301` dari `www.rylvagreen.biz.id` ke `https://rylvagreen.biz.id` agar sinyal indeks tidak terpecah.

### Konfigurasi Web Server

- **Apache / LiteSpeed**: pasang berkas `deploy/apache/ftp-production.htaccess` (atau `deploy/apache/ftp-staging.htaccess` untuk UAT) sebagai `.htaccess` di web root.
- **Nginx**: tambahkan blok aturan dari `deploy/nginx/ftp-staging-routing.conf.example` ke server block HTTPS aktif, uji dengan `nginx -t`, muat ulang Nginx, lalu pastikan `URL_REWRITE_MODE=pretty` di `config/.env`.

### Verifikasi Cepat URL & SEO

```bash
# 1. Pastikan alamat bersih direspons langsung oleh PHP (bukan 404 web server)
curl -sSI https://rylvagreen.biz.id/katalog | head -n 5

# 2. Pastikan URL lama mengalihkan 301 ke URL bersih
curl -sSI 'https://rylvagreen.biz.id/index.php?route=%2Fpages%2Fcustomer%2Faccount.html' | grep -iE '^(HTTP|location:)'

# 3. Pastikan robots.txt & sitemap.xml valid (produksi: Allow + Sitemap; UAT: Disallow: /)
curl -sS https://rylvagreen.biz.id/robots.txt
curl -sS https://rylvagreen.biz.id/sitemap.xml | head -n 20
```

## 3. Konfigurasi Eksternal Sebelum Go-Live

- **`.env` Produksi (Mempertahankan Konfigurasi Aktif Saat Ini)**:
  - `APP_ENV=production`, `APP_DEBUG=false`, `BACKEND_ENABLED=true`, `RATE_LIMIT_ENABLED=true`, `POLICY_VERSION=2026-12-31`
  - `URL_REWRITE_MODE=directory` (langsung jalan di Nginx saat ini dengan `bin/sync-directory-routes.php --install`) atau `URL_REWRITE_MODE=pretty` bila admin hosting sudah menambahkan `try_files $uri $uri/ /index.php?$query_string;`.
  - `APP_BASE_URL=https://rylvagreen.biz.id`, `STAFF_BASE_URL=https://rylvagreen.biz.id/staf`
  - **Midtrans**: selama dokumen produksi Midtrans masih dalam proses verifikasi, dapat tetap memakai kunci Midtrans Sandbox yang sudah berjalan (`PAYMENT_MODE=sandbox`, `RYLVA_MIDTRANS_SANDBOX=true`). Begitu akun produksi Midtrans aktif, ubah ke `PAYMENT_MODE=production`, `RYLVA_MIDTRANS_SANDBOX=false`, isi kunci produksi + `PAYMENT_WEBHOOK_SECRET`, dan daftarkan webhook `https://rylvagreen.biz.id/webhooks/midtrans`.
  - **SMTP, RajaOngkir, Biteship, Turnstile, Google OAuth**: pertahankan konfigurasi yang sudah berjalan; pastikan di Google Cloud Console Authorized Redirect URI mencakup `https://rylvagreen.biz.id/auth/google/callback` (atau `/index.php?route=/auth/google/callback` sesuai `GOOGLE_REDIRECT_URI` di `.env`).
- **Akun SuperAdmin**: pastikan minimal 2 akun SuperAdmin aktif dengan MFA terdaftar agar alur maker-checker & pemulihan akun siap digunakan.

## 3b. Prosedur Backup, Verifikasi & Restore Database + Media Privat

Seluruh rilis menyertakan skrip portabel `bin/backup-and-restore.php` (berbasis PDO + SHA-256 manifest, tidak bergantung pada `mysqldump`):

```bash
# 1. Buat backup lengkap DB (tabel, data & seluruh trigger) + media privat (storage/uploads & storage/audit)
/usr/bin/php $REL/bin/backup-and-restore.php --backup --out=/home/berryl/public_html/_rylva_green_private/backups --include-media

# 2. Verifikasi integritas checksum SHA-256 seluruh berkas backup
/usr/bin/php $REL/bin/backup-and-restore.php --verify=/home/berryl/public_html/_rylva_green_private/backups/rylva-backup-<STAMP>

# 3. Restore ke database target (uji terlebih dahulu pada database uji sebelum menyentuh produksi)
/usr/bin/php $REL/bin/backup-and-restore.php \
  --restore=/home/berryl/public_html/_rylva_green_private/backups/rylva-backup-<STAMP> \
  --confirm-restore --target-db=<nama_db_target> --restore-media
```

## 4. Jadwal Crontab Operasional Produksi

Sesuaikan `$REL` dengan folder rilis produksi aktif:

```cron
# Pengiriman email bisnis & pengingat (setiap 1 menit)
* * * * * /usr/bin/php $REL/bin/cron/business-notifications.php >> $REL/storage/logs/business-notifications.log 2>&1

# Rekonsiliasi status pembayaran & refund Midtrans (setiap 2 menit)
*/2 * * * * /usr/bin/php $REL/bin/cron/poll-midtrans-payments.php >> $REL/storage/logs/midtrans-poll.log 2>&1

# Penutupan pesanan belum dibayar yang kedaluwarsa & pelepasan reservasi stok (setiap 5 menit)
*/5 * * * * /usr/bin/php $REL/bin/cron/expire-orders.php >> $REL/storage/logs/expire-orders.log 2>&1

# Pengulangan refund & penyelesaian otomatis pesanan/eskalasi komplain (setiap 15 menit)
*/15 * * * * /usr/bin/php $REL/bin/cron/auto-complete-orders.php >> $REL/storage/logs/auto-complete.log 2>&1
*/15 * * * * /usr/bin/php $REL/bin/cron/refund-retry.php >> $REL/storage/logs/refund-retry.log 2>&1

# Verifikasi rantai hash audit log harian (01:15 UTC / 08:15 WIB)
15 1 * * * /usr/bin/php $REL/bin/cron/audit-chain-verify.php >> $REL/storage/logs/audit-verify.log 2>&1

# Pembersihan rate limit, sesi kedaluwarsa, keranjang lama & akun belum terverifikasi (harian 02:30 UTC)
30 2 * * * /usr/bin/php $REL/bin/cron/purge-rate-limits.php >> $REL/storage/logs/purge-rate-limits.log 2>&1
45 2 * * * /usr/bin/php $REL/bin/cron/cleanup-unverified-accounts.php >> $REL/storage/logs/cleanup-unverified.log 2>&1

# Regenerasi berkas SEO fisik robots.txt & sitemap.xml produksi (harian 03:00 UTC / 10:00 WIB)
0 3 * * * /usr/bin/php $REL/bin/cron/generate-seo-files.php --web-root=/home/berryl/public_html/rylvagreen.biz.id >> $REL/storage/logs/generate-seo-files.log 2>&1
```

## 5. Rencana Rollback Cepat

1. Jika cutover mengalami gangguan fatal, arahkan kembali front controller `index.php` ke folder rilis sebelumnya (`backup-*`) dan muat ulang cache opcode PHP bila aktif.
2. Jangan pernah menghapus backup database sebelum verifikasi transaksi, webhook Midtrans, dan `bin/cron/audit-chain-verify.php` lulus di produksi.
