# Status milestone — 28 November 2026

Zona waktu Asia/Jakarta. Penilaian berdasarkan A.12 spesifikasi v2.6, kode
aktual, laporan tes lokal dan penerimaan hosting dari pemilik.

Delta 30 November: pemilik menunda tes hosting selama gangguan akses dan
meminta backend Kategori & Atribut dikerjakan. Irisan pertama M2 kini
diimplementasikan lokal: CRUD kategori/atribut/pilihan, pemakaian, sesi/MFA,
konflik dan audit atomik, terhubung ke halaman staf. [Cakupan](taxonomy-backend-m2-2026-11-30.md).
Lanjutan 30 November: controller Produk & Varian juga sudah nyata, terhubung
ke DB untuk SKU, relasi, harga, foto dan audit. Reset filter/ikon/logo staf
telah dikoreksi. [Cakupan produk](products-backend-m2-2026-11-30.md).
Delta 1 Desember: katalog/detail publik, beranda, kategori, Koleksi Baru dan
Promo Spesial sudah terhubung ke DB. [Cakupan](public-catalog-m2-2026-12-01.md).
Endpoint/UI mutasi stok menjadi tahap berikutnya; pembelian belum terhubung.
M2 belum selesai; tabel snapshot 28 November di bawah dibaca dengan delta
ini. Sisa penerimaan M1 dan UAT hosting tidak dinyatakan lulus.

Pemilik akan upload paket gabungan **20261128_094629_352d216d** untuk UAT.
M1 belum 100%: [matriks penerimaan](m1-acceptance-2026-11-28.md) membedakan
hasil yang sudah diterima, UAT baru dan ketergantungan AC-40 pada pesanan.
[Panduan upload](../runbook/m1-combined-uat-update-2026-11-28.md).

| Tahap | Status aktual |
| --- | --- |
| M0 — Persiapan | Fondasi, staging, routing query, PDO dan alat pengujian tersedia. Latihan pemulihan hosting tetap menjadi gerbang produksi. |
| M1 — Keamanan dan akun | Masih dikerjakan. Alur inti pelanggan/email, dua SuperAdmin/MFA, audit viewer, identitas lintas halaman dan Google telah diterima untuk jalur manual yang dicatat. Pengaturan sistem dan profil/keamanan staf kini terhubung lokal dengan validasi, autentikasi ulang, audit atomik dan pengelolaan sesi; belum dipasang. Sisa penerimaan keamanan/operasional belum seluruhnya ditutup. |
| M2 — Katalog, produk, stok | Fondasi buku besar stok tersedia dan diuji lokal: 57 pemeriksaan layanan serta 9 konkurensi pada masing-masing MySQL/MariaDB. Migrasi penjagaan stok telah diterapkan pada hosting. Katalog publik/admin, CRUD produk, kalender tutup dan endpoint stok belum terhubung sebagai alur backend lengkap; reservasi/FEFO masih kerangka. |
| M3–M8 | Kontrak, skema dan prototipe tertentu tersedia; keranjang/checkout, pembayaran aplikasi, pemenuhan, refund, pengerasan menyeluruh dan peluncuran belum selesai. |

M1 belum dinyatakan selesai hanya dari kelulusan login. Kerangka controller
settings yang ditemukan pada pemeriksaan awal kini telah diimplementasikan
dan route didaftarkan. Controller katalog/produk serta layanan reservasi
juga masih kerangka. Beberapa halaman yang terlihat lengkap memakai data contoh.

## Urutan pekerjaan yang disarankan

1. Pengaturan sistem M1 tersedia dan diuji lokal. Masukkan preflight CLI dan
   PARAM-01–06 ke paket gabungan/UAT nanti. [Cakupan dan batas](system-parameters-m1-2026-11-28.md),
   termasuk parameter teknis readonly dan konsumen bisnis yang belum tersedia.
2. Profil/keamanan staf telah diimplementasikan lokal. [Cakupan](staff-profile-security-m1-2026-11-28.md).
   Masukkan STAF-01–05 ke UAT paket gabungan dan petakan sisa
   kriteria M1: pengujian pencabutan sesi/pemulihan, cron/verifikasi audit serta
   tindakan staf. Hasil lokal dan manual dicatat terpisah. Tidak perlu mengulang
   aktivasi, konversi atau jalur Google yang telah diterima.
3. Lanjutkan irisan pertama M2: kategori/atribut, CRUD produk/varian dan katalog
   publik dari sumber database yang sama, lalu sambungkan perubahan stok ke
   StockLedgerService. Kalender, reservasi dan FEFO mengikuti ketergantungan.
4. Setelah irisan yang dipilih lulus tes lokal, buat satu paket baru yang juga
   memuat perapian CAPTCHA/profil. Paket 045552 tidak perlu dipasang terpisah.

Poin di atas merupakan usulan urutan, bukan klaim seluruh M2 sudah diotorisasi
atau selesai, dan tidak mengubah alokasi kalender menjadi janji penyelesaian.

## Status rilis dan batas

Pemilik meminta pembaruan digabung untuk upload nanti. Hosting aktif tetap
`20261128_040027_3f2d8f20`, dengan Google aktif. Paket UI lokal
`20261128_045552_522a9649` belum dipasang dan sudah digantikan paket gabungan
`20261128_094629_352d216d` yang menunggu pemasangan pemilik.
Tidak ada deployment atau perubahan hosting oleh agen pada penilaian ini.

Profil hosting tetap shared-account-uat. Isolasi audit produksi yang membutuhkan
hak/akun terpisah dan latihan pemulihan belum dinyatakan terpenuhi; keterbatasan
itu tidak menghalangi pengerjaan lokal/UAT berikutnya dan tidak dihapus dari
gerbang produksi.

Rujukan: [tes manual](../testing/manual-hosting-uat.md),
[penerimaan Google](../../storage/reports/staging/manual/hosting-owner-google-registration-acceptance.json),
[fondasi stok](backend-stock-ledger-m2.md),
[cakupan UI tertunda](google-profile-polish-2026-11-28.md).
