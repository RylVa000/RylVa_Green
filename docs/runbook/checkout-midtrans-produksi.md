# Checkout QRIS Midtrans produksi

## Konfigurasi tanpa transaksi

Siapkan rilis dan database produksi terpisah dari UAT. Gunakan konfigurasi privat rilis, HTTPS, dan akun runtime database dengan hak yang sesuai skema. Jalankan `composer install --no-dev --prefer-dist --no-interaction` dari rilis. Buat cadangan database dan catat ID rilis aktif sebelum aktivasi.

Periksa struktur di database tujuan dengan akun administrasi. Untuk instalasi baru, ikuti [panduan skema awal hosting](hosting-database-initialization.md) dan [panduan cutover audit](audit-hardening-and-cutover.md). Untuk cache ongkir baru, impor [setup pengiriman](../../database/shipping_setup.sql). Jika `cache_ongkir` sudah ada dan kedua kolom `id_area_asal` serta `id_area_tujuan` masih belum ada, gunakan [migrasi cache area](../../database/migrations/0006_shipping_area_cache.sql) sekali. Jika kedua kolom sudah ada, verifikasi keberadaan `cache_area_ongkir` dan indeks unik `uq_cache_ongkir_area`. Selesaikan skema parsial sebelum mengaktifkan Checkout.

```dotenv
APP_ENV=production
APP_DEBUG=false
BACKEND_ENABLED=true
APP_BASE_URL=https://rylvagreen.biz.id
PAYMENT_ENABLED=false
PAYMENT_PROVIDER=midtrans
PAYMENT_MODE=production
PAYMENT_MERCHANT_ID=
PAYMENT_CLIENT_KEY=
PAYMENT_SERVER_KEY=
PAYMENT_WEBHOOK_SECRET=
RYLVA_MIDTRANS_SANDBOX=false
SHIPPING_RATES_ENABLED=true
SHIPPING_ORIGIN_LOCATION_ID=
SHIPPING_ORIGIN_POSTAL_CODE=
SHIPPING_ORIGIN_DESTINATION_ID=
SHIPPING_CHECKOUT_COURIERS=jne
RAJAONGKIR_API_KEY=
```

Isi Client Key dan Server Key dari dashboard Midtrans **Production**. Isi `PAYMENT_WEBHOOK_SECRET` dengan **Signature Secret Key**. Pastikan gudang asal aktif dan memiliki stok yang dapat dijual. Rilis ini membuka pembayaran QRIS dengan tarif RajaOngkir. COD memerlukan integrasi kurir yang mendukung COD. Produk yang membutuhkan pengiriman khusus atau alokasi batch mengikuti pembatasan checkout yang berlaku.

Pastikan QRIS tersedia pada akun Production. Jika menggunakan Server Key dengan izin yang dapat diatur, beri akses **Write** untuk Snap Checkout, akses **Read** untuk Core API, dan akses **Write** untuk kedaluwarsa, pembatalan, serta refund transaksi. [Aturan izin Server Key](https://docs.midtrans.com/docs/access-keys)

## Aktivasi dan webhook

Untuk hosting tanpa rewrite, siapkan aset dan halaman dengan mode query yang sama seperti UAT. Gunakan [entry point produksi](../../deploy/php/ftp-production-front-controller.php) sebagai `index.php` dalam folder domain, lalu ganti `__RYLVA_RELEASE_ID__` dengan ID direktori rilis privat. Entry point melayani host HTTPS yang ditetapkan di `APP_BASE_URL`. Otorisasi pelanggan dan staf tetap ditangani aplikasi.

Gunakan URL notifikasi Midtrans yang sesuai dengan router produksi. Arahkan ke `https://rylvagreen.biz.id/webhooks/midtrans` jika hosting me-rewrite jalur ke `public/index.php`. Instalasi dengan router query menggunakan `https://rylvagreen.biz.id/index.php?route=%2Fwebhooks%2Fmidtrans`. Pilih bentuk URL yang diterima gateway hosting dan dapat dijangkau Midtrans melalui HTTPS. Handler memeriksa signature dan membaca status transaksi langsung dari API Midtrans sebelum memperbarui pesanan atau stok.

Set `PAYMENT_ENABLED=true` pada produksi setelah konfigurasi, webhook, dan jadwal pemeriksaan siap. Jalankan cron berikut setiap menit. Ganti `/path/to/release` dengan direktori rilis produksi yang aktif dan pastikan folder log privat sudah ada.

```cron
* * * * * /usr/bin/flock -n /path/to/release/storage/midtrans-poll.lock /usr/bin/env RYLVA_ENV_FILE=/path/to/release/config/.env /usr/bin/php /path/to/release/bin/cron/poll-midtrans-payments.php >> /path/to/release/storage/logs/midtrans-poll.log 2>&1
```

Pertahankan `poll-sandbox-payments.php` pada jadwal UAT. Database menyimpan nama penyedia berbeda untuk Sandbox dan produksi. Pembacaan status, eksekusi refund, dan tampilan QRIS mengikuti penyedia pada percobaan pembayaran.

## Verifikasi rilis

1. Pastikan satu pesanan QRIS menahan stok saat menunggu. Konfirmasi QRIS di Sandbox dengan simulator resmi. Verifikasi perubahan status menjadi berhasil, stok berkurang satu kali, dan invoice **Lunas** tersedia dari akun pemilik pesanan.
2. Buat pesanan kedua dan batalkan sebelum lunas. Pastikan Midtrans mengonfirmasi penutupan pembayaran, reservasi dilepas, dan kembali ke halaman QRIS menampilkan **Pesanan dibatalkan**.
3. Batalkan pesanan lunas yang belum diproses dengan skenario uji yang disetujui. Lacak stok dan jumlah pengembalian dana. Status refund menjadi berhasil setelah Midtrans mengonfirmasi pengembalian dana.
4. Pada peluncuran produksi, lakukan pembelian dan refund bernilai kecil dengan akun uji yang telah disetujui pemilik. Hubungkan pesan notifikasi, nomor pesanan, dan catatan rekonsiliasi sebelum membuka transaksi pelanggan.

Jika rilis bermasalah setelah menerima pembayaran, hentikan pembuatan pesanan baru di lapisan hosting sambil mempertahankan akses webhook dan cron Midtrans untuk pesanan yang sudah ada. Pulihkan rilis yang masih mendukung provider produksi sebelum membuka Checkout kembali.

[Dokumentasi mode produksi Midtrans](https://docs.midtrans.com/docs/switching-to-production-mode) · [Kunci akses Midtrans](https://docs.midtrans.com/docs/access-keys) · [Verifikasi notifikasi](https://docs.midtrans.com/docs/https-notification-webhooks) · [Uji pembayaran Sandbox](https://docs.midtrans.com/docs/testing-payment-on-sandbox)
