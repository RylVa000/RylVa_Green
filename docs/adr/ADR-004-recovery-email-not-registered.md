# ADR-004 — Konfirmasi email pemulihan yang belum terdaftar

Status: disetujui melalui permintaan pengguna pada 23 November 2026.

Pengguna meminta halaman “Email Belum Terdaftar” dan tombol kembali setelah
pengajuan pemulihan memakai email yang tidak terdaftar. Ini menggantikan respons
generik baseline v2.6 khusus untuk keberadaan email akun pelanggan pada alur
Lupa Kata Sandi. Login, registrasi duplikat dan verifikasi email tetap memakai
perilaku yang sudah ada.

Endpoint `POST /auth/forgot-password` mengembalikan HTTP 422 dengan kode
`EMAIL_NOT_REGISTERED` dan field `email` bila tidak ditemukan akun CUSTOMER.
Keberadaan alamat pada akun staf tidak menjadikannya akun pelanggan. Respons
tidak menyertakan alamat email, identitas akun atau token. UI menampilkan judul,
penjelasan singkat dan tombol Kembali ke Formulir; tidak menampilkan centang
berhasil. Tombol mengembalikan isian email beserta fokus agar bisa diperbaiki.

Konsekuensi keputusan: endpoint ini memungkinkan pemohon membedakan email yang
terdaftar sebagai akun pelanggan. Ia tidak lagi memiliki sifat non-enumerasi
untuk pemeriksaan tersebut. CSRF, origin, validasi input dan pembatasan percobaan
tetap wajib di server.

Batas RL-05 tetap tiga permintaan per email dan sepuluh per IP selama satu jam.
Ketika anggaran habis, server mengembalikan HTTP 429 dan Retry-After sebelum
memeriksa email atau membuat token. Tidak ada perubahan batas konfigurasi.
Hanya akun CUSTOMER berstatus AKTIF yang memperoleh token dan email pemulihan.
Akun belum terverifikasi/ditangguhkan tetap tidak menerima email, tanpa
menjelaskan status internalnya pada respons publik.

Pengujian memeriksa status HTTP, ketiadaan akun/token/antrean/email baru untuk
alamat tidak terdaftar, akun yang tidak memenuhi syarat, pembatasan permintaan,
tampilan konfirmasi, pemulihan input dan pengiriman berikutnya untuk akun aktif.
Pratinjau pengembangan menyediakan state `emailNotRegistered`; tidak mengakses
database atau mengirim email sungguhan.
