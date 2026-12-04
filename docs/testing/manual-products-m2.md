# Tes manual Produk & Varian M2

Arahan desain terbaru: seluruh frontend mengikuti versi yang sudah fix pada
port 4178. Cocokkan daftar dan detail PHP dengan acuan itu: empat ringkasan,
tiga tab, tujuh kolom, foto, badge dan detail bertab. Perbedaan data boleh
mengikuti DB; perubahan desain memerlukan izin terlebih dahulu beserta alasan
fungsi, kecuali diminta langsung pemilik. Jangan mengubah acuan prototipe.

Disusun 30 November 2026, Asia/Jakarta. Status seluruh kasus di bawah:
**belum diuji pemilik di hosting**; UAT ditunda saat hosting tidak terjangkau.
Ini pelengkap [tes hosting](manual-hosting-uat.md), bukan pengganti hasil akun
yang sebelumnya diterima. [Cakupan implementasi](../coverage/products-backend-m2-2026-11-30.md).

Jalankan nanti pada lingkungan UAT dengan akun Admin/SuperAdmin terpisah dan
produk uji khusus. Pastikan rilis baru benar-benar memuat backend M2; ZIP M1
094629 belum memuatnya. Catat ID rilis, waktu WIB, peran, hasil dan bukti tanpa
cookie, sandi, token, OTP, isi env atau bukti HMAC foto. Jangan mengonversi ulang
dua pemegang, mereset MFA atau menginisialisasi ulang jangkar audit.

Prasyarat unggahan: GD/WebP pada PHP web, folder media bersama dapat ditulis
aplikasi, database dan worker email rilis aktif tersedia. Simpan backup DB dan
media sebelum UAT penghapusan. Gunakan data uji, bukan produk pesanan nyata.

| ID | Langkah | Hasil yang diharapkan |
| --- | --- | --- |
| PROD-01 | Buka Kategori & Atribut serta Produk & Varian pada desktop. Gulir menu. | Logo resmi terbaca, ikon tiap tujuan berbeda; Reset filter sejajar input/select. |
| PROD-02 | Buka Produk pada mobile 320/390 px; buka/tutup menu. | Menu mulai tertutup, header akun tidak menimpa breadcrumb, form/tabel tidak melebar keluar layar. |
| PROD-03 | Buat produk uji: SKU unik, kategori utama, deskripsi, harga, berat/dimensi dan satu foto. Simpan dengan alasan lalu refresh. | ID dan semua nilai tetap; saldo awal 0. Tidak ada produk contoh yang otomatis menjadi data nyata. |
| PROD-04 | Upload JPEG/PNG/WebP yang sah, ubah alt dan urutan, simpan/refresh. Coba berkas bukan gambar atau di atas 5 MB. | Foto sah tampil; berkas salah ditolak dan isian tetap ada. Tanpa GD ada pesan layanan belum tersedia. |
| PROD-05 | Tambah pilihan atribut lewat master; pasangkan atribut deskriptif dan dua SKU varian dengan kombinasi berbeda. | Nilai tetap setelah refresh. SKU atau kombinasi duplikat ditolak; stok tidak dapat diisi lewat editor. |
| PROD-06 | Cari SKU varian; ganti status/kategori lalu Reset filter. Setelah mengetik pencarian segera buka/edit produk. | Hasil berasal dari DB; reset bekerja. Pencarian tertunda tidak mengganti editor yang sudah dibuka. |
| PROD-07 | Buka produk sama pada dua tab; simpan tab pertama, lalu simpan perubahan berbeda di tab kedua. | Tab kedua mendapat konflik, draf tetap ada. Tinjau versi terbaru meminta konfirmasi dan tidak mengirim simpan otomatis. |
| PROD-08 | Edit lalu Batal/tinggalkan halaman. | Draf yang berubah meminta konfirmasi. Pembatalan tidak mengubah DB. |
| PROD-09 | Ubah harga produk uji melewati P-24 yang aktif; coba tanpa konfirmasi, lalu konfirmasikan. | Penolakan pertama menjaga draf. Simpan terkonfirmasi menghasilkan audit dan N-19 internal; email dikirim worker. Snapshot pesanan lama tetap. |
| PROD-10 | Buat diskon dengan periode WIB valid; coba harga diskon di atas harga normal/periode terbalik. | Nilai salah ditolak; periode sah tetap benar setelah refresh. Perubahan periode diskon besar juga membutuhkan konfirmasi P-24. |
| PROD-11 | Nonaktifkan produk uji, cari memakai filter Nonaktif. | Produk tetap ada dan dapat diaktifkan lagi. Riwayat/audit dan identitas SKU dipertahankan. |
| PROD-12 | Sebagai Admin coba hapus permanen; sebagai SuperAdmin hapus produk/varian uji tanpa referensi. | Admin ditolak. SuperAdmin memerlukan alasan, data uji kosong dapat dihapus. Produk yang pernah masuk buku besar/transaksi dilindungi; pakai Nonaktif. |
| PROD-13 | Periksa Audit Log setelah tambah/edit/hapus/penolakan. Jalankan verifier rutin sesuai runbook aktif. | Pelaku dan hasil benar, rantai valid; tanpa sandi/token atau bukti foto di log. Jangan membuat ulang jangkar. |
| PROD-14 | Keluar lalu coba buka URL staf lama; login CUSTOMER dan coba akses URL itu. | Login/MFA/peran server tetap berlaku; parameter URL tidak memberi akses Admin. |

Simulasi gangguan CSRF, kegagalan audit/notifikasi dan dua penulis serentak
sudah ada dalam fixture otomatis. Jangan merusak audit/outbox hosting untuk
menirukan kegagalan itu. Jika layanan hosting benar-benar gagal saat simpan,
periksa hasil terbaru sebelum mencoba lagi; jangan mengirim mutasi berulang.

Katalog publik/detail masih belum membaca data produk ini. Stok hanya dapat
dibaca pada irisan ini; uji penerimaan/koreksi stok menunggu endpoint berikutnya.
