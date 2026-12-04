# Cakupan prototipe Produk & Varian

**Delta 30 November 2026:** mode aplikasi aktif sekarang memakai backend
PHP/database untuk CRUD produk/varian, relasi kategori/atribut, harga/diskon,
foto server, konflik, referensi dan audit atomik. Stok tampil readonly dari
layanan buku besar. [Cakupan backend dan bukti tes](products-backend-m2-2026-11-30.md)
menjadi acuan perilaku aktif; uraian di bawah adalah riwayat **prototipe**.
Mutasi stok/persetujuan, BOM serta preview katalog publik tetap belum menjadi
alur backend lengkap. Loader memilih mode; fixture tidak dicampur dengan DB.
Logo resmi, ikon tujuan berbeda dan Reset filter sejajar telah diterapkan.

Pembaruan 23 November 2026: detail/editor dapat membuka pratinjau storefront lokal
dari snapshot produk yang sama, termasuk harga SKU dan stok bebas lokasi. Draf
tidak disimpan, tab editor tetap terbuka, produk nonaktif tetap ditandai dan aksi
pembelian pratinjau dinonaktifkan. Petunjuk perawatan yang belum diisi ditampilkan
sebagai data belum tersedia, bukan instruksi placeholder. Lihat
[review empat alur](access-catalog-flows.md). Catatan berikut tetap menjelaskan
fondasi prototipe dan batas integrasinya.

Editor juga menolak simpan saat sumber produk berubah sejak editor dibuka,
termasuk perubahan saat proses simpan. Nilai terbaru dan isian yang belum
disimpan dapat ditinjau; pemuatan ulang memerlukan konfirmasi. Gunakan
`product=ficus&mode=edit&state=conflict` pada server lokal untuk simulasi.
Produksi tetap memerlukan pemeriksaan versi dan transaksi atomik pada server.

Target: `public/pages/staff/products.html`. Acuan: `docs/specifications/spesifikasi-proyek-v2.6.md` bagian 12.2 dan 27.2–27.6. Halaman memakai HTML, CSS, dan Vanilla JavaScript tanpa framework; seluruh aksi adalah simulasi lokal.

| Area | Perilaku yang tersedia | Kebutuhan integrasi produksi |
| --- | --- | --- |
| Katalog dan pencarian | Nama/SKU, kategori, status, ketersediaan, penanganan, urutan, pagination chevron `n dari total`, serta konteks detail tersimpan di URL. Pilihan panjang dapat dicari dengan keyboard; pilihan valid dipertahankan saat pencarian kosong/tidak dipilih. Ringkasan stok memakai SKU aktif pada produk aktif dan lokasi terpilih. | Query data terotorisasi, pagination layanan, dan waktu pembaruan yang berasal dari server. |
| Produk dan varian | Tambah/edit, pencarian kategori serta kategori utama, atribut deskriptif, pembuat kombinasi SKU, status, berat/dimensi, serta alasan edit. Hanya satu editor varian/pembuat kombinasi terbuka; ringkasan nama/SKU mengikuti isian. Satuan mengikuti jenis produk; florist memakai buket/batang/pcs. Satuan SKU berreferensi dikunci. SKU unik juga diperiksa terhadap produk nonaktif. | Validasi dan keunikan transaksional, penyimpanan katalog, aturan konversi satuan, konkurensi, serta riwayat perubahan tahan lama. |
| Harga dan diskon | Harga per SKU, diskon berperiode, konfirmasi perubahan lebih dari 50% termasuk rencana diskon, dan riwayat lokal. Snapshot harga pesanan lama tetap. | Harga dari server, penjadwalan berdasarkan zona waktu resmi, audit, dan notifikasi SuperAdmin nyata. Peringatan lokal bukan approval harga. |
| Foto | Pilih berkas asli di perangkat, dekode/pratinjau, 1–8 JPG/PNG/WebP maksimal 5 MB per foto, deskripsi, urutan utama, dan hapus. | Penyimpanan objek/server, validasi berkas di server, pengolahan gambar, serta retensi/hak akses. Object URL lokal hilang saat refresh. |
| Stok per lokasi | Saldo buku besar, reservasi aktif, tersedia; penerimaan, koreksi, kerusakan, dan transfer dengan referensi/alasan. Batas langsung berlaku saat mengetik/spinner: penerimaan positif, kerusakan/transfer positif maksimal stok bebas/batch, penyesuaian bertanda dengan batas bawah minus stok bebas. Stok bebas 0 menonaktifkan pengurangan/transfer dan simpan; pratinjau hanya untuk jumlah valid. Validasi pengiriman form memeriksa kembali secara terpisah. Pemberitahuan reservasi terpisah 12 px. | Buku besar transaksional, penguncian saldo, idempotensi layanan, dan sinkronisasi reservasi pesanan nyata. |
| Persetujuan stok | Penyesuaian Admin lebih dari 20 satuan menunggu SuperAdmin tanpa mengubah saldo. Setuju memvalidasi ulang dan mencatat sekali; tolak tidak mengubah stok. | Identitas/sesi terverifikasi, pemeriksaan peran di server, penyimpanan workflow, notifikasi, dan audit keputusan. |
| Batch dan kedaluwarsa | Lot/kedaluwarsa pada SKU bersyarat; validasi batch baru, jumlah batch, dan transfer yang mempertahankan tanggal. Pelacakan tidak bisa diaktifkan pada saldo tanpa batch yang masih ada. | Skema batch, proses migrasi saldo, aturan kedaluwarsa/picking dan pekerjaan terjadwal yang disepakati. |
| Paket | Stok mandiri atau dihitung dari komponen pembatas per lokasi; paket komponen tidak dimutasi langsung. Paket bertingkat diblokir. | BOM/komponen persisten dan reservasi/pelepasan komponen atomik saat transaksi. |
| Status dan penghapusan | Nonaktif mempertahankan pesanan/reservasi. Hapus permanen hanya SuperAdmin tanpa transaksi atau referensi buku besar, reservasi, paket, maupun approval; varian berreferensi ikut terlindungi. | Foreign key/aturan referensi dan pemeriksaan transaksi menyeluruh di server. |
| Kategori | Tambah/rename dan hapus kategori yang belum dipakai; hasilnya langsung tersedia dalam filter/editor lokal. | Taksonomi persisten, identitas stabil, validasi unik di server, serta izin pengelolaan. |
| State dan navigasi | Loading, error/retry, kosong/reset, tautan produk hilang, validasi terarah, dirty-leave, konfirmasi, saving, berhasil, serta gagal simpan dengan isian dipertahankan. Breadcrumb berkonteks memiliki tautan nyata dan guard perubahan. Navigasi bagian editor sticky dengan offset/fokus aman serta bagian aktif. Tautan dari dashboard, laporan, dan antrean membawa peran pratinjau. | Rute aplikasi dan penanganan error layanan nyata. Parameter peran serta elemen tersembunyi bukan kontrol akses. |

