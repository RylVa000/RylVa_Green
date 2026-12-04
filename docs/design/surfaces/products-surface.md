# Produk & Varian

Delta 30 November 2026: `products-entry.js` memilih editor backend saat aplikasi
aktif. Daftar/detail/form kini berasal dari PHP/database, dengan palet dan
shell incumbent dipertahankan. Logo resmi memakai wordmark gelap; ikon menu
berbeda per tujuan. Reset filter sejajar dengan input, header mobile tidak
menimpa kontrol akun, dan menu mulai tertutup. Editor satu kolom pada mobile,
tiga kolom pada desktop; foto diproses server. Stok readonly, konflik menjaga
draf dan pencarian tertunda tidak dapat menimpa editor. Rincian dan bukti ada
di [cakupan backend](../../coverage/products-backend-m2-2026-11-30.md).
Kontrak dan alur berikut tetap mendeskripsikan prototipe yang tersedia pada
preview lokal; jangan menganggap mutasi stok/BOM prototipe sudah menjadi API.

Mode: Operate. Target: `public/pages/staff/products.html`, dengan `public/assets/css/staff/catalog/products.css` serta `public/assets/js/staff/catalog/products-data.js`, `products.js`, dan `products-editor.js`. Kontrol pilihan memakai modul bersama `public/assets/js/shared/admin-controls.js` dan `public/assets/css/shared/admin-controls.css`. Ini ekstensi prototipe admin berbasis HTML, CSS, dan Vanilla JavaScript tanpa framework. Data sintetis dan perubahan hanya disimpan di memori tab.

## Direction contract

THESIS: Produk menjadi pintu masuk, tetapi keputusan stok dan harga selalu merujuk varian/SKU dan lokasi. Daftar menjadi bidang terbesar; penanda penting terhubung langsung ke filter atau tindakan.

OWN-WORLD: Poppins lokal, kanvas krem, sidebar sage, permukaan datar dan radius 8/12 px mengikuti halaman pesanan yang sudah disetujui. Tidak mengganti sistem global.

STORY: Admin memindai stok habis/menipis, mencari nama atau SKU, membuka varian, meninjau detail atau mengedit katalog. Penerimaan dan koreksi stok masuk melalui buku besar; penyesuaian besar Admin masuk antrean SuperAdmin.

FIRST VIEWPORT: Judul dan tambah produk, lokasi stok, pilihan Daftar produk/Mutasi stok/Persetujuan stok, ringkasan sebagai filter, satu penanda perhatian yang relevan, lalu pencarian dan tabel produk. Status katalog, penanganan, dan ketersediaan memiliki label serta ikon terpisah. Pada layar sempit, baris berubah menjadi kelompok berlabel.

FORM: Framed sheet, Taste seed 1683893219. Struktur produk/varian, form penuh, dan pencatatan stok mengikuti rencana yang telah diminta pengguna; shell incumbent dipertahankan.

FINISH: Pemeriksaan responsif dan alur, tinjauan independen, dokumentasi, serta asal setiap raster yang dikirim harus tercatat sebelum penyerahan. Hasil otomatis tidak menggantikan putusan reviewer.

## Alur dan cakupan terbangun

