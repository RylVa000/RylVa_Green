# Tes manual hosting dan akun RylVa Green

Disusun 27 November 2026, zona waktu Asia/Jakarta, dari langkah dan hasil
pengujian pemilik dalam sesi setup hosting. Dokumen ini menjadi panduan
pengulangan tes sekaligus jurnal hasil. Gunakan
[template sesi pengujian](manual-uat-session-template.md) untuk mencatat tes
berikutnya tanpa menimpa riwayat ini.

## 1. Status terakhir

**1 Desember — katalog publik lokal:** beranda/katalog/kategori/koleksi/promo/
detail kini terhubung ke DB. UAT masih belum dijalankan di hosting; panduan
[PUB-01–11](manual-public-catalog-m2.md) disiapkan untuk paket baru nanti.
Pembelian dan stok mutasi belum termasuk irisan ini.

**30 November — panduan M2 lokal:** kategori/atribut dan Produk & Varian kini
memiliki backend DB; perapian logo, ikon menu dan Reset filter ikut diterapkan.
Belum ada deployment atau penerimaan hosting. Gunakan
[tes manual Produk & Varian](manual-products-m2.md) setelah rilis baru dipasang
dan GD/WebP tersedia. ZIP M1 094629 belum memuat perubahan M2.

**30 November 2026 — gangguan ketersediaan:** domain dan panel IP menampilkan
timeout menurut pemilik. Pemeriksaan DNS masih menunjuk `103.52.110.218`,
sedangkan koneksi HTTP/HTTPS domain dan HTTP panel juga timeout pada tes
koneksi. Speedtest normal belum memastikan jalur ke server sehat. Penyebab
belum dipastikan. Pemilik kemudian menguji jaringan seluler dan melaporkan
tetap unreachable; pemeriksaan administrator menjadi langkah berikutnya.
UAT hosting menunggu akses pulih. Lihat
[catatan gangguan](../coverage/hosting-connectivity-2026-11-30.md). Hasil
fungsional yang sebelumnya diterima tetap menjadi riwayat, bukan dibatalkan
karena gangguan ini.

Pendaftaran, penerimaan OTP, verifikasi, login, perubahan email, pemberitahuan
ke email lama, dan login memakai email baru telah dilaporkan lulus oleh pemilik.
Penerimaan email pemulihan, reset sandi, login sandi baru dan pemberitahuan
perubahannya kemudian juga dilaporkan lulus. Penolakan sandi lama, penolakan
tautan reset yang sudah dipakai, dan penutupan akses privat setelah logout
selanjutnya dikonfirmasi lulus. MFA-01 sudah diperiksa pada hosting dan
menemukan kedua email pemegang telah menjadi CUSTOMER AKTIF. Pemilik kemudian
memilih konversi kedua akun yang sekarang dan telah melaporkan konversi berhasil.
Kedua pemegang kemudian dikonfirmasi sudah aktif (MFA-02 lulus menurut pemilik).
Tahap apply dan aktivasi tidak diulang. Hasil login/dashboard sesudahnya
dicatat pada paragraf berikut; login Google memakai CUSTOMER lain.

Pemilik selanjutnya menjawab "sudah semua lanjutkan" untuk pemasangan rilis
20261128_024222_76eaa571 dan pemeriksaan dashboard. MFA-03/06 tingkat dashboard,
Audit Log dan logout dashboard dicatat lulus menurut pemilik. Sesudah itu
ditemukan profil contoh dan logout simulasi pada halaman Profil & Keamanan.
Koreksi 20261128_040027_3f2d8f20 kemudian dipasang; pemilik menjawab "sudah semua
lanjutkan" untuk seluruh urutan pemasangan dan uji identitas/logout. MFA-07
dicatat lulus menurut pemilik. Tahap berikutnya GOOGLE-01–04.

Riwayat sebelum pembaruan navigasi 28 November: screenshot membuktikan satu sesi staf berhasil
melewati MFA, tetapi UI lama berhenti di Akses staf terverifikasi. Cloudflare
baru tampil sesudah submit. Koreksi lokal disiapkan untuk MFA-03/06; aktivasi
tetap lulus. Pengujian kedua login dashboard kemudian diterima pemilik seperti
dicatat di atas; temuan lintas halaman menjadi kasus MFA-07.

| Area | Hasil terakhir dan batas bukti |
| --- | --- |
| PHP CLI, ekstensi, akses folder, cron dan koneksi keluar | Lulus berdasarkan keluaran terminal/panel pemilik |
| Database dan migrasi 0002–0005 | Metadata lengkap; enam pemeriksaan stok bernilai 0 pada postflight |
| Backup | Ekspor dikonfirmasi; pemulihan backup ke database terpisah belum diuji |
| Audit manual | Terbaru setelah konversi: valid true, checked 2, lastId 2, anchor used |
| Cron email | Keluaran worker diamati setelah pemasangan cron |
| Cron audit harian | Instruksi 02.15 WIB sudah diberikan; eksekusi terjadwal belum diamati |
| Beranda/login dan koreksi tampilan | Tampil tanpa error; pembaruan UI dilaporkan selesai secara umum |
| Daftar, OTP, verifikasi dan login pelanggan | Lulus menurut laporan pemilik |
| Waktu email | Pengiriman pertama kurang dari 5 detik; kirim ulang tiba sekitar 1 menit menurut pemilik |
| Loading web setelah perbaikan resend | Durasi terbaru belum dikonfirmasi; waktu email berbeda dari waktu formulir |
| Ganti email | Lulus menurut konfirmasi pemilik atas langkah profil, notifikasi email lama, dan login email baru |
| Lupa/reset kata sandi | Penerimaan email, reset, login sandi baru dan pemberitahuan dilaporkan lulus |
| Penolakan sandi lama, reuse tautan reset dan akses setelah logout | Ketiganya dilaporkan lulus oleh pemilik |
| Dua SuperAdmin, MFA dan pemulihan | Keduanya aktif; kedua login dashboard, CAPTCHA, audit, identitas lintas halaman dan logout profil lulus menurut pemilik. Pemulihan belum diuji |
| Login Google | Flag aktif; penautan lama/profil tertaut dan pembatalan terlihat. Akun baru terbuat, logout kembali ke login dan login Google ulang lulus menurut pemilik. Akses URL privat langsung sesudah logout Google belum dilaporkan terpisah |
| Isolasi audit produksi | Belum terpenuhi; hosting memakai profil shared-account-uat |

Kata **lulus menurut pemilik** berarti hasil tindakan manual dilaporkan dalam
chat, bukan eksekusi atau inspeksi browser hosting oleh agen. Agen menyiapkan
kode/dokumen dan menjalankan tes lokal; pemilik mengoperasikan hosting sendiri.

## 2. Lingkungan dan pencatatan rilis

| Komponen | Lingkungan yang diuji |
| --- | --- |
| Domain | https://rylvagreen.biz.id |
| Akun terminal | berryl, UID/GID 1043, home /home/berryl |
| Folder induk domain | /home/berryl/public_html |
| Folder domain | /home/berryl/public_html/rylvagreen.biz.id |
| Folder privat | /home/berryl/public_html/_rylva_green_private |
| Database | `berryl_rylva_green` |
| PHP CLI | /usr/bin/php, 8.2.33 saat diperiksa |
| Database server | MariaDB 11.8.6 |
| Waktu server | WIB +0700 berdasarkan keluaran pemilik |
| Routing | index.php?route=...; tidak bergantung pada rewrite Nginx |

Nama database yang dipakai seluruh kueri adalah `berryl_rylva_green`.
Catat ID rilis yang benar pada setiap sesi:

- 20261127_062701_339ab190: pemasangan dan verifikasi jangkar dibuktikan terminal.
- 20261127_091648_d11c6766: pembaruan UI dikonfirmasi pemilik; tes worker memakai rilis ini.
- 20261127_131630_65b3ca3d: paket perbaikan resend sudah disiapkan dan diuji lokal.
  Kemudian pemilik mengirim ACTIVE_RELEASE dengan ID ini dan hasil --check
  bootstrap hosting; rilis aktif kini terkonfirmasi. Pointer cron ke rilis ini
  belum dilaporkan secara terpisah.

Jika perlu mengetahui rilis sebelum menjalankan perintah CLI, baca marker
gateway tanpa menampilkan konfigurasi privat:

