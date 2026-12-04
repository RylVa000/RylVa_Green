# ADR-003 — Batas kegagalan login pelanggan

Status: disetujui pengguna pada 22 November 2026.

Baseline v2.6 memuat konflik: P-31 menyebut lima kegagalan per akun dan IP selama 15 menit; RL-01 menetapkan lima per akun dan dua puluh per IP. Pengguna memilih **20 per IP / 15 menit**; batas per akun tetap lima.

Implementasi RL-01 memakai dua penghitung terpisah. Keberhasilan login tidak menghapus anggaran kegagalan IP untuk akun lain. CAPTCHA diperlukan mulai percobaan setelah dua kegagalan sebelumnya. Akun yang mencapai lima kegagalan ditunda selama 15 menit; respons pembatasan menyertakan HTTP 429 dan Retry-After.

Keputusan ini berlaku pada pelanggan. RL-02 staf tetap lima per akun, sepuluh per IP selama 15 menit, penundaan akun 30 menit, dan MFA wajib. Penghitung kegagalan password dan MFA berbagi anggaran akun/IP staf. Header X-Forwarded-For dari klien biasa tidak dipercaya.

Konfigurasi privat menggunakan `loginIpFailureLimit: 20`, dipetakan menjadi `AUTH_LOGIN_IP_LIMIT`. Tes HTTP memeriksa batas akun, batas IP lintas akun, dan upaya melewati batas dengan header IP palsu. Keputusan ini tidak mengubah aturan bisnis lain atau menandai M1 selesai.
