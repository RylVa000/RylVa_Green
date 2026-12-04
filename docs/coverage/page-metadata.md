# Metadata halaman dan pratinjau berbagi

22 November 2026. Metadata disiapkan untuk 54 dokumen pada domain
`https://rylvagreen.biz.id`, menggunakan routing `index.php?route=...` yang
didukung hosting. Pembaruan disertakan kembali dalam paket `20261123_052706_59595c23` dan
belum dipasang ke hosting. Rilis online yang terakhir dikonfirmasi masih
`20261122_105340_9cd8b287`.

## Cakupan

- Satu judul, deskripsi, canonical, robots, Open Graph dan Twitter Card pada
  setiap halaman. URL canonical, `og:url` serta gambar berbagi absolut HTTPS.
- Metadata kategori, produk dan detail panduan mengikuti ID dan konten pada
  registry proyek yang sudah tersedia. Gateway menyediakannya pada HTML awal;
  crawler tidak perlu menjalankan JavaScript untuk membaca judul tautan.
- Canonical mempertahankan `category`, `product` atau `guide` yang valid.
  Pencarian, filter, tracking, jumlah produk, email, token dan tujuan kembali
  tidak dimasukkan ke metadata berbagi. ID tidak dikenal tidak direfleksikan
  sebagai judul dan memperoleh `noindex`.
- Halaman akun, staf, superadmin dan error tetap `noindex`. Metadata publik
  disiapkan untuk indeks; gateway staging tetap memaksakan header `noindex` dan
  akses peninjau. Tidak ada pembukaan akses atau perubahan izin.
- Gambar PNG 1200 × 630 memakai logo dan Monstera proyek. Aset sumber tidak
  diubah; komposisi dibuat sebagai HTML/CSS lalu dirender browser. Asal dan
  checksum dicatat pada `public/assets/images/social/rylva-green-share.png.json`.
- Tidak menambahkan rating, harga, stok, alamat usaha, akun sosial, schema
  Product/Offer atau layanan pencarian yang belum terverifikasi. Data katalog
  tetap mengikuti status pratinjau proyek.

## Sumber dan pemeliharaan

`tools/maintenance/prepare-page-metadata.cjs` membaca judul/deskripsi halaman
serta registry kategori, produk dan perawatan. Hasilnya disimpan pada
`config/page-metadata.json`, lalu `prepare-page-metadata.php` menerapkan head
melalui `src/Http/PageMetadata.php`. Isi body, versi kebijakan dan logika bisnis
dipertahankan. Builder staging menjalankan generator ini sebelum mengarsipkan
proyek; data metadata dikemas dalam konfigurasi privat.

`tools/maintenance/build-share-image.cjs` membangun ulang gambar berbagi ketika
identitas atau aset sumber berubah. Gambar hasilnya menjadi aset runtime biasa;
hosting tidak membutuhkan Node, browser atau layanan pembuat gambar.

Rujukan: [judul Google Search](https://developers.google.com/search/docs/appearance/title-link),
[canonical Google Search](https://developers.google.com/search/docs/crawling-indexing/consolidate-duplicate-urls),
[robots dan X-Robots-Tag](https://developers.google.com/search/docs/crawling-indexing/robots-meta-tag),
serta [Open Graph](https://ogp.me/).

## Pemeriksaan dan batasan

`tests/integration/page-metadata.php` lulus 911 pemeriksaan pada 54 halaman:
keunikan tag, metadata varian, URL absolut, penghapusan parameter privat,
escaping ID tidak valid, idempotensi, body yang tetap sama, error `noindex` dan
ukuran/MIME gambar. Delapan pemeriksaan rilis kebijakan tetap lulus. Laporan di
`storage/reports/foundation/page-metadata.json`.

Pengujian paket manual juga memeriksa metadata kategori pada HTML mentah sebelum
JavaScript, canonical tanpa route ganda, header staging `noindex`, dan gambar
berbagi yang terpasang. Laporan pemasangan terikat pada checksum ZIP di
`storage/reports/staging/manual/tests.json`.

Pemeriksaan HTTPS anonim pada 22 November masih mengembalikan 401. Pratinjau
WhatsApp/Facebook/X nyata belum dapat dibaca selama halaman meminta akses
peninjau. Setelah pemilik membuka situs untuk umum, periksa crawler, kebijakan
indeks saat peluncuran, dan cache pratinjau masing-masing platform. Metadata
yang benar tidak menjamin waktu perayapan, indeks, peringkat atau pembaruan cache.
