# Rancangan interaktif akses, akun dan katalog

23 November 2026. Mode **Operate**. Permintaan pengguna mencakup seluruh empat
kelompok rancangan lanjutan. Dunia visual tetap Poppins, krem/hijau RylVa,
komponen autentikasi botani, panel staf dan storefront incumbent. Tidak ada
framework, tema, aturan peran, status produk atau kontrak database baru.

## Arah dan batas

Pengguna harus mengetahui langkah sekarang, akibat tindakan dan cara melanjutkan
setelah kegagalan. Halaman akun, alamat, produk, varian dan stok yang sudah
tersedia dipakai kembali. Penambahan menyelesaikan celah antarlangkah, bukan
menggambar ulang seluruh halaman.

Keluaran tahap ini adalah **rancangan frontend interaktif**. Backend profil,
kata sandi dan sesi pelanggan yang sudah berfungsi dipertahankan. Endpoint
pendaftaran MFA/undangan/pemulihan staf, perubahan email/alamat/penghapusan,
OIDC/penautan Google, katalog dan stok nyata belum dinyatakan selesai.
Fixture baru hanya aktif pada loopback dengan backend nonaktif. Kontrol review
berada pada `/__preview/access-catalog`, di luar document root produksi.

## Akses staf dan MFA

| Langkah | Informasi dan tindakan | Pemulihan |
| --- | --- | --- |
| Undangan | Buat/konfirmasi kata sandi minimal 12 karakter, lalu lanjut ke pendaftaran MFA. | Undangan kedaluwarsa/tidak tersedia mengarahkan ke bantuan SuperAdmin. |
| Pendaftaran | Petunjuk pendaftaran manual autentikator dan kunci contoh publik; konfirmasi kode contoh 123456. | Kode salah tetap dapat diedit, fokus/seleksi kembali ke kode; akun belum dinyatakan aktif. |
| Kode cadangan SuperAdmin | Empat kode demonstrasi, unduh berkas bertanda CONTOH dan konfirmasi sudah disimpan. | Tidak tersedia bagi Admin; kode contoh yang sudah dipakai tidak dapat dipakai ulang dalam tab yang sama. |
| Login | Email/kata sandi → kode autentikator → akhir pratinjau; dashboard contoh sesuai peran tersedia setelahnya. | Kredensial/kode salah, pembatasan, sesi berakhir dan koneksi gagal tetap memiliki jalur kembali. |
| Kehilangan perangkat | Admin menghubungi SuperAdmin; SuperAdmin memakai kode cadangan atau proses reset oleh pihak lain dan persetujuan kedua. | Tidak ada tombol reset MFA mandiri, tiket atau email yang berpura-pura terkirim. |

Kunci dan kode demonstrasi bukan rahasia akun. Tidak ada QR palsu atau kode
akun nyata. Tidak menyimpan kata sandi, kunci pendaftaran atau kode MFA dalam
URL/browser storage. Backend aktif tidak menampilkan kunci contoh atau menu
pengujian dan tidak menerima submit contoh sebagai login/aktivasi berhasil.

## Akun pelanggan lanjutan

- Perubahan email tetap memakai autentikasi ulang, tujuan baru, kode, cooldown,
  kedaluwarsa, konflik dan batas percobaan yang telah tersedia. Dialog verifikasi
  kini memperlihatkan email lama dan email baru secara terpisah. Email lama tetap
  digunakan sebelum pembuktian selesai; pemberitahuan keamanan ke email lama
  dijelaskan sebelum permintaan dikirim.
- Buku alamat memakai kembali pencarian, lokasi/rincian, alamat utama, batas
  lima alamat, pemulihan peta, pengisian manual dan guard perubahan. Perubahan
  buku alamat tidak mengubah snapshot alamat pesanan.
- Penghapusan memperlihatkan dampak terhadap pesanan/refund, anonimisasi dan
  retensi data sebelum autentikasi ulang. Setelah pengajuan, tahapan permintaan,
  penyelesaian transaksi dan pemrosesan dibedakan. Permintaan tidak disebut
  sebagai anonimisasi selesai.
- Panel keamanan pelanggan lokal memiliki jalur review penautan Google. Akun
  Google-only tidak dipaksa memberikan kata sandi lama; kemampuan sensitif yang
  belum memiliki pembuktian server tetap dinonaktifkan.

Hak tindakan tetap berasal dari capability adapter, bukan query/state fixture.
Untuk backend nyata, fitur email/alamat/penghapusan tidak dibuka melalui tombol
prototipe. Ringkasan yang sudah tersedia, label, dialog, fokus dan draft dipakai
kembali.

## Google

Rancangan menampilkan hasil Google di permukaan RylVa, tidak meniru halaman
login Google dan tidak meminta kata sandi Google. Identitas sintetis konsisten
dengan fixture akun pelanggan yang sudah digunakan proyek.

