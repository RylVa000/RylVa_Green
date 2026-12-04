# Pengaturan sistem M1 — 28 November 2026

Bagian pengaturan kini memakai layanan dan database nyata saat backend aktif.
Ini menyelesaikan irisan pengaturan M1 secara lokal, bukan seluruh M1 atau
penerimaan hosting. Hosting tetap rilis `20261128_040027_3f2d8f20`; pemilik meminta
unggahan digabung dengan koreksi Google/profil dan pekerjaan berikutnya.

## Perilaku dan batas

- Register P-01–P-46 berasal dari definisi server dan kunci stabil yang sudah ada.
  Sebanyak 28 parameter operasional (P-01–P-27 dan P-40) dapat ditinjau dan
  disimpan; 18 parameter teknis hanya ditampilkan sampai perubahan runtime
  benar-benar didukung konsumennya. P-31 mengikuti ADR-003: CAPTCHA sejak
  kegagalan pertama. Definisi teknis tidak dapat diubah melalui request buatan.
- GET `/super/parameters` dan `/super/parameters/history`, serta PUT
  `/super/parameters`, hanya untuk sesi STAF SuperAdmin aktif yang lulus MFA.
  Admin ditolak meskipun memanggil API langsung atau memalsukan peran pada URL.
- Penyimpanan meminta sandi saat ini, alasan dan referensi CR/ADR. Parameter
  sensitif juga meminta tinjauan dampak dan TOTP baru yang belum digunakan.
  Ada CSRF, pembatasan request, batas kegagalan autentikasi ulang dan ukuran body.
- Validasi jenis/rentang, bidang lengkap dan hubungan antarparameter dilakukan
  server. Contohnya slot harus berurutan, tidak bertumpang tindih dan berada
  dalam jam toko; jendela reservasi online tidak melebihi jendela pembayaran.
- Satu batch menyimpan nilai, revisi dan satu audit BERHASIL secara atomik melalui
  AuditLogService. Kegagalan audit membatalkan seluruh batch, termasuk konsumsi
  TOTP. Penolakan layanan dicatat DITOLAK tanpa menyimpan kredensial.
- Revisi monoton disimpan dalam JSON `{version, values}` pada tabel yang sudah
  ada. Draf lama ditolak 409, termasuk bila nilai pernah berubah lalu kembali
  ke nilai semula. Tidak ada migrasi bernomor baru.
- Pembacaan tidak mengisi tabel secara tersembunyi. Parameter yang belum ada
  memakai baseline server. Objek nilai kanonis tanpa pembungkus revisi dapat
  dibaca sebagai revisi 0; format tidak dikenal, kode/kunci salah, nilai rusak
  atau kebijakan teknis yang berbeda ditolak dengan 503, bukan ditimpa.
  Format JSON berbahasa Indonesia dalam dump historis belum dikonversi otomatis.
  Hasil preflight hosting harus diperiksa sebelum rilis baru diaktifkan.
- P-26 sudah dipakai layanan dan snapshot batas alamat pelanggan. P-23 sudah
  dipakai StockLedgerService. Penyesuaian di atas batas tetap ditolak sampai
  alur maker-checker tersedia; ID penyetuju sembarang bukan persetujuan.
  Parameter modul pesanan/refund/pengiriman lainnya sudah dapat disimpan,
  tetapi konsumennya menunggu implementasi modul terkait. AC-40 belum lulus
  menyeluruh karena pembuatan pesanan backend belum tersedia.

## Antarmuka

Daftar, pencarian, kelompok, editor bertipe, draf batch dan riwayat membaca
server. Nilai berasal dari database atau baseline yang dilabeli jelas.
CAPTCHA/OTP contoh dari prototipe tidak menjadi bukti penyimpanan live.
Sandi salah mempertahankan draf dan alasan, lalu mengosongkan kredensial.
CSRF kedaluwarsa, konflik atau hasil yang belum pasti meminta GET baru dan
tinjauan eksplisit; PUT tidak diputar ulang otomatis. Menu mobile terlipat,
tab aktif tunggal, dan tabel dapat digeser dengan keyboard maupun sentuhan.

Klien backend bersama juga diperbaiki: permintaan konfigurasi selalu GET,
walaupun dipicu oleh mutasi PUT/POST pada kanal yang belum mempunyai konfigurasi.

## Penyiapan saat paket gabungan nanti

`bin/system-parameters.php --check` hanya memeriksa definisi/isi tabel dan
melaporkan jumlah parameter, jumlah tersimpan dan jumlah yang dapat diubah.
Tidak mencetak sandi, key atau isi env. Jalankan memakai env privat rilis.
`--initialize` menambahkan baseline yang belum ada dengan satu audit dan
mempertahankan nilai lama; pengulangan tidak membuat audit ganda. Perintah
inisialisasi dibatasi development/testing/staging. Jangan menjalankannya untuk
mengatasi preflight gagal dengan menghapus atau mengganti isi tabel.

Builder staging sudah menyertakan CLI ini. Belum ada ZIP gabungan final atau
operasi hosting pada pekerjaan ini. Updater lama ditinjau ulang bersama
preflight parameter sebelum paket gabungan diserahkan. Jangan memasang paket
UI 045552 sebagai langkah terpisah dan jangan menginisialisasi ulang jangkar audit.

## Bukti lokal

Runner layanan: `tools/testing/verify-system-parameters.cjs mysql|mariadb`.
Runner HTTP/browser: `tools/testing/verify-system-parameters-browser.cjs mysql|mariadb`.
Laporan berada di `storage/reports/foundation/system-parameters/`, termasuk
screenshot desktop/mobile serta checksum sumber pada laporan browser.

Layanan memiliki 42 pemeriksaan: akses/reauth, validasi, batch atomik, revisi,
TOTP dan replay, kegagalan audit, batas alamat/stok nyata, format lama kanonis,
konfigurasi rusak dan validitas rantai audit. Browser memiliki 29 pemeriksaan
untuk autentikasi/MFA, akses Admin, readonly, penyimpanan, CSRF, konflik,
tinjauan sensitif, riwayat dan menu/responsivitas 1440/390/320 px.
MySQL dan MariaDB masing-masing lulus 42 tes layanan, 3 tes CLI dan 29 tes
HTTP/browser. CLI benar-benar dijalankan memakai env fixture privat untuk
preflight baca saja, pelestarian nilai dan penolakan inisialisasi produksi.
Regresi akun/query 97, Google/query 31, stok 57 dan konkurensi 9 per engine,
serta lint 252 berkas PHP lulus. Workflow CI diperbarui dan YAML diperiksa;
eksekusi GitHub Actions tidak dijalankan dari sesi ini.

Arsip staging pemeriksaan lokal berisi 799 berkas, termasuk definisi JSON dan
CLI parameter, tanpa env privat. Ini bukan paket manual gabungan final dan
belum diunggah. Hasil lokal tidak dianggap sebagai UAT hosting.

Kasus manual: [PARAM-01–PARAM-06](../testing/manual-hosting-uat.md#12-pengaturan-sistem-param).
Profil/keamanan staf kemudian sudah diimplementasikan lokal pada
[irisan berikutnya](staff-profile-security-m1-2026-11-28.md). Keduanya menunggu paket gabungan/UAT.