- Daftar mendukung pencarian nama produk, nama varian, dan SKU; filter status katalog, kategori, ketersediaan, serta penanganan; pengurutan dan pagination. Lokasi, pencarian, filter, urutan, halaman, ruang kerja, produk terbuka, tab, dan mode form disimpan pada URL. Kembali dari detail mempertahankan konteks daftar.
- Baris produk dapat diperluas menjadi tabel SKU. Saldo, reservasi aktif, dan stok tersedia ditampilkan terpisah per lokasi; tersedia dihitung dari saldo buku besar dikurangi reservasi. Ambang menipis adalah 1–5 satuan jual, sedangkan 0 ditandai Habis. Ringkasan stok dan penanda perhatian memakai SKU aktif di bawah produk aktif pada lokasi terpilih, terlepas dari filter daftar; tombol ringkasan menegakkan lingkup produk aktif.
- Detail memiliki empat tab: Informasi, Varian & harga, Stok & reservasi, dan Aktivitas. Status katalog, kebutuhan penanganan Mudah layu/Tahan lama, serta ketersediaan SKU tetap berdiri sendiri; warna selalu disertai label dan ikon SVG.
- Editor penuh memuat informasi produk, beberapa kategori dengan satu kategori utama, atribut deskriptif, pembuat kombinasi varian dari pilihan atribut, SKU unik, harga normal dan diskon berperiode, satuan jual, berat/dimensi, status varian, serta penanganan. Pembuat kombinasi menambahkan SKU tanpa menghapus riwayat SKU yang sudah ada. Varian baru dimulai dari stok 0; penerimaan dicatat melalui mutasi setelah katalog disimpan.
- Foto dapat dipilih dari berkas lokal, dipratinjau, diberi deskripsi, dihapus, atau dijadikan foto utama. Form mensyaratkan 1–8 foto JPG, PNG, atau WebP, maksimal 5 MB per foto; berkas dibaca dan diuji dapat didekode di browser. Ini bukan unggahan ke server.
- Penerimaan, penyesuaian, kerusakan, dan transfer memerlukan SKU, jumlah, referensi, serta alasan. Pengurangan yang mengambil unit terreservasi atau membuat saldo negatif ditolak. Transfer membuat catatan sumber dan tujuan, mempertahankan jumlah total serta lot/kedaluwarsa. Batch baru memerlukan kedaluwarsa setelah tanggal contoh; stok tanpa batch yang sudah ada tidak dapat diam-diam diubah menjadi pelacakan batch.
- Paket mendukung stok mandiri atau mengikuti komponen. Paket komponen dihitung dari komponen pembatas dan lokasi terpilih; stoknya tidak dapat dimutasi langsung. Paket bertingkat tidak didukung. Referensi komponen melindungi SKU dari penghapusan.
- Admin dapat mengelola katalog, kategori, serta mutasi. Penyesuaian manual Admin dengan nilai absolut lebih dari 20 satuan menjadi pengajuan; saldo belum berubah sampai SuperAdmin menyetujui. Keputusan memeriksa ulang saldo/reservasi; persetujuan dicatat sekali dan penolakan tidak mengubah stok.
- Perubahan harga lebih dari 50%, termasuk diskon terjadwal, memerlukan konfirmasi tambahan dan tercatat sebagai peringatan lokal untuk SuperAdmin. Ini bukan notifikasi atau persetujuan harga dari layanan nyata. Perubahan harga dan penonaktifan mempertahankan snapshot harga serta reservasi pesanan contoh yang sudah ada.
- Hapus permanen hanya tersedia bagi SuperAdmin untuk produk tanpa riwayat transaksi dan tanpa referensi SKU pada buku besar, reservasi, paket komponen, atau pengajuan persetujuan. Aturan referensi yang sama melindungi penghapusan varian. Kategori dapat ditambah dan diganti nama; hanya kategori yang belum dipakai produk dapat dihapus.
- Keadaan loading, gagal muat dengan coba ulang, katalog kosong, hasil filter kosong dengan reset, tautan produk hilang, validasi, konfirmasi, menyimpan, berhasil, serta gagal simpan dengan isian dipertahankan tersedia. Pindah dari perubahan belum tersimpan meminta konfirmasi. Pilihan pratinjau menyediakan simulasi kegagalan simpan dan pergantian peran.
- Tautan Produk & Varian dari dashboard, laporan keuangan, dan antrean pesanan telah tersambung; pratinjau SuperAdmin tetap terbawa. Menu keuangan, Audit Log penuh, dan pengaturan tetap mengikuti shell incumbent.

## Resep visual lokal

