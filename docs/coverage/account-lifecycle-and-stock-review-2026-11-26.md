# Pemeriksaan akun, audit dan fondasi stok — 26 November 2026

Cakupan: rekonsiliasi implementasi lintas sesi terhadap baseline v2.6, terutama
6.3.5, 11, 13.2, 13.3, 15.1, D-18, BR-05, P-23, P-34 dan P-35.
Seluruh perubahan dan pemeriksaan pada dokumen ini berada di lokal.

## Hasil rekonsiliasi

| Ketentuan | Implementasi dan batasnya |
| --- | --- |
| Undangan Admin dan aktivasi MFA, 13.2.1–2 | UI memakai API server, konfirmasi sandi SuperAdmin, tautan sekali pakai 24 jam. UI menyatakan email diantrekan; tidak mengklaim penerimaan. |
| Penonaktifan, 13.2.4 | Sesi dicabut dan muatannya dibersihkan; penugasan pesanan nonterminal dan produksi yang belum selesai dilepas ke antrean. Riwayat dan status bisnis tidak ditulis ulang. |
| Reset MFA Admin, 13.2.5 / N-17 | Konfirmasi pemeriksaan identitas, alasan, reautentikasi, pencabutan sesi, penghapusan sandi/MFA lama, undangan aktivasi ulang serta notifikasi keamanan terpisah dalam transaksi yang sama. |
| Pemulihan SuperAdmin, D-18 / 13.2.5 | Dua pemegang akun: pemilik mengajukan dari sesi yang hanya lolos sandi, membuktikan kode email; SuperAdmin lain dengan MFA aktif memeriksa identitas dan mengonfirmasi sandinya. Tidak boleh menyetujui sendiri. Lihat penafsiran di bawah. |
| Penghapusan pelanggan, 6.3.5 | Pengajuan tersimpan dan tidak langsung menghapus akun; SuperAdmin memproses setelah konfirmasi sandi dan alasan. Pesanan aktif, pembayaran yang perlu ditinjau/sengketa, refund belum selesai, serta komplain berjalan menahan anonimisasi. |
| Privasi dan retensi, 15.1 / P-34 | Profil, alamat, identitas eksternal, keranjang, wishlist, sesi, kode verifikasi dan payload notifikasi akun dibersihkan/diubah identitasnya. Baris akun dan riwayat transaksi dipertahankan; snapshot transaksi historis dipertahankan mengikuti kebijakan retensi. Retensi otomatis dan legal hold masih pekerjaan lanjutan. |
| Audit, 13.3 | Mutasi yang memakai layanan audit atomik dan diserialkan. Verifier memeriksa seluruh rantai termasuk sebelum jangkar; jangkar tetap mendeteksi pemotongan ekor. Jangkar rusak menghentikan cron dan tidak diganti otomatis. |
| Stok, BR-05 / 11 | Mutasi saldo lokasi, counter, batch dan buku besar atomik; savepoint melindungi transaksi pemanggil dari kegagalan parsial. Penjualan melindungi reservasi pesanan lain. Reservasi yang dikomit wajib sesuai pesanan, metode, produk/varian, lokasi dan kuantitas, lalu ditandai COMMITTED dalam transaksi yang sama. |
| Batch | Batch ditarik/kedaluwarsa tidak dapat dijual; penghapusan stok rusak tetap dimungkinkan. Alokasi FEFO otomatis belum tersambung. |
| Penyesuaian di atas P-23 | Ditolak dengan `STOCK_APPROVAL_REQUIRED` sampai alur maker-checker persediaan terhubung. Mengisi `approverId` saja tidak memberikan izin. Baseline batas 20 unit dipakai pada layanan ini. |
| Skema stok | Migrasi 0004 menambah CHECK saldo/sisa batch nonnegatif, keunikan varian NULL per lokasi, dan FK pasangan produk–varian. Preflight hanya baca wajib dilakukan pada data yang sudah ada. |

## Penafsiran dua akun SuperAdmin

Pemilik meminta dua akun pemegang akses persetujuan sebagai cadangan apabila satu
kehilangan akses. Implementasi lokal memakai dua orang: pemilik akun sebagai
pengaju (sandi + kode email), serta pemegang SuperAdmin lain sebagai penyetuju
(MFA + sandi ulang + pemeriksaan identitas). Sesi pending MFA tidak mendapatkan
hak operasional. Bukti sandi diikat ke kredensial saat login, kode email lima
menit/maksimum lima percobaan; permintaan berlaku 24 jam. Perubahan kredensial
membuat bukti/permintaan lama tidak dapat dipakai. Pendaftaran ulang menghasilkan
sepuluh kode cadangan baru dan tidak otomatis login.

Penafsiran ini telah disetujui pemilik secara eksplisit pada 26 November 2026.
Keputusan dan batas prosedur darurat dicatat pada
[ADR-005](../adr/ADR-005-two-owner-superadmin-recovery.md).

## Pemetaan stok yang diperjelas

