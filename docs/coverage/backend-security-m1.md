# M1 — Fondasi akun dan keamanan server

Lanjutan 24 November: dua pemegang bootstrap telah divalidasi privat. OIDC
pelanggan dan penautan Google telah diimplementasikan pada server/UI lokal,
dengan bukti token dan HTTP/browser sintetis. Lihat
[kontrak Google](../architecture/google-oidc.md). Flag belum diaktifkan pada
hosting; UAT layanan nyata serta gerbang M1 lainnya masih terbuka.

Pembaruan 24 November 2026: konfigurasi privat Google/Midtrans sudah terisi,
Server Key dan pembuatan Snap Sandbox teruji tanpa pembayaran. Runtime dan
pemetaan `.env` privat memakai validasi yang sama; flag integrasi tidak
otomatis aktif. Bootstrap dua SuperAdmin melalui CLI tersedia dan diuji
lokal, tetapi identitas pemegang akun serta penerapan hosting masih menunggu.
Lihat [bukti lanjutan M1](backend-account-access-m1.md). Ini tidak menutup
OIDC nyata, checkout/webhook aplikasi, audit atau seluruh M1.

Pembaruan lokal 23 November 2026: UI login/enrollment staf, kode cadangan sekali
pakai, buku alamat persisten dan perubahan email dengan OTP telah ditambahkan.
Lihat [bukti lanjutan M1](backend-account-access-m1.md). Ini belum dideploy dan
tidak menutup seluruh M1; catatan hosting 22 November di bawah tetap riwayat.

Status 22 November 2026: **dikerjakan**. Rilis akun `20261122_062933_d10ba851` sudah dipasang pemilik dan backend akun aktif pada staging terlindungi. PDO, sesi, CSRF dan halaman akun sudah diperiksa melalui HTTPS. Modul bisnis lain tetap mengikuti status pratinjau; seluruh M1 dan integrasi layanan eksternal belum dinyatakan selesai.

## Bagian yang sudah diimplementasikan

