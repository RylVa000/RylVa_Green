# ADR-006 — Hash audit berversi dan gateway dengan definer terbatas

Tanggal: 27 November 2026, Asia/Jakarta. Status: diterapkan dan diuji lokal;
penerapan hosting menunggu batch yang diotorisasi. Ini keputusan implementasi
SEC-14/13.3/15.7, bukan perubahan alur bisnis atau baseline retensi.

## Masalah

Formula trigger awal tidak memasukkan alasan tindakan dan request ID. Mengubah
formula untuk seluruh riwayat akan mengganti hash historis serta membatalkan
jangkar yang sudah disimpan. Penulis aplikasi juga masih membutuhkan INSERT dan
SELECT langsung pada `log_audit`.

Akun audit dengan koneksi PDO kedua tidak dipakai untuk transaksi bisnis:
commit pada dua koneksi tidak atomik dan dapat meninggalkan bisnis tanpa audit,
atau audit keberhasilan untuk perubahan yang dibatalkan.

## Keputusan

Migrasi 0005 menambahkan `versi_hash`, default 1 untuk seluruh baris lama.
Trigger memaksa versi 2 untuk INSERT berikutnya. Tidak ada UPDATE riwayat atau
penggantian hash lama. Verifier membaca rantai campuran dengan formula masing-masing
dan menolak perpindahan dari versi 2 kembali ke versi 1.

Payload versi 2 dimulai `RV-AUDIT-V2|`. Setiap string dikodekan sebagai `S`
diikuti hex UTF-8 huruf besar; SQL NULL menjadi `N`. Field dipisahkan `|`.
Format ini membedakan string kosong, string `NULL`, SQL NULL, dan pemisah dalam
nilai. Field berurutan: hash sebelumnya, waktu UTC, jenis pelaku, ID pelaku,
peran, tindakan, jenis objek, ID objek, JSON sebelum, JSON sesudah, alasan,
hasil, IP, request ID. SHA-256 tetap dihitung trigger; PHP menghitung ulang
secara independen dari nilai yang dibaca dari database.

Penulisan melewati `CALL audit_append(...)` pada PDO transaksi bisnis yang sama.
Prosedur tidak melakukan COMMIT/ROLLBACK. `AuditLogService` tetap mengambil
GET_LOCK sebelum transaksi sampai setelah commit/rollback. Trigger mewajibkan
kunci tersebut dimiliki koneksi INSERT, termasuk ketika prosedur dipanggil langsung.

Pembacaan memakai `vw_log_audit`, view TEMPTABLE yang tidak dapat diperbarui.
Otorisasi SuperAdmin/Admin tetap dilakukan layanan dan setiap pembacaan aplikasi
tetap dicatat. Akun verifier operasional hanya memiliki SELECT pada view.

## Pembagian akun

| Akun | Hak |
| --- | --- |
| Runtime aplikasi | DML per tabel operasional, SELECT view operasional/audit, EXECUTE prosedur append; tanpa akses tabel audit fisik atau DDL/GRANT |
| Definer writer, login terkunci | INSERT pada tabel audit serta EXECUTE prosedurnya sendiri; tanpa SELECT/UPDATE/DELETE pada data audit |
| Definer owner, login terkunci | SELECT dan TRIGGER pada tabel audit, UPDATE hanya tiga kolom hash/versi untuk SET NEW di trigger |
| Verifier terpisah | SELECT pada view audit saja |
| Migrasi/administrasi | Dipakai operator untuk DDL dan pemasangan definer saat maintenance; bukan kredensial runtime |

Definer owner terpisah diperlukan karena trigger membaca ekor dan mengisi NEW.
Ini mengikuti pemeriksaan privilege trigger pada
[MySQL](https://dev.mysql.com/doc/refman/8.4/en/create-trigger.html).
Prosedur memakai konteks definer yang didokumentasikan pada
[MySQL](https://dev.mysql.com/doc/refman/8.4/en/create-procedure.html) dan
[MariaDB](https://mariadb.com/docs/server/server-usage/stored-routines/stored-procedures/create-procedure).

Generator membuat SQL secara offline tanpa rahasia atau koneksi database.
Runtime/verifier harus merupakan akun baru tanpa role atau grant luas.
Pemeriksa read-only menolak grant global/skema, role, GRANT OPTION, akses audit
fisik, dan hak rutin lain. Grant tabel tidak mengurangi grant luas yang sudah
ada; karena itu pemeriksaan ini merupakan gerbang wajib setelah pemasangan.

## Jangkar dan batas kepercayaan

Cron memerlukan inisialisasi eksplisit untuk jangkar pertama. Jangkar hilang,
rusak, proses bersamaan, serta ketidakcocokan rantai menghasilkan kegagalan;
tidak ada rebaseline otomatis. Pemeriksaan yang gagal tidak mengganti jangkar.
Akun verifier read-only tetap mengembalikan exit 2 ketika rantai rusak, meskipun
INSERT log keamanan ditolak. Operator harus memantau exit/stderr secara terpisah.

Hash versi 1 tetap memiliki batas formula historisnya: alasan/request ID lama
tidak menjadi terlindungi secara retroaktif. Simpan backup/snapshot lengkap
beserta checksum di luar kendali akun web sebelum cutover. Akses DBA serta
kemampuan mengganti database dan jangkar sekaligus tetap berada di luar jaminan
rantai hash lokal. Retensi P-34/P-35 dan pemulihan melalui persetujuan kedua tetap berlaku.
Jangkar membuktikan titik pemeriksaan terakhir; pemotongan entri baru yang belum
pernah dijangkarkan tidak dapat dibuktikan hanya dari jangkar sebelumnya.

## Validasi dan pemasangan

Tes `verify-audit-hardening.cjs` memeriksa migrasi riwayat nyata pada fixture,
hash campuran/Unicode/NULL, rollback atomik dengan akun terbatas, penolakan SQL,
verifier lintas batch dan manipulasi isi, pemeriksaan privilege serta cron.
Lihat [runbook](../runbook/audit-hardening-and-cutover.md) untuk urutan pemasangan,
prasyarat hosting dan pemulihan.
