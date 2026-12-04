# Penguatan audit dan cutover versi hash

Disiapkan 27 November 2026, Asia/Jakarta. Berlaku untuk migrasi
`0005_audit_hash_v2.sql` dan kode audit yang memanggil `audit_append`.
Belum diterapkan pada hosting. Jangan mengimpor ulang baseline atau memakai
akun fixture lokal di lingkungan tujuan. Keputusan teknis: [ADR-006](../adr/ADR-006-versioned-audit-and-definer-gateway.md).

## Sebelum maintenance

1. Pastikan operator hosting dapat membuat akun terpisah, mengunci login akun,
   memasang routine/view/trigger dengan definer lain dan memberikan grant per
   tabel/routine. Jika paket hosting tidak mendukungnya, jangan memakai akun
   root sebagai runtime atau menyatakan isolasi sudah selesai; selesaikan
   kemampuan host bersama administrator terlebih dahulu.
2. Catat versi kode, status migrasi 0002–0004, inventaris objek dan lokasi
   jangkar. Migrasi audit tidak mengubah saldo stok. Migrasi 0004 tetap memiliki
   preflight tersendiri; jangan mengulang DDL yang sudah diterapkan.
   `docs/runbook/audit-hardening-preflight.sql` menyediakan inventaris read-only
   khusus audit untuk akun migrasi/administrasi.
3. Siapkan backup database beserta seluruh snapshot audit dan checksum, salinan
   jangkar tepercaya di penyimpanan terpisah, serta kode/routine/trigger lama.
   Latih pemulihan pada database terisolasi; backup yang belum diuji bukan bukti restore.
4. Siapkan dua akun baru runtime dan verifier dengan password unik di penyimpanan
   rahasia host, tanpa role, grant global/skema, GRANT OPTION atau hak awal lain.
   Dua nama definer writer/owner harus belum ada. Gunakan host akun yang sesuai
   koneksi lokal; generator menolak wildcard `%`. Jangan membagikan password di chat/log.
5. Salin `config/audit-privileges.example.json` ke konfigurasi privat, sesuaikan
   database dan empat identitas. Nama contoh bukan nama database hosting aktual.

Generator hanya menyiapkan berkas untuk diperiksa, tanpa mengakses database:

```powershell
php tools/maintenance/prepare-audit-privileges.php --config=config/audit-privileges.local.json --output=storage/reports/setup/audit-privileges.sql
```

Direktori output harus sudah tersedia di dalam `storage/reports`. Berkas yang
sudah ada tidak ditimpa. SQL tidak berisi password. Periksa semua identitas,
schema, daftar tabel dan definer sebelum membawanya ke hosting. Generator tidak
mencabut grant lama; hanya akun baru yang boleh dipakai sebagai runtime/verifier.

## Cutover satu batch

1. Aktifkan maintenance, hentikan penulis web, worker dan cron, lalu pastikan
   transaksi audit aktif telah selesai. Backup final dan verifikasi rantai lama
   dengan jangkar tepercaya. Jika belum pernah ada jangkar, penetapan baseline
   pertama memerlukan review operator atas backup/riwayat; jangan menganggap
   rantai tanpa jangkar sudah membuktikan tidak pernah dipotong.
2. Pakai akun migrasi untuk menjalankan `database/migrations/0005_audit_hash_v2.sql`
   sekali pada database yang benar. Klien harus mendukung DELIMITER. DDL tidak
   dapat dibatalkan sebagai satu transaksi; hentikan pada error pertama.
3. Jalankan SQL privilege yang sudah diperiksa dengan akun administratif yang
   mampu mengatur definer. Ini membuat dua akun definer terkunci, mengganti
   definer tiga trigger audit, prosedur dan view, serta memberi hak terbatas.
   Jumlah tabel tetap 68, trigger tetap 23; view menjadi 11 dan prosedur append
   bertambah satu. Kolom versi baru bukan izin untuk mengubah baris lama.
4. Pasang kode baru pada batch yang sama. Aplikasi baru memerlukan procedure/view
   migrasi 0005; aplikasi lama memakai INSERT fisik dan tidak cocok dengan grant
   baru. Jangan membuka trafik di tengah pasangan kode/skema/izin yang berbeda.
5. Ubah `DB_USER`/`DB_PASSWORD` runtime ke akun baru. Simpan `.env` khusus CLI
   verifier dengan database yang sama, `DB_USER`/`DB_PASSWORD` akun verifier,
   APP_ENV/APP_BASE_URL yang benar serta konfigurasi minimum aplikasi. Kredensial
   migrasi dan definer tidak boleh berada pada environment web.

Jalankan pemeriksaan read-only dengan environment privat masing-masing:

```powershell
$env:RYLVA_ENV_FILE = 'config/.env'
php tools/maintenance/check-audit-privileges.php --mode=runtime
$env:RYLVA_ENV_FILE = 'config/.env.audit-verifier'
php tools/maintenance/check-audit-privileges.php --mode=verifier
```

Keduanya harus menghasilkan `safe: true`, exit 0. Exit 2 berarti grant tidak
sesuai; exit 1 berarti pemeriksaan tidak tersedia. Output tidak mencetak raw
SHOW GRANTS yang pada MariaDB dapat memuat material autentikasi. Simpan environment
privat verifier di luar document root, jangan di Git atau artefak laporan.
Kembalikan/hapus environment proses setelah pemeriksaan sesuai sesi operator.

