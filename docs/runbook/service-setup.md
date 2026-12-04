# Persiapan layanan dan key

23 November 2026. Pengembangan dan pengujian lokal tetap berjalan tanpa membeli
layanan. Produksi pembayaran dan ongkir tidak dinyatakan gratis. Deployment
tetap ditunda untuk satu batch sesuai permintaan pemilik.

Keputusan pemilik: **Midtrans Sandbox** untuk pembayaran; **kurir mock Rp0**
untuk pengembangan. Jangan menghubungi API ongkir berbayar atau mengaktifkan
pembayaran produksi. API key kurir belum diperlukan pada tahap ini.

## Konfigurasi privat

- `config/backend.local.json`: SMTP, Turnstile, APP_KEY dan SESSION_SECRET sudah
  terisi pada pemeriksaan lokal. Ini bukti keberadaan nilai, bukan pemeriksaan
  koneksi atau keabsahan key. Jangan mengganti kunci aplikasi yang sedang
  digunakan karena rahasia MFA dan antrean email memakai enkripsi tersebut.
- `config/integrations.local.json`: salinan privat template
  `config/integrations.example.json`, dikecualikan dari Git. Isi nilai di sini,
  jangan kirim key/sandi di chat. Mengisi key tidak otomatis mengaktifkan fitur.
- Jalankan `node tools/maintenance/check-service-readiness.cjs` untuk memeriksa
  kelengkapan tanpa mencetak nilai rahasia atau membuat permintaan jaringan.
  Laporan ini tidak menyatakan endpoint produksi siap.
- Pemetaan JSON ke `.env` privat memakai `IntegrationConfiguration` yang sama
  dengan pembaca runtime `config/integrations.php`. Produksi pembayaran dan
  panggilan kurir berbayar ditolak. Paket memeriksa Google client secret,
  Midtrans Server Key/Signature Secret Key dan rahasia kurir agar tidak muncul
  dalam payload publik. JSON lokal tidak disalin sebagai aset publik.
- `php tools/testing/verify-integration-configuration.php` menguji pemetaan,
  flag, callback, injeksi baris dan round-trip rahasia dengan karakter khusus
  menggunakan nilai sintetis; tidak membaca key pemilik atau menghubungi API.

Pembaruan 24 November 2026: field Google dan keempat field Midtrans telah
terisi. Server Key diterima oleh API Sandbox dan satu sesi Snap uji Rp1.000
berhasil dibuat tanpa pembayaran. Client Key, Signature Secret Key dan
login Google nyata belum terverifikasi. Server dan UI OIDC tersedia lokal;
lihat [kontrak dan bukti Google](../architecture/google-oidc.md). Flag layanan tetap nonaktif; tidak
ada deployment pada pekerjaan ini. Lihat [bukti Sandbox](../architecture/midtrans-sandbox.md).

## Yang disiapkan pemilik

| Layanan | Persiapan | Batas biaya / status |
| --- | --- | --- |
| Brevo SMTP | Host, port, username SMTP, SMTP key/password, alamat pengirim dan verifikasi domain DNS. Gunakan konfigurasi yang sudah tersedia. | Paket gratis 300 email per hari; melebihi batas memerlukan penyesuaian layanan. |
| Cloudflare Turnstile | Site key dan secret key; izinkan hostname `rylvagreen.biz.id`. Gunakan konfigurasi yang sudah tersedia. | Paket gratis tersedia. Tidak perlu memindahkan hosting ke Cloudflare. |
| Google OIDC | OAuth client bertipe Web application, client ID, client secret, branding/consent, email dukungan, domain aplikasi, halaman privasi dan syarat. Scope hanya `openid email profile`. | Field key sudah terisi; integrasi/callback nyata belum diuji. Jangan mengaktifkan Maps, SMS atau layanan Cloud berbayar untuk kebutuhan login ini. |
| Midtrans | Pilihan pemilik: sandbox. Siapkan merchant ID, client key, server key dan signature secret key **sandbox**. | Akun/sandbox gratis; transaksi produksi dikenakan fee sesuai metode. Jangan memakai uang nyata pada simulator. |
| Kurir | Pilih vendor, alamat/kode pos asal, nomor kontak, koordinat, area serta layanan pengiriman yang benar. API key dan autentikasi webhook mengikuti vendor terpilih. | Mode mock lokal Rp0. Biteship Check Rates, Maps dan Public Tracking dapat berbiaya bahkan dalam testing. Tidak ada panggilan berbiaya tanpa keputusan pemilik. |
| MFA staf | Aplikasi autentikator TOTP, dua pemilik akun SuperAdmin sesuai baseline, email masing-masing dan penyimpanan kode cadangan yang aman. | Tidak memerlukan langganan/API key TOTP. Tidak ada akun produksi atau sandi bawaan yang dibuat otomatis. |
| Data toko | Nama produk, SKU, harga, stok per lokasi, foto, panduan terverifikasi, alamat asal dan area pengiriman. | Data demo tidak dipublikasikan sebagai inventaris nyata. |

Untuk dua pemegang SuperAdmin, isi `name` dan `email` pada
`config/staff-bootstrap.local.json` yang sudah disiapkan dan diabaikan Git.
Jangan memasukkan sandi, token atau secret autentikator. Prosedur CLI dan
batasannya ada di [bootstrap staf awal](staff-bootstrap.md).

