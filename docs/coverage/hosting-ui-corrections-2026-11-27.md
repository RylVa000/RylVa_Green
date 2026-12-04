# Perbaikan UI setelah pemasangan UAT

Pemilik mengonfirmasi beranda dan halaman login hosting tampil tanpa error
aplikasi setelah rilis 20261127_062701_339ab190 dipasang. Ctrl+F5 hanya memuat
ulang halaman; tidak ada pemberitahuan khusus yang seharusnya muncul.
Screenshot pemilik kemudian menunjukkan empat masalah yang ditangani bersama:
badge keranjang 2 sebelum memilih produk, badge stok mobile turun, strip bawah
foto autentikasi, dan kualitas foto login/register.

## Perubahan

- Keranjang biasa berawal kosong. Dua item fixture hanya dipakai workbench cart
  lokal yang diminta eksplisit. Penyimpanan guest v1 dan pilihan yang sudah ada
  dipertahankan, tidak dihapus/dimigrasikan diam-diam.
- Sebanyak 29 header HTML mulai dengan 0 tersembunyi dan label Keranjang kosong.
  Helper bersama memperbarui visibilitas dan jumlah unit secara konsisten pada
  homepage, katalog, detail, wishlist, keranjang, halaman informasi dan peracik.
  Pembaca keranjang juga dimuat pada akun, checkout, pesanan, detail pesanan
  dan pembayaran agar jumlah yang sudah tersimpan bertahan lintas halaman.
- Badge stok mobile memakai top 14px relatif kartu, setara inset 6px dari foto,
  menggantikan offset 96px. Posisi desktop tetap di samping heading.
- Scene autentikasi backend memakai minimal 100dvh ketika catatan pratinjau
  disembunyikan. Potongan tinggi 34/52px tetap berlaku pada pratinjau dengan
  catatan terlihat. Foto desktop mengikuti seluruh tinggi scene.
- Foto dekoratif dibuat ulang melalui built-in imagegen dengan referensi lama:
  `login-garden-hd-v2.png` 1024×1536 dan `register-garden-hd-v2.png` 941×1672.
  Ini rekonstruksi dekoratif, bukan ekspor Figma baru atau foto produk nyata.
  Aset asli tetap tersimpan. Dimensi native, hash dan prompt tercatat pada
  `public/assets/images/auth/provenance.json` serta
  `docs/design/assets/auth-garden-hd-prompts-2026-11-27.txt`.

## Validasi lokal

- `verify-cart-stock-ui.cjs`: 39 pemeriksaan; awal kosong, tambah satu item,
  reload/navigasi, cart v1 lama tiga unit, empty state, fixture lokal eksplisit,
  tujuh viewport 320–1440px, geometri stok/diskon dan tidak ada error browser.
- `verify-auth-artwork-ui.cjs`: 11 pemeriksaan, dua halaman × lima viewport
  320–1920px, sumber foto baru, minimum scene dan strip bawah. Flag CSS backend
  disimulasikan setelah render pratinjau; tidak mengirim formulir autentikasi
  atau menghubungi provider. Tangkapan memakai reduced motion agar stabil.
- Regresi keranjang: 19 kelompok, termasuk 49 skenario development, konflik
  tab, persistensi, quantity, hapus, offline, batas, konten panjang dan mobile.
- Regresi jarak kartu: empat kelompok, delapan viewport 320–1920px dan empat
  kondisi data ekstrem. Impeccable shot juga menangkap 390×844 dan 1440×900.
- Inspeksi visual PNG mobile/desktop memastikan badge di pojok foto serta
  foto login/register mencapai dasar scene. Perangkat fisik belum diuji.
- `verify-ui-updater.cjs`: 13 kasus orkestrasi Git Bash, checksum PHP asli,
  installer/audit/curl mock tanpa jaringan; jangkar id 7 dipertahankan dan tidak
  ada --initialize-anchor. Kegagalan menjaga maintenance, perubahan gateway
  pihak lain tidak ditimpa, drift env/migrasi/ID/checksum dihentikan.

## Paket

Rilis baru **20261127_091648_d11c6766**, profil shared-account-uat.
ZIP privat pemilik di `storage/reports/staging/manual/`:
`rylva-manual-deploy-20261127_091648_d11c6766.zip`, 31.491.984 byte,
793 payload/798 entri. SHA-256:
`7c83b05dc2233c2b8478509736d975abf75fce8cdda420e713845b2480764519`.

Tes instalasi/rollback lokal **33 pemeriksaan** lulus dan terikat checksum ZIP.
146 file PHP runtime yang sudah ada, empat migrasi dan env privat sama persis
dengan paket parent yang terpasang. Ada utilitas offline tambahan dari tahap
persiapan migrasi; tidak mengubah endpoint atau skema. Tidak ada migrasi baru.
ZIP berisi .env aktual sehingga hanya diunggah/diekstrak pada folder privat.

`update-existing-uat.sh` di root paket menerima folder induk domain dan ID rilis
lama. Script memeriksa checksum sendiri, gateway parent, kesamaan env/migrasi,
rantai/jangkar lama dan koneksi paket; mencadangkan gateway/jangkar privat,
mengonfirmasi HTTP 503, memanggil installer, menyalin jangkar lama lalu melakukan
verifikasi normal. Tidak menginisialisasi ulang baseline atau menjalankan DDL.
Jika gagal setelah maintenance, gateway yang masih dikenali dikembalikan ke
503. ID rilis yang sudah dipakai tidak ditimpa; jangan mengulang installer
setelah kegagalan tanpa memeriksa tahapnya.

Pemilik kemudian menjawab "sudah" setelah instruksi pemasangan dan pemeriksaan
UI rilis 20261127_091648_d11c6766. Pembaruan dicatat selesai menurut pemilik;
output terminal rinci dan hasil tiap pemeriksaan visual belum disertakan.
Bukti terpisah di hosting-owner-ui-update.json mempertahankan perbedaan ini.
Tidak ada upload, SQL hosting, pengiriman email atau perubahan server oleh
agen. Pemilik selanjutnya mengirim waktu server WIB +0700, verifier audit
valid true/checked 0/anchor used, dan worker email processed 0/scope account-email.
Tes worker manual ini tercatat pada hosting-owner-worker-check.json. Cron
terjadwal dan UAT registrasi/verifikasi/login/reset email menjadi tindak lanjut.
processed:0 pada worker bukan bukti SMTP AUTH atau penerimaan email. Isolasi
audit produksi belum terpenuhi.