Poppins lokal, kanvas krem, sidebar sage, tinta hijau gelap, serta warna status yang diwarisi dari halaman pesanan dipertahankan. Judul desktop 26 px dengan bobot 600, teks kerja 13 px, radius kontrol 8 px dan lembar 12 px. Kontrol utama minimal 44 px; ringkasan filter memakai tinggi minimum 80 px agar hitungan dan lingkup terbaca. Permukaan datar menggunakan garis dan warna lembut sebagai pemisah, tanpa bayangan kartu.

Lembar daftar menjadi bidang terbesar. Thumbnail 52 px, gutter 24/12 px, serta bidang editor dan konteks 260 px adalah resep halaman ini. Di bawah 1280 px, baris katalog menjadi kelompok berlabel dan konteks editor berpindah ke atas. Rincian SKU memakai baris berlabel satu kolom di bawah 640 px dan dua kolom pada 640–767 px; mulai 768 px, tabel SKU bertingkat mempertahankan tujuh header yang sejajar dengan nilainya. Selektor anak langsung `.products-table > thead` dan `.products-table > tbody` menjaga struktur tabel SKU dari aturan tabel luar. Di bawah 1024 px, form mutasi menjadi satu kolom; di bawah 640 px, bidang form mengikuti satu kolom. Ini bukan perubahan sistem global.

## Penyempurnaan kontrol — 4 November 2026

Penyempurnaan ini mempertahankan dunia visual dan komposisi incumbent dalam mode Operate. Tidak ada dunia baru, putaran konsep, atau penggantian sistem global.

- Pilihan tunggal dengan lebih dari lima opsi, atau yang ditandai `data-searchable="true"`, dapat dicari dengan mengetik. Combobox/listbox mendukung panah, Enter, Escape, dan Tab; hasil kosong atau teks yang tidak dipilih mempertahankan pilihan valid sebelumnya. Fokus dipulihkan setelah pilihan merender ulang tampilan. Modul yang sama dimuat oleh produk, antrean pesanan, dashboard, dan laporan keuangan; pilihan singkat tetap native kecuali ditandai untuk pencarian.
- Daftar checkbox kategori memiliki pencarian tersendiri. Kategori utama selalu dapat dicari, termasuk saat pilihannya sedikit.
- Satuan jual mengikuti jenis produk. Florist hanya menawarkan buket, batang, dan pcs; varian florist baru dimulai dengan buket. Satuan SKU dengan riwayat atau referensi dikunci; satuan lama tidak dikonversi diam-diam melalui edit katalog.
- Pagination mengikuti antrean pesanan: tombol chevron persegi 44 × 44 px, label `n dari total`, serta keadaan disabled. Dua pemberitahuan reservasi memiliki jarak 12 px.
- Breadcrumb menunjukkan ruang kerja, katalog, produk, dan tugas saat ini dengan tujuan tautan nyata. Navigasi mempertahankan peran pratinjau dan memeriksa perubahan belum tersimpan.
- Navigasi bagian editor tetap terlihat saat menggulir, menandai bagian aktif termasuk bagian terakhir, dan memberi offset agar judul serta kontrol yang menerima fokus tetap terlihat. Pada layar sempit, tautan bagian dapat digulir horizontal di dalam bidangnya.
- Hanya satu editor varian atau pembuat kombinasi terbuka pada satu waktu. Menambah varian membuka editor baru; ringkasannya langsung mengikuti nama dan SKU yang sedang diisi.
- Jumlah mutasi dibatasi saat mengetik atau memakai spinner. Penerimaan memakai bilangan bulat positif; kerusakan dan transfer memakai besaran positif maksimal stok bebas serta batas batch terpilih. Penyesuaian tetap bertanda positif/negatif dengan batas bawah sebesar minus stok bebas. Saat stok bebas 0, pengurangan/transfer dan tombol simpan dinonaktifkan; penyesuaian positif tetap dapat digunakan. Pratinjau hanya muncul untuk jumlah valid dalam batas. Validasi saat pengiriman form tetap memeriksa aturan secara terpisah.

