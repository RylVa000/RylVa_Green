# Adapter Midtrans Sandbox

23 November 2026. Pilihan vendor dikonfirmasi pemilik. Keluaran ini adalah
adapter server dan bukti kontrak lokal, bukan checkout/transaksi produksi.

## Pengaktifan dan key

Constructor hanya menerima `enabled: true`, `provider: midtrans`, `mode: sandbox`
serta merchant ID, server key dan signature secret key yang terisi. Berkas
privat tetap `enabled: false`; mengisinya tidak otomatis membuat transaksi.
Client key disiapkan untuk UI Snap di tahap integrasi checkout. Panduan pemilik
ada di [persiapan layanan](../runbook/service-setup.md).

Native transport selalu menuju `app.sandbox.midtrans.com` untuk Snap atau
`api.sandbox.midtrans.com` untuk Core API. HTTPS/certificate diverifikasi,
redirect HTTP tidak diikuti, respons dibatasi 64 KiB, timeout tidak membuat
retry otomatis dan pesan error tidak menampilkan kredensial atau body provider.
`Retry-After` numerik yang wajar diteruskan sebagai metadata retry.

## Kontrak

- `createPayment`: integer rupiah, metode yang diizinkan, referensi pesanan aman,
  deadline UTC lima menit sampai tujuh hari. Referensi gateway menggabungkan
  referensi pesanan dan hash kunci percobaan. Expiry dihitung dengan start time
  eksplisit agar deadline tidak diperpanjang oleh pembulatan menit atau waktu
  pemilihan metode. QRIS memakai `other_qris`, bukan menyamakan semua e-wallet.
- URL/token pembayaran hanya diterima dari hasil provider; URL wajib HTTPS pada
  host Snap sandbox. Tidak ada QR/rekening/URL bayar buatan sendiri.
- `getStatus`: status dari API, integer rupiah, kecocokan order/merchant bila
  merchant disediakan provider, ID transaksi dan waktu UTC. Expiry yang tidak
  tersedia dilaporkan `null`, bukan dibuat dari TTL baru.
- `requestRefund`: memeriksa status/nominal lewat API, memakai `refund_key`
  stabil dan hanya mengembalikan `DIPROSES`. Penerimaan request bukan bukti dana
  telah diterima. Cumulative refund dan status refund terpisah dari status
  pembayaran asli; jumlah yang belum dapat dibuktikan memerlukan rekonsiliasi.
- Cache intent pada **satu instance** mempertahankan respons yang telah
  dikonfirmasi dan menolak reuse key dengan payload berbeda. Tidak ada retry
  tersembunyi. Idempotensi lintas proses tetap memerlukan ledger aplikasi,
  snapshot request, penyimpanan reference sebelum panggilan provider serta
  rekonsiliasi saat timeout. Cache ini bukan ledger transaksi atau bukti stok
  tidak dapat dijual ganda.
- Hasil memakai `provider: midtrans`, `environment: sandbox`, `isSimulation: true`.
  Sandbox tidak diperlakukan sebagai pembayaran produksi.

## Webhook

Midtrans kini memakai Signature Secret Key terpisah untuk digest
`SHA512(order_id + status_code + gross_amount + SignatureSecretKey)`. Tidak ada
fallback diam-diam ke Server Key. Payload asli dibatasi dan field string asli
dipakai pada perhitungan. Header tidak dianggap sebagai bukti autentikasi.

Digest tersebut tidak menandatangani semua field, termasuk `transaction_status`.
Setelah signature benar, adapter mengambil ulang status melalui API dan
memeriksa nominal serta ID transaksi. Status dari body webhook tidak dapat
mengubah hasil API. Event ID berasal dari identitas/status API dan cumulative
refund, bukan variasi field webhook yang tidak ditandatangani.

Adapter tidak mengubah tabel pembayaran/pesanan/stok. Handler aplikasi masih
memerlukan deduplikasi event, pemeriksaan snapshot nominal, transaksi stok dan
state machine, penanganan notifikasi tidak berurutan serta commit sebelum
acknowledgment. Route webhook hosting dan kelulusan vendor nyata belum diklaim.

## Pengujian

`php tools/testing/verify-midtrans-sandbox.php`: 33 pemeriksaan melalui transport
sintetis, nol panggilan jaringan. Mencakup larangan produksi, expiry, intent,
refund, signature key baru, status webhook yang dimanipulasi, merchant,
nominal pecahan, URL/path tidak aman, error provider dan timeout. Laporan:
`storage/reports/midtrans-sandbox-contract.json`.

Suite kontrak ini tidak membuktikan key valid, metode tersedia atau webhook
publik diterima. Bukti layanan nyata dipisahkan di bawah; integrasi
pesanan/checkout tetap belum selesai.

### Pemeriksaan native Sandbox, 24 November 2026

Pemilik telah mengisi konfigurasi. `tools/testing/check-midtrans-sandbox-live.php`
dijalankan satu kali dengan `--sandbox --create-session`. API menerima Server
Key: kueri status referensi acak mengembalikan authenticated not-found, lalu
Snap membuat satu sesi uji Rp1.000. Tidak ada pembayaran, perpindahan uang,
data pelanggan atau akses produksi. Token dan URL pembayaran tidak dicetak
atau disimpan pada laporan.

Bukti: `storage/reports/midtrans-sandbox-live.json`. Client Key, Signature
Secret Key, penyelesaian pembayaran, pengiriman webhook publik dan refund
belum teruji dengan provider. Jangan menganggap keberhasilan pembuatan sesi
sebagai kelulusan checkout aplikasi. Flag pengaktifan pada berkas privat
tetap `false`. Jangan mengulang pembuatan sesi hanya untuk memeriksa status
pekerjaan yang tidak berubah.

## Sumber resmi

- [Snap integration](https://docs.midtrans.com/docs/snap-snap-integration-guide)
- [Snap request fields/channels](https://docs.midtrans.com/reference/request-body-json-parameter)
- [Expiry](https://docs.midtrans.com/reference/json-objects)
- [Access Keys, perubahan 28 Oktober 2026](https://docs.midtrans.com/docs/access-keys)
- [Webhook handling](https://docs.midtrans.com/docs/https-notification-webhooks)
- [Transaction status](https://docs.midtrans.com/reference/get-transaction-status)
- [Refund](https://docs.midtrans.com/reference/refund-transaction)
