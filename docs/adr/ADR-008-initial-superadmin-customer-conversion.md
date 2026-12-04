# ADR-008 — Konversi dua pelanggan menjadi SuperAdmin awal

Tanggal: 27 November 2026, Asia/Jakarta. Status: disetujui pemilik;
implementasi dan tes lokal tersedia. Pemilik kemudian melaporkan konversi
hosting berhasil: dua akun, dua entri audit valid, delapan baris sesi dicabut,
worker processed 2. Pemilik kemudian mengonfirmasi kedua akun sudah aktif;
login staf/MFA terpisah serta uji pemulihan masih menjadi tahap selanjutnya.

Pemeriksaan hosting menemukan nol SuperAdmin dan dua email pemegang yang
sudah menjadi CUSTOMER AKTIF. Pemilik memilih: **“Gunakan kedua akun sekarang;
siapkan konversi ke SuperAdmin”**. Keputusan ini menggantikan usulan sebelumnya
untuk memilih dua alamat staf baru. Identitas pemegang tetap berada pada
`config/staff-bootstrap.local.json` privat; tidak disalin ke dokumen hasil.

## Keputusan

Sediakan CLI operator khusus UAT, terpisah dari bootstrap biasa. Tool hanya
mengonversi tepat dua CUSTOMER AKTIF yang tercantum dalam konfigurasi pemegang,
ketika belum ada SuperAdmin dengan status apa pun. Penggunaan hosting dibatasi
ke rilis aktif, domain dan database UAT yang telah diperiksa. Tidak ada mode
paksa, endpoint web, pilihan peran bebas atau promosi pelanggan umum.

Satu transaksi mengunci kedua akun, mengganti peran menjadi SUPERADMIN dengan
status BELUM_TERVERIFIKASI, menghapus kredensial/MFA lama, membatalkan tantangan
pemulihan/verifikasi lama dan mencabut seluruh sesi beserta muatannya. Dua
undangan aktivasi terenkripsi diantrekan menggunakan layanan staf yang sudah
ada. Dua catatan STAFF_INITIAL_OWNER_CONVERTED ditulis melalui AuditLogService
dengan requestId yang sama. Kegagalan salah satu langkah membatalkan semuanya.
Kunci bootstrap awal dan kunci rantai audit tetap dipakai.

ID, nama, email, telepon, tanggal pembuatan dan relasi alamat dipertahankan.
Tool menolak akun dengan pesanan atau permintaan penghapusan tertunda agar
pengecualian awal ini tidak memindahkan pelanggan yang masih memiliki urusan
transaksi. Penolakan ini tidak boleh diatasi dengan menghapus data pesanan.
Rantai audit harus valid terhadap jangkar yang sudah ada; tool tidak membuat,
mengganti atau menginisialisasi ulang jangkar.

## Dampak pada spesifikasi dan operasi

BR-19 tetap berlaku: satu akun memiliki satu peran. Setelah konversi, kedua
akun digunakan sebagai staf; login pelanggan dan pengujian Google pelanggan
memerlukan akun CUSTOMER lain. Akses staf baru aktif sesudah setiap pemegang
membuat sandi, mendaftarkan TOTP dan membuktikan kodenya. Sepuluh kode cadangan
ditampilkan oleh alur aktivasi yang sudah ada dan disimpan privat oleh pemegang.

Bootstrap biasa tetap menolak alamat yang sudah terdaftar. Tidak ada perubahan
skema, kunci aplikasi, konfigurasi pemegang, grant DB atau persyaratan audit
produksi. Pengecualian UAT ini tidak menutup batas isolasi pada ADR-006/007.

Implementasi: `tools/maintenance/convert-initial-staff-owners.php`.
[Panduan penerapan](../runbook/initial-superadmin-conversion.md) menjelaskan
backup, pemeriksaan, penerapan satu kali dan aktivasi. Pengujian kedua mesin
database dicatat pada [cakupan](../coverage/initial-superadmin-conversion-2026-11-27.md).
