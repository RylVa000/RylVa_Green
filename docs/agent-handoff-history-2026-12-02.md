# Handoff aktif RylVa Green

Snapshot **2 Desember 2026, Asia/Jakarta**. Workspace `D:/rylva-green`,
Windows PowerShell. Dokumen ini menggantikan ringkasan kronologis lama;
[arsip riwayat](agent-handoff-history-2026-11-28.md) tetap tersedia.

## 1. Mulai dari sini

**Cadangan sebelum pemindahan PHP ke port 4178, 2 Desember:** versi prototipe
asli disalin ke `storage/backups/preview-4178-20261202-130323-243954/` dan
dikemas sebagai ZIP bernama sama. Salinan berjalan di
`http://127.0.0.1:4179/`; ZIP menyertakan `start-preview.cmd`.
Checksum 440 berkas sumber diverifikasi. Pengujian browser membandingkan
lima tab Tambah Produk, panel Kesiapan produk, tombol, dan interaksi draf
terhadap port 4178. Keadaan sementara dalam tab ada di origin asal.

Rencana pemilik adalah menjadikan 4178 port utama PHP/database dengan UI
prototipe asli. Siapkan sambungan ke API dari editor dan komponen yang sudah
ada sebelum perpindahan port. Pemindahan dan perubahan UI belum diterapkan
pada tahap backup ini.

**Aktivasi lokal, 2 Desember:** `bash ./start-local.sh` dari Git Bash di root
proyek (atau `./start-local.cmd` pada PowerShell) menyalakan MariaDB fixture
13368, prototipe 4178 dan PHP 4186 di latar belakang. Skrip memakai kembali
data/server yang sehat. Metadata fixture dipilih lewat file lokal yang
diabaikan Git: `storage/cache/local-review/runtime.json`. Cache yang hilang
tidak diatasi dengan reset atau pembuatan ulang database otomatis.
Login review Admin melalui `http://127.0.0.1:4186/__local/catalog-admin`, tekan
Buka Admin lokal. Terverifikasi API staf 200 setelah login, anonim 401 dan
tanpa request Cloudflare. Tidak ada perubahan frontend atau keamanan hosting.
[Panduan lokal](runbook/local-catalog-review.md).

**Arahan mengikat terbaru pemilik:** seluruh desain frontend mengikuti versi
fix pada `http://127.0.0.1:4178/`. Jangan menyederhanakan layout saat memasang
backend. Jika kebutuhan fungsi mengharuskan perubahan frontend, minta izin
terlebih dahulu dengan alasan dan bagian terdampak, kecuali diminta langsung
pemilik. Jangan mengubah port 4178 agar cocok dengan versi backend. Aturan
tersimpan di `AGENTS.md` dan `DESIGN.md` untuk seluruh halaman.

Pengembalian Produk mengisi template HTML dan CSS incumbent, memulihkan
empat ringkasan, tiga tab kerja, tujuh kolom tabel, foto, harga SKU, filter
serta detail bertab. `products-entry.js` menyimpan template sebelum loading;
`products-catalog-view.js` mengisinya. `StaffCatalogProjection` menyediakan
ringkasan/foto/kategori/harga/stok lokasi dari DB. Tidak ada mutasi stok baru.
Lihat `docs/coverage/products-design-preservation-2026-12-01.md`.
Runner fixture untuk engine yang sama harus berurutan: tahap setup memakai
file penunjuk schema bersama; paralel dapat menabrakkan migrasi fixture.


**Koreksi terbaru atas laporan pemilik, 1 Desember:** tautan Admin port 4178
sebelumnya menunjuk prototipe dalam memori, sedangkan katalog port 4186
membaca database. Ini penyebab produk yang ditambahkan tidak terlihat.
Gunakan `http://127.0.0.1:4186/__local/catalog-admin`, tekan Buka Admin lokal,
lalu simpan produk di halaman Produk PHP. Data prototipe tidak diimpor;
isian lama yang masih terbuka perlu disalin dan disimpan ulang.
[Panduan lokal](runbook/local-catalog-review.md).

Navigasi lengkap dan delapan ilustrasi kategori beranda dikembalikan.
Kelompok menu memakai filter `domain` yang dibatasi enum, termasuk keadaan
kosong; definisi kategori asli tetap dipakai oleh filter/direktori. Wishlist
guest memakai daftar ID produk publik dari DB, terpisah dari prototipe, dan
ikon Wishlist/Keranjang dipertahankan. Keranjang belum mengirim transaksi.
Badge stok berada di sudut bawah foto, terpisah dari diskon dan judul.
Koleksi Baru/Promo memakai judul katalog ringkas; pengurutan harga eksplisit
di Koleksi Baru kini dihormati. Diskon tetap dievaluasi PHP per SKU/periode.

