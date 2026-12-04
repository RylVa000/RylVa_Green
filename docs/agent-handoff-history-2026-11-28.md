# Arsip kronologis handoff sampai 28 November 2026

Dokumen ini menyimpan naskah handoff lama. Status, paket dan instruksi di dalamnya
dapat sudah digantikan. Mulai dari [handoff aktif](agent-handoff.md); gunakan
arsip ini untuk menelusuri keputusan dan bukti historis. Tautan relatif
dipertahankan dengan menyimpan arsip di direktori yang sama.

---

# Konteks RylVa Green untuk Agent Berikutnya

Snapshot awal **24 November 2026**, dengan delta **26–28 November 2026** di bawah,
zona waktu Asia/Jakarta. Workspace pengguna:
`D:/rylva-green`, Windows/PowerShell. Dokumen ini menjelaskan implementasi
yang tersedia, batas integrasi, keputusan pemilik, dan titik lanjut pekerjaan.

**Delta 28 November — baca terlebih dahulu:**
**Pemilik akan upload; paket gabungan disiapkan.** M1 belum 100% ditutup:
PARAM/STAF/GOOGLE-05 menunggu UAT, AC-40 pesanan baru bergantung backend pesanan,
dan bukti operasi/CI/produksi masih terpisah. [Matriks M1](coverage/m1-acceptance-2026-11-28.md).
Paket **20261128_094629_352d216d**, ZIP privat di storage/reports/staging/manual,
SHA-256 dd8566ecc3feb26c3ffdf92fd83cebaf8ada3aa2fc9ad9745a6de36a5b64c4d0.
[Panduan upload](runbook/m1-combined-uat-update-2026-11-28.md), cron baru tersedia.
Parent hosting tetap **20261128_040027_3f2d8f20** sampai hasil pemilik diterima.
Paket 045552 digantikan. Empat migrasi identik parent dan env identik paket
Google-enabled yang disetujui; env aktual tetap diperiksa updater.
Updater kini memeriksa parameter, memakai installer --defer-activation,
menyalin pemegang/jangkar, memeriksa ulang, baru mengganti gateway terakhir.
23 skenario updater dan 37 instalasi/rollback ZIP final lulus. Bukti:
storage/reports/staging/manual/m1-combined-release-review.json.
Jangan menjalankan konversi/aktivasi/MFA ulang atau
--initialize-anchor. Tidak ada operasi hosting oleh agen.

**Profil/keamanan staf sudah diimplementasikan lokal.** StaffProfileService dan
StaffProfileController melayani GET/PATCH `/staff/me`, POST password dan
pencabutan sesi. Nama/nomor sendiri, versi konflik, sandi minimal 12, sesi/MFA,
CSRF/rate limit, audit atomik dan outbox N-17 nyata. UI empat tab tanpa simulasi.
Pengiriman email memakai worker; tidak menunggu SMTP pada request sandi.
Handler sesi menolak pengisian kembali baris dicabut. Tantangan MFA lama dan
hasil MFA yang terlambat diregistrasikan sesudah ganti sandi ditolak.
[Cakupan dan hasil akhir](coverage/staff-profile-security-m1-2026-11-28.md),
laporan storage/reports/foundation/staff-profile. MySQL dan MariaDB masing-masing
lulus 46 layanan dan 47 browser; shell 19 halaman lulus 58 dan HTTP autentikasi
149 per engine. Regresi akun/query 97, Google 31, parameter/query 29 serta lint
255 PHP lulus. Pembacaan otomatis profil berhenti saat idle agar tidak menjadi
keepalive sesi. Arsip staging pemeriksaan terbaru 801 berkas tanpa env privat,
bukan paket manual untuk dipasang. Hasil akhir dan checksum:
storage/reports/foundation/staff-profile/summary.json. Setelah tes, kedua
database fixture lokal dihentikan dengan pemeriksaan identitas datadir/port.
Belum ada perubahan hosting
atau paket manual gabungan. Berikutnya sisa penerimaan M1; jangan mengulang
konversi, aktivasi dua pemegang, reset MFA atau inisialisasi jangkar.

**Pengaturan M1 sudah terhubung lokal.** GET/PUT `/super/parameters` dan GET
riwayat memakai SystemParameterService, validasi server, sesi SuperAdmin/MFA,
reauth, revisi monoton dan audit atomik. Register 46, editable operasional 28;
18 teknis readonly sampai konsumennya mendukung runtime. P-26 terhubung ke
alamat pelanggan dan P-23 ke batas penyesuaian buku besar stok. Masing-masing
MySQL/MariaDB lulus layanan 42, CLI 3 dan browser 29. Regresi akun 97,
Google 31, stok 57/konkurensi 9 per engine dan lint PHP 252 lulus. Lihat batas
di [cakupan parameter](coverage/system-parameters-m1-2026-11-28.md).
Klien bersama kini selalu GET untuk konfigurasi yang dipicu PUT/POST.
CLI `bin/system-parameters.php --check` wajib masuk preflight paket gabungan
nanti; format tabel historis tidak ditimpa otomatis. Belum ada ZIP gabungan
atau perubahan hosting. Arsip staging pemeriksaan 799 berkas tanpa env privat
telah diperiksa; bukan paket manual untuk dipasang. Profil/keamanan staf kemudian
diselesaikan lokal seperti delta terbaru; berikutnya sisa penerimaan M1.

**Preferensi terbaru: upload digabung nanti.** Pemilik bertanya progres M dan
urutan selanjutnya agar pembaruan sekalian diunggah. Tahan pemasangan terpisah
paket 045552; belum ada konfirmasi pemasangan. Hosting tetap 040027 dan Google
aktif. [Peta milestone](coverage/milestone-status-2026-11-28.md): M0 fondasi
tersedia, M1 masih dikerjakan, M2 baru fondasi stok. Pengaturan sistem M1 sudah
terhubung lokal sesuai delta di atas; profil staf kini terhubung lokal. Berikutnya
penutupan sisa kriteria M1, lalu katalog/produk/varian M2 dari database dan stok.
Pertanyaan status ini bukan perintah otomatis menyelesaikan seluruh M2.

**Riwayat koreksi UI Google/profil — ikut paket gabungan nanti.** Pemilik
melaporkan jarak tombol penautan, CAPTCHA setelah submit, sandi salah terasa
lambat dan kontrol profil. Ia mengonfirmasi hanya GOOGLE_ENABLED yang berubah
menjadi true pada env hosting; sumber privat lokal kini diselaraskan true,
seluruh key lain tetap. Hosting aktif masih 20261128_040027_3f2d8f20.

Koreksi lokal: CAPTCHA awal login/penautan Google, jarak form, status sandi
langsung terlihat, satu Edit profil dan Ubah email, tanpa tombol refresh rutin,
pembacaan data otomatis 60 detik saat terlihat/pindah tab dengan jeda lima detik,
berhenti saat draf/edit/busy/offline; nama perangkat singkat. Mutasi tidak
diulang otomatis dan hash/rate limit/server CAPTCHA tidak diturunkan. Latensi
hosting sebenarnya belum diukur. Browser Google 31 (10 screenshot), regresi
akun MySQL/query 97, updater 19 dan instalasi/rollback ZIP 33 lulus lokal.
Lima checksum UI terikat sumber final. PHP runtime 333 dan empat migrasi sama.

Paket pending: **20261128_045552_522a9649**, ZIP di storage/reports/staging/manual.
SHA-256 59e865ef67d2bf9ca87941214a3b7a1d28183da47f345641529a7bd2d44ba82d.
Panduan docs/runbook/google-profile-ui-update-2026-11-28.md, cakupan
docs/coverage/google-profile-polish-2026-11-28.md. Jeda dua cron, updater terhadap
parent 040027, lalu cron ke 045552. Pertahankan Google true; terhadap ZIP parent
yang dahulu false, hanya flag ini berbeda sesuai perubahan hosting pemilik.
Updater masih memeriksa env aktual identik sebelum instalasi. Jangan menandai
paket dipasang sebelum hasil pemilik.

Penautan Google akun lama dan profil tertaut terlihat pada screenshot; pesan
pembatalan terlihat. Google baru sempat macet pada consent/Error 400. Pemilik
kemudian menyatakan sudah fix dan screenshot menunjukkan formulir Buat Akun
dengan Google di RylVa beserta CAPTCHA berhasil. Catat hambatan mencapai form
selesai menurut pemilik; jangan meminta kode error lama lagi. Dugaan verifikasi
internal Google belum terkonfirmasi. Pemilik kemudian melaporkan akun terbuat,
logout kembali ke login page dan masuk Google lagi berhasil; screenshot profil
Google-only turut diberikan. **GOOGLE-03 lulus menurut pemilik.** Bukti
hosting-owner-google-registration-acceptance.json. Jangan meminta ulang tes
pendaftaran/logout/login ulang yang sudah diterima. Akses URL privat langsung
sesudah logout Google belum dilaporkan terpisah. Jangan
mengganti key/URI/Audience secara spekulatif. Pemulihan bukan hasil paket UI
yang belum dipasang. Profil browser lain belum dilaporkan diuji. Berikutnya
pasang paket UI 045552 dan uji GOOGLE-05, bukan mengaktifkan OAuth ulang.
Bukti hosting-owner-google-uat-2026-11-28.json. Nama/email asli tidak disalin
ke laporan. Agen tetap tidak mengoperasikan hosting/browser pemilik.

**Riwayat dimulainya UAT Google pelanggan:** Pemilik menjawab "sudah semua
lanjutkan" setelah panduan pemasangan final 040027 dan pemeriksaan identitas/
logout. Catat rilis aktif **20261128_040027_3f2d8f20**, cron diarahkan ke rilis
tersebut dan MFA-07 lulus menurut pemilik. Bukti terpisah:
storage/reports/staging/manual/hosting-owner-staff-shell-acceptance.json.
Ini penerimaan pemilik, bukan observasi jarak jauh agen. Jangan meminta
ulang instalasi ZIP, aktivasi, konversi atau MFA-07. Profil staf tetap baca
saja; backend modul bisnis yang masih contoh belum dinyatakan selesai.

Riwayat pemeriksaan awal: konfigurasi lengkap/callback cocok/flag saat itu
false; protokol 35, HTTP MySQL 48 dan browser query 18 lulus memakai provider
sintetis. Kredensial Google nyata belum diuji pada tahap itu. Saat itu pemilik
memeriksa konfigurasi rilis aktif tanpa menampilkan key dan authorized redirect
URI Google Console, kemudian mengaktifkan GOOGLE_ENABLED pada env privat dan
mengerjakan GOOGLE-01–04 memakai CUSTOMER lain. Panduan:
docs/runbook/google-login-hosting-uat-2026-11-28.md. Tidak perlu ZIP/migrasi/
perubahan Nginx untuk tahap ini. Jangan mengubah kunci aplikasi/SMTP/MFA.
Aktivasi hosting kemudian dikonfirmasi dan flag sumber lokal menjadi true
seperti delta terkini di atas. Login nyata tidak dianggap lulus hanya dari tes lokal.