Setelah runtime baru lolos, tinjau kredensial akun lama dengan hak DDL yang
masih berlaku di rilis/ZIP/config yang dapat dibaca web. Mengganti DB_USER pada
.env aktif saja tidak mencabut akses lewat kredensial lama. Operator membatasi
akun atau mengganti kredensial dan menyimpan akses migrasi di luar kendali web,
setelah pengganti tervalidasi dan rencana pemulihan siap. Jangan mencabut akun
yang masih dipakai sebelum tahap tersebut.

Periksa pula metadata dengan akun administratif: ketiga trigger dan view audit
harus memakai definer owner yang terkunci, sedangkan procedure memakai writer
yang terkunci dan hanya INSERT pada tabel audit. View harus `IS_UPDATABLE = NO`.
Hak runtime saja tidak membuktikan definer telah dipasang dengan benar.

Pada MariaDB, akun baru dapat mewarisi hak bawaan PUBLIC/anonymous untuk `test`
dan `test_%`; pemeriksa akan menolaknya sebagai grant luas/asing. Administrator
hosting perlu meninjau grant warisan tersebut; jangan mengabaikan hasil gate.
Lihat [penjelasan resmi MariaDB](https://mariadb.com/docs/server/clients-and-utilities/deployment-tools/mariadb-install-db).
Skrip startup lokal mencabut hanya dua grant PUBLIC bawaan itu setelah memastikan
port dan datadir merupakan server uji workspace; skrip tersebut bukan alat hosting.

## Cron dan perlindungan jangkar

Gunakan direktori privat `storage/audit` dengan pemilik user proses verifier.
Akun web tidak boleh dapat menulis direktori tersebut; akun database verifier
berbeda saja tidak membuktikan pemisahan hak filesystem. Jika host memakai satu
user OS untuk web dan cron, catat keterbatasannya dan simpan salinan jangkar di
luar host dengan kontrol operator. `AUDIT_ANCHOR_DIRECTORY` dapat menunjuk
subdirektori privat lain di dalam `storage`, misalnya untuk pengujian/restore.

Jika sudah ada jangkar tepercaya, pertahankan dan jalankan tanpa flag. Hanya
untuk baseline pertama yang sudah diperiksa:

```powershell
$env:RYLVA_ENV_FILE = 'config/.env.audit-verifier'
php bin/cron/audit-chain-verify.php --initialize-anchor
```

Setelah itu jadwalkan harian, tanpa flag inisialisasi:

```text
/path/to/php /private/project/bin/cron/audit-chain-verify.php
```

Set `RYLVA_ENV_FILE` pada job host ke environment verifier. Pantau exit code,
stderr dan kegagalan jadwal melalui monitor operator di luar proses web.

| Exit | Makna dan tindakan |
| --- | --- |
| 0 | Seluruh rantai dan jangkar cocok; jangkar ditulis atomik dengan tail terbaru |
| 1 | Koneksi/storage/izin tidak tersedia, jangkar hilang/rusak, atau proses lain memegang lock; periksa penyebab dan ketertinggalan jadwal |
| 2 | Rantai/jangkar tidak cocok; hentikan penulis dan lakukan investigasi dengan dua pihak, simpan bukti, bandingkan backup/jangkar eksternal |

Job memakai file lock agar proses bersamaan tidak memundurkan jangkar. Jangkar
rusak/hilang tidak diinisialisasi ulang oleh jadwal. Rantai kosong dapat memiliki
jangkar eksplisit `{id: 0, hash: genesis}`. Hash alasan/request ID baru hanya
berlaku bagi versi 2; checksum backup cutover tetap penting untuk field lama.

Kode verifier, environment dan parent directory juga harus dilindungi dari
penggantian oleh user web. User verifier berbeda tidak memberi isolasi penuh
jika PHP/autoloader yang dijalankannya masih dapat diubah web. Gunakan salinan
runtime yang dikuasai operator untuk pemisahan penuh, atau catat keterbatasan
host dan pertahankan salinan jangkar tepercaya di luar kendali web.

Akun verifier read-only tidak dapat menulis `log_peristiwa_keamanan`. Deteksi
tetap menghasilkan exit 2 dan pesan generik pada stderr. Pengiriman peringatan
ke SuperAdmin oleh monitor/provider dan bukti jadwal host masih memerlukan UAT;
belum ada klaim bahwa email peringatan nyata sudah dikirim.

## Validasi dan pemulihan

Sebelum membuka trafik: kedua privilege gate lulus, rantai campuran cocok dengan
jangkar lama, login/MFA dan pembacaan audit dicatat, perubahan bisnis/audit commit
bersama, dan akun runtime gagal mengubah/hapus/DDL audit. Uji hanya akun UAT yang
disetujui; jangan membuat aktivitas sintetis pada data pelanggan produksi.

Jika DDL/grant/kode gagal, tetap maintenance dan identifikasi tahap terakhir yang
berhasil. Jangan mengulang seluruh migrasi, menonaktifkan trigger, mengubah hash,
atau memberi grant luas sebagai pemulihan cepat. Bila belum ada entri versi 2,
operator dapat memulihkan satu snapshot konsisten sesuai prosedur darurat dengan
persetujuan kedua. Bila versi 2 sudah ditulis, utamakan perbaikan maju; restore
harus memakai database, kode, definer dan jangkar dari titik tepercaya yang sama
tanpa menghilangkan aktivitas sesudahnya. Tidak ada rollback SQL otomatis yang
menghapus kolom versi atau mengubah kembali hash historis.
