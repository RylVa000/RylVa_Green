# Update identitas staf dan logout profil — 28 November 2026

Paket: **20261128_040027_3f2d8f20**. Parent aktif yang telah diterima pemilik:
**20261128_024222_76eaa571**. Pemilik kemudian mengonfirmasi pemasangan dan
seluruh uji identitas/logout selesai; rilis aktif kini **040027**. Panduan ini
disimpan untuk riwayat. Jangan mengulang pemasangan pada rilis yang sama.

[ZIP privat](../../storage/reports/staging/manual/rylva-manual-deploy-20261128_040027_3f2d8f20.zip),
31.502.913 byte, SHA-256:

```text
e19227442c98100701fee0e775c8ab73f195974d7bc98801f61f7407d2c5cd28
```

Perubahan menyatukan identitas sesi pada 19 halaman staf, menampilkan profil
asli dan membuat tombol Keluar mencabut sesi server. Profil staf saat ini baca
saja; tidak menawarkan penyimpanan profil/sandi atau pencabutan perangkat
simulasi. Akun, sandi, MFA dan data bisnis tidak diubah oleh installer.

## Pemasangan

1. Upload dan ekstrak ZIP hanya di direktori privat berikut. ZIP memuat `.env`
   aplikasi; jangan taruh di folder domain atau URL publik.

   ```text
   /home/berryl/public_html/_rylva_green_private
   ```

2. Buka `crontab -e`. Jeda hanya dua job aplikasi bermarker
   RYLVA_GREEN_ACCOUNT_EMAIL dan RYLVA_GREEN_AUDIT dengan `#` di awal baris.
   Jadwal lain tetap. Updater menolak job aplikasi yang masih aktif.

3. Jalankan:

   ```bash
   bash /home/berryl/public_html/_rylva_green_private/rylva-deploy-20261128_040027_3f2d8f20/update-existing-uat.sh /home/berryl/public_html 20261128_024222_76eaa571
   ```

   Harapan: OWNER_CONFIG_PRESERVED=OK, ANCHOR_PRESERVED=OK dan UPDATE_UI=OK.
   Tidak ada migrasi, undangan atau aktivasi ulang. Jangkar lama dan konfigurasi
   pemegang disalin updater; jangan --initialize-anchor.

   Jika ada error, simpan keluaran dan hentikan langkah selanjutnya. Jangan
   mengulang installer atau menjalankan cron rilis lama secara buta.

4. Sesudah berhasil, siapkan folder log dan buka editor cron:

   ```bash
   mkdir -p -m 700 /home/berryl/public_html/_rylva_green_private/releases/20261128_040027_3f2d8f20/storage/logs/cron && crontab -e
   ```

   Ganti kedua baris yang dijeda dengan isi
   [cron kandidat](../../storage/reports/staging/manual/cron-20261128_040027_3f2d8f20.txt).
   Setiap job satu baris, tanpa duplikat. Pada nano: Ctrl+O, Enter, Ctrl+X.

## Uji sesudah pemasangan

1. Ctrl+F5 dan login sebagai salah satu pemegang yang sudah aktif.
2. Berpindah ke Audit Log, Profil & Keamanan, produk, pesanan, bantuan dan
   pengaturan. Nama dan peran tetap milik akun yang masuk.
3. Pada profil, periksa nama/email/telepon sendiri. Tidak muncul identitas atau
   email contoh. Perubahan profil staf belum tersedia; data ditampilkan baca saja.
4. Klik Keluar dari profil. Membuka kembali profil/menu staf harus meminta login.
5. Bila tab staf lain masih terbuka, tampilkan kembali: sesi diperiksa dan
   akses yang sudah dicabut tidak kembali sebagai akun contoh.
6. Ulangi dengan pemegang kedua. Dua tab dalam profil browser yang sama berbagi
   cookie sesi; untuk dua akun bersamaan gunakan konteks browser terpisah.
7. Sesudah 1–2 menit, baca worker rilis baru:

   ```bash
   tail -n 3 /home/berryl/public_html/_rylva_green_private/releases/20261128_040027_3f2d8f20/storage/logs/cron/email-worker.log
   ```

Catat MFA-07 pada [tes manual](../testing/manual-hosting-uat.md). Kirim keluaran
updater dan status identitas/logout yang ringkas. Tidak perlu mengirim alamat
email, sandi, TOTP, kunci, kode cadangan, cookie atau `.env`.

Rincian implementasi serta batas hasil ada pada
[cakupan](../coverage/staff-shell-session-2026-11-28.md). Ringkasan operasional
yang masih contoh tidak dianggap transaksi nyata. Sesudah koreksi ini lulus
menurut pemilik, lanjut login Google pelanggan memakai CUSTOMER lain.
