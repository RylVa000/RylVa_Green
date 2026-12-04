# Urutan bantuan dan batas pengujian

Pemilik menyiapkan semua berkas dan migrasi. Guru hanya menangani operasi
administratif yang tidak tersedia melalui hak akun yang ditunjukkan.

1. Konfirmasi nama/host akun pada JSON dan sepakati satu maintenance window.
2. Pemilik menutup penulis/cron, membuat backup dan menjaga jangkar audit.
   Preflight stok/audit serta migrasi yang belum ada dikerjakan pemilik.
   DDL belum dijalankan pada hosting; hak schema yang terlihat tidak menghapus
   kemungkinan pembatasan server lain. Jangan mengimpor ulang struktur awal.
3. Setelah objek migrasi 0005 tersedia, guru meninjau/menjalankan bagian
   akun/grant/definer audit yang membutuhkan administrator. Runtime/verifier
   harus baru tanpa role/grant luas, dengan password melalui kanal privat.
   Writer/owner dibuat terkunci. SQL contoh belum melakukan penataan akun lama.
4. Pemilik memasang file/config dan memakai runtime baru, memeriksa kedua
   privilege gate serta rantai/jangkar, lalu memasang cron aplikasi dan UAT.
   Jangan membuka trafik sebelum pasangan kode/skema/grant sesuai.
5. Sesudah runtime pengganti tervalidasi, tinjau akun lama dengan hak DDL.
   Kredensial yang masih berlaku tidak boleh tertinggal pada rilis/ZIP/config
   yang dapat dibaca user web. Menukar DB_USER pada .env aktif saja belum
   mencabut akses melalui kredensial lama. Operator mengatur pembatasan akun
   atau pergantian kredensial dan menyimpan akses migrasi di luar kendali web.
   Jangan mencabut akun yang masih dipakai sebelum pengganti dan pemulihan siap.

Untuk penguatan audit produksi, kode verifier, environment, jangkar dan parent
directory perlu dilindungi dari penggantian oleh user web. User verifier
terpisah belum memberi isolasi jika ia mengeksekusi PHP/autoloader yang dapat
diubah web, atau jika direktori jangkar dapat diganti melalui parent yang
ditulis web. Jika host mendukung lingkungan terpisah, pengembang menyiapkan
runtime verifier untuk ditempatkan pada lokasi yang dikendalikan operator.
Jika belum didukung, catat batasnya dan simpan jangkar tepercaya di luar kendali
web; jangan mengklaim isolasi independen sudah tersedia.

Rewrite opsional untuk mode query. Contoh Nginx perlu digabungkan ke vhost
yang ada, mempertahankan TLS/ACME dan handler PHP-FPM. nginx -t dilakukan pada
konfigurasi gabungan sebelum reload.

Hasil cron lulus hanya membuktikan pemasangan dan eksekusi PHP sementara serta
pembersihannya. HTTPS HEAD/SMTP STARTTLS membuktikan koneksi tanpa AUTH/email;
konfigurasi provider dan worker aplikasi masih harus diuji setelah pemasangan.
Rollback installer hanya memulihkan file publik, bukan database/grant.
