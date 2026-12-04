# Uji hosting tanpa bantuan administrator

Pemilik pada 27 November 2026 meminta menganggap rewrite Nginx dan pemisahan
akun/definer audit ditolak. Ini jalur persiapan demo/UAT dengan akun sendiri;
bukan pemenuhan isolasi audit produksi dalam ADR-006.

Pemilik telah melaporkan semua lima hasil probe hosting OK. Probe dasar tidak
perlu diulang. Langkah berikutnya adalah `preflight-hosting-uat.sql` yang hanya
membaca status migrasi, temuan stok dan metadata audit. Petunjuk paket UAT ada
di `README.manual-uat.md` dan keputusan terbatasnya dicatat dalam ADR-007.
Preflight revisi 2 memakai schema eksplisit pada seluruh tabel/filter metadata
agar tetap bekerja saat phpMyAdmin memakai information_schema sebagai konteks.
Untuk ZIP rilis 20261127_062701_339ab190 gunakan SQL mandiri berakhiran `-r2.sql`
sebagai pengganti preflight yang disertakan dalam ZIP lama.

Routing query sudah tersedia. Tahap berikutnya hanya membuktikan kemampuan
database sebelum menyesuaikan petunjuk dan paket pemasangan. Jangan memasang
ZIP aplikasi lama berdasarkan hasil tes kemampuan panel saja.

1. Buka phpMyAdmin dan pilih database `berryl_rylva_green`.
2. Buka `tes-db-hosting.sql` sebagai teks UTF-8, salin seluruh isinya ke tab
   **SQL**, lalu jalankan. Tab SQL dipakai agar hasil SELECT terlihat; halaman
   Import pada sebagian versi phpMyAdmin hanya menampilkan ringkasan impor.
   Skrip membuat satu tabel percobaan InnoDB, tiga trigger, satu procedure dan
   satu view dengan definer akun sendiri. Nama semua objek memakai awalan
   `rv_host_probe_c2f7151c_`. Skrip tidak membaca/menulis tabel bisnis, tidak
   memasang migrasi aplikasi, tidak mengubah grant, dan tidak mengirim email.
3. Hasil yang diharapkan: `DB_OBJECTS=OK`, `DB_ROLLBACK=OK`,
   `DB_CHAIN_COMMIT=OK`, `DB_CLEANUP=OK`, dan `DB_PROBE=OK`.
   Kirim hasil tersebut atau error pertama, tanpa password atau isi konfigurasi.
4. Bila error atau proses terputus, salin isi `bersihkan-tes-db-hosting.sql`
   ke tab **SQL** dan jalankan.
   Ini hanya menghapus objek percobaan di atas. Kirim juga hasil pembersihannya.
   Jangan mengulang probe sebelum objek percobaan lama dibersihkan.

DDL tidak dibungkus transaksi; cleanup khusus tersedia untuk kegagalan parsial.
Kunci uji berbeda dari kunci audit aplikasi. Trigger larangan UPDATE/DELETE
dibuat sebagai uji kemampuan DDL; penolakan kedua operasi itu bukan cakupan
pemeriksaan ini. Hash uji membuktikan primitif dasar dan kesinambungan dua baris,
bukan pengganti verifier atau formula audit v2 aplikasi.

Jika lulus, lanjutkan backup/inventaris migrasi, uji pasangan kode/skema pada
salinan database dan siapkan paket UAT dengan definer akun sendiri. Gate
privilege produksi tetap harus menolak akun dengan hak luas; jangan melonggarkan
gate atau mematikan audit untuk menerbitkan paket. Akun bersama dan jangkar yang
dapat ditulis web belum memberikan isolasi independen. Kemampuan PHP-FPM,
perlindungan folder privat, provider dan worker aplikasi masih perlu diuji.

Jika CREATE PROCEDURE/view/trigger ditolak, berhenti sebelum migrasi aplikasi.
Gunakan hasil error untuk menentukan pembatasan host. Jangan mengaktifkan kode
baru tanpa `audit_append` dan `vw_log_audit` yang sesuai.