| Keadaan | Tindakan |
| --- | --- |
| Akun baru | Tinjau identitas terverifikasi, buka naskah kebijakan, berikan persetujuan, lanjutkan ke akun contoh Google-only. |
| Sudah tertaut | Lanjutkan ke akun/tujuan internal tanpa proses penautan ulang. |
| Email akun lokal | Buktikan memakai kata sandi RylVa atau kode email. Tidak ada penautan otomatis. |
| Pembuktian kode | Enam kotak visual memakai satu input native; paste/autofill, verifikasi otomatis, pemulihan kode salah, kedaluwarsa, lima kesalahan, resend 60 detik dan lima pengiriman/jam. |
| Offline | Kode/isian dipertahankan; setelah tersambung pengguna memilih Coba Periksa Lagi. Tidak menyelesaikan penautan secara diam-diam. |
| Menunggu provider | Informasi proses dan pembatalan tersedia. |
| Batal/gagal/konflik/email belum terverifikasi | Tidak mengaku membuat akun atau menautkan identitas; mulai ulang atau kembali memakai login biasa. |
| Konfirmasi berakhir | Mulai ulang; konfirmasi lama tidak diperlakukan sebagai bukti. |

Tujuan kembali dibatasi ke route pelanggan origin yang sama, tanpa kredensial
URL. Pembatalan kembali ke login dengan pesan umum. Perpindahan dari registrasi
tetap melalui guard draft yang sudah tersedia. Google pada backend tetap
nonaktif sampai OIDC nyata tersedia; query tidak dapat mengaktifkan fixture.

Kontrak produksi mengikuti spesifikasi 6.3.3 dan SEC-05: state/nonce divalidasi
server, hanya email provider terverifikasi, subjek unik, pembuktian akun lokal,
tanpa akun duplikat atau auto-link, persetujuan terversi serta sesi server.
Tidak ada client ID/token/klaim Google buatan yang diperlakukan sebagai respons
provider nyata pada rancangan ini.

## Katalog, varian dan stok

- Produk aktif/nonaktif, kelengkapan, editor kombinasi SKU, harga/masa diskon,
  foto, satuan, kategori/atribut, lokasi, buku besar, reservasi dan persetujuan
  memakai implementasi prototipe yang sudah tersedia.
- Detail Admin menyediakan Pratinjau Storefront. Editor menyediakan Pratinjau
  Draf di bagian kelengkapan. Nama, foto, deskripsi, perawatan, SKU, harga dan
  stok berasal dari objek yang sama dengan panel Admin, bukan fixture produk
  lain yang kebetulan mirip.
- Stok per SKU memakai saldo buku besar dikurangi reservasi pada lokasi yang
  dipilih. Kesiapan tampilan mengacu pada validator produk yang sama. Produk
  nonaktif, varian kosong dan stok habis tidak dianggap siap dibeli.
- Draf adalah isian editor yang belum disimpan, **bukan status DRAFT database**.
  Pratinjau tidak menyimpan atau mengaktifkan produk. Panel asli tetap terbuka
  pada tab semula, mempertahankan form, filter, tab dan posisi gulir.
- Perubahan bersamaan diperiksa terhadap salinan awal editor, termasuk saat
  penyimpanan sedang berlangsung. Simpan ditolak tanpa menimpa versi terbaru;
  nilai terbaru dan isian pengguna dibandingkan. Isian tetap tersedia sampai
  pengguna secara eksplisit mengonfirmasi pemuatan ulang. Kontrol simulasi
  hanya tersedia secara lokal, melalui Pilihan pratinjau atau `state=conflict`.
  Integrasi produksi memerlukan versi dari server dan penolakan atomik pada
  transaksi database; perbandingan memori ini bukan pengganti kontrol server.
- Snapshot sintetis dibatasi ke pengembangan lokal, maksimum lima salinan dengan
  usia 20 menit. Lokasi foto dan tujuan panel dibatasi origin/jalur yang sesuai.
  Snapshot tidak berisi peran, otorisasi, kredensial, sesi atau data pelanggan.
- Pratinjau storefront diberi satu penjelasan konteks; pembelian, wishlist dan
  kuotasi pengiriman dinonaktifkan. Snapshot hilang/kedaluwarsa mempunyai tautan
  kembali ke panel. Backend aktif tidak membaca snapshot ini sebagai data toko.

## Pemeriksaan dan penyerahan

Runner `tools/testing/verify-access-catalog-flows.cjs` menguji alur/viewport,
kesalahan, pemulihan, ketidakberubahan katalog tersimpan dan penolakan fixture
pada halaman backend aktif. Laporan serta gambar berada pada
`storage/reports/access-catalog-flows/`. Regresi akun, produk, detail publik dan
autentikasi backend menggunakan runner proyek yang sudah tersedia.

Deployment ditunda atas permintaan pemilik. Rilis manual sebelumnya tetap
tercatat apa adanya; ZIP lama tidak memuat seluruh rancangan baru ini. Paket
final perlu dibangun dan diuji lagi ketika pekerjaan batch siap diserahkan.
