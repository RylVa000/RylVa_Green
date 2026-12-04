# Kinerja kirim ulang OTP pada UAT hosting

Pemilik melaporkan sekitar 30 detik setelah menekan Kirim Ulang Kode: sekitar
10 detik tampilan terkunci, lalu 20 detik atau lebih sampai kode diterima.
Verifikasi pertama sekitar lima detik. Ini berbeda dari cooldown 60 detik.
Rilis hosting yang dikonfirmasi sebelum perbaikan adalah 20261127_091648_d11c6766.

UI tidak memiliki timer sepuluh detik untuk mengunci formulir. setBusy mengikuti
permintaan API yang sedang berlangsung. AuthMailDispatcher sebelumnya dapat
mengirim SMTP di dalam request bila fastcgi_finish_request tidak tersedia.
Keadaan PHP web hosting serta rincian pembagian waktu 30 detik belum diukur,
sehingga jalur tersebut belum dinyatakan penyebab pasti seluruh waktu hosting.

## Perubahan

Khusus kirim ulang registrasi dan perubahan email, controller kini menyimpan
tantangan/outbox secara atomik, melepas sesi, lalu mengembalikan respons tanpa
memanggil transport SMTP. Worker notification-retry yang sudah dijadwalkan tiap
menit mengambil pesan. Pengiriman pertama tetap memakai jalur sebelumnya.
Tombol menampilkan Meminta kode baru saat menunggu respons; pemberitahuan
aksesibilitas menyatakan permintaan diterima, bukan menjamin pesan sudah tiba.

Cooldown, rate limit, CSRF, pemeriksaan versi profil, pembatalan kode lama,
batas kesalahan dan kedaluwarsa tidak dihapus. Antrean tetap bisa retry atau
membatalkan pesan yang tantangannya sudah tidak berlaku. API yang lebih cepat
tidak menjamin email tiba lebih cepat: waktu tiba mencakup giliran worker
berikutnya dan layanan SMTP/penerima. Cron wajib tetap aktif setelah pembaruan.

## Bukti lokal

Fixture SMTP dibatasi pada penundaan sintetis 1.800 ms dan tidak menghubungi
provider. Sebelum perbaikan, regresi resend gagal ambang respons 1.350 ms.
Sesudah perbaikan, MariaDB menghasilkan respons sekitar 43 ms; worker melakukan
pengiriman sekitar 1.889 ms. Angka tepat tersimpan pada resendTiming dalam
storage/reports/foundation/auth-http-mariadb.json, bukan pengukuran hosting.
149 pemeriksaan HTTP MariaDB lulus, termasuk antrean yang benar-benar dikirim
oleh worker dan pemulihan kegagalan SMTP.
MySQL juga lulus 149 pemeriksaan, dengan respons resend sekitar 47 ms dan
pengiriman worker sekitar 1.890 ms pada simulasi penundaan yang sama.

95 pemeriksaan browser MariaDB dengan routing query lulus. Permintaan ditahan
secara sengaja untuk mengamati busy state dan klik kedua; kemudian dilanjutkan
dan input kembali bisa dipakai sebelum worker mengirim email. Cooldown fixture
dipercepat melalui jam browser lokal yang dipulihkan sebelum respons. Tidak
ada pengubahan jam atau timer aplikasi. Screenshot loading/diterima mobile
tersimpan dalam storage/reports/foundation/auth-browser/query dan diperiksa
secara visual; regresi mencakup alur desktop/mobile serta akun/alamat/email.

Updater kini menolak cron aplikasi yang masih aktif sebelum mengganti rilis.
17 kasus orkestrasi lokal lulus memakai crontab/installer/audit/curl mock,
termasuk jadwal aktif, dijeda, tidak ada crontab, serta gagal membaca jadwal.
Updater tidak mengubah crontab atau menginisialisasi ulang jangkar. Pemilik
menjeda dua job lama, memperbarui rilis, lalu memindahkan jalur job dan
mengaktifkannya kembali. Migrasi dan konfigurasi privat tidak diganti.

## Temuan penerimaan email terpisah

Outbox ganti email id 14 tercatat TERKIRIM, satu percobaan, sentRecorded 1 dan
error NULL menurut screenshot pemilik. Ini penyerahan SMTP, belum bukti Inbox.
Pemilik kemudian melaporkan OTP pertama <5 detik dan resend sekitar satu menit,
lalu mengonfirmasi seluruh uji ganti email lulus: profil berubah, pemberitahuan
masuk ke email lama, serta login email baru berhasil. Alur fungsional diterima
berdasarkan hasil pemilik, bukan kesimpulan dari perbaikan respons.
Penyebab insiden awal dan status akhir Brevo untuk pesan id 14 tetap tidak
dipastikan. Durasi busy web terbaru juga belum dilaporkan. Bukti penerimaan
terbaru tercatat pada hosting-owner-email-change-acceptance.json dan langkah
uji berulang pada [panduan manual](../testing/manual-hosting-uat.md).

Tidak ada upload, pengiriman email nyata atau perubahan hosting oleh agen.
Penerapan paket dan pengukuran ulang pada hosting tetap dilakukan pemilik.

## Paket yang disiapkan

Rilis 20261127_131630_65b3ca3d, profil shared-account-uat, disiapkan untuk
menggantikan rilis 20261127_091648_d11c6766 yang terakhir dikonfirmasi pemilik.
ZIP privat berukuran 31.494.296 byte, 794 payload/799 entri:
storage/reports/staging/manual/rylva-manual-deploy-20261127_131630_65b3ca3d.zip.
SHA-256: 0e5fc1d60aecc1a8dbf0723c06eb0dc1e2e6bbe197b748bd8518af12beb618a2.
33 pemeriksaan instalasi/rollback lulus dan terikat pada checksum ZIP ini.

Perbandingan dengan paket parent menemukan dua controller yang memang diubah,
145 PHP runtime lain identik, empat migrasi identik dan env privat identik.
Tidak ada migrasi DB, perubahan grant/kunci atau aktivasi fitur lain. Paket
belum dilaporkan dipasang; laporan deployed:false tetap merupakan provenance
builder. Panduan dan dua baris cron baru tersimpan sebagai
update-resend-20261127_131630_65b3ca3d.txt dan
cron-20261127_131630_65b3ca3d.txt dalam folder laporan manual.