Router review hanya localhost dan database fixture, memakai autentikasi
sandi/TOTP normal; tidak terdaftar di kernel dan tidak dipaketkan. Dua akun
SuperAdmin hosting tidak diubah. Server PHP lokal 4186 dan MariaDB 13368
tetap tersedia untuk pemilik. Port 4178 tetap prototipe, bukan Admin DB.

Laporan koreksi: `storage/reports/foundation/public-catalog/corrections-summary.json`.
Koreksi lulus: 50 layanan per engine, 61 browser query per engine, 60 browser
MariaDB direct, 18 alur Admin-ke-publik per engine. Regresi prototipe 19/13/6,
lint 272 PHP dan workflow lulus. Checksum 24 sumber browser cocok. MySQL uji
13367 yang dinyalakan untuk verifikasi telah dihentikan; MariaDB 13368 dan
server review 4186 tetap aktif untuk pemilik.
Angka dan ZIP pada snapshot sebelumnya di bawah adalah riwayat sebelum
koreksi. ZIP review `20261201_104046_2c394d44` **tidak memuat koreksi ini**;
jangan menyatakannya sebagai paket final terbaru. Belum ada upload hosting.
Prioritas berikutnya: pemilik meninjau ulang alur Admin ke publik pada port
4186, baru lanjut endpoint/UI mutasi stok melalui StockLedgerService.

**Preview lokal dibuka atas permintaan pemilik, 1 Desember:** PHP tersedia di
`http://127.0.0.1:4186/pages/public/catalog.html` (rute direct), memakai fixture
MariaDB terisolasi port 13368 dengan data uji. Ini bukan DB/env hosting.
Launcher lokal yang diabaikan Git: `storage/cache/local-catalog-preview.cjs`;
metadata PID/status di `storage/reports/local-catalog-preview.json`.
Server sengaja ditinggalkan aktif untuk dilihat pemilik. Catatan penghentian
fixture di bawah adalah keadaan setelah tes, sebelum permintaan preview ini.
Jangan menghentikannya saat pemilik masih meninjau. Halaman publik dapat
dibuka tanpa login; ini bukan setup baru pemegang SuperAdmin atau provider.

**Lanjutan terbaru, 1 Desember:** pemilik meminta "lanjutkan". Katalog dan
detail publik sudah membaca database yang sama dengan halaman staf, termasuk
beranda, kategori, Koleksi Baru dan Promo Spesial. Harga efektif/diskon/stok/
atribut dihitung di PHP per SKU; produk nonaktif/di luar periode tayang dan
SKU nonaktif tidak ditampilkan. Metadata/canonical routing query mengikuti DB.
Kategori utama/sekunder dan turunannya, filter bertipe, pagination serta
infinite scroll/tombol muat tersedia. Galeri dan perawatan mempertahankan
desain. Foto nonpublik dilindungi. Tidak ada fallback ke produk contoh saat
gagal; filter URL dan retry dipertahankan.

Kartu dan detail memiliki tautan yang terlihat pada mobile. Harga promo
statis beranda disembunyikan; tren mingguan serta klaim rekomendasi contoh
tidak dinyatakan sebagai data nyata. Pembelian/wishlist contoh/kuotasi belum
aktif pada enam halaman yang dihubungkan, sehingga produk DB tidak masuk ke
keranjang simulasi. Ini **irisan baca M2**, bukan penyelesaian checkout.

Implementasi baru: `PublicCatalogQuery.php`, `PublicCatalogRepository.php`,
controller publik nyata, `public-catalog-adapter.js`, `public-catalog.js`,
penjagaan foto pada `ProductAdminController` dan metadata di `PageMetadata`.
[Cakupan lengkap](coverage/public-catalog-m2-2026-12-01.md),
[tes manual PUB-01–11](testing/manual-public-catalog-m2.md).
Laporan akhir: `storage/reports/foundation/public-catalog/summary.json`.

Hasil akhir: MySQL/MariaDB masing-masing **40 layanan katalog publik dan 47
browser query**; MariaDB direct 46 browser. Regresi Produk staf 52 layanan/
43 browser dan autentikasi HTTP 149 per engine lulus. Prototipe katalog 19,
detail 13 dan beranda 6 kelompok; metadata 911 pada 54 halaman, lint 271 PHP
serta validasi workflow lulus. Sepuluh screenshot dan 21 checksum sumber per
konfigurasi browser. Tidak ada provider nyata, deploy, commit atau push.
Kedua database fixture dan server preview milik sesi sudah dihentikan; port
13367, 13368 dan 4185 diperiksa tertutup. Jangan menganggap fixture berjalan.

