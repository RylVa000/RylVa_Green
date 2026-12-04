# Update CAPTCHA dan profil pelanggan

**Digantikan paket gabungan 20261128_094629_352d216d.** Gunakan
[panduan upload gabungan](m1-combined-uat-update-2026-11-28.md). Langkah paket
045552 di bawah disimpan sebagai riwayat, bukan instruksi pemasangan terbaru.

28 November 2026. Kandidat **20261128_045552_522a9649** terhadap rilis aktif
**20261128_040027_3f2d8f20**. Kandidat belum dipasang pada hosting.
Pemilik sudah mengonfirmasi `GOOGLE_ENABLED=true` sebagai satu-satunya perubahan
env sejak rilis aktif; paket mempertahankan kondisi tersebut.

[ZIP privat](../../storage/reports/staging/manual/rylva-manual-deploy-20261128_045552_522a9649.zip),
31.503.669 byte. SHA-256:

```text
59e865ef67d2bf9ca87941214a3b7a1d28183da47f345641529a7bd2d44ba82d
```

Paket memperbaiki jarak tombol, CAPTCHA awal login/penautan, status pemeriksaan
sandi dan pembacaan profil otomatis. Hambatan Google 400 kemudian dilaporkan
selesai oleh pemilik; formulir pendaftaran RylVa sudah terlihat sebelum paket
ini dipasang. Penyebabnya belum terkonfirmasi. Pemilik kemudian mengonfirmasi
akun terbuat, logout kembali ke login dan login Google ulang berhasil.
Pendaftaran/login Google yang telah lulus tidak perlu diulang untuk update UI.

## Pemasangan

1. Unggah dan ekstrak ZIP hanya di folder privat:

   ```text
   /home/berryl/public_html/_rylva_green_private
   ```

2. Buka `crontab -e`. Jeda dua job bermarker RYLVA_GREEN_ACCOUNT_EMAIL dan
   RYLVA_GREEN_AUDIT dengan `#` pada awal baris. Jadwal lain tetap.

3. Jalankan updater:

   ```bash
   bash /home/berryl/public_html/_rylva_green_private/rylva-deploy-20261128_045552_522a9649/update-existing-uat.sh /home/berryl/public_html 20261128_040027_3f2d8f20
   ```

   Harapan OWNER_CONFIG_PRESERVED=OK, ANCHOR_PRESERVED=OK dan UPDATE_UI=OK.
   Bila error, simpan pesan singkat dan hentikan langkah berikutnya. Jangan
   melewati pemeriksaan env. Akun, aktivasi dan MFA tidak diulang; jangkar lama
   dipertahankan tanpa initialize. Tidak ada migrasi.

4. Siapkan log dan buka cron:

   ```bash
   mkdir -p -m 700 /home/berryl/public_html/_rylva_green_private/releases/20261128_045552_522a9649/storage/logs/cron && crontab -e
   ```

   Ganti dua baris yang dijeda dengan [cron rilis ini](../../storage/reports/staging/manual/cron-20261128_045552_522a9649.txt).
   Masing-masing job satu baris dan tidak diduplikasi.

## Uji perubahan

1. Ctrl+F5 halaman login pelanggan. CAPTCHA disiapkan saat halaman dimuat;
   submit sandi tersedia setelah pemeriksaan siap. Google tetap tersedia.
2. Mulai alur penautan akun Google lokal bila masih tersedia akun uji yang
   belum tertaut. CAPTCHA muncul sebelum submit sandi; field, pemeriksaan dan
   tombol terpisah. Saat submit, status Memeriksa kata sandi langsung terlihat.
   Cukup satu percobaan sandi salah untuk menilai pesan; jangan mengulang hingga
   akun terkunci. Bila semua akun uji sudah tertaut, catat kasus ini belum diuji
   manual alih-alih melepas tautan atau mengubah akun yang telah berfungsi.
3. Profil memiliki Edit profil dan Ubah email sesuai izin. Perbarui Informasi
   dan Perbarui Aktivitas tidak muncul pada tampilan sehat. Keamanan menampilkan
   nama perangkat singkat. Periksa desktop dan mobile.
4. Biarkan tab aktif minimal satu menit. Di Network, sistem membaca konfigurasi
   dan `/me` otomatis. Pembacaan tidak mengirim penyimpanan. Buka Edit profil
   dan ketik draf: pembaruan berkala tidak menutup atau menimpa draf tersebut.
5. Bila sandi salah tetap lama, catat durasi dan status request penautan/login
   dari Network saja. Jangan menyalin payload sandi, kode, cookie atau header
   otorisasi. Latensi nyata belum diukur oleh agen.

Kasus ini disimpan sebagai GOOGLE-05 pada [tes manual](../testing/manual-hosting-uat.md).

## Google baru berhenti / Error 400

Riwayat: pemilik telah melaporkan hambatan ini selesai dan mencapai form
pendaftaran. Langkah berikut disimpan untuk diagnosis bila berulang; tidak perlu
mengambil ulang error yang sudah hilang. GOOGLE-03 pembuatan akun dan login
ulang kemudian juga dilaporkan lulus oleh pemilik.

1. Catat kode kesalahan dan pesan singkat yang ditampilkan Google. HTTP 400
   saja belum menentukan perbaikannya. Contoh kode berbeda memerlukan tindakan
   berbeda; jangan mengganti client/secret atau Audience sebelum penyebab jelas.
   [Penjelasan error Google](https://developers.google.com/identity/protocols/oauth2/web-server#errors).
2. Mulai alur baru dari login RylVa. Jangan memakai kembali URL otorisasi/callback
   lama. Jika memungkinkan, uji di Chrome/Edge terbaru dengan profil sementara
   tanpa ekstensi. Google menjelaskan dukungan JavaScript, browser dan pembatasan
   privasi pada [panduan browser](https://support.google.com/accounts/answer/7675428?hl=en).
3. Jika masih macet, buka F12 → Network → Preserve log sebelum mengulang alur.
   Catat hanya domain request yang gagal/pending, status dan durasi. Alamat tetap
   Google tidak cukup untuk memastikan apakah callback RylVa sudah diminta.
   Jangan mengirim HAR, URL penuh atau request body yang membawa rahasia.

Jika masalah berulang, tindakan pada Google Console mengikuti kode error yang
terlihat. Kelulusan Google yang sudah dilaporkan tetap dipertahankan.