**Riwayat temuan identitas lintas tab dan logout profil — sudah diterima:** Pemilik
mengonfirmasi "sudah semua lanjutkan" sesudah langkah pemasangan dan uji
dashboard. Catat rilis aktif 20261128_024222_76eaa571, MFA-03/06 tingkat
dashboard, Audit Log dan logout dashboard lulus menurut pemilik; bukti
hosting-owner-staff-navigation-acceptance.json. Jangan meminta ulang tes
dashboard yang sudah diterima. Cron alignment dilaporkan selesai dalam
urutan tersebut; eksekusi audit harian terjadwal tetap belum diamati.
Pemilik kemudian melaporkan identitas berubah saat membuka Profil/Pengaturan
atau tab lain. Dua screenshot menunjukkan Audit Log memakai akun asli
SUPERADMIN, tetapi Profil & Keamanan masih memakai identitas fixture dan
logout simulasi. Ini ketidakkonsistenan UI, bukan bukti akun server berubah.
Bukti hosting-owner-staff-shell-identity-issue.json. Login Google ditunda
sementara untuk menyelesaikan ini; tidak perlu konversi/aktivasi/reset MFA ulang.
Koreksi lokal menggunakan shared staff-session.js di seluruh 19 halaman,
header dari sesi server, profil asli baca saja dan logout server. Data bisnis
contoh tetap sesuai batas modul. Penyuntingan profil/sandi dan daftar perangkat
staf belum memiliki endpoint pada cakupan ini; UI tidak menawarkan penyimpanan
simulasi. Paket ini kemudian dipasang dan diterima pemilik seperti dicatat
pada delta terbaru di atas.

**Paket koreksi lintas halaman final:** 20261128_040027_3f2d8f20,
rylva-manual-deploy-20261128_040027_3f2d8f20.zip di storage/reports/staging/manual.
SHA-256 e19227442c98100701fee0e775c8ab73f195974d7bc98801f61f7407d2c5cd28.
Panduan: docs/runbook/staff-shell-session-update-2026-11-28.md. Uji shell final
58 masing-masing MariaDB/query, MariaDB/direct dan MySQL/query, mencakup
pengulangan satu GET sesi terputus. Instalasi/rollback ZIP final 33 lulus;
updater yang sama memiliki 19 skenario lulus. Regresi akun 96 dan manajemen
staf/pemulihan/audit 42 lulus sebelum tambahan retry GET terputus. Ketiga uji
shell final terikat 24 checksum sumber; 333 runtime, empat migrasi dan env
identik parent 024222. Kandidat 034442/035259 sudah digantikan; jangan dikirim.
Pada tahap penyerahan paket, hosting masih 024222 dan pending UI 040027. Upload privat, jeda
dua cron aplikasi, jalankan updater dengan parent 024222, lalu ganti kedua
cron ke 040027 sesuai berkas cron final. Berikutnya uji pemilik MFA-07, bukan
aktivasi atau konversi ulang. Screenshot Audit Log terbaru menunjukkan 14
catatan dan peran SUPERADMIN; bukti penerimaan sesudah pemasangan sekarang ada
pada hosting-owner-staff-shell-acceptance.json.

**Riwayat koreksi navigasi dashboard sebelumnya:**
Screenshot pemilik menunjukkan Akses staf terverifikasi, identitas SuperAdmin,
sesi/MFA aktif, tetapi hanya ada tombol keluar. Ini bukti satu sesi MFA
berhasil; jangan reset MFA atau meminta aktivasi ulang. Kedua akun sudah aktif
menurut konfirmasi sebelumnya. Login sampai dashboard kedua akun dan pembacaan
Audit Log masih perlu dibuktikan. Cloudflare juga dilaporkan baru muncul
sesudah submit pada UI lama.
Koreksi lokal menyiapkan CAPTCHA sebelum submit, mengaktifkan TOTP sesudah
token siap, memperbarui CSRF, membaca sesi lalu membuka dashboard, dan retry
GET tanpa MFA ulang bila pembacaan sesi gagal. Dashboard memakai peran server
dan logout nyata; angka bisnis tetap contoh. Aktivasi fragmen pada dokumen
login yang sama juga diperbaiki. Updater mempertahankan konfigurasi pemegang
privat dan jangkar tanpa menimpanya. Bukti/paket akhir ada pada
docs/coverage/staff-auth-navigation-2026-11-28.md. Rilis online tetap
20261127_131630_65b3ca3d hingga pemilik mengonfirmasi updater baru.
Jangan menyerahkan kandidat lokal 20261127_162537_9619ebd9 sebagai paket akhir;
kandidat itu mendahului koreksi fragmen aktivasi terakhir.

**Riwayat paket navigasi awal — sudah dipasang menurut pemilik:** 20261128_024222_76eaa571,
rylva-manual-deploy-20261128_024222_76eaa571.zip pada storage/reports/staging/manual.
SHA-256 6fdfae7c589dd9cb92e89f3248e0a85ac3b8410f4074e0ffa239a88d55bd4ffb.
Panduan: docs/runbook/staff-auth-ui-update-2026-11-28.md; salinan update-staff-auth
dan cron-20261128_024222_76eaa571.txt berada di folder laporan manual.
Uji navigasi staf 33 masing-masing MySQL/query, MariaDB/query dan MariaDB/direct;
regresi browser akun MariaDB/query 96, updater 19, instalasi/rollback ZIP 33.
333 runtime PHP, empat migrasi dan env identik dengan parent. Upload/ekstrak
privat, jeda dua job aplikasi, updater terhadap parent 131630, lalu ganti dua
job cron ke rilis baru. Owner config dan anchor disalin updater tanpa init.
Pemasangan dan MFA-03/06 tingkat dashboard kemudian diterima pemilik. Status
terkini mengikuti delta paling atas: hosting aktif 040027 dan koreksi lintas
halaman juga telah diterima pemilik.

**Delta 27 November — riwayat:**
**Aktivasi KEDUA SUPERADMIN LULUS menurut pemilik:** pengguna menyatakan
"keduanya sudah aktif". Catat MFA-02 lulus menurut pemilik, dua akun aktif
melalui alur yang mewajibkan sandi dan pendaftaran TOTP. Jangan meminta aktivasi
ulang, mengulang konversi atau membuat undangan baru. Bukti terpisah:
storage/reports/staging/manual/hosting-owner-staff-activation-acceptance.json.
Berikutnya MFA-03: login staf masing-masing dengan sandi lalu TOTP; sandi saja
belum membuka panel. Periksa Audit Log setelah masuk. Login MFA terpisah,
pembacaan audit, penggunaan kode cadangan/pemulihan dan penyimpanan kode secara
privat belum dikonfirmasi eksplisit. Pengingat penyimpanan kode cukup; jangan
meminta kode/secret/QR melalui chat. Google pelanggan tetap tahap berikutnya
memakai CUSTOMER lain, bukan kedua akun yang kini SUPERADMIN.

**Konversi HOSTING BERHASIL menurut keluaran pemilik:** --check menunjukkan
conversionAvailable true, dua CUSTOMER AKTIF tanpa pesanan/penghapusan tertunda,
auditValid true, anchor used dan blockers kosong. --apply applied true,
convertedAccounts 2, queuedInvitations 2, auditEntriesWritten 2,
revokedSessionRows 8, accountIdsPreserved true, activeAccountsCreated 0,
requiresActivationAndMfa true. AuditRequestId
cli-owner-conversion-e019371513f2c3dd8ab43cc2. Verifier valid true, checked 2,
lastId 2, anchor used. Worker processed 2 scope account-email. Bukti:
storage/reports/staging/manual/hosting-owner-initial-conversion-result.json.
Jangan mengulang --apply, mengganti email pemegang atau menginisialisasi jangkar.
Delapan adalah jumlah baris sesi yang diperbarui, bukan delapan perangkat unik.
Processed 2 membuktikan pemrosesan worker; waktu penerimaan inbox tidak
dilaporkan terpisah. MFA-02 kemudian dikonfirmasi berhasil untuk kedua akun;
berikutnya MFA-03 login staf kedua pemegang. UI memakai kunci manual/Salin
kunci, bukan QR. Konversi, verifier, worker dan aktivasi dilakukan pengguna; agen
hanya mencatat hasil. Backup terkini sebelum konversi belum dikonfirmasi ulang.

**Keputusan TERBARU: konversi kedua akun yang sekarang.** Pemilik secara
eksplisit memilih "Gunakan kedua akun sekarang; siapkan konversi ke SuperAdmin".
Usulan memakai email staf baru di catatan lama di bawah sudah digantikan.
Jangan meminta email pengganti, mengubah config pemegang atau mengulang
diagnosis CUSTOMER/AKTIF yang sudah diketahui. Rilis aktif tetap
20261127_131630_65b3ca3d. Nol SuperAdmin adalah hasil preflight sebelum
konversi; dua akun kini dilaporkan berhasil dikonversi dan sudah aktif.

Tool operator satu file: tools/maintenance/convert-initial-staff-owners.php.
Unggah hanya ke /home/berryl/public_html/_rylva_green_private/ di luar rilis;
--root menunjuk rilis aktif. Panduan lengkap:
docs/runbook/initial-superadmin-conversion.md; keputusan ADR-008. Backup DB dan
jangkar terkini, --check && --apply, verifier audit normal tanpa initialize,
lalu worker email. Konversi tepat dua akun dalam satu transaksi AuditLogService,
mempertahankan ID/profil/alamat, mencabut sesi/muatan/kredensial/tantangan lama,
membuat dua undangan terenkripsi dan dua audit. Aktivasi sandi baru/TOTP
masing-masing sudah dilaporkan selesai; kedua akun berhenti menjadi CUSTOMER.
Tool menolak akun berpesanan/penghapusan tertunda, SuperAdmin yang sudah ada,
audit/jangkar tidak valid atau target selain UAT yang diizinkan. Bootstrap
biasa tidak dilonggarkan. Tidak ada perubahan skema/kunci/env/cron/rilis.
Uji verify-initial-owner-conversion.cjs lulus 49 pemeriksaan pada masing-masing
MySQL/MariaDB; bootstrap normal masing-masing 28. Tool SHA-256
b932ff974310b2c136f99cf992db0cd4fb1c6bbcc7659382b590dfd2114425ef.
Sebanyak 333 sumber runtime cocok dengan paket rilis aktif; satu file akses
reviewer adalah keluaran builder, tanpa membaca kredensial/.env untuk pembandingan.
Bukti lengkap tercatat di cakupan initial-superadmin-conversion.
Konversi/worker sudah dilaporkan berhasil oleh pemilik sesuai delta di atas.
Agen tidak menjalankan operasi hosting. Aktivasi kedua pemegang sudah selesai;
berikutnya MFA-03/04. Tahap apply pada runbook telah selesai dan tidak diulang.
Google pelanggan berikutnya harus memakai CUSTOMER lain. Cron path alignment
ke 131630 dan isolasi audit produksi tetap belum terkonfirmasi/terpenuhi.

