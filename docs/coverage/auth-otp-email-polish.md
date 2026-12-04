# Penyempurnaan OTP dan formulir akun

## Formulir pemulihan, kartu hasil dan email · 23 November 2026

Paket siap pasang terbaru ialah `20261123_052706_59595c23`. Paket ini memuat
seluruh koreksi OTP dan metadata sebelumnya, serta perubahan berikut. Rilis
hosting terakhir yang dikonfirmasi tetap `20261122_105340_9cd8b287`.

- Formulir awal Lupa Kata Sandi dan Buat Kata Sandi Baru kini dibatasi 560 px,
  mengikuti tinggi konten tanpa minimum 610 px. Input setinggi 52 px, judul dan
  jarak diringkas; tablet serta ponsel tetap muat tanpa overflow.
- Sesuai permintaan lanjutan pemilik, email tanpa akun CUSTOMER ditolak server
  dengan `EMAIL_NOT_REGISTERED`/HTTP 422. Halaman Email Belum Terdaftar hanya
  berisi penjelasan serta tombol Kembali ke Formulir, tanpa centang berhasil.
  Tombol mempertahankan alamat dan fokus input. Tidak ada akun, token reset,
  antrean atau email dibuat. Batas RL-05 tetap sama dan respons anggaran habis
  menjadi HTTP 429 dengan Retry-After sebelum pemeriksaan akun.
  Lihat [ADR-004](../adr/ADR-004-recovery-email-not-registered.md) untuk pengecualian
  terhadap respons generik baseline dan konsekuensi pengungkapan keberadaan email.
- Hasil pemulihan dan reset memakai kartu yang mengikuti tinggi konten, dengan
  lebar maksimum 560 px. Centang 48 × 48 px berada di tengah; tombol kembali ke
  masuk tetap tersedia. Latar botani dipertahankan.
- Tampilan setelah logout menyimpan status sesi yang sesuai sebelum menampilkan
  tindakan pemulihan. Tombol Masuk ke Akun kini membuka halaman login dengan
  tujuan kembali, bukan dialog Panduan Akses.
- Penanda pada state pesanan dibatasi 48 × 48 px, dengan ikon 24 × 24 px.
  State perlu masuk/sesi berakhir membuka login; state perlu verifikasi menuju
  halaman verifikasi. Pemeriksaan izin dan data pesanan tidak diubah.
- Email OTP, pemulihan dan perubahan kata sandi menggunakan layout transaksi
  yang sama: identitas RylVa, judul, salam, konten, serta bantuan. Email pemulihan
  menyediakan tombol Atur Ulang Kata Sandi dan URL lengkap yang dapat disalin.
  Notifikasi perubahan menyediakan Amankan Akun dan tautan cadangan ke pemulihan.
- SMTP tetap mengirim HTML dengan alternatif teks. Token reset tetap pada
  fragment URL, berlaku 15 menit dan sekali pakai; pemberitahuan perubahan tidak
  membuat token baru. Outbox, enkripsi payload dan pencabutan sesi dipertahankan.

Bukti lokal terbaru: API MySQL/MariaDB masing-masing 111 pemeriksaan; browser
backend routing query 73; pratinjau autentikasi 32 state lulus, termasuk halaman
email belum terdaftar dan tindakan kembali. Regresi 40 skenario akun lulus pada
koreksi sebelumnya; kode akun tidak diubah dalam koreksi formulir ini.
Template email lulus 18 pemeriksaan OTP dan 21 pemulihan/keamanan; 11 render
termasuk 320 px dan nama panjang tidak overflow. PHP 8.2 meluluskan lint 200
berkas; metadata 911 pemeriksaan/54 halaman dan persetujuan kebijakan delapan
pemeriksaan tetap lulus. Kartu hasil desktop/ponsel dan email telah diperiksa
secara visual dari render terbaru.

Regresi pesanan lulus 29 skenario/25 pemeriksaan, termasuk tindakan masuk dan
verifikasi serta penanda 48 × 48 px pada 1440, 390 dan 320 px. Pemeriksaan desain
terlingkup tidak menemukan fail/reflex; render lima ukuran berhasil. Installer
paket final lulus 26 pemeriksaan, termasuk pemasangan, rollback, konflik edit,
metadata awal dan ukuran gambar berbagi. `manual/tests.json` memuat release ID
serta SHA-256 yang sama dengan `manual/package.json`.

Belum ada pemasangan paket ini, email nyata atau perubahan database hosting
oleh agen. Pemeriksaan tampilan Gmail/Outlook nyata sesudah pemasangan tetap
memerlukan UAT pemilik; render lokal tidak menggantikan pemeriksaan tersebut.

## Koreksi setelah UAT pemilik

Paket `20261122_115559_4a9c5451` menambahkan koreksi berikut dan metadata pada
[cakupan SEO](page-metadata.md). Paket ini belum dipasang ke hosting.

- Judul mempertahankan lebar dan alignment ketika mendapat/kehilangan fokus.
  Outline pada judul noninteraktif dihapus; fokus keyboard kontrol tetap jelas.
- Instruksi OTP diringkas. Notifikasi registrasi tambahan dihapus, kesalahan
  tampil sekali pada satu area feedback, dan countdown berada pada teks kirim
  ulang tanpa menghilangkan baris yang menggeser kartu.
- Klik kode penuh yang salah kini memilih kode agar dapat diketik ulang.
  Pointer default browser tidak lagi membatalkan seleksi; ketikan, paste,
  autofill dan pemulihan layanan tetap memakai satu input native.
