# Runbook Pemulihan Darurat Akun SuperAdmin

Runbook ini melengkapi `docs/runbook/staff-bootstrap.md` untuk kondisi ketika pemegang akun **SuperAdmin** kehilangan akses masuk.

## Prinsip Keamanan

- Halaman publik `Lupa kata sandi` **hanya berlaku untuk pelanggan (`CUSTOMER`)**. Akun staf (`ADMIN` dan `SUPERADMIN`) tidak dapat direset melalui formulir publik untuk mencegah pengambilalihan akun.
- Pemulihan darurat **tidak pernah** membuat kata sandi bawaan, **tidak pernah** menonaktifkan MFA, dan **tidak pernah** mencetak token atau rahasia ke terminal.
- Seluruh sesi aktif langsung dicabut, seluruh kode verifikasi lama dibatalkan, entri `SUPERADMIN_EMERGENCY_CREDENTIAL_RESET` dicatat pada rantai hash `log_audit`, dan tautan aktivasi 24 jam sekali pakai hanya dikirim ke alamat email SuperAdmin yang sudah terdaftar di basis data.

## Pemilihan Jalur Pemulihan

### 1. Hanya kehilangan autentikator (masih ingat kata sandi)

1. Masuk di `/pages/auth/staff-login.html` dengan email dan kata sandi SuperAdmin.
2. Pada tahap verifikasi MFA, pilih **Gunakan kode cadangan SuperAdmin** (masukkan salah satu kode cadangan 20 karakter yang disimpan saat aktivasi).
3. Jika kode cadangan juga tidak tersedia, tetap di tahap verifikasi MFA lalu pilih **Ajukan pemulihan ke SuperAdmin lain**.
4. Sistem mengirim kode konfirmasi 6 digit (berlaku 5 menit) ke email SuperAdmin. Masukkan kode dan alasan pemulihan.
5. SuperAdmin kedua masuk ke **Akun Staf**, memverifikasi identitas pemilik secara langsung, lalu menyetujui permintaan pemulihan.
6. Pemilik menerima tautan aktivasi 24 jam untuk menetapkan kata sandi baru, mendaftarkan autentikator baru, dan menyimpan kode cadangan baru.

### 2. Lupa kata sandi saja, ATAU kehilangan kata sandi sekaligus autentikator (masih ada SuperAdmin kedua yang aktif)

1. Buka `/pages/auth/staff-login.html` lalu klik **Lupa kata sandi?**.
2. Masukkan email SuperAdmin terdaftar, selesaikan pemeriksaan keamanan (Turnstile), lalu klik **Kirim kode verifikasi email**.
3. Sistem mengirim **kode konfirmasi 6 digit** (berlaku 5 menit) ke email SuperAdmin terdaftar *(tanpa membocorkan apakah email terdaftar ke pihak luar)*.
4. Masukkan kode 6 digit dan alasan pemulihan (10–500 karakter), lalu kirim banding ke SuperAdmin kedua.
5. **SuperAdmin kedua** masuk dengan sandi & MFA, membuka **Akun Staf** atau **Persetujuan Sensitif**, melihat label **Banding hilang sandi / MFA (kode email saja)**, memverifikasi identitas pemilik secara langsung (tatap muka/telepon), mencentang konfirmasi identitas, memasukkan kata sandi SuperAdmin kedua, dan menyetujui permintaan.
6. Seluruh sesi lama dicabut, sandi & MFA lama dihapus, dan pemilik menerima email peringatan keamanan (`N_17`) serta tautan aktivasi ulang 24 jam (`N_01`) untuk menyetel sandi baru, MFA baru, dan kode cadangan baru.

### 3. Cadangan terakhir: Kedua SuperAdmin kehilangan akses bersamaan (atau tidak bisa lewat web)

Jalur ini memerlukan **akses terminal privat hosting** dan **akses inbox email SuperAdmin yang terdaftar** (dua faktor terpisah). Jalur ini tetap bekerja meskipun **kedua SuperAdmin** kehilangan akses secara bersamaan.

Jalankan perintah berikut dari direktori rilis aktif di server privat (contoh UAT: `/home/berryl/public_html/_rylva_green_uat/current`):

#### Langkah A — Pemeriksaan status (read-only, tanpa mengubah database)

```bash
php bin/staff-recovery.php --check --email="pemilik@rylvagreen.biz.id"
```

Pastikan keluaran menampilkan:
- `"found": true`
- `"eligible": true`
- `"role": "SUPERADMIN"`
- `"smtpConfigured": true`

#### Langkah B — Reset kredensial & antrekan tautan aktivasi 24 jam

```bash
php bin/staff-recovery.php \
  --apply \
  --email="pemilik@rylvagreen.biz.id" \
  --reason="Pemilik kehilangan kata sandi dan perangkat autentikator; identitas diverifikasi langsung." \
  --confirm-owner \
  --send-now
```

Jika `--send-now` tidak digunakan atau email belum langsung terkirim, jalankan worker email akun:

```bash
php bin/cron/notification-retry.php
```

#### Langkah C — Aktivasi ulang oleh pemilik

1. Pemilik membuka dua email dari RylVa Green di inbox email terdaftar:
   - Email peringatan keamanan (`N_17`) yang memberi tahu bahwa kredensial dan MFA telah direset.
   - Email aktivasi akun staf (`N_01`) berisi tautan berlaku 24 jam (`/pages/auth/staff-login.html#activation=...`).
2. Pemilik menetapkan kata sandi baru (minimal 12 karakter, bukan sandi umum/bocor).
3. Pemilik mendaftarkan aplikasi autentikator baru (TOTP) dan memasukkan kode 6 digit.
4. Pemilik mengunduh dan menyimpan daftar **kode cadangan 20 karakter** yang baru di tempat privat (misalnya password manager terenkripsi atau catatan fisik terkunci).

### 3. Jika email terdaftar SuperAdmin juga sudah tidak dapat diakses

- Pulihkan terlebih dahulu akses mailbox melalui panel domain/hosting pemilik sebelum menjalankan Langkah B.
- Sistem secara sengaja tidak menyediakan perubahan alamat email SuperAdmin melalui web untuk mencegah eskalasi hak akses sepihak.