Artefak review terbaru tanpa env privat:
`storage/reports/staging/rylva-staging-20261201_104046_2c394d44.zip`, 822 berkas,
SHA-256 `868a032f705fe67aadedb36b6df061aa4280165619eefdbb30050ee80cf049ab`.
Artefak review 30 November di bawah merupakan riwayat. Ini tetap bukan paket
installer manual siap upload; jangan mengganti ZIP M1 lama dengan isi baru.

**Langkah berikut: endpoint dan UI mutasi stok melalui StockLedgerService**,
dengan otorisasi, audit dan idempotensi. Jangan mengulang implementasi katalog
atau menganggap stok/checkout/BOM/reservasi/FEFO selesai. Tidak ada migrasi,
perubahan env/provider, cron baru atau deployment hosting pada sesi ini.
UAT hosting tetap ditunda dan ZIP manual M1 094629 belum memuat M2.

Bagian 30 November berikut menjadi riwayat irisan produk; pernyataan langkah
"katalog berikutnya" di sana sudah dipenuhi oleh lanjutan 1 Desember.

**Arahan pemilik terbaru, 30 November:** rapikan Reset filter, ikon menu yang
berulang dan logo staf, lalu kerjakan bagian selanjutnya. Koreksi berlaku pada
kategori live/preview serta shell bersama. Logo resmi memiliki wordmark gelap
untuk sidebar terang; 17 tujuan menu memakai ikon berbeda. Perbaikan responsif
juga menjaga menu mobile tertutup dan header akun tidak menimpa breadcrumb.

Backend **Produk & Varian** kini tersedia, mengikuti backend Kategori & Atribut:
`ProductInput/Repository/Relations/Service`, `CatalogStaffAccess`,
`CatalogMediaStorage`, controller nyata dan `products-entry/products-backend.js`.
CRUD DB, SKU unik lintas tabel, atribut/kategori, diskon WIB/UTC, P-24/N-19,
foto encode ulang, sesi/MFA/CSRF, konflik, referensi dan audit atomik sudah
terhubung. Stok hanya dibaca dari StockLedgerService; snapshot pesanan tidak
diubah. [Cakupan dan batas](coverage/products-backend-m2-2026-11-30.md),
[tes manual berikutnya](testing/manual-products-m2.md).

MySQL/MariaDB masing-masing lulus **52 layanan Produk, 43 browser Produk,
36 browser Kategori, 58 shell pada 19 halaman dan 149 autentikasi HTTP**.
Produk memiliki 11 screenshot per engine, 19 checksum sumber, tanpa exception
JS. Lint 268 PHP, validasi workflow serta penolakan unggahan tanpa GD lulus.
Laporan final `storage/reports/foundation/products/summary.json`; kategori tetap
memiliki hasil layanan 52 per engine dari irisan sebelumnya. Kedua fixture
database milik sesi dihentikan sesudah tes; jangan menganggap server tersedia.

**Prasyarat unggahan hosting:** daftar modul PHP CLI terakhir dari pemilik
belum memuat GD. Periksa PHP web/GD dengan WebP saat akses pulih. Jangan
menonaktifkan validasi foto. Media rilis manual disimpan pada folder privat
`shared/catalog-media`, di luar rilis, agar bertahan saat upgrade. Backup media
bersama DB. CLI cleanup yatim tersedia, belum dipasang pada cron hosting.

Berikutnya **katalog/detail publik dari DB yang sama**, lalu endpoint mutasi
stok memakai StockLedgerService. BOM, kalender, reservasi/FEFO dan checkout
tetap belum selesai. Jangan menyatakan seluruh M2 selesai.
Jangan meminta pengulangan tes jaringan atau menunggu hosting untuk pekerjaan
lokal. Penundaan UAT tidak menyatakan M1 lulus.

Kode kategori/atribut dan produk 30 November **belum berada di ZIP M1 094629**. Paket
itu tetap snapshot lama dengan checksum semula; jangan mengubah isinya atau
menyatakan fitur M2 terpasang karenanya. Belum dibangun ZIP manual baru untuk
perubahan ini. Saat menyiapkan deployment berikutnya, buat ID/checksum baru
dan periksa parent/env yang benar sesuai keadaan hosting saat itu.

Artefak **review staging saja**, tanpa env privat:
`storage/reports/staging/rylva-staging-20261130_140152_ffbb1892.zip`, 817 berkas,
SHA-256 `7997a5cb9356a31a420948c0aae5e2089d3e672f72450c7f8abda4c1e825a4cc`.
Ini bukan installer manual siap untuk menggantikan ZIP M1; tidak diunggah.

