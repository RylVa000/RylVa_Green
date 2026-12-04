# Pembaca audit dan perbaikan setup desain M1

Pembaruan 26 November 2026, Asia/Jakarta. Perubahan ini melanjutkan
[review akun dan stok](account-lifecycle-and-stock-review-2026-11-26.md).
Implementasi dan pengujian lokal; tidak ada deployment atau perubahan database hosting.

Lanjutan 27 November: [hash berversi, privilege dan cron audit](audit-hardening-m1-2026-11-27.md)
menutup implementasi lokal penguatan berikutnya. Bagian batas produksi di bawah
merupakan keadaan 26 November; penerapan/verifikasi hosting tetap belum selesai.

## Issue Impeccable

- Tujuh surface brief menunjuk kembali halaman yang telah pindah ke
  `public/pages/staff/` dan `public/pages/superadmin/`. Halaman dan komponennya
  dipertahankan; yang dikoreksi adalah lokasi target pada catatan desain.
- Skill Impeccable dipasang untuk Codex pada lingkup proyek dan manifest
  `.codex/hooks.json` berisi PostToolUse serta Stop. `hooks status` menyatakan
  wiring `.agents` terpasang dan enabled. Persetujuan/trust hook oleh Codex
  berlaku saat host memuat manifest tersebut; status manifest bukan bukti bahwa
  sesi yang sudah berjalan telah memuat ulang hook.
- Pemilik menyetujui pemadatan `DESIGN.md` sesudah melihat pratinjau. Naskah
  asli disimpan utuh pada `.impeccable/design-full.md`; pengecualian `.gitignore`
  memastikan naskah lengkap ikut tersedia saat repository disimpan.
- Peta ringkas tetap memuat token, guardrail, ringkasan komponen dari naskah
  lengkap dan rujukan token aktual `public/assets/css/shared/tokens.css`.
  Tidak ada perubahan warna/identitas desain atau perapian UI massal.
- Engine executable di `scripts/bin/` adalah cache lokal dan diabaikan Git;
  launcher dan checksum instalasi tetap tersedia.
- Hasil `impeccable doctor --json`: **findings kosong**, registry pemeriksa tersedia.
  Bukti tersimpan di `storage/reports/setup/impeccable-doctor.json`.

## Audit yang sudah terhubung

`AuditLogReader` dan `AuditLogViewerController` menggantikan stub pembaca.
Endpoint `GET /api/staff/audit` melayani daftar dan
`GET /api/staff/audit/entry?id=...` melayani detail.

- Sesi staf wajib melewati MFA. SuperAdmin melihat seluruh catatan; Admin hanya
  catatan dengan `pelaku_akun_id` miliknya. Parameter role pada URL tidak memberi izin.
- Setiap akses daftar/detail dan penolakan lintas akun dicatat pada rantai audit.
  Bila pencatatan akses gagal, baris audit tidak dikembalikan.
- Filter tindakan/objek, hasil, tanggal WIB, dan pagination diperiksa server.
  Batas halaman 20 catatan; snapshot ID menjaga halaman tidak bergeser akibat
  catatan akses baru. Tanggal dikonversi ke batas hari UTC sebelum query.
- Hasil BERHASIL, GAGAL dan DITOLAK tetap berbeda. Respons memakai no-store,
  tanpa hash internal/rahasia. Kunci sensitif pada snapshot historis disamarkan.
- Halaman Audit Log memakai adapter server ketika backend aktif; pratinjau
  tetap tersedia pada mode preview. Tidak ada fallback ke fixture saat server gagal.
- Teks, sebelum/sesudah, alasan dan metadata ditampilkan memakai `textContent`;
  isi catatan tidak diperlakukan sebagai HTML. Tidak ada endpoint edit, hapus atau ekspor.
- Judul, navigasi audit dan identitas staf mengikuti sesi server pada mode backend.

## Audit autentikasi staf

Login berhasil setelah MFA, penggunaan kode cadangan, kegagalan sandi/MFA dan
logout staf kini masuk `log_audit` selain log keamanan. Sandi, email masukan,
kode MFA dan kode cadangan tidak disalin ke audit. Bila catatan login berhasil
tidak dapat ditulis, sesi yang baru dibuat dicabut dan autentikasi tidak dinyatakan sukses.

Ini menutup cakupan pembaca audit dan autentikasi staf yang sebelumnya terbuka.
Audit untuk modul bisnis yang belum terhubung tetap harus ditambahkan bersama
implementasi modulnya.

## Batas produksi

Hak akun database audit dan pemisahan akun/penyimpanan audit tetap perlu
diimplementasikan serta diverifikasi pada lingkungan tujuan. Formula trigger
historis masih belum mencakup alasan/request ID. UI tidak mengklaim pemeriksaan
integritas sukses tanpa hasil verifier/cron nyata.
UAT provider, cron, bootstrap dua pemilik dan batch hosting tetap mengikuti
otorisasi serta runbook yang ada. Tidak ada hasil lokal yang dianggap UAT hosting.

## Pengujian

Hasil lokal pada 26 November 2026:

| Pemeriksaan | Hasil |
| --- | --- |
| Audit reader | 21 lulus di MySQL dan 21 di MariaDB |
| Staff management HTTP, termasuk audit dan kegagalan penyimpanan audit | 51 lulus di MySQL dan 51 di MariaDB |
| Regresi autentikasi HTTP | 145 lulus di MySQL dan 145 di MariaDB |
| Browser manajemen staf dan audit backend | 42 lulus pada rute langsung dan 42 pada query routing |
| Regresi audit pratinjau | 8 pemeriksaan utama dan 4 pemeriksaan state lulus; tanpa error browser |
| PHP lint | 233 berkas lulus |
| Sintaks JavaScript terkait dan struktur workflow CI | Lulus |
| Impeccable doctor | 0 temuan; rule registry tersedia |

Laporan tersimpan di `storage/reports/foundation/audit-reader-{mysql,mariadb}.json`,
`staff-management-http-{mysql,mariadb}.json`, dan
`staff-management-browser/{direct,query}/tests.json`.
Screenshot `audit-desktop.png` dan `audit-mobile-detail.png` diperiksa secara visual.
Regresi pratinjau tersimpan di `.impeccable/review/audit-log/verification.json`
serta `state-verification.json`. Runner pratinjau kini memakai lokasi workspace,
menggantikan path Laragon yang terikat ke satu komputer.

Tes kegagalan penyimpanan membuktikan pembacaan audit mengembalikan 503 tanpa
baris, login MFA mengembalikan 503, dan sesi login tersebut dicabut (401 pada
pemeriksaan berikutnya). Trigger penolak insert hanya berada pada fixture uji.
Data, sesi, email dan akun pada pengujian bersifat sintetis dan terisolasi.