**Catatan di bawah merupakan riwayat; keputusan konversi di atas berlaku.**

**MFA-01 hosting diperiksa; benturan email pemegang:** pemilik mengirim
ACTIVE_RELEASE=20261127_131630_65b3ca3d dan --check: configurationValid true,
ownerCount 2, existingSuperAdmins 0, initialBootstrapAvailable false,
databaseChanges 0, mailSent false. Ini kini bukti eksplisit rilis 131630 aktif;
jangan lagi meminta memastikan/instalasi paket tersebut. CurrentReleaseId
diperbarui, metadata builder deployed:false tetap provenance build saja.
Sesuai kode CLI, false dengan 0 SuperAdmin berarti setidaknya satu email
owner sudah dipakai akun lain. Diagnosis berikutnya sudah memastikan keduanya
CUSTOMER AKTIF; jangan meminta ulang. Pilihan email baru kemudian digantikan
oleh konversi yang disetujui pemilik sesuai ADR-008. Tidak ada perubahan hosting
yang dilakukan agen.
File hosting-owner-staff-bootstrap-preflight.json menyimpan hasil ini.
Pointer cron sesudah pergantian rilis belum dikonfirmasi; periksa kesesuaiannya
sebelum mengandalkan cron baru. Jangan mengulang tes pelanggan yang telah lulus.

**Tiga uji keamanan sudah lulus:** pemilik menjawab "sudah semya" setelah
RESET-03 (sandi sebelum reset ditolak), reuse tautan RESET-04 (ditolak), dan
SEC-01 (akses privat setelah logout meminta login). Catat ketiganya lulus
menurut pemilik; jangan meminta ulang. Pencabutan sesi perangkat lain dan
alamat recovery belum terdaftar belum diuji manual. Bukti terpisah
hosting-owner-account-security-acceptance.json; panduan manual diperbarui.
Berikutnya MFA-01: cek rilis AKTIF dan keberadaan config/staff-bootstrap.local.json
pada hosting, lalu bin/staff-bootstrap.php --check, tanpa membuat akun/email.
Berkas owner lokal valid: tepat dua pemegang, email berbeda; tidak ikut ZIP.
Jika belum ada di hosting, file lokal config/staff-bootstrap.local.json siap
diunggah ke config PRIVAT rilis yang terbaca dari marker gateway. Jangan
menimpa file pemegang yang sudah ada atau menganggap kandidat 131630 live.
Periksa existingSuperAdmins/initialBootstrapAvailable sebelum --apply; email
owner yang sudah menjadi akun lain dapat menghalangi bootstrap. Jangan
promosikan CUSTOMER via SQL atau hapus SuperAdmin untuk mengakali guard.
Tujuan tetap dua SuperAdmin dengan autentikator, lalu login Google. User
mengoperasikan hosting sendiri; agen tidak melakukan computer-use, bootstrap
hosting atau pengiriman undangan. Script --check hanya baca, tanpa sandi/OTP
atau alamat pemegang pada keluaran. Runbook staf juga diperbarui statusnya.

**Reset sandi lulus dan prioritas autentikasi berikutnya:** pemilik melaporkan
"Lulus semua" setelah instruksi email pemulihan, simpan sandi baru, login
sandi baru dan pemberitahuan. Catat RESET-01/02 lulus menurut pemilik; jangan
mengulang happy path atau menandai tes negatif/sesi sebagai ikut lulus.
Bukti hosting-owner-password-reset-acceptance.json. Pemilik mengonfirmasi
ingin KEDUANYA: login Google dan Google Authenticator/MFA staf, lalu bertanya
apakah ada pekerjaan lain lebih dahulu. Urutan yang disiapkan: RESET-03
(sandi lama ditolak sekali), reuse tautan RESET-04 dan SEC-01 logout, lalu
MFA-01..04 dua SuperAdmin, kemudian GOOGLE-01..04 pelanggan. Semua tersimpan
di docs/testing/manual-hosting-uat.md; kasus baru belum dijalankan manual.
Pemeriksaan lokal Google: konfigurasi terisi, callback cocok, flag false,
validitas kredensial belum diuji. --check-owners lokal lulus ownerCount 2,
distinctEmails true, databaseChanges 0, networkRequestsMade 0, mailSent false.
Jangan mengaktifkan flag/membuat akun hosting tanpa tahap setup yang sesuai;
user tetap mengoperasikan hosting manual. Konfigurasi owner tidak ikut ZIP.
Sumber Google resmi menegaskan pengecualian allowlist Testing untuk scope
identitas dasar openid/email/profile; jangan mengulang klaim lama bahwa semua
login Google Testing selalu wajib test users. Lihat ralat service-setup.md.
ID rilis aktif dan durasi busy web terbaru tetap belum dikonfirmasi tambahan.

**Hasil manual terbaru dan dokumen tes:** pemilik menjawab "sudah lulus" atas
pengujian ganti email: profil berubah, pemberitahuan ke email lama diterima,
dan logout/login memakai email baru berhasil. Catat alur ini LULUS menurut
konfirmasi pemilik. Jangan meminta ulang tes daftar/verifikasi/login/ganti
email atau meminta log Brevo lama sebagai prasyarat kelulusan alur yang sudah
diterima. Penyebab insiden awal id 14 tetap tidak terkonfirmasi; jangan
mengasumsikan pesan id 14 yang akhirnya diterima.
Pemilik juga melaporkan OTP pertama <5 detik dan email kirim ulang sekitar
1 menit. Ini waktu penerimaan email, bukan bukti durasi loading web terbaru.
Pemasangan ID paket 131630 belum dikonfirmasi secara eksplisit; jangan
mengubah currentReleaseId 091648 berdasarkan asumsi atau meminta memasang
ulang sekadar melengkapi jurnal. Catat ID saat pemeriksaan rilis diperlukan.
Seluruh langkah/histori tes hosting disimpan sesuai permintaan pemilik pada
docs/testing/manual-hosting-uat.md; template jurnal ulang ada pada
docs/testing/manual-uat-session-template.md. Bukti terbaru:
storage/reports/staging/manual/hosting-owner-email-change-acceptance.json.
Langkah berikutnya RESET-01/02: logout, lupa sandi memakai EMAIL BARU AKTIF,
terima tautan pemulihan, simpan sandi baru, login, dan periksa pemberitahuan.
Reset sandi belum diuji manual. Uji negatif/sesi dan dua SuperAdmin menyusul.
Audit harian 02:15 belum diamati; batas isolasi produksi tetap belum terpenuhi.
Entri di bawah adalah kronologi historis; hasil terbaru di atas mengunggulinya.

