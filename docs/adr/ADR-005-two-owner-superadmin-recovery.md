# ADR-005 — Pemulihan MFA SuperAdmin dengan dua pemegang akun

Tanggal: 26 November 2026, Asia/Jakarta. Status: **disetujui pemilik** melalui
konfirmasi eksplisit di chat.

## Konteks

D-18 dan spesifikasi 13.2.5 mensyaratkan minimal dua SuperAdmin serta reset
SuperAdmin yang kehilangan MFA melalui SuperAdmin lain dengan persetujuan kedua.
Pemilik menetapkan dua akun pemegang akses persetujuan agar salah satu menjadi
cadangan ketika yang lain kehilangan akses. Pemilik kemudian menyetujui alur
dua akun berikut, bukan menambah persyaratan jumlah pemegang baru.

## Keputusan

1. Pemilik akun yang kehilangan MFA mengajukan pemulihan setelah lolos sandi dan
   kode konfirmasi email akun. Sesi tersebut hanya pending MFA, tanpa akses staf.
2. Akun SuperAdmin lain yang masih aktif dan sudah melewati MFA meninjau pengajuan,
   memeriksa identitas pemilik, menuliskan alasan keputusan serta mengonfirmasi
   sandinya sendiri. Pengaju tidak dapat menjadi penyetuju permintaannya sendiri.
3. Persetujuan tercatat pada `persetujuan_operasi_sensitif`, jenis
   `RESET_MFA_SUPERADMIN`, dengan pengaju dan penyetuju kedua berbeda akun.
4. Persetujuan, penghapusan kredensial lama, pencabutan sesi, audit dan antrean
   aktivasi ulang berada dalam satu transaksi. Eksekusi ulang ditolak.
5. Pemilik menetapkan kembali sandi dan autentikator dari tautan aktivasi sekali
   pakai 24 jam, menerima sepuluh kode cadangan baru, lalu login kembali. Aktivasi
   tidak membuat sesi operasional secara otomatis.

Bukti sandi terikat kredensial saat login; perubahan kredensial membatalkan bukti
lama. Kode email berlaku lima menit dengan maksimum lima percobaan. Permintaan
menunggu persetujuan berlaku 24 jam. Rate limit dan CSRF diperiksa server.

## Batas

Kehilangan akses kedua akun sekaligus, sandi dan email pemilik sekaligus, atau
tidak tersedianya SuperAdmin kedua bukan jalan pintas untuk melewati MFA.
Kasus tersebut memerlukan prosedur darurat terpisah pada 13.6. Penunjukan orang
dan aktivasi kedua akun nyata dilakukan pada batch hosting yang diotorisasi.

Perubahan ini menafsirkan protokol pemulihan 13.2.5 untuk dua pemegang akun yang
disetujui pemilik. Aturan maker-checker refund, stok, koreksi status dan operasi
sensitif lain tetap mengikuti ketentuannya masing-masing.