Fixture berisi 8 produk dan 14 SKU pada dua lokasi. Sebelas SKU aktif berada di bawah produk aktif. Waktu contoh tetap **4 November 2026, 10.20 WIB**; perubahan memori hilang saat halaman dimuat ulang. Tidak ada database/API, login/MFA nyata, checkout, penulisan modul pesanan lain, unggahan server, pengiriman notifikasi, atau audit produksi.

Empat JPEG Unsplash lokal memiliki metadata asal dan dialog Sumber foto yang terlihat. Semuanya ilustrasi; foto toko yang sesuai perlu menggantikannya sebelum dipakai dalam katalog nyata. Nama pembuat dan lisensi tidak ditambahkan tanpa bukti. Tangkapan layar tinjauan bukan aset produk.

Penyempurnaan **4 November 2026** memakai `admin-controls.js`/`admin-controls.css` bersama pada produk, antrean pesanan, dashboard, dan laporan keuangan. Select tunggal dengan lebih dari lima opsi, atau penanda pencarian eksplisit, menjadi combobox/listbox dengan panah, Enter, Escape, dan Tab; pilihan pendek tetap native kecuali ditandai. Kategori utama selalu dapat dicari. Batas kewenangan, status yang terpisah, dan ambang persetujuan tidak berubah. Poppins, kanvas krem, sidebar sage, dan framed sheet incumbent dipertahankan; `PRODUCT.md` dan `DESIGN.md` tidak diubah, dan sidecar desain yang sebelumnya tidak ada tidak dibuat.

Verifikasi kontrol pada `.impeccable/review/product-controls/verification.json` mencatat **7 kelompok pemeriksaan lulus, 0 kesalahan browser**, termasuk kontrol pada 320/390/640/768/1024/1440/1920 px. Suite produk dijalankan ulang: `.impeccable/review/products/verification.json` mencatat **19 pemeriksaan lulus, 0 kesalahan browser** dan 28 pemeriksaan batas bersih pada 320–1920 px. Bukti katalog kosong sebelumnya mencatat **1 pemeriksaan tambahan lulus, 0 kesalahan browser**. Laporan header tablet dibuat ulang pada 640/768/1024/1280 px; ketujuh header sejajar dengan sel nyata pada lebar tabel native. Regresi antrean dan workflow terkini mencatat **11** serta **24** pemeriksaan lulus, tanpa kesalahan browser.

Taste terkini mencatat **0 FAIL / 0 WARN** dan kritik **8,2**. Detector sekali mencatat **6 advisori palet incumbent, 0 temuan primer**, tanpa perbaikan drift. Hallmark terkini tetap **1 FAIL / 0 WARN / 1 WAIVED / 3 DISMISSED / 5 ANSWERED**; klaim 0 FAIL dari pemeriksaan lama adalah riwayat. Gate 56 masih menandai dua aturan sticky `top: 0`; reviewer menilainya false positive karena sidebar dan navigasi editor berada di kolom desktop terpisah, dengan sidebar di luar kanvas pada layar sempit. Pemeriksa dan waiver tidak diubah.

Tinjauan penuh segar independen pada `.impeccable/review/product-controls/finish-review.md` memberi **SHIP, tanpa perbaikan material**. Reviewer membuka 10 tangkapan asli pengguna, 26 tangkapan kontrol, 6 gambar Taste, dan 5 tangkapan produk terkini. QUALITY BAR terpisah serta putaran konsep baru tidak berlaku pada penyempurnaan incumbent ini. Pemeriksaan menggunakan Chrome/Puppeteer, mouse/keyboard sintetis, dan viewport emulasi; tidak mencakup perangkat fisik atau pembaca layar. Putusan berlaku untuk prototipe lokal, bukan sertifikasi produksi. Kontrak dan bukti terperinci terdapat di `docs/design/surfaces/products-surface.md`.