```bash
grep -oE '/releases/[0-9]{8}_[0-9]{6}_[a-f0-9]{8}' \
  /home/berryl/public_html/rylvagreen.biz.id/index.php | sort -u
```

Harapan satu marker rilis. Jika tidak ada atau lebih dari satu, periksa gateway
dan status maintenance terlebih dahulu. Jangan menebak ID dari ZIP terbaru.
Pada contoh berikut, ganti `ID_RILIS_AKTIF` dengan ID yang telah diperiksa:

```bash
releaseId='ID_RILIS_AKTIF'
releaseRoot="/home/berryl/public_html/_rylva_green_private/releases/$releaseId"
```

Gunakan email dan akun uji yang dikuasai pemilik. Bukti yang dibagikan cukup
status, waktu, kode error yang tidak sensitif, dan screenshot yang disamarkan.
Sandi, OTP, token/tautan reset lengkap, APP_KEY dan isi .env tetap privat.

## 3. Pemeriksaan kemampuan hosting

### HOST-01 — Identitas, PHP dan folder

Jalankan dari Web Terminal, tanpa sudo:

```bash
id
pwd
command -v php
php -v
php -m
command -v crontab
command -v curl
ls -ld /home/berryl/public_html/rylvagreen.biz.id \
  /home/berryl/public_html/_rylva_green_private
php -r 'echo "open_basedir=", ini_get("open_basedir") ?: "(kosong)", PHP_EOL;'
ps -eo comm | grep -E '^(cron|crond)$'
```

Harapan: akun/folder sesuai, PHP dapat dijalankan, PDO/pdo_mysql, mbstring,
openssl, json, curl, sodium, fileinfo, Phar, zip dan zlib tersedia. Hasil lama:
semuanya tersedia; cron berjalan; open_basedir CLI kosong. Nilai CLI tidak
membuktikan konfigurasi PHP web/FPM sama. Status: **LULUS** pada pemeriksaan awal.

### HOST-02 — Batas akses administratif

```bash
sudo -n -l
```

Keluaran pemilik: user berryl may not run sudo on hosting-panel. Opsi yang
benar adalah huruf kecil `-l`, bukan angka `-1`. Status: **BATASAN DIKETAHUI**.
Jalur UAT tetap memakai query routing dan akun DB sendiri; tidak mengulang
permintaan root/SUPER, rewrite Nginx atau akun audit khusus pada tes rutin.

### HOST-03 — HTTPS keluar tanpa kredensial

```bash
while IFS='|' read -r serviceName targetUrl
do
  curl --head --silent --show-error \
    --connect-timeout 5 --max-time 10 \
    --output /dev/null \
    --write-out "$serviceName: HTTP %{http_code}\n" \
    "$targetUrl"
done <<'TARGETS'
Google-token|https://oauth2.googleapis.com/token
Google-certs|https://www.googleapis.com/oauth2/v3/certs
Turnstile|https://challenges.cloudflare.com/turnstile/v0/siteverify
Midtrans-Snap|https://app.sandbox.midtrans.com/snap/v1/transactions
Midtrans-Core|https://api.sandbox.midtrans.com/
HIBP|https://api.pwnedpasswords.com/range/00000
TARGETS
```

Keluaran historis berturut-turut: 404, 200, 405, 404, 404, 200. Respons 404/405
pada HEAD tanpa autentikasi membuktikan server tujuan memberi respons, bukan
kelulusan fungsi API. TLS/DNS/koneksi harus berhasil tanpa timeout. Status:
**LULUS KONEKTIVITAS**, bukan UAT Google, Turnstile atau Midtrans.

### HOST-04 — TLS SMTP tanpa mengirim pesan

```bash
printf 'QUIT\r\n' | timeout 20s openssl s_client \
  -starttls smtp \
  -connect smtp-relay.brevo.com:587 \
  -servername smtp-relay.brevo.com \
  -verify_hostname smtp-relay.brevo.com \
  -verify_return_error \
  -brief -ign_eof
```

Harapan: koneksi TLS terbentuk dan Verification OK. Hasil lama: TLS 1.3,
peer name sesuai, QUIT mendapat 221 Bye. Status: **LULUS TLS**. Tes ini tidak
melakukan SMTP AUTH atau pengiriman; penerimaan email dibuktikan pada tes akun.

### HOST-05 — Kemampuan cron nyata

Pemeriksaan awal `crontab -l >/dev/null` menghasilkan no crontab for berryl,
exit 1: belum ada jadwal, bukan kegagalan izin. Script probe yang disiapkan
berada di [tes-cron-hosting.sh](../../storage/reports/staging/manual/tes-cron-hosting.sh).
Script ini menambahkan job uji berpenanda, mengamati eksekusi PHP, lalu
menghapus hanya job uji sambil mempertahankan jadwal lain.

Pada setup awal, helper ditempatkan pada folder privat dan dijalankan dengan:

```bash
bash /home/berryl/public_html/_rylva_green_private/tes-cron-hosting.sh
```

Hasil pemilik: CRON_INSTALL=OK, CRON_EXECUTION=OK, CRON_CLEANUP=OK.
Status: **LULUS**. Jalankan probe lagi hanya saat memeriksa lingkungan baru
atau masalah cron, bukan sebagai prasyarat setiap pengujian akun.

## 4. Database, backup dan riwayat migrasi

### DB-01 — Hak operasi akun sendiri

Pada setup awal, pemilik memakai
[tes DB hosting](../../deploy/hosting-self-service/tes-db-hosting.sql) dan
[pembersih objek tes](../../deploy/hosting-self-service/bersihkan-tes-db-hosting.sql).
Hasil DB_OBJECTS, DB_ROLLBACK, DB_CHAIN_COMMIT, DB_CLEANUP dan DB_PROBE semuanya
OK. Ini probe setup yang menulis objek/data uji, bukan pemeriksaan rutin hanya
baca. Jangan menjadikannya langkah otomatis pada setiap sesi regresi.

Akun `berryl_rylva_green@localhost` memiliki hak schema yang dibutuhkan untuk
setup UAT, termasuk TRIGGER/ROUTINE/VIEW; IS_GRANTABLE semuanya NO dan hak global
yang terlihat USAGE. Status: **LULUS KEMAMPUAN UAT**. Ini bukan isolasi audit
produksi atau izin membuat akun terpisah.

Kueri identitas/hak yang digunakan untuk membaca kemampuan akun:

```sql
SELECT
  CURRENT_USER() AS akun_db,
  DATABASE() AS database_aktif,
  VERSION() AS versi_db;

SELECT PRIVILEGE_TYPE, IS_GRANTABLE
FROM information_schema.USER_PRIVILEGES
ORDER BY PRIVILEGE_TYPE;

SELECT PRIVILEGE_TYPE, IS_GRANTABLE
FROM information_schema.SCHEMA_PRIVILEGES
WHERE TABLE_SCHEMA = 'berryl_rylva_green'
ORDER BY PRIVILEGE_TYPE;
```

### DB-02 — Inventaris dan integritas hanya baca

Tempel isi [preflight hosting UAT](../../deploy/hosting-self-service/preflight-hosting-uat.sql)
ke tab **SQL phpMyAdmin**. Kueri memakai schema eksplisit, sehingga tidak
bergantung pada database default yang sedang terpilih.

| Pemeriksaan | Hasil postflight yang sudah diterima |
| --- | --- |
| M0002 | PRESENT, 4 dari 4 objek |
| M0003 | PRESENT, 1 dari 1 objek |
| M0004 | PRESENT, 9 dari 9 objek |
| M0005 | PRESENT, 5 dari 5 objek |
| stok_duplikat, batch_duplikat | Masing-masing 0 |
| stok_negatif, batch_negatif | Masing-masing 0 |
| pasangan_varian_stok, pasangan_varian_batch | Masing-masing 0 |
| Audit saat postflight awal | 0 entri, ID/hash NULL |
| Objek audit | Tiga trigger, procedure audit_append dan view vw_log_audit |

Harapan pengulangan: objek tetap lengkap dan hitungan masalah stok tetap 0.
Jumlah entri audit boleh bertambah; **jangan mensyaratkan audit tetap kosong**.
PRESENT memeriksa metadata keberadaan, bukan seluruh perilaku atau grant.
Definer memakai akun pemilik; procedure/view SQL SECURITY DEFINER. Status:
**LULUS METADATA/PEMERIKSAAN DATA SAAT ITU**.