- `riwayat_perubahan_stok_produk.saldo_setelah_mutasi` adalah saldo produk/varian
  **di lokasi tersebut**, sebagaimana komentar kolom skema kanonis.
- `varian_produk.jumlah_stok_varian` adalah total saldo varian lintas lokasi;
  `produk.jumlah_stok_jual` adalah total saldo produk. Untuk produk bervarian,
  counter produk mengagregasi seluruh varian. Ini pemetaan implementasi atas
  komentar skema dan konsistensi saldo, bukan aturan harga/penjualan baru.
- Kode checkout/reservasi berikutnya harus mengunci baris produk yang sama;
  kode checkout/refund berikutnya juga harus mengunci akun pelanggan sebelum
  membuat transaksi baru agar konsisten dengan anonimisasi.

## Migrasi dan pemasangan

- `0003_customer_deletion_request.sql`: waktu pengajuan penghapusan pelanggan.
  Tanpa kolom tersebut, kemampuan pengajuan tetap nonaktif dengan pesan aman.
- `0004_stock_balance_guards.sql`: penguat stok; DDL diuji pada skema kosong
  terisolasi dengan data fixture. Untuk database berisi data, jalankan
  `docs/runbook/stock-guards-preflight.sql` dahulu. Rekonsiliasi duplikasi atau
  pasangan tidak sah sebelum ALTER; migrasi tidak menghapus/menggabungkan data.
- DDL memakai akun migrasi terpisah, tidak diimpor ulang dari dump awal. MySQL
  dapat melakukan commit DDL per pernyataan; periksa bagian yang sudah diterapkan
  jika pemasangan terhenti. Jangan mengulang seluruh migrasi secara membabi buta.
- Belum ada paket, transfer, migrasi hosting, bootstrap pemilik, atau email nyata
  yang dijalankan untuk pekerjaan ini. Rilis terakhir tercatat tetap
  `20261122_105340_9cd8b287`.

## Batas kelulusan

Lanjutan: [pembaca audit dan setup](audit-reader-and-design-setup-m1.md) menutup
antarmuka pembaca dan pencatatan autentikasi staf yang disebut terbuka pada
snapshot review ini. Batas database audit, formula historis dan UAT hosting
di bawah tetap berlaku.

M1 belum boleh diberi label selesai produksi: pembatasan hak akun database audit,
isolasi penyimpanan/akun audit, cakupan audit seluruh peristiwa staf serta
antarmuka pembaca audit masih perlu ditutup. Formula hash mengikuti trigger
kanonis; kolom alasan dan request ID belum masuk formula historis tersebut.
UAT SMTP/Turnstile/Google, konfigurasi cron, bootstrap dua pemilik dan pemulihan
hosting tetap memerlukan batch yang diotorisasi.

M2 baru memiliki fondasi buku besar. Belum ada endpoint katalog/stok produksi,
FEFO otomatis, paket atomik, bahan buket, atau workflow persetujuan stok besar.
Tidak ada harga, stok, pembayaran atau inventaris demo yang diterbitkan.

`StaffRecoveryService.php` duplikat dihapus setelah pencarian memastikan tidak
ada pemanggilnya. Layanan yang dipakai adalah `SuperAdminRecoveryService`.

## Bukti

Hasil yang dijalankan pada 26 November 2026:

| Pemeriksaan | MySQL | MariaDB |
| --- | --- | --- |
| Audit berantai | 30 lulus | 30 lulus |
| Layanan manajemen staf | 36 lulus | 36 lulus |
| API manajemen staf | 39 lulus | 39 lulus |
| Pemulihan SuperAdmin | 19 lulus | 19 lulus |
| Pengajuan dan anonimisasi pelanggan | 20 lulus | 20 lulus |
| Regresi autentikasi HTTP | 145 lulus | 145 lulus |
| Layanan buku besar stok | 57 lulus | 57 lulus |
| Konkurensi stok proses terpisah | 9 lulus | 9 lulus |

Browser dengan backend PHP/MySQL: **36 pemeriksaan lulus pada URL langsung**
dan **36 pada mode query hosting**, termasuk alur dua pemilik sampai MFA baru,
pengajuan penghapusan dan pencabutan sesi pelanggan setelah anonimisasi.
Screenshot desktop/ponsel dan dialog telah diperiksa. Lint PHP lulus untuk
231 berkas; sintaks JavaScript yang disentuh dan pemeriksa workflow CI lulus.
Pemeriksa desain hanya menghasilkan advisory pada shell/palet existing,
tanpa temuan pemblokir pada perubahan ini.

Laporan hasil lokal berada di `storage/reports/foundation/` (diabaikan Git):
`audit-chain-*.json`, `staff-management-*.json`, `superadmin-recovery-*.json`,
`customer-deletion-*.json`, `stock-ledger-*.json`, `stock-concurrency-*.json`,
dan `staff-management-browser/{direct,query}/tests.json` beserta screenshot.
Runner database berurutan dan satu browser headless pada satu waktu.
CI telah ditambah perintah regresi ini; kelulusan CI remote belum diverifikasi.
