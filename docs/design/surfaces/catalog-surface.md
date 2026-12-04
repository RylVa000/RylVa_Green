# Katalog

Koreksi review pemilik 1 Desember: menu atas lengkap, ikon Wishlist/Keranjang
dan desain kartu dipertahankan. Badge stok berada di sudut bawah foto; diskon
di kiri atas. Wishlist guest membaca hanya ID produk publik yang disimpan di
tab, memakai storage terpisah dari prototipe. Keranjang menjelaskan status
integrasinya melalui umpan balik tindakan, tanpa banner global tambahan.

1 Desember 2026: mode aktif mempertahankan komposisi ini dengan data DB,
filter bertipe, pagination server, infinite scroll dan tombol muat. Nama
produk menjadi tautan detail yang tetap terlihat di mobile. Loading/error
tidak diisi fixture; filter URL tetap tersedia untuk retry. Kategori berasal
dari definisi aktif. [Cakupan](../../coverage/public-catalog-m2-2026-12-01.md).
Perilaku contoh di bawah menjadi riwayat preview.

Mode: Operate. Pengunjung menemukan produk dan melanjutkan ke detail atau
keranjang. Publik, tanpa login; transaksi produksi mengikuti spesifikasi v2.6.

Visual authority: Figma 267:297 untuk fondasi komposisi; DESIGN.md dan kartu
homepage aktif untuk token, tipografi serta komponen. Revisi pengguna pada
16 November 2026 memperbarui interaksi: sidebar desktop sticky, infinite scroll,
dan tombol ikon HP dengan bottom sheet berdasarkan referensi Tokopedia/Blibli.
Identitas RylVa tetap dipakai; tidak menyalin merek atau fitur toko referensi.

Desktop utama memakai dua kartu horizontal per baris; tablet 701–1199px satu
kolom. Di bawah 701px filter/urutan dibuka melalui ikon. Sheet filter memakai
navigasi bagian di kiri dan form tunggal yang bisa digulir di kanan. Semua
pilihan langsung memperbarui hasil, dan Lihat N Produk hanya menutup sheet.

Infinite scroll berhenti pada akhir koleksi nyata dari adapter contoh: enam
produk awal dan dua sisa. Ada fallback tombol dan pemulihan loaded/scroll/fokus.
Tidak mengarang tambahan produk, tanggal, penjualan atau endpoint layanan.

Bahan: delapan fixture produk, aset homepage dan satu PNG Sirih Gading Figma.
Harga/stok/atribut bukan data produksi. Rincian: ../../coverage/catalog-ui.md.