Status, alur persetujuan, dan ambang kewenangan tetap sama: penyesuaian Admin lebih dari 20 satuan memerlukan SuperAdmin, sedangkan perubahan harga lebih dari 50% memerlukan konfirmasi dan peringatan lokal.

## Data, foto, dan batas integrasi

- Fixture memakai 4 November 2026 pukul 10.20 WIB, dengan 8 produk, 14 SKU, dan dua lokasi: Gudang Pusat serta Etalase Toko. Sebelas SKU aktif berada di bawah produk aktif. Jadwal diskon dan kedaluwarsa diperiksa terhadap tanggal contoh, bukan waktu server produksi.
- Semua perubahan katalog, stok, kategori, pengajuan, dan foto berada di memori tab dan kembali ke fixture saat refresh. Pemilih peran dan parameter `role=superadmin` hanya untuk pratinjau; tidak memberi otorisasi.
- Empat JPEG lokal di `public/assets/images/products/` adalah ilustrasi yang diunduh dari Unsplash: plant, succulent, garden, dan bouquet. Asal tercatat di metadata raster dan dialog Sumber foto pada halaman; empat raster memiliki asal dan tidak ada yang kehilangan metadata. Tidak ada nama pembuat atau lisensi yang diklaim tanpa verifikasi. Foto ini perlu diganti dengan foto produk toko yang sesuai sebelum katalog nyata digunakan.
- Tidak ada database, API, checkout, autentikasi/MFA nyata, penyimpanan berkas server, notifikasi nyata, audit tahan lama, atau integrasi transaksi lintas modul. Pesanan dan reservasi adalah fixture lokal; perubahan pada halaman produk tidak menulis modul pesanan lain. `docs/coverage/products-coverage.md` merinci batas per alur.

## Bukti dan acuan

