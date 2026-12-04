# Penyelesaian rancangan alur akses, akun dan katalog

23 November 2026. Keempat kelompok rancangan yang diminta diimplementasikan
secara lokal. Komposisi, komponen dan aturan bisnis incumbent dipertahankan.

| Kelompok | Hasil |
| --- | --- |
| Staf/MFA | Pendaftaran manual autentikator, kode cadangan SuperAdmin dengan unduh/konfirmasi dan satu kali pakai contoh, validasi yang dapat dipulihkan, prosedur kehilangan akses, jalur dashboard contoh dan penjagaan submit pada hosting. |
| Akun pelanggan | Menggunakan kembali seluruh alur alamat/email/privasi. Ringkasan email sebelum/sesudah, penjelasan pemberitahuan, dampak penghapusan dan tahapan pemrosesan ditambahkan. |
| Google | Akun baru/sudah tertaut, penautan dengan bukti lokal atau email, persetujuan, kode enam digit otomatis, gagal/offline/resend/kedaluwarsa, pembatalan dan tujuan kembali yang aman. |
| Katalog/stok | Snapshot dari detail/editor Admin menuju detail storefront; data produk, harga dan stok memakai objek yang sama. Draf tidak disimpan, konteks panel dipertahankan dan pembelian pratinjau dinonaktifkan. Perubahan bersamaan ditolak tanpa menimpa versi terbaru; pemuatan ulang memerlukan konfirmasi. |

Workbench: `/__preview/access-catalog` pada server pengembangan Node. Semua
tautan state terpisah dari alur produksi. Detail keputusan, batas integrasi,
kontrak yang diperlukan dan sumber state ada pada
[spesifikasi permukaan](../design/surfaces/access-catalog-flows.md).

Perintah utama: `node tools/testing/verify-access-catalog-flows.cjs`. Gambar dan
hasil aktual berada pada `storage/reports/access-catalog-flows/`. Jangan memakai
hasil mode `--quick` sebagai bukti seluruh viewport; laporan mencatat nama dan
jumlah gambar sehingga cakupannya dapat diperiksa.

## Hasil pemeriksaan akhir

Seluruh pemeriksaan berikut dijalankan pada pengerjaan 23 November 2026.
Pemeriksaan browser dijalankan bergantian menggunakan data sintetis.

| Pemeriksaan | Hasil aktual |
| --- | --- |
| `verify-access-catalog-flows.cjs` | Lulus 101 pemeriksaan dan 54 gambar; viewport 1440, 390 dan 320 px; tanpa exception JavaScript. |
| `verify-auth-preview.cjs --account-only` | Lulus 40 skenario, 18 pemeriksaan, 35 gambar; tanpa error browser. |
| `verify-auth-preview.cjs --products` | Lulus 19 pemeriksaan; diulang setelah proteksi perubahan bersamaan ditambahkan. |
| `verify-auth-preview.cjs --product-detail` | Lulus 13 pemeriksaan pada detail storefront biasa. |
| `verify-auth-browser.cjs --query` | Lulus 73 pemeriksaan regresi autentikasi backend melalui routing query. |
| `verify-ci-workflow.cjs` | Lulus delapan pemeriksaan konfigurasi workflow; belum ada push atau eksekusi CI remote. |
| Hallmark floor dan render | Enam berkas diperiksa, render dijalankan; nol temuan gagal/peringatan. Hasil pada `design-floor.json`, gambar checker pada `design-floor-render-final/`. |
| Sintaks JavaScript dan `git diff --check` | Lulus pada modul yang disentuh; tidak ada galat whitespace. |

Review visual mencakup enrollment dan kode cadangan staf, bukti akun Google,
ringkasan email pelanggan, pratinjau produk serta konflik editor. Bilah beli
mobile disembunyikan khusus pada pratinjau publikasi yang tidak dapat dibeli.
Ringkasan konflik mendapat offset gulir agar judul tidak tertutup navigasi.
Gambar konflik memakai viewport aktual agar posisi elemen fixed sesuai keadaan
layar; gambar halaman lainnya tersedia penuh untuk pemeriksaan isi panjang.

Workbench lokal terverifikasi HTTP 200 pada
`http://127.0.0.1:4178/__preview/access-catalog`. Server ini hanya untuk review
lokal. Tombol reset membersihkan data contoh alur yang disebutkan tanpa
menghapus cookie sesi server atau konfigurasi layanan.

Tidak ada email nyata, akun/MFA nyata, penautan Google, perubahan database,
publikasi produk, commit, push atau deployment yang dilakukan. Backend fitur
lanjutan tetap memerlukan implementasi/integrasi; prototipe tidak mengaktifkan
capability produksi yang belum tersedia. Paket hosting dikumpulkan nanti sesuai
permintaan pemilik.
