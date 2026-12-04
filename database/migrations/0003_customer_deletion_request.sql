-- Apply once after 0002. Stores a customer request without deleting the account.
ALTER TABLE akun_pengguna
  ADD COLUMN waktu_permintaan_penghapusan DATETIME NULL;
