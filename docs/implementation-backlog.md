# Backlog implementasi setelah audit backend

Delta 1 Desember 2026: katalog/detail publik, beranda, kategori dan koleksi/
promo kini membaca DB yang sama dengan staf, dengan publikasi, harga/diskon,
stok tersedia, filter per SKU dan metadata PHP. [Cakupan](coverage/public-catalog-m2-2026-12-01.md).
Selanjutnya endpoint/UI mutasi stok melalui StockLedgerService. Keranjang,
checkout, BOM, reservasi/FEFO dan sisa penerimaan M1 masih terpisah. Hosting
tidak diubah dan UAT tetap ditunda.

Disusun 21 November 2026 dari kode aktual, skema uji dan baseline v2.6. Ini urutan pekerjaan proyek; bukan pengingat otomatis atau perubahan aturan bisnis. Rencana kalender tetap pada [jadwal](implementation-schedule.md).

Delta 30 November: tes hosting ditunda atas permintaan pemilik. Setelah
"Buat sekarang", backend Kategori & Atribut M2 diimplementasikan lokal dan
terhubung ke halaman staf: definisi/pilihan dari DB, validasi pemakaian,
otorisasi/sesi/MFA, konflik serta audit atomik. [Cakupan dan tes](coverage/taxonomy-backend-m2-2026-11-30.md).
Lanjutan 30 November: perapian Reset filter/ikon/logo telah diterapkan dan
backend Produk & Varian kini nyata: DB, SKU/relasi, harga/diskon, foto server,
P-24/N-19, konflik serta audit. [Cakupan](coverage/products-backend-m2-2026-11-30.md).
Sisa penerimaan M1 tetap terbuka. Langkah berikutnya katalog/detail publik
database lalu endpoint stok. Controller katalog publik masih kerangka;
mutasi stok UI/BOM/reservasi belum terhubung lengkap. Upload foto membutuhkan
GD/WebP pada hosting, yang belum terkonfirmasi tersedia.

Status 28 November: **M1 masih dikerjakan; M2 baru fondasi stok**. Pemilik
meminta pembaruan digabung untuk upload nanti, sehingga paket UI 045552 tidak
perlu dipasang terpisah. Pengaturan sistem kini terhubung dan diuji lokal,
termasuk audit atomik serta penerapan P-26/P-23; belum dipasang. Berikutnya
penutupan sisa M1 sebelum irisan katalog/produk M2. Profil/keamanan staf juga
sudah terhubung lokal: edit profil, sandi, perangkat dan aktivitas dengan audit.
[Cakupan staf](coverage/staff-profile-security-m1-2026-11-28.md).
[Cakupan parameter](coverage/system-parameters-m1-2026-11-28.md). Rincian dan batas bukti ada pada
[peta milestone](coverage/milestone-status-2026-11-28.md).

Hasil terbaru: pemilik menyelesaikan rilis 20261128_040027_3f2d8f20 dan seluruh
uji identitas lintas halaman/profil serta logout nyata. MFA-07 lulus menurut
pemilik; dua login dashboard, CAPTCHA dan pembacaan audit sebelumnya juga lulus.
Prioritas sekarang GOOGLE-01–04 memakai CUSTOMER lain. Konversi, aktivasi dan
instalasi ZIP yang sudah diterima tidak diulang. Google kini aktif menurut
pemilik; penautan pelanggan lama terlihat berhasil. Hambatan Google baru/Error
400 dilaporkan selesai. Pembuatan akun baru, logout ke login serta login Google
ulang telah dikonfirmasi lulus oleh pemilik. Berikutnya koreksi CAPTCHA awal,
tombol dan profil otomatis siap pada paket 20261128_045552_522a9649; belum
dipasang. [Panduan koreksi UI](runbook/google-profile-ui-update-2026-11-28.md).
Pemulihan Google terjadi sebelum paket ini dipasang; penyebabnya belum pasti.
Koreksi lokal dan ZIP final 20261128_040027_3f2d8f20 memiliki 58 pemeriksaan shell
pada masing-masing MySQL/query, MariaDB/query dan MariaDB/direct, serta 33
instalasi/rollback paket lulus. [Panduan update](runbook/staff-shell-session-update-2026-11-28.md).
Hosting aktif 040027 menurut penerimaan pemilik. [Tahap Google](runbook/google-login-hosting-uat-2026-11-28.md)
telah diterima untuk pendaftaran, logout dan login ulang yang dilaporkan.
Perapian UI dan sisa kasus manual tetap terpisah dari penerimaan tersebut.

