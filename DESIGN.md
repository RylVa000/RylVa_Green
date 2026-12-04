---
version: 1.1
name: RylVa Green
description: Sistem desain toko botani yang hangat, jelas, dan mudah digunakan; menggunakan Poppins di seluruh antarmuka serta palet hijau dan krem RylVa Green.
colors:
  primary-dark: "#0F2A1D"
  primary: "#375534"
  primary-light: "#6B9071"
  neutral-soft: "#AEC3B0"
  background: "#FBF7F4"
  card-background: "#F8F9FA"
  text-secondary: "#718096"
  product-card-background: "#CDCFCC"
typography:
  family: '"Poppins", Arial, sans-serif'
  hero: {fontSize: 48px, fontWeight: 700, lineHeight: 1.15}
  heading-lg: {fontSize: 36px, fontWeight: 700, lineHeight: 1.2}
  heading-md: {fontSize: 28px, fontWeight: 600, lineHeight: 1.25}
  heading-sm: {fontSize: 20px, fontWeight: 600, lineHeight: 1.3}
  body-lg: {fontSize: 18px, fontWeight: 400, lineHeight: 1.6}
  body: {fontSize: 16px, fontWeight: 400, lineHeight: 1.5}
  body-sm: {fontSize: 14px, fontWeight: 400, lineHeight: 1.5}
  caption: {fontSize: 12px, fontWeight: 500, lineHeight: 1.4}
  button: {fontSize: 14px, fontWeight: 600, lineHeight: 1.25}
rounded:
  sm: 8px
  md: 12px
  lg: 20px
  pill: 9999px
---

# RylVa Green

<!-- impeccable:design-map -->
Name: RylVa Green
Colors: primary-dark #0F2A1D, primary #375534, primary-light #6B9071, neutral-soft #AEC3B0, background #FBF7F4, card-background #F8F9FA, text-secondary #718096, product-card-background #CDCFCC
Radius: sm 8px, md 12px, lg 20px, pill 9999px
Don't:
- Jangan gunakan Inter atau Plus Jakarta Sans, atau menambahkan keluarga huruf desain kedua.
- Jangan mengganti warna token dengan warna yang mendekati atau menggunakan nilai hitam dari panduan lama sebagai `primary-dark`.
- Jangan mengisi kartu dengan badge diskon, klaim, atau status ketersediaan yang tidak didukung data.
- Jangan menggunakan warna saja untuk mengomunikasikan stok, kesalahan, atau pilihan aktif.
- Jangan memaksakan ukuran mockup desktop pada layar kecil atau memotong informasi penting.
Do:
- Gunakan delapan token warna persis sesuai nilai yang ditetapkan dan Poppins untuk seluruh teks.
- Pertahankan susunan kartu produk khusus dan hierarki nama, status, harga, serta aksi.
- Gunakan fotografi tanaman yang jelas dan data produk yang benar.
- Jaga teks, kontrol, focus, dan pesan status tetap terbaca dan dapat digunakan dengan keyboard.
- Cocokkan harga, stok, pengiriman, dan status dengan data sistem serta spesifikasi produk.
Archive only: docs/design/archive/DESIGN.txt (bukan acuan desain aktif)
Map: docs/specifications/spesifikasi-proyek-v2.6.md
Map: public/assets/css/shared/tokens.css
Full: .impeccable/design-full.md (read a section when you need its detail)

## Components

Arahan pemilik 1 Desember 2026: seluruh frontend mengikuti desain yang sudah
disetujui di `http://127.0.0.1:4178/`. Integrasi backend mengisi data dan
menjalankan fungsi tanpa mengganti desain. Perubahan frontend yang diperlukan
untuk fungsi baru harus disetujui terlebih dahulu beserta alasannya, kecuali
perubahan tersebut diminta langsung oleh pemilik. Jangan mengubah acuan
port 4178 untuk menyamakan versi backend.

Token kanonis berasal dari `public/assets/css/shared/tokens.css`.

- Tombol utama memakai primary dengan teks putih; hover primary-dark. Kontrol
  memiliki target minimal 44 × 44 px, fokus terlihat, dan label tindakan yang jelas.
- Kartu produk menempatkan foto di kiri dan informasi di kanan pada desktop;
  susunan dapat menjadi vertikal di layar sempit. Harga, stok dan diskon harus
  bersumber dari data nyata. Lihat [resep lengkap](.impeccable/design-full.md#product-card--kartu-khusus).
- Form memiliki label tetap, pesan validasi, serta state loading/error/pemulihan.
  Dialog memakai judul dan fokus terkelola. Lihat [form](.impeccable/design-full.md#forms--authentication).
- Shell staf mempertahankan sidebar, framed sheet, filter, tabel responsif dan
  badge berlabel dari komponen existing. Gunakan kembali CSS di
  `public/assets/css/shared/admin-controls.css` dan `public/assets/css/staff/`.
  Detail normatif ada pada [shell admin](.impeccable/design-full.md#shell-admin-dan-superadmin).