**Gangguan terbaru, 30 November:** website dan panel hosting timeout menurut
screenshot/pemilik. DNS pemeriksaan masih mengarah ke `103.52.110.218`;
HTTP/HTTPS domain dan HTTP panel tidak membentuk koneksi dalam batas lima
detik. Penyebab server/jaringan/firewall belum dipastikan. Pemilik sudah
menguji jaringan seluler dan melaporkan tetap unreachable. Langkah berikut
adalah meminta administrator memeriksa server, jaringan/firewall dan layanan
web; jangan mengulang permintaan tes jaringan yang sama. UAT hosting menunggu
akses pulih; tidak ada deployment atau
perubahan server oleh agen. [Bukti dan tindak lanjut](coverage/hosting-connectivity-2026-11-30.md).
Perangkat kedua mula-mula diuji pada Wi-Fi yang sama, kemudian jaringan
seluler juga dilaporkan gagal. Operator seluler dan hasil tiap URL pada
seluler tidak dirinci; jangan menyatakan akar masalah atau ISP tertentu
sudah terbukti. Tidak ada perubahan kode untuk gangguan koneksi ini.

Handoff disiapkan atas permintaan pemilik. Sebelumnya pemilik meminta satu
paket gabungan, mengatakan akan mengunggahnya, lalu menanyakan apa yang perlu
dites. Checklist sudah diberikan. ID rilis hosting terbaru dan hasil UAT
lengkap belum dikonfirmasi.

**Hasil fungsional terakhir:** pemilik mengonfirmasi "bisa kik sesi berhasil".
Pencabutan sesi STAF-03 dicatat **lulus menurut pemilik**; tidak perlu diulang
untuk pergantian agen. Sebelumnya satu entri terlihat pada dua jendela Brave;
dijelaskan bahwa jendela pada profil sama berbagi cookie, sedangkan daftar
sesi hanya milik akun yang masuk. Tes manual telah diperjelas menggunakan
akun sama pada browser/profil terpisah. Rincian browser akhir dan ID rilis
belum dilaporkan. Tidak ada bug terkonfirmasi atau perubahan kode aplikasi.
Ganti sandi beserta pencabutan sesi otomatis/N-17 adalah STAF-04 yang terpisah.

| Hal | Status terakhir yang dapat dibuktikan |
| --- | --- |
| Rilis hosting yang dikonfirmasi | `20261128_040027_3f2d8f20` |
| Paket gabungan siap diunggah | `20261128_094629_352d216d`; belum dikonfirmasi dipasang |
| M1 | Fitur inti tersedia; belum selesai 100% |
| Akses hosting 30 November | Website dan panel timeout; penyebab/pemulihan belum dikonfirmasi |
| UAT baru | Pencabutan sesi STAF-03 berhasil menurut pemilik; sisa PARAM/STAF/GOOGLE-05 belum diterima lengkap |
| Perubahan hosting oleh agen | Tidak ada; pemeriksaan DNS/HTTP hanya membaca, panel tetap dioperasikan pemilik |
| Database fixture lokal | Kedua server pengujian milik sesi sebelumnya sudah dihentikan |

Baca [matriks penerimaan M1](coverage/m1-acceptance-2026-11-28.md) dan
[runbook paket gabungan](runbook/m1-combined-uat-update-2026-11-28.md).
Hasil lokal, pemasangan hosting, penerimaan pemilik dan kesiapan produksi
harus dicatat terpisah. Login berhasil belum membuktikan M1 selesai.

## 2. Aturan kerja dan keputusan pemilik

- Gunakan bahasa Indonesia, langkah praktis dan harapan keluaran. Pemilik
  ingin pekerjaan dilanjutkan tanpa persetujuan ulang untuk hal yang sudah
  disetujui. Hosting/browser dioperasikan **pemilik sendiri**; jangan memakai
  Computer Use atau melakukan deployment jarak jauh.
- Pohon kerja berisi banyak perubahan lama yang belum di-commit. Pertahankan
  perubahan tersebut; jangan reset/clean, commit/push atau merapikan massal.
  Jangan menjalankan agen paralel tanpa permintaan yang sesuai.
- Kode mengikuti Clean Code, Allman, camelCase dan indentasi spasi konsisten;
  default dua spasi untuk berkas baru, ikuti konvensi berkas yang disentuh.
  Markup bertingkat tetap banyak baris. Batasi perubahan pada lingkup tugas.
- Jangan mencetak `.env`, konfigurasi privat, sandi, OTP, cookie, key,
  kode OAuth/state atau URL callback lengkap. Gunakan metadata aman.
- Dua CUSTOMER telah dikonversi menjadi dua SUPERADMIN atas persetujuan
  eksplisit pemilik. Keduanya sudah aktif dengan sandi dan TOTP. **Jangan
  mengulang konversi, undangan, aktivasi atau reset MFA dalam update rutin.**