Riwayat sebelum koreksi navigasi 28 November: screenshot membuktikan sesi MFA staf berhasil, tetapi
rilis 131630 berhenti pada layar verifikasi tanpa jalur dashboard. CAPTCHA
juga muncul terlambat. Koreksi navigasi, urutan CAPTCHA, CSRF dan pemulihan
sesi tersedia pada [cakupan staf](coverage/staff-auth-navigation-2026-11-28.md).
Pemasangan paket tersebut dan MFA-03/06 tingkat dashboard telah diterima
pemilik. Aktivasi/konversi tidak diulang.
Ringkasan dashboard tetap contoh; login Google menyusul akses staf ini.

Keputusan terbaru: pemilik memilih memakai kedua CUSTOMER AKTIF yang sekarang
dan menyiapkan konversi menjadi SuperAdmin. [ADR-008](adr/ADR-008-initial-superadmin-customer-conversion.md)
menggantikan usulan email staf baru. Tool CLI privat dan
[panduan satu file](runbook/initial-superadmin-conversion.md) tersedia. Pemilik
sudah melaporkan konversi dua akun berhasil, delapan baris sesi dicabut,
audit valid checked 2/lastId 2/anchor used, serta worker processed 2.
Pemilik kemudian menyatakan kedua akun sudah aktif: MFA-02 lulus menurut
pemilik. ID/profil tetap disimpan, sesi/kredensial lama dicabut, aktivasi baru
melalui sandi dan TOTP telah selesai.
Bootstrap normal tetap menolak alamat terdaftar; tidak perlu mengubah konfigurasi
pemegang. Berikutnya MFA-03 login staf masing-masing dengan sandi dan TOTP
serta pembacaan Audit Log. Pastikan 10 kode cadangan disimpan privat;
penggunaan kode/pemulihan MFA-04 belum diuji. Jangan ulang apply/aktivasi.
Google pelanggan kemudian memakai akun CUSTOMER lain.

MFA-01 hosting: rilis 20261127_131630_65b3ca3d sudah terkonfirmasi aktif.
Konfigurasi dua pemegang valid, tetapi bootstrap awal tidak tersedia meskipun
jumlah SuperAdmin 0: kedua email pemegang sudah dipakai CUSTOMER AKTIF sesuai
diagnosis pemilik. Konversi khusus kemudian berhasil sesuai hasil di atas;
bootstrap biasa tetap tidak digunakan untuk mengubah peran melalui SQL.

Konfirmasi keamanan berikutnya: penolakan sandi sebelum reset, penolakan
tautan reset yang sudah dipakai, dan akses privat setelah logout telah lulus
menurut pemilik. Lanjut MFA-01: periksa rilis aktif, konfigurasi dua pemegang
di config privat hosting dan --check bootstrap sebelum membuat akun/undangan.
Login Google menyusul MFA staf. Pencabutan sesi perangkat lain, audit harian
dan isolasi audit produksi tetap belum ditutup oleh hasil tiga tes ini.

Konfirmasi berikutnya 27 November: email pemulihan, reset sandi, login sandi
baru dan pemberitahuan telah lulus menurut pemilik (RESET-01/02). Berikutnya
tes penolakan sandi lama/tautan bekas dan akses setelah logout, lalu setup dua
SuperAdmin dengan MFA dan login Google; keduanya diminta pemilik. Kelengkapan
konfigurasi Google/dua pemegang akun sudah diperiksa lokal tanpa menampilkan
rahasia, tetapi setup provider/MFA hosting belum dinyatakan lulus. Kasus dan
status terbaru ada pada [panduan manual](testing/manual-hosting-uat.md).

Hasil manual terbaru 27 November: pemilik mengonfirmasi alur ganti email,
pemberitahuan ke email lama, dan login email baru lulus. Pendaftaran/verifikasi/
login juga telah lulus. Seluruh langkah dan hasil kini tersimpan pada
[tes manual hosting/akun](testing/manual-hosting-uat.md), dengan
[template jurnal ulang](testing/manual-uat-session-template.md). Berikutnya
RESET-01/02 (lupa/reset sandi dengan email baru aktif). Waktu penerimaan OTP
pertama <5 detik dan resend sekitar 1 menit dilaporkan; durasi loading web
terbaru dan ID pemasangan paket resend belum dikonfirmasi secara eksplisit.
Jangan menutup temuan performa UI hanya berdasarkan waktu penerimaan email.
Catatan masalah awal di bawah tetap menjadi riwayat, bukan status ganti email
yang sekarang telah diterima pemilik.

