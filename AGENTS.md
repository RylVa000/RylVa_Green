# Aturan kerja proyek

## Konteks saat melanjutkan proyek

- Baca `docs/agent-handoff.md` terlebih dahulu untuk status implementasi,
  keputusan pemilik, riwayat UAT, cara pengujian dan roadmap terbaru.
- Cocokkan status handoff dengan arahan pemilik, kode aktif dan bukti UAT.
  Pertahankan fitur yang telah berjalan dan perbarui handoff setelah perubahan
  besar atau ketika pemilik mengonfirmasi hasil pengujian berikutnya.

## Desain yang sudah disetujui

- Gunakan desain dan komponen yang sudah ada. Jangan mendesain ulang,
  menyederhanakan atau mengganti susunan halaman ketika menghubungkan PHP/API.
- Arahan pemilik terbaru: **semua desain frontend harus sama dengan versi
  yang sudah disetujui pada `http://127.0.0.1:4178/`**. Berlaku untuk seluruh
  halaman, bukan hanya Produk & Varian. Jangan mengubah acuan port 4178
  sebagai cara untuk menyamakan kedua versi.
- Jika kebutuhan fungsi mengharuskan perubahan frontend, minta izin dahulu
  dan jelaskan alasan, kebutuhan fungsi, serta bagian yang terdampak.
  Pengecualian hanya untuk perubahan yang diminta langsung oleh pemilik.
- Perubahan desain di luar perbaikan yang diperlukan harus mendapat izin
  eksplisit dari pemilik. Ketiadaan backend bukan izin mengganti tampilan.
- Pertahankan struktur, foto, ikon, tab, ringkasan, tabel, warna dan tipografi
  yang disetujui. Isi dengan data nyata dan status pemuatan/kegagalan yang jujur.
- Untuk Produk & Varian, acuan pemilik adalah tampilan lama pada port 4178
  dan `public/pages/staff/products.html`, `products.css`, serta renderer
  prototipe. Backend memakai desain yang sama dengan penyimpanan database.
- Jangan memperbaiki bagian antarmuka lain di luar lingkup permintaan.

## Penulisan kode

- Utamakan Clean Code. Gunakan Allman untuk kurung kurawal blok, camelCase
  untuk variabel/fungsi/metode, PascalCase untuk class, UPPER_SNAKE_CASE
  untuk konstanta global.
- Gunakan spasi konsisten: 2 untuk berkas baru, atau 4 sesuai konvensi bahasa
  dan berkas yang disentuh. Jangan campurkan tab dan spasi.
- Beri spasi di sekitar operator dan setelah koma; pecah baris panjang secara
  terstruktur. Tulis markup bertingkat dengan indentasi dan banyak baris.
- Batasi perapian pada kode yang disentuh; jangan melakukan format massal.

## Review lokal

- Port 4186 adalah PHP/database fixture; port 4178 adalah prototipe tampilan.
  Perubahan prototipe di memori bukan bukti penyimpanan database.
- Jangan memakai data contoh sebagai hasil API nyata atau sebagai cadangan
  ketika pembacaan gagal. Jangan menampilkan rahasia fixture/env.
- Pertahankan autentikasi, MFA, otorisasi, CSRF, audit, dan idempotensi.
- Jangan gunakan computer use untuk mengambil alih browser pemilik; pemilik
  meminta panduan dan pengujian otomatis lokal melalui CLI.