- State berhasil mengunci input selama perpindahan ke akun. Batas kesalahan,
  kode kedaluwarsa dan rate limit server tetap berlaku dengan pesan pemulihan.

Pengujian backend routing query lulus 48 pemeriksaan. Pengujian memakai klik dan
pengetikan nyata browser: salah enam digit, satu error, input tetap dapat diedit,
klik kotak pertama, ketik pengganti, layanan gagal, pulih, lalu kode benar
memverifikasi dan membuka identitas akun yang sesuai. Posisi judul/kartu sebelum
dan sesudah error sama. Pratinjau autentikasi 31 state serta lima ukuran layar
juga lulus. Semua akun/email pada tes ini adalah fixture lokal, bukan hosting.

## Rilis sebelumnya

22 November 2026. Pemilik sudah memasang paket manual
`20261122_105340_9cd8b287` melalui File Manager dan Web Terminal. Setelah itu,
14 pemeriksaan API/render HTTPS lulus; checksum JavaScript autentikasi, CSS dan
logo Google online sama dengan paket. Uji email baru dan OTP otomatis melalui
akun nyata masih menunggu pemilik. Tidak ada email uji yang dikirim agen.

## Hasil

- Formulir masuk, daftar, permintaan verifikasi, pemulihan dan reset mempunyai
  placeholder singkat, disertai label yang tetap terlihat.
- Setiap kolom kata sandi memakai mata dicoret saat disembunyikan dan mata
  terbuka saat ditampilkan. Ikon, label aksesibel dan `aria-pressed` mengikuti
  status kolom masing-masing, termasuk konfirmasi kata sandi.
- Logo Google pada masuk/daftar memakai PNG resmi transparan dengan `object-fit:
  contain` dalam area 24 × 24 px. Tombol memakai permukaan putih seragam; logo
  tidak diregangkan. Sumber, checksum dan dimensi tercatat pada
  `docs/design/assets/auth-google-logo.json`. Ketersediaan provider tidak diubah.
- Enam digit langsung diperiksa setelah ketikan, tempel atau autofill. Tombol
  Verifikasi Email dihapus pada tahap OTP. Satu input native dengan
  `autocomplete="one-time-code"` tetap mendasari enam kotak visual.
- Kirim Ulang Kode dan Gunakan Email Lain menjadi tindakan teks tanpa bingkai.
  Countdown, masa berlaku, batas salah dan validasi server tetap berlaku.
- Permintaan ganda dicegah. Kegagalan layanan mempertahankan kode dan menyediakan
  Coba Periksa Lagi; pulihnya koneksi tidak mengirim ulang secara diam-diam.
- Email verifikasi berisi identitas RylVa, salam, kode menonjol, masa berlaku,
  penjelasan keamanan dan tautan bantuan. SMTP mengirim HTML dengan alternatif
  plain text; pesan lama pada outbox tetap kompatibel.
- Kode utuh berada pada subjek pengiriman dan awal pesan/preheader. Subjek yang
  memuat kode ikut dienkripsi di payload antrean; kolom subjek database tetap
  generik, dan payload rahasia dihapus setelah terkirim. Tidak ada kode pada URL.

Pil native “Copy code” di inbox dibuat oleh aplikasi Gmail. Format email ini
memudahkan pengenalan kode, tetapi tidak menjamin pil muncul. Pengujian Gmail
Android nyata dan email baru setelah pemasangan masih dilakukan oleh pemilik.
Pemilik sudah melaporkan email OTP rilis sebelumnya berhasil diterima.

## Bukti pengujian lokal

- PHP 8.2: 194 berkas lolos lint; JavaScript yang disentuh lolos pemeriksaan
  sintaks dan diff lolos whitespace check. Pemindaian rahasia sumber lulus.
- API MySQL dan MariaDB: masing-masing 103 pemeriksaan lulus, termasuk HTML/plain
  text, kode pada subjek pengiriman dan ketiadaan kode pada kolom subjek database.
- Browser backend routing query: 42 pemeriksaan lulus, termasuk lima digit belum
  terkirim, enam digit otomatis terkirim satu kali, kejadian autofill berulang,
  kegagalan layanan, offline dan pemulihan eksplisit. Fixture CAPTCHA terisolasi.
- Pratinjau auth: lima tampilan pada 320, 390, 768, 1024 dan 1440 px, 31 state,
  ikon mata setiap kolom, kode salah/terkunci, kedaluwarsa dan kirim ulang lulus.
  Regresi akun: 40 skenario, 18 pemeriksaan lulus.
- Template email: 18 pemeriksaan konten, escaping, MIME, tautan dan format kode;
  empat render termasuk 320 px dan nama panjang lulus tanpa overflow.
- Pemeriksaan desain terlingkup pada CSS autentikasi dan halaman verifikasi:
  tidak ada temuan floor; render lima ukuran berhasil. Bukti di
  `storage/reports/foundation/verification-email/design-floor.json`.
- Installer paket yang sama: 23 pemeriksaan lokal lulus, termasuk checksum,
  pemasangan, backup, rollback, payload korup dan konflik perubahan pemilik.

Laporan berada di `storage/reports/foundation/verification-email/`,
`storage/reports/foundation/auth-browser/query/`,
`storage/reports/foundation/auth-http-{mysql,mariadb}.json` dan
`storage/reports/staging/manual/tests.json`. Tangkapan email memakai kode contoh
`123456`, bukan kode akun nyata. Tidak ada email nyata yang dikirim, akun hosting
yang dibuat atau perubahan database hosting selama pengujian ini.