- Pemulihan MFA SuperAdmin memakai **dua akun**, sudah disetujui: pemegang
  yang kehilangan MFA membuktikan sandi + kode email, lalu SuperAdmin lain
  memeriksa identitas dan memutuskan. Lihat
  [ADR-005](adr/ADR-005-two-owner-superadmin-recovery.md) dan
  [ADR-008](adr/ADR-008-initial-superadmin-customer-conversion.md).
- Bantuan administrator untuk rewrite Nginx dan isolasi audit dianggap tidak
  tersedia. Gunakan routing query dan profil `shared-account-uat` sesuai
  [ADR-007](adr/ADR-007-shared-account-hosting-uat.md).
- Google aktif. Pemilik mengonfirmasi hanya `GOOGLE_ENABLED=true` berubah
  pada env hosting; sumber privat paket sudah diselaraskan. Jangan mengubah
  key/redirect provider secara spekulatif.
- Midtrans tetap sandbox; kurir simulasi lokal Rp0. Jangan mengaktifkan
  pembayaran produksi atau API ongkir berbayar.
- Impeccable telah dipakai dalam pekerjaan UI. Pemilik menyetujui `DESIGN.md`
  sebagai peta ringkas; naskah lengkap di
  `D:/rylva-green/.impeccable/design-full.md`. Baca skill relevan bila nanti
  mengubah UI. Handoff ini hanya mengubah dokumentasi.

## 3. Paket final dan pemasangan yang disiapkan

| Metadata | Nilai |
| --- | --- |
| Rilis baru | `20261128_094629_352d216d` |
| Parent yang diharapkan | `20261128_040027_3f2d8f20` |
| ZIP manual | `D:/rylva-green/storage/reports/staging/manual/rylva-manual-deploy-20261128_094629_352d216d.zip` |
| SHA-256 | `dd8566ecc3feb26c3ffdf92fd83cebaf8ada3aa2fc9ad9745a6de36a5b64c4d0` |
| Ukuran | 31.541.861 byte |
| Isi | 806 berkas payload, 811 entri arsip |
| Skema | Empat migrasi identik parent; tidak ada migrasi baru |
| Lingkup | Koreksi Google/profil pelanggan, parameter, profil/keamanan staf |

ZIP **berisi `.env` dan rahasia aplikasi/provider**. Unggah dan ekstrak hanya
ke `/home/berryl/public_html/_rylva_green_private`, di luar folder domain.
Jangan membagikannya sebagai laporan umum. `staff-bootstrap.local.json` dua
pemegang tidak disertakan; updater mempertahankan konfigurasi rilis aktif.
Env aktual hosting tetap diperiksa terhadap paket.

Paket UI `20261128_045552_522a9649` sudah digantikan, tidak perlu dipasang
terpisah. Arsip staging review tanpa env, termasuk
`20261128_093457_92ce8165`, bukan paket manual untuk hosting.

Ikuti [runbook lengkap](runbook/m1-combined-uat-update-2026-11-28.md):

1. Verifikasi checksum dan ekstrak di folder privat.
2. Jalankan `payload/private/bin/system-parameters.php --check` memakai
   `RYLVA_ENV_FILE` rilis aktif. Harapan `configurationValid:true`,
   `parameters:46`, `databaseChanges:0`; `persisted:0` boleh.
3. Ekspor backup DB privat. Jeda hanya dua cron aplikasi dan tunggu job
   yang sedang berjalan selesai; pertahankan job lain.
4. Gunakan `update-existing-uat.sh`, bukan langsung `install.php`.
5. Setelah `UPDATE_UAT=OK`, arahkan dua cron ke rilis baru, masing-masing satu
   baris. Audit tetap setara 02:15 WIB; periksa zona waktu server.
6. Jalankan worker sekali, lalu UAT. `processed:0` sah jika antrean kosong.

Perintah updater:

```bash
bash /home/berryl/public_html/_rylva_green_private/rylva-deploy-20261128_094629_352d216d/update-existing-uat.sh /home/berryl/public_html 20261128_040027_3f2d8f20
```

Harapan: `PARAMETERS_PREFLIGHT=OK`, `MAINTENANCE=OK`,
`GATEWAY_ACTIVATION=DEFERRED`, `OWNER_CONFIG_PRESERVED=OK`,
`ANCHOR_PRESERVED=OK`, `PARAMETERS_POSTFLIGHT=OK`, lalu **`UPDATE_UAT=OK`**.
`DEFERRED` saja belum berarti selesai. Gunakan
[cron baru](../storage/reports/staging/manual/cron-20261128_094629_352d216d.txt).