**Perbaikan performa resend siap dipasang:** pemilik memperjelas jeda total
sekitar 30 detik setelah klik (10 detik tampilan terkunci, lalu >20 detik
pengiriman), sedangkan pengiriman pertama sekitar lima detik. UI tidak punya
timer lock sepuluh detik. Resend registrasi dan ganti email kini commit outbox
dan mengembalikan respons tanpa menunggu transport SMTP; worker cron tiap menit
yang mengirim. Pengiriman pertama tetap memakai dispatcher lama. Ini mempercepat
respons formulir, belum menjamin email tiba lebih cepat atau membuktikan penyebab
seluruh waktu hosting. Batas 60 detik, CSRF/rate limit dan transaksi tetap aktif.
149 tes HTTP pada masing-masing MariaDB/MySQL lulus. Simulasi SMTP 1.800 ms
menghasilkan respons resend sekitar 43/47 ms; worker sekitar 1.889/1.890 ms.
95 tes browser MariaDB query routing lulus, termasuk busy, klik ganda, input
pulih, cooldown; tangkapan loading/diterima mobile telah diperiksa. 17 tes
updater mock lulus, termasuk cron aktif/dijeda/gagal dibaca/tidak ada crontab.
Paket privat baru: rylva-manual-deploy-20261127_131630_65b3ca3d.zip, SHA-256
0e5fc1d60aecc1a8dbf0723c06eb0dc1e2e6bbe197b748bd8518af12beb618a2.
33 pemeriksaan instalasi/rollback paket ini lulus, terikat pada checksum tersebut.
Rilis live yang dikonfirmasi tetap 20261127_091648_d11c6766. Paket baru BELUM
dipasang menurut bukti yang ada. Dua controller berubah, 145 PHP runtime lain,
empat migrasi dan env identik terhadap parent; tidak ada migrasi DB baru.
PENTING: cron aplikasi sudah berjalan. Sebelum updater, pemilik menjeda hanya
dua job email/audit via crontab -e (# di awal baris). Updater menolak job aktif.
Sesudah sukses, buat storage/logs/cron rilis BARU dan aktifkan dua job dengan
jalur rilis BARU. Jangan biarkan cron tetap mengikat 091648 atau rilis lama lain.
Updater menjaga jangkar; jangan --initialize-anchor. Panduan lengkap dan cron
siap salin ada di storage/reports/staging/manual/update-resend-20261127_131630_65b3ca3d.txt
dan cron-20261127_131630_65b3ca3d.txt. Bukti cakupan:
coverage/auth-resend-performance-2026-11-27.md. User menguji hosting manual;
agen tidak menggunakan computer-use atau mengirim email nyata. Temuan ganti
email id 14/TERKIRIM belum selesai tanpa hasil log provider/penerimaan pemilik.

**Status outbox ganti email diterima:** screenshot phpMyAdmin pemilik
menunjukkan id 14, TERKIRIM, attempts 1, sentRecorded 1, errorCode NULL.
AuthMailOutbox menulis TERKIRIM hanya sesudah transport->send kembali sukses;
ini bukti penyerahan SMTP, belum bukti Inbox/penerimaan akhir. Jangan meminta
mengulang query/worker atau menyebut fitur belum diimplementasikan.
Langkah berikutnya: pemilik memeriksa email tujuan BARU dan log Brevo melalui
Transactional > Logs, filter recipient atau message ID auth-14@rylvagreen.biz.id.
Minta hanya status/jenis kegagalan, tanpa alamat/kode/isi preview email.
Delivered/provider filtering/bounce/blocked belum diketahui; jangan menebak
penyebab. Temuan loading resend sekitar 30 detik tetap terbuka, terpisah dari
cooldown 60 detik. Kueri diagnostik retryDue diperjelas agar hanya bernilai 1
untuk status yang masih dapat diproses dan sudah jatuh tempo; screenshot lama
bernilai 1 karena hanya membandingkan waktu, bukan bukti retry setelah TERKIRIM.
Sumber resmi interpretasi provider:
https://help.brevo.com/hc/en-us/articles/360021533839-Manage-your-transactional-logs-and-email-previews
https://help.brevo.com/hc/en-us/articles/35699922048146-View-and-export-your-event-logs
Tidak ada perubahan runtime/paket/hosting pada pemeriksaan ini.

**UAT autentikasi nyata:** pemilik melaporkan email registrasi diterima,
verifikasi berhasil, dan berhasil login. Jangan meminta mengulang tiga tes ini.
Dua temuan masih terbuka: resend registrasi menampilkan loading sekitar 30
detik sebelum berhasil; OTP ganti email dari pengaturan belum diterima.
Bukti hosting-owner-auth-uat.json. Ganti email sudah diimplementasikan melalui
/me/email, /me/email/verify dan /me/email/resend; bukan pekerjaan masa depan.
Kode dikirim ke alamat BARU; email lama tetap aktif sampai verifikasi.
Penyebab dua temuan belum terbukti. Dispatcher memiliki jalur pengiriman
sinkron jika fastcgi_finish_request tidak tersedia, tetapi kondisi PHP web
hosting belum diketahui; jangan menyatakan ini penyebab pasti. Cooldown resend
60 detik berbeda dari loading permintaan. Tidak ada perubahan runtime/paket.
Pertanyaan async menunggu pesan UI, pemeriksaan Inbox/Spam email baru dan waktu
tunggu >=2 menit. SQL hanya-baca untuk status lima outbox ganti email terbaru:
deploy/hosting-self-service/check-email-change-delivery.sql; schema eksplisit,
tanpa alamat, kode, muatan, atau error provider mentah. Butuh hasil pemilik
untuk menentukan apakah gagal sebelum antrean, retry SMTP, atau penerimaan.

**Hasil log cron email diterima:** setelah panduan crontab/nano dan permintaan
tail log, pemilik mengirim {"processed":0,"scope":"account-email"}.
Catat sebagai keluaran worker yang diamati dalam konteks pemeriksaan cron,
bukan bukti SMTP AUTH atau penerimaan email. Bukti hosting-owner-cron-email.json.
Eksekusi cron audit harian 02:15 WIB belum diamati; tes manual audit sudah lulus.
Berikutnya uji daftar dengan alamat milik pemilik yang belum terdaftar, terima
email/kode di Inbox atau Spam, verifikasi di situs lalu login. Jangan meminta
sandi, kode atau tautan reset lengkap. Jangan mengulang instalasi/cron probe.

**Worker rilis baru lulus menurut output pemilik:** pada
2026-11-27 19:23:05 WIB (+0700), audit-chain-verify menghasilkan valid true,
checked 0, lastId NULL, anchor used. notification-retry menghasilkan
processed 0, scope account-email. Bukti hosting-owner-worker-check.json.
Jangkar rilis 20261127_091648_d11c6766 dapat dibaca dan diverifikasi; jangan
minta mengulang tes manual, installer, migrasi atau inisialisasi jangkar.
processed 0 belum membuktikan SMTP AUTH/penerimaan. Berikutnya pemilik memasang
dua job via crontab -e tanpa menghapus jadwal lain: email tiap menit, audit
harian 02:15 WIB. Konfigurasi konkret disiapkan di
storage/reports/staging/manual/cron-20261127_091648_d11c6766.txt, dengan log
privat di storage/logs/cron rilis tersebut. Cron otomatis belum terkonfirmasi;
verifikasi log email setelah 1–2 menit, lalu UAT daftar/verifikasi/login.
Job mengikat ID rilis; sebelum pembaruan mendatang, hentikan/perbarui job lama
bersama pemindahan jangkar. Log saja belum menjadi layanan peringatan otomatis.

**Konfirmasi pemilik terbaru:** setelah instruksi memasang paket UI
20261127_091648_d11c6766 dan memeriksa tampilan, pemilik menjawab "sudah".
Catat rilis tersebut sebagai selesai diperbarui menurut pemilik; output
terminal rinci dan hasil tiap pemeriksaan UI belum dilampirkan. Bukti terpisah
hosting-owner-ui-update.json. Jangan meminta instalasi, migrasi atau
inisialisasi jangkar ulang. Catatan pemasangan lama di bawah adalah riwayat.
Tes manual worker dan zona waktu yang diminta pada tahap ini kemudian lulus,
sesuai delta worker di atas. Cron otomatis, registrasi/verifikasi/login/reset
email nyata masih menunggu hasil pemilik.
Tidak ada operasi remote oleh agen; hosting tetap diuji manual oleh pemilik.

**Riwayat persiapan UI sebelum konfirmasi di atas:** pemilik melaporkan beranda/login hosting sudah
tampil tanpa error, tetapi badge keranjang muncul 2 sebelum memilih produk,
badge stok mobile turun, foto autentikasi menyisakan strip bawah dan kurang HD.
Keempatnya diperbaiki lokal dan diuji; saat catatan persiapan ini dibuat,
pemasangan hosting masih menunggu pemilik.
Paket baru `rylva-manual-deploy-20261127_091648_d11c6766.zip`, SHA-256
`7c83b05dc2233c2b8478509736d975abf75fce8cdda420e713845b2480764519`,
di storage/reports/staging/manual. Rilis yang live menurut bukti pemilik tetap
20261127_062701_339ab190. Jangan menganggap build baru sudah dipasang.
33 pemeriksaan paket lulus; 39 UI cart/stok, 11 artwork/layout auth, regresi cart
19 kelompok/49 skenario dan kartu delapan viewport juga lulus. UI updater diuji
dalam 13 kasus mock tanpa jaringan. 146 PHP runtime lama/4 migrasi/env identik;
tidak ada migrasi DB baru. User menguji hosting manual: jangan computer-use.
Berikan upload/ekstrak ZIP privat dan satu perintah:
bash rylva-deploy-20261127_091648_d11c6766/update-existing-uat.sh /home/berryl/public_html 20261127_062701_339ab190
dari _rylva_green_private, atau pakai path absolut script tersebut.
Updater menjaga HTTP 503 selama pemasangan, mencadangkan lalu menyalin jangkar
lama dan verifikasi normal; tidak --initialize-anchor. Harapan akhir
ANCHOR_PRESERVED=OK dan UPDATE_UI=OK. Jika gagal, simpan output/tahap dan jangan
ulang installer. Tampilan hosting baru, cron dan UAT login/email masih pending.
Lihat coverage/hosting-ui-corrections-2026-11-27.md. Foto baru berupa rekonstruksi
built-in imagegen; sumber asli tetap ada dan prompt/provenance tersimpan.

**Rilis sudah dipasang pemilik:** terminal menampilkan Rilis terpasang
20261127_062701_339ab190; backup publik berada pada
/home/berryl/public_html/_rylva_green_private/manual-backups/20261127_062701_339ab190.
Inisialisasi jangkar menghasilkan valid true, checked 0, lastId NULL, anchor
absent; verifikasi normal sesudahnya valid true, checked 0, anchor used.
Pemilik sudah berada di folder releases/20261127_062701_339ab190. Bukti
hosting-owner-installation.json. Jangan minta mengulang installer atau
--initialize-anchor. Jangan menganggap rilis masih belum dipasang.
Pemasangan dilakukan pemilik secara manual; agentRemoteOperations tetap 0.
package.json deployed:false adalah provenance builder, bukan status terkini
hosting. Pemeriksaan HTTP/PHP-FPM dan tampilan beranda belum dikirim; itu tahap
berikutnya. Cron terjadwal, UAT login/MFA dan AUTH email juga belum dilaporkan.
Profil tetap shared-account-uat dengan productionAuditIsolation false.
Backup publik installer mencadangkan gateway maintenance; rollback file bukan
restore DB dan jangan mengembalikan gateway aplikasi lama sesudah migrasi 0005.

**Pemeriksaan PHP hosting sudah lulus:** screenshot terminal pemilik menjalankan
check-uat-audit dari payload paket 20261127_062701_339ab190 dengan env payload.
JSON: shared-account-uat, readOnly true, valid true, checked 0, lastId/reason/
brokenAtId NULL, anchor absent, productionAuditIsolation false. Find pada
_rylva_green_private/releases untuk chain-anchor.json tidak menghasilkan baris.
Ini hasil pencarian pada folder rilis, bukan klaim seluruh filesystem bebas jangkar.
Bukti hosting-php-owner-check.json. Jangan minta mengulang pemeriksaan PHP.
Langkah berikutnya: installer paket dengan target /home/berryl/public_html,
lalu pada rilis baru audit-chain-verify.php --initialize-anchor sekali dan
audit-chain-verify.php normal (harapan valid true, anchor used). Berikan perintah
berantai && supaya berhenti pada error. Inisialisasi pertama didukung inventaris
audit kosong, backup yang dilaporkan dan tidak ditemukannya jangkar rilis lama.
Jangan inisialisasi ulang jika ternyata ada jangkar; tool juga menolaknya.
Aktivasi, inisialisasi dan verifikasi normal belum dilaporkan selesai. Agen
tidak menjalankan perintah hosting; active-release lokal/remote belum diganti.

**Postflight hosting telah diterima:** screenshot pemilik menunjukkan M0002
PRESENT 4/4, M0003 1/1, M0004 9/9, M0005 5/5. Semua enam jumlahMasalah stok
tetap 0; auditEntries 0, firstAuditId/lastAuditId/lastAuditHash NULL. Tiga trigger,
procedure audit_append dan view vw_log_audit memakai berryl_rylva_green@localhost;
procedure/view SQL SECURITY DEFINER. Bukti `hosting-postflight-owner.json` di
storage/reports/staging/manual. Jangan minta mengulang migrasi atau preflight.
Pemilik sudah menerapkan SQL secara manual; agen tidak mengeksekusi SQL hosting.
Backup export dan HTTP 503 sebelumnya dikonfirmasi. Rilis PHP baru belum
diaktifkan. Langkah berikutnya: dari folder ZIP UAT yang diekstrak, jalankan
payload/private/tools/maintenance/check-uat-audit.php memakai env payload untuk
memastikan PDO PHP benar-benar membaca DB dan rantai kosong valid. Inventaris
jangkar lama di folder releases sebelum inisialisasi baseline pertama; jangan
membuat ulang jangkar lama/hilang secara otomatis. Aktivasi installer dan cron
menunggu hasil pemeriksaan PHP/jangkar tersebut.

**Status terakhir:** pemilik melaporkan backup sudah diekspor dan mengonfirmasi
maintenance URL menghasilkan HTTP 503. File export/restore belum diperiksa
agen; jangan mengklaim latihan restore hosting telah dilakukan. Tahap berikutnya
migrasi 0003, 0004, 0005 satu per satu, lalu preflight r2, tetap HTTP 503.
Paket SQL mandiri `storage/reports/staging/manual/uat-migrations-20261127_062701_339ab190-r1.zip`
SHA-256 `4ffd4168f75481bcdf7d381bf7152fcd3e65cf1acb62470e991df20b9f33eae5`.
Berisi tiga SQL bertarget schema eksplisit, preflight r2 dan README, tanpa rahasia.
`UatMigrationPlan` memastikan penambahan schema adalah satu-satunya perubahan
SQL dibanding sumber asli. Uji lokal terbaru 49 pemeriksaan per engine lulus;
ketiga turunan migrasi dijalankan dengan information_schema aktif dan akun
schema sendiri, lalu hash v2 diverifikasi. Generator hanya bekerja offline.
Belum ada laporan SQL migrasi baru dijalankan pada hosting. Jangan mengulang
0002 atau membuka gateway lama setelah 0005. Installer/aktivasi/jangkar/cron
ditangani setelah hasil postflight diterima. ZIP aplikasi tidak berubah.

**Preflight hosting sudah diterima melalui screenshot pemilik:** M0002 PRESENT
(4/4), M0003 MISSING (0/1), M0004 MISSING (0/9), M0005 MISSING (0/5).
Seluruh enam jumlahMasalah stok bernilai 0. Tiga trigger audit lama memakai
berryl_rylva_green@localhost. Audit kosong: auditEntries 0, lastAuditId NULL,
lastAuditHash NULL. Bukti ringkas `storage/reports/staging/manual/hosting-preflight-owner.json`.
Jangan minta ulang inventaris ini atau menganggap riwayat audit berisi baris.
Langkah berikutnya: pemilik menyiapkan ZIP UAT di folder privat, mencadangkan
gateway lama, memasang gateway maintenance HTTP 503, lalu export backup final
struktur/data/trigger/routine dan menyimpannya privat. Export dan HTTP 503 kini
telah dikonfirmasi pemilik; belum ada migrasi aplikasi/aktivasi baru. Sesudahnya
terapkan hanya 0003, 0004, 0005 dengan target schema eksplisit, bukan 0002.
Pastikan petunjuk SQL hosting tidak kembali bergantung pada konteks USE dari UI.

**Koreksi preflight #1109:** pemilik mendapat Unknown table stok_varian_produk
in information_schema. Error direproduksi lokal saat kueri stok tanpa schema
dijalankan dengan information_schema aktif. Preflight sumber kini revisi 2:
semua tabel bisnis dan filter metadata menunjuk schema eksplisit, tidak lagi
bergantung pada USE/DATABASE() kecuali nilai diagnostik activeDatabase.
Uji UAT terbaru masing-masing 48 pemeriksaan lulus, termasuk lima SELECT
terpisah pada koneksi baru dengan information_schema aktif. Gunakan SQL mandiri
`preflight-hosting-uat-20261127_062701_339ab190-r2.sql`; berkas/ZIP lama tidak
ditimpa. Gunakan r2 juga untuk pemeriksaan ulang sesudah migrasi. ZIP aplikasi
tetap sama dan belum diaktifkan; SQL preflight di dalam ZIP lama adalah r1.
Inventaris hosting masih menunggu hasil pengulangan; jangan menyimpulkan tabel
bisnis hilang atau menjalankan migrasi hanya dari error konteks tersebut.

**Arahan paling baru: anggap bantuan Nginx dan akun/definer audit ditolak.**
Pemilik sudah melaporkan lima hasil probe hosting semuanya OK. Jangan minta
mengulang probe dasar. Tahap berikutnya inventaris hanya-baca melalui
`deploy/hosting-self-service/preflight-hosting-uat.sql`, lalu rencana backup/
maintenance/migrasi sesuai hasil. Lihat ADR-007. Profil paket manual UAT dibuat
dengan `--profile=shared-account-uat`; default builder tetap isolasi audit.
Uji lokal UAT lanjutan masing-masing 42 pemeriksaan lulus pada MySQL/MariaDB.
Belum ada hasil preflight aplikasi hosting dan belum ada migrasi/aktivasi baru.
Paket UAT terbaru: `rylva-manual-deploy-20261127_062701_339ab190.zip` di
`storage/reports/staging/manual/`, SHA-256
`5808dbf23ed745f637d38ad7177d4587fb32ecaa65f0066c874006232311e4f2`.
Tes instalasi/rollback lokal 32 lulus dan terikat checksum paket; routing query,
akses peninjau dan HTTP 503 maintenance diperiksa. SQL mandiri hanya-baca:
`preflight-hosting-uat-20261127_062701_339ab190.sql`. Pemilik berikutnya menjalankan
ini lewat tab SQL phpMyAdmin, lalu kirim status 0002–0005, jumlahMasalah stok
dan auditEntries. Jangan mengulang probe dasar, migrasi atau mengaktifkan situs
sebelum inventaris/backup/rencana maintenance ditinjau. Lihat
[cakupan paket UAT](coverage/hosting-shared-account-uat-2026-11-27.md).
Lanjutkan persiapan demo/UAT melalui routing query dan uji kemampuan akun DB
pemilik sendiri. Guru belum benar-benar memberikan penolakan; ini asumsi kerja
yang diminta pemilik. Jangan mengirim pesan atau memakai computer-use.
`deploy/hosting-self-service/README.id.md` menjelaskan probe SQL terisolasi dan
cleanup untuk diimpor pemilik melalui phpMyAdmin. Uji lokal pada akun dengan
hak schema tanpa SUPER/GRANT OPTION lulus 15 pemeriksaan per engine, MySQL dan
MariaDB, termasuk rollback, hash, kegagalan parsial dan cleanup berulang.
Hasil probe dasar hosting sudah diterima dan lulus. Tunggu inventaris migrasi
sebelum aktivasi UAT; jangan mengaktifkan ZIP lama atau melewati migrasi audit.
Artefak final: `storage/reports/staging/manual/rylva-tes-db-mandiri-c2f7151c-v2.zip`
dan dua SQL mandiri dengan akhiran `-c2f7151c-v2.sql`. Tempel SQL pada tab SQL
phpMyAdmin agar hasil SELECT terlihat; jangan mengandalkan ringkasan Import.
Gate privilege produksi dan persyaratan isolasi ADR-006 tidak dilonggarkan.
Paket aplikasi lama tetap utuh; instruksi meminta bantuan guru di bawah adalah
riwayat sebelum asumsi baru ini, bukan langkah yang harus diulang.

Pemilik kini menguji hosting sendiri dan meminta tidak memakai computer-use.
Arahkan perintah manual dan nilai hasil yang dikirim. Lihat
[bukti kemampuan panel](coverage/hosting-panel-capabilities-2026-11-27.md):
PHP CLI 8.2.33/ekstensi tersedia, sudo ditolak, DB memiliki DDL/DML/routine/
trigger/view di schema proyek dengan seluruh grantability NO; global terlihat
USAGE. Tes cron nyata lulus INSTALL/EXECUTION/CLEANUP. Enam tujuan HTTPS dan
SMTP Brevo STARTTLS TLS 1.3/Verification OK juga lulus tanpa AUTH/email.
Jangan meminta guru memasang ulang PHP/cron atau membuka egress yang lulus.
Isolasi kode verifier/jangkar dari user web belum terbukti. Belum ada deployment/
migrasi baru; pemilik hanya mengunggah dan menjalankan helper uji cron.

Arahan terbaru pemilik: admin hosting adalah guru. Mintakan seluruh dukungan
server yang memang memerlukan admin; instalasi/migrasi/environment/cron proyek
akan dikerjakan sendiri. Nginx bukan satu-satunya kemungkinan: definer/grant/
ACCOUNT LOCK dan user/ACL OS perlu dikonfirmasi sesuai hak panel. Kit terbaru:
`storage/reports/staging/manual/rylva-guru-hasil-tes-20261127_022341_216d7855.zip`
dan `pesan-guru-hasil-tes-20261127_022341_216d7855.txt`. Kit ini menggantikan draft
server luas dan Nginx-only sebelum tes. Minta hanya bagian admin Nginx/audit;
instalasi/migrasi biasa/environment/cron/UAT ditangani sendiri. ZIP aplikasi
tetap sama; belum ada pesan dikirim.

Pemilik kemudian meminta paket hosting. [Batch hosting](coverage/hosting-batch-2026-11-27.md)
rilis `20261127_022341_216d7855` tersedia: ZIP aplikasi privat dan kit admin tanpa
rahasia, termasuk pesan siap kirim. Tes instalasi/rollback lokal 27 lulus;
tidak ada upload, SQL hosting, pesan admin atau aktivasi. Akun runtime paket
masih dari konfigurasi lama dan harus diubah ke akun baru saat maintenance
sebelum membuka trafik. Jangan menganggap pembangunan paket sebagai deployment.

[penguatan audit M1](coverage/audit-hardening-m1-2026-11-27.md) menambahkan migrasi
0005, hash v2 yang mencakup alasan/request ID, gateway append dengan definer
INSERT-only, view pembaca serta generator/pemeriksa privilege. Rantai lama dan
jangkar dipertahankan sebagai versi 1; batas formula historis tidak hilang secara
retroaktif. Cron memerlukan inisialisasi jangkar eksplisit, menolak jangkar
hilang/rusak dan memakai lock proses. Akun verifier read-only tetap melaporkan
rantai rusak sebagai exit 2. Baca [ADR-006](adr/ADR-006-versioned-audit-and-definer-gateway.md)
dan [runbook cutover](runbook/audit-hardening-and-cutover.md).
Migrasi/grant/cron baru hanya diuji lokal, belum hosting. Kode baru memerlukan
procedure/view 0005; cutover kode/skema/grant harus satu batch maintenance.
MariaDB lokal memiliki grant PUBLIC bawaan pada test/test_% yang kini dicabut
oleh startup setelah port/datadir milik workspace terverifikasi. Gate privilege
tetap menolak grant warisan; jangan melonggarkannya agar tes lulus.

**Delta 26 November:**
[pembaca audit dan perbaikan setup](coverage/audit-reader-and-design-setup-m1.md)
melanjutkan review di bawah. Audit Log sudah memakai backend dengan isolasi
aktivitas Admin dan pencatatan tiap akses; autentikasi staf masuk rantai audit.
Impeccable terpasang di `.agents/skills/impeccable`, hook Codex tersedia, doctor
tidak menemukan issue setup. Pemilik menyetujui DESIGN.md sebagai peta ringkas;
naskah utuh tetap normatif di `.impeccable/design-full.md`.

[review akun/audit/stok](coverage/account-lifecycle-and-stock-review-2026-11-26.md)
merangkum kode dan bukti terbaru. UI akun staf sekarang memakai API, reset MFA
SuperAdmin dua akun dan pengajuan/anonimisasi pelanggan tersedia lokal. Fondasi
`StockLedgerService` sudah diuji dengan konkurensi pada MySQL/MariaDB. Migrasi
0003 (pengajuan pelanggan) dan 0004 (penguat stok) baru diterapkan pada skema uji,
belum hosting. Counter varian adalah jumlah lintas lokasi; counter produk
mengagregasi semua variannya; saldo buku besar adalah saldo per lokasi.
Pemilik menyetujui dua pemegang akun: pemilik sebagai pengaju dengan bukti sandi
dan email, SuperAdmin lain sebagai penyetuju; lihat
[ADR-005](adr/ADR-005-two-owner-superadmin-recovery.md).
Catatan lama "audit/manajemen staf/penghapusan belum tersedia" di bagian bawah
adalah snapshot historis. Cakupan audit produksi, UAT provider, cron, retensi
otomatis dan alur bisnis M2–M8 tetap terbuka. Tidak ada deployment baru.

**Kondisi utama:** UI sudah luas dan fondasi akun sudah berjalan, tetapi
proyek belum menjadi toko dengan transaksi end-to-end yang siap produksi.
Pisahkan tiga keadaan: UI pratinjau, backend yang diuji lokal, dan rilis yang
benar-benar dipasang di hosting. Jangan menganggap semua file PHP berisi
implementasi; banyak modul bisnis masih scaffold.

## 1. Baca sebelum bekerja

Urutan sumber konteks yang dianjurkan:

1. Instruksi pengguna/AGENTS yang berlaku, `PRODUCT.md`, dan `DESIGN.md`.
2. `docs/specifications/spesifikasi-proyek-v2.6.md`: baseline v2.6 Final.
3. `docs/implementation-backlog.md` dan `docs/implementation-schedule.md`.
4. `docs/coverage/backend-account-access-m1.md` serta `backend-security-m1.md`.
5. `docs/architecture/google-oidc.md`, `midtrans-sandbox.md`, dan
   `integration-contracts.md` untuk integrasi terkait.
6. Dokumen `docs/coverage/` dan `docs/design/surfaces/` untuk halaman yang disentuh.

Dokumen lama tetap menyimpan riwayat. Pernyataan seperti “controller masih
scaffold” atau “naskah legal pratinjau” pada catatan lama tidak otomatis menjadi
status terbaru. Cocokkan dengan pembaruan bertanggal, kode, serta laporan aktual.
Spesifikasi berisi gambar base64 pada beberapa baris yang sangat panjang;
gunakan pencarian/rentang kecil dan hindari mencetak seluruh berkas.

Git saat snapshot: branch `codex/backend-m0-ci`, HEAD `88cde2a`.
**Banyak perubahan penting masih modified/untracked dan belum di-commit.**
Checkout HEAD saja tidak memuat seluruh implementasi yang dijelaskan di sini.
Periksa `git status` dan baca working tree. Jangan reset, clean, stash,
menimpa, atau memformat ulang pekerjaan pengguna tanpa kebutuhan yang jelas.

## 2. Produk dan keputusan pemilik

RylVa Green menjual tanaman hias, florist/buket kustom, dan perlengkapan
berkebun. Peran aplikasi: CUSTOMER, ADMIN, SUPERADMIN. Akun belanja pelanggan
terpisah dari akun staf; staf wajib MFA dan tidak memakai login Google.

- Stack tetap PHP Native tanpa framework backend, HTML/CSS/JavaScript, PDO,
  dan MySQL/InnoDB. Jangan mengganti framework atau struktur proyek.
- Bahasa Indonesia; rupiah berupa integer, bukan float. Waktu disimpan UTC
  dan ditampilkan sesuai kebutuhan pengguna dalam WIB.
- Pembayaran pengembangan: **Midtrans Sandbox**, produksi tetap nonaktif.
- Pengiriman pengembangan: **mock lokal Rp0**. Jangan memanggil API ongkir
  berbayar atau menganggap tarif/area simulasi sebagai layanan nyata.
- Mitra Florist berfungsi sebagai informasi kerja sama dan kontak; tidak ada
  aturan program atau marketplace mitra baru yang boleh dikarang.
- Kebijakan publik telah dikonfirmasi final oleh pemilik; versi persetujuan
  aktif `2026-10-18`. Gunakan `PolicyRelease`, bukan tanggal buatan sendiri.
- Pemilik meminta perubahan baru **dikumpulkan untuk satu batch deployment**.
  Jangan membangun/mengunggah paket atau menerapkan rilis hanya karena key
  telah diisi. Commit/push/publikasi/deployment mengikuti permintaan pemilik.

Dua ADR yang mengikat:

- **ADR-003:** login pelanggan 20 kegagalan/IP dan 5/akun per 15 menit.
  Batas staf RL-02 tetap tersendiri. Jangan mengembalikan konflik angka lama.
- **ADR-004:** atas pilihan pemilik, email pemulihan yang tidak terdaftar
  menghasilkan `422 EMAIL_NOT_REGISTERED`, dengan UI konfirmasi dan jalan
  kembali yang memulihkan input. Ini pengecualian yang disengaja terhadap
  respons generik baseline; jangan mengubahnya diam-diam.

## 3. Stack dan susunan kode

| Area | Tanggung jawab |
| --- | --- |
| `public/` | Document root; `index.php`, halaman HTML, aset, robots/sitemap. |
| `public/pages/{public,customer,auth,staff,superadmin}/` | Halaman menurut audiens. |
| `public/assets/{css,js}/shared/` | Token, komponen dan utilitas bersama. |
| `public/assets/{css,js}/storefront/` | Storefront, akun dan autentikasi pelanggan. |
| `public/assets/{css,js}/staff/` | Modul staf menurut tanggung jawab. |
| `src/Http/` | Request, Kernel/router, Response, error responder, controller. |
| `src/Domain/` | Layanan bisnis; Accounts sudah berisi layanan nyata, banyak domain lain belum. |
| `src/Infrastructure/` | Database, security, email, CAPTCHA, identitas, payment/courier adapter. |
| `src/Config/`, `config/` | Konfigurasi runtime, routes, parameter, kebijakan dan registry. |
| `database/` | SQL baseline, migrasi bernomor dan dukungan pengujian. |
| `bin/` | CLI/cron; tidak disajikan ke browser. Sebagian cron bisnis masih scaffold. |
| `tools/preview/`, `tools/testing/`, `tools/maintenance/` | Pratinjau, pengujian, pemeriksaan dan pengemasan. |
| `tests/fixtures/` | Provider/CAPTCHA/email sintetis dan server pengujian terisolasi. |
| `storage/` | Cache, log, laporan, backup dan upload privat; bukan aset publik. |
| `templates/` | Struktur template yang dipertahankan; bukan bukti bahwa setiap modul telah aktif. |

Runtime minimum **PHP 8.2**, sudah diperiksa pada PHP 8.2.36. Autoload PSR-4:
`RylvaGreen\\` ke `src/`. Composer memuat PHPMailer, sodium_compat, dan
`firebase/php-jwt` yang terkunci pada **7.2.2**. Ekstensi mencakup PDO,
mbstring, JSON, OpenSSL dan driver database yang sesuai. Hosting tidak perlu
menjalankan Node/Docker untuk melayani paket PHP yang sudah memuat vendor/aset.

Alur backend: `public/index.php` → `src/Bootstrap.php` → `AppConfig`/autoload →
`Request` → `Kernel` dengan `config/routes.php` → controller → layanan domain →
infrastruktur/PDO → `Response`. Routing masih sederhana dan eksplisit;
jangan mengasumsikan ada container/framework atau seluruh middleware sudah
terpasang. Lihat implementasi yang benar-benar dipanggil controller.

`AppConfig` membaca `.env` sekali; environment proses memiliki prioritas.
PDO menggunakan prepared statements dengan emulasi dimatikan, utf8mb4,
exception mode, dan timezone database UTC. `TransactionManager` menangani
commit/rollback; layanan harus menjaga batas transaksi dan row lock.
Error JSON memakai code/message/request ID yang aman, tanpa trace/kredensial.

## 4. Desain dan frontend

Gunakan fondasi `DESIGN.md`: **Poppins**, hijau botani dan krem; shell sage
`#4D725C`, primary `#375534`, ink `#0F2A1D`, background `#FBF7F4`.
Pakai token dan komponen existing, bukan membuat identitas baru. Header,
footer, navigasi, serta area di luar target harus dipertahankan.

Ada **54 HTML aktif** menurut direktori: public 21, customer 8, auth 6,
staff 13, superadmin 6. Enam auth mencakup login staf; pengelompokan bisnis
lain sering menyebut 34 halaman pelanggan/publik/auth dan 20 halaman staf.

- **Publik:** home, katalog, kategori, detail produk, daftar/detail perawatan,
  koleksi baru, promo spesial, mitra florist, tentang, kontak, FAQ, cara memesan,
  pengiriman, pembatalan/refund, syarat, privasi, 403/404/500/maintenance.
- **Pelanggan:** akun, wishlist, kustomisasi buket, keranjang, checkout,
  pembayaran, daftar dan detail pesanan.
- **Staf/SuperAdmin:** dashboard, produk/kategori/atribut, bahan/persediaan,
  produksi, antrean pesanan, pelanggan, kalender tutup, laporan, notifikasi,
  dukungan/profil/status, akun staf, parameter, persetujuan, rekonsiliasi,
  audit dan laporan keuangan. Mayoritas operasi bisnisnya masih pratinjau.

Perubahan UI yang perlu dipertahankan:

- Error publik memakai ilustrasi botani pengguna. 404 tanpa angka di gambar,
  pot tanaman dipusatkan; setiap error memiliki penjelasan dan jalan pemulihan.
- Daftar panduan perawatan memakai dua kartu tanaman per baris pada desktop
  secara konsisten; CTA bantuan dipusatkan. Detail panduan memakai konteks
  daftar/filter yang relevan.
- OTP enam digit diperiksa otomatis, tanpa tombol verifikasi utama; resend
  berupa tindakan teks dengan countdown. Salah kode tetap bisa diperbaiki,
  pesan tidak duplikat, fokus/judul tidak diberi bingkai yang mengganggu.
- Ikon mata mengikuti kondisi sandi, logo Google tidak gepeng dan menyatu,
  kartu hasil/reset lebih ringkas, logout memiliki jalan login yang benar.
- Email verifikasi/pemulihan/keamanan memakai template merek, CTA dan fallback
  tautan bila relevan. Tampilan chip salin kode pada aplikasi email bergantung
  pada klien email; bukan widget yang dikendalikan website.
- SEO/share metadata untuk 54 HTML: title, description, canonical, OG/Twitter,
  gambar berbagi 1200×630. Metadata dinamis disediakan pada HTML awal, bukan
  hanya JavaScript; akun/staf/error tetap noindex. Harga/stok/rating produksi
  dan klaim bisnis yang belum terverifikasi tidak dikarang.

Pemisahan data penting:

- `data-backend-enabled="true"` memilih adapter server. `RylvaBackend`
  menangani fetch, CSRF, timeout dan kanal. Kanal staf mempunyai konfigurasi
  serta cache CSRF sendiri. Kegagalan server tidak boleh jatuh ke simulasi.
- `customer-auth-adapter.js` dan `account-adapter.js` terhubung ke backend.
- Repository `*-preview-*`, `google-flow-preview.js` dan publishing preview
  adalah fixture desain; tidak membuktikan akun/transaksi/stok produksi.
- Workbench lokal `/__preview/access-catalog` meninjau akses staf, akun
  lanjutan, Google dan publishing katalog. Google preview berbeda dari
  `google-auth.js`, yang menangani alur server nyata.
- Katalog/detail produk/keranjang/checkout/pesanan masih banyak memakai data
  contoh. Jangan menganggap DOM, localStorage atau badge UI sebagai otorisasi
  maupun sumber harga/stok yang sah.

## 5. Backend akun yang sudah tersedia

### Pelanggan

`CustomerAuthService`, `EmailChallengeService`, `AuthController` dan factory
menangani registrasi, login/logout, verifikasi, resend, lupa/reset sandi.
Profil dan sesi melalui `ProfileAndAddressController`. Password di-hash
dengan Argon2id; fallback bcrypt memakai prahash SHA-384. Ada kebijakan
password dan pemeriksa HIBP k-anonymity yang dapat diganti fixture pengujian.

Sesi disimpan di database; pelanggan dan staf memakai cookie berbeda,
Secure/HttpOnly, SameSite sesuai kanal, regenerasi SID dan pencabutan sesi.
CSRF memeriksa sesi dan origin. Rate limit memakai database dan IP resolver
yang tidak mempercayai X-Forwarded-For dari klien biasa.

`CustomerAddressService`: tambah/ubah, alamat utama, hapus lunak, maksimum lima
alamat aktif, ownership dan revisi `versi_profil` diperiksa dalam transaksi.
Alamat manual tidak memerlukan Maps berbayar; snapshot pesanan lama tidak
ditulis ulang. Konflik versi mengembalikan jalur pemulihan.

`CustomerEmailChangeService`: reautentikasi, OTP email baru, cooldown/limit,
lima kesalahan, batas waktu, N-17 ke email lama dan revokasi sesi lainnya.
Email lama tetap berlaku sebelum pembuktian selesai. Status delivery
queued/delivered/retrying/failed dibedakan; antrean tidak diklaim sebagai
email telah diterima. Penghapusan/anonimisasi akun belum terhubung penuh.

### Staf dan bootstrap

Password staf hanya menghasilkan sesi pending MFA. `StaffMfaService`
memvalidasi TOTP dengan counter anti-replay. SuperAdmin dapat memakai satu
dari sepuluh backup code berentropi 80 bit; database hanya menyimpan hash dan
mengonsumsinya secara atomik. Admin tidak memperoleh jalan ini.

`StaffEnrollmentService`: SuperAdmin yang sudah MFA dan membuktikan sandi
saat ini dapat mengundang **Admin**, tanpa sandi awal. Undangan HMAC 24 jam,
password/MFA baru ditetapkan melalui enrollment, secret MFA terenkripsi,
aktivasi tidak otomatis login. Endpoint Admin tidak dapat menaikkan peran.

`bin/staff-bootstrap.php`: CLI awal tepat dua SuperAdmin bernama, lock per
database, transaksi atomik, undangan terenkripsi dan tanpa sandi bawaan.
Mode default `--check` membaca kesiapan DB; `--check-owners` hanya memvalidasi
dua pemegang tanpa DB/jaringan; `--apply` mengantrekan undangan.
`--resend-pending` hanya untuk pemilik semula yang belum aktif dan tidak
mereset pemilik aktif. Setelah keduanya aktif, bootstrap ditutup.

**Pemilik sudah mengisi dua nama/email berbeda dan valid** pada berkas privat.
Belum ada bootstrap pemilik atau undangan nyata yang dijalankan. Lihat
`docs/runbook/staff-bootstrap.md`. Reset MFA berpersetujuan dua pihak,
manajemen staf penuh dan audit append-only berantai masih terbuka.
`SecurityEventLogger` yang tersedia bukan pengganti audit hash-chain lengkap.

### Email dan CAPTCHA

`AuthMailOutbox` memakai `antrean_keluar` dalam transaksi yang sama dengan
perubahan akun. Body/token/subject berkode disimpan terenkripsi, pesan expired
dibatalkan, payload rahasia dibersihkan setelah terkirim. Dispatcher mencoba
pengiriman setelah commit/penutupan sesi; pada FPM sesudah respons selesai.
`bin/cron/notification-retry.php` memulihkan email akun yang tertunda; belum
mencakup seluruh katalog notifikasi bisnis N-01–N-20.

PHPMailer/SMTP dan Cloudflare Turnstile tersedia. Widget mendukung reload,
expiry, error dan ukuran sempit. Tes memakai transport/widget sintetis,
bukan mengirim email nyata atau menyelesaikan CAPTCHA manusia.

## 6. Google OIDC yang baru diimplementasikan

Controller: `src/Http/Controllers/Auth/GoogleOidcController.php`.
Provider: `src/Infrastructure/Identity/GoogleOidcClient.php`.
Layanan: `GoogleIdentityService`; UI: `storefront/google-auth.js`.

- Authorization code, state dan nonce acak, PKCE S256; state dikonsumsi sebelum
  token exchange. Client secret/verifier tidak diberikan ke browser.
- RS256 diverifikasi dengan PHP-JWT dan key publik Google yang di-cache;
  issuer, audience/azp, expiry, iat, nonce, subject dan email_verified diperiksa.
- Identitas sudah tertaut masuk ke pelanggan aktif menurut subject stabil.
  Perubahan email Google tidak mengganti email lokal.
- Akun baru wajib persetujuan versi kebijakan dan nama, lalu menjadi CUSTOMER
  aktif tanpa sandi. Input role/email browser tidak menjadi sumber identitas.
- Email cocok akun lokal **tidak ditautkan otomatis**: wajib bukti sandi atau
  kode email terikat flow/subject. Akun lokal belum terverifikasi harus
  menyelesaikan verifikasi RylVa dahulu. Identitas lain tidak ditimpa.
- OTP otomatis, retry setelah offline, CAPTCHA setelah bukti sandi salah,
  kode terkunci/resend, N-17 dan routing query diuji lokal.
- Tidak tersedia di kanal staf. `enabled` Google tetap **false**; OAuth client
  pemilik dan UAT akun Google nyata belum diuji lewat hosting.

Rute Google: POST `start`, `create`, `request-code`, `link`, `cancel`; GET
`callback`, `context`, semuanya di bawah `/auth/google/`.
Kontrak lengkap: `docs/architecture/google-oidc.md`.

## 7. Pembayaran dan kurir

`PaymentGatewayInterface` dan `CourierProviderInterface` punya kontrak/mock
yang diuji. Mock hanya development/testing; hasil bertanda simulasi dan
idempotensinya berada di memori instance, bukan ledger lintas proses.

`VendorPaymentGatewayAdapter` sekarang benar-benar berisi **Midtrans Sandbox**:
Snap create, status, refund request dan verifikasi notifikasi. Produksi ditolak.
Host HTTPS tetap, redirect tidak diikuti, respons/timeout dibatasi. Tanda
tangan diperiksa memakai **Signature Secret Key** terpisah dari Server Key;
setelah signature benar, status dibaca ulang dari API karena seluruh field
webhook tidak ditandatangani. Jangan kembali ke asumsi lama bahwa kedua key
selalu sama. Refund tidak langsung diklaim sudah diterima.

Pada 24 November, Server Key pemilik diterima API dan satu sesi Snap uji
**Rp1.000** berhasil dibuat. Tidak ada pembayaran, uang berpindah, data
pelanggan atau akses produksi. Client Key, signature provider nyata,
webhook publik dan refund provider belum tervalidasi. Token/URL pembayaran
tidak dicetak/disimpan pada laporan. Jangan membuat sesi lagi hanya untuk
mengecek kemajuan yang tidak berubah.

**Belum tersambung ke layanan pesanan/checkout/stok.** Handler aplikasi masih
memerlukan ledger intent, idempotensi lintas proses, deduplikasi event,
validasi nominal, state machine dan commit stok sebelum acknowledgment.
Kurir vendor tetap tidak aktif; tarif/area/layanan nyata belum ditetapkan.

## 8. Database dan endpoint utama

Baseline `database/schema/DB_RylVa_Green.sql` dan migrasi bernomor dipertahankan.
Struktur hosting sebelumnya dikonfirmasi pemilik: **68 tabel, 10 view,
23 trigger, 7 tabel inti** pada MariaDB 11.8.6. Delta
`database/migrations/0002_security_runtime.sql` menambahkan empat kolom runtime
pada tabel yang sudah ada: `muatan_sesi`, `counter_mfa_terakhir`,
`waktu_gagal_login_pertama`, `versi_profil`. Pemilik sudah menerapkannya.
Jangan mengimpor ulang dump awal untuk menerapkan delta.

Penambahan alamat/email/staf/Google terbaru memakai skema yang tersedia;
tidak menambah migrasi. Tabel penting: `akun_pengguna`, `sesi_login`,
`kode_verifikasi`, `batas_laju_permintaan`, `alamat_pengguna`,
`identitas_eksternal`, `antrean_keluar`, `log_peristiwa_keamanan`.
DTO JavaScript memakai camelCase, sedangkan nama SQL kanonis berbahasa
Indonesia. Ada view kompatibilitas; periksa pemetaan sebelum menulis SQL baru.

Endpoint backend didaftarkan ketika `BACKEND_ENABLED` aktif:

| Kelompok | Kontrak utama |
| --- | --- |
| `/auth/*` | Config/session, register/login/logout, verify/resend/request verification, forgot/reset context/reset. |
| `/staff/auth/*` | Config/session, login/MFA/logout, invite, enrollment-begin/enrollment-complete. |
| `/auth/google/*` | Alur OIDC dan pembuktian penautan di atas. |
| `/me` | GET snapshot dan PATCH profil. |
| `/me/password`, `/me/sessions/revoke` | Reautentikasi dan pengelolaan keamanan. |
| `/me/addresses/save`, `/me/addresses/primary`, `/me/addresses/remove` | Mutasi alamat milik pelanggan dengan expectedVersion. |
| `/me/email`, `/me/email/verify`, `/me/email/resend` | Perubahan email terverifikasi. |

Sumber otoritatif endpoint adalah `config/routes.php`, controller dan adapter
yang memanggilnya.
`/health` hanya development/testing. Tidak ada endpoint bisnis katalog,
keranjang, checkout atau pembayaran produksi yang otomatis aktif hanya
karena file controller bernama demikian sudah ada.

## 9. Konfigurasi privat dan status hosting

Jangan mencetak isi berkas berikut, memasukkannya ke Git, laporan atau aset:

- `config/.env*`, `backend.local.json`, `integrations.local.json`.
- `deployment.local.json`, `staging-review.local.json`.
- `staff-bootstrap.local.json` dan cache fixture/log sensitif.

SMTP, Turnstile, APP_KEY/SESSION_SECRET sudah terisi. Google client ID/secret
dan empat field Midtrans juga sudah terisi; ini berbeda dari bukti validitas
provider. Dua pemegang SuperAdmin sudah divalidasi tanpa menampilkan nama/email.
**Jangan meminta key yang sama lagi atau mengubah/merotasi APP_KEY sembarangan**:
MFA dan outbox lama bergantung pada kunci tersebut.

`IntegrationConfiguration` memetakan JSON lokal ke `.env` privat dan dipakai
oleh `config/integrations.php`. Produksi pembayaran dan kurir berbayar ditolak
dalam cakupan yang disetujui. `EnvironmentFile` mempertahankan karakter rahasia
tanpa interpolasi/injeksi baris. Pengisian key tidak mengaktifkan feature flag.
Public payload scanner mencakup rahasia Google, Midtrans dan kurir.

Hosting Dza: `https://rylvagreen.biz.id`, PHP 8.2, Nginx/MariaDB, akses peninjau
Basic dan noindex staging. Pemilik memiliki File Manager + Web Terminal.
SFTP/port 22 tidak tersedia. FTP biasa pernah diizinkan pemilik, tetapi jalur
pemasangan sekarang memakai ZIP privat dan installer CLI.

Admin hosting tidak mengizinkan rewrite Nginx. **Gunakan fallback query**
`/index.php?route=%2Fpages%2F...`, jangan meminta aturan rewrite yang sama lagi.
Route internal tetap logis; `StagingQueryRouting.php`, `query-routing.js`, dan
`prepare-query-routing.cjs` menyesuaikan request, redirect, HTML dan JS.

Layout server yang sudah dikonfirmasi:

```text
/home/berryl/public_html/
  rylvagreen.biz.id/          # gateway dan aset publik
  _rylva_green_private/
    releases/<releaseId>/    # src, vendor, config, HTML dan runtime privat
    manual-backups/<releaseId>/
```

Folder privat adalah saudara folder domain, bukan isi document root domain.
ZIP manual memuat rahasia runtime: jangan taruh di domain, URL publik atau Git.
Installer mempertahankan domain lain/upload/.well-known, memeriksa checksum
dan symlink, mencadangkan berkas, mengganti gateway terakhir, serta mendukung
rollback. Ia tidak mengimpor SQL, mengirim email atau memasang dependensi.

- **Rilis hosting terakhir terkonfirmasi:** `20261122_105340_9cd8b287`.
  Sumber status: `storage/reports/staging/active-release.json`.
- **ZIP lokal sebelumnya yang belum dipasang:**
  `rylva-manual-deploy-20261123_052706_59595c23.zip`. Paket ini belum memuat
  penambahan akun/staf/Google terbaru. Jangan mengklaimnya sebagai paket terkini.
- `ftp-deployment.json` adalah jurnal lama dan bukan penunjuk rilis manual aktif.
- PDO hosting sebelumnya terbukti setelah DB_HOST dikoreksi ke `127.0.0.1`.
  Remote MySQL dari komputer tidak tersedia; pemeriksaan/migrasi hosting
  dilakukan pemilik lewat phpMyAdmin/Web Terminal sesuai runbook.
- Cron hosting dan UAT terbaru belum terverifikasi. Tes lokal tidak menjadi
  bukti SMTP/CAPTCHA/Google/pembayaran nyata di hosting.

Saat deployment batch benar-benar diminta, baca
`docs/runbook/manual-file-manager-deployment.md` dan bangun rilis baru secara
berurutan: `build-staging.php` → `prepare-ftp-deployment.php` →
`build-manual-deployment.php` → uji ZIP yang sama → penerapan/verifikasi sesuai
otorisasi. Builder “prepare-ftp” sekarang juga dipakai untuk persiapan lokal,
bukan otomatis transfer. Jangan memakai ulang ID/arsip rilis lama.

## 10. Pengembangan lokal dan bukti pengujian

Node dipakai untuk server pratinjau dan alat pengembangan, bukan backend PHP. Default:

```powershell
Set-Location D:/rylva-green
node tools/preview/serve-dashboard.cjs
```

Pratinjau di `http://127.0.0.1:4178`; workbench khusus
`http://127.0.0.1:4178/__preview/access-catalog`. Periksa listener sebelum
membuka server baru. Workbench tidak disajikan oleh server PHP produksi.

PHP lokal yang dipakai untuk pemeriksaan kompatibilitas:
`D:/rylva-green/storage/cache/php-8.2.36/php.exe`. Composer lokal:
`C:/laragon/bin/composer/composer.phar`. Jalur ini spesifik workstation,
bukan persyaratan path hosting. Lihat `docs/runbook/local-foundation.md`.

Instance DB uji milik workspace: MySQL loopback **13367**, MariaDB **13368**.
Starter MySQL: `tools/testing/start-foundation-mysql.ps1`; launcher PHP:
`tools/preview/serve-php.ps1` (default port 4186, dapat diberi `-phpPath`).
Jangan reset/menghapus datadir karena proses startup lambat. Fixture memeriksa
host/port, nama skema terisolasi dan kepemilikan datadir sebelum mutasi.

Laporan terakhir yang diperiksa saat handoff berikut sudah lulus. Ini catatan
hasil yang dijalankan sebelumnya, bukan hasil run ulang pada pembuatan dokumen.

| Pemeriksaan | Hasil |
| --- | --- |
| Lint PHP | 218 berkas. |
| Auth HTTP | 145 pemeriksaan pada masing-masing MySQL/MariaDB. |
| Auth browser query | 89 pemeriksaan. |
| Bootstrap staf | 28 pemeriksaan pada masing-masing engine. |
| Google token/transport | 35 pemeriksaan, tanpa jaringan provider. |
| Google HTTP | 48 pemeriksaan pada masing-masing engine. |
| Google browser query | 18 pemeriksaan, 6 screenshot desktop/mobile. |
| Midtrans kontrak | 33 pemeriksaan transport sintetis. |
| Midtrans native Sandbox | Server Key diterima dan satu Snap session uji dibuat; belum pembayaran/webhook. |
| Konfigurasi integrasi | 24 pemeriksaan. |
| Readiness checker | 9 pemeriksaan keamanan checker. |
| Akses/katalog pratinjau | 101 pemeriksaan, 54 screenshot. |

Bukti ada di `storage/reports/` dan diabaikan Git. File utama:
`foundation/auth-http-*.json`, `foundation/auth-browser/query/tests.json`,
`foundation/staff-bootstrap-*.json`, `google-oidc-contract.json`,
`foundation/google-http-*.json`, `foundation/google-browser/tests.json`,
`midtrans-sandbox-contract.json`, `midtrans-sandbox-live.json`,
`integration-configuration.json`, `access-catalog-flows/tests.json`.
CI GitHub telah tersedia dan diperluas; perubahan terakhir belum dipush atau
dibuktikan lulus run CI remote. Snapshot CI M0 lama tidak meluluskan M1 baru.

Perintah representatif dari root, dengan DB uji aktif:

```powershell
$phpPath = 'D:/rylva-green/storage/cache/php-8.2.36/php.exe'
& $phpPath tools/testing/php-lint.php
& $phpPath tools/testing/verify-google-oidc.php
& $phpPath tools/testing/verify-midtrans-sandbox.php
& $phpPath tools/testing/verify-integration-configuration.php
node tools/testing/verify-auth-http.cjs mysql
node tools/testing/verify-auth-http.cjs mariadb
node tools/testing/verify-staff-bootstrap.cjs mysql
node tools/testing/verify-google-http.cjs mysql
node tools/testing/verify-google-http.cjs mariadb
node tools/testing/verify-auth-browser.cjs --query
node tools/testing/verify-google-browser.cjs
node tools/testing/verify-access-catalog-flows.cjs
```

Jalankan **satu browser headless pada satu waktu**. Runner database yang
mempersiapkan skema/report yang sama juga harus berurutan. Jangan menjalankan
tes terhadap hosting atau memakai email/key pemilik sebagai fixture.
Jangan mencetak log fixture mentah yang mungkin memuat OTP/token/sandi.
Validasi kelengkapan key bukan validasi provider. Jangan mengulang tes native
yang membuat resource hanya untuk menampilkan progres.

## 11. Pekerjaan berikutnya

Urutan tetap mengikuti M0–M8 dan backlog yang tersedia, bukan memulai ulang UI.

1. Tutup gerbang M1 tersisa: verifikasi kemampuan host dan cutover privilege/
   skema/kode audit, pemisahan filesystem jangkar, cron/monitor peringatan nyata,
   UAT layanan dan latihan restore. Manajemen staf, pemulihan dua akun dan
   anonimisasi sudah memiliki implementasi lokal; jangan membangunnya ulang.
   Bootstrap dua pemilik dijalankan pada batch hosting yang diotorisasi.
2. **M2 katalog/stok:** satu sumber database untuk storefront dan staf,
   kategori/atribut/varian/satuan/panduan, CRUD/izin, pagination/filter server,
   ledger stok/lokasi, row lock, paket atomik dan batch/FEFO. Perhatikan
   varian NULL serta validasi pasangan produk-varian; perubahan skema harus
   melalui migrasi bernomor dan tes konkurensi nyata.
3. **M3:** persistence keranjang tamu/akun dan merge, wishlist, validasi harga
   dan konfigurasi buket di server, quote kurir mock, slot/tanggal, snapshot
   dan pembuatan pesanan idempoten.
4. **M4:** integrasikan adapter Midtrans dengan pesanan/nominal/stock,
   webhook terverifikasi, deduplikasi/replay/out-of-order, expiry, COD,
   pembayaran terlambat/ganda/selisih dan rekonsiliasi.
5. **M5–M8:** pemenuhan/pengiriman, pembatalan/refund/komplain, notifikasi dan
   laporan, parameter/persetujuan, keamanan/beban/backup-restore, lalu UAT
   operasional dan keputusan rilis.

Status pesanan, pembayaran, pengiriman, refund dan komplain harus tetap
terpisah. Aturan produk mudah layu/tahan lama, stok dagangan/bahan buket,
komit COD dan persetujuan sensitif mengikuti spesifikasi; jangan mengubah
aturan bisnis untuk menyesuaikan mock/UI.

Data produk/stok/foto/panduan nyata, asal/area pengiriman serta kebijakan
operasional terperinci masih perlu ditetapkan/diverifikasi. Jangan menerbitkan
inventaris demo, membuat endpoint palsu, menampilkan tindakan simulasi sebagai
keberhasilan produksi, atau menyatakan seluruh M1/M2 selesai.

## 12. Cara bekerja yang diharapkan pemilik

- Baca konteks, buat rencana singkat lalu implementasi, render, periksa dan
  perbaiki sampai cakupan selesai; jangan berhenti pada rencana/saran saja.
- Keputusan teknis rutin yang sudah dalam cakupan tidak perlu ditanyakan lagi.
  Pertanyaan hanya untuk informasi yang benar-benar menentukan hasil.
- Clean Code, Allman untuk blok berkurung, camelCase, class PascalCase,
  konstanta global UPPER_SNAKE_CASE, indentasi spasi konsisten default 2.
  Markup bertingkat multiline; jangan memadatkan sumber atau melakukan
  formatting massal pada bagian lain.
- Pertahankan desain, route, kontrak data, logika/izin dan pekerjaan pengguna.
  Baca penggunaan komponen bersama sebelum mengubahnya.
- Uji relevan dan proporsional, periksa hasil render serta error/recovery,
  keyboard/fokus dan ukuran target. Laporkan hasil yang benar-benar dijalankan.
- Perubahan dokumen ini tidak memberi izin deployment, pengiriman pesan nyata,
  penghapusan data, atau penggunaan rahasia di luar cakupan pengguna.

Instruksi mulai untuk agent penerima: **baca dokumen ini, cek working tree dan
backlog, jelaskan batas lokal/hosting dengan benar, lalu lanjutkan permintaan
pemilik berikutnya menggunakan arsitektur yang sudah ada.**