- Hash kata sandi Argon2id; fallback bcrypt dengan prahash SHA-384 untuk menghindari pemotongan password Unicode panjang. Pemeriksaan password umum/bocor menggunakan kontrak yang dapat diuji; adapter produksi memakai HIBP k-anonymity melalui HTTPS.
- Sesi PHP disimpan pada `sesi_login`, hanya hash SID yang menjadi identitas pencarian. Cookie pelanggan/staf berbeda, Secure, HttpOnly dan SameSite Lax/Strict; regenerasi saat autentikasi/MFA; revokasi saat logout/reset; batas sesi bersamaan mengikuti baseline.
- CSRF berbasis sesi dan pemeriksaan origin yang persis sama, respons JSON no-store, ID permintaan buatan server, pembatasan ukuran input autentikasi.
- Penghitung laju MySQL atomik dengan anggaran email/IP terpisah dan anggaran jam/hari terpisah. [ADR-003](../adr/ADR-003-customer-login-rate-limit.md) mencatat pilihan pengguna: pelanggan 20 kegagalan/IP dan 5/akun setiap 15 menit. Staf memakai RL-02.
- Registrasi pelanggan, verifikasi kode enam digit, login/logout, permintaan verifikasi, pemulihan dan penggantian password. Status/peran diperiksa server; reset mencabut seluruh sesi dan tidak melakukan login otomatis. Token reset berada di fragment tautan email lalu divalidasi melalui POST; token mentah tidak disimpan pada tabel kode verifikasi.
- Login staf dengan tahap MFA yang belum memberikan akses akun; rahasia TOTP terenkripsi, validasi RFC 6238 dan pencegahan pemakaian ulang counter.
- Outbox email akun dalam transaksi yang sama dengan perubahan akun. Body OTP/reset terenkripsi, pesan kedaluwarsa dibatalkan, body rahasia dihapus setelah terkirim, kegagalan SMTP dicatat secara generik dan dijadwalkan ulang. Setelah commit dan penutupan sesi, dispatcher mencoba ID pesan baru tanpa menunggu cron; pada PHP-FPM pekerjaan ini dijalankan setelah respons selesai. Cron tetap memulihkan pengiriman yang gagal.
- `bin/cron/notification-retry.php` memproses email akun melalui SMTP terenkripsi. Worker hanya CLI, dibatasi jumlah/durasi dan disertakan di area privat paket staging. Belum mencakup seluruh katalog notifikasi bisnis.
- UI autentikasi kini memiliki adapter server untuk masuk, daftar, verifikasi, kirim ulang kode, pemulihan dan reset. Adapter dipilih hanya ketika HTML ditandai backend aktif; kegagalan HTTP maupun skrip yang hilang tidak mengalihkan pengguna ke simulasi.
- Widget Turnstile dimuat langsung dari layanan melalui explicit rendering, mendukung kegagalan pemuatan, muat ulang, kedaluwarsa, reset setelah percobaan dan ukuran compact pada wadah sempit. Kode mengikuti [dokumentasi client Cloudflare](https://developers.cloudflare.com/turnstile/get-started/client-side-rendering/). Token hanya disimpan dalam memori dan tetap diverifikasi server.
- Profil pelanggan mengambil identitas serta sesi miliknya dari server. Nama/nomor HP dapat diubah dengan revisi optimistis; konflik dan CSRF mempertahankan draft untuk ditinjau. Kata sandi memerlukan verifikasi ulang, mencabut sesi lain dan mengantrekan N-17. Pemilik dapat mencabut sesi perangkat lainnya; ID sesi milik pelanggan lain tidak dapat digunakan.
- Nama/nomor HP, perubahan kata sandi dan pencabutan sesi mencatat peristiwa keamanan tanpa password atau isi pribadi. Ini belum menggantikan implementasi rantai `log_audit` untuk tindakan sensitif proyek secara menyeluruh.
- Pemilik menetapkan naskah kebijakan final pada 22 November 2026 dan meminta versi privasi terbaru. Tanggal pembaruan yang ditemukan pada dokumen adalah 18 Oktober 2026; ID persetujuan yang digunakan ialah `2026-10-18`. `config/policy-release.php` mengikat versi tersebut ke isi utama privasi dan ketentuan, bukan ke perubahan layout. Registrasi ditolak bila versi yang disetujui sudah tidak sama atau isi naskah berubah tanpa rilis baru. Setelah konflik, checkbox persetujuan dikosongkan dan draft formulir dipertahankan.

## Kontrak UI dan API yang tersedia

Pengecualian respons pemulihan pada 23 November 2026: sesuai permintaan pemilik,
email tanpa akun pelanggan menghasilkan `EMAIL_NOT_REGISTERED`/HTTP 422 dan
halaman dengan tombol kembali. Tidak ada token atau email dibuat. Batas RL-05
tetap sama; anggaran habis menghasilkan HTTP 429 sebelum pemeriksaan akun.
Keputusan dan konsekuensi terhadap non-enumerasi tercatat pada
[ADR-004](../adr/ADR-004-recovery-email-not-registered.md).

| Endpoint | Perilaku |
| --- | --- |
| `GET /auth/config` | CSRF sesi, challenge yang tersedia, public site key CAPTCHA dan capability registrasi. Tidak mengembalikan rahasia layanan. |
| Route `/auth/*` yang terdaftar | Alur akun sebagaimana dirinci di atas. Respons memisahkan hasil nyata dari preview. |
| `GET /me` | Profil pemilik sesi pelanggan, capability aktual, revisi dan daftar sesi dengan prefiks IP; tidak memuat hash password/SID. |
| `PATCH /me` | Perubahan nama dan telepon mengikuti kontrak profil A.8; `expectedVersion` wajib. Konflik mengembalikan 409, bukan menimpa perubahan. |
| `POST /me/password` | Endpoint tambahan untuk tindakan kata sandi yang sudah ada pada UI; memerlukan password saat ini, konfirmasi, kebijakan password dan revisi terbaru. |
| `POST /me/sessions/revoke` | Endpoint tambahan aktivitas login; hanya sesi pelanggan yang sama, bukan perangkat saat ini. ID asing/tidak tersedia memberi 404 yang sama. |

Seluruh mutasi memerlukan CSRF/origin yang cocok. RL-15 membatasi permintaan dinamis akun, selain batas khusus autentikasi. Perubahan nama/telepon hanya menulis kolom yang diizinkan; identitas pemilik selalu berasal dari sesi server. Alamat, perubahan email, penghapusan dan OAuth tidak diiklankan sebagai capability yang sudah terhubung.

State baru yang diverifikasi: pemuatan awal gagal, API tidak tersedia, draft tertahan, CSRF kedaluwarsa dengan pemuatan konteks ulang, CAPTCHA wajib/gagal/ulang/kedaluwarsa, email baru mengantre, reset token invalid/sekali pakai, script adapter tidak tersedia dan profil anonim. Tindakan ganda tetap dicegah oleh UI yang sudah ada. Reset menghapus fragment rahasia dari history, menyimpannya dalam memori dokumen dan mengirimkannya pada body POST.

## Bukti yang dijalankan

| Pemeriksaan | Hasil lokal |
| --- | --- |
| Fondasi keamanan | 42 pemeriksaan lulus pada PHP 8.2.36: password Unicode termasuk fallback bcrypt, CSRF, enkripsi/tamper/rotasi, vektor RFC TOTP, counter laju, sesi/revokasi/expiry dan penolakan objek serialized. |
| Alur HTTP MySQL 8.4.3 | 101 pemeriksaan lulus melalui server PHP nyata dan database baru terisolasi, termasuk profil, kepemilikan, pencabutan, batas lima sesi, versi persetujuan dan email pertama tanpa cron. |
| Alur HTTP MariaDB 11.8.6 | 101 pemeriksaan yang sama lulus pada engine yang sesuai hosting. |
| Rilis kebijakan | Delapan pemeriksaan lulus: versi/config, fingerprint isi, metadata, perubahan layout, dokumen hilang dan perubahan isi yang belum disetujui. |
| Browser backend | 30 pemeriksaan lulus pada masing-masing mode langsung/query: daftar → kode email → profil → perubahan → logout → pemulihan → reset → login, desktop/390 px, kegagalan CAPTCHA/API/CSRF, skrip hilang, persetujuan versi lama dan navigasi akun yang tidak dipengaruhi storage pratinjau lama. |
| Regresi pratinjau | Formulir autentikasi lulus; akun lulus 40 skenario, 18 kelompok pemeriksaan dan 35 screenshot. Mode simulasi tetap terpisah dari backend. |
| Regresi fondasi PHP | 61 pemeriksaan lulus setelah perubahan kontrak HTTP. |
| Audit Composer | Tidak ditemukan advisori keamanan pada dependensi terkunci; validasi memberi peringatan metadata lisensi proyek yang belum ditetapkan. |

Tes HTTP mencakup SID buatan penyerang, CSRF/origin, metode/media/JSON/ukuran input, consent, CAPTCHA wajib, registrasi duplikat, OTP salah/sekali pakai, reset dan revokasi sesi, pemisahan peran, MFA/replay, batas login lintas akun, spoofing IP, serta pemulihan outbox.

Tes memakai transport email lokal, verifier CAPTCHA fixture dan pemeriksa kebocoran fixture yang diinjeksi pada router di `tests/fixtures/`. Fixture bukan konfigurasi produksi dan tidak dimasukkan ke paket rilis. Email fixture, cookie, kode, token, kunci dan kredensial database uji tidak disertakan pada artefak laporan CI. Kelulusan ini belum membuktikan SMTP, Turnstile atau HIBP nyata berhasil dari hosting.

Perintah: `php tests/integration/security-foundation.php`, `node tools/testing/verify-auth-http.cjs mysql`, `node tools/testing/verify-auth-http.cjs mariadb`, `node tools/testing/verify-auth-browser.cjs`, `node tools/testing/verify-auth-browser.cjs --query` dan `node tools/testing/verify-auth-preview.cjs`. Runner backend mengimpor struktur baru ke database bernama acak pada listener loopback terisolasi, memeriksa identitas server, lalu menerapkan delta M1. Tidak membaca konfigurasi database hosting. Runner preview terpisah mempertahankan mode simulasi yang sudah tersedia.

Laporan lokal: `storage/reports/foundation/security-tests.json`, `policy-release.json`, `auth-http-mysql.json`, `auth-http-mariadb.json`, `auth-browser/tests.json`, `auth-browser/query/tests.json` dan `auth-preview/tests.json`. Screenshot backend berada bersama laporan browser. Pemeriksaan visual mempertahankan komposisi botani, token, shell dan responsivitas halaman; gambar widget pada tes memakai transport/provider fixture yang terpisah dari produksi. Hallmark mendapati nol temuan Floor; preferensi terhadap permukaan putih dan tinggi tombol Google tetap mengikuti desain yang disetujui. Pemeriksaan otomatis tidak dinyatakan sepenuhnya bersih karena temuan preferensi tersebut masih tercatat. Workflow CI telah ditambah; perubahan terbaru belum dijalankan pada GitHub dan tidak mewarisi status hijau run M0.

## Konfigurasi dan aktivasi yang belum selesai

1. `config/backend.local.json` tetap privat dan diabaikan Git; backend akun sudah aktif pada rilis manual yang dipasang pemilik. SMTP/Turnstile telah diisi dan `policyVersion` ialah `2026-10-18`. SMTP lolos TLS/autentikasi dari pengembangan tanpa pesan; SMTP dari hosting, deliverability dan tantangan manusia Turnstile tetap memerlukan UAT.
2. Naskah kebijakan telah disetujui pemilik dan versinya sudah terikat pada dokumen. `TEST-v1` hanya dipakai fixture; tidak menjadi persetujuan pengguna produksi. Perubahan isi naskah berikutnya memerlukan versi yang disetujui kembali.
3. Impor awal hosting dikonfirmasi: MariaDB 11.8.6, 68 tabel, 10 view, 23 trigger, tujuh tabel inti. Empat kolom delta M1 tersedia dengan tipe yang sesuai. PDO dari aplikasi web telah berhasil setelah hanya `DB_HOST` diubah ke `127.0.0.1`, berdasarkan uji koneksi terminal pemilik. Backup konfigurasi dan checksum disimpan privat; data bisnis tidak dimigrasi atau diubah oleh perbaikan host.
4. Adapter UI pelanggan, widget CAPTCHA, fragment reset dan izin kepemilikan profil/sesi sudah tersedia serta diuji lokal. Guard halaman secara menyeluruh, penghubungan UI staf, perubahan email, alamat, penghapusan, pemulihan MFA dan OAuth masih tersisa. Akun awal staf dan dua SuperAdmin belum disiapkan.
5. Cron hosting, SMTP nyata, DNS email dan penyampaian kode perlu diuji; worker yang tersedia belum dijalankan pada server hosting. Tidak ada email sungguhan dikirim oleh tes lokal.
6. Jangan mengaktifkan flag backend hanya karena tabel awal sudah diimpor. Koordinasikan backup, pemeriksaan delta skema, konfigurasi layanan dan integrasi UI terlebih dahulu.

## Upaya aktivasi 22 November

Paket `20261122_055422_88e7c55e` telah disiapkan: 694 berkas sumber dan 699 entri transfer, termasuk konfigurasi privat. Pemeriksaan salinan rilis mengonfirmasi flag akun aktif, transport SMTP terkonfigurasi dan fingerprint kebijakan `2026-10-18` valid setelah adaptasi query. Paket ini **belum diunggah atau diaktifkan**.

Login/listing FTP berhasil, tetapi transfer data berulang kali timeout dengan berkas parsial. Percobaan PHP cURL, klien FTP standar dan cURL Windows tidak memberikan transfer stabil; keberhasilan beberapa unduhan tidak dianggap cukup untuk aktivasi. Rilis lama dan jurnal aktif dipertahankan. Tidak ada installer/probe PHP, perubahan database hosting, akun uji atau email sungguhan yang dibuat. Penyesuaian transport percobaan dibersihkan; masalah transfer tetap perlu diselesaikan sebelum deployment.

`tools/testing/verify-backend-staging.cjs` memeriksa endpoint bisnis permanen, sesi anonim, CSRF, versi kebijakan dan render login/daftar. Runner tidak membuat pelanggan, mengirim email atau menyelesaikan CAPTCHA. Sembilan pemeriksaan API telah lulus setelah perbaikan host database; render empat kombinasi halaman/ukuran juga lulus tanpa overflow, exception browser atau kegagalan aset pihak pertama. Laporan memisahkan bukti API dari render/provider agar kegagalan browser tidak menghilangkan bukti koneksi yang sudah dijalankan.

Pemilik kemudian meminta jalur File Manager/Web Terminal. Paket manual `20261122_062933_d10ba851` disiapkan dengan vendor, konfigurasi privat, routing query, checksum, backup dan rollback terminal. **23 pemeriksaan pemasangan lokal lulus**. Pemilik memasangnya di Linux hosting; screenshot terminal mengonfirmasi rilis serta backup, dan HTTPS mengonfirmasi gateway baru. Setelah koreksi host database, backend akun merespons normal. Langkah pemilik serta status UAT ada pada [runbook manual](../runbook/manual-file-manager-deployment.md).
