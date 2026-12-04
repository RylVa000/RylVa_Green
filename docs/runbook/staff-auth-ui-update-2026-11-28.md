# Pembaruan login staf dan CAPTCHA — 28 November 2026

Paket akhir: **20261128_024222_76eaa571**, profil shared-account-uat.
Rilis hosting yang dikonfirmasi: **20261127_131630_65b3ca3d**.
Belum dipasang pada hosting oleh agen atau dilaporkan pemilik.

Paket: [ZIP privat](../../storage/reports/staging/manual/rylva-manual-deploy-20261128_024222_76eaa571.zip),
31.497.564 byte. SHA-256:

```text
6fdfae7c589dd9cb92e89f3248e0a85ac3b8410f4074e0ffa239a88d55bd4ffb
```

Koreksi membuat CAPTCHA siap sebelum submit dan TOTP, memeriksa sesi sesudah
MFA lalu membuka dashboard, dan menyediakan retry sesi tanpa kode ulang.
Identitas/peran dashboard berasal dari server; ringkasan bisnis tetap contoh.
Tidak ada migrasi, perubahan kunci atau aktivasi pemegang ulang.

## Pasang melalui panel

1. Upload ZIP lalu ekstrak hanya ke direktori privat berikut. ZIP memuat `.env`
   aplikasi; jangan taruh di folder domain atau membagikannya lewat URL publik.

   ```text
   /home/berryl/public_html/_rylva_green_private
   ```

2. Buka `crontab -e`. Tambahkan `#` di awal hanya dua job aplikasi bermarker
   RYLVA_GREEN_ACCOUNT_EMAIL dan RYLVA_GREEN_AUDIT. Pertahankan jadwal lain.
   Pada nano: Ctrl+O, Enter, Ctrl+X. Updater menolak job aplikasi yang masih aktif.
   Jangan menganggap cron sudah menunjuk 131630; keselarasan sebelumnya belum
   dikonfirmasi, sehingga periksa marker job, bukan hanya ID rilis di jalurnya.

3. Jalankan updater dari terminal hosting:

   ```bash
   bash /home/berryl/public_html/_rylva_green_private/rylva-deploy-20261128_024222_76eaa571/update-existing-uat.sh /home/berryl/public_html 20261127_131630_65b3ca3d
   ```

   Harapan: OWNER_CONFIG_PRESERVED=OK, ANCHOR_PRESERVED=OK dan UPDATE_UI=OK.
   Updater memeriksa `.env` dan empat migrasi identik, memverifikasi audit,
   melakukan maintenance lalu memasang file, serta menyalin jangkar yang sama
   dan konfigurasi pemegang privat. Tidak ada konversi akun atau pengiriman
   undangan. Jangan gunakan --initialize-anchor.

   Jika berhenti dengan error, simpan keluaran dan hentikan langkah berikutnya;
   jangan mengulang installer secara buta atau menjalankan cron rilis lama.
   Kegagalan sesudah maintenance menjaga gateway maintenance jika aman.

4. Sesudah updater berhasil, buat folder log lalu buka editor cron:

   ```bash
   mkdir -p -m 700 /home/berryl/public_html/_rylva_green_private/releases/20261128_024222_76eaa571/storage/logs/cron && crontab -e
   ```

   Ganti dua baris aplikasi yang dijeda dengan isi
   [cron rilis baru](../../storage/reports/staging/manual/cron-20261128_024222_76eaa571.txt).
   Setiap job satu baris; jangan menambah duplikat. Email setiap menit dan
   audit pukul 02.15 WIB mengikuti waktu server yang sudah diperiksa sebelumnya.

## Uji pemilik setelah pembaruan

1. Ctrl+F5 halaman login staf. Buka kembali login melalui halaman staf jika
   bookmark masih memuat view lama; undangan aktivasi tidak diperlukan.
2. Cloudflare harus tersedia sebelum submit. Selesaikan lalu masukkan sandi.
3. Pada MFA, tunggu Cloudflare selesai, ambil kode autentikator terbaru lalu
   kirim. Dashboard harus terbuka otomatis. Uji kedua pemegang terpisah.
4. Periksa nama/peran dan buka Audit Log. Ringkasan pesanan/stok tetap contoh;
   jangan menganggap nilainya sebagai data transaksi nyata.
5. Uji Keluar dan buka dashboard lagi: login staf diminta kembali.
6. Setelah 1–2 menit, periksa worker dari rilis baru:

   ```bash
   tail -n 3 /home/berryl/public_html/_rylva_green_private/releases/20261128_024222_76eaa571/storage/logs/cron/email-worker.log
   ```

Catat hasil pada MFA-03/06 di [tes manual](../testing/manual-hosting-uat.md).
Kirim keluaran updater, hasil login kedua akun, pembacaan Audit Log dan log
worker yang ringkas. Jangan kirim sandi, TOTP, QR/kunci, kode cadangan, cookie
atau isi `.env`. Kelulusan provider nyata dan pemasangan hosting tetap menunggu
hasil pemilik; [cakupan lokal](../coverage/staff-auth-navigation-2026-11-28.md)
menjelaskan pengujian yang sudah dilakukan.
