# Skema awal database hosting

Diperiksa 22 November 2026. Sebelum impor, pengguna menjalankan pemeriksaan metadata melalui phpMyAdmin setelah `USE berryl_rylva_green`: MariaDB 11.8.6, nol tabel/view/trigger dan nol dari tujuh tabel inti.

Setelah impor, screenshot hasil kueri pengguna mengonfirmasi **68 tabel, 10 view, 23 trigger dan tujuh tabel inti** pada server yang sama. Laporan awal “60 tabel” telah dikoreksi oleh hasil kueri ini. Struktur awal pada empat indikator tersebut sesuai baseline; jangan impor ulang. Jumlah foreign key dan keamanan view belum ditunjukkan oleh screenshot. Koneksi PDO dari aplikasi PHP hosting juga belum dibuktikan oleh akses phpMyAdmin.

Pemeriksaan lanjutan 22 November: PDO dari aplikasi web kini berhasil melalui endpoint akun HTTPS. Awalnya muncul PDO 2002 ketika host memakai IP publik server. Pemilik menguji kedua alamat lokal dari Web Terminal dan keduanya berhasil; konfigurasi rilis aktif kemudian diperbaiki hanya pada `DB_HOST=127.0.0.1`, dengan backup/checksum. Sesi tersimpan dan pemeriksaan CSRF/akses anonim juga berhasil. Akses jarak jauh MySQL dari komputer pengembangan tidak diperlukan untuk jalur ini.

Koneksi MySQL langsung dari komputer pengembangan gagal dengan kode 2002. URL phpMyAdmin yang diberikan tersedia lewat HTTP; HTTPS tidak lolos verifikasi nama sertifikat. Alat kontrol desktop gagal dengan kesalahan setup sandbox. Tidak ada kredensial yang dimasukkan melalui HTTP oleh agen dan tidak ada pengabaian verifikasi sertifikat.

## Artefak siap diimpor

`database/schema/rylva-staging-structure.sql` dibuat oleh `tools/maintenance/build-hosting-schema.php` dari sumber baseline yang checksum-nya dikunci. Paket hanya berisi struktur: 68 tabel, 10 view, 23 trigger dan 136 foreign key. Tidak memuat akun awal, katalog, stok, transaksi, INSERT fixture, DROP, TRUNCATE, CREATE DATABASE atau USE.

Placeholder tabel view dihilangkan; view disusun berdasarkan ketergantungan dan memakai `SQL SECURITY INVOKER`. Definer `root@localhost` serta nilai auto increment bawaan fixture tidak dibawa ke hosting. SQL sumber asli tetap dipertahankan.

Pengujian impor dijalankan pada database lokal baru yang terisolasi:

| Server | Hasil |
| --- | --- |
| MariaDB 11.8.6 | 68 tabel, 10 view, 23 trigger, 136 relasi; semua tabel kosong; sepuluh view memakai INVOKER. |
| MySQL 8.4.3 | Inventaris dan pemeriksaan yang sama lulus. |

Laporan: `storage/reports/staging/schema-mariadb.json`, `schema-mysql.json` dan `schema-package.json`. Port lokal 13368/13367 dibatasi loopback; identitas data directory diperiksa sebelum pembuatan database uji.

## Langkah phpMyAdmin

1. Pilih database RylVa yang sudah dikonfirmasi kosong.
2. Gunakan tab Import untuk `database/schema/rylva-staging-structure.sql`.
3. Jika ada error, hentikan dan catat pesan serta nama objeknya. Jangan mengulang atau menghapus objek secara otomatis: DDL tidak dapat di-rollback sebagai satu transaksi.
4. Jalankan kembali `docs/runbook/hosting-database-readonly.sql`. Hasil yang diharapkan: 68 tabel, 10 view, 23 trigger dan tujuh tabel inti.
5. Pemeriksaan PDO aplikasi menyusul setelah koneksi dari lingkungan hosting tersedia; akses phpMyAdmin bukan bukti sesi aplikasi dapat terhubung.

`docs/runbook/hosting-database-inventory.sql` menyediakan pemeriksaan metadata tambahan: jumlah foreign key, view INVOKER, serta daftar nama tabel/view/trigger yang belum ditemukan. Kueri ini hanya membaca metadata, tidak memodifikasi struktur atau baris pengguna. Daftar nama dibangun dari artefak yang sama oleh pembuat skema.

Migrasi `0002_security_runtime.sql` merupakan perubahan M1 yang terpisah dan sudah diterapkan oleh pemilik. Screenshot pemeriksaan terakhir pada 22 November mengonfirmasi database aktif/aplikasi `berryl_rylva_green`, serta empat kolom berstatus `Tersedia`: `counter_mfa_terakhir` (bigint), `versi_profil` (int), `waktu_gagal_login_pertama` (datetime), dan `sesi_login.muatan_sesi` (mediumblob). Kueri eksplisit ada pada `docs/runbook/hosting-security-runtime-readonly.sql`. Hasil nol baris sebelumnya tidak lagi menjadi kondisi terbaru. Jangan mengulang migrasi atau skema awal. Bukti metadata ini tetap dibedakan dari pemeriksaan PDO aplikasi melalui hosting.

MariaDB adalah temuan hosting aktual, sedangkan fondasi sebelumnya memakai MySQL 8.4. Pengujian ini memverifikasi artefak struktur pada kedua engine; tidak menyatakan semua layanan bisnis sudah diuji kompatibel. Perbedaan JSON/SQL lanjutan perlu diuji pada layanan terkait.

## Lanjutan lokal 27 November — audit

Migrasi `0005_audit_hash_v2.sql` serta privilege audit belum dipasang pada hosting.
Jangan mengimpor ulang struktur awal. [Runbook cutover audit](audit-hardening-and-cutover.md)
memisahkan preflight, backup/jangkar, DDL, penggantian definer dan akun runtime/
verifier, pemeriksaan hak serta cron. Kode audit baru memerlukan procedure/view
baru; pemasangan kode, skema dan grant harus berada dalam maintenance batch yang sama.
