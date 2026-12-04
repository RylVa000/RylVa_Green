-- Apply once after the verified initial structure; preserve existing records.
ALTER TABLE sesi_login
  ADD COLUMN muatan_sesi MEDIUMBLOB NULL;

ALTER TABLE akun_pengguna
  ADD COLUMN counter_mfa_terakhir BIGINT UNSIGNED NULL,
  ADD COLUMN waktu_gagal_login_pertama DATETIME NULL,
  ADD COLUMN versi_profil INT UNSIGNED NOT NULL DEFAULT 1;