UAT hosting 27 November pada rilis 20261127_091648_d11c6766: pemilik menerima
email registrasi, berhasil verifikasi dan login. Dua temuan perlu dituntaskan
dalam M1: loading resend sekitar 30 detik sebelum berhasil, serta OTP ganti
email belum diterima. Perubahan email sudah memiliki backend; penyebab belum
terkonfirmasi. Pemeriksaan berikutnya adalah status outbox melalui
`deploy/hosting-self-service/check-email-change-delivery.sql` dan pesan UI
pemilik. Bukti `storage/reports/staging/manual/hosting-owner-auth-uat.json`.

Tindak lanjut performa: kirim ulang registrasi/ganti email kini diterima melalui
antrean tanpa menunggu SMTP di HTTP. 149 tes per engine MySQL/MariaDB dan 95 tes
browser query routing lulus. Paket 20261127_131630_65b3ca3d siap diuji pemilik;
belum dilaporkan terpasang. Jadwal cron harus dijeda lalu diarahkan ke rilis
baru. Bukti dan batas pengukuran ada pada
[cakupan performa resend](coverage/auth-resend-performance-2026-11-27.md).

Pembaruan 27 November: [penguatan audit](coverage/audit-hardening-m1-2026-11-27.md)
menambahkan migrasi 0005 untuk hash berversi, gateway INSERT-only yang atomik
dengan bisnis, generator/pemeriksa grant serta penguatan jangkar cron. Rantai
historis tidak diubah. Implementasi lokal tersedia; penerapan dan pembuktian
isolasi database/filesystem, jadwal/peringatan serta UAT hosting masih terbuka.
Cutover mengikuti [runbook](runbook/audit-hardening-and-cutover.md).

Lanjutan 26 November: issue setup Impeccable diperbaiki dan pembaca Audit Log kini
terhubung ke backend. SuperAdmin melihat seluruh audit, Admin hanya miliknya;
pembacaan serta autentikasi staf dicatat pada rantai. Lihat
[cakupan pembaca audit dan setup](coverage/audit-reader-and-design-setup-m1.md).
Pembatasan hak database audit dan formula hash baru dilanjutkan pada pembaruan
27 November di atas; gerbang hosting tetap terbuka.

Pembaruan 26 November: UI manajemen staf memakai API server; pemulihan SuperAdmin
dua akun dan pengajuan/anonimisasi pelanggan tersedia lokal. Fondasi stok M2 dari
sesi lain telah direkonsiliasi, ditambah perlindungan reservasi, batch dan migrasi
0004. Pengajuan pelanggan memerlukan migrasi 0003. Lihat
[review spesifikasi dan batas kelulusan](coverage/account-lifecycle-and-stock-review-2026-11-26.md).
M1 tetap dikerjakan dan M2 baru fondasi; UAT/cron/izin database audit serta batch
hosting belum selesai. Jangan memakai catatan 24 November di bawah sebagai status
terbaru fitur-fitur tersebut.

Pembaruan 24 November: bootstrap dua SuperAdmin melalui CLI, aktivasi MFA,
alamat dan perubahan email sudah tersedia di lokal. Key Google/Midtrans telah
terisi; API menerima Server Key Sandbox dan membuat satu sesi Snap uji.
Client Key, signature provider dan checkout/webhook aplikasi belum dinyatakan
selesai. Server dan UI Google OIDC kini tersedia lokal dengan transport
sintetis yang diuji; UAT Google nyata masih menunggu batch hosting. Lihat
[bukti rinci M1](coverage/backend-account-access-m1.md) dan
[kontrak Google](architecture/google-oidc.md). Dua pemegang akun awal telah
diisi dan divalidasi privat; tidak ada bootstrap/deployment hosting pada
penambahan ini.

