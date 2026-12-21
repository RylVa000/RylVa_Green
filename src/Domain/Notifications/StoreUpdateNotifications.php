<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Notifications;

use PDO;

final class StoreUpdateNotifications
{
  private readonly BusinessNotifications $notifications;

  public function __construct(PDO $connection)
  {
    $this->notifications = new BusinessNotifications($connection);
  }

  public function run(): int
  {
    $products = "SELECT p.id AS productId, p.nama_produk AS name, p.slug_produk AS slug,
      CONCAT('store-new:', p.id) AS eventKey, 'Produk baru' AS title, 'Kini tersedia di katalog RylVa Green.' AS message
      FROM produk p WHERE p.status_produk = 'AKTIF' AND p.dibuat_pada >= TIMESTAMPADD(DAY, -7, UTC_TIMESTAMP())";
    $promotions = "SELECT p.id AS productId, p.nama_produk AS name, p.slug_produk AS slug,
      CONCAT('store-promo:', p.id, ':0:', p.waktu_mulai_diskon, ':', p.harga_diskon_rupiah) AS eventKey,
      'Promo tersedia' AS title, 'Harga promo sedang berlaku. Lihat penawaran di katalog.' AS message
      FROM produk p WHERE p.status_produk = 'AKTIF' AND p.memiliki_varian = 0
        AND p.harga_diskon_rupiah < p.harga_dasar_rupiah AND p.waktu_mulai_diskon <= UTC_TIMESTAMP()
        AND p.waktu_selesai_diskon > UTC_TIMESTAMP()
      UNION ALL SELECT p.id, CONCAT(p.nama_produk, ' · ', v.nama_varian), p.slug_produk,
        CONCAT('store-promo:', p.id, ':', v.id, ':', v.waktu_mulai_diskon, ':', v.harga_diskon_rupiah),
        'Promo tersedia', 'Harga promo sedang berlaku. Lihat penawaran di katalog.'
      FROM varian_produk v JOIN produk p ON p.id = v.produk_id WHERE p.status_produk = 'AKTIF'
        AND p.memiliki_varian = 1 AND v.status_varian = 'AKTIF' AND v.harga_diskon_rupiah < v.harga_rupiah
        AND v.waktu_mulai_diskon <= UTC_TIMESTAMP() AND v.waktu_selesai_diskon > UTC_TIMESTAMP()";
    $missing = "NOT EXISTS (SELECT 1 FROM antrean_keluar q WHERE q.kunci_idempotensi_kirim =
      CONCAT('business:', SHA2(CONCAT(updates.eventKey, ':', a.id), 256)))";
    $broadcast = $this->notifications->rows("SELECT updates.*, a.id, a.email FROM ($products UNION ALL $promotions) updates
      JOIN akun_pengguna a ON a.peran = 'CUSTOMER' AND a.status_akun = 'AKTIF' WHERE $missing
      ORDER BY updates.eventKey, a.id LIMIT 100");
    $wishlist = $this->notifications->rows("SELECT updates.*, a.id, a.email FROM (
      SELECT DISTINCT w.akun_pengguna_id AS owner, p.id AS productId, p.nama_produk AS name, p.slug_produk AS slug,
        CONCAT('store-stock:', w.akun_pengguna_id, ':', p.id, ':', DATE(DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 HOUR))) AS eventKey,
        'Stok wishlist menipis' AS title, 'Stok salah satu pilihan produk yang Anda simpan hampir habis.' AS message
      FROM daftar_keinginan w JOIN item_daftar_keinginan i ON i.daftar_keinginan_id = w.id
      JOIN produk p ON p.id = i.produk_id JOIN vw_stok_tersedia_checkout s ON s.produk_id = p.id
      AND (i.varian_produk_id IS NULL OR i.varian_produk_id = s.varian_produk_id)
      WHERE p.status_produk = 'AKTIF' AND s.stok_tersedia_untuk_checkout > 0
        AND s.stok_tersedia_untuk_checkout <= s.ambang_stok_rendah
      ) updates JOIN akun_pengguna a ON a.id = updates.owner AND a.peran = 'CUSTOMER' AND a.status_akun = 'AKTIF'
      WHERE $missing ORDER BY updates.eventKey, a.id LIMIT 100");
    foreach ([...$broadcast, ...$wishlist] as $event)
    {
      $this->notifications->publish($event, $event['eventKey'], 'N_19', $event['title'], $event['name'] . '. ' . $event['message'],
        '/pages/public/product-detail.html?product=' . rawurlencode($event['slug']), false);
    }
    return count($broadcast) + count($wishlist);
  }
}