Updater menunda aktivasi gateway sampai konfigurasi pemegang, jangkar dan
parameter terverifikasi. Bila gagal, hentikan langkah berikutnya dan analisis
keluaran yang disanitasi. Sesudah maintenance dimulai, kegagalan mempertahankan
503. Jangan memaksa env, mengulang installer dengan ID sama, menimpa gateway
yang diedit pemilik atau melewati pemeriksaan. Format parameter historis
tidak dikenal ditolak; jangan menghapus data atau memakai `--initialize`
sebagai jalan pintas.

## 4. Hosting dan penerimaan sebelumnya

| Komponen | Nilai |
| --- | --- |
| Domain | `https://rylvagreen.biz.id` |
| Routing | `/index.php?route=%2Fpages%2F...`; tidak bergantung rewrite Nginx |
| Akun shell | `berryl`, tanpa sudo |
| Root panel | `/home/berryl/public_html` |
| Folder domain | `/home/berryl/public_html/rylvagreen.biz.id` |
| Privat | `/home/berryl/public_html/_rylva_green_private` |
| Rilis aktif terakhir | `/home/berryl/public_html/_rylva_green_private/releases/20261128_040027_3f2d8f20` |
| PHP | `/usr/bin/php`, CLI 8.2.33; ekstensi kebutuhan tersedia |
| Database | MariaDB 11.8.6, schema `berryl_rylva_green` |
| Migrasi | 0002–0005 terpasang; enam pemeriksaan stok bernilai 0 |
| Cron | Email setiap menit, audit 02:15 WIB; masih merujuk rilis aktif terakhir |
| Audit | `shared-account-uat`, `productionAuditIsolation:false` |

Outbound HTTPS, SMTP STARTTLS dan cron nyata telah dites pemilik. Jangkar
audit sudah diinisialisasi dan verifier memakai `anchor:"used"`.
**Jangan menjalankan `--initialize-anchor` lagi.** Updater membawa jangkar
yang ada; verifikasi manual berbeda dari bukti eksekusi cron harian.

Hasil manual yang sudah diterima menurut pemilik:

- Registrasi, OTP/verifikasi, login, ganti email, notifikasi ke email lama
  serta login dengan email baru.
- Reset sandi dan notifikasi; sandi baru diterima, sandi lama dan tautan
  bekas ditolak; akses privat setelah logout untuk jalur yang dicatat.
- Dua SuperAdmin aktif; login sandi/MFA, dashboard, audit viewer, identitas
  lintas halaman dan logout nyata pada rilis aktif terakhir.
- Penautan Google akun lama terlihat; pendaftaran akun Google baru,
  logout kembali ke login dan login Google ulang berhasil. Masalah consent
  sebelumnya dinyatakan selesai. Dugaan verifikasi internal Google belum
  terbukti; jangan meminta ulang diagnosis lama tanpa gejala baru.

Email pertama dilaporkan <5 detik, resend sekitar satu menit. Worker berjalan
per menit. Durasi request web dan kedatangan email harus dibedakan;
tes lokal tidak membuktikan latensi hosting sudah membaik.

Yang belum ditutup:

- PARAM/STAF/GOOGLE-05 pada paket baru.
- RESET-04 pencabutan sesi pelanggan di perangkat lain belum dikonfirmasi
  terpisah; sebagian kasus negatif provider/alamat belum terdaftar juga belum.
- MFA-04 kode cadangan/pemulihan dua akun dan penonaktifan Admin memerlukan
  kasus terkontrol; jangan mereset kedua SuperAdmin untuk menguji.
- Bukti cron audit harian terjadwal, restore backup hosting ke DB terpisah
  dan isolasi audit produksi.
- Run GitHub Actions untuk snapshot terbaru; workflow sudah diperbarui,
  tetapi keberhasilan lokal bukan keberhasilan CI remote.

## 5. Implementasi terbaru yang sudah selesai lokal

### Parameter M1

`SystemParameterCatalog`, `SystemParameterStore`, `SystemParameterService`,
`SystemParameterController` dan UI backend sudah nyata. Register 46:
28 editable (P-01–27/P-40), 18 teknis readonly sampai konsumennya mendukung
runtime. GET/PUT `/super/parameters` dan riwayat memerlukan SuperAdmin/MFA.
Mutasi memakai CSRF, sandi, TOTP baru untuk parameter sensitif, alasan,
validasi rentang/kombinasi, revisi monoton, konflik dan audit atomik.

CLI `bin/system-parameters.php --check` hanya membaca. Bentuk tersimpan
`{version, values}`; objek legacy canonical dapat dibaca sebagai versi 0.
Key/format asing dan data korup gagal tertutup; dump berkey Indonesia lama
tidak otomatis dikonversi. Nilai belum tersimpan memakai baseline tanpa write.
P-26 dikonsumsi batas alamat pelanggan; P-23 batas penyesuaian stok.
Penyesuaian di atas batas masih ditolak sampai persetujuan maker-checker
tercatat tersedia; ID penyetuju sembarang bukan bukti persetujuan.

