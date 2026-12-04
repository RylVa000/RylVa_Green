# Cakupan konversi SuperAdmin awal — 27 November 2026

Pemilik menyetujui penggunaan kedua CUSTOMER AKTIF yang sudah memakai email
pemegang. [ADR-008](../adr/ADR-008-initial-superadmin-customer-conversion.md)
mencatat pengecualian awal UAT; [runbook](../runbook/initial-superadmin-conversion.md)
menyediakan langkah hosting. **Konversi hosting sudah dilaporkan berhasil;
aktivasi kedua pemegang juga sudah dikonfirmasi.**

## Hasil hosting menurut pemilik

Pemilik mengirim keluaran --check dan --apply: dua CUSTOMER AKTIF tanpa
pesanan/penghapusan tertunda, blockers kosong, lalu applied true,
convertedAccounts 2, queuedInvitations 2, auditEntriesWritten 2,
revokedSessionRows 8, accountIdsPreserved true dan requiresActivationAndMfa true.
Tidak ada akses aktif yang langsung dibuat. Audit sesudahnya valid true,
checked 2, lastId 2 dan anchor used; worker account-email processed 2.
Request audit: cli-owner-conversion-e019371513f2c3dd8ab43cc2.

[Bukti hasil](../../storage/reports/staging/manual/hosting-owner-initial-conversion-result.json)
menyimpan keluaran tanpa email, sandi, token atau kunci MFA. Jumlah baris sesi
bukan jumlah perangkat unik; processed bukan konfirmasi penerimaan inbox.
Pemilik kemudian menyatakan "keduanya sudah aktif": MFA-02 lulus menurut
pemilik, sesuai alur yang mewajibkan sandi dan pembuktian TOTP. Bukti:
[aktivasi kedua pemegang](../../storage/reports/staging/manual/hosting-owner-staff-activation-acceptance.json).
Login staf terpisah dan pembacaan audit MFA-03 serta pemulihan MFA-04 belum
dikonfirmasi. Bagian pencabutan sesi melalui browser pada MFA-05 masih belum diamati.

## Implementasi

`tools/maintenance/convert-initial-staff-owners.php` adalah CLI operator satu
file yang memakai runtime rilis aktif. Bootstrap biasa, schema dan endpoint
aplikasi tidak diubah. Tepat dua pemegang dikunci dan dikonversi secara atomik
dengan undangan terenkripsi serta audit melalui layanan yang sudah tersedia.
Tool menolak akses HTTP dengan 404 kosong sebelum memuat konfigurasi.

Penerapan dibatasi ke staging/domain/database/folder rilis aktif yang diperiksa,
atau fixture testing loopback terisolasi. Ada guard nol SuperAdmin, dua CUSTOMER
AKTIF berbeda, tidak ada pesanan/penghapusan tertunda, kesiapan email/kunci sesi,
serta validitas audit terhadap jangkar lama. Tool tidak menghubungi SMTP atau
mengganti jangkar. Mode --check memakai transaksi hanya baca.

## Verifikasi lokal

| Pemeriksaan | MySQL 8.4 | MariaDB 11.8.6 |
| --- | --- | --- |
| Konversi, rollback, aktivasi/TOTP, guard HTTP | 49 lulus | 49 lulus |
| Regresi bootstrap normal | 28 lulus | 28 lulus |

Perintah yang dijalankan secara berurutan pada fixture yang dihasilkan:

```powershell
node tools/testing/verify-initial-owner-conversion.cjs mysql
node tools/testing/verify-initial-owner-conversion.cjs mariadb
node tools/testing/verify-staff-bootstrap.cjs mariadb
node tools/testing/verify-staff-bootstrap.cjs mysql
```

Kasus utama membuktikan preview tidak mengubah akun/sesi/kode/outbox/audit/
jangkar; kedua akun dipertahankan ID/profil/alamatnya; kredensial dan sesi
lama dicabut; pesan/token tetap terenkripsi; audit diperpanjang tanpa mengganti
jangkar; serta kedua pemegang menyelesaikan alur TOTP dan login staf pada ID
asal. Percobaan apply kedua ditolak tanpa undangan duplikat.

Uji kegagalan menyuntikkan penolakan update owner kedua dan insert audit;
semua perubahan akun, undangan dan audit transaksi terkait di-rollback.
Kunci bootstrap bersaing juga diuji. Guard menolak produksi, host/port di luar
fixture, root staging tidak aktif, konfigurasi SMTP/kunci sesi tidak siap,
mode paksa, satu/duplikat/pemegang hilang, peran istimewa yang sudah ada, akun
ditangguhkan, pesanan, penghapusan tertunda dan jangkar hilang/tidak cocok.

Laporan lokal:

- [MySQL](../../storage/reports/foundation/initial-owner-conversion-mysql.json)
- [MariaDB](../../storage/reports/foundation/initial-owner-conversion-mariadb.json)
- [Bootstrap MySQL](../../storage/reports/foundation/staff-bootstrap-mysql.json)
- [Bootstrap MariaDB](../../storage/reports/foundation/staff-bootstrap-mariadb.json)

Runner ditambahkan pada matrix kompatibilitas database CI beserta artefak
JSON. Hasil CI remote belum dijalankan; tabel di atas adalah hasil lokal.

## Kompatibilitas dan artefak

Perbandingan byte terhadap ZIP rilis `20261127_131630_65b3ca3d` menemukan
**333 file sumber runtime identik**: src PHP, vendor, config PHP yang berasal
dari sumber, CLI bootstrap serta worker audit/email. Satu file
`config/staging-access.php` adalah keluaran builder untuk akses reviewer,
bukan file sumber workspace; isi kredensialnya tidak dibaca. `.env` tidak
dibaca untuk perbandingan. Tidak diperlukan pembangunan ulang ZIP.

[Bukti kompatibilitas](../../storage/reports/staging/manual/initial-owner-conversion-release-compatibility.json)
mengikat pemeriksaan pada ZIP SHA-256
`0e5fc1d60aecc1a8dbf0723c06eb0dc1e2e6bbe197b748bd8518af12beb618a2`.
Ini membuktikan kesesuaian paket yang diketahui, bukan inspeksi perubahan
manual pada file hosting. Tool sendiri memeriksa marker rilis aktif.

SHA-256 tool yang diuji kedua mesin:

```text
b932ff974310b2c136f99cf992db0cd4fb1c6bbcc7659382b590dfd2114425ef
```

## Batas hasil

Tidak ada operasi hosting, perubahan akun nyata atau email nyata yang dilakukan
agen. Pengguna sendiri melaporkan konversi/verifier/worker hosting berhasil.
Backup terkini sebelum konversi belum dikonfirmasi ulang. Restore, penerimaan
undangan secara terpisah, login MFA, pemulihan dua akun dan audit terjadwal
masih memerlukan bukti manual masing-masing. Aktivasi kedua pemegang sudah
dilaporkan lulus; penyimpanan kode cadangan privat belum dikonfirmasi eksplisit.
Jalur cron ke rilis 131630 belum dikonfirmasi. Profil shared-account-uat dan
batas isolasi audit produksi tetap berlaku. Google login pelanggan belum diuji
dengan provider nyata dan memakai CUSTOMER lain setelah konversi.