## Pengaturan Google untuk hosting tanpa rewrite

Origin aplikasi: `https://rylvagreen.biz.id`.

Authorized redirect URI yang ditargetkan:

```text
https://rylvagreen.biz.id/index.php?route=%2Fauth%2Fgoogle%2Fcallback
```

Nilai harus sama persis, termasuk encoding route. Handler callback sudah
terpasang dalam rilis 20261128_040027_3f2d8f20 yang diterima pemilik. Flag sumber
lokal masih nonaktif; flag hosting dan login nyata belum dikonfirmasi. Lanjut
[pemeriksaan dan UAT Google](google-login-hosting-uat-2026-11-28.md) tanpa
mengunggah ulang ZIP. Mode Testing
Google mengikuti aturan Audience; untuk scope identitas dasar openid/email/
profile terdapat pengecualian kewajiban allowlist test users, sedangkan scope
lain atau kebijakan organisasi dapat membatasi akses. Lihat
[aturan Audience Google](https://support.google.com/cloud/answer/15549945?hl=en).
Tautan home, privasi dan syarat harus dapat
diakses reviewer ketika publikasi consent dilakukan; gate peninjauan hosting
saat ini tetap dipertahankan sampai pemilik memutuskan pembukaan akses.

## Midtrans Sandbox

Pilih mode **Sandbox** pada dashboard, lalu buka **Settings → Access Keys**.
Isi `payment.merchantId`, `payment.clientKey`, `payment.serverKey` dan
`payment.signatureSecretKey` pada berkas privat. Biarkan `enabled: false`.

Untuk Server Key Sandbox, siapkan izin Snap Checkout Write dan pembacaan status
Core API. Izin cancel/expire/refund baru dipakai pada pengujian transaksi
sandbox yang sesuai. Server Key baru hanya ditampilkan sekali; simpan langsung
ke berkas privat atau pengelola sandi. Jangan mengganti key layanan yang sudah
dipakai tanpa rencana rotasi.

Dokumentasi Access Keys mencatat perubahan 28 Oktober 2026: Server Key untuk
otorisasi API, Signature Secret Key untuk memvalidasi tanda tangan notifikasi.
Nilainya dapat berbeda. Jangan menganggap `signature_key` pada payload webhook
sebagai secret. Client Key bukan pengganti kedua rahasia server tersebut.

Pembukaan sandbox vendor tidak mengaktifkan pembayaran produksi. Pengujian
checkout, reservasi stok, duplikasi webhook, nominal, refund dan kegagalan
respons tetap diperlukan sebelum fitur dinyatakan selesai.

### UAT pesanan pada staging HTTPS

Gunakan database UAT terpisah sebagai `DB_NAME`. Isi `RYLVA_ORDER_UAT_DB_NAME`
dengan nama database yang sama, dan `RYLVA_ORDER_UAT_HOST` dengan hostname
`APP_BASE_URL`. Pada lingkungan `APP_ENV=staging`, isi kredensial Midtrans
Sandbox melalui konfigurasi privat dan nyalakan `PAYMENT_ENABLED` serta
`RYLVA_MIDTRANS_SANDBOX`. Gunakan `PAYMENT_MODE=sandbox`.

Untuk paket hosting dengan query routing, atur Payment Notification URL
di dashboard Midtrans Sandbox ke path
`/index.php?route=%2Fwebhooks%2Fmidtrans` pada origin staging HTTPS.
Endpoint POST ini memakai verifikasi signature dan pengecekan status transaksi
ke Midtrans Sandbox. Halaman staging tetap memakai autentikasi peninjau.

Jalankan `bin/cron/poll-sandbox-payments.php` setiap menit dari rilis staging
dengan PHP CLI yang dipakai hosting dan `RYLVA_ENV_FILE` menunjuk ke konfigurasi
privat rilis tersebut. Worker memeriksa kedaluwarsa, refund yang disetujui, dan
hasil refund dari gateway. Tambahkan jadwal pada crontab yang ada.

Gunakan simulator resmi QRIS untuk transaksi uji. Periksa alur pembayaran,
pembatalan saat menunggu, dan refund sampai nominal dan referensi dikonfirmasi.
Ulangi pengiriman webhook Sandbox untuk memastikan saldo dan refund hanya
tercatat sekali. Ongkir, resi, dan pelacakan masih memakai simulasi ketika vendor
kurir belum dikonfigurasi.

## Sumber resmi yang diperiksa

- [Brevo pricing](https://help.brevo.com/hc/en-us/articles/208589409-About-Brevo-s-pricing-plans)
- [Turnstile plans](https://developers.cloudflare.com/turnstile/plans/)
- [Google OpenID Connect](https://developers.google.com/identity/openid-connect/openid-connect)
- [Google web client setup](https://developers.google.com/identity/oauth2/web/guides/get-google-api-clientid)
- [Midtrans sandbox/account](https://docs.midtrans.com/docs/midtrans-account)
- [Midtrans production fees](https://midtrans.com/pricing)
- [Midtrans Access Keys dan perubahan signature](https://docs.midtrans.com/docs/access-keys)
- [Biteship testing fee policy](https://help.biteship.com/hc/en-us/articles/58286997471513-Testing-Mode-Fee-Policy)

Harga dan paket dapat berubah; sumber resmi perlu diperiksa lagi sebelum
mengaktifkan layanan berbayar atau produksi.