**AC-40 menyeluruh belum lulus:** menyimpan P-01 menjadi 30 menit belum
membuktikan pesanan baru memakainya; backend pembuatan pesanan belum tersedia.
Lihat [cakupan parameter](coverage/system-parameters-m1-2026-11-28.md).

### Profil/keamanan staf M1

`StaffProfileService`, `StaffProfileController` dan
`public/assets/js/staff/support/staff-profile-backend.js` melayani empat tab
nyata. GET/PATCH `/staff/me`, POST `/staff/me/password`, POST
`/staff/me/sessions/revoke`. Identitas milik sesi, role/email/target asing
ditolak, perubahan memakai versi, sesi aktif/MFA, CSRF dan batas laju.

Edit nama/HP, sandi minimal 12 karakter, pencabutan sesi milik sendiri,
IP disamarkan dan aktivitas pribadi tersedia. Ganti sandi mempertahankan sesi
saat ini serta MFA, mencabut sesi lain dan mengantre N-17 atomik bersama
audit. Worker mengirim email, bukan SMTP dalam request. Sesi saat ini diakhiri
lewat logout. Tidak ada auto-retry mutasi; konflik/hasil ambigu perlu baca ulang.

Penguatan bersama: `MySqlSessionHandler` tidak mengisi ulang payload sesi
dicabut; bukti sandi tantangan MFA lama ditolak; `SessionService` memeriksa
ulang kredensial saat registrasi sesi sehingga hasil MFA terlambat sesudah
ganti sandi tidak menghidupkan sesi. Auto-refresh profil berhenti saat idle
agar tidak menjadi keepalive. Lihat
[cakupan profil staf](coverage/staff-profile-security-m1-2026-11-28.md).

### UI pelanggan dan updater

CAPTCHA dimulai saat halaman/form siap; jarak tombol dan status submit
diperbaiki. Profil memakai kontrol edit konsisten tanpa tombol refresh rutin;
pembacaan otomatis berhenti saat edit/draf/busy/offline dan hasil usang ditolak.
Nama perangkat diringkas. Hash sandi/keamanan tidak diturunkan untuk mengejar
latensi. Lihat [cakupan UI](coverage/google-profile-polish-2026-11-28.md).

`deploy/manual/install.php --defer-activation` menyiapkan rilis tanpa mengganti
gateway. `update-existing-uat.sh` memeriksa parameter, membawa pemegang/jangkar
dan mengaktifkan gateway terakhir. Tidak ada SQL migrasi atau akun baru.

## 6. Bukti tes lokal

| Suite | Hasil tersedia |
| --- | --- |
| Parameter layanan + CLI + browser | 42 + 3 + 29 pada masing-masing MySQL/MariaDB |
| Profil staf layanan + browser/HTTP | 46 + 47 pada masing-masing engine |
| Shell staf lintas 19 halaman | 58 pada masing-masing engine |
| Autentikasi HTTP regresi | 149 pada masing-masing engine |
| Akun pelanggan browser/query | 97 pada MySQL |
| Google browser/query | 31; 10 screenshot |
| Parameter browser/query regresi setelah penguatan sesi | 29 pada MySQL |
| Stok layanan + konkurensi | 57 + 9 pada masing-masing engine |
| Sintaks PHP | 255 berkas |
| Updater UAT | 23 skenario, termasuk gagal pre/postflight dan konflik gateway |
| Instalasi/rollback ZIP final | 37 pemeriksaan, termasuk aktivasi ditunda |

Rujukan laporan:

- [Ringkasan profil staf](../storage/reports/foundation/staff-profile/summary.json).
- [Review paket final](../storage/reports/staging/manual/m1-combined-release-review.json).
- [Tes ZIP final](../storage/reports/staging/manual/tests-20261128_094629_352d216d.json).
- [Tes updater](../storage/reports/staging/manual/ui-updater-tests.json).

Ringkasan profil mengacu review 093457 tanpa env dan masih menyebut paket
gabungan sebagai langkah nanti; untuk paket final gunakan review 094629.
Angka lama di arsip tidak menggantikan hasil terbaru. Tes installer lokal
tidak menjalankan query DB, operasi hosting atau email nyata.

Tidak perlu mengulang suite untuk handoff. Bila kode berubah, pilih tes terkait
dan fixture terisolasi. MySQL fixture port 13367, MariaDB 13368; keduanya sudah
dihentikan. Verifikasi identitas proses/datadir sebelum start/stop; jangan
menjalankan fixture yang saling menulis bersamaan. PHP lokal:
`D:/rylva-green/storage/cache/php-8.2.36/php.exe`.

## 7. Checklist yang sudah diberikan kepada pemilik