Riwayat masalah: #1109 Unknown table stok_varian_produk in information_schema
diatasi dengan kueri schema eksplisit. Peringatan unique column phpMyAdmin pada
hasil SELECT metadata tidak membuktikan primary key tabel bisnis hilang.

### DB-03 — Backup dan maintenance sebelum migrasi

Pemilik mengonfirmasi ekspor database serta HTTP 503 dari gateway maintenance
sebelum menerapkan migrasi yang saat itu belum ada. Sesudah migrasi 0003–0005,
DB-02 menunjukkan postflight lengkap. Status: **EKSPOR DAN MAINTENANCE LULUS**;
**RESTORE BACKUP BELUM DIUJI**.

Ini riwayat cutover, bukan instruksi mengulang migrasi pada hosting yang sudah
sesuai. Untuk perubahan skema baru, ikuti
[runbook pemasangan](../runbook/manual-file-manager-deployment.md) dan preflight
yang relevan. Uji restore hanya pada database terpisah, tanpa menimpa UAT aktif.

## 5. Pemasangan, routing dan UI

### DEPLOY-01 — Rilis dan jangkar audit

Pemasangan rilis 062701_339ab190 oleh pemilik melaporkan sukses, backup privat
tersedia, dan database tidak diubah installer. Inisialisasi jangkar pertama
kemudian verifikasi normal telah selesai pada tahap awal tersebut.

Untuk tes berulang, gunakan verifier normal pada rilis aktif di bagian 6.
Jangan menghapus, mengganti dengan baseline kosong, atau menginisialisasi ulang
jangkar lama. Pergantian rilis memindahkan jangkar tepercaya saat job dijeda.
Paket baru yang selesai dibangun bukan bukti sudah dipasang.

### UI-01 — Beranda, login dan routing query

