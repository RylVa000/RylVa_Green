# Tes manual katalog publik M2

1 Desember 2026, Asia/Jakarta. **Belum diuji pemilik di hosting.** UAT masih
ditunda sesuai arahan sebelumnya. Gunakan setelah paket baru dipasang pada
UAT; ZIP M1 094629 tidak memuat backend katalog ini. Jangan mengulang konversi
SuperAdmin, reset MFA, atau inisialisasi jangkar audit.

Catat ID rilis, waktu WIB, perangkat/browser, URL logis tanpa token, hasil dan
bukti. Data uji harus terpisah dari produk/pesanan nyata. Lihat
[cakupan](../coverage/public-catalog-m2-2026-12-01.md) dan
[tes Produk & Varian](manual-products-m2.md).

| ID | Langkah | Hasil yang diharapkan |
| --- | --- | --- |
| PUB-01 | Sebagai guest buka Beranda, Katalog, Kategori, Koleksi Baru dan Promo Spesial. | Produk/foto/harga berasal dari DB. Produk contoh tidak menggantikan hasil kosong/gagal. Keranjang contoh tidak berisi produk DB. |
| PUB-02 | Buat produk uji aktif lewat halaman staf, lalu buka katalog dan refresh. | Produk tersimpan dapat ditemukan memakai nama atau SKU; kategori utama/sekunder benar. |
| PUB-03 | Buka detail, pilih dua SKU yang harga/stok/satuannya berbeda. | SKU, harga, stok tersedia dan satuan berubah bersama. Tidak ada pilihan SKU nonaktif. Perawatan mengikuti isian staf. |
| PUB-04 | Gunakan pencarian, kategori, harga minimum/maksimum, diskon, stok tersedia dan atribut. Coba rentang harga terbalik. | Hasil dan jumlah benar; filter berkaitan dengan SKU yang sama. Isian salah diberi pesan. Reset bekerja. |
| PUB-05 | Muat lebih dari enam produk, buka detail lalu kembali. | Tidak ada produk duplikat; filter dan konteks daftar dipulihkan. Tombol muat tersedia selain infinite scroll. |
| PUB-06 | Pada mobile 320/390 px, buka panel filter/urutan, pilih atribut, lalu tutup/Escape. | Form dapat dipakai, tidak melebar keluar layar, fokus kembali; nama produk menjadi tautan detail yang terlihat. |
| PUB-07 | Nonaktifkan produk uji pada staf dan refresh detail/katalog publik. | Detail tidak ditemukan dan produk hilang dari daftar. Foto yang hanya tertaut produk nonpublik tidak disajikan anonim. |
| PUB-08 | Pada data UAT yang disiapkan staf, periksa diskon sebelum mulai, saat berlaku dan sesudah berakhir. | Harga publik mengikuti waktu server. Promo Spesial hanya berisi diskon berjalan; harga SKU nonaktif tidak menjadi harga kartu. |
| PUB-09 | Putus jaringan melalui perangkat sendiri, muat katalog, lalu sambungkan dan Coba Lagi. | Pesan pemulihan terlihat; filter tetap ada. Tidak muncul produk contoh dan tidak ada pembelian terkirim. |
| PUB-10 | Periksa source/metadata halaman produk pada routing query. | Judul/deskripsi memakai produk DB; canonical mempertahankan slug dan membuang varian/jumlah/filter. Produk nonpublik diberi noindex. |
| PUB-11 | Guest coba membuka endpoint/halaman Produk staf. | Katalog publik tidak membuka hak Admin; login/MFA tetap wajib. |
| PUB-12 | Pada lokal, buka Admin melalui port 4186, simpan produk aktif, muat ulang Admin dan cari SKU yang sama di publik. | Produk tetap tersimpan pada database yang sama; port 4178 dikenali sebagai prototipe. |
| PUB-13 | Periksa sembilan menu atas di desktop serta gulir menu mobile. Buka Media Tanam dan Pupuk yang masih kosong. | Semua menu tetap ada, Pupuk berbeda dari Media, kelompok kosong tidak berisi produk lain. |
| PUB-14 | Buka beranda pada desktop dan ponsel. | Delapan ilustrasi dan nama kategori tetap ada; kategori kosong tetap dapat dijelajahi. |
| PUB-15 | Simpan satu produk lewat ikon hati, buka Wishlist, refresh, lalu hapus produk terakhir. | Nama/foto/harga mengikuti DB dan daftar kosong tidak diganti produk contoh. Penyimpanan guest dijelaskan sementara di tab. |
| PUB-16 | Periksa kartu dengan diskon pada 320/390/1440 px, termasuk stok nol. | Badge diskon kiri atas dan stok kanan bawah foto, tidak bertabrakan dengan judul; harga coret/promo tetap benar. |
| PUB-17 | Buka Koleksi Baru dan Promo Spesial. Pilih urutan harga di Koleksi Baru. | Header ringkas sesuai katalog, tanpa banner hijau tambahan; pilihan urutan diterapkan. |
| PUB-18 | Simpan produk aktif tanpa varian, normal Rp10.000, diskon Rp8.000 dengan periode yang sedang berlaku. | Muncul di ketiga daftar publik dengan badge 20%, harga normal coret dan harga akhir Rp8.000. |

Stok baru masih 0 sampai ada mutasi yang sah. Jangan mengubah counter stok
langsung lewat SQL untuk memperoleh label Tersedia. Tes reservasi aktif dan
kedaluwarsa sudah tersedia pada fixture otomatis; pengujian pemesanan nyata
menunggu integrasi checkout/reservasi berikutnya. Pembelian, wishlist akun,
kuotasi ongkir dan checkout belum menjadi cakupan UAT ini.
