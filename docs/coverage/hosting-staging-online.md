# Staging online Dza Software

Diperbarui 22 November 2026. Status: **rilis akun terpasang pada staging terlindungi** di [rylvagreen.biz.id](https://rylvagreen.biz.id). Koneksi akun/PDO berhasil; UAT email/CAPTCHA dan fitur M1 lanjutan masih tersisa. Modul bisnis lain tetap mengikuti status pratinjau.

## Hasil pemasangan

| Area | Bukti |
| --- | --- |
| Rilis | `20261122_062933_d10ba851`; dipasang pemilik melalui File Manager/Web Terminal. ZIP manual berisi 705 berkas, termasuk 701 berkas payload dan installer/panduan/manifest. |
| Integritas | ZIP/CRC/checksum diperiksa lokal; installer memverifikasi payload dan salinan sebelum penggantian gateway. Koreksi runtime `DB_HOST=127.0.0.1` dicadangkan serta diverifikasi checksum terpisah. |
| Routing | `/index.php?route=/pages/public/home.html`; root domain dan `/index.php` mengarahkan peninjau ke beranda dengan mode query. Tidak memerlukan rewrite Nginx atau PATH_INFO. |
| Penyimpanan | HTML, source, vendor, konfigurasi database dan hash peninjau berada pada rilis privat di luar folder domain. Public root memuat entry point permanen serta aset statis. |
| Akses | Dokumen storefront/staf memerlukan akun peninjau Basic; kredensial salah ditolak. HTML diberi noindex dan no-store. Aset tidak mengandung rahasia dan dapat diakses langsung. |
| Domain | DNS/HTTPS domain nyata berhasil; verifikasi TLS tidak dimatikan dan IP FTP tidak dipakai sebagai pengganti origin HTTPS. |
| Pelestarian | Backup publik tersedia pada `_rylva_green_private/manual-backups/20261122_062933_d10ba851`. Rilis lama, dua domain lain, upload dan `.well-known` dipertahankan oleh installer. |
| Database | PDO 2002 akibat host IP publik diselesaikan setelah pemilik membuktikan koneksi lokal. Endpoint bisnis HTTPS kini mengonfirmasi PDO, sesi, cookie aman dan CSRF. |

Admin hosting menolak perubahan Nginx. Mode query menggantikan rencana rewrite; paket akun menyesuaikan 116 skrip dan 54 dokumen pada salinan rilis. Pemilik menjalankan installer khusus CLI dari folder privat. Tidak ada installer/probe yang diakses melalui browser, impor SQL ulang, commit atau push.

## Pemeriksaan yang dijalankan

- **9 kelompok HTTP/render online lulus**, mencakup seluruh 54 dokumen HTML dengan status yang sesuai, akses anonim/salah kredensial, alias/query, error botani, berkas privat/dotfile, HEAD, penolakan POST pada dokumen statis, dan aset.
- Snapshot sembilan kelompok tersebut diperoleh setelah pemasangan manual. Pengulangan terakhir setelah koreksi host mengalami timeout HTTP; snapshot sebelumnya dipertahankan dengan tanggal aslinya, bukan diklaim sebagai kelulusan pengulangan terbaru.
- **14 pemeriksaan akun lulus online**: sembilan pemeriksaan API mencakup PDO/sesi/CSRF/kebijakan/akses anonim; empat kombinasi halaman Masuk/Daftar pada 1440/390 px dan pemeriksaan aset/exception browser lulus. Ini tidak menyelesaikan CAPTCHA atau mengirim email.
- Beranda, tampilan pemulihan akun anonim dan 404 dirender pada 1440 serta 390 px tanpa overflow, exception browser atau kegagalan aset. Screenshot login/daftar juga diperiksa.
- **10 kelompok navigasi pernah lulus pada rilis M0**. Pengulangan suite navigasi penuh setelah pemasangan M1 mengalami timeout browser dan belum dinyatakan lulus. Laporan lama tidak dipakai sebagai hasil rilis baru. Pemeriksaan halaman terpisah dan API berhasil; UAT navigasi akun tetap dilanjutkan bersama pemilik.
- Kedua suite tersebut juga lulus lokal pada PHP 8.2.36 dengan server tanpa rewrite. Lint 158 berkas PHP, 61 pemeriksaan fondasi lokal, 10 penjagaan deployment, pemeriksaan sintaks JavaScript dan npm audit lulus. Tes database fondasi memakai database uji lokal terisolasi.

Laporan terbaru: `storage/reports/staging/active-release.json`, `manual/package.json`, `manual/database-host-update.json`, `online/tests.json` serta `online/backend/api-tests.json` dan `tests.json`. `ftp-deployment.json` mencatat pemasangan FTP M0 terakhir, bukan identitas rilis manual aktif. `online/navigation.json` harus dibaca bersama tanggalnya karena masih memuat hasil M0. Screenshot berada pada `storage/reports/staging/online/`.

## Akses dan batas

Pemilik membaca akun peninjau dari `config/staging-review.local.json`, yang dikecualikan dari Git dan paket sumber. Jangan menaruh sandinya di chat/dokumentasi. Akun ini tetap menjadi lapisan akses staging dan terpisah dari sesi akun pelanggan.

URL lama yang langsung menuju `.html` dapat tetap 404 di Nginx; tautan aplikasi menggunakan entry point query. Tidak diperlukan perubahan konfigurasi hosting untuk mode ini. Perintah, tata letak dan batas rollback ada pada [runbook pemasangan](../runbook/hosting-installation-plan.md) serta [routing query](../runbook/dza-nginx-routing.md).

Pengguna mengonfirmasi struktur awal melalui phpMyAdmin: **MariaDB 11.8.6, 68 tabel, 10 view, 23 trigger, tujuh tabel inti**, serta empat kolom delta M1. [Run CI M0](https://github.com/RylVa000/RylVa_Green/actions/runs/44965848392) lulus empat job. [Fondasi M1](backend-security-m1.md) kini aktif pada staging dengan versi kebijakan `2026-10-18`; hasil CI M0 tidak dianggap sebagai kelulusan perubahan M1 yang belum di-push.

**Masih tersisa:** UAT registrasi/verifikasi email/pemulihan melalui provider nyata, cron retry, navigasi akun dan fitur akun/staf lanjutan. Checkout, pembayaran dan layanan M2–M8 belum menjadi terintegrasi hanya karena backend akun aktif.

Pemilik memasang [ZIP manual](../runbook/manual-file-manager-deployment.md) setelah 23 pemeriksaan instalasi/rollback lokal lulus. Backup hosting telah dibuat oleh installer; latihan rollback langsung di hosting belum dilakukan.