1. Buka [beranda](https://rylvagreen.biz.id/index.php?route=/pages/public/home.html)
   dan [login](https://rylvagreen.biz.id/index.php?route=/pages/auth/customer-login.html).
2. Tekan Ctrl+F5; halaman dimuat ulang tanpa memerlukan toast atau pesan khusus.
3. Ikuti tautan akun dan halaman lain; navigasi/API tetap melalui query gateway.

Harapan: halaman tampil, aset termuat, tautan bekerja, tanpa error aplikasi.
Hasil: **LULUS** menurut laporan pemilik. URL cantik tanpa index.php?route
tidak menjadi prasyarat jalur hosting ini.

### UI-02 — Keranjang, label stok dan foto autentikasi

1. Gunakan jendela privat atau profil browser uji baru, tanpa menghapus data
   browser harian. Beranda baru menampilkan keranjang kosong tanpa badge angka 2.
2. Tambahkan satu produk, reload, lalu pindah halaman; jumlah mengikuti unit
   yang dipilih. Pilihan yang sudah tersimpan tetap dipertahankan.
3. Pada layar ponsel, label stok berada di pojok atas kanan foto; diskon tetap
   terbaca di sisi kiri dan halaman tidak melebar horizontal.
4. Buka login dan register di desktop/ponsel; periksa foto baru, dasar foto
   tanpa strip kosong, teks/formulir terbaca, serta tombol jeda animasi.

Hasil hosting: **LULUS UMUM MENURUT KONFIRMASI PEMILIK**, tanpa hasil terpisah
untuk setiap ukuran layar. Tes geometri dan gambar rinci juga lulus lokal;
hasil lokal tersebut tidak menggantikan pengamatan perangkat hosting.
Lihat [catatan koreksi UI](../coverage/hosting-ui-corrections-2026-11-27.md).
Keranjang/katalog masih memakai cakupan pratinjau proyek; tes ini bukan bukti
checkout, pembayaran atau stok transaksi toko nyata selesai.

### DEPLOY-02 — Pembaruan rilis ketika cron sudah terpasang

Untuk rilis baru yang memang perlu dipasang: upload/ekstrak ZIP hanya ke folder
privat; ZIP memuat .env. Baca README paket dan periksa ID aktif terlebih dahulu.
Pada crontab -e, jeda hanya dua job RylVa dengan # di awal baris; pertahankan
job lain. Updater terbaru menolak job aplikasi yang masih aktif.

Setelah updater melaporkan ANCHOR_PRESERVED=OK dan UPDATE_UI=OK, siapkan log
privat rilis baru, ubah jalur kedua job ke rilis baru, lalu aktifkan kembali.
Jangan meninggalkan job mengikat rilis lama atau menambah duplikat. Panduan
paket resend yang sudah disiapkan ada di
[update resend](../../storage/reports/staging/manual/update-resend-20261127_131630_65b3ca3d.txt).
Pengulangan tes manual saja tidak memerlukan pemasangan ulang.

## 6. Worker dan jadwal cron

### JOB-01 — Verifier audit normal

Set releaseRoot sesuai bagian 2, lalu jalankan:

```bash
date '+SERVER_TIME=%Y-%m-%d %H:%M:%S %Z %z'
RYLVA_ENV_FILE="$releaseRoot/config/.env" \
  /usr/bin/php "$releaseRoot/bin/cron/audit-chain-verify.php"
```

Harapan: valid true dan anchor used. checked/lastId menyesuaikan isi audit.
Hasil pemilik pada 27 November 2026 19:23:05 WIB: valid true, checked 0,
lastId NULL, anchor used. Status: **LULUS MANUAL**. Bila invalid atau anchor
hilang, simpan keluaran dan selidiki; jangan membuat baseline pengganti.

### JOB-02 — Worker email

```bash
RYLVA_ENV_FILE="$releaseRoot/config/.env" \
  /usr/bin/php "$releaseRoot/bin/cron/notification-retry.php"
```

Worker dapat mengirim email akun sungguhan yang sedang mengantre. Hasil manual
pemilik: {"processed":0,"scope":"account-email"}. Status: **LULUS EKSEKUSI**.
processed 0 berarti tidak ada item diproses; bukan bukti SMTP AUTH, tidak ada
semua antrean, ataupun penerimaan. Bukti penerimaan ada pada tes akun berikut.

### JOB-03 — Jadwal dan pembuktian eksekusi

Pada server WIB, email dijadwalkan setiap menit dan audit setiap hari 02.15.
Siapkan storage/logs/cron privat pada rilis aktif, lalu gunakan crontab -e.
Jika editor diminta, pilih 1 untuk nano; Ctrl+O, Enter, Ctrl+X untuk menyimpan.
Ganti /JALUR/RILIS_AKTIF pada contoh berikut sebelum dipasang; tiap job satu baris:

```cron
* * * * * cd /JALUR/RILIS_AKTIF && RYLVA_ENV_FILE="$PWD/config/.env" /usr/bin/php bin/cron/notification-retry.php >> storage/logs/cron/email-worker.log 2>&1 # RYLVA_GREEN_ACCOUNT_EMAIL
15 2 * * * cd /JALUR/RILIS_AKTIF && RYLVA_ENV_FILE="$PWD/config/.env" /usr/bin/php bin/cron/audit-chain-verify.php >> storage/logs/cron/audit-verifier.log 2>&1 # RYLVA_GREEN_AUDIT
```

Sesuaikan jam bila zona waktu server berbeda. Jangan mengganti seluruh crontab
atau menambah job yang sama dua kali. Setelah 1–2 menit:

```bash
tail -n 3 "$releaseRoot/storage/logs/cron/email-worker.log"
```

Hasil pemilik setelah pemasangan cron: processed 0, scope account-email.
Status: **KELUARAN CRON EMAIL DIAMATI**. Periksa log audit setelah jadwal harian
berlalu; eksekusi audit harian belum dilaporkan pada sesi ini. Log saja belum
merupakan layanan peringatan otomatis kepada operator.

## 7. Alur akun yang sudah diuji

### ACC-01 — Pendaftaran dan penerimaan OTP

1. Buka [registrasi](https://rylvagreen.biz.id/index.php?route=/pages/auth/customer-register.html).
2. Gunakan email sendiri yang belum terdaftar, isi data, sandi dan konfirmasi,
   setujui kebijakan dan selesaikan pemeriksaan keamanan bila diminta.
3. Kirim sekali, tunggu layar kode, lalu periksa Inbox/Spam email tujuan.

Harapan: permintaan diterima, OTP masuk tanpa perlu membagikannya, dan tidak
terjadi submit ganda. Hasil: **LULUS**; pemilik kemudian melaporkan OTP pertama
tiba kurang dari 5 detik. Angka ini hasil pengamatan, bukan SLA penyedia email.

### ACC-02 — Verifikasi dan login

1. Masukkan enam digit OTP terbaru pada situs, masih dalam masa berlaku.
2. Pastikan verifikasi berhasil dan akun dapat diakses.
3. Logout lalu login kembali memakai email aktif dan sandi yang sama.

Harapan: kode valid mengaktifkan akun dan login berhasil. Hasil: **LULUS**.
Jangan meminta pengulangan hanya karena email ganti alamat pernah tertunda.

### ACC-03 — Kirim ulang kode dan pengukuran waktu

Gunakan tantangan verifikasi milik akun uji yang masih relevan. Sesudah akun
registrasi aktif, gunakan alur perubahan email yang memerlukan verifikasi
baru; jangan menganggap akun aktif masih memerlukan OTP registrasi.

1. Tunggu cooldown selesai, lalu klik Kirim Ulang sekali.
2. Catat waktu klik sampai loading/busy berakhir: ini **waktu respons web**.
3. Periksa input bisa dipakai lagi dan klik kedua saat busy tidak membuat
   permintaan kedua. Tombol resend tetap boleh nonaktif selama cooldown.
4. Catat waktu klik sampai email tiba: ini **waktu penerimaan email**.
5. Masukkan hanya kode terbaru. Catat kedua durasi secara terpisah.

Harapan: perlindungan klik ganda dan cooldown 60 detik berlaku, permintaan
diterima dengan jelas, kode terbaru bisa dipakai. Kirim ulang pada perbaikan
yang disiapkan diproses worker tiap menit; waktu email dapat mencakup siklus
cron berikutnya dan provider.

Riwayat: pemilik semula melaporkan total sekitar 30 detik, termasuk sekitar
10 detik tampilan terkunci dan lebih dari 20 detik sampai email. Laporan
terbaru menyebut email kirim ulang tiba sekitar satu menit. Status:
**EMAIL KIRIM ULANG DITERIMA; DURASI BUSY TERBARU BELUM DIKONFIRMASI**.
Jangan menyamakan waktu email satu menit dengan loading formulir satu menit.

### ACC-04 — Ganti email sampai selesai

1. Buka [Pengaturan Akun](https://rylvagreen.biz.id/index.php?route=/pages/customer/account.html).
2. Ajukan perubahan ke email baru yang dikuasai pemilik dan buktikan sandi
   saat ini. Jika permintaan sudah pending, lanjutkan yang ada.
3. Periksa Inbox/Spam **alamat baru**, lalu masukkan kode terbaru. Bila sudah
   kedaluwarsa, minta ulang sekali setelah cooldown.
4. Pastikan email profil berubah; sebelum verifikasi, email lama tetap aktif.
5. Periksa pemberitahuan perubahan pada email lama.
6. Logout lalu login dengan email baru dan sandi yang sama.

Harapan: email profil berubah hanya setelah verifikasi, pemberitahuan masuk
ke alamat lama, dan login email baru berhasil. Hasil terbaru: **LULUS**,
berdasarkan jawaban pemilik "sudah lulus" setelah langkah-langkah tersebut.
Penolakan login memakai alamat lama belum diuji manual secara terpisah.

### ACC-05 — Diagnosis email jika kelak tidak diterima

Ini langkah diagnosis saat ada kegagalan, bukan syarat mengulang ACC-04 yang
sudah lulus. Pastikan alamat tujuan pada UI benar dan periksa seluruh folder
email tujuan. Jalankan
[kueri status email](../../deploy/hosting-self-service/check-email-change-delivery.sql)
di tab SQL phpMyAdmin; kueri tidak menampilkan alamat, OTP atau isi pesan.

Riwayat screenshot: outbox id 14, TERKIRIM, attempts 1, sentRecorded 1,
errorCode NULL. TERKIRIM ditulis setelah transport SMTP berhasil, belum
membuktikan Inbox. retryDue 1 pada kueri lama hanya perbandingan waktu;
kueri terbaru membatasi retryDue pada status yang masih dapat diproses.

Jika perlu, periksa Brevo > Transactional > Logs, filter alamat baru, lalu
lihat status terakhir Delivered, Deferred, Blocked atau Bounce. Bagikan hanya
status/alasan yang sudah disamarkan. Jangan mengambil OTP dari log untuk
mengakali verifikasi. [Panduan log Brevo](https://help.brevo.com/hc/en-us/articles/360021533839-Manage-your-transactional-logs-and-email-previews).

Permintaan ganti email kini lulus menurut pemilik; penyebab keterlambatan awal
dan event provider untuk pesan id 14 tidak dipastikan. Tidak perlu meminta log
Brevo lama hanya untuk membuktikan ulang alur yang sudah diterima pemilik.

## 8. Lupa kata sandi dan uji lanjutan keamanan

RESET-01 dan RESET-02 **LULUS MENURUT PEMILIK** sesudah instruksi pemulihan
sandi dijalankan. RESET-03 serta penolakan tautan bekas pada RESET-04 kemudian
juga dilaporkan lulus. Pencabutan sesi perangkat lain pada RESET-04 dan alamat
belum terdaftar pada RESET-05 belum dilaporkan. Gunakan email baru yang sudah
aktif setelah ACC-04, bukan email lama.

### RESET-01 — Permintaan pemulihan dan penerimaan email

1. Logout dan buka [Lupa Kata Sandi](https://rylvagreen.biz.id/index.php?route=/pages/auth/forgot-password.html).
2. Masukkan email aktif milik akun uji, selesaikan CAPTCHA bila diminta, dan kirim sekali.
3. Periksa email pemulihan di Inbox/Spam, lalu buka tautannya sendiri.

Harapan: email pemulihan diterima dan tautan membuka formulir sandi baru.
Simpan status penerimaan serta waktunya, tanpa menyalin token/tautan ke laporan.
Hasil: **LULUS**, termasuk penerimaan email menurut konfirmasi pemilik.

### RESET-02 — Sandi baru dan login

1. Isi sandi baru yang berbeda dari sandi lama dan konfirmasi yang sama.
2. Simpan; pastikan halaman mengonfirmasi reset berhasil.
3. Kembali ke login, gunakan email aktif dan sandi baru.
4. Periksa apakah email pemberitahuan perubahan sandi diterima.

Harapan: reset dan login berhasil. Sandi baru tetap memenuhi validasi aplikasi;
jangan menyimpan isinya di jurnal tes. Laporkan terpisah email reset masuk,
reset berhasil, login sandi baru berhasil, dan pemberitahuan diterima.
Hasil: **LULUS** untuk keempat hasil tersebut, berdasarkan jawaban "Lulus semua".

### RESET-03 — Penolakan sandi lama

Logout lalu coba sandi lama sekali pada akun uji. Harapan: ditolak; login dengan
sandi baru tetap berhasil. Hindari percobaan berulang yang mencapai pembatasan.
Hasil: **LULUS MENURUT PEMILIK** pada uji sandi lama ditolak.

### RESET-04 — Tautan sekali pakai dan sesi perangkat lain

Setelah reset berhasil, buka ulang tautan yang sama. Harapan: tidak bisa dipakai
untuk reset kedua. Jika menguji pencabutan sesi, siapkan satu sesi akun uji di
browser lain sebelum reset; sesudah reset, sesi tersebut harus meminta login.
Penolakan tautan bekas: **LULUS MENURUT PEMILIK**. Pencabutan sesi perangkat
lain tetap **BELUM DIUJI MANUAL** secara terpisah.

### RESET-05 — Alamat belum terdaftar

Gunakan alamat uji milik sendiri yang dipastikan belum terdaftar. Harapan UI
Email Belum Terdaftar mengikuti [ADR-004](../adr/ADR-004-recovery-email-not-registered.md),
tanpa membuat akun atau email pemulihan untuk alamat itu. Aturan khusus ini
memang keputusan pemilik. Batas permintaan tetap berlaku; jangan menguji
dengan alamat acak milik orang lain atau mencoba melewati rate limit.

## 9. Akses akun setelah logout

### SEC-01 — Akses privat memerlukan sesi

1. Login dengan akun uji, lalu logout melalui aplikasi.
2. Ketik URL Pengaturan Akun langsung atau muat ulang URL tersebut.
3. Periksa apakah aplikasi meminta login dan tidak memuat profil privat.

Harapan: tidak dapat melanjutkan perubahan akun menggunakan sesi yang sudah
keluar. Status: **LULUS MENURUT PEMILIK**, bersama RESET-03 dan bagian reuse
tautan RESET-04. Tahap berikutnya MFA-01.

## 10. Dua SuperAdmin dan aplikasi autentikator

MFA-01 dan konversi CLI MFA-05 sudah berhasil menurut keluaran pemilik;
MFA-02 aktivasi kedua akun juga dikonfirmasi lulus. Login MFA terpisah dan
pemulihan belum dilaporkan. Google Authenticator berperan sebagai pembaca kode TOTP staf;
login Google pada bagian berikut memakai identitas pelanggan. Sesudah konversi,
pengujian pelanggan menggunakan CUSTOMER lain.

### MFA-01 — Periksa konfigurasi dan status bootstrap

1. Periksa ID rilis aktif seperti bagian 2 dan gunakan releaseRoot yang benar.
2. Pastikan konfigurasi dua pemegang akun tersedia pada config privat rilis
   aktif. Berkas staff-bootstrap.local.json tidak otomatis dimasukkan ZIP.
3. Jalankan pemeriksaan CLI hanya baca sesuai
   [runbook staf](../runbook/staff-bootstrap.md):

```bash
RYLVA_ENV_FILE="$releaseRoot/config/.env" \
  /usr/bin/php "$releaseRoot/bin/staff-bootstrap.php" --check
```

Harapan: ownerCount 2, konfigurasi valid, dan status existingSuperAdmins serta
initialBootstrapAvailable diketahui sebelum perubahan akun. Jangan menghapus
SuperAdmin yang sudah ada agar bootstrap terlihat tersedia. Validasi lokal
dua pemegang akun sudah lulus, tanpa menampilkan nama/email atau mengirim
undangan. Hasil hosting kemudian diterima: rilis 131630 aktif, ownerCount 2,
existingSuperAdmins 0, initialBootstrapAvailable false, databaseChanges 0,
mailSent false. Pemeriksaan hanya baca berhasil; bootstrap belum tersedia.
Diagnosis berikutnya menunjukkan kedua slot pemegang available false,
existingRole CUSTOMER dan existingStatus AKTIF. Pemilik telah memilih memakai
kedua akun tersebut melalui konversi khusus, menggantikan usulan alamat baru.
Ikuti MFA-05 sebelum MFA-02; jangan mengubah email pada konfigurasi pemegang.
Bootstrap biasa tetap initialBootstrapAvailable false dan tidak digunakan
untuk kasus ini. Jangan menghapus akun atau mengganti peran langsung melalui SQL.
Jika konfigurasi belum tersedia di hosting, unggah berkas pemegang yang sudah
divalidasi ke config privat **rilis aktif** terlebih dahulu, lalu ulang hanya
--check. Jangan menimpa konfigurasi pemegang yang sudah ada tanpa memeriksanya.
Jika existingSuperAdmins 0 tetapi initialBootstrapAvailable false, alamat
pemegang dapat sudah terpakai akun lain. Jangan mengubah peran pelanggan
langsung melalui SQL untuk melewati pemeriksaan ini.

### MFA-02 — Undangan dan aktivasi dua akun

Untuk dua akun saat ini, konversi CLI MFA-05 sudah berhasil; lanjut aktivasi
tanpa mengulang apply. Untuk bootstrap normal
dengan alamat belum terdaftar, --apply hanya jika MFA-01 menyatakan tersedia.
Kedua pemegang membuka undangan miliknya, menetapkan
sandi lalu menambahkan kunci manual yang ditampilkan ke aplikasi autentikator
dengan jenis berbasis waktu/TOTP. Masukkan enam digit ke situs dan pilih
Aktifkan Akun. UI saat ini memakai Salin kunci, bukan QR. Simpan sepuluh kode
cadangan secara privat pada saat ditampilkan. Status: **LULUS MENURUT PEMILIK**,
berdasarkan jawaban "keduanya sudah aktif". Alur aktivasi mewajibkan pendaftaran
dan pembuktian TOTP; login staf terpisah diuji pada MFA-03. Penyimpanan kode
cadangan secara privat belum dikonfirmasi eksplisit.

Harapan: dua SuperAdmin aktif melalui pembuktian masing-masing; tidak ada
sandi bawaan atau kode/QR rahasia pada dokumen hasil tes.

### MFA-03 — Login staf dan pembacaan audit

Status terbaru: **LULUS MENURUT PEMILIK** untuk kedua login sampai dashboard,
Audit Log dan logout dashboard setelah rilis 024222. Pengaturan profil dan
identitas tab lain diuji terpisah pada MFA-07.

Riwayat UI lama: screenshot pemilik
menunjukkan satu sesi MFA terverifikasi; login kedua akun sampai dashboard
dan pembacaan audit belum dikonfirmasi. Terapkan koreksi sebelum mengulang
kasus ini. Aktivasi tidak perlu diulang.

1. Logout sesudah aktivasi, lalu gunakan halaman login staf.
2. Periksa bahwa sandi saja belum memberi akses panel yang memerlukan MFA.
3. Sesudah CAPTCHA selesai, masukkan TOTP terbaru dari aplikasi autentikator.
   Pastikan menuju dashboard dan identitas/peran sesuai akun yang masuk.
4. Uji kedua akun secara terpisah, lalu periksa catatan tindakan pada Audit Log.

Harapan: MFA diwajibkan dan tindakan staf tercatat. Catat status serta ID
kejadian yang tidak sensitif, tanpa menyimpan TOTP, QR atau kode cadangan.

### MFA-04 — Kode cadangan dan pemulihan dua akun

Jadwalkan kasus terkontrol untuk kode cadangan sekali pakai dan pemulihan
sesuai [ADR-005](../adr/ADR-005-two-owner-superadmin-recovery.md): pemilik yang
kehilangan akses mengajukan setelah bukti sandi dan kode email, lalu akun
SuperAdmin lain memeriksa dan memutuskan. Jangan menonaktifkan kedua akun
sekaligus untuk melakukan uji. Harapan: pemulihan memerlukan dua akun,
keputusan tercatat, dan kredensial/sesi lama diperlakukan sesuai prosedur.

### MFA-05 — Konversi dua CUSTOMER yang disetujui pemilik

Status: **KONVERSI CLI LULUS MENURUT KELUARAN PEMILIK**; aktivasi lanjutan MFA-02
juga dikonfirmasi. Pemeriksaan sesi lama lewat browser belum dikonfirmasi. Dasar:
[ADR-008](../adr/ADR-008-initial-superadmin-customer-conversion.md).

1. Backup database dan jangkar terkini; unggah satu tool privat di luar rilis
   sesuai [runbook konversi](../runbook/initial-superadmin-conversion.md).
2. Periksa checksum, lalu jalankan --check. Target conversionAvailable true,
   kedua owner CUSTOMER/AKTIF, existingSuperAdmins 0, auditValid true,
   anchor used dan blockers kosong. Mode ini tidak mengubah DB/mengirim email.
3. Jalankan --apply sekali; target applied true, convertedAccounts 2,
   queuedInvitations 2, auditEntriesWritten 2 dan accountIdsPreserved true.
4. Jalankan verifier normal tanpa initialize, lalu worker email dari rilis aktif.
5. Periksa sesi lama tidak bisa mengakses akun pelanggan. Sebelum aktivasi,
   sandi pelanggan lama juga tidak dapat membuka akses staf.
6. Lanjut MFA-02/03 untuk masing-masing pemegang; periksa dua catatan konversi
   pada Audit Log dengan auditRequestId yang sama.

Harapan: tepat dua identitas lama dipertahankan, peran menjadi SUPERADMIN,
aktivasi sandi/TOTP tetap wajib, dan rantai audit valid. Jika ada blocker/error,
hentikan langkah dan catat keluaran yang sudah disamarkan. Jangan mengulang
apply setelah konversi berhasil atau mengganti jangkar untuk melewati penolakan.

Hasil diterima 27 November 2026: conversionAvailable true, kedua owner
CUSTOMER/AKTIF tanpa pesanan/penghapusan tertunda, auditValid true dan blockers
kosong. Apply berhasil mengonversi dua akun, mengantrekan dua undangan, menulis
dua audit dan mencabut delapan baris sesi; accountIdsPreserved true,
activeAccountsCreated 0. Audit sesudahnya valid true, checked 2, lastId 2,
anchor used. Worker processed 2/account-email. Request audit
cli-owner-conversion-e019371513f2c3dd8ab43cc2. Backup terkini sebelum konversi
belum dikonfirmasi ulang. MFA-02 berikutnya sudah lulus; lanjut MFA-03,
jangan ulang tahap apply.

### MFA-06 — CAPTCHA sebelum kode dan pemulihan sesi

Status: **LULUS MENURUT PEMILIK** pada rilis 024222 untuk pemeriksaan CAPTCHA
dan login dashboard yang diminta. Gangguan sesi sintetis hanya diuji lokal;
bukan bukti gangguan provider nyata telah disimulasikan pada hosting. Kasus ini melengkapi
MFA-03 setelah pemasangan [koreksi staf](../coverage/staff-auth-navigation-2026-11-28.md).

1. Muat ulang login staf. Cloudflare muncul sebelum submit; selesaikan lalu
   kirim email/sandi staf.
2. Pada langkah MFA, CAPTCHA tampil sebelum kolom kode. Kolom dan tombol
   verifikasi menunggu pemeriksaan selesai.
3. Selesaikan CAPTCHA, ambil enam digit terbaru dari autentikator lalu kirim.
   Harapan: dashboard terbuka. Catat hasil masing-masing pemegang.
4. Muat ulang dashboard; periksa identitas/peran dan Audit Log. Ringkasan
   bisnis dashboard masih contoh, bukan saldo transaksi nyata.
5. Keluar lalu buka URL dashboard lagi: kembali ke login staf. Uji kode salah
   berulang yang dapat mengunci akun dilakukan pada fixture, bukan hosting.
6. Bila pembacaan sesi terganggu setelah MFA diterima, gunakan Periksa kembali
   sesi. Ini membaca sesi tanpa mengirim ulang kode autentikator.

Catat pesan/status yang tidak sensitif; jangan menyimpan kode, kunci, cookie,
token CAPTCHA atau tautan aktivasi pada jurnal.

### MFA-07 — Identitas tetap sama dan logout dari profil

Status: **LULUS MENURUT PEMILIK, 28 NOVEMBER 2026**. Pemilik mengonfirmasi
seluruh langkah pemasangan dan uji identitas/logout telah selesai. Rilis aktif
20261128_040027_3f2d8f20; [bukti penerimaan](../../storage/reports/staging/manual/hosting-owner-staff-shell-acceptance.json).
Temuan awal: Audit Log menampilkan identitas asli, sedangkan profil akun contoh.
Paket final `20261128_040027_3f2d8f20` lulus 58 pemeriksaan lokal pada masing-masing
MySQL/query, MariaDB/query dan MariaDB/direct. Instalasi/rollback ZIP 33 lulus.
Ikuti [panduan pemasangan](../runbook/staff-shell-session-update-2026-11-28.md)
dari parent `20261128_024222_76eaa571` telah diselesaikan. Langkah berikut
disimpan untuk regresi bila diperlukan; jangan mengulang pemasangan yang lulus.

1. Sesudah paket koreksi diterapkan, login sebagai pemegang pertama.
2. Berpindah dari dashboard ke Audit Log, Profil & Keamanan, pengaturan,
   produk, pesanan dan bantuan. Nama/peran harus tetap milik akun yang masuk.
3. Pada profil, periksa nama/email/telepon asli dan tidak ada alamat contoh.
   Halaman profil staf baca saja sampai endpoint penyuntingan tersedia.
4. Klik Keluar dari profil. Buka lagi profil atau menu staf: login diminta.
5. Dengan tab staf lain masih terbuka, tampilkan kembali tab tersebut sesudah
   logout. Sesi diperiksa kembali dan tidak kembali menjadi akun contoh.
6. Ulangi pemeriksaan dengan pemegang kedua pada sesi browser yang sesuai.
   Catat status tanpa menuliskan email/sandi atau rahasia MFA di jurnal.

## 11. Login pelanggan dengan Google

Pembaruan 28 November: pemilik mengonfirmasi GOOGLE_ENABLED=true sebagai
satu-satunya perubahan env. Penautan pelanggan lama dan profil Google tertaut
terlihat pada screenshot, demikian juga pesan pembatalan. GOOGLE-03 pelanggan
baru sempat macet/Error 400, kemudian pemilik menyatakan fix dan menunjukkan
form pendaftaran RylVa. Selanjutnya pemilik melaporkan akun terbuat, logout
kembali ke login dan login Google ulang berhasil: GOOGLE-03 lulus menurut pemilik.
Penyebab verifikasi internal Google masih dugaan. [Bukti awal](../../storage/reports/staging/manual/hosting-owner-google-uat-2026-11-28.json),
[penerimaan registrasi/login ulang](../../storage/reports/staging/manual/hosting-owner-google-registration-acceptance.json).
Flag lokal sudah diselaraskan true; pengujian agen tetap memakai provider sintetis.
Panduan rilis aktif, pemeriksaan boolean tanpa key, aktivasi dan penonaktifan
tersedia di [UAT Google hosting](../runbook/google-login-hosting-uat-2026-11-28.md).

### GOOGLE-01 — Konfigurasi client dan callback

Periksa OAuth client bertipe Web application, audience yang sesuai dan callback
yang sama persis dengan konfigurasi aplikasi:

```text
https://rylvagreen.biz.id/index.php?route=%2Fauth%2Fgoogle%2Fcallback
```

Google mensyaratkan kecocokan redirect URI. Gunakan scope identitas yang
dibutuhkan aplikasi: openid, email, profile. Aktifkan flag aplikasi melalui
konfigurasi privat setelah client/callback diperiksa, dan selaraskan sumber
konfigurasi lokal dengan hosting. Jangan mengirim client secret melalui chat.
[Panduan server OAuth Google](https://developers.google.com/identity/protocols/oauth2/web-server).

Aturan allowlist Testing memiliki pengecualian untuk scope identitas dasar
tersebut; jangan menganggap daftar test users selalu menjadi hambatan. Periksa
Audience serta kebijakan organisasi yang benar-benar berlaku pada akun uji.
[Aturan audience Google](https://support.google.com/cloud/answer/15549945?hl=en).

### GOOGLE-02 — Penautan pelanggan yang sudah ada

Status: **PENAUTAN BERHASIL TERLIHAT PADA SCREENSHOT PEMILIK**. Metode bukti
sandi/kode tidak dicatat terpisah; jangan menganggap kedua metode sudah diuji nyata.

Gunakan akun Google milik penguji dengan email yang sama dengan akun RylVa
aktif. Pilih Masuk dengan Google dan buktikan kepemilikan akun lokal memakai
sandi saat ini atau kode email sesuai layar. Harapan: tidak tertaut otomatis
hanya karena email sama; setelah bukti berhasil, login menuju akun pelanggan
yang sudah ada, tanpa duplikasi akun atau kenaikan peran menjadi staf.

### GOOGLE-03 — Pelanggan baru dan login ulang

Status: **LULUS MENURUT PEMILIK, 28 NOVEMBER 2026**.
Pemilik melaporkan hambatan consent/Error 400 sudah selesai dan screenshot
menunjukkan form Buat Akun dengan Google di RylVa, lalu mengonfirmasi akun
terbuat, logout menuju login page dan login Google ulang berhasil. Screenshot
profil Google-only diberikan. Dugaan verifikasi internal Google belum dibuktikan.
Tidak perlu mengambil error lama atau mengulang tes yang sudah lulus.

Gunakan akun Google uji lain yang belum tertaut/terdaftar, ikuti persetujuan
kebijakan dan isian yang diminta, lalu logout dan login Google lagi. Harapan:
identitas pelanggan tetap sama dan tidak membuat akun baru setiap login.
Kasus ini memakai akun uji yang dikuasai pemilik.

### GOOGLE-04 — Pembatalan dan akses sesudah logout

Status: pesan pembatalan terlihat pada screenshot; logout ke login dan login
ulang kemudian dikonfirmasi. Pembukaan URL privat langsung setelah logout
belum dilaporkan terpisah untuk sesi Google.

Batalkan satu alur otorisasi dari layar Google dan pastikan aplikasi kembali
dengan hasil yang dapat dipahami tanpa memberi akses akun. Setelah login
Google yang berhasil, logout lalu buka halaman akun secara langsung. Harapan:
akses privat kembali memerlukan sesi. Jangan membagikan URL callback yang
memuat code/state; cukup status dan kode error yang sudah disamarkan.

Kelulusan kasus-kasus ini tidak menyatakan pembayaran, checkout, stok atau
seluruh M1 selesai. Catat hasil per kasus ketika benar-benar diuji pemilik.

### GOOGLE-05 — CAPTCHA awal, tombol dan profil otomatis

Status: **KOREKSI LOKAL LULUS, BELUM DIPASANG**. Kandidat
20261128_045552_522a9649 terhadap parent 040027. [Panduan](../runbook/google-profile-ui-update-2026-11-28.md).

1. Saat load login/penautan sandi, CAPTCHA sudah disiapkan sebelum submit.
2. Field, CAPTCHA dan tombol utama memiliki jarak; proses sandi langsung
   menampilkan status dan kesalahan tidak menunggu CAPTCHA berikutnya selesai.
3. Profil memakai satu Edit profil dan Ubah email sesuai izin. Tidak ada
   Perbarui Informasi atau Perbarui Aktivitas pada keadaan normal.
4. Saat tab terlihat minimal satu menit, data akun/aktivitas dibaca otomatis.
   Tidak ada penyimpanan otomatis. Draf pada dialog dan pencarian tidak terganggu.
5. Periksa mobile/desktop, nama perangkat singkat, pesan gangguan dan coba lagi.
   Bila respons sandi tetap lambat, catat durasi/status request tanpa payload.

Uji lokal Google/query 31, regresi akun/query 97, updater 19, paket 33 lulus.
GOOGLE-03 kemudian lulus menurut pemilik; GOOGLE-05 tetap menunggu pemasangan
paket UI dan hasil manualnya.

## 12. Pengaturan sistem (PARAM)

Status seluruh kasus: **TERSEDIA UNTUK UAT SETELAH PAKET GABUNGAN DIPASANG**.
Pengujian lokal tidak menggantikan hasil pemilik. Tidak perlu memasang paket
UI 045552 terpisah. Jangan mengulang konversi/aktivasi dua SuperAdmin atau
inisialisasi jangkar audit untuk tes ini.

### PARAM-01 — Preflight dan pembacaan

Sebelum mengaktifkan rilis gabungan, jalankan `bin/system-parameters.php --check`
dengan env privat rilis. Harapan: configurationValid true, parameters 46,
databaseChanges 0. Jumlah persisted dapat 0 bila tabel belum diisi. Bila gagal,
simpan kode/status saja dan periksa format tabel; jangan menghapus isinya.
Setelah pemasangan, login sebagai SuperAdmin yang sudah aktif, buka Pengaturan
Sistem dan periksa pencarian, kelompok, sumber nilai, mobile dan desktop.

### PARAM-02 — Draf dan persistensi

Catat nilai awal P-22. Ubah nilainya sedikit, tambahkan ke tinjauan, isi alasan,
referensi uji dan sandi saat ini. Harapan: belum ada perubahan sebelum Simpan;
sesudah berhasil, reload tetap menampilkan nilai baru dan revisi bertambah.
Pulihkan nilai awal lewat panel dengan alasan/referensi uji yang jelas.

### PARAM-03 — Autentikasi ulang dan parameter sensitif

Coba satu sandi salah pada draf P-22. Harapan: draf dan alasan tetap tersedia,
tidak tersimpan, sandi dikosongkan. Jangan mengulang sampai terblokir.
Untuk P-01, lihat kewajiban tinjauan dampak dan kode autentikator baru; jangan
mengubah jendela transaksi nyata hanya untuk tes. Uji simpan sensitif memakai
data UAT dan kode baru setelah kode login berlalu, lalu pulihkan nilai awal.

### PARAM-04 — Konflik dan validasi

Buka parameter yang sama pada dua tab. Simpan satu draf di tab pertama,
kemudian coba draf lama di tab kedua. Harapan: konflik, tidak menimpa diam-diam;
Periksa nilai terbaru mempertahankan draf, dan revisi terbaru harus ditinjau
secara eksplisit sebelum menyimpan. Uji rentang tidak valid atau slot yang
bertumpang tindih: tidak ada bagian batch yang tersimpan. Pulihkan nilai uji.

### PARAM-05 — Izin dan riwayat

Periksa riwayat: pelaku, waktu WIB, alasan, referensi serta nilai sebelum/sesudah
sesuai perubahan. Parameter teknis seperti P-28 hanya Detail. Akun Admin UAT
yang sudah tersedia tidak dapat membuka/mengubah pengaturan, termasuk lewat
API langsung. Jangan membuat atau mengonversi akun tambahan tanpa kebutuhan.

### PARAM-06 — Konsumen yang tersedia

Pada data UAT, turunkan P-26 dan pastikan akun pelanggan tidak dapat menambah
alamat melebihi batas baru; data alamat lama tidak dihapus otomatis. Pulihkan
batas awal. P-23 diuji otomatis pada layanan stok; panel mutasi stok belum
tersedia, sehingga jangan menjalankan SQL stok langsung. Dampak parameter
checkout/pesanan/refund diuji lagi saat modulnya tersedia. AC-40 menyeluruh
tetap menunggu backend pesanan, bukan dinyatakan lulus dari perubahan P-01 saja.

## 13. Profil dan keamanan staf (STAF)

Status: **UAT PARSIAL; HASIL LENGKAP DAN ID RILIS MENUNGGU KONFIRMASI**.
Pencabutan sesi STAF-03 dikonfirmasi berhasil oleh pemilik pada 28 November
2026; kasus profil, konflik, sandi dan aktivitas tetap dicatat terpisah.
Gunakan dua akun staf yang sudah aktif; konversi, aktivasi, pendaftaran ulang
MFA dan inisialisasi jangkar audit tidak perlu diulang.

### STAF-01 — Profil sendiri

Masuk melalui jalur staf dan buka Profil & Keamanan. Pastikan nama/email/peran
sesuai akun yang masuk. Edit nama/nomor HP, Simpan lalu refresh. Harapan: nilai
tersimpan, nomor dinormalisasi dan identitas header ikut berubah. Akun staf
lain tidak berubah. Pulihkan data uji lewat form bila diperlukan.

### STAF-02 — Konflik dan perlindungan draf

Buka akun yang sama pada dua tab dalam perangkat/browser yang sama. Simpan
perubahan di tab pertama lalu coba draf lama di tab kedua. Harapan: konflik,
draf tetap tersedia, Periksa data terbaru tidak mengirim ulang perubahan.
Tinjau nilai aktif lalu Gunakan versi terbaru sebelum menyimpan. Form tanpa
perubahan dapat dibatalkan langsung; draf berubah meminta keputusan buang/edit.

### STAF-03 — Perangkat dan pencabutan sesi

Masuk sebagai akun uji yang sama pada browser atau profil browser terpisah,
misalnya Brave normal dan Edge, lalu selesaikan MFA pada keduanya. Dua tab
atau dua jendela normal dalam profil yang sama berbagi cookie dan bukan dua
sesi terpisah. Dua akun staf berbeda juga tidak muncul dalam daftar milik
satu akun; daftar ini hanya memuat sesi akun yang sedang masuk.

Setelah login kedua selesai, muat ulang halaman Perangkat & sesi pada browser
pertama. Harapan: dua entri aktif, termasuk Perangkat ini. IP atau label
browser yang sama tidak menggabungkan sesi terpisah. Pilih sesi kedua,
konfirmasikan sandi dan akhiri sesi. Harapan: saat meminta halaman privat
lagi, browser kedua kembali memerlukan login; browser pertama dan akun staf
lain tetap aktif. Sesi saat ini memakai Keluar. Jangan membagikan cookie,
ID sesi mentah atau sandi sebagai bukti.

Observasi pemilik 28 November 2026: screenshot menampilkan satu entri aktif
dan dua jendela Brave. Setelah langkah pemisahan sesi dijelaskan, pemilik
mengonfirmasi "bisa kik sesi berhasil". **Pencabutan sesi: LULUS MENURUT
PEMILIK.** Rincian profil/browser yang akhirnya dipakai dan ID rilis tidak
dilaporkan; tidak ada perubahan kode aplikasi untuk laporan ini. Hasil ini
tidak sekaligus menyatakan pencabutan sesi akibat ganti/reset sandi lulus.

### STAF-04 — Sandi dan pemberitahuan keamanan

Pada akun uji, coba satu sandi saat ini yang salah: perubahan ditolak dan
sandi form dikosongkan. Lalu ubah ke sandi baru minimal 12 karakter yang
disimpan secara privat. Harapan: sesi ini aktif, sesi perangkat lain diakhiri,
aktivitas tercatat dan N-17 masuk melalui worker email yang sudah ada.
Logout lalu login dengan sandi baru dan MFA; sandi lama ditolak. Tantangan MFA
yang dimulai memakai sandi lama sebelum perubahan juga harus dimulai ulang.
Jangan mengubah/reset autentikator untuk menjalankan tes ini.

### STAF-05 — Aktivitas dan tampilan

Periksa tab Aktivitas untuk perubahan profil, sandi, pencabutan sesi dan hasil
penolakan. Peristiwa hanya berasal dari akun yang sedang masuk dan waktu WIB.
Periksa lebar mobile/desktop, label perangkat, fokus keyboard, tampil/sembunyi
sandi dan satu tombol Keluar pada shell. Saat form sedang diedit, tunggu satu
menit atau berpindah tab browser: isian tidak boleh hilang karena pembacaan
otomatis. Catat hasil per kasus pada jurnal; kelulusan lokal tetap terpisah.

## 14. Kategori dan atribut (TAX)

Disiapkan 30 November 2026. **Implementasi lokal; UAT hosting ditunda**.
Fitur ini tidak ada pada ZIP M1 094629; hanya uji setelah paket baru yang
memuat backend taxonomy benar-benar terpasang. Catat ID rilis terlebih dahulu.
Gunakan akun staf yang sudah aktif, tidak perlu bootstrap/MFA ulang.

### TAX-01 — Daftar dan persistensi

Buka Kategori & Atribut, pastikan kontrol pratinjau tidak tampil. Tambah satu
kategori uji berisi nama, kode, slug dan kelompok yang unik. Refresh lalu
cari nama/kodenya, ubah filter status dan urutan. Harapan: data tetap ada,
hasil berasal dari DB dan konsisten untuk Admin/SuperAdmin. Pada data lebih
dari 20 definisi, uji halaman berikut/sebelumnya. Tidak perlu membuat puluhan
data hanya untuk uji hosting bila jumlah saat itu kecil.

### TAX-02 — Hierarki dan pemakaian

Tambah anak pada kategori uji, lalu coba menjadikan induknya sebagai anak
dari kategori tersebut. Harapan: siklus ditolak. Induk dengan anak aktif
tidak bisa dinonaktifkan; kategori beranak tidak bisa dihapus. Untuk kategori
yang sudah dipakai produk, periksa jumlah/pemakaian nyata; kode/slug dan
penghapusan dilindungi. Jangan melepas relasi data nyata hanya untuk tes.

### TAX-03 — Definisi dan pilihan atribut

Tambah atribut Pilihan tunggal sebagai nonaktif. Tambah pilihan aktif dari
detail, lalu aktifkan atribut. Harapan: pilihan tersimpan setelah refresh.
Coba hapus/nonaktifkan satu-satunya pilihan aktif; harus ditolak. Pilihan
yang sudah dipakai produk/varian juga tidak bisa dihapus/diganti identitasnya.
Periksa enam tipe, satuan dan fungsi varian; tipe teks/angka tidak dapat
ditetapkan sebagai pembeda SKU yang memerlukan pilihan terkontrol.

### TAX-04 — Konflik, kegagalan dan draf

Buka definisi sama pada dua tab. Simpan perubahan di tab pertama, kemudian
kirim draf lama dari tab kedua. Harapan: konflik, draf tetap terlihat dan
submit dihentikan. Periksa data terbaru hanya membaca dan meminta keputusan
pembuangan draf sebelum menggantinya; tidak mengirim perubahan otomatis.
Dengan jaringan diputus sementara, pembacaan memberi Coba lagi dan tidak
beralih ke data contoh. Jangan mengulang mutasi sebelum hasil diperiksa.

### TAX-05 — Izin dan audit

Periksa aktivitas definisi: alasan, hasil dan waktu WIB. Audit Log memakai
label perubahan kategori/atribut yang jelas. Definisi tidak bisa dikelola
dari sesi pelanggan atau sesi staf yang sudah logout. Mengubah `role` di
URL tidak memberi izin. Jangan mengirim cookie, token CSRF atau kredensial
sebagai bukti. Tes kegagalan audit dilakukan hanya pada fixture lokal,
bukan dengan merusak trigger/privilege hosting.

### TAX-06 — Tampilan dan pembersihan

Periksa daftar, detail dan dialog pada desktop/mobile; seluruh isian termasuk
alasan dapat dicapai dengan scroll/keyboard dan tombol tetap terjangkau.
Hapus hanya definisi uji yang belum dipakai serta anaknya dalam urutan benar;
data nyata tetap dipertahankan. Tindakan harus tercatat di audit. Halaman
Produk & Varian/katalog publik masih menunggu backend terpisah, sehingga
tidak menjadi bukti sinkronisasi produk pada irisan taxonomy ini.

## 15. Bukti dan rujukan

| Catatan | Bukti lokal atau sumber |
| --- | --- |
| Kemampuan hosting | [catatan panel](../coverage/hosting-panel-capabilities-2026-11-27.md) |
| Probe DB | [hasil probe](../../storage/reports/staging/manual/hosting-owner-probe.json) |
| Inventaris sebelum/sesudah migrasi | [preflight](../../storage/reports/staging/manual/hosting-preflight-owner.json), [postflight](../../storage/reports/staging/manual/hosting-postflight-owner.json) |
| Pemasangan awal dan jangkar | [hasil pemasangan](../../storage/reports/staging/manual/hosting-owner-installation.json) |
| Pembaruan UI | [konfirmasi pemilik](../../storage/reports/staging/manual/hosting-owner-ui-update.json) |
| Worker dan cron | [worker](../../storage/reports/staging/manual/hosting-owner-worker-check.json), [log cron](../../storage/reports/staging/manual/hosting-owner-cron-email.json) |
| Registrasi dan masalah email awal | [UAT akun awal](../../storage/reports/staging/manual/hosting-owner-auth-uat.json) |
| Kelulusan ganti email dan waktu terbaru | [penerimaan terbaru](../../storage/reports/staging/manual/hosting-owner-email-change-acceptance.json) |
| Kelulusan lupa/reset sandi | [hasil reset](../../storage/reports/staging/manual/hosting-owner-password-reset-acceptance.json) |
| Penolakan sandi lama/tautan bekas dan akses setelah logout | [hasil keamanan akun](../../storage/reports/staging/manual/hosting-owner-account-security-acceptance.json) |
| Pemeriksaan dua pemegang SuperAdmin di hosting | [preflight staf](../../storage/reports/staging/manual/hosting-owner-staff-bootstrap-preflight.json) |
| Keputusan memakai kedua akun dan kesiapan konversi | [otorisasi](../../storage/reports/staging/manual/hosting-owner-initial-conversion-authorization.json), [cakupan lokal](../coverage/initial-superadmin-conversion-2026-11-27.md) |
| Hasil konversi dan audit hosting | [hasil pemilik](../../storage/reports/staging/manual/hosting-owner-initial-conversion-result.json) |
| Aktivasi kedua SuperAdmin | [konfirmasi pemilik](../../storage/reports/staging/manual/hosting-owner-staff-activation-acceptance.json) |
| Kelulusan dashboard dan temuan identitas profil berikutnya | [dashboard](../../storage/reports/staging/manual/hosting-owner-staff-navigation-acceptance.json), [identitas lintas halaman](../../storage/reports/staging/manual/hosting-owner-staff-shell-identity-issue.json) |
| Kelulusan identitas lintas halaman dan logout profil | [penerimaan MFA-07](../../storage/reports/staging/manual/hosting-owner-staff-shell-acceptance.json) |
| Kesiapan konfigurasi Google dan pemegang MFA lokal | [pemeriksaan lokal](../../storage/reports/staging/manual/next-auth-setup-readiness.json) |
| Perbaikan resend dan pengujian otomatis lokal | [cakupan performa](../coverage/auth-resend-performance-2026-11-27.md) |

Laporan di storage/reports merupakan artefak lokal yang dapat diabaikan Git.
Untuk arsip di komputer lain, simpan salinan bukti yang sudah disamarkan bersama
jurnal sesi. Jangan mengarsipkan ZIP deployment yang berisi .env sebagai bukti
tes yang dibagikan. Dokumen ini sendiri tersimpan dalam docs/testing agar dapat
dipelihara bersama proyek. Perubahan dokumentasi ini tidak memerlukan deploy.
