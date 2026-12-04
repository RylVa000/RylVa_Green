# Gangguan akses hosting — 30 November 2026

Zona waktu Asia/Jakarta. Status: **AKSES BELUM PULIH; PENYEBAB BELUM DIPASTIKAN**.

## Bukti

- Pemilik menunjukkan `ERR_CONNECTION_TIMED_OUT` pada domain dan panel
  `http://103.52.110.218/login`, lalu mengonfirmasi panel tidak terbuka.
- Pemilik kemudian melaporkan perangkat lain menampilkan
  `ERR_ADDRESS_UNREACHABLE`, lalu mengonfirmasi perangkat kedua memakai
  **Wi-Fi yang sama**. Selanjutnya pemilik menguji jaringan seluler dan
  melaporkan hasil tetap unreachable. Kegagalan sekarang dilaporkan pada
  Wi-Fi dan jaringan seluler; operator seluler serta URL yang diuji ulang
  tidak disebutkan terpisah. Jangan meminta ulang tes pergantian jaringan
  yang sama sebagai langkah awal.
- Speedtest pemilik menunjukkan koneksi umum tersedia, sekitar 537 Mbps
  unduh dan 48 Mbps unggah. Ini belum membuktikan jalur menuju hosting sehat.
- Pemeriksaan DNS pada lingkungan pemeriksaan mengembalikan A
  `rylvagreen.biz.id -> 103.52.110.218`.
- HEAD ke `https://rylvagreen.biz.id/`, `http://rylvagreen.biz.id/` dan
  `http://103.52.110.218/dashboard` masing-masing berakhir dengan curl 28,
  connection timeout sekitar lima detik, HTTP `000`; tidak ada respons HTTP.
  Batas koneksi lima detik dan batas total sepuluh detik.
- Pemeriksaan awal dalam sandbox gagal karena pembatasan akses jaringan/DNS;
  hasil itu bukan bukti gangguan DNS hosting. Bukti koneksi di atas berasal
  dari pengulangan dengan akses jaringan diizinkan. Tool pembaca web juga
  tidak dapat membuka situs, tanpa rincian yang cukup untuk diagnosis.

## Kesimpulan sementara dan tindak lanjut

Domain masih mengarah ke alamat yang dikenal, sedangkan website dan panel
tidak terjangkau pada pemeriksaan ini. Dugaan mengarah ke server, layanan web,
firewall atau jalur jaringan menuju hosting. Belum terbukti server mati,
Nginx berhenti, DNS salah, IP pemilik diblokir atau kode aplikasi rusak.

Pemilik telah melaporkan kegagalan melalui jaringan seluler juga. Langkah
berikutnya adalah melaporkan kepada administrator agar memeriksa status
server dari console/provider, IP publik, jaringan/firewall serta layanan
web port 80/443. Dugaan gangguan pada server atau jalur menuju hosting
makin kuat; akar masalah belum terkonfirmasi. Tidak ada dasar untuk mengubah
DNS, memulihkan database atau membangun ulang aplikasi dari gejala ini saja.

UAT hosting dilanjutkan setelah akses pulih. Jangan menyimpulkan deploy gagal
atau membangun ulang paket karena gangguan koneksi ini. ID rilis hosting
terbaru tetap belum dikonfirmasi; hasil pencabutan sesi STAF-03 yang telah
diterima tetap berlaku sebagai riwayat. Tidak ada perubahan server, restart,
upload, SQL, autentikasi atau pesan kepada administrator oleh agen.
