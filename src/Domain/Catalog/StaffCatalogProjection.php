<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

final class StaffCatalogProjection
{
  public function __construct(private readonly ProductRepository $repository)
  {
  }

  public function read(array $query): array
  {
    $search = TaxonomyInput::text($query + ['q' => ''], 'q', 0, 100);
    $status = $this->choice($query, 'status', ['all', 'active', 'inactive', 'limited', 'expired'], 'all');
    $availability = $this->choice($query, 'availability', ['all', 'attention', 'low', 'empty', 'available'], 'all');
    $handling = $this->choice($query, 'handling', ['all', 'perishable', 'durable'], 'all');
    $sort = $this->choice($query, 'sort', ['attention', 'name', 'priceLow', 'recent'], 'attention');
    $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
    if ($page === false)
    {
      TaxonomyInput::fail('Halaman produk tidak valid.');
    }
    $locations = $this->repository->stockLocations();
    $location = ($query['location'] ?? '') === '' ? null : TaxonomyInput::id($query['location']);
    if ($location !== null && !in_array($location, array_map(static fn (array $row): int => (int) $row['id'], $locations), true))
    {
      TaxonomyInput::fail('Lokasi stok tidak tersedia.');
    }
    $skus = $this->skuSql($location);
    $totals = "(SELECT productId, COUNT(*) AS variantCount, SUM(active) AS activeSkus,
      MIN(CASE WHEN active = 1 THEN price END) AS minPrice,
      MAX(CASE WHEN active = 1 THEN price END) AS maxPrice,
      SUM(CASE WHEN active = 1 AND available = 0 THEN 1 ELSE 0 END) AS emptyCount,
      SUM(CASE WHEN active = 1 AND available = 0 AND expiredBatchQty > 0 THEN 1 ELSE 0 END) AS expiredEmptyCount,
      SUM(CASE WHEN active = 1 THEN expiredBatchQty ELSE 0 END) AS expiredBatchTotal,
      MIN(CASE WHEN active = 1 THEN nextExpiryDate END) AS nearestExpiryDate,
      MAX(CASE WHEN active = 1 THEN latestExpiredDate END) AS latestExpiredDate,
      SUM(CASE WHEN active = 1 AND available > 0 AND available <= lowStock THEN 1 ELSE 0 END) AS lowCount,
      SUM(CASE WHEN active = 1 THEN available ELSE 0 END) AS available
      FROM $skus s GROUP BY productId)";
    $source = " FROM produk p LEFT JOIN $totals x ON x.productId = p.id";
    $where = ' WHERE 1 = 1';
    $values = [];
    if ($search !== '')
    {
      $pattern = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], $search) . '%';
      $where .= " AND (p.nama_produk LIKE ? ESCAPE '=' OR p.sku LIKE ? ESCAPE '=' OR EXISTS
        (SELECT 1 FROM varian_produk v WHERE v.produk_id = p.id
        AND (v.sku_varian LIKE ? ESCAPE '=' OR v.nama_varian LIKE ? ESCAPE '=')))";
      array_push($values, $pattern, $pattern, $pattern, $pattern);
    }
    if ($status !== 'all')
    {
      if ($status === 'limited')
      {
        $where .= " AND p.status_produk = 'AKTIF' AND (p.periode_mulai_tayang IS NOT NULL OR p.periode_akhir_tayang IS NOT NULL)
          AND (p.periode_akhir_tayang IS NULL OR p.periode_akhir_tayang > UTC_TIMESTAMP())";
      }
      elseif ($status === 'expired')
      {
        $where .= ' AND p.periode_akhir_tayang IS NOT NULL AND p.periode_akhir_tayang <= UTC_TIMESTAMP()';
      }
      else
      {
        $where .= ' AND p.status_produk = ?';
        $values[] = $status === 'active' ? 'AKTIF' : 'NONAKTIF';
      }
    }
    if (($query['category'] ?? '') !== '')
    {
      $category = TaxonomyInput::id($query['category']);
      $where .= ' AND (p.kategori_utama_id = ? OR EXISTS (SELECT 1 FROM relasi_produk_kategori c
        WHERE c.produk_id = p.id AND c.kategori_produk_id = ?))';
      array_push($values, $category, $category);
    }
    if ($handling !== 'all')
    {
      $where .= ' AND p.jenis_penanganan = ?';
      $values[] = $handling === 'perishable' ? 'MUDAH_LAYU' : 'TAHAN_LAMA';
    }
    if ($availability !== 'all')
    {
      $where .= " AND p.status_produk = 'AKTIF' AND " . match ($availability)
      {
        'empty' => 'x.emptyCount > 0', 'low' => 'x.lowCount > 0',
        'available' => 'x.activeSkus > 0 AND x.emptyCount = 0 AND x.lowCount = 0',
        default => '(x.emptyCount > 0 OR x.lowCount > 0)',
      };
    }
    $summary = $this->repository->rows("SELECT COUNT(*) AS totalProducts,
      COALESCE(SUM(p.status_produk = 'AKTIF'), 0) AS activeProducts,
      COALESCE(SUM(CASE WHEN p.status_produk = 'AKTIF' THEN x.activeSkus ELSE 0 END), 0) AS activeSkus,
      COALESCE(SUM(CASE WHEN p.status_produk = 'AKTIF' THEN x.lowCount ELSE 0 END), 0) AS lowSkus,
      COALESCE(SUM(CASE WHEN p.status_produk = 'AKTIF' THEN x.emptyCount ELSE 0 END), 0) AS emptySkus" . $source)[0];
    $total = (int) $this->repository->rows('SELECT COUNT(*) AS total' . $source . $where, $values)[0]['total'];
    $pages = max(1, (int) ceil($total / 20));
    $page = min($page, $pages);
    $order = match ($sort)
    {
      'name' => 'p.nama_produk, p.id',
      'priceLow' => 'COALESCE(x.minPrice, p.harga_dasar_rupiah), p.id',
      'recent' => 'p.diperbarui_pada DESC, p.id DESC',
      default => "CASE WHEN p.status_produk <> 'AKTIF' THEN 3 WHEN x.emptyCount > 0 THEN 0
        WHEN x.lowCount > 0 THEN 1 ELSE 2 END, p.nama_produk, p.id",
    };
    $nowUtc = (string) $this->repository->rows('SELECT UTC_TIMESTAMP() AS nowUtc')[0]['nowUtc'];
    $items = $this->repository->rows('SELECT p.id, p.nama_produk AS name, p.sku, p.jenis_produk AS type,
      p.harga_dasar_rupiah AS price, p.status_produk AS status, p.memiliki_varian AS hasVariants,
      p.wajib_pencatatan_batch AS batchRequired,
      p.jumlah_stok_jual AS stock, p.jenis_penanganan AS handling,
      p.periode_mulai_tayang AS publishStart, p.periode_akhir_tayang AS publishEnd, p.label_promosi AS promoLabel,
      x.variantCount, x.activeSkus,
      x.minPrice, x.maxPrice, x.emptyCount, x.expiredEmptyCount, x.expiredBatchTotal,
      x.nearestExpiryDate, x.latestExpiredDate, x.lowCount, x.available' . $source . $where
      . ' ORDER BY ' . $order . ' LIMIT 20 OFFSET ' . (($page - 1) * 20), $values);
    foreach ($items as &$item)
    {
      $id = (int) $item['id'];
      $start = $item['publishStart'];
      $end = $item['publishEnd'];
      $item['scheduleStatus'] = ($start === null && $end === null) ? 'always'
        : (($end !== null && $end <= $nowUtc) ? 'expired'
          : (($start !== null && $start > $nowUtc) ? 'scheduled' : 'limited_active'));
      $item['publishStart'] = $start === null ? null : str_replace(' ', 'T', $start) . 'Z';
      $item['publishEnd'] = $end === null ? null : str_replace(' ', 'T', $end) . 'Z';
      $item['promoLabel'] = $item['promoLabel'] ?? '';
      $item['categories'] = $this->repository->rows('SELECT DISTINCT c.id, c.nama_kategori AS name FROM kategori_produk c
        WHERE c.id = (SELECT kategori_utama_id FROM produk WHERE id = ?) OR c.id IN
        (SELECT kategori_produk_id FROM relasi_produk_kategori WHERE produk_id = ?) ORDER BY c.nama_kategori, c.id', [$id, $id]);
      $item['image'] = $this->repository->images($id)[0]['kunci_penyimpanan_berkas'] ?? null;
      $item['skus'] = $this->repository->rows("SELECT * FROM $skus s WHERE s.productId = ? ORDER BY s.variantId", [$id]);
    }
    return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages,
      'summary' => array_map('intval', $summary), 'locations' => $locations];
  }

  private function choice(array $query, string $key, array $choices, string $default): string
  {
    $value = $query[$key] ?? $default;
    if (!is_string($value) || !in_array($value, $choices, true))
    {
      TaxonomyInput::fail('Filter ' . $key . ' tidak valid.');
    }
    return $value;
  }

  public function skus(int $productId): array
  {
    return $this->repository->rows('SELECT * FROM ' . $this->skuSql(null)
      . ' s WHERE s.productId = ? ORDER BY s.variantId', [$productId]);
  }

  private function skuSql(?int $location): string
  {
    $base = "(SELECT id AS productId, NULL AS variantId, nama_produk AS name, sku,
      satuan_jual AS unit, 1 AS active, harga_dasar_rupiah AS basePrice, harga_diskon_rupiah AS salePrice,
      waktu_mulai_diskon AS saleStart, waktu_selesai_diskon AS saleEnd,
      jumlah_stok_jual AS counterBalance, ambang_stok_rendah AS lowStock,
      wajib_pencatatan_batch AS batchRequired FROM produk WHERE memiliki_varian = 0
      UNION ALL SELECT v.produk_id, v.id, v.nama_varian, v.sku_varian, v.satuan_jual_varian, v.status_varian = 'AKTIF',
      v.harga_rupiah, v.harga_diskon_rupiah, v.waktu_mulai_diskon, v.waktu_selesai_diskon,
      v.jumlah_stok_varian, v.ambang_stok_rendah, p.wajib_pencatatan_batch FROM varian_produk v
      JOIN produk p ON p.id = v.produk_id WHERE p.memiliki_varian = 1)";
    $balance = $location === null ? 's.counterBalance' : "COALESCE((SELECT SUM(b.jumlah_stok_saldo)
      FROM stok_varian_produk b WHERE b.produk_id = s.productId AND b.varian_produk_id <=> s.variantId
      AND b.lokasi_stok_id = $location), 0)";
    $locationFilter = $location === null ? '' : ' AND r.lokasi_stok_id = ' . $location;
    $reserved = "COALESCE((SELECT SUM(r.kuantitas_direservasi) FROM reservasi_stok_pesanan r
      WHERE r.produk_id = s.productId AND r.varian_produk_id <=> s.variantId
      AND " . \RylvaGreen\Domain\Stock\Services\StockReservationService::heldSql('r.') . "$locationFilter), 0)";
    $batchScope = $location === null
      ? "JOIN lokasi_stok ls ON ls.id = bp.lokasi_stok_id AND ls.status_aktif = 'AKTIF' WHERE"
      : "WHERE bp.lokasi_stok_id = $location AND";
    $saleableBatch = "COALESCE((SELECT SUM(bp.jumlah_tersisa_batch) FROM batch_persediaan bp
      $batchScope bp.produk_id = s.productId AND bp.varian_produk_id <=> s.variantId
        AND bp.status_batch = 'AKTIF' AND bp.jumlah_tersisa_batch > 0
        AND (bp.tanggal_kedaluwarsa IS NULL OR bp.tanggal_kedaluwarsa >= UTC_DATE())), 0)";
    $expiredBatch = "COALESCE((SELECT SUM(bp.jumlah_tersisa_batch) FROM batch_persediaan bp
      $batchScope bp.produk_id = s.productId AND bp.varian_produk_id <=> s.variantId
        AND bp.status_batch = 'AKTIF' AND bp.jumlah_tersisa_batch > 0
        AND bp.tanggal_kedaluwarsa IS NOT NULL AND bp.tanggal_kedaluwarsa < UTC_DATE()), 0)";
    $nextExpiry = "(SELECT MIN(bp.tanggal_kedaluwarsa) FROM batch_persediaan bp
      $batchScope bp.produk_id = s.productId AND bp.varian_produk_id <=> s.variantId
        AND bp.status_batch = 'AKTIF' AND bp.jumlah_tersisa_batch > 0
        AND bp.tanggal_kedaluwarsa IS NOT NULL AND bp.tanggal_kedaluwarsa >= UTC_DATE())";
    $latestExpired = "(SELECT MAX(bp.tanggal_kedaluwarsa) FROM batch_persediaan bp
      $batchScope bp.produk_id = s.productId AND bp.varian_produk_id <=> s.variantId
        AND bp.status_batch = 'AKTIF' AND bp.jumlah_tersisa_batch > 0
        AND bp.tanggal_kedaluwarsa IS NOT NULL AND bp.tanggal_kedaluwarsa < UTC_DATE())";
    $effectiveBalance = "CASE WHEN s.batchRequired = 1 THEN LEAST($balance, $saleableBatch) ELSE $balance END";
    return "(SELECT s.*, $balance AS balance, $reserved AS reserved,
      GREATEST(0, ($effectiveBalance) - $reserved) AS available,
      CASE WHEN s.batchRequired = 1 THEN $expiredBatch ELSE 0 END AS expiredBatchQty,
      CASE WHEN s.batchRequired = 1 THEN $nextExpiry ELSE NULL END AS nextExpiryDate,
      CASE WHEN s.batchRequired = 1 THEN $latestExpired ELSE NULL END AS latestExpiredDate,
      CASE WHEN s.salePrice < s.basePrice AND s.saleStart <= UTC_TIMESTAMP() AND s.saleEnd > UTC_TIMESTAMP()
        THEN s.salePrice ELSE s.basePrice END AS price FROM $base s)";
  }
}