| Urutan | Tahap | Pekerjaan konkret | Berkas/modul utama | Kriteria penerimaan / prasyarat |
| --- | --- | --- | --- | --- |
| 1 | M0 | Selesai untuk snapshot M0; jalankan ulang CI pada perubahan M1. | `.github/workflows/backend-ci.yml`, `tools/testing/` | Run 44965848392 lulus empat job: PHP 8.2/8.3 dan struktur MySQL 8.4/MariaDB 11.8.6. |
| 2 | M0 | PDO sudah terverifikasi; lanjutkan latihan pemulihan hosting sebelum gerbang produksi. | `deploy/`, `tools/testing/verify-ftp-staging.cjs`, `verify-backend-staging.cjs`, `verify-query-navigation.cjs` | Pemilik memasang rilis manual; host database dikoreksi ke loopback. API HTTPS membuktikan PDO, sesi/CSRF dan kebijakan. Pengulangan suite navigasi penuh masih mengalami timeout; tidak memakai hasil M0 sebagai kelulusan M1. |
| 3 | M1 | Dikerjakan: hash kata sandi, sesi database, cookie aman, CSRF dan pembatasan percobaan server. | `Infrastructure/Security/`, `Http/Middleware/`, `sesi_login`, `batas_laju_permintaan` | Sesi/CSRF/rate limit diuji lokal. Keputusan pengguna: RL-01 20/IP dan 5/akun per 15 menit; RL-02 staf tetap terpisah. Lihat ADR-003 dan bukti M1. |
| 4 | M1 | Registrasi/login/logout pelanggan, verifikasi email dan pemulihan akun. | `Http/Controllers/Auth/`, `kode_verifikasi`, `antrean_keluar` | Respons generik mengikuti baseline dengan pengecualian email pemulihan belum terdaftar sesuai ADR-004. Kode/token dibatasi dan sekali pakai; penyampaian email memerlukan konfigurasi SMTP. Input tidak hilang saat kegagalan yang bisa dipulihkan. |
| 5 | M1 | Login staf, TOTP MFA, kode pemulihan, otorisasi peran/kepemilikan dan autentikasi ulang. | `TotpMfaService`, `SecretBoxCrypto`, middleware staf/MFA/role | Tindakan tidak sah ditolak server; rahasia terenkripsi; isolasi akun pelanggan/staf dan dua pihak untuk tindakan terkait dipenuhi. |
| 6 | M1 | Hubungkan Profil Akun, identitas eksternal dan persetujuan yang memiliki versi. | Akun pelanggan, `identitas_eksternal`, `log_audit` | Kebijakan publik final dan metadata persetujuan tersedia; OAuth perlu client/redirect nyata. Jangan menganggap badge UI sebagai bukti verifikasi server. |
| 7 | M2 | Katalog/kategori/atribut/varian/panduan dari sumber database yang sama untuk publik dan staf. | Controller katalog, repository, `produk`, `varian_produk`, kategori/atribut | Filter/sort/pagination tervalidasi; produk tidak aktif ditolak; admin CRUD dan izin benar. Data awal dump tetap fixture sampai dikonfirmasi pemilik. |
| 8 | M2 | Satu layanan transaksi stok untuk saldo lokasi, counter ringkasan dan buku besar. | `Domain/Stock/Services/`, `TransactionManager`, tabel saldo/mutasi | Uji stok terakhir dengan koneksi serentak; tidak ada saldo negatif/komit ganda. Tangani varian NULL dan cek pasangan produk–varian; penguatan skema memerlukan migrasi bernomor. |
| 9 | M2 | Resep, kebutuhan opsi/snapshot bahan, batch/FEFO dan paket berkebun. | `Domain/BouquetCustomization/`, `FefoBatchAllocatorService`, tabel resep/komponen | Bahan tidak dihitung dua kali; stok jual dan bahan terpisah; alokasi komponen atomik dan pembatalan memulihkan sesuai pemicu sah. |
| 10 | M3 | Keranjang tamu/akun dan penggabungan, Wishlist serta validasi ulang server. | Controller Cart/Wishlist, tabel keranjang/daftar keinginan | Identitas produk/varian, kuantitas dan harga server benar; konflik dan barang hilang memiliki pemulihan; otorisasi kepemilikan diuji. |
| 11 | M3 | Checkout dengan alamat, quote vendor, tanggal/slot dan pembuatan pesanan idempoten. | Checkout, adapter kurir, snapshot pesanan/reservasi | Vendor/area siap; aturan mudah layu/campuran divalidasi; perubahan biaya memerlukan persetujuan ulang; retry tidak membuat pesanan ganda. |
| 12 | M4 | Adapter pembayaran nyata, webhook terverifikasi, state machine, COD dan rekonsiliasi. | `VendorPaymentGatewayAdapter`, `PaymentConfirmationAlgorithm`, `Domain/Orders/StateMachine/` | Vendor sandbox tersedia; uji signature/API mismatch, replay, nominal lebih/kurang/ganda, kedaluwarsa dan commit sebelum acknowledgment. Mock M0 bukan kelulusan tes vendor. |

M5–M8 tetap mengikuti jadwal: pemenuhan/pengiriman, pembatalan/refund/komplain, notifikasi/pengerasan, lalu UAT dan keputusan rilis. Belum ada percepatan estimasi atau perubahan cakupan karena fondasi lokal selesai lebih awal.

Setiap baris ditutup dengan hasil yang dijalankan, izin/validasi server, pemulihan kegagalan, bukti tes dan dokumentasi. Keberadaan file, mock atau halaman pratinjau tidak cukup untuk menandai modul bisnis selesai.
