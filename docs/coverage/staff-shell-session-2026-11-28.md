# Identitas staf lintas halaman dan logout profil

28 November 2026, Asia/Jakarta. Pemilik melaporkan bahwa Audit Log menampilkan
akun yang sedang masuk, sedangkan Profil & Keamanan beralih ke identitas contoh.
Screenshot menunjukkan profil fixture dan tombol keluar simulasi. Rilis parent
`20261128_024222_76eaa571` sudah diterima untuk login/dashboard; temuan lintas
halaman ini dicatat terpisah dan tidak memerlukan aktivasi atau reset MFA ulang.

## Perubahan

Seluruh 19 halaman staf/SuperAdmin memuat `shared/staff-session.js` sesudah
backend client. Provider memakai kanal STAF dan `/staff/auth/session` untuk
identitas, menunggu hasil sebelum memperlihatkan shell, serta memperbarui nama,
inisial, peran dan navigasi yang berasal dari sesi. Header yang digambar ulang
modul contoh tidak mengganti identitas akun. Kontrol simulasi peran disembunyikan.

Halaman yang sudah memakai backend tidak bergantung pada parameter peran.
Modul bisnis yang masih berupa pratinjau memakai peran tampilan yang diselaraskan
dengan hasil server; parameter URL tidak memberikan hak API. Riwayat navigasi
tidak boleh mengganti peran aktual. API tetap menegakkan otorisasi pada server;
penjagaan shell HTML adalah perilaku UI, bukan pengganti pemeriksaan API.

Profil backend menampilkan nama, email, telepon, peran dan status verifikasi sesi
dari akun asli. Tidak menawarkan edit/simpan, ganti sandi atau daftar perangkat
simulasi. Endpoint penyuntingan profil staf dan daftar perangkat belum tersedia
pada cakupan ini. Kode prototipe lama tetap digunakan saat backend nonaktif.

Tombol Keluar pada profil dan shell memanggil endpoint logout STAF dengan CSRF
terbaru. Sesi dicabut oleh server; tab lain memeriksa sesi kembali saat tampil,
termasuk pemulihan halaman dari cache navigasi. Gangguan sesi menampilkan retry
tanpa jatuh kembali ke akun contoh. Pengulangan pembacaan profil yang sama tidak
mengganti kontrol atau menghilangkan fokus keyboard.

Satu GET sesi yang terputus di jaringan dicoba ulang sekali. Kegagalan HTTP,
MFA, login dan logout tidak diputar ulang oleh mekanisme ini.

Tidak ada perubahan akun, kata sandi, MFA, konfigurasi, SQL/migrasi atau grant.
Ringkasan operasional dan modul yang masih berstatus pratinjau tetap memakai
data contoh; keberhasilan perbaikan identitas tidak menyatakan backend semua
modul bisnis sudah selesai. Login Google tetap ditunda sampai uji pemilik atas
perbaikan ini selesai.

## Bukti lokal

`tools/testing/verify-staff-shell-session.cjs` memeriksa semua 19 halaman sebagai
SuperAdmin, profil asli, ID server tetap sama setelah perpindahan menu, logout
profil, pencabutan akses tab lain, parameter aktor/peran palsu, akses Admin serta
riwayat URL. Hasil:

| Pemeriksaan | Hasil |
| --- | --- |
| Shell staf, MariaDB/query | 58 lulus |
| Shell staf, MariaDB/direct | 58 lulus |
| Shell staf, MySQL/query | 58 lulus |
| Regresi browser akun, MySQL/query | 96 lulus |
| Manajemen staf/pemulihan/audit, MySQL/query | 42 lulus |
| Instalasi dan rollback ZIP akhir | 33 lulus |
| Skenario updater privat | 19 lulus |

Tiga laporan shell terikat pada checksum 19 HTML dan sumber provider/profil.
Fixture memakai database loopback yang dihasilkan, akun/email sintetis dan
CAPTCHA lokal. Tidak ada hosting atau provider nyata yang dioperasikan agen.
Tampilan profil asli diperiksa pada 1440, 390 dan 320 px; screenshot tersimpan
bersama laporan masing-masing mode.

Regresi 96/42 dijalankan sebelum tambahan pengulangan GET terputus; tiga uji
shell 58 menggunakan sumber final dan mencakup kegagalan GET yang disuntikkan.
Hasilnya terikat pada 24 checksum sumber yang sama dengan arsip sumber akhir.

- [MariaDB/query](../../storage/reports/staging/manual/staff-shell-evidence-20261128_040027_3f2d8f20/mariadb/query/tests.json)
- [MariaDB/direct](../../storage/reports/staging/manual/staff-shell-evidence-20261128_040027_3f2d8f20/mariadb/direct/tests.json)
- [MySQL/query](../../storage/reports/staging/manual/staff-shell-evidence-20261128_040027_3f2d8f20/mysql/query/tests.json)
- [Regresi akun](../../storage/reports/staging/manual/staff-shell-evidence-20261128_040027_3f2d8f20/auth-browser-before-interrupted-read-retry.json)
- [Manajemen staf](../../storage/reports/staging/manual/staff-shell-evidence-20261128_040027_3f2d8f20/staff-management-before-interrupted-read-retry.json)
- [Instalasi/rollback paket akhir](../../storage/reports/staging/manual/tests-20261128_040027_3f2d8f20.json)
- [Updater](../../storage/reports/staging/manual/staff-shell-evidence-20261128_040027_3f2d8f20/ui-updater-tests.json)
- [Kompatibilitas dan checksum sumber](../../storage/reports/staging/manual/staff-shell-update-compatibility-20261128_040027_3f2d8f20.json)

Runner shell ditambahkan ke CI; pemeriksaan struktur workflow lulus secara
lokal, tetapi CI remote belum dijalankan.

## Paket dan tahap hosting

Kandidat final: `20261128_040027_3f2d8f20`, 31.502.913 byte, 798 payload/803 entri.
[ZIP privat](../../storage/reports/staging/manual/rylva-manual-deploy-20261128_040027_3f2d8f20.zip).
SHA-256: `e19227442c98100701fee0e775c8ab73f195974d7bc98801f61f7407d2c5cd28`.
Pemilik kemudian mengonfirmasi seluruh pemasangan dan pengujian identitas/logout
selesai. Rilis aktif kini 040027; [bukti penerimaan](../../storage/reports/staging/manual/hosting-owner-staff-shell-acceptance.json).
[Panduan update](../runbook/staff-shell-session-update-2026-11-28.md) dan MFA-07
pada [tes manual](../testing/manual-hosting-uat.md) disimpan sebagai riwayat/regresi.

Parent pemasangan adalah 024222; rilis 040027 kini diterima menurut pemilik.
Updater mempertahankan jangkar audit dan konfigurasi dua pemegang privat;
konversi/aktivasi serta inisialisasi jangkar tidak diulang.

Perbandingan ZIP terhadap parent membuktikan 333 file runtime PHP/vendor/config,
empat migrasi dan `.env` identik. Hash bcrypt gerbang peninjauan yang dihasilkan
ulang dikecualikan dari perbandingan runtime; kredensial peninjauan tetap sama.
Konfigurasi pemegang privat tidak dibundel. Kandidat lokal 034442 dan 035259
mendahului koreksi akhir; jangan digunakan sebagai paket pemasangan.
