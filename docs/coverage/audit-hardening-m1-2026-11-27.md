# Penguatan audit M1 — 27 November 2026

Lanjutan [pembaca audit dan setup](audit-reader-and-design-setup-m1.md).
Perubahan lokal; belum ada penerapan migrasi, grant, cron atau paket baru pada hosting.

## Perubahan

- Migrasi `0005_audit_hash_v2.sql` mempertahankan seluruh baris/hash lama sebagai
  versi 1. INSERT berikutnya dipaksa ke versi 2 yang melindungi alasan dan request
  ID, memakai pengodean UTF-8 hex dengan NULL berbeda dari string kosong.
- Verifier mereproduksi kedua formula, memeriksa seluruh rantai meskipun ada
  jangkar, dan menolak penurunan versi di tengah riwayat. ID/hash jangkar lama
  tetap valid sesudah migrasi. Tidak ada rehash riwayat atau perubahan dump awal.
- `AuditLogService` memanggil prosedur `audit_append` pada PDO transaksi bisnis
  yang sama; receipt dan pembacaan memakai view `vw_log_audit`. Tidak ada
  koneksi penulis kedua atau commit terpisah.
- Trigger mewajibkan GET_LOCK dimiliki koneksi penulis. Prosedur tidak mengelola
  commit/rollback dan tidak dapat melewati serialisasi hanya dengan hak EXECUTE.
- Generator SQL offline menyiapkan runtime terbatas, writer INSERT-only dan
  owner trigger/view dengan login terkunci, serta akun verifier read-only.
  Akun runtime tidak diberi akses audit fisik, DDL atau GRANT.
- Pemeriksa privilege read-only menolak grant global/skema, role/GRANT OPTION,
  akses fisik audit dan routine lain; output hanya kode masalah, bukan raw grant
  atau informasi autentikasi. Contoh `DB_USER` kini akun runtime, bukan root.
- Cron memakai file lock, penulisan jangkar atomik, inisialisasi eksplisit dan
  penolakan jangkar hilang/rusak. Rantai kosong mempunyai jangkar genesis
  eksplisit. Exit 2 tetap dipertahankan pada akun read-only ketika penyimpanan
  log keamanan ditolak.
- Fixture akun memakai migrasi baru secara default; satu runner khusus memulai
  dari v1 untuk membuktikan migrasi dan kompatibilitas jangkar. Tes hardening
  ditambahkan pada matrix skema CI; CI jarak jauh belum dijalankan.
- Pemeriksaan menemukan grant PUBLIC bawaan MariaDB pada `test`/`test_%` yang
  diwarisi akun baru. Startup lokal kini mencabut dua grant itu hanya setelah
  port/datadir terverifikasi, dengan keluaran klien raw agar wildcard tidak
  ter-escape dua kali. Gate tetap menolak grant tersebut; aturannya tidak dilonggarkan.

Keputusan dan urutan pemasangan ada pada [ADR-006](../adr/ADR-006-versioned-audit-and-definer-gateway.md)
serta [runbook cutover](../runbook/audit-hardening-and-cutover.md).
Pratinjau SQL lokal disiapkan di `storage/reports/setup/audit-privileges-preview.sql`;
nama akun/database contoh harus disesuaikan untuk lingkungan tujuan.

## Pengujian

Hasil akhir pada MySQL 8.4.3 dan MariaDB 11.8.6:

| Suite | MySQL | MariaDB |
| --- | --- | --- |
| Penguatan audit, privilege dan cron | 64 lulus | 64 lulus |
| Rantai audit | 30 lulus | 30 lulus |
| Pembaca audit | 21 lulus | 21 lulus |
| Bootstrap staf | 28 lulus | 28 lulus |
| Manajemen staf | 36 lulus | 36 lulus |
| Pemulihan SuperAdmin | 19 lulus | 19 lulus |
| Penghapusan pelanggan | 20 lulus | 20 lulus |
| Autentikasi HTTP | 145 lulus | 145 lulus |
| Manajemen staf HTTP | 51 lulus | 51 lulus |
| Total pemeriksaan layanan/HTTP | 414 lulus | 414 lulus |

PHP minimum 8.2: lint **239 berkas lulus**. Sintaks runner JavaScript, struktur
workflow CI dan pemeriksaan whitespace pada perubahan audit lulus. Tautan lokal
dokumen baru diperiksa. Tidak ada perubahan UI pada pekerjaan ini.

Startup MariaDB juga dijalankan pada Windows PowerShell **5.1.26100.9818**:
server yang sudah hidup diterima hanya setelah identitas cocok, dan grant SELECT
PUBLIC sintetis pada `test` berhasil dicabut. Bukti:
`storage/reports/setup/mariadb-startup-ps51.json`. Helper native yang ada dipakai
agar peringatan stderr tidak menjadi terminating error pada PowerShell 5.1.

Runner yang dijalankan berurutan menggunakan skema acak baru, loopback dan
datadir yang diverifikasi milik workspace. Tes privilege membuat akun sintetis
sementara, kemudian menghapus objek, akun dan skema tersebut. Tidak ada email
nyata atau data hosting yang dipakai.

```powershell
node tools/testing/verify-audit-hardening.cjs mysql
node tools/testing/verify-audit-hardening.cjs mariadb
node tools/testing/verify-audit-chain.cjs mysql
node tools/testing/verify-audit-chain.cjs mariadb
node tools/testing/verify-audit-reader.cjs mysql
node tools/testing/verify-audit-reader.cjs mariadb
```

Laporan ada di `storage/reports/foundation/audit-hardening-{mysql,mariadb}.json`,
`audit-chain-{mysql,mariadb}.json`, dan `audit-reader-{mysql,mariadb}.json`.
Regresi akun/HTTP memakai runner sebelumnya untuk bootstrap, manajemen staf,
pemulihan SuperAdmin, penghapusan pelanggan dan autentikasi.

## Batas kelulusan

Kode dan bukti lokal tidak berarti akun hosting sudah memiliki grant yang benar.
Host harus mendukung definer, akun terkunci dan grant terperinci; runtime/verifier
harus baru tanpa role/grant luas. Akun web dan verifier juga memerlukan pemisahan
hak filesystem pada jangkar, dengan salinan tepercaya di luar kendali web.

Versi 1 tetap memiliki formula lama: alasan/request ID historis belum terlindungi
oleh hash lama. Backup/snapshot lengkap dengan checksum sebelum cutover wajib
dipertahankan di luar host; migrasi tidak mengarang perlindungan retroaktif.
DBA yang dapat mengganti database sekaligus jangkar tetap melampaui jaminan lokal.

DDL tidak atomik dan aplikasi baru memerlukan view/prosedur baru. Cutover kode,
skema serta grant harus satu maintenance batch dengan rencana pemulihan. Migrasi
0003/0004 dan bootstrap dua SuperAdmin tetap mengikuti status masing-masing.

Penjadwalan hosting, pengiriman peringatan nyata ke SuperAdmin, UAT provider,
latihan restore dan kelengkapan audit untuk modul bisnis berikutnya masih terbuka.
Retensi P-34/P-35 tidak berubah. Seluruh M1/M2 belum dinyatakan selesai produksi.