- Acuan bisnis: `docs/specifications/spesifikasi-proyek-v2.6.md` bagian 12.2 serta 27.2–27.6. Sistem visual mengikuti `DESIGN.md` dan pengecualian incumbent pada `docs/design/decisions/admin-dashboard-role-changes.md`. `PRODUCT.md` dan `DESIGN.md` dipertahankan; `.impeccable/design.json` yang sebelumnya tidak ada tidak dibuat.
- `tests/e2e/browser/verify-product-controls.cjs` dan `.impeccable/review/product-controls/verification.json` mencatat **7 kelompok pemeriksaan lulus, 0 kesalahan browser**. Cakupannya meliputi pencarian/keyboard dan pemulihan pilihan, batas jumlah langsung serta validasi pengiriman terpisah, satuan florist, satu editor varian, pencarian kategori, navigasi/breadcrumb terlindungi, pagination, jarak reservasi, dan kontrol pada 320/390/640/768/1024/1440/1920 px.
- `tests/e2e/browser/verify-products.cjs` dijalankan ulang pada implementasi terkini. `.impeccable/review/products/verification.json` mencatat **19 pemeriksaan lulus, 0 kesalahan browser**. Dua puluh delapan pemeriksaan batas untuk katalog, perluasan SKU, editor, dan mutasi pada lebar 320–1920 px tidak menemukan clipping atau luapan.
- Pemeriksaan tambahan terpisah pada `empty-verification.json` mencatat **1 pemeriksaan lulus, 0 kesalahan browser**: `state=empty` mengosongkan fixture produk, buku besar, reservasi, dan approval sehingga seluruh hitungan relevan 0; tindakan Tambah produk membuka form. Bukti visualnya `catalog-empty.png`.
- `tablet-header-verification.json` dibuat ulang sebagai bukti terpisah pada 640, 768, 1024, dan 1280 px. Sel data diperiksa dari baris nyata tabel; pada lebar tabel native, selisih tepi kiri ketujuh header terhadap selnya kurang dari 1 px. Pada 640 px, nilai dan aksi memiliki label yang terbaca di dalam lembar.
- Pemeriksaan mencakup filter/ringkasan aktif, SKU/pagination URL, gagal simpan dan retry tanpa mutasi ganda, saldo/reservasi/transfer, persetujuan dan penolakan, harga/diskon terjadwal, snapshot, penghapusan berbasis referensi, foto lokal, kombinasi varian, batch, paket, kategori, recovery, serta fokus menu mobile.
- Pemeriksaan regresi modul yang memakai kontrol bersama mencatat **11 pemeriksaan antrean lulus** pada `.impeccable/review/orders/verification.json` serta **24 pemeriksaan workflow lulus** pada `.impeccable/review/order-workflows/verification.json`, keduanya tanpa kesalahan browser.
- Taste terkini (`.taste-skill/product-controls/inspect/report.json`) mencatat **0 FAIL / 0 WARN**; kritik lokal memberi **8,2** dengan resep framed sheet dan seed incumbent 1683893219 tetap dipertahankan. Detector Impeccable dijalankan sekali; `product-controls/detector.json` berisi **6 advisori palet incumbent, 0 temuan primer**. Advisori tidak diubah menjadi token baru atau diperbaiki lintas halaman.
- Hasil Hallmark sebelum penyempurnaan mencatat 0 FAIL. Pemeriksaan statis terkini tetap mencatat **1 FAIL / 0 WARN / 1 WAIVED / 3 DISMISSED / 5 ANSWERED**. Gate 56 menandai sidebar dan navigasi editor yang sama-sama sticky pada `top: 0`; reviewer independen menilainya false positive spasial karena keduanya berada pada kolom desktop yang terpisah dan sidebar menjadi drawer di luar kanvas pada layar sempit. Temuan statis tetap tercatat; pemeriksa maupun waiver tidak diubah. Waiver 39b tetap untuk ringkasan filter 80 px; dismissal 49 tetap untuk hitungan/lingkup/label ringkasan; F7 tetap dijawab oleh resep kontrol dan wadah incumbent.
- Paket tangkapan layar berada di `.impeccable/review/products/`, termasuk katalog desktop/mobile, detail, editor, SKU 320–1440 px, mutasi/transfer, persetujuan, konfirmasi harga, error, dan recovery beserta versi `-fold`. Tangkapan layar adalah bukti pengembangan, bukan aset halaman.
- Putusan tinjauan produk sebelumnya pada `.impeccable/review/products/finish-review.md` menyelesaikan regresi header SKU tablet. Untuk penyempurnaan ini, `.impeccable/review/product-controls/finish-review.md` adalah **tinjauan penuh segar dan independen: SHIP, tanpa perbaikan material**. Reviewer membuka seluruh 10 tangkapan layar asli pengguna, 26 tangkapan kontrol terkini, 6 gambar Taste, dan 5 tangkapan utama produk yang diperbarui; sumber kontrol, editor, breadcrumb, jumlah mutasi, serta tata letak yang relevan turut diperiksa.
- Metode verifikasi adalah Chrome/Puppeteer dengan input mouse/keyboard sintetis serta viewport emulasi. Tidak ada pengujian perangkat fisik atau pembaca layar. QUALITY BAR terpisah dan putaran konsep baru tidak disertakan karena lingkupnya penyempurnaan incumbent; reviewer menyatakan batas itu secara eksplisit. SHIP berlaku untuk prototipe lokal yang ditinjau, bukan sertifikasi produksi atau klaim kesiapan backend, autentikasi, notifikasi, maupun unggahan server.

Advisori palet dan kepadatan admin yang diwarisi tidak dibakukan sebagai aturan baru dan tidak diperbaiki lintas halaman: permintaan ini memperluas modul produk di dalam sistem yang sudah disetujui.
