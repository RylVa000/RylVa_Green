-- Read-only UAT diagnosis. Explicit schema avoids the previous default-schema issue.
-- No recipient, password, code, token, message body or raw provider error is selected.
SELECT
  id,
  status_pengiriman_pesan AS deliveryStatus,
  jumlah_percobaan_kirim AS attempts,
  CASE
    WHEN status_pengiriman_pesan IN ('MENUNGGU_KIRIM', 'SEDANG_DIKIRIM', 'GAGAL_SEMENTARA')
      AND waktu_percobaan_berikutnya <= UTC_TIMESTAMP() THEN 1
    ELSE 0
  END AS retryDue,
  waktu_terkirim IS NOT NULL AS sentRecorded,
  CASE
    WHEN pesan_kesalahan_terakhir IS NULL THEN NULL
    WHEN pesan_kesalahan_terakhir = 'AUTH_MAIL_DELIVERY_FAILED'
      THEN 'AUTH_MAIL_DELIVERY_FAILED'
    WHEN pesan_kesalahan_terakhir = 'AUTH_CHALLENGE_EXPIRED'
      THEN 'AUTH_CHALLENGE_EXPIRED'
    ELSE 'DETAILS_WITHHELD'
  END AS errorCode
FROM berryl_rylva_green.antrean_keluar
WHERE kunci_idempotensi_kirim LIKE 'email-change-%'
ORDER BY id DESC
LIMIT 5;
