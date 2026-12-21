INSERT INTO slot_pengiriman
  (kode_slot, nama_tampil_slot, jam_mulai_wib, jam_selesai_wib, lead_time_minimum_jam,
    kuota_maksimum_pesanan_harian, urutan_tampil, status_aktif)
VALUES
  ('PAGI', 'Slot Pagi (08:00 - 12:00 WIB)', '08:00:00', '12:00:00', 4, 40, 1, 'AKTIF'),
  ('SIANG', 'Slot Siang (12:00 - 16:00 WIB)', '12:00:00', '16:00:00', 4, 50, 2, 'AKTIF'),
  ('SORE', 'Slot Sore (16:00 - 20:00 WIB)', '16:00:00', '20:00:00', 4, 40, 3, 'AKTIF')
ON DUPLICATE KEY UPDATE kode_slot = VALUES(kode_slot);