Sesudah `UPDATE_UAT=OK`, cron baru dan Ctrl+F5:

1. Edit nama/HP staf, simpan, refresh dan pindah halaman; identitas tetap benar.
2. Konflik dua tab: tidak menimpa perubahan baru atau kehilangan draf diam-diam.
3. Login browser kedua lalu cabut sesinya dari browser pertama; browser kedua
   keluar, sesi saat ini tetap aktif.
4. Sandi salah sekali lalu ganti ke sandi baru minimal 12 karakter; sesi lain
   dicabut, N-17 masuk, sandi lama ditolak, sandi baru + MFA berhasil.
5. Ubah sedikit P-22, simpan, muat ulang, periksa riwayat lalu pulihkan.
   P-28 tetap readonly.
6. Uji P-01 dengan sandi + TOTP baru, lalu pulihkan; penerapan pada pesanan
   baru tetap menunggu backend pesanan.
7. Uji batas alamat P-26 di UAT; data lama tetap ada, nilai uji dipulihkan.
8. Periksa desktop/mobile, CAPTCHA awal, tombol/profil pelanggan, aktivitas
   dan audit dengan waktu WIB.

Detail: [tes manual hosting](testing/manual-hosting-uat.md), bagian 11
GOOGLE-05, bagian 12 PARAM-01–06, bagian 13 STAF-01–05. Gunakan
[template sesi UAT](testing/manual-uat-session-template.md). Jangan menimpa
hasil lama atau mencatat kredensial. Pencabutan sesi STAF-03 telah diterima
menurut pemilik; ini belum menyatakan seluruh checklist lulus. Lihat titik
lanjut di awal handoff.

## 8. Milestone dan langkah agen berikutnya

Rujukan normatif [spesifikasi v2.6](specifications/spesifikasi-proyek-v2.6.md),
terutama A.12. Rujukan pekerjaan:
[status milestone](coverage/milestone-status-2026-11-28.md),
[backlog](implementation-backlog.md), [jadwal](implementation-schedule.md).

- **M0:** fondasi/staging tersedia; restore hosting masih gerbang produksi.
- **M1:** fitur inti akun/audit/MFA tersedia, parameter/profil staf siap lokal;
  penerimaan dan batas di atas masih terbuka.
- **M2:** fondasi stok, kategori/atribut/pilihan, CRUD produk/varian serta
  katalog/detail publik DB tersedia lokal. Endpoint/UI mutasi stok,
  kalender/reservasi/COD/FEFO masih memerlukan pekerjaan. Lihat
  [katalog publik](coverage/public-catalog-m2-2026-12-01.md),
  [kategori/atribut](coverage/taxonomy-backend-m2-2026-11-30.md) dan
  [stok](coverage/backend-stock-ledger-m2.md).
- **M3–M8:** skema/kontrak/prototipe tertentu tersedia, alur bisnis penuh belum
  selesai. Tampilan lengkap tidak membuktikan transaksi operasional.

Lanjutkan berdasarkan bukti dan arahan terbaru pemilik. Tes hosting saat ini
ditunda atas permintaannya; urutan pemasangan di bawah berlaku saat tes
hosting dilanjutkan, bukan penghalang pekerjaan lokal:

1. Paket/runbook M1 lama tetap tersedia bila diperlukan, tetapi belum memuat
   backend taxonomy 30 November. Jangan memasangnya untuk menguji fitur M2.
   Deployment fitur baru memerlukan paket ber-ID baru setelah persiapan yang
   relevan; checksum lama mengikat snapshot lama, bukan kode terbaru.
2. Jika preflight gagal, diagnosis format/konfigurasi sebelum maintenance.
   Pertahankan data; jangan inisialisasi untuk melewati kegagalan.
3. Sesudah konfirmasi `UPDATE_UAT=OK`, catat rilis aktif baru dan cron;
   penerimaan PARAM/STAF/GOOGLE dicatat terpisah dari sukses pemasangan.
4. Perbarui matriks M1 dari hasil pemilik. Kasus pemulihan/pencabutan yang
   tersisa dilakukan terkontrol jika diminta; jangan mengulang setup pemegang.
5. Kategori/atribut, produk/varian dan katalog/detail publik sudah diselesaikan
   lokal atas permintaan pemilik. Irisan selanjutnya endpoint/UI mutasi stok
   memakai StockLedgerService, otorisasi, idempotensi dan audit. Penyelesaian
   irisan baca katalog tidak berarti seluruh M2 atau UAT hosting selesai.

Jika arahan arsip bertentangan dengan status di sini, gunakan handoff aktif,
runbook paket final dan laporan pemilik paling baru. Arsip adalah riwayat,
bukan instruksi untuk mengaktifkan kembali paket atau pekerjaan yang sudah lewat.
