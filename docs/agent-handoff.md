# Handoff aktif RylVa Green — konteks produk, implementasi, UAT dan roadmap

Snapshot **31 Desember 2026, Asia/Jakarta**. Workspace asli `D:/rylva-green`, Windows/PowerShell. Dokumen ini merupakan konteks bagi agen pengganti untuk melanjutkan proyek secara bertahap dengan desain, data, alur bisnis, konfigurasi dan fitur yang telah disetujui pemilik.

Baseline kode aplikasi yang terakhir diketahui sudah dipush ke GitHub adalah branch `main` pada repository [RylVa000/RylVa_Green](https://github.com/RylVa000/RylVa_Green) termasuk **P1 Manajemen Pelanggan (`306888a`)**, **P2 Pusat Persetujuan Sensitif SuperAdmin (`afd37c2`)**, **P3 Rekonsiliasi Pembayaran & Laporan Keuangan + Ekspor PDF Berdesain (`4fc751f`)**, **Perbaikan Worker Email Bisnis (`23e8356`)**, **P4 Penyelesaian Area Staf & Pemulihan SuperAdmin (`b9ae061`)**, **P5 Penguatan Operasi, URL Rewriting SEO & Kesiapan GSC (`9529e1c`)**, **Buket Kustom Interaktif Konva.js R1–R6 (`8d67a81`)**, **Kartu Promo Beranda Dinamis (termasuk Warna Kustom), Produk Edisi Terbatas, Paket/Kit, Filter Pohon 9 Kategori & Perapian Storefront R1–R3 (`41f3564`)**, serta **Kartu Promo Editorial (Opsi A) + Langkah 1 Audit Keamanan, Halaman Publik & Operasional (R2 terkonfirmasi UAT oleh pemilik)**. Periksa `git status` dan `git log -5 --oneline` saat memulai sesi baru.

## 1. Pesan pembuka untuk agen baru

> Lanjutkan RylVa Green dari kode, data, desain dan UAT yang sudah ada. Baca `AGENTS.md`, `docs/agent-handoff.md`, `DESIGN.md` dan bagian relevan dari spesifikasi v2.6 sebelum melakukan perubahan. Mulai dengan pemeriksaan keadaan repository dan laporan pemilik yang terbaru. Gunakan port 4178 sebagai acuan desain yang disetujui dan port 4186 untuk pengujian PHP/database fixture. Jangan merancang ulang UI, mengganti arsitektur, menimpa konfigurasi, membuat data palsu di mode backend, atau mengulang seluruh pekerjaan yang telah diterima. Baca implementasi dan rute yang sebenarnya, termasuk migrasi, sebelum menyimpulkan suatu fitur ada atau belum. Selesaikan pekerjaan yang saya minta, uji jalur utama dan regresi terkait, siapkan ZIP incremental UAT dan perintah Bash saat diminta, dan berikan indikator serta skenario tes yang dapat saya jalankan sendiri. Hormati otorisasi, audit, batas state transaksi dan keamanan setiap saat. Catat hasil lokal, pengujian manual saya, serta hal yang masih belum terverifikasi secara jelas. Gunakan roadmap handoff sebagai rujukan, dan prioritaskan arahan terbaru saya.

### Keadaan paling penting saat berpindah agen

- Pemilik berhasil memasang Biteship Instan R2 serta konfigurasi Gudang Pusat untuk pengujian. Checkout dan pembayaran produk Mudah Layu berhasil menurut pemilik.
- Pemilik menemukan masalah pada modal Serahkan ke kurir (checkbox tidak sejajar, Simpan tanpa umpan balik) dan modal penjadwalan ulang (kanal Chat toko padahal fitur chat belum ada). Perbaikannya sudah masuk sumber aplikasi dan paket Laporan Operasional.
- Pemilik mengonfirmasi UAT sebelumnya (Laporan Operasional R2 dan perbaikan terkait) selesai dengan sukses dan mengarahkan lanjut ke **P1 — Manajemen Pelanggan Admin/SuperAdmin**.
- **P1 — Manajemen Pelanggan Admin/SuperAdmin** telah diimplementasikan, diuji UAT R1 & direvisi pada R2 (`rylva-uat-pelanggan-20261224-r2.zip`), dan dipush ke `origin/main` pada commit `306888a`.
- **P2 — Pusat Persetujuan Sensitif SuperAdmin (R1 + R2)** telah diimplementasikan secara penuh (`SensitiveApprovalService`, `SensitiveOperationController`, rute `/api/superadmin/sensitive-approvals*`, `sensitive-approvals-live.js`, serta pengayaan `OrderReader::handling()` & kotak *Langkah berikutnya* `orders-queue.js`), mengagregasi dan mendelegasikan langsung 6 domain nyata (Refund manual/>P-18, Stok Produk >P-23, Bahan Produksi >P-23, Rekonsiliasi Manual Tanpa API + bukti WebP, Pemulihan MFA SuperAdmin + undangan email, serta Koreksi Status Akhir T-19 sesuai Bagian 8.9). Revisi **R2** memperbaiki temuan UAT pemilik: melarang koreksi T-19 langsung ke `PH-06`/`Perlu Penanganan` buntu bagi pesanan dibatalkan belum lunas (mengarahkan ke Rekonsiliasi Pembayaran), menyediakan jalur pemulihan T-19 yang sah kembali ke status semula bagi pesanan hasil koreksi T-19 sebelumnya, melengkapi judul/deskripsi/tombol *Langkah berikutnya* Manajemen Pesanan untuk kasus PH-01 s.d. PH-07, serta memperbaiki path `config/.env` di `verify.php`. Teruji lokal (47/47 integrasi PHP, E2E browser mode query routing + desktop/mobile 390px, serta regresi `verify-superadmin-recovery.cjs`, `verify-stock-ledger.cjs`, `verify-materials-live.cjs`) dan dipush ke `origin/main` pada commit `afd37c2`.
- **P3 — Finalisasi Rekonsiliasi Pembayaran & Laporan Keuangan SuperAdmin (termasuk Ekspor PDF Berdesain)** telah diimplementasikan, teruji lokal penuh (`tests/integration/reconciliation-financial-report.php` 64/64 + audit chain valid, `verify-p3-reconciliation-finance-live.cjs` mode query routing desktop/mobile), dikonfirmasi UAT oleh pemilik (`rylva-uat-rekonsiliasi-keuangan-20261224-r2.zip`), dan dipush ke `origin/main` pada commit `4fc751f`.
- **Perbaikan Worker Notifikasi Email (`BusinessMailWorker` + `business-notifications.php`)** selesai diimplementasikan, diuji lokal (`tests/integration/business-mail-worker.php` 29/29 lulus), dan dipush ke `origin/main` pada commit `23e8356`.
- **P4 — Penyelesaian Area Staf & Pemulihan SuperAdmin (R1 + R2)** selesai diimplementasikan (halaman live `staff-status.html` & `/api/staff/system-status`, `staff-help.html`, CLI darurat `bin/staff-recovery.php`, serta banding hilang kata sandi/MFA SuperAdmin ke SuperAdmin kedua lewat `/staff/auth/lost-access-code` & `/staff/auth/lost-access-request`), teruji lokal (60/60 integrasi + E2E browser + 106/106 regresi `--query`), dikonfirmasi UAT oleh pemilik, dan dipush ke `origin/main` pada commit `b9ae061`.
- **P5 — Penguatan Operasi, Gerbang Produksi, URL Rewriting Ramah SEO & Kesiapan Google Search Console (R1–R5)** selesai diimplementasikan dan diuji lokal:
  - **URL Rewriting Ramah SEO (4 Mode: `pretty`, `directory`, `pathinfo`, `query`)**: `config/seo-routes.php` + `src/Http/SeoUrlRouter.php` + `deploy/php/StagingQueryRouting.php` + `deploy/php/ftp-front-controller.php` + `public/index.php` + `public/assets/js/shared/query-routing.js` (versi UAT R4 `query-routing.v20261225-p5-seo-r4.js`) + `bin/sync-directory-routes.php` + `.htaccess` + contoh Nginx. Mode **`directory`** berjalan langsung pada Nginx DZA Software (`try_files $uri $uri/ =404;`) dengan 50 direktori gerbang bersih.
  - **Pembersihan Parameter Panjang & Proteksi Enumerasi Pesanan (R3 + R4)**: `query-routing.js` memindahkan parameter sementara (`returnTo`, `returnKey`, `restoreKey`, `from`) pada halaman produk, panduan perawatan, detail pesanan, pembayaran, invoice, akun, dan seluruh halaman autentikasi pelanggan (`/masuk/`, `/daftar/`, `/verifikasi-email/`, `/lupa-sandi/`, `/reset-sandi/`) ke `sessionStorage` per-tab sekaligus mencegah penumpukan `returnTo` bersarang. Pada pesanan pelanggan (`OrderReader::resolveCustomerOrderId()`, `CustomerOrderController`, `CheckoutController`, `OrderFulfillment`, `OrderAftercare`, dan 5 skrip storefront versi `.v20261225-p5-seo-r3.js`), URL memakai **`?order=RV-YYYYMMDD-XXXXXX`** (kode acak non-sekuensial) alih-alih ID angka berurutan, dengan kompatibilitas tautan email lama & isolasi kepemilikan ketat.
  - **Penyempurnaan SEO & Kesiapan Google Search Console (R5)**:
    1. `robots.txt` produksi (`SeoDiscoveryController::robots()` & `public/robots.txt`) menambahkan pengecualian `Allow: /api/catalog`, `Allow: /catalog/image`, dan varian `/index.php?route=...` agar Googlebot dapat merender daftar produk dan foto sambil tetap memblokir API privat/area staf; staging tetap terkunci `Disallow: /`.
    2. Generator fisik `bin/cron/generate-seo-files.php` (+ sinkronisasi otomatis di `bin/sync-directory-routes.php` & pemeriksaan `seo.discovery_files` di `ProductionPreflightService`) menulis `robots.txt` dan `sitemap.xml` (dengan ekstensi Image Sitemap `xmlns:image` + domain kategori aktif) langsung ke web root produksi agar terbaca HTTP 200 di Nginx DZA tanpa perlu menunggu `try_files`, serta menjaga staging bebas sitemap publik.
    3. `PageMetadata` mendukung metadata & canonical khusus kategori `?domain=...` (10 domain taksonomi), foto produk asli dari `gambar_produk` pada `og:image`/`twitter:image`/`Product.image` (dengan MIME akurat), Open Graph produk (`product:price:amount`, `currency`, `availability`, `brand`), HTTP **404 asli** untuk slug produk/kategori/domain/panduan yang tidak ditemukan, schema lengkap (**`Product` + `AggregateOffer` + `MerchantReturnPolicy` + `OfferShippingDetails`**, **`FAQPage`**, **`Article`**, **`Organization` + `Florist` + `WebSite`**), `hreflang="id-ID"`, `GOOGLE_SITE_VERIFICATION`, serta ikon multi-ukuran (`favicon.ico`, `icon-48.png`, `icon-192.png`, `icon-512.png`, `apple-touch-icon.png`).
    4. Promosi navigasi publik SSR di `StagingQueryRouting::promotePublicNavigationLinks()` mengonversi tombol navigasi halaman publik (header, kategori, kartu kategori beranda, footer + `Panduan Perawatan`) menjadi `<a href="...">` langsung di HTML mentah dengan tampilan visual identik (`homepage.v20261225-p5-seo-r5.css`) tanpa mengubah acuan port `4178`.
  - **Cron Operasional & Gerbang Preflight Produksi**: `OperationalMaintenanceService` + 8 skrip cron baru/pemeliharaan (total 12 skrip cron diverifikasi preflight), `ProductionPreflightService` + `bin/production-preflight.php`, serta `docs/runbook/production-cutover-checklist.md`.
  - **Verifikasi lokal (R5)**: PHP 8.2.36 lint + JS check bersih; `tests/integration/seo-routing-and-p5-ops.php` **311/311 lulus** (`auditChainValid: true`, preflight produksi pass 20/warn 3/fail 0); `tests/integration/staff-support-status-recovery.php` **60/60 lulus**; `verify-p5-seo-and-ops-live.cjs` (E2E browser mode `pretty` **dan** `directory`, desktop 1440px & mobile 390px) **40/40 lulus, 0 error**; `verify-auth-browser.cjs --query` **106/106 lulus**; simulasi upgrade Bash 3-tahap (`R4 -> R5 -> Pass 2 idempotensi UPDATE_UAT=SUDAH_TERPASANG`) lulus bersih (`SIMULASI_P5_R5_LULUS=OK`).
  - **Paket ZIP UAT siap pasang (R5)**: `storage/reports/uat-operasi-seo-p5/rylva-uat-operasi-seo-p5-20261225-r5.zip` (`268.599` byte, SHA-256: `3e170ca3952ace083c95ec4d2d1000d4659ee3a2bc5928cbd5b8f505bbdaf1e7`), sudah di-commit & push ke `origin/main` pada **`9529e1c`** saat server sedang down.
- **Penyelesaian Penuh Buket Kustom + Kanvas Visual Interaktif Konva.js (25 Des 2026 — R1 s.d. R6)** selesai diimplementasikan dan diuji lokal:
  - **Kanvas Rakit Buket Fotorealistis Multi-Sudut, Depth-Integrated & Kontrol Lapisan Klik Kanan (Konva.js `v10.14.0` lokal, tanpa CDN)**: `public/assets/js/vendor/konva.min.js` + `public/assets/js/storefront/bouquet-konva-stage.js` + **21 aset cutout foto WebP transparan berlisensi terbuka** (`public/assets/images/bouquet/real/*.webp` + `provenance.json`) + aset studio `korean/*.png` + 3 ikon kategori SVG baru (`paper-wrap.svg`, `card.svg`, `addon.svg`) mencakup **39 tipe visual** (`BouquetRecipes::VISUAL_TYPES` & `bouquet-editor.js`):
    - **12 jenis bunga multi-sudut** + **6 daun & pengisi** + **5 model fisik pembungkus** (Korean Fan, Kraft V-Cone, Organza Puff Transparan, Linen Berenda, French Round Scalloped) + **4 model fisik pita** (Satin, Organza, Tali Goni Jute, Sutra + Bros Mutiara) + **4 model fisik kartu ucapan** (Linen Minimalis, Arch Emas, Tag Kraft Segel Lilin, Scalloped Floral) + **7 pelengkap menyatu ke dalam klaster bunga**.
    - **Menu Klik Kanan / Tekan Tahan Pengaturan Lapisan**: seluruh bunga, daun, pengisi, pelengkap, **dan kartu ucapan** berbagi lapisan kedalaman terpadu sehingga pelanggan bebas klik kanan pada elemen mana pun (termasuk kartu ucapan) untuk *Majukan 1 lapisan* (overlap-aware), *Paling depan*, *Mundurkan 1 lapisan*, *Paling belakang*, atau *Reset posisi & lapisan*.
    - **Patokan Tata Letak Florist End-to-End**: posisi drag, urutan lapisan, dan snapshot gambar tata letak pelanggan divalidasi ketat di `BouquetOrders::sanitizeLayout()` (JPEG/WebP magic-byte verified), ikut tersimpan pada item keranjang (`?edit=...`) & snapshot pesanan, lalu ditampilkan sebagai blok **Patokan tata letak pelanggan** di lembar produksi staf (`BouquetProduction.php` & `bouquet-production.js`).
    - **Simpan Otomatis Lintas Login/Refresh & Studio Multi-Tab Perbandingan**: `bouquet-customizer.js` menyimpan otomatis hingga **6 tab rakitan** (`rylva:bouquet-studio:v1` di `localStorage`) beserta posisi drag, urutan lapisan, dan pratinjau tiap tab sehingga tidak hilang saat refresh, pindah halaman login, maupun Google OAuth, hingga tab tersebut berhasil masuk ke keranjang; dilengkapi tombol `+ Tab Baru`, `Duplikat`, modal `Bandingkan` berdampingan, penomoran tab urut otomatis (`Buket 1, 2, 3...`), serta penutupan tab terisolasi aman tanpa menimpa tab lain.
    - **Thumbnail Daftar 100% Sesuai Kanvas**: `hydrateOptionThumbnails()` merender pratinjau daftar pilihan dengan renderer yang sama persis dengan kanvas (termasuk tint warna bunga, model pembungkus/pita/kartu, dan pelengkap).
    - **Stabilitas Sidebar Kategori, Pembatalan Kartu Opsional & Penguncian Pesan Kartu (R6)**: sidebar 6 kategori diperbarui *in-place* tanpa reset DOM/scroll atau perubahan tinggi saat aktif; kelompok opsional 0–1 (seperti *Model Kartu Ucapan*) memakai checkbox eksklusif sehingga dapat dibatalkan kapan saja; kolom *Pesan kartu* & *Nama pengirim* terkunci otomatis (disertai pintasan *Pilih Kartu Ucapan*) dan tidak merender kartu gratis di kanvas maupun mengirim pesan kartu ke keranjang bila pelanggan belum memilih model kartu.
  - **Verifikasi lokal (R6)**: PHP 8.2.36 lint & `node --check` bersih; `tests/integration/bouquet-production.php` **32/32 lulus**; `tests/integration/seo-routing-and-p5-ops.php` **311/311 lulus** (`auditChainValid: true`); E2E visual Chromium langsung pada `http://127.0.0.1:4186/buket-kustom` lulus penuh (R5 + R6: sidebar stabil tanpa melar/scrollbar, tombol Pelengkap responsif, kartu opsional bisa dibatalkan, pesan kartu terkunci tanpa kartu, penomoran tab urut & hapus tab aman, klik kanan kedalaman kartu ucapan + seluruh elemen, 0 error JS); simulasi installer Bash R6 Pass 1 `UPDATE_UAT=OK` + Pass 2 idempotensi `UPDATE_UAT=SUDAH_TERPASANG` + `BUKET_KONVA_UAT=OK`.
  - **Paket ZIP UAT terpasang (R6)**: `storage/reports/uat-buket-konva/rylva-uat-buket-konva-20261225-r6.zip` (`909.923` byte, 46 berkas, SHA-256: `e6507730b713f0c6e720007f760a9e35a99c4f7b091cd7237779b827030a01d0`) sudah dikonfirmasi terpasang oleh pemilik pada UAT (`BUKET_KONVA_DB=OK`, `UPDATE_UAT=OK`, `BUKET_KONVA_UAT=OK`) dan dipush pada commit `8d67a81`.
- **Gelombang Gabungan: Kartu Promo Beranda Dinamis, Produk Edisi Terbatas (CR-01), Paket/Kit, Filter Pohon 9 Kategori, Perapian Beranda & Footer, Gabungan P5 R5 SEO/GSC, dan Importer Preset Buket Kustom (29 Des 2026 — R1–R3 Terkonfirmasi UAT & Di-commit)**:
  - **Kartu Promo Beranda Dinamis (`0014_homepage_offers.sql`, `HomepageOfferService`, `HomepageOfferController`, `products-offers-workspace.js`)**:
    - Tabel baru `promo_kartu_beranda` (migrasi `database/migrations/0014_homepage_offers.sql`, sudah masuk `ProductionPreflightService` 0001–0014 dan `prepare-auth-fixture.php`).
    - Dikelola Admin/SuperAdmin di `/staf/produk` pada tab ke-4 **`Kartu Promo Beranda`** (`?workspace=offers`) dengan **6 preset tema warna terkurasi WCAG-AA** (`sage`, `terracotta`, `forest`, `blush`, `gold`, `botanical_blue`), **pratinjau langsung (Live Preview)**, pilihan tujuan nyata (`PRODUK`, `BUKET_KUSTOM`, `KATEGORI`, `PROMO_SPESIAL`, `KOLEKSI_BARU`), jadwal tayang WIB→UTC, serta 3 sumber gambar (`OTOMATIS_PRODUK`, 12 ilustrasi `BAWAAN` yang bekerja tanpa ekstensi GD, dan `UNGGAHAN` yang dilayani `/catalog/image` serta dilindungi dari `CatalogMediaStorage::prune()`).
    - Beranda live (`/api/home-offers`) menampilkan maksimal 3 kartu aktif dengan tata letak adaptif (3/2/1 kolom; 0 kartu otomatis menyembunyikan seluruh section `.home-offers` tanpa menampilkan dialog *"Penawaran contoh"*). Jika kartu terhubung ke produk edisi terbatas yang periodenya berakhir atau dinonaktifkan, kartu promo ikut otomatis disembunyikan.
  - **Produk Edisi Terbatas & Paket/Kit (`ProductInput`, `ProductRepository`, `ProductService`, `StaffCatalogProjection`, `PublicCatalogRepository`, `products-editor.js`, `products-live-editor.js`, `products-catalog-view.js`, `product-detail.js`)**:
    - Mengekspos kolom skema eksisting `produk.periode_mulai_tayang` (`publishStart`), `produk.periode_akhir_tayang` (`publishEnd`), dan `produk.label_promosi` (`promoLabel`) sesuai ADR `CR-01` & `BR-36` (bila stok habis, badge `Stok habis` memprioritaskan diri di atas label promosi).
    - Produk yang melewati `periode_akhir_tayang` otomatis menghilang dari Beranda, Katalog, Pencarian, Detail Produk (404), dan `sitemap.xml` **tanpa menghapus baris database** sehingga pesanan/invoice/refund historis tetap utuh 100%.
    - Panel Admin `/staf/produk` menampilkan badge `Edisi terbatas` / `Terjadwal` / `Periode selesai` + filter status `limited` & `expired` + preset cepat durasi (`Tayang 30 hari`, `Edisi musiman 3 bulan`, `Tayang permanen`) + penanda `Paket/Kit` untuk `PAKET_BERKEBUN`.
  - **Perapian Beranda, Klik Foto Kategori/Produk & Kontak Footer**:
    - Menghapus seluruh garis bawah (*underline*) pada *Koleksi Kategori RylVa* dan tombol *Lihat Semua* di Beranda (`homepage.css`); klik foto lingkaran kategori langsung membuka kategori spesifik (`tanaman-indoor`, `tanaman-outdoor`, dll. bila tersedia di DB, fallback ke domain).
    - Foto kartu produk (`storefront-product-card.js`) kini dapat diklik langsung menuju halaman detail produk.
    - **Kontak RylVa** di footer (`RylVa_Green`, `@Va_RylVa`, `RylVa_Green10`, `YT_RylVa_Green`) diubah menjadi **teks biasa non-klik** (`<div class="storefront-social-item">`, `cursor: default`) pada seluruh halaman storefront mode live (baik SSR di `StagingQueryRouting.php` maupun `storefront-shell.js`), sementara prototipe port `4178` tidak diubah.
  - **Gabungan P5 R5 SEO/GSC & Importer Preset Buket Kustom (`bin/import-bouquet-catalog-preset.php`)**:
    - Bundel ini menyertakan seluruh berkas P5 R5 SEO & GSC yang tertunda saat server down (`robots.txt` mengizinkan `/api/home-offers` + `/api/catalog`, generator fisik `bin/cron/generate-seo-files.php`, ikon multi-ukuran GSC, `PageMetadata`, `sync-directory-routes.php`) sekaligus memperbaiki pembacaan slug `product-detail.js` pada mode URL `pretty`.
    - Tersedia skrip CLI opsional & idempoten `bin/import-bouquet-catalog-preset.php` (`--check` / `--apply`) untuk mengisi katalog lengkap 21 bahan produksi & resep *Buket Kustom Signature RylVa* (6 kelompok, 45 opsi, 39 visual) pada UAT tanpa menimpa resep lama.
  - **Revisi UAT R2 (10 Temuan Pemilik — 29 Des 2026)**:
    1. **Kontras tombol empty state Detail Produk & Katalog**: memperbaiki `.product-button-primary` (`product-detail.css`) dan `.home-empty a.home-button` (`public-catalog.css`) agar teks tombol selalu putih tajam (`#FFFFFF`) tidak tertimpa `.home-page a { color: var(--primary); }`.
    2. **Garis bawah Beranda**: memperkuat penghapusan underline pada seluruh state `a.home-category` & `a.home-text-button` dengan aset CSS berversi baru (`v20261229-katalog-promo-r2`) serta memperluas regex asset-rewriting di `StagingQueryRouting.php`.
    3. **Lingkaran Kategori Beranda**: menyatukan *Tanaman Indoor* + *Tanaman Outdoor* menjadi **Tanaman Hias** (`Indoor & outdoor`, `domain=TANAMAN_HIAS`) dan mengganti lingkaran ke-2 menjadi **Alat Berkebun** (`Sekop, gunting, semprotan`, `domain=ALAT_BERKEBUN`, foto baru `public/assets/images/homepage/category-tools.webp`) pada SSR live & `public-catalog-adapter.js`, selaras bar header tanpa menyentuh prototipe `4178`.
    4. **Filter Katalog Pohon 9 Kategori Berakar & Penghapusan Spesifikasi Produk**: mengganti daftar kategori datar di `public-catalog.js` menjadi 9 grup kategori utama yang dapat dibuka cabangnya (*Tanaman Hias*, *Buket Bunga*, *Terrarium & Moss*, *Pot & Vas*, *Media Tanam*, *Alat Berkebun*, *Pupuk & Nutrisi*, *Benih & Bibit*, *Dekorasi & Paket*) lengkap dengan garis pohon cabang subkategori, status checkbox *indeterminate*, dan menghapus seluruh blok `#catalog-live-attributes` (*Spesifikasi produk*) dari sidebar filter katalog.
    5. **Urutan Default & Visibilitas Buket Kustom UAT**: `BouquetRecipes::all(true)` kini mengurutkan resep publik berdasarkan kekayaan opsi/kelompok aktif terbanyak terlebih dahulu sehingga *Buket Kustom Signature RylVa* (6 kelompok, 45 opsi) tampil otomatis sebagai default mengalahkan resep uji lama 1-opsi; `bin/import-bouquet-catalog-preset.php` juga memverifikasi & otomatis memperbaiki visibilitas kategori/status resep bila sebelumnya sudah ada.
    6. **Hapus Kredit Foto di Detail Produk**: `ProductCare::isPhotoCreditTitle()` & `product-detail.js` memfilter seksi `Kredit foto` / `Sumber foto` dari accordion *Panduan Perawatan*.
    7. **Navigasi `Jadwal tayang` di Editor Produk**: memisahkan `#edit-schedule` sebagai seksi tersendiri dan menambahkan tautan sticky nav **`Jadwal tayang`** di `/staf/produk` (mode live).
    8. **Edit / Buat Kartu Promo Langsung dari `Jadwal tayang` Produk**: menambahkan panel *Kartu Promo Beranda untuk produk ini* di `#edit-schedule` dan modal cepat (`RylvaProductsOffersWorkspace.openQuickModal`) yang membawa draf tanggal tayang produk + sinkronisasi tanggal 1-klik tanpa menghilangkan perubahan produk yang belum disimpan.
    9. **Perataan Empty State Kartu Promo Beranda**: memperbaiki `<h2>` + layout flex rata tengah presisi (`delta < 0.02 px`) disertai tombol CTA langsung.
    10. **Tag `Terbatas` Mencolok & Tema Warna Kustom**: menambahkan prefix `[TERBATAS]`, strip status produk edisi terbatas + tombol *Samakan tanggal kartu dengan produk* di bawah dropdown produk dan pada daftar kartu, serta **tema ke-7 `Warna Kustom`** (`database/migrations/0015_homepage_offers_custom_color.sql`) dengan 3 color picker hex (`#RRGGBB` tervalidasi ketat), pengukur kontras WCAG AA/AAA real-time, tombol *Sesuaikan kontras otomatis*, dan auto-kontras teks CTA.
  - **Revisi UAT R3 (3 Temuan Lanjutan Pemilik — 29 Des 2026)**:
    1. **Filter Pohon Kategori Tetap Tampil di Halaman Kategori (`/kategori/?domain=...` & `?category=...`)**: `public-catalog.js` tidak lagi menyembunyikan `#catalog-group-category` saat pengunjung masuk lewat lingkaran kategori Beranda atau menu header; cabang kategori aktif otomatis terbuka & tercentang, dan pemilihan subkategori langsung menyaring hasil.
    2. **Posisi Tag Edisi Terbatas / Promo di Atas Kartu Katalog**: `storefront-product-card.js` & `homepage.css` memindahkan `.home-product-limited` dari pojok kiri bawah ke wadah `.home-product-top-badges` di bagian atas foto berdampingan rapi dengan badge diskon.
    3. **Auto-Promosi Buket Kustom Signature di Atas Cache Lama & Switch Dropdown Instan**: `bouquet-customizer.js` menyimpan `knownRecipeIds` di `localStorage` sehingga saat resep lengkap baru (*Buket Kustom Signature RylVa*, 6 kelompok / 45 opsi) tersedia sementara browser lama menyimpan tab resep 1-opsi, halaman `/buket-kustom/` otomatis membuka resep lengkap terbaru; penggantian dropdown `#live-bouquet-recipe` serta query `?recipe=` juga kini berpindah paket secara instan tanpa tertimpa cache lama.
  - **Verifikasi lokal lengkap (R3)**:
    - PHP lint + `node --check` seluruh berkas bersih.
    - Integrasi PHP **548/548 lulus**: `homepage-offers-and-limited-products.php` (**53/53**, audit chain 54 entri valid), `products.php` (**96/96**), `public-catalog.php` (**56/56**), `seo-routing-and-p5-ops.php` (**311/311**, preflight fail=0), `bouquet-production.php` (**32/32**).
    - E2E Browser Chromium R3 (termasuk halaman kategori tetap menampilkan pohon filter + filter subkategori, tag terbatas di bagian atas kartu, Buket Kustom otomatis membuka Signature 6-kelompok meski `localStorage` berisi resep 1-opsi lama, switch dropdown antar paket berhasil, 0 pageError, 0 consoleError, 0 failedAssets; seluruh tangkapan layar diverifikasi visual).
    - Simulasi installer ZIP UAT R1 → R3 via Git Bash 2-pass: Pass 1 `MIGRATION_0014=ALREADY_APPLIED` + `MIGRATION_0015=APPLIED` + `KATALOG_PROMO_DB=OK` + `UPDATE_UAT=OK` + `KATALOG_PROMO_SEO_UAT=OK`; Pass 2 idempotensi `MIGRATION_0015=ALREADY_APPLIED` + `UPDATE_UAT=SUDAH_TERPASANG` + `KATALOG_PROMO_SEO_UAT=OK`.
  - **Paket ZIP UAT terpasang (Gabungan R3)**: `storage/reports/uat-katalog-promo-seo/rylva-uat-katalog-promo-seo-20261229-r3.zip` (`477.551` byte, 83 berkas, SHA-256: `2d3a456ed701189e32d02e76931b2cab487a0f7be58ea8f0e854101f0e365e36`), telah dikonfirmasi UAT oleh pemilik dan di-commit ke branch `main` (`41f3564`).
- **Kartu Promo Beranda Editorial (Opsi A — Disetujui Pemilik) + Langkah 1 Audit Keamanan, Halaman Publik & Operasional (31 Des 2026 — R2 Terkonfirmasi UAT & Di-commit)**:
  - **Desain Kartu Promo Beranda Editorial (Opsi A — Bingkai Kotak Membulat, 1/2/3 Kartu + Tablet + Mobile)**:
    - `public/assets/js/storefront/homepage.js` + `public/assets/css/storefront/homepage.css` (dibatasi ketat pada `.home-offers[data-live-offers="true"]` / `.home-offer--live` sehingga prototipe port `4178` 100% utuh; blok duplikat `.home-offer.home-offer--custom` juga dirapikan):
      - **Mode 1 Kartu (Spotlight Banner)**: grid 2 zona 57%/43%, bingkai kotak membulat `26px` (`16:10`, batas putih editorial), aksen lengkung botani halus, tipografi `36px`, tombol CTA `48px` + panah `→`, serta otomatis menampilkan **chip periode terbatas nyata (WIB)** dan **harga produk nyata (termasuk harga coret saat diskon)** bila terhubung ke produk.
      - **Mode 2 Kartu (Dual Feature 50/50)**: dua kartu sejajar simetris 58%/42%, bingkai `1:1` (`24px`), kedua kartu menampilkan periode terbatas + harga nyata, tinggi kartu dan garis bawah CTA rata sejajar.
      - **Mode 3 Kartu (Compact Trio 33/33/33)**: 3 kolom terpisah tegas tanpa tumpang tindih, bingkai potret `132×168px` (`20px`), ringkas tanpa periode/harga agar bersih, CTA rata garis bawah. Pada Tablet (`≤1120px`), 2 kartu atas + kartu ke-3 membentang penuh simetris. Pada Mobile (`≤639px`), tumpukan vertikal rapi dengan foto `16:10` (`16px`) di atas dan tombol CTA lebar penuh `≥44px`.
      - Dukungan otomatis kontras tema kustom gelap (`home-offer--dark`) serta modifier `.home-offer-frame--contain` khusus 3 ilustrasi lingkaran lama (`promo-kit/bouquet/terrarium.webp`).
    - **Penyelarasan Pratinjau Admin (`/staf/produk`)**: `products-offers-workspace.js` + `products-backend.css` diselaraskan 100% ke bingkai kotak editorial, menampilkan chip periode + harga produk nyata, serta menyamakan warna badge/heading 6 tema terkurasi & warna kustom; `HomepageOfferService::BUILTIN_IMAGES` ditambah `category-bouquet.webp` dan `category-terrarium.webp`.
  - **Hasil & Perbaikan Langkah 1 Audit Keamanan, Halaman Informasi Publik & Operasional**:
    1. **[DIPERBAIKI — KRITIS] Keranjang & Navigasi Live pada 11 Halaman Informasi Publik (`public/assets/js/storefront/information-pages.js`)**: sebelumnya memaksa `RylvaHomepagePreviewRepository` di mode live sehingga menampilkan badge `2` item contoh dan membajak klik navbar ke `?category=plants` (0 produk). Kini mode live memakai `RylvaCartLiveRepository`, membiarkan tautan SSR live (`/koleksi-baru/`, `/promo-spesial/`, `/kategori/?domain=...`) bekerja normal, dan tetap mempertahankan prototipe `4178`.
    2. **[DIPERBAIKI — TINGGI] Pesan Hapus Mini-Cart Live (`public/assets/js/storefront/homepage-header.js`)**: kini menampilkan `"Produk dihapus dari keranjang."` pada mode live (bukan `"keranjang contoh"`).
    3. **[DIPERBAIKI — TINGGI] Tautan Kategori `about.html` & Label `aria-label` Keranjang SSR (`deploy/php/StagingQueryRouting.php`)**: pada mode live, 5 tautan koleksi di `/tentang-kami/` otomatis dipetakan ke `/kategori/?domain=...` dan `aria-label="Keranjang, 2 produk contoh"` dibersihkan menjadi `aria-label="Keranjang"`.
    4. **[DIPERBAIKI — TINGGI] Dead Link 404 pada Panduan Perawatan Live (`care-guides.js` & `care-guide-detail.js`)**: tidak lagi menautkan slug produk contoh `monstera-deliciosa-muda` secara membabi buta; di mode live mengecek `/api/catalog?domain=TANAMAN_HIAS&limit=24` untuk menautkan ke produk nyata bila tersedia atau ke pencarian katalog `/katalog/?q=...`.
    5. **[DIPERBAIKI — KEAMANAN HTTP] Header Keamanan HTTP (`src/Http/Response.php`)**: menambahkan `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()`, serta `Strict-Transport-Security: max-age=31536000; includeSubDomains` (khusus HTTPS).
    6. **[DIPERBAIKI — OPERASIONAL CRON] Guard CLI (`bin/cron/poll-sandbox-payments.php`)**: menambahkan guard `PHP_SAPI !== 'cli'` eksplisit selaras 12 cron aktif lainnya.
    7. **[TEMUAN HUKUM/KONFIGURASI UNTUK ACC PEMILIK — TIDAK DIUBAH SEPIHAK]**: (a) `privacy-policy.html` masih mencantumkan `www.rylva.green` dan `SMS atau WhatsApp OTP` (sistem aktual memakai `rylvagreen.biz.id`, verifikasi Email SMTP, dan autentikator TOTP staf) — karena terikat SHA-256 `PolicyRelease` (`POLICY_VERSION=2026-10-18`), pembaruan menunggu ACC versi kebijakan baru dari pemilik agar tidak memutus registrasi/checkout UAT; (b) `RATE_LIMIT_ENABLED` wajib `true` sebelum cutover produksi; (c) ekstensi PHP `gd` di server hosting masih menunggu aktivasi admin server untuk unggah foto baru; (d) 12 cron aktif lulus audit & lint, sedangkan 13 berkas cron stub lama (6 baris) tercatat jelas tidak dipakai di crontab.
  - **Verifikasi lokal lengkap (31 Des 2026)**:
    - PHP lint + `node --check` seluruh berkas 0 galat.
    - 14 suite integrasi & keamanan PHP lulus 100%: `policy-release.php`, `schema-checksum.php`, `homepage-offers-and-limited-products.php` (termasuk asersi SSR audit), `seo-routing-and-p5-ops.php`, `security-foundation.php`, `audit-chain.php`, `products.php`, `verify-public-catalog.cjs` (52/52), `bouquet-production.php`, `customer-management.php`, `sensitive-approvals.php`, `reconciliation-financial-report.php`, `staff-support-status-recovery.php`, `deployment-readiness.php`.
    - Chromium E2E & inspeksi visual 7 tangkapan layar (`10/10 PASS`, 0 consoleError/pageError/assetError/overflow): HTTP security headers HTML+JSON, Mode 1 kartu (1440px & 390px), Mode 2 kartu (1440px blush + kustom gelap), Mode 3 kartu (1440px, Tablet 920px, Mobile 390px), Pratinjau Admin `/staf/produk`, seluruh 11 halaman informasi publik live, serta verifikasi prototipe setara port `4178` 100% utuh.
    - Simulasi installer ZIP UAT via Git Bash 2-pass terhadap baseline R3: Pass 1 `VERIFY_EDITORIAL_AUDIT=OK`, `UPDATE_UAT=OK`, `PROMO_EDITORIAL_AUDIT_UAT=OK`; Pass 2 idempotensi `VERIFY_EDITORIAL_AUDIT=OK`, `UPDATE_UAT=SUDAH_TERPASANG`, `PROMO_EDITORIAL_AUDIT_UAT=OK`.
  - **Paket ZIP UAT terpasang (R2 — Terkonfirmasi UAT Pemilik)**: `storage/reports/uat-promo-editorial-audit/rylva-uat-promo-editorial-audit-20261231-r2.zip` (`125.620` byte, 23 berkas, SHA-256: `5cc671cc1fe89c9826356ca71fec9405b0c4f11ffc34bc5bbf585268b9d34d6e`). Perbaikan R2 memperluas regex SSR `StagingQueryRouting.php` agar menangani tautan `about.html` bentuk *pre-adapted* rilis 5 Desember (`/index.php?route=%2Fpages%2Fpublic%2Fcatalog.html&amp;category=...`), sudah lolos simulasi 2-pass Git Bash terhadap HTML *pre-adapted*, 56/56 integrasi PHP, dan dikonfirmasi terpasang di UAT oleh pemilik sebelum di-commit ke branch `main`.
- Arahan alur kerja pemilik (24 Des 2026): **setiap fitur baru wajib langsung disertai paket ZIP UAT lengkap dan cara pasangnya; commit & push ke GitHub dilakukan setelah pemilik mengonfirmasi hasil UAT berhasil tanpa revisi.**

### Hirarki sumber kebenaran ketika dokumen berbeda

1. Arahan terbaru pemilik serta `AGENTS.md` untuk ruang lingkup dan perubahan desain.
2. Bukti instalasi/UAT yang nyata (log indikator, pengujian pemilik, status gateway yang cocok dengan order dan nominal).
3. Kode aktif pada commit/working tree yang sedang digunakan, konfigurasi dan migrasi yang benar-benar berlaku. Periksa `config/routes.php`, PHP service, renderer HTML/JS, dan mode backend per halaman.
4. [Spesifikasi proyek v2.6](specifications/spesifikasi-proyek-v2.6.md), ADR dan [DESIGN.md](../DESIGN.md) untuk kebijakan dan desain yang tidak dimodifikasi melalui arahan lebih baru.
5. Dokumen coverage, backlog dan arsip untuk memahami konteks serta pembuktian sebelumnya. Banyak ditulis saat prototipe saja tersedia; statusnya dapat tertinggal. Jangan menyatakan frontend yang dahulu contoh masih seluruhnya contoh, atau sebaliknya, tanpa pengecekan kode terbaru.

Arsip yang dipertahankan: [handoff 2 Desember](agent-handoff-history-2026-12-02.md) dan [riwayat sampai 28 November](agent-handoff-history-2026-11-28.md). ZIP sumber bersih lama, `storage/reports/handover/rylva-green-source-clean.zip`, adalah snapshot 5 Desember, sebelum perubahan besar 13–22 Desember. Gunakan repository terkini sebagai sumber aplikasi.

## 2. Identitas, tujuan dan batas produk

**RylVa Green** adalah toko online milik pemilik ini untuk florist, tanaman hias, buket standar/kustom, dan gardening goods (alat, pot, media tanam, nutrisi dan lainnya). Bahasa pelanggan/staf Indonesia, IDR, waktu tampilan WIB. Arsitektur single store dengan lokasi stok dan peran internal, bukan asumsi marketplace multi-seller. Fitur florist kedepan, bila diminta, perlu mengikuti ruang lingkup v2.6.

| Peran | Alur dan hak utama |
| --- | --- |
| Pengunjung | Jelajah kategori/katalog/detail, panduan, cek ketersediaan, keranjang/wishlist sesuai mekanisme tamu. Autentikasi sebelum transaksi privat. |
| Pelanggan (`CUSTOMER`) | Akun, alamat dan pin, konfigurasi buket, checkout/pembayaran, invoice, pelacakan, penerimaan, pembatalan/komplain/banding, refund, notifikasi dan pengelolaan privasi milik sendiri. |
| Admin (`ADMIN`) | Dashboard operasional dan antrean, produk/varian/taksonomi, stok dan bahan, produksi buket, kalender, penanganan pesanan/komplain sesuai batas, pengelolaan pelanggan sesuai kewenangan, laporan operasional, notifikasi. |
| SuperAdmin (`SUPERADMIN`) | Fungsi Admin ditambah akses rekonsiliasi pembayaran, laporan keuangan, audit, pengaturan sistem, staf, pemulihan MFA dan keputusan sensitif sesuai batas kebijakan. |

Manajemen akun staf terpisah dari pelanggan. Parameter query `role=superadmin` hanyalah pilihan tampilan di prototipe; otorisasi aplikasi live berasal dari sesi dan database. Dua akun SuperAdmin awal sudah dikonversi secara eksplisit dan pernah teruji MFA. Jangan mengulangi bootstrap/konversi atau mereset MFA mereka dalam update rutin. Maker-checker tetap berlaku untuk operasi yang diatur, termasuk ketika pengaju adalah SuperAdmin.

### Standar produk yang wajib dijaga

- Pelanggan perlu memahami produk, varian, satuan, harga, diskon, stok, keterbatasan bahan dasar buket, jadwal/lead time, kurir, biaya dan kebijakan sebelum membeli.
- Satu pesanan mempunyai status pesanan, pembayaran, pengiriman, komplain dan refund yang independen. Jangan menyimpulkan refund berhasil dari status komplain disetujui, atau pesanan diterima dari status pembayaran sukses.
- Pertahankan snapshot item/harga/SKU transaksi historis; perubahan katalog tidak boleh mengganti rincian pesanan masa lalu. Total tagihan historis tetap dipertahankan saat refund.
- Gunakan nilai rupiah integer dan timestamp UTC di backend, konversi ke Asia/Jakarta untuk tanggal, kapasitas, tenggat dan laporan pelanggan. Jangan memakai jam komputer agen sebagai bukti jam aktif hosting.
- Tidak membuat klaim penjualan, jumlah pelanggan, testimoni, stok, ketersediaan kurir, keberhasilan pembayaran, refund atau SLA tanpa data nyata. Jangan mengisi data contoh saat API gagal.

## 3. Aturan pengembangan dan desain yang mengikat

### Desain yang telah disetujui pemilik

Seluruh frontend harus mempertahankan versi desain pada `http://127.0.0.1:4178/`, termasuk susunan kartu, foto, ikon, navigasi, tab, formulir, ringkasan, tabel, drawer, dialog, warna, tipe huruf dan gaya responsif. Integrasi backend mempertahankan komponen HTML/CSS/renderer tersebut. Apabila sebuah fungsi membutuhkan perubahan UI, jelaskan bagian dan sebabnya, lalu minta izin pemilik bila belum diminta langsung. Perbaikan UI yang secara eksplisit diminta pemilik sudah mempunyai otorisasi dalam ruang lingkupnya. **Jangan mengubah acuan 4178 agar sesuai dengan hasil backend.**

Palet dan tipografi persis dari `DESIGN.md` serta `public/assets/css/shared/tokens.css`:

| Token | Nilai |
| --- | --- |
| primary-dark | `#0F2A1D` |
| primary | `#375534` |
| primary-light | `#6B9071` |
| neutral-soft | `#AEC3B0` |
| background | `#FBF7F4` |
| card-background | `#F8F9FA` |
| text-secondary | `#718096` |
| product-card-background | `#CDCFCC` |
| Font | Poppins (fallback Arial, sans-serif) |

Gunakan komponen shared termasuk `admin-controls.css`, `admin-shell.js` serta shell storefront. Jaga label, target sentuh, fokus keyboard, urutan baca, pesan validasi/konflik/loading, alt foto, keadaan kosong, responsif desktop/ponsel. Jangan mengganti tipografi atau mengambil desain produk lain secara identik. Referensi Tokopedia pada percakapan sebelumnya dipakai untuk pola interaksi hover, tab dan navigasi, bersama desain RylVa yang disetujui.

Keputusan UI pemilik yang perlu dipertahankan:

- Badge komplain di daftar pesanan pelanggan sejajar dengan badge status pesanan pada sisi atas. Komplain terbuka/diajukan ditandai merah, keputusan Disetujui hijau dan ditempatkan prominently di modal serta detail pesanan. Badge Lewat Tenggat menunjukkan eskalasi. Status refund berhasil terlihat secara eksplisit di penanganan pelanggan dan staf.
- Lonceng pelanggan dekat keranjang, angka unread menempel pada ikon, hover menampilkan pratinjau, klik menuju akun tab notifikasi. Staf mendapat lonceng dan pintasan prioritas di bawah sidebar sebagai pengganti blok Butuh Bantuan, seperti Siap diproses, Komplain terbuka, Notifikasi baru.
- Pisahkan tab notifikasi Pesanan dan Sistem/Update toko. Pusat Notifikasi lengkap menyertakan filter, baca/tandai dan tautan yang relevan.
- Admin Produk & Varian mempertahankan editor lima tab, ringkasan, daftar SKU dan stok. Pengumuman yang ditujukan ke pelanggan tidak ikut tampil pada halaman admin produk. Pratinjau tidak membuat badge Pot nursery fiktif; tampilkan atribut yang benar dari produk.
- Bahan dasar buket yang tetap harus jelas bagi pelanggan. Judul buket pada overlay keranjang membuka konfigurasi tersimpan, tanpa hover yang loading terus. Produk reguler dapat masuk keranjang dari kartu dengan SKU yang benar.
- Ingat saya pelanggan ditempatkan proporsional pada form login. Produk berpenanganan Mudah Layu diberi badge di samping kategori. Untuk ongkir yang butuh pin, tampilkan penjelasan dan keadaan input yang jujur.
- Jadwal checkout memakai pemilih kalender/date picker yang ringkas, bukan dropdown tanggal panjang. Tanggal tutup dan tanggal tanpa slot dinonaktifkan; daftar hari tutup tetap terlihat. Modal metode pembayaran menampilkan logo dan pilihan kanal, COD proporsional, ikon kartu tersedia. Hindari menyatakan kanal tersedia jika merchant tidak mengaktifkannya.
- Modal booking memperlihatkan status Simpan dan pesan validasi di dalam dialog. Checkbox booking sejajar dengan teks. Modal penjadwalan ulang dapat digulir, tombol terlihat, kanal Chat toko dihapus dari pengisian baru sampai fitur chat benar-benar tersedia.

### Aturan kode dan kerja

- `AGENTS.md` merupakan instruksi proyek. Clean Code, Allman Style untuk blok, camelCase, PascalCase class, konstanta global UPPER_SNAKE_CASE, spasi konsisten (2 atau 4 sesuai file), markup bertingkat banyak baris. Perbaikan hanya pada kode dalam lingkup yang diminta. Gunakan komponen dan layanan yang sudah ada.
- Tidak melakukan refactor atau perapian massal, pindah stack/framework, reset/clean Git, hapus arsip, overwrite env, atau ubah data nyata tanpa kebutuhan dan otorisasi. Periksa perubahan pengguna sebelum commit; push setelah diminta. Gunakan repo dan branch yang benar.
- Pemilik mengoperasikan browser dan hosting secara manual. Gunakan CLI dan fixture untuk review otomatis lokal, sesuai `AGENTS.md`. Jangan mengambil alih browser pemilik dengan Computer Use. Berikan langkah pengujian hosting yang tepat dan indikator keberhasilan.
- Perhatikan keamanan dan audit setiap mutation. Gunakan bound parameters, CSRF, pengecekan scope/ownership, rate limit, validasi upload, optimistic version, transaksi dan idempotency. Simpan data bisnis dan audit bersama saat diperlukan. Pertahankan batas role dan mekanisme MFA, jangan membuka bypass di mode live.
- Handoff tidak berisi `.env`, kunci provider, OTP, sandi, session cookie, PII, identitas dua pemegang akun atau data pelanggan. Jangan membaca/cetak rahasia untuk sekadar diagnosis. Gunakan contoh konfigurasi dan keluaran yang disanitasi.

## 4. Topologi teknologi dan letak kode

PHP Native 8.2+ (Composer PSR-4 `RylvaGreen\\`), PDO MySQL/MariaDB, HTML/CSS dan JavaScript vanilla, dependensi PHPMailer/Firebase PHP-JWT dan sodium compat. Tidak ada kewajiban migrasi framework. Node.js digunakan untuk preview, pemeriksaan routing, fixture dan browser test (runtime terkunci di `tools/testing/package.json`, Puppeteer). Dukungan PHP CLI 8.2 termasuk kebutuhan ekstensi di `composer.json`; verifikasi GD/WebP, fileinfo, curl dan PDO pada host ketika diperlukan.

| Direktori/berkas | Kegunaan |
| --- | --- |
| `public/index.php`, `src/Bootstrap.php`, `config/routes.php` | Titik masuk, bootstrap dan pendaftaran rute. |
| `src/Http/Controllers/` | Controller dan boundary HTTP; sebagian file warisan masih kerangka. Cek apakah rute terdaftar dan handler benar-benar ada. |
| `src/Domain/` | Layanan bisnis Accounts, Audit, Catalog, Stock, BouquetCustomization, Orders, Payments, Notifications, Settings. |
| `src/Infrastructure/` | Database/TransactionManager, Security, Payment, Mail, Courier, Integration dan adapter. |
| `services/ShippingRateService.php`, `services/BiteshipTrackingService.php` | Implementasi layanan tarif pengiriman dan pelacakan yang telah ada di luar direktori Domain. Cek pemuatan service existing sebelum menambah kelas. |
| `src/Support/` | Helper format rupiah, tanggal UTC/WIB, nomor pesanan, idempotency. |
| `public/pages/{auth,public,customer,staff,superadmin}` | HTML permukaan user sesuai peran. Sumber desain incumbent. |
| `public/assets/{css,js}/{shared,storefront,staff}` | Shell, token, renderer dan adapter per modul. Mode prototipe dan live berdampingan. |
| `database/migrations/`, `database/schema/`, `database/seeds/` | Skema kanonis, migrasi, dan data awal; jangan impor dump di UAT aktif. |
| `bin/`, `bin/cron/` | CLI yang mengelola migrasi/konfigurasi/staf, job periodik. |
| `deploy/` | Runbook/gateway/installer berbagai tipe hosting. Cek apakah ditujukan domain utama atau UAT. |
| `tools/maintenance/prepare-query-routing.cjs` | Adaptasi HTML/JS untuk URL hosting query, termasuk `adaptJavaScript`. |
| `tools/preview/`, `tools/testing/`, `tests/` | Tools review, fixture, test integration dan browser. |
| `storage/cache/`, `storage/reports/`, `storage/backups/` | Bukti test dan artefak lokal, tidak ikut Git. Jangan anggap tersedia setelah clone di komputer lain. |
| `docs/`, `PRODUCT.md`, `DESIGN.md`, `AGENTS.md` | Spesifikasi, desain, ADR, aturan, instruksi dan dokumentasi. |

### Lingkungan yang berbeda

| Lingkungan | Alamat atau patokan | Arti |
| --- | --- | --- |
| Pratinjau lokal | `http://127.0.0.1:4178/` | Acuan desain prototipe Node; state contoh/in-memory mungkin tersedia. |
| Review PHP | `http://127.0.0.1:4186/` | Aplikasi nyata dengan database fixture lokal, endpoint health dan API live. |
| Fixture DB | MySQL 13367 atau MariaDB 13368 dari launcher sebelumnya | Isolasi dari data hosting; konfigurasi privat, periksa metadata lokal dan proses. |
| UAT online | `https://uat.rylvagreen.biz.id/` | Pemilik mengetes transaksi melalui Midtrans Sandbox, Biteship Testing dan SMTP nyata ke akun uji. |
| Domain utama | `https://rylvagreen.biz.id/` | Instalasi terpisah dari UAT; kesiapan produksi harus diverifikasi tersendiri. Jangan menyalin konfigurasi atau update UAT ke domain utama secara otomatis. |

Jalankan aplikasi lokal dari root melalui `./start-local.cmd` (PowerShell) atau `bash ./start-local.sh` (Git Bash). Launcher memakai metadata `storage/cache/local-review/runtime.json`; bila file hilang, ikuti [runbook lokal](runbook/local-catalog-review.md) dan siapkan fixture yang tepat. Jangan reset DB untuk membuat launcher berhasil. Rute `/__local/catalog-admin` hanya untuk review fixture loopback, memanggil jalur autentikasi sandi/TOTP normal. Tidak boleh di-port ke kernel live atau diikutkan paket. `tools/preview/serve-dashboard.cjs` untuk prototipe; `tools/preview/serve-php.ps1` untuk PHP. `config/.env.testing` dan konfigurasi fixture bersifat privat.

Aturan routing hosting. Web public root berada pada domain dan aplikasi/halaman privat di rilis. Hosting menggunakan `index.php?route=%2Fpages%2F...` atau `index.php?route=%2Fapi%2F...`; jangan bergantung pada rewrite Nginx. Gunakan helper `public/assets/js/shared/backend-client.js` dan adaptasi `prepare-query-routing.cjs`, sambungkan rute dalam `config/routes.php`. Semua halaman `pages/<area>/` memakai `../../assets/` sebelum adaptasi; jaga referensi relatif CSS, asset version dan query. Mode live dibedakan melalui `document.documentElement.dataset.backendEnabled`; renderer live harus menampilkan error API secara benar, tidak memuat ulang data demo sebagai fallback.

### Migrasi dan data

Daftar migrasi sumber saat snapshot: `0001_initial_schema.php`, `0002_security_runtime.sql`, `0003_customer_deletion_request.sql`, `0004_stock_balance_guards.sql`, `0005_audit_hash_v2.sql`, `0006_shipping_area_cache.sql`, `0007_material_inventory.sql`, `0008_bouquet_production.sql`, `0009_delivery_calendar.sql`, `0010_customer_remember_device.sql`, `0011_biteship_instant_rates.sql`, `0012_delivery_slot_daily_capacity.sql`, `0013_customer_operational_notes.sql`. UAT yang dilaporkan memasang Biteship R2 seharusnya memiliki struktur sampai `0012`; migrasi `0013` menambahkan tabel `catatan_pelanggan` untuk P1 Manajemen Pelanggan dan perlu diterapkan saat paket UAT Manajemen Pelanggan disiapkan. Status tabel yang sesungguhnya harus diperiksa secara read-only saat diperlukan; nomor terakhir bukan bukti migrasi pernah dijalankan di produksi. Gunakan CLI `bin/database.php` / installer yang sesuai. Migrasi baru wajib incremental, berjalan pada schema upgrade yang historis, tidak mengubah checksum lama, race-safe dan dapat dicoba ulang. Jangan mengimpor ulang `DB_RylVa_Green.sql` ke database berisi data.

Nama tabel dan view penting untuk menelusuri transaksi (bukan daftar lengkap; verifikasi kolom, constraint, engine dan canonical migration sebelum menulis query):

| Domain | Tabel atau view |
| --- | --- |
| Akun | `akun_pengguna`, `alamat_pengguna`, `sesi_login`, `identitas_eksternal`, `kode_verifikasi`, `batas_laju_permintaan`, `perangkat_pelanggan_diingat` |
| Katalog | `produk`, `varian_produk`, `gambar_produk`, `kategori_produk`, `relasi_produk_kategori`, `atribut_produk`, `pilihan_atribut_produk`, `nilai_atribut_produk`, `nilai_atribut_varian` |
| Stok jual | `lokasi_stok`, `batch_persediaan`, `stok_varian_produk`, `mutasi_stok_produk`, `riwayat_perubahan_stok_produk`, `reservasi_stok_pesanan`, `vw_stok_tersedia_checkout` |
| Bahan produksi | `bahan_produksi`, `stok_bahan_produksi`, `mutasi_stok_bahan`, `riwayat_perubahan_stok_bahan`, `profil_bahan_produksi`, `batch_bahan_produksi`, `alokasi_bahan_produksi`, `detail_mutasi_bahan` |
| Buket | `resep_buket`, `detail_resep_buket`, `profil_resep_buket`, `bahan_konfigurasi_buket`, `rakitan_buket_keranjang`, `konfigurasi_buket_pesanan`, `pilihan_buket_pesanan`, `kebutuhan_bahan_buket_pesanan`, `produksi_buket_pesanan`, `riwayat_status_produksi_buket`, `tindakan_produksi_buket`, `aksi_rakitan_buket` |
| Keranjang/wishlist/order | `keranjang`, `item_keranjang_belanja`, `daftar_keinginan`, `item_daftar_keinginan`, `pesanan`, `item_pesanan`, `snapshot_produk_pesanan`, `riwayat_status_pesanan`, `catatan_pesanan` |
| Pembayaran/aftercare | `percobaan_pembayaran_pesanan`, `peristiwa_pembayaran`, `pengembalian_dana`, `komplain`, `foto_komplain`, `permintaan_pembatalan`, `persetujuan_operasi_sensitif`, `rekonsiliasi_pembayaran_harian` |
| Pengiriman & kalender | `pengiriman`, `foto_pengiriman`, `peristiwa_pengiriman`, `slot_pengiriman`, `tanggal_tutup`, `kapasitas_slot_tanggal`, `cache_tarif_biteship`, `zona_layanan_kurir` |
| Audit & notifikasi | `log_audit`, `log_peristiwa_keamanan`, `antrean_keluar`, `notifikasi`, `pengaturan_sistem`, `kunci_pekerjaan_terjadwal` |

Jangan mengandalkan nama tabel dari prototipe atau ERD lama jika schema/migrasi kanonis berbeda. `config/integrations.example.json`, `config/backend.example.json`, `config/deployment.example.json`, `config/security.php` dan `src/Config/IntegrationConfiguration.php` menjelaskan kontrak konfigurasi tanpa menyalin nilai rahasia. Pemeriksaan provider harus melaporkan mode, enabled/readiness, dan status yang disanitasi.

## 5. Peta implementasi dan alur utama yang harus dipertahankan

Catatan berikut merangkum sumber kode saat `677df70` dan hasil percakapan UAT. Fitur untuk tiap role, kasus negatif, konfigurasi merchant, serta hasil setelah reload/cron tetap memerlukan pengujian sesuai lingkup. Gunakan `config/routes.php` untuk kontrak definitif. Jangan membuat endpoint kedua bila fungsi sudah tersedia.

### 5.1. Akun, autentikasi, keamanan, alamat dan privasi

`src/Domain/Accounts/Services/` menangani registrasi, OTP, login, Google OIDC, reset sandi, ganti email, alamat, staf, pencabutan sesi, MFA dan deletion request. Controller ada di `src/Http/Controllers/Auth/`, `Customer/` dan `Staff/`/`SuperAdmin/`. Gunakan `SessionService`, `MySqlSessionHandler`, `CsrfTokenManager`, `MySqlRateLimiter` dan `TotpMfaService`. OIDC melalui `/auth/google/<action>` sesuai rute nyata, bukan token dari client yang tidak diverifikasi. Pemilik pernah berhasil login Google namun mengalami `ERR_TIMED_OUT` ke `accounts.google.com`; timeout halaman Google merupakan gejala konektivitas, bukan bukti secret atau redirect salah. Jangan ubah kredensial tanpa bukti.

- Sistem mendukung akun pelanggan tamu/terdaftar, alamat lengkap dan pin untuk kurir lokal, serta privasi. `CustomerAddressService` mengatur alamat milik akun; pin penting untuk tarif Biteship Instan. Pertahankan batas alamat dari `P-26`.
- Fitur Ingat saya telah ditambahkan khusus pelanggan selama 14 hari, pilihan eksplisit. `RememberedCustomerSession.php` dan migrasi `0010` mendukung cookie `__Host-rg_remember`, penyimpanan hash dan restorasi sesi. Terapkan cookie aman dan pencabutan token saat logout/perubahan keamanan sesuai kode. Jangan menambahkan fitur ini ke staf tanpa arahan pemilik.
- Staf memakai login sandi/TOTP, scope role, kontrol sesi dan akun. Pemulihan MFA SuperAdmin tetap dua akun berdasarkan [ADR-005](adr/ADR-005-two-owner-superadmin-recovery.md). Akun awal berdasarkan [ADR-008](adr/ADR-008-initial-superadmin-customer-conversion.md). Jangan perlihatkan kredensial atau kode OTP.
- Parameter sistem P-01 s.d. P-46 ditetapkan di `config/system-parameters.json` dan dipetakan oleh `config/parameters.php`, `SystemParameterCatalog`, `SystemParameterService` dan `SystemParameterStore`. Baca nilai aktif; default spesifikasi dapat berbeda dari pengaturan pemilik. Parameter sensitif/readonly diperlakukan sesuai layanan, termasuk audit dan persetujuan bila berlaku.
- Manajemen Pelanggan Admin/SuperAdmin (`CustomerManagementService`, `CustomerAdminController`, `/api/staff/customers*`, `customers-live.js`, migrasi `0013_customer_operational_notes.sql`) telah menghubungkan daftar pelanggan nyata, ringkasan 30 hari WIB, pencarian/filter/sort/pagination, detail 5 tab (profil baca-saja dengan email tersamarkan, pesanan + tautan Manajemen Pesanan, alamat baca-saja, catatan operasional + tindak lanjut, aktivitas audit tersaring per peran), penonaktifan sementara (cabut sesi & perangkat diingat), pengaktifan kembali (SuperAdmin), anonimisasi (terhubung penuh ke `CustomerDeletionService` & tetap menjaga `/api/staff/customer-deletions*`), serta ekspor CSV teraudit (SuperAdmin).

### 5.2. Kategori, Produk & Varian, SKU, foto, diskon dan stok barang

Katalog publik menggunakan `PublicCatalogQuery`/`PublicCatalogRepository`, `/api/catalog`, `/api/catalog/product`. Staff memakai `TaxonomyService`, `ProductService`, `StaffCatalogProjection`, `ProductRepository`, `ProductSku`, `CatalogImageProcessor`, `CatalogMediaStorage`. Di UI live, editor/daftar mempertahankan renderer dan template yang sebelumnya disetujui.

- Produk utama dengan kategori, kategori tambahan/atribut sesuai data, jenis produk, penanganan, satuan, berat/dimensi, foto dan status katalog. SKU otomatis dan manual dijaga keunikannya, termasuk produk single-SKU dan multi-varian. SKU lama tidak diganti hanya karena editor dibuka. Varian dan produk yang sudah direferensikan transaksi mempunyai batas perubahan/penghapusan dari layanan.
- Diskon dievaluasi berdasarkan harga normal, harga diskon di bawah harga normal, serta awal/akhir periode yang sedang berlaku. PHP menghitung harga dan diskon SKU; UI hanya merender. Promo dan Koleksi Baru menampilkan data yang sesuai.
- Stok bukan `UPDATE` counter bebas. Mutasi penerimaan, kerusakan/buang, penyesuaian opname, transfer lokasi lewat ledger. `StockLedgerService`, `StockReservationService`, `FefoBatchAllocatorService`, `CodStockCommitService` serta `CatalogStockMovements` menjaga konsistensi saldo/reservasi/batch. Ambang P-23 untuk persetujuan penyesuaian, maker-checker dan audit. Produk baru dapat memiliki 0 stok dan tetap ditampilkan Stok habis. Tidak membuat saldo tanpa mutasi.
- Foto melalui upload validasi tipe/ukuran/dimensi dan penyimpanan privat media, disajikan lewat controller yang sesuai. Pertahankan shared media antar-rilis, jangan menimpa katalog aktif dengan foto contoh. Pembersihan orphan terkontrol tersedia di `bin/catalog-media-cleanup.php` dan `bin/catalog-image-process.php`.
- Rute picker: `GET /api/staff/taxonomy` dan mutasi save/delete/option-save/option-delete; `GET /api/staff/products` dan save/delete/variant-delete/upload/stock-receipt/stock-workspace/stock-movement/stock-decision. Gunakan kontrak payload aktual, role check dan CSRF yang sudah ada.

### 5.3. Bahan produksi, batch dan saldo bahan

Modul terpisah dari stok produk jual. `MaterialInventoryRepository`, `MaterialInventoryService`, `MaterialStockService`, migrasi `0007`. Endpoint `GET /api/staff/materials`, mutasi `save`, `toggle`, `delete`, `movement`, `release`, `decision`.

- Definisi bahan mencakup nama, kode, kelompok, satuan dasar, ketahanan, konversi satuan/kemasan, penyimpanan, ambang stok, harga modal, aktif. Kode bahan otomatis bila kosong untuk bahan baru (kode lama dipertahankan); pemilik meminta seperti SKU produk.
- Penerimaan kemasan dikonversi ke satuan dasar. Kuantitas terukur dan desimal mengikuti representasi minor-unit layanan bahan, bukan floating-point bebas. Batch/kedaluwarsa, lokasi, saldo dan ketersediaan dikelola terpisah.
- Mutasi penerimaan, rusak/layu/buang, transfer, opname, alokasi, pemakaian dan pelepasan tercatat. Periksa idempotency fingerprint, kunci baris, stok tersedia, approval dan batas saldo. Penyesuaian di atas P-23 memerlukan SuperAdmin lain. Riwayat tidak dibuang saat data bahan diedit.
- Alarm stok bahan rendah/batch kedaluwarsa melalui `MaterialStockAlerts` dan cron notifikasi. Bahan yang masih direferensikan resep/ledger/produksi tidak boleh dihapus dengan SQL paksa.

### 5.4. Buket Kustom & Produksi

Layanan `src/Domain/BouquetCustomization/Services/` terutama `BouquetRecipes`, `BouquetOrders` dan `BouquetProduction`; migrasi `0008`. API pelanggan `/api/bouquet`, `/quote`, `/save`. API staf `GET /api/staff/bouquets`, POST `/save`, `/job`.

1. Siapkan bahan aktif dan stok nyata melalui Bahan Produksi. Buat/aktifkan konfigurasi resep buket, pilihan variasi dan bahan dasar. Produk `BUKET_KUSTOM` harus terkait konfigurasi aktif; pesan peringatan jika belum aktif adalah alur yang memang dimaksud.
2. Buket tampil di katalog dengan harga mulai dan Dibuat sesuai pesanan. Ketersediaan dihitung dari kebutuhan bahan dan lokasi, bukan memasukkan stok produk jadi fiktif. Foto/identitas di peracik berasal dari konfigurasi dan produk.
3. Pelanggan meracik opsi yang diizinkan; bahan dasar ditampilkan dengan jelas (tidak dapat diubah). Quote server menghitung harga akhir, kuantitas, komposisi dan snapshot. Keranjang, overlay, dan checkout memakai rakitan yang sama; ubah rakitan membuka konfigurasi tersimpan. Produk biasa tetap memakai harga SKU.
4. Checkout yang membuat order buket juga menyimpan pekerjaan produksi dari snapshot kebutuhan melalui `BouquetOrders::createProduction`. Tindakan produksi memerlukan pembayaran berhasil atau order COD yang memenuhi prasyarat status layanan. **Alur staf dimulai dari Manajemen Pesanan**, tautan/tindakan untuk item buket mengarahkan ke Buket & Produksi. Antrean produksi menampilkan pekerjaan/nomor pesanan serta kembali ke detail pesanan. Tidak memaksa staf mencari antrean di dua menu secara manual.
5. Mulai rangkai (`start`) mengalokasikan bahan sesuai kebutuhan dan menghubungkan status order ke proses siap/menyiapkan. `consume` mencatat pemakaian aktual. `finish` mengalokasikan jika diperlukan dan mengonsumsi sisa yang dicadangkan sampai aktual sama dengan kebutuhan serta menandai `SELESAI_DIRANGKAI`. Alokasi mengurangi available, pemakaian mengurangi saldo fisik dan alokasi; jangan menghitung stok dua kali. Pekerjaan terminal tidak bisa dikonsumsi ulang. `issue`, `resume`, `release` mengikuti syarat status dan pemakaian; release setelah bahan benar-benar terpakai ditolak.
6. Pemenuhan/serah kurir harus menunggu buket selesai dirangkai. Pembatalan mengikuti `OrderAftercare` dan `BouquetProduction::cancelOrder` agar alokasi dilepas dengan benar, serta penanganan bila bahan sudah terpakai. Jangan rollback fisik yang tidak benar.

R4 mengatasi keranjang/checkout buket harga belum tersedia, bahan dasar, overlay rakitan, dan direct add SKU biasa. Pemilik menyatakan R4 dan checkout berhasil. Kalender R2 ikut membawa tautan alur pesanan/produksi. Pengujian end-to-end produksi selesai dan pengurangan saldo nyata di UAT masih perlu dicatat secara eksplisit bila pemilik belum mengonfirmasinya.

### 5.5. Keranjang, checkout, payment gateway, COD dan rekonsiliasi

`CartService`, `CheckoutService`, `CheckoutController`, `PaymentConfirmationAlgorithm`, `VendorPaymentGatewayAdapter`, `PaymentWebhookController`. API `/api/cart`, `/guest`, `/change`, `/merge`; Wishlist `/api/wishlist`, `/save`, `/merge`; `/api/checkout`, `/quote`, `/place`, `/order`, `/payment`; webhook POST `/webhooks/midtrans`.

- Validasi seluruh item cart, harga, SKU, lokasi, stok, buket, alamat, berat, metode bayar dan jadwal dari server. Quote checkout terikat kepada owner/input, signature, expiry (kode sekarang 300 detik), layanan dan persetujuan. Place menggunakan idempotency dengan kunci bisnis, memeriksa kembali ketersediaan/quote saat commit dan menangani konflik. Jangan percaya subtotal atau status yang dikirim browser.
- Online: reservasi dan commit stok selaras dengan konfirmasi gateway yang terverifikasi. Pembayaran terlambat/ganda, jumlah tidak cocok, metode berbeda atau dispute masuk penanganan yang sesuai; jangan membuat pesanan baru saat retry pembayaran. Pertahankan snapshot tagihan, riwayat T-code, outbox dan audit.
- Status berdasarkan verifikasi server provider/webhook/polling, bukan callback JavaScript semata. Midtrans Sandbox untuk UAT, Snap embedded. Pilihan Sandbox QRIS, E-Wallet (GoPay, ShopeePay, OVO, DANA), VA (BCA, BNI, BRI, Permata, CIMB, Danamon, BSI), transfer bank (Mandiri bill), kartu kredit/debit; cek whitelist adapter dan kanal yang diaktifkan merchant sebelum menyatakan tersedia. `CheckoutService::onlineMethods()` saat ini membatasi production ke QRIS. Jangan membuka production kanal lain atau COD karena ada logo/opsi pada UI UAT.
- COD bergantung pada order/layanan eligible. Pembayaran dapat Menunggu ketika order Siap diproses untuk COD tervalidasi. `CodStockCommitService` menjaga commit, bukti penerimaan pembayaran COD dan nominal terverifikasi. Booking COD Biteship menolak rute/layanan yang tidak mendukung atau akun Testing tanpa izin. Jangan paksa COD, mengaku sudah lunas, mengubah gateway config atau melengkapi bukti palsu.
- Rekonsiliasi SuperAdmin tersedia melalui `PaymentReviewQueue`, `ManualPaymentEvidence`, `PaymentReconciliationController` dan `public/assets/js/staff/superadmin/payment-reconciliation-live.js`. Rute `/api/superadmin/payment-reconciliation` serta `/verify`, `/propose`, `/decide`, `/evidence`. Maker-checker bukti manual, otoritas SuperAdmin, pembatasan frekuensi, pembuktian provider dan audit.
- Pusat Persetujuan Sensitif SuperAdmin (`SensitiveApprovalService`, `SensitiveOperationController`, rute `/api/superadmin/sensitive-approvals*`, `sensitive-approvals-live.js`, `OrderReader::handling()`, `orders-queue.js`) telah menghubungkan antrean nyata lintas 6 domain (Refund manual/>P-18, penyesuaian stok produk >P-23, penyesuaian bahan produksi >P-23, bukti manual rekonsiliasi tanpa API, pemulihan MFA SuperAdmin, serta koreksi status terminal T-19 Bagian 8.9 + jalur pemulihan T-19) dengan delegasi langsung ke layanan domain otoritatif, maker-checker penuh, konfirmasi sandi SuperAdmin, optimistic lock, dan satu rantai audit log utuh (UAT dikonfirmasi R1+R2, dipush ke `main`).

### 5.6. Kalender Tutup, jadwal, lead time dan Biteship Instan/Same-Day

Gunakan `DeliverySchedule`, `DeliveryCalendar`, `OrderCalendar`, `BiteshipInstantRates`, `BiteshipSandboxBooking`, `TrackingCourier`, layanan ongkir yang sudah ada, `config/shipping_config.php`. API staf `GET /api/staff/calendar` dan POST `/add`, `/edit`, `/reopen`, `/capacity`, `/reschedule`. Migrasi 0009, 0011, 0012. RajaOngkir untuk tarif yang sesuai produk/pengiriman reguler; Biteship untuk tarif lokal koordinat, booking Testing dan tracking yang sudah tersedia. Jangan mengganti konfigurasi RajaOngkir pada pekerjaan Biteship jika tidak diperlukan.

**Keputusan jadwal pemilik:** pemesanan produk segar fleksibel dalam rentang slot, agar pelanggan siang tidak otomatis terlempar ke besok. Lead time efektif segar 2 jam, buket standar 3 jam, buket kustom mengikuti P-06 (default 4 jam), Tahan Lama mulai H+1 (default P-06). Untuk pesanan campur mudah layu gunakan lead maksimum dari item yang relevan. `pickupWithinSlot()` mengambil waktu terbesar antara awal slot dan waktu siap, membulatkan waktu siap ke kuartal jam berikutnya. Pickup harus sebelum akhir slot. Jadwal slot default Pagi 08–12, Siang 12–16, Sore 16–20 WIB; cek konfigurasi aktual. P-07 membatasi tanggal terjauh. Contoh segar 13.10 + 2 jam → siap 15.10, dibulatkan 15.15, masih mungkin di slot Siang bila kuota/kurir tersedia. Standar 17.42 + 3 jam lewat 20.00 sehingga gunakan hari berikutnya. Hindari menafsirkan slot akhir 20.00 sebagai jam mulai atau mengizinkan pickup tepat setelah toko tutup.

- Override kapasitas harian khusus tanggal (`kapasitas_slot_tanggal`) terpisah dari default di `slot_pengiriman`. Kapasitas 0 menutup slot pada cakupan yang dipilih. Override dapat dihapus untuk kembali default. Pesanan terjadwal dipertahankan bila kuota diubah. Penghitungan slot memasukkan pesanan mudah layu yang belum batal; locking dan `expectedCapacity` menghindari perubahan stale. Setting Pagi global 0 dari versi sebelum R2 mungkin masih ada; buka default secara eksplisit bila diperlukan, kemudian gunakan override tanggal.
- Tanggal tutup tidak dapat dipilih. Kalender staf menunjukkan tanggal tutup, kapasitas, pesanan terdampak dan audit. Penjadwalan ulang membutuhkan tanggal/slot valid, persetujuan pelanggan melalui kanal yang benar, waktu kesepakatan, alasan; periksa kondisi order/shipment editable, quote/tarif yang sudah terikat dan sinkron target produksi. Kirim notifikasi dan email. Jangan menyunting pesanan historis atau jadwal yang sudah tidak dapat dipindah dengan update SQL.
- Checkout untuk Mudah Layu butuh titik asal dan alamat gudang lengkap, kode pos, pin pelanggan, berat/dimensi item, slot/pickup valid, dan layanan yang tersedia dari provider. Kota/radius layanan mengikuti hasil tarif API. Pesan kurir gagal adalah keadaan yang harus dapat dipulihkan, bukan izin menciptakan tarif 0 atau layanan palsu pada UAT.
- Pemilik memilih referensi Gedung Sate untuk Testing UAT. Paket R2 menyediakan `configure-gedung-sate-uat.sh`, menetapkan alamat Jl. Diponegoro No. 22, Citarum, Bandung Wetan, Kota Bandung, Jawa Barat 40115 serta koordinat rujukan `-6.90265, 107.61878`, menyimpan konfigurasi khusus Biteship tanpa mengubah RajaOngkir. Sebelum produksi, pemilik harus memakai titik asal toko/gudang sesungguhnya. Konfigurasi hosting mungkin berubah setelah snapshot, periksa sanitized readiness bila relevan.
- Booking melalui modal Serahkan ke kurir. Pesanan Testing harus layak diserahkan, layanan/kurir, waktu pickup, kontak gudang dan bukti sesuai kebijakan. Booking memvalidasi hasil provider dan menggunakan referensi yang sama saat recovery; kegagalan setelah request harus dipastikan dengan dashboard Testing sebelum mencoba kembali. Simpan resi/reference dan status sebenarnya. Tracking tidak boleh menandai berhasil dari asumsi karena widget memiliki tracking ID. `BiteshipSandboxBooking` sengaja dibatasi staging/sandbox; pengujian sukses bukan bukti dukungan booking kurir produksi.

### 5.7. Manajemen Pesanan, pengiriman, riwayat dan komplain

`OrderReader`, `OrderHistory`, `OrderFulfillment`, `OrderAftercare`, `OrderComplaints`, `MidtransRefundService`. Rute pelanggan GET `/api/orders`, `/api/orders/detail`, foto dengan ownership; POST `/api/orders/complete`, `/aftercare`, `/complaint-upload`. Staff GET `/api/staff/orders`, `/detail`, `/complaint-photo`; POST `/api/staff/orders/action`, `/aftercare`. Gunakan role/session/versi order, transaksi, foto bukti terotorisasi dan audit.

Alur umum `MENUNGGU_PEMBAYARAN` → `SIAP_DIPROSES` → `SEDANG_DISIAPKAN` → `DIKIRIM` → `TERKIRIM` → `SELESAI`, dengan cabang `DIBATALKAN` / `PERLU_PENANGANAN` sesuai kondisi. Action staf `prepare`, `handoff`, `delivered` dan transisi T_07/T_09/T_12; penerimaan/auto-complete T_13. `Terkirim` berarti paket sudah diterima menurut bukti/status, berbeda dengan `Dikirim` (serah kurir). Histori status pengiriman/resi dan pembayaran tetap tersaji. Pembayaran dan status refund mempunyai rangkaian terpisah.

- Pembatalan pelanggan sebelum disiapkan mengikuti ketentuan dan refund eligible. Setelah disiapkan perlu keputusan toko, buket yang sudah dirangkai dan produk segar mengikuti pembatasan. Retur, pemeriksaan kelayakan jual dan pemulihan stok memakai aftercare/ledger, bukan mengembalikan saldo setiap refund secara otomatis.
- Pengajuan komplain tersedia saat `TERKIRIM` dan masih dalam jendela P-11 (default 24 jam). Foto bukti mengikuti P-27 dan P-42. Tiket KP-... merupakan referensi yang dapat dicari lewat search pesanan staf beserta nomor RV. Kategori layu/rusak/salah pesanan/kurang item/terlambat/tidak diterima sesuai jenis produk. Jangan mengubah status komplain agar melewati batas bukti atau menghukum semua pesanan.
- Status komplain `DIAJUKAN`, `DALAM_TINJAUAN`, `DISETUJUI`, `DITOLAK`, `DIESKALASI`, `SELESAI`. Toko memberi respons dan keputusan pengganti tanpa biaya, refund sebagian/penuh, atau tolak dengan alasan. Hasil terlihat di pelanggan. Banding sesuai P-17. R8 menambah eskalasi tenggat respons awal: jika `DIAJUKAN` dan belum ada respons pertama sampai P-12 (default 24 jam), cron menandai `DIESKALASI`, badge **Lewat Tenggat**, alih penanganan ke SuperAdmin, audit `ORDER_COMPLAINT_DEADLINE_ESCALATED`. Bedakan eskalasi tenggat dari banding melalui `jumlah_pengajuan_banding`. Pesanan tetap ditahan sampai komplain selesai. Jangan auto-close tiket yang dibiarkan Admin.
- Refund dari komplain yang disetujui mula-mula `DIAJUKAN`. `MidtransRefundService::decide()` menolak pengaju yang menyetujui sendiri **termasuk SuperAdmin**. Di atas P-18 hanya SuperAdmin berbeda yang dapat menyetujui. Pemilik pernah bertanya apakah SuperAdmin boleh mengajukan sendiri serta ACC sendiri; sumber saat snapshot masih menerapkan maker-checker. Jangan menafsirkan pertanyaan tersebut sebagai persetujuan mengganti kebijakan. Refund otomatis sistem pada penyebab yang diizinkan memakai jalur terpisah. Pengajuan/approval manual, batas nominal pembayaran terverifikasi dan status dispute diperiksa.
- Refund `DISETUJUI` mengubah status pembayaran menjadi `REFUND_DIPROSES`; action **Proses atau periksa refund** atau cron memanggil/poll provider. `BERHASIL` baru setelah kecocokan ref refund, amount, currency, method dan konfirmasi Midtrans. Penuh → `DIKEMBALIKAN_PENUH`, sebagian → `DIKEMBALIKAN_SEBAGIAN`. Proses retry/manually escalated tetap tercatat. P-19 memuat target kerja refund; status provider dan waktu bank berbeda dari target pemrosesan internal.
- Cron `bin/cron/auto-complete-orders.php` berurutan menjalankan `escalateOverdue()`, `settleDecisions()`, `OrderFulfillment::completeExpired()`, cleanup bukti orphan. Keputusan tolak tanpa banding setelah tenggat P-17 dapat selesai. Komplain refund disetujui dan refund `BERHASIL` → tiket `SELESAI`; refund ditolak mengembalikan tinjauan/banding. Ketika tidak ada tiket terbuka, order `TERKIRIM` dapat `SELESAI` jika jendela komplain berakhir **atau** telah ada tiket `SELESAI`. Jalur penerimaan manual juga menolak komplain terbuka. Tidak ada auto-complete selama komplain masih terbuka.

### 5.8. Pusat Notifikasi dan SMTP

`BusinessNotifications`, `NotificationEvents`, `NotificationJobs`, `StoreUpdateNotifications`, `MaterialStockAlerts`, `NotificationController`, `BusinessMailWorker`, `SmtpMailTransport`. Sumber notifikasi nyata `notifikasi` + `antrean_keluar`, eventKey hash per penerima. Jangan mengirim email langsung dari JS atau mengulang kirim pada setiap read. Transaksi menulis outbox idempotent; worker mengirim dan mencatat hasil/retry. Recipient dipilih sesuai role dan akun aktif, tautan menuju detail yang diotorisasi.

- Pesanan dibuat, pembayaran, pengiriman, terkirim, komplain/keputusan/banding, refund, eskalasi dan penjadwalan ulang memberi informasi pelanggan dan staf sesuai event. Notifikasi transaksi dapat masuk email SMTP nyata; pemilik sudah mengonfirmasi email ke pelanggan dan staf diterima.
- Pemilik menemukan urutan email terbalik. Dashboard update mengatur worker mengirim email transaksi berurutan per order/penerima, email berikutnya menunggu sebelumnya dan jeda; Gmail sering menampilkan pesan terbaru di atas, bedakan urutan pengiriman dari tampilan inbox. Uji order dibuat dahulu lalu pembayaran sukses, tanpa duplikasi saat poll. Latensi SMTP eksternal tetap bergantung provider.
- Update Sistem pelanggan (produk baru, promo berlangsung, stok wishlist menipis, pengumuman maintenance toko oleh SuperAdmin) memakai in-app (`DASBOR_INTERNAL`, `email=false`) saat snapshot. Pengumuman pemasaran tidak mengubah mode layanan. Email keamanan/transaksi dan alarm operasional staf mengikuti kebijakan event yang tersendiri, jangan menonaktifkan seluruh SMTP karena update sistem tidak masuk Gmail. Pengiriman pemasaran email memerlukan keputusan pemilik dan alur yang tepat.
- API `GET /api/customer/notifications`, `/api/staff/notifications`; POST masing-masing `/read`, serta POST `/api/staff/notifications/announcement` untuk SuperAdmin. Gunakan `notification-popover.js`, shell pelanggan/staf dan halaman pusat notifikasi. Scope read per akun; kartu unread dan status email berbasis data.
- Cron `bin/cron/business-notifications.php` / wrapper UAT `run-business-notifications-uat.sh` per menit dan `business-notifications.log`. Worker berbeda dari OTP/auth outbox. Gunakan SMTP existing, hindari memindah/mencetak rahasia SMTP, mengaktifkan broadcast tak diminta atau mengirim data pelanggan sungguhan untuk tes.

### 5.9. Dashboard Operasional dan Laporan Operasional

Dashboard `OperationalDashboard`, `AdminDashboardController`, `staff-dashboard-live.js`; API `GET /api/staff/dashboard`. Ringkasan/pintasan, antrean dan pencarian dari DB, klaim prioritas pesan/komplain/refund/stok mengikuti keadaan. Revisi Dashboard/Notifikasi telah dilaporkan berhasil pemilik.

Laporan Operasional terbaru: `src/Domain/Orders/OperationalReport.php`, `src/Http/Controllers/Staff/OperationalReportController.php`, `public/pages/staff/operational-report.html`, CSS/JS `staff/reports/operational-report.*`. API `GET /api/staff/operational-report`, hanya Admin/SuperAdmin yang berwenang.

- Ringkasan, Pesanan dengan periode tanggal dibuat/tanggal kirim, Produk terlaris unit dipesan per SKU/satuan (pesanan batal dikecualikan), Stok & bahan dengan saldo fisik dan reservasi/alokasi, riwayat mutasi selama periode, Produksi buket dengan target/jadwal atau tanggal dibuat, Pengiriman dengan jadwal atau waktu serah/tanggal dibuat yang tepat. Tabel memuat filter, tautan detail yang relevan, dan ekspor CSV sesuai hasil aktif.
- Ringkasan stok adalah saldo **terkini** walau periode laporan lampau, tidak menyatakan saldo historis tanpa rekonstruksi ledger. Produk terlaris memakai nama/SKU snapshot, kategori produk saat ini. Produk dibuat sesuai pesanan dihitung melalui laporan pekerjaan dan bahan, hindari stok produk jadi sintetis. Bedakan unit jual dari pesanan dan omzet.
- Mode backend harus memakai data API; error bisa di-retry dan periode kosong menunjukkan kosong dengan teks simetris. Akses harus berizin, responsive sesuai desain. Jangan menampilkan demo ketika DB gagal. Uji URL query routing, filter per tab, ekspor hasil, dan cocokkan dengan ledger/pesanan DB.
- Laporan Keuangan SuperAdmin juga memiliki endpoint/backend `FinancialReport` (`/api/superadmin/financial-report`, periode current/previous 28 hari dan perbandingan, online/COD/refund/antrean rekonsiliasi), frontend live inline pada `financial-report.html`. Kode ini telah ada; roadmap peningkatan harus memperluas serta menguji fungsi existing sesuai desain dan kebutuhan pemilik, tidak membuat sistem paralel dan tidak menganggap seluruh laporan keuangan sudah terbukti UAT.

## 6. Status implementasi dan bukti penerimaan

Gunakan label **UAT dikonfirmasi** jika pemilik menyatakan hasil secara jelas; **lokal** bila ada implementasi atau fixture, **perlu UAT** bila belum ada bukti online; **sebagian** jika fungsi tertentu masih prototipe. Installer sukses hanya membuktikan tahap pemasangan yang dilaporkan, belum semua skenario fitur. Jangan mengulang tes yang sudah diterima tanpa regresi relevan.

| Area | Keadaan pada snapshot | Bukti/hal yang tersisa |
| --- | --- | --- |
| Akun pelanggan & staf/MFA/Google/SMTP auth, audit dan parameter | Implementasi, sebagian UAT lama dikonfirmasi | Handoff historis mencatat verifikasi email, login, reset, ganti email, Google dan pencabutan sesi staf; uji pemulihan dua akun/isolasi audit dan kasus negatif tersisa bila relevan. |
| Katalog + taksonomi/Produk & Varian | Implementasi aktif; pemilik melanjutkan setelah produk dan bahan | Foto, SKU, diskon terjadwal, mutasi/persetujuan stok. Jangan klaim tiap edge case sudah UAT. |
| Checkout Midtrans Sandbox dan pesanan reguler | UAT pembayaran dikonfirmasi | Pembayaran nyata Sandbox, flow COD/kurir bergantung izin. |
| Komplain keputusan non-refund | UAT dikonfirmasi | Pesanan `RV-261205-8468ED` selesai dan tiket dapat dicari setelah R6. |
| Komplain + refund QRIS | UAT refund berhasil dikonfirmasi | Pesanan `RV-261217-8D076E`, tiket `KP-38c40177f9c35ff0`, refund Rp37.000. Pemilik menunjukkan Midtrans Refund dan UI pelanggan Refund Berhasil. R7 badge hijau terpasang; penutupan otomatis order tersebut belum dilaporkan secara definitif. |
| Komplain lewat tenggat R8 | Implementasi, menunggu waktu UAT | Pastikan cron eskalasi, badge, role dan penahanan. Tidak ada konfirmasi independen tiket telah melewati tenggat. |
| Notifikasi dan email bisnis | UAT dikonfirmasi | Pelanggan dan staf menerima email; pemilik menyatakan update berikutnya berhasil. Uji urutan email untuk pesanan baru bila ada regresi. Sistem pelanggan in-app. |
| Produk/Bahan Produksi | Pemilik menyatakan bahan berhasil | SKU/kode bahan, mutasi, FEFO, persetujuan dan saldo nyata perlu dicocokkan bila alur disentuh. |
| Buket Kustom R4 | Checkout berhasil menurut pemilik | Integrasi resep, bahan dan antrean ada; UAT akhir produksi/ledger belum dikonfirmasi eksplisit. |
| Kalender R2 | Pemasangan dikonfirmasi | Tanggal tutup, kapasitas, reschedule dan email perlu skenario end-to-end yang terdokumentasi. |
| Ingat saya 14 hari | Fitur dan paket tersedia, screenshot login pemilik | Persistensi setelah restart browser, logout/revocation masih perlu bukti manual bila belum diuji. |
| Biteship Instan R2 dan asal | Pemasangan serta checkout/pembayaran Mudah Layu dikonfirmasi | Booking dan tracking dari `RV-261221-E239A8` belum lulus, karena modal Simpan sebelumnya tidak memberi feedback. Uji setelah Laporan Operasional R2. |
| Laporan Operasional + fix booking & kalender R2 | UAT dikonfirmasi pemilik (24 Des 2026) | Pemilik melaporkan UAT selesai dengan sukses. |
| Manajemen Pelanggan Admin/SuperAdmin (P1 + R2) | R1 UAT dikonfirmasi; R2 siap pasang & lokal lulus penuh | R1 terpasang, cabut sesi & aktivasi ulang terkonfirmasi pemilik. R2 menambah notifikasi akun diblokir (email & Google) serta pencarian non-blocking; lulus auth HTTP (158 cek), Google OIDC (50 cek), penghapusan akun (20 cek), integrasi (50 cek), dan E2E browser query-routing. |
| Rekonsiliasi/keuangan/audit/staf/parameter | Ada endpoint serta sebagian UI live dan tes sebelumnya | Teliti yang sudah aktif; perlu penyelesaian fitur dan UAT yang tersisa. |
| Persetujuan Sensitif pusat, bantuan/status staf | P2, P3 & P4 R2 UAT dikonfirmasi | P2 (`afd37c2`), P3 (`4fc751f`), perbaikan worker email bisnis (`BusinessMailWorker` + `business-notifications.php`), dan P4 R2 (Pusat Bantuan live `staff-help-live.js`, Kondisi Sistem live `staff-status-live.js` + `GET /api/staff/system-status`, banding web SuperAdmin hilang sandi/MFA ke SuperAdmin kedua `lost-access-code`/`lost-access-request`, CLI pemulihan darurat `bin/staff-recovery.php`, perapian UI `staff-login.html` & label `audit-backend.js`) telah selesai, dikonfirmasi UAT, dan dipush ke `main`. |

Referensi status/order di tabel adalah pengenal pengujian dari pemilik, bukan record sumber yang bisa diedit agen. Jangan membuka data pelanggan lain untuk memverifikasi.

## 7. Deployment UAT dan paket incremental

### Topologi hosting terbaru yang diketahui

| Item | Nilai |
| --- | --- |
| Akun shell pemilik | `berryl`, tanpa asumsi sudo |
| Parent hosting | `/home/berryl/public_html` |
| Web root UAT | `/home/berryl/public_html/uat.rylvagreen.biz.id` |
| Folder privat UAT | `/home/berryl/public_html/_rylva_green_uat` |
| Rilis privat aktif terakhir tampak pada log | `/home/berryl/public_html/_rylva_green_uat/releases/20261205_082142_eee74780` |
| Web gateway UAT | `uat.rylvagreen.biz.id/index.php`, merujuk rilis aktif |
| PHP CLI | `/usr/bin/php` (historis host PHP 8.2) |
| Profil audit hosting | `shared-account-uat`, verifikasi produksi independen masih diperlukan [ADR-007](adr/ADR-007-shared-account-hosting-uat.md) |

Domain utama historis menggunakan `_rylva_green_private` dan `rylvagreen.biz.id`; rujuk handoff lama hanya bila pekerjaan ditujukan ke domain utama. **Jangan menyamakan dua instalasi.** Banyak ZIP incremental UAT Desember memodifikasi rilis aktif dengan satu ID tetap. ID rilis tidak membuktikan semua patch aktif. `index.php` yang aktif, manifest paket dan referensi file HTML privat/current CSS/JS publik menentukan keadaan aktual.

### Urutan paket lokal Desember dan prasyarat

Setiap baris merujuk `storage/reports/<folder>/<nama>.zip`. Sebagian rilis awal adalah sejarah; jangan menginstal semua paket ulang berurutan. Ikuti paket terakhir yang berhasil dipasang dan prasyarat patch berikutnya. Periksa README/manifest masing-masing. Banyak ZIP diabaikan Git; clone baru tidak otomatis memilikinya. Beberapa paket manual historis mengandung env privat; tidak semua aman dibagikan.

| Folder | Arsip atau keluarga | Konteks |
| --- | --- | --- |
| `uat-akun-qris-ongkir`, `uat-kurir` | 20261205 | Akun, QRIS dan tarif/kurir tahap awal. |
| `uat-deploy` | `rylva-uat-payment-c4f49ff.zip` | Integrasi pembayaran UAT, 11 Desember. |
| `uat-tracking-tabs`, `uat-cod-biteship`, `uat-account-payment-tracking`, `uat-biteship-tracking` | 20261213, COD R2 | Tracking, COD, pembayaran/account. Periksa paket spesifik saat menelusuri baseline CSS/JS. |
| `uat-lokasi-kurir` | 20261217 | Lokasi layanan/kurir. |
| `uat-komplain` | `rylva-uat-komplain-20261217-r8.zip` | R5 cron/rollback, R6 pencarian dan modal, R7 badge, R8 eskalasi. Jangan rollback seluruh rilis ke snapshot R5 setelah pengguna memakai fitur baru. |
| `uat-notifikasi` | `rylva-uat-notifikasi-20261219-r2.zip` | R2 penyesuaian baseline; notifikasi/SMTP outbox dan cron. |
| `uat-dashboard` | `rylva-uat-dashboard-20261219.zip` | Dashboard live, bell/pintasan, pemisahan Pesanan/Sistem, email tersusun. |
| `uat-produk` | `rylva-uat-produk-20261220.zip` | Produk/varian/foto/SKU/diskon/stock-workspace. |
| `uat-bahan` | `rylva-uat-bahan-20261220.zip` | Bahan produksi, migrasi 0007, perbaikan preview dan badge lonceng. |
| `uat-buket` | `rylva-uat-buket-20261220-r4.zip` | Buket produksi, migrasi 0008 pada seri awal, R4 checkout/overlay/material tetap/direct add. |
| `uat-kalender` | `rylva-uat-kalender-20261220-r2.zip` | Migrasi 0009, perubahan jadwal dan alur buket/pesanan. |
| `uat-ingat-saya` | `rylva-uat-ingat-saya-20261220.zip` | Migrasi 0010. |
| `uat-biteship-instan` | `rylva-uat-biteship-instan-20261221-r2.zip` | R1 migrasi 0011, R2 migrasi 0012, date picker, metode pembayaran, origin UAT. Pemilik mengonfirmasi pemasangan R2 dan checkout. |
| `uat-laporan-operasional` | `rylva-uat-laporan-operasional-20261221-r2.zip` | Laporan Operasional live & perbaikan modal booking/kalender. Pemilik mengonfirmasi UAT selesai dengan sukses (24 Des 2026). |
| `uat-pelanggan` | **`rylva-uat-pelanggan-20261224-r2.zip`** | R1 (`rylva-uat-pelanggan-20261224.zip`, migrasi `0013`) terpasang & dikonfirmasi pemilik. R2 menambah notifikasi akun diblokir (email & Google) serta pencarian non-blocking (`v20261224-pelanggan-r2`, ukuran `24.844` byte, SHA-256 `dcff40a2eb7d739d2be2dfe3d14f663ad46292116d088a6bfd976f3cad109486`). |

### Paket yang perlu diuji sekarang — Laporan Operasional R2

Arsip: `D:/rylva-green/storage/reports/uat-laporan-operasional/rylva-uat-laporan-operasional-20261221-r2.zip`, ukuran 32.111 byte, SHA-256 `4c85117f15ef3c03369fbc577943af869ca59d9fe04241cb2b686b5114a17de9` pada snapshot. Top directory memiliki nama yang sama tanpa `.zip`. Sumber staging berisi `prepare.php`, `update-uat.sh`, `patches.json`, `asset-patches.json`, `page-assets.json`, `new-files.txt`, `assets.txt`, `payload/`, `verify.php`, `README.txt`, `SHA256SUMS`.

Perintah pemilik setelah upload ZIP R2 hanya ke privat UAT:

```bash
cd /home/berryl/public_html/_rylva_green_uat &&
paket=$(mktemp -d "$PWD/.pasang-uat.laporan-operasional-r2.XXXXXXXX") &&
unzip -q rylva-uat-laporan-operasional-20261221-r2.zip -d "$paket" &&
bash "$paket/rylva-uat-laporan-operasional-20261221-r2/update-uat.sh"
```

Indikator `LAPORAN_OPERASIONAL_DB=OK`, `UPDATE_UAT=OK`, `LAPORAN_OPERASIONAL_R2_UAT=OK`. Ulangan yang sama dapat menampilkan `UPDATE_UAT=SUDAH_TERPASANG`. R1 berhenti sebelum publish dengan `Struktur berkas aktif berbeda: assets/css/staff/orders/orders-queue.css`, cadangan terbuat. R2 memperbaiki baseline tersebut dengan stylesheet tambahan khusus booking dan modal kalender, dan mengganti JS/CSS laporan pada halaman laporan menggunakan aset versi baru. R2 mempertahankan CSS shared lama, menambal dua JS booking/kalender aktif, dan memeriksa PHP serta database. Nama aset memakai `v20261221-operasional-r2`. Kode aplikasi commit 677df70 memuat perbaikan yang ekuivalen dalam stylesheet asal; perbedaan paket UAT ini disengaja untuk kompatibilitas installer. Tidak perlu rollback R1 jika preflight berhenti pada pesan tersebut.

Pengujian paket R2 lokal yang telah dilakukan: simulasikan CSS awal dan CSS paket pengiriman 4 Desember yang mereproduksi kegagalan R1 identik; R2 lolos keduanya, 6 perubahan berkas privat pada pass pertama dan 0 pada pass kedua. Verifikasi referensi kedua overlay, satu link per halaman, checksum ZIP internal, `php -l`, `node --check` dan `bash -n` lulus. R1/R2 generator dan simulasi berada di `storage/cache/build-operational-report-uat.py`, `build-operational-report-r2-uat.py`, `verify-operational-report-r2-uat.py`; cache ignored. Tes fitur database/browser sebelumnya memakai source aplikasi; pengujian staging R2 membuktikan persiapan/kompatibilitas dan idempotensi, **belum eksekusi instalasi pada host aktual**.

### Aturan membangun ZIP berikutnya dan mengatasi mismatch

Ini penting karena error `Struktur berkas aktif berbeda` pernah terjadi di MidtransRefundService, CheckoutService dan orders-queue.css pada paket yang dibangun dari baseline berbeda. Jangan mengulang strategi full overwrite hanya supaya install lolos.

1. Catat commit sumber, tujuan paket, paket UAT terakhir diketahui berhasil, migration yang perlu ada, aset aktif yang dirujuk halaman. Periksa isi arsip tahapan sebelumnya yang masih tersedia dan perbedaan dengan sumber. Gunakan sumber dan baseline aktif yang sesuai. Jika data belum cukup, minta informasi metadata/hash/fragment terarah yang disanitasi, jangan minta seluruh env.
2. Gunakan update incremental: patch PHP/JS terarah dengan pemeriksaan konteks/idempotensi yang memadai, file baru sesuai module, asset version baru supaya cache aman. Untuk CSS shared yang telah dipatch beberapa versi, overlay scoped pada halaman terkait lebih aman bila efek setara dan tidak mengubah desain. Jangan menghapus pemeriksaan anchor/mismatch, menimpa file aktif yang belum dipahami, atau memaksa patch terhadap data lain.
3. Mode query routing UAT wajib diuji: jalur dan URL hasil render, asset loader, dynamic links, API route dan navigasi. Adapt JS yang di-copy dari source dengan helper repo. Gunakan `../../assets/` dan versioning yang mengikuti konvensi installer; periksa referensi payload vs `assets.txt`/manifest.
4. ZIP lokal: nama paket dan nomor revisi unik, `README.txt`, perintah bash `update-uat.sh`/helper, `SHA256SUMS`, manifest/daftar file, perubahan schema bila ada, backup dan recoverability. Installer memeriksa parent, gateway dan rilis aktif, menolak path/symlink tidak sah, mengunci, menyiapkan semua kandidat sebelum publish, lint/cek, backup, publish atomik, verifikasi DB, dan mengembalikan file yang diubah bila gagal. Ulangan idempotent. Gunakan idiom installer UAT increment yang sukses, bukan installer full release warisan tanpa memeriksa tujuannya.
5. Jangan memasukkan `.env`, bootstrap staf privat, data pengguna/DB nyata, cookie, foto bukti pelanggan, folder `storage` penuh atau artefak fixture ke patch UAT. Konfigurasi aktif/merchant/SMTP yang sudah ada dipertahankan. Migrasi baru wajib additive dan diuji pada schema baru serta upgrade yang berisi data.
6. Uji minimal lint file yang berubah, integrasi normal dan negatif, mode query routing, fixture DB dengan keadaan sebelumnya, prepare lalu ulang, verifikasi SHA ZIP. Bila perubahan menyentuh CSS shared atau halaman dengan referensi aset jamak, uji minimal baseline awal dan versi paket terakhir yang diketahui. Jangan menyatakan pengujian staging berhasil jika hanya lint.
7. Berikan nama file unduhan yang klik-able, perintah Bash lengkap, indikator sukses, skenario tes setelah pasang, serta batas pengujian lokal. Pemilik mengunggah/menjalankan di hosting sendiri. Simpan versi gagal untuk audit; jangan menimpa ZIP lama dengan isi baru menggunakan nama yang sama.

### Cron dan pemeliharaan yang perlu dipertahankan

- `bin/cron/auto-complete-orders.php` untuk eskalasi komplain, settlement dan penyelesaian order; `refund-retry.php` untuk refund; `poll-midtrans-payments.php`/poll payment yang dipakai konfigurasi aktif, `poll-courier-status.php` jika sudah dipasang; `business-notifications.php` untuk email transaksi/reminder/alert; cron OTP/auth dan audit sudah ada sejak M1.
- Job lain di `bin/cron/` seperti expiry order/reservasi, rekonsiliasi/consistency stock, retention, security monitor, audit verification, cleanup, payment reminder, PH timeout perlu audit apakah benar diimplementasikan dan terdaftar. Keberadaan file atau nama job tidak membuktikan eksekusi cron. Jangan menambah duplikasi yang memproses event sama di rilis lama dan baru.
- Periksa daftar cron, wrapper aktif, lock (`flock` sesuai host), pointer rilis, error log privat dan keluaran count yang disanitasi. Keluaran 0 sah bila tidak ada item eligible. Jika update membuat rilis ID baru, pastikan cron memang mengarah ke rilis baru. Jika patch in-place, pertahankan wrapper yang telah aktif. Jangan mengganti jadwal lain milik pengguna.
- Audit historis memakai hash-chain, anchor terverifikasi, verifier dan akses berdasarkan role. **Jangan initialize anchor ulang.** Profile shared-account UAT tidak menjamin isolasi audit produksi. Backup/pemulihan DB, rilis dan media dilakukan sesuai runbook; pemulihan harus di lingkungan terisolasi dan tidak merusak data aktif.

## 8. Pengujian dan cara mendiagnosis untuk agen baru

### Rutinitas ketika menerima tugas baru

1. Baca permintaan/screenshot pemilik, identifikasi role, halaman, order/tiket jika ada, versi paket aktif dan kondisi manual. Nyatakan asumsi yang diperlukan. Lihat Git status, file yang dirujuk HTML, service/controller/route, migration dan param terkait. Jangan mengubah UI yang sudah berjalan tanpa scope.
2. Reproduksi pada fixture yang relevan. Port 4178 untuk desain/prototipe, 4186 untuk proses nyata DB; jangan memakai state sementara prototipe sebagai bukti menyimpan. Untuk kasus provider, gunakan adapter Testing/mock yang diberi label dan fixtures. Jangan melakukan transaksi nyata, kirim email eksternal atau booking produksi dalam tes lokal.
3. Lakukan perubahan kecil yang mengikuti arsitektur. Gunakan transaksi/audit/idempotensi yang ada; periksa akses role yang salah, input stale/submission ganda, error provider, rollback dan data lama. Pastikan masuk lewat UI normal, jangan hanya memanggil internal helper lalu mengklaim selesai.
4. Uji lint dan integration/browser. Periksa data sebelum/sesudah; verifikasi reload, link, CSS dan state. Cek mobile/responsive jika UI disentuh. Beri bukti yang dapat diulang dengan CLI, tanpa kredensial. Jangan arahkan runner test ke server/DB UAT atau produksi.
5. Jika packaging diminta, gunakan aturan bagian 7 dan buat ZIP + Bash. Status UAT dicatat setelah pemilik menjalankan. Jika pengguna mengirim screenshot error, cari sumber spesifik dan perbaiki paket; jangan hanya menjelaskan error tanpa menyelesaikan artefak bila memungkinkan.

### Sumber pengujian yang tersedia

| Area | Skrip atau bukti untuk mulai |
| --- | --- |
| Syntax/foundation | `php tools/testing/php-lint.php`, `php tests/foundation.php`, `tools/testing/verify-ci-workflow.cjs`, `verify-foundation-http.cjs`, `tests/integration/` |
| Akun, MFA, keamanan, Google, audit | `verify-auth-http.cjs`, `verify-auth-browser.cjs --query`, `verify-google-http.cjs`, `verify-google-browser.cjs`, `verify-staff-management-http.cjs`, `verify-staff-profile.cjs`, `verify-staff-shell-session.cjs`, `verify-audit-hardening.cjs`, `verify-audit-reader.cjs`, `verify-superadmin-recovery.cjs` |
| Katalog, produk, stok, keranjang dan transaksi | `verify-taxonomy.cjs`, `verify-products.cjs`, `verify-products-browser.cjs`, `verify-public-catalog-browser.cjs`, `verify-catalog-admin-public.cjs`, `verify-stock-ledger.cjs`, `verify-stock-concurrency.cjs`, `verify-cart-stock-ui.cjs`, `tests/integration/manual-payment-evidence.php` |
| Bahan, buket | `verify-materials-live.cjs`, `verify-bouquet-production-live.cjs`, `tests/e2e/browser/verify-bouquet-edges.cjs`, integration PHP terkait |
| Kalender, Biteship, provider | `verify-delivery-calendar-live.cjs`, `verify-biteship-instant.cjs`, `verify-biteship-sandbox.php`, `verify-midtrans-sandbox.php`, `verify-integration-configuration.php`, `verify-auto-complete-uat.php` dan `.sh` (cek tujuan dan mode sebelum menjalankan) |
| Manajemen pelanggan | `verify-customer-deletion.cjs`, `verify-customers-live.cjs`, `tests/integration/customer-management.php` |
| Laporan operasional | `verify-operational-report-live.cjs`, `src/Domain/Orders/OperationalReport.php` dan `storage/cache/verify-operational-report-uat.php` bila tersedia |
| UI static dan mode query | `tests/e2e/browser/verify-*.cjs`, `tools/testing/verify-query-navigation.cjs`, `tools/testing/browser-runtime.cjs`, `tools/testing/run-public-ui-audit-suites.cjs` |

Semua nama pendek `verify-*.cjs` di tabel adalah relatif terhadap `tools/testing/`, kecuali path lengkap. Baca cara setup env fixture serta parameter masing-masing skrip sebelum menjalankan. Fixture setup yang memakai file penunjuk DB bersama harus dijalankan berurutan untuk engine yang sama; paralel dapat menabrakkan migrasi/fixture. GitHub Actions `.github/workflows/backend-ci.yml` mendukung PHP 8.2/8.3, database disposable, Composer dan Node locked; periksa bukti run remote terbaru setelah push. Jangan memakai bukti CI M0 lama sebagai kelulusan commit 677df70. Tes lokal sebelumnya untuk Laporan Operasional meliputi fixture MySQL, API/periode/role dan browser semua tab Admin/SuperAdmin; periksa kembali bila source berubah.

### Pemeriksaan manual UAT terdekat setelah R2

1. Pemilik memasang paket R2 dan melaporkan tiga marker sukses. Bila muncul error, catat nama berkas/label preflight; jangan lanjut ke update berikutnya sebelum memahami keadaan.
2. Admin/SuperAdmin buka Laporan Operasional, pilih tanggal yang mencakup order uji nyata, bandingkan Ringkasan/Pesanan/SKU terlaris dengan Manajemen Pesanan. Periksa empat subtab Stok & bahan, produksi, pengiriman, periode kosong, Muat ulang, filter dan CSV. Cocokkan ledger/receipts, kode bahan serta histori pesanan. Pastikan akses pelanggan ke endpoint ditolak.
3. Buka order Mudah Layu `RV-261221-E239A8` bila masih layak. Detail harus menunjukkan jadwal dan kurir yang dipilih. Di Serahkan ke kurir, cek alignment checkbox, validasi nomor HP/foto ketika kosong, error yang terlihat, tombol processing dan status pulih. Lakukan booking Testing hanya saat jadwal dan service memenuhi syarat. Cocokkan order Biteship Testing (referensi, tarif, status, resi), tracking di pelanggan/staf; jangan retry buta jika booking pertama mungkin berhasil.
4. Kalender Tutup. Uji override Pagi 0 untuk satu tanggal, tanggal lain default masih tersedia. Uji kembali default, quota penuh, hari tutup disabled, pemilihan date picker, lead time yang melewati sebagian slot. Jadwalkan ulang order eligible dengan kanal nyata/waktu persetujuan/alasan; periksa audit, target produksi, notifikasi dan email pelanggan. Jika punya data uji yang masih dibooking, jangan memaksa reschedule.
5. Buket. Catat saldo dan available bahan, checkout buket konfigurasi yang ada, bayar Sandbox, temukan dari Manajemen Pesanan menuju Produksi, mulai rangkai, catat alokasi dan pemakaian, akhiri produksi. Cocokkan kebutuhan × jumlah dengan penurunan saldo bahan yang nyata dan tidak ganda saat klik/reload. Lanjut serah kurir jika eligible.
6. Komplain. Periksa `RV-261217-8D076E` setelah cron bila masih ada, pastikan Refund Berhasil, komplain selesai, order selesai. Buat tiket terpisah lewat jalur UAT untuk menguji tenggat: tanggapan tidak diberikan oleh Admin, tunggu/tes fixture time yang benar, lalu pastikan eskalasi ke SuperAdmin dan pesanan tertahan. Jangan ubah timestamp pesanan UAT nyata untuk mempercepat tes. Untuk refund manual gunakan dua staf sesuai otoritas, proses provider, cocokkan Rp dan status. Pastikan badge dan hasil keputusan di pelanggan.
7. Verifikasi Ingat saya dengan browser biasa (cookie tidak dihapus otomatis). Centang, login, tutup/ulang browser, buka UAT; logout harus mencabut akses. Pengaturan browser dan keamanan akun dapat mengakhiri sesi. Staf tetap mengikuti kebijakan sesi tersendiri.

Jurnal pengujian sebaiknya memuat waktu WIB, rilis dan paket, role, nomor referensi uji, langkah, hasil UI/API/provider yang telah disanitasi, serta kendala atau bug. Gunakan `docs/testing/manual-uat-session-template.md` jika cocok. Jangan menyimpan OTP, session, alamat lengkap pelanggan, foto rahasia, atau data bank di log handoff.

## 9. Hal yang sering keliru dan wajib dicegah

| Gejala | Pemeriksaan yang benar |
| --- | --- |
| Produk disimpan di 4178 tidak tampil di 4186 | 4178 memakai prototipe/in-memory; gunakan editor PHP fixture yang sama dengan katalog DB. |
| URL `?role=superadmin` tampil seperti staf | Verifikasi session role live serta izin route. Parameter query format desain tidak memberikan hak akses. |
| Status komplain Disetujui, refund belum sukses | Keputusan toko, approval refund, request dan konfirmasi provider berbeda; periksa `pengembalian_dana` dan proses/periksa. |
| Refund diajukan SuperAdmin tidak bisa disetujui akun sama | Maker-checker ada di server. Gunakan staf berbeda yang eligible; jangan memaksa UI, SQL atau menghapus otorisasi. |
| Pesanan tidak tertutup otomatis | Cek komplain terbuka, batas jendela, settlement/refund/banding, log cron, rilis aktif dan eligibility. |
| Slot 20.00 tidak dapat dipilih pada jam 17 | Cek rentang 16–20, lead jenis produk, pembulatan pickup, kuota, hari libur, zona WIB. Setelah waktu siap melampaui akhir slot, gunakan tanggal lain. |
| Pagi tutup pada semua tanggal | Cek kapasitas default dan override tanggal; R2 tidak otomatis mengubah kuota 0 lama agar tidak mengganti keputusan pemilik. |
| Kurir tidak dimuat | Periksa alamat gudang lengkap, origin/destination pin, berat, service, jadwal, Testing status dan response provider. Jangan membuat tarif fallback palsu. |
| Simpan booking tidak merespons | Periksa validasi HTML/handler, nomor HP dan bukti, errorRegion, request/response sanitized dan browser script aktif. Perbaikan R2 harus diuji. |
| Email transaksi tampak terbalik | Gmail mengurutkan terbaru di atas; cek event creation/outbox per penerima dan waktu kirim. Jangan menambah delay tanpa memeriksa worker existing. |
| Update sistem pelanggan tidak masuk Gmail | `StoreUpdateNotifications` dan announcement menggunakan in-app. Transaksi/keamanan dengan email mengikuti event berbeda. |
| Status installer menunjukkan struktur file berbeda | Preflight melindungi fitur existing. Bandingkan active asset dari halaman/rilis, manifest patch terbaru sebelumnya, cari konteks berbeda. Jangan menonaktifkan check. |
| UI masih berisi contoh di mode backend | Pastikan mode backend dan renderer aktif, endpoint/role/DB. Kalau belum ada API, tandai sebagian dan selesaikan sambungan yang diminta tanpa merancang ulang. |
| Google ERR_TIMED_OUT | Periksa jangkauan provider/browser/network dahulu; jangan reset secret/redirect berdasarkan timeout saja. |

## 10. Roadmap pengembangan dan keberlangsungan

Roadmap berikut adalah urutan kerja yang disarankan sesuai keadaan kode dan permintaan pemilik untuk menyelesaikan fitur Admin/SuperAdmin. Prioritas yang dipilih pemilik dapat mengubah urutan. Gunakan [spesifikasi v2.6](specifications/spesifikasi-proyek-v2.6.md), [backlog historis](implementation-backlog.md) dan [jadwal lama](implementation-schedule.md) sebagai sumber requirement. Jangan menyalin status historis sebagai status terkini, membuat tanggal janji selesai atau mengaktifkan fitur produksi dari roadmap saja.

### P0 — Tutup loop UAT yang sedang berlangsung

**Tujuan:** memastikan rilis yang diberikan benar-benar terpasang pada UAT dan fitur operasional yang baru mempunyai bukti end-to-end nyata.

- Pasang Laporan Operasional R2, uji seluruh tab dan CSV dengan role Admin/SuperAdmin, cocokkan dengan DB UI. Perbaiki blocker yang dilaporkan pemilik (termasuk booking dan kalender), jangan meneruskan ZIP dari baseline yang salah.
- Selesaikan pengujian booking Biteship Testing dan tracking order Mudah Layu yang dibayar, tanpa booking ganda, dan periksa cron/provider serta feedback ke pelanggan. Catat status konfigurasi Testing/layanan yang benar-benar tersedia.
- Uji override kapasitas dan reschedule + notifikasi/email, produksi buket selesai dan mutasi bahan. Uji komplain timeout R8, refund terminal, auto-complete. Pisahkan bukti sukses installer dengan bukti fungsi.
- Periksa sekali daftar paket dan hasil preflight sebagai manifest release host aktual yang telah dikonfirmasi. Simpan dokumentasi status untuk agen berikutnya, bukan mengulang pemasangan.

### P1 — Manajemen Pelanggan Admin/SuperAdmin (kandidat fitur selanjutnya)

Alasan: `public/pages/staff/customers.html` sudah mempunyai desain, `customers-entry.js` di mode live mengarah ke `customer-deletions.js`, dan `CustomerAdminController.php` masih kerangka. Artinya subset anonimisasi tersedia dan tidak boleh rusak saat fitur pelanggan diperluas.

Pekerjaan sesuai kebutuhan pemilik dan desain existing:

- Tampilkan daftar pelanggan sebenarnya, pencarian nama/email/ID yang aman, filter status, akun, pagination dan detail dengan ruang lingkup data yang diizinkan. Ringkasan transaksi yang relevan via data order/riwayat, tautan ke Manajemen Pesanan/komplain yang owner/role-nya benar. Jangan tampilkan sandi, token, OTP atau data pembayaran rahasia.
- Sambungkan tindakan yang memang didukung matriks akses v2.6, termasuk pengelolaan status dan verifikasi/perubahan yang diizinkan memakai audit, alasan dan session revocation bila dibutuhkan. Hindari staff edit sandi atau menyamar menjadi pelanggan. Pertahankan alur deletion/anonymisasi yang telah tersedia, larangan hard delete record yang terikat transaksi, serta kebijakan data.
- Gunakan endpoint/controller/domain yang ada apabila cocok, sambungkan renderer existing. Uji Admin, SuperAdmin, Customer, anonim, filter, empty/error, detail, aksi dan audit. Jangan mengubah tampilan yang sudah disetujui. ZIP UAT incremental bila pemilik meminta.

### P2 — Persetujuan Sensitif SuperAdmin dan penyelesaian pusat pekerjaan

Alasan: stok produk/bahan, refund, rekonsiliasi manual, pemulihan staf/akun telah memiliki mekanisme masing-masing. Halaman `sensitive-approvals.html` masih menggunakan renderer review/store prototipe dan `SensitiveOperationController.php` kerangka. Ini peluang menghubungkan antrean nyata tanpa menduplikasi prosedur keputusan.

- Inventarisasi operasi yang membutuhkan approval menurut spesifikasi dan implementasi. Tampilkan daftar permintaan, jenis, pengaju, waktu, alasan, nilai yang diminta dan detail bukti yang diotorisasi. Gunakan keputusan/hasil domain asli, link ke detail order/stock/payment atau adapter yang memanggil action existing. Jangan buat tabel approval baru generik tanpa memeriksa tabel persetujuan yang telah ada.
- Pertahankan maker-checker, batas P-18/P-23 sesuai konteks, versi stale, dan larangan self-approval. Jangan beri Admin akses ke keputusan khusus SuperAdmin. Audit wajib tercatat satu kali dan status di semua halaman konsisten setelah aksi. Kerangka controller/halaman tidak membuktikan fasilitas approve benar-benar berjalan.
- Uji kasus pemohon dan pemeriksa berbeda, role yang salah, alasan/bukti tidak lengkap, keputusan ganda, pembaruan paralel, penolakan, tautan notifikasi dan histori. Sinkronkan daftar existing dan pusat approval tanpa memperbolehkan dua approval atas satu record.

### P3 — Finalisasi Rekonsiliasi dan Laporan Keuangan SuperAdmin

Alasan: backend PaymentReviewQueue/ManualPaymentEvidence dan FinancialReport telah ada. Audit fungsi yang belum teruji di UAT, jangan rebuild dari nol.

- Rekonsiliasi payment mismatch/late/duplicate, bukti manual dan keputusan staf berbeda, COD dan refund retry, status penyedia, riwayat audit dan notifikasi. Cocokkan jumlah pembayaran terverifikasi, invoice historis, refund terminal, nominal COD masih menunggu, dan per-channel. Pembayaran elektronik diambil dari sumber tepercaya pada DB/verified provider.
- Laporan keuangan: review periode/perbandingan, filter dan export yang diperlukan, gross vs refund/net, status pembayaran, refund reason, pending COD/dispute, hubungan dengan laporan operasional. Definisikan metrik dan periode sesuai implementasi/pemilik, jangan menyebut penerimaan sebagai laba tanpa data biaya yang sesuai. Semua perhitungan rupiah integer, tanggal WIB/UTC benar, akses SuperAdmin.
- Uji order reguler, buket, COD, gagal bayar, terlambat, duplikat, refund sebagian/penuh dan period empty. Cocokkan nominal terverifikasi dengan transaksi uji provider. Jangan backfill status yang tidak terverifikasi.

### P4 — Penyelesaian area staf dan fitur dukungan lain

- Audit Halaman Akun Staf, Profil & Keamanan, System Parameters, Audit Log, Status Layanan, Bantuan Staf dan semua tombol sesuai prioritas pemilik. Sudah ada banyak backend aktif pada staf/auth/audit/parameter; selesaikan bagian yang masih contoh atau aksi yang tidak efektif. Gabungkan indikator status/cron dan notifikasi ke sumber yang aman, tanpa membocorkan log/rahasia, serta pertahankan pintasan prioritas sidebar.
- Jika pemilik menginginkan **Chat toko/pusat bantuan pelanggan** sebagai fitur nyata, tentukan fungsi, privasi, scope komunikasi dan UX terlebih dulu. Saat ini tidak ada chat toko terintegrasi; kanal Chat toko telah dihapus dari reschedule baru. Jangan menambahkan link palsu, simulasi percakapan, atau mengklaim real-time chat tanpa backend. Pertahankan kanal komunikasi yang benar untuk kesepakatan.
- Review halaman publik/footer, kebijakan, panduan dan mitra florist menurut kebutuhan data sebenarnya; katalog tidak otomatis berarti seluruh informasi publik, product review atau dukungan sudah live. Controller warisan dan teks contoh harus dievaluasi sebelum integrasi baru. Pelanggan melihat informasi yang memang tersedia.

### P5 — Penguatan operasi dan gerbang produksi

Lakukan bersama pemilik ketika fitur inti telah diterima, menggunakan [runbook checkout Midtrans produksi](runbook/checkout-midtrans-produksi.md), [hardening audit](runbook/audit-hardening-and-cutover.md) dan spesifikasi bagian 24–25. Banyak integrasi saat ini adalah UAT/sandbox, jadi keputusan cutover produksi mempunyai prasyarat nyata.

- Verifikasi CI/GitHub commit terbaru, tes backend PHP 8.2/8.3 dan kompatibilitas MySQL/MariaDB, browser desktop/ponsel, query routing, semua route authorization, CSRF, rate limit, upload, expiry, retry idempotent, akses data akun berbeda dan role escalation. Perbaiki regresi sebelum menaikkan rilis.
- Buat matriks fitur: endpoint live, UI, test lokal, test manual UAT, dependensi/config, status, owner issue. Periksa semua halaman staff/superadmin dan customer yang aktif dari `config/routes.php`; prioritaskan placeholder yang akan dipakai nyata.
- Audit jobs periodik: auto-complete/refund/notifikasi, payment/courier polling, expiry reservasi, stok consistency, retensi dan PH, keamanan, audit chain. Pastikan schedule, lock, log, alur recovery dan alert sesuai spesifikasi. Eksekusi fixture dan bukti jadwal UAT aktual berbeda, uji dua-duanya. Hindari menambah cron yang duplikat.
- Backup dan restore terpisah yang sudah diuji untuk DB, rilis dan media shared. Verifikasi grant/audit isolation produksi, anchor dan akses file; UAT shared-account merupakan keterbatasan yang sudah dicatat. Simpan konfigurasi rahasia di privat/env. Periksa expiry OAuth/SMTP/key dan pengaturan DNS/TLS melalui sumber resmi saat perubahan dibutuhkan.
- Tinjau kebijakan pelanggan dan operasional (data pelanggan, metode pembayaran, refund, waktu persiapan, kurir, kapasitas, toko tutup). Konfirmasi dengan pemilik mengenai kanal pembayaran produksi, origin gudang nyata, jenis pengiriman, hak COD, tarif, SLA, informasi perawatan dan data katalog nyata. Jangan mengaktifkan server key produksi atau mengganti merchant/gudang Testing berdasarkan roadmap.
- Cutover: siapkan paket terpisah yang diverifikasi dengan ID dan checksum, migration upgrade, perencanaan backup/maintenance, smoke test dan recovery. Jangan arahkan ZIP incremental UAT langsung ke domain produksi. Pemilik yang menjalankan deployment dengan panduan yang sesuai dan menyetujui perubahan pengaturan layanan nyata.

### Kriteria selesai tiap fitur mendatang

- Lingkup yang diminta pemilik benar-benar tersedia melalui halaman/aksi normal, role dan data asli, tidak ada skeleton yang berpura-pura sukses. UI tetap sesuai desain, loading/empty/error lintas state dan navigasi jujur.
- Backend validasi, transaksi, idempotency, permission/audit, snapshot dan cron/notification yang relevan bekerja bersama; data lama masih dapat dibaca dan aksi lama tetap berfungsi kecuali perubahan yang diminta.
- Pengujian lokal meliputi jalur utama dan regresi terdampak serta kegagalan nyata. Paket UAT teruji jika diminta; pemilik mendapat file, Bash, marker instalasi dan detail uji setelah pemasangan.
- Catat status di handoff dan bukti yang tepat (kode vs uji vs pemasangan vs UAT). Handoff/roadmap diperbarui setelah perubahan besar agar agen baru tidak belajar dari asumsi lama. Jangan menghapus riwayat penerimaan.

## 11. Referensi penting dan lokasi bukti

- [AGENTS.md](../AGENTS.md) — aturan proyek dan desain mengikat.
- [DESIGN.md](../DESIGN.md), `.impeccable/design-full.md`, `public/assets/css/shared/tokens.css`, [desain per halaman](design/surfaces/) — acuan visual.
- [PRODUCT.md](../PRODUCT.md), [spesifikasi v2.6](specifications/spesifikasi-proyek-v2.6.md), [ADR](adr/), [kontrak integrasi](architecture/integration-contracts.md) — kebutuhan dan keputusan. Sebagian konteks PRODUCT/README lama adalah historis; status aktual di sini dan kode.
- `config/routes.php`, `config/system-parameters.json`, `database/migrations/` — kontrak dan sumber status aktual di repo.
- [Runbook lokal](runbook/local-catalog-review.md), [runbook fondasi](runbook/local-foundation.md), [routing Nginx DZA](runbook/dza-nginx-routing.md), [CI/staging](runbook/ci-and-staging.md), [deployment manual](runbook/manual-file-manager-deployment.md), [penguatan audit](runbook/audit-hardening-and-cutover.md).
- [Matriks manual UAT lama](testing/manual-hosting-uat.md), [template jurnal UAT](testing/manual-uat-session-template.md) — adaptasikan pada modul baru.
- [Backlog awal](implementation-backlog.md), [jadwal awal](implementation-schedule.md), [handoff 2 Desember](agent-handoff-history-2026-12-02.md), [riwayat 28 November](agent-handoff-history-2026-11-28.md) — riwayat dan baseline, status jangan dianggap terkini.
- `storage/reports/uat-*` — arsip pembaruan UAT dengan versi dan manifest; lokal/ignored. `storage/reports/foundation/` dan `storage/reports/handover/` — bukti lampau; baca tanggal dan scope sebelum mengutip hasil. Sumber dan konfigurasi contoh berada di Git. Bukti terkini dan paket bersih perlu ikut dipindahkan secara terpilih jika workstation berganti, hindari artefak privat lama.

**Posisi terakhir**: UAT Laporan Operasional R2, **P1 Manajemen Pelanggan (`306888a`)**, **P2 Pusat Persetujuan Sensitif SuperAdmin (`afd37c2`)**, **P3 Rekonsiliasi Pembayaran & Laporan Keuangan + Ekspor PDF Berdesain (`4fc751f`)**, perbaikan worker notifikasi email bisnis (`rylva-uat-notifikasi-email-fix-20261224.zip`), dan **P4 R2 Penyelesaian Area Staf, Halaman Pendukung, Banding Web & CLI Darurat SuperAdmin (`rylva-uat-area-staf-p4-20261224-r2.zip`)** telah selesai, dikonfirmasi UAT, dan dipush ke `origin/main`. Kandidat roadmap berikutnya: **P5 — Penguatan Operasi & Gerbang Produksi** (audit halaman publik/footer, cron/retensi, backup/restore, verifikasi keamanan & cutover produksi). Ikuti arahan pemilik serta data yang dapat dibuktikan.

## Isi katalog UAT — 24 Desember 2026

Pemilik meminta katalog siap isi dengan detail produk yang sesuai, kategori, atribut, harga, varian, panduan perawatan dan foto dari sumber nyata. Arahan foto terakhir: foto utama berlatar #FBF7F4 dan foto kedua harus menunjukkan objek yang sama, termasuk warna, bentuk serta motif. Tidak diperlukan perubahan desain atau source aplikasi.

- Paket data lokal: `storage/reports/uat-katalog-isi/rylva-uat-katalog-20261224.zip`. Paket 16 produk, 28 SKU jual, 20 definisi kategori (reuse yang sudah ada), 7 atribut, 32 foto dan atribusi lisensi. Foto utama menggunakan piksel objek foto sumber yang sama dengan foto kedua, disegmentasi ke latar seragam.
- Jalur pemasangan: `import-uat.sh --check`, lalu `--apply --actor=ID` menggunakan sesi SuperAdmin MFA UAT aktif. Opsi `--demo-stock` membuat receipt simulasi menggunakan layanan stok asli; harga, dimensi, berat dan stok demo adalah usulan untuk UAT. Produk existing dilewati.
- Integrasi MySQL 8.4.3 fixture lokal berhasil: 16 produk, 32 foto, 28 mutasi stok simulasi, 16 detail katalog publik. Impor ulang tidak menggandakan data. Sintaks PHP/Bash dan checksum ZIP lulus. Pemasangan hosting belum dikonfirmasi oleh pemilik.
- Sebelum penjualan produksi, pemilik perlu mencocokkan barang aktual, SKU pemasok, kemasan, harga dan stok. Pertahankan foto sesuai desain/warna/motif barang aktual dan atribusi foto publik. Jangan menyalin stok simulasi UAT ke produksi.
