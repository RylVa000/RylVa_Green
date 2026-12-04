Bantuan guru sesudah pengujian manual hosting, 27 November 2026.

Kit ini menggantikan draft Nginx-only dan daftar kebutuhan luas sebelum tes.
Tidak berisi password/API key, environment aktif atau ZIP aplikasi.

Isi:
- pesan-guru.txt: pesan siap kirim.
- nginx-rewrite.conf.example: contoh untuk digabungkan ke vhost yang ada.
- hasil-tes.txt: ringkasan bukti yang dikirim pemilik.
- audit-privileges.proposed.json: usulan identitas akun tanpa password.
- privilege-plan-example.sql.txt: bahan review, bukan SQL siap impor.
- catatan-cutover.md: urutan, batas pengujian dan pengamanan akses lama.

Guru membantu Nginx dan bagian administrasi akun/grant/definer audit.
PHP CLI, cron dan egress sudah lulus; tidak perlu diaktifkan ulang.
Pengembang menangani instalasi aplikasi, environment, backup, migrasi biasa,
jadwal cron dan UAT. Pemisahan kode verifier/jangkar dari user web diminta
sebagai konfirmasi dukungan penguatan audit produksi, belum sebagai fitur
yang dinyatakan tersedia atau gagal diuji.

Sepakati satu maintenance window: pemilik backup/preflight dan menerapkan
migrasi yang belum ada, guru mengatur hak/definer, lalu pemilik memasang file/
config dan memverifikasi hasil sebelum membuka trafik. SQL contoh memerlukan
objek migrasi 0005; jangan dijalankan sebelumnya. Tinjau nama/host akun dahulu.
Runtime/verifier dibuat sebagai akun baru melalui kanal privat; SQL contoh
membuat writer/owner terkunci. Jangan menambahkan grant global ke aplikasi.

ZIP aplikasi sebelumnya tidak berubah. Paket masih mendukung mode query,
sehingga rewrite bukan prasyarat akses index.php?route=....
