<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Http\HttpException;

final class PublicCatalogRepository
{
  private string $now;
  private array $categories;
  private array $attributes;

  public function __construct(private readonly PDO $connection)
  {
  }

  public static function visibleSql(string $alias = 'p'): string
  {
    return "$alias.status_produk = 'AKTIF'
      AND ($alias.periode_mulai_tayang IS NULL OR $alias.periode_mulai_tayang <= UTC_TIMESTAMP())
      AND ($alias.periode_akhir_tayang IS NULL OR $alias.periode_akhir_tayang > UTC_TIMESTAMP())";
  }

  public static function categoryVisible(PDO $connection, int $id): bool
  {
    $seen = [];
    $read = $connection->prepare('SELECT kategori_induk_id, status_aktif FROM kategori_produk WHERE id = ?');
    while (!isset($seen[$id]) && count($seen) <= 1000)
    {
      $seen[$id] = true;
      $read->execute([$id]);
      $row = $read->fetch(PDO::FETCH_ASSOC);
      if ($row === false || $row['status_aktif'] !== 'AKTIF')
      {
        return false;
      }
      if ($row['kategori_induk_id'] === null)
      {
        return true;
      }
      $id = (int) $row['kategori_induk_id'];
    }
    return false;
  }

  public function read(array $query, ?string $slug = null): array
  {
    $this->connection->beginTransaction();
    try
    {
      $this->now = $this->connection->quote($this->rows('SELECT UTC_TIMESTAMP() AS time')[0]['time']);
      $this->loadMetadata();
      $result = $slug === null ? $this->listing(PublicCatalogQuery::normalize($query))
        : ['product' => $this->detail($slug), 'metadata' => ['categories' => $this->categories]];
      $this->connection->commit();
      return [...$result, 'preview' => false, 'commerceAvailable' => true];
    }
    catch (\Throwable $error)
    {
      $this->connection->rollBack();
      throw $error;
    }
  }

  public static function skuImageSql(string $productId, string $variantId): string
  {
    return "(SELECT i.kunci_penyimpanan_berkas FROM gambar_produk i
      WHERE i.produk_id = $productId AND (i.varian_produk_id IS NULL OR i.varian_produk_id = $variantId)
      ORDER BY (i.varian_produk_id IS NOT NULL) DESC, i.status_gambar_utama DESC, i.urutan_tampil, i.id LIMIT 1)";
  }

  public function cartSkus(array $productIds): array
  {
    if ($productIds === [])
    {
      return [];
    }
    $this->now = 'UTC_TIMESTAMP()';
    $parameters = implode(', ', array_fill(0, count($productIds), '?'));
    $rows = $this->rows('SELECT s.*, p.nama_produk AS productName, p.slug_produk AS slug,
      p.jenis_produk AS productType, p.jenis_penanganan AS handling,
      p.kategori_utama_id AS categoryId, ' . $this->availableSql() . ' AS availableStock,
      ' . $this->physicalAvailableSql() . ' AS physicalAvailableStock,
      ' . self::skuImageSql('p.id', 's.variantId') . ' AS imageKey
      FROM ' . $this->skuSql() . ' s JOIN produk p ON p.id = s.productId
      WHERE ' . self::visibleSql() . " AND p.id IN ($parameters)
        AND p.jenis_produk <> 'BUKET_KUSTOM' AND p.kebijakan_stok_paket <> 'STOK_DARI_KOMPONEN'", $productIds);
    $categories = [];
    $skus = [];
    foreach ($rows as $row)
    {
      $categoryId = (int) $row['categoryId'];
      $categories[$categoryId] ??= self::categoryVisible($this->connection, $categoryId);
      if ($categories[$categoryId])
      {
        $skus[$row['productId'] . '-' . ($row['variantId'] ?? 0)] = $row;
      }
    }
    return $skus;
  }

  private function rows(string $sql, array $values = []): array
  {
    $read = $this->connection->prepare($sql);
    $read->execute($values);
    return $read->fetchAll(PDO::FETCH_ASSOC);
  }

  private function loadMetadata(): void
  {
    $rows = $this->rows("SELECT id, kategori_induk_id AS parentId, slug_kategori AS slug,
      nama_kategori AS name, deskripsi_kategori AS description, kelompok_domain AS domain
      FROM kategori_produk WHERE status_aktif = 'AKTIF' ORDER BY urutan_tampil, id LIMIT 1001");
    if (count($rows) > 1000)
    {
      throw new HttpException(503, 'CATALOG_CAPACITY', 'Kategori sedang diperbarui. Coba lagi nanti.');
    }
    $all = array_column($rows, null, 'id');
    $this->categories = [];
    foreach ($rows as $category)
    {
      $seen = [];
      $parent = $category;
      while ($parent !== null && !isset($seen[$parent['id']]))
      {
        $seen[$parent['id']] = true;
        if ($parent['parentId'] === null)
        {
          $category['id'] = (string) $category['id'];
          $this->categories[] = $category;
          break;
        }
        $parent = $all[$parent['parentId']] ?? null;
      }
    }
    $this->attributes = $this->rows("SELECT id, nama_atribut AS name, tipe_data_atribut AS type,
      satuan_atribut AS unit, dapat_menjadi_pembeda_varian AS variant FROM atribut_produk
      WHERE status_aktif = 'AKTIF' AND dapat_difilter_di_katalog = 1 ORDER BY urutan_tampil, id LIMIT 501");
    if (count($this->attributes) > 500)
    {
      throw new HttpException(503, 'CATALOG_CAPACITY', 'Filter sedang diperbarui. Coba lagi nanti.');
    }
    $options = [];
    if ($this->attributes !== [])
    {
      $ids = implode(',', array_map(static fn (array $attribute): int => (int) $attribute['id'], $this->attributes));
      foreach ($this->rows("SELECT atribut_produk_id, id, nilai_tampil_pilihan AS name FROM pilihan_atribut_produk
        WHERE atribut_produk_id IN ($ids) AND status_aktif = 'AKTIF' ORDER BY urutan_tampil, id") as $option)
      {
        $options[$option['atribut_produk_id']][] = ['id' => (string) $option['id'], 'name' => $option['name']];
      }
    }
    foreach ($this->attributes as &$attribute)
    {
      $attribute['id'] = (string) $attribute['id'];
      $attribute['variant'] = (bool) $attribute['variant'];
      $attribute['options'] = $options[$attribute['id']] ?? [];
    }
  }

  private function skuSql(): string
  {
    $price = static fn (string $normal, string $sale, string $start, string $end, string $now): string =>
      "CASE WHEN $sale IS NOT NULL AND $sale < $normal AND $start IS NOT NULL AND $end IS NOT NULL
        AND $start <= $now AND $end > $now THEN $sale ELSE $normal END";
    $parentPrice = $price('p.harga_dasar_rupiah', 'p.harga_diskon_rupiah', 'p.waktu_mulai_diskon', 'p.waktu_selesai_diskon', $this->now);
    $variantPrice = $price('v.harga_rupiah', 'v.harga_diskon_rupiah', 'v.waktu_mulai_diskon', 'v.waktu_selesai_diskon', $this->now);
    $recipePrice = "CASE WHEN p.jenis_produk = 'BUKET_KUSTOM' THEN COALESCE(buket.basePrice, p.harga_dasar_rupiah)
      ELSE p.harga_dasar_rupiah END";
    $displayPrice = "CASE WHEN p.jenis_produk = 'BUKET_KUSTOM' THEN $recipePrice ELSE $parentPrice END";
    return "(SELECT p.id AS productId, NULL AS variantId, p.sku, p.nama_produk AS name, p.satuan_jual AS unit,
        $recipePrice AS basePrice, $displayPrice AS price, p.jumlah_stok_jual AS balance,
        p.ambang_stok_rendah AS lowStock, 1 AS isDefault, 0 AS position, p.berat_gram AS weight,
        (buket.basePrice IS NOT NULL) AS customizationAvailable, p.wajib_pencatatan_batch AS batchRequired
        FROM produk p LEFT JOIN (
          SELECT r.produk_id, MIN(CAST(JSON_UNQUOTE(JSON_EXTRACT(pr.konfigurasi_json, '$.price')) AS UNSIGNED)) AS basePrice
          FROM resep_buket r JOIN profil_resep_buket pr ON pr.resep_buket_id = r.id
          WHERE r.status_aktif = 'AKTIF' GROUP BY r.produk_id
        ) buket ON buket.produk_id = p.id AND p.jenis_produk = 'BUKET_KUSTOM'
        WHERE p.memiliki_varian = 0
      UNION ALL SELECT v.produk_id, v.id, v.sku_varian, v.nama_varian, v.satuan_jual_varian,
        v.harga_rupiah, $variantPrice, v.jumlah_stok_varian, v.ambang_stok_rendah, v.status_varian_utama,
        v.urutan_tampil, v.berat_gram, 0, parent.wajib_pencatatan_batch FROM varian_produk v JOIN produk parent ON parent.id = v.produk_id
        WHERE parent.memiliki_varian = 1 AND v.status_varian = 'AKTIF')";
  }

  private function originLocationId(): ?int
  {
    if (!AppConfig::boolean('SHIPPING_RATES_ENABLED'))
    {
      return null;
    }
    $id = filter_var(trim(AppConfig::get('SHIPPING_ORIGIN_LOCATION_ID', '')), FILTER_VALIDATE_INT,
      ['options' => ['min_range' => 1]]);
    return $id === false ? null : (int) $id;
  }

  private function physicalBalanceSql(?int $originId): string
  {
    if ($originId === null)
    {
      return 's.balance';
    }
    return "COALESCE((SELECT sv.jumlah_stok_saldo FROM stok_varian_produk sv
      WHERE sv.produk_id = s.productId AND sv.varian_produk_id <=> s.variantId
        AND sv.lokasi_stok_id = {$originId} LIMIT 1), 0)";
  }

  private function reservedSql(?int $originId): string
  {
    $locationFilter = $originId === null ? '' : " AND r.lokasi_stok_id = {$originId}";
    return "COALESCE((SELECT SUM(r.kuantitas_direservasi) FROM reservasi_stok_pesanan r
      WHERE r.produk_id = s.productId AND r.varian_produk_id <=> s.variantId{$locationFilter}
      AND " . \RylvaGreen\Domain\Stock\Services\StockReservationService::heldSql('r.', $this->now) . '), 0)';
  }

  private function physicalAvailableSql(): string
  {
    $originId = $this->originLocationId();
    return 'GREATEST(0, ' . $this->physicalBalanceSql($originId) . ' - ' . $this->reservedSql($originId) . ')';
  }

  private function availableSql(): string
  {
    $originId = $this->originLocationId();
    $physical = $this->physicalBalanceSql($originId);
    $reserved = $this->reservedSql($originId);
    $batchScope = $originId === null
      ? "JOIN lokasi_stok ls ON ls.id = b.lokasi_stok_id AND ls.status_aktif = 'AKTIF' WHERE"
      : "WHERE b.lokasi_stok_id = {$originId} AND";
    $saleableBatch = "COALESCE((SELECT SUM(b.jumlah_tersisa_batch) FROM batch_persediaan b
      {$batchScope} b.produk_id = s.productId AND b.varian_produk_id <=> s.variantId
        AND b.status_batch = 'AKTIF' AND b.jumlah_tersisa_batch > 0
        AND (b.tanggal_kedaluwarsa IS NULL OR b.tanggal_kedaluwarsa >= DATE({$this->now}))), 0)";
    $effective = "CASE WHEN s.batchRequired = 1 THEN LEAST({$physical}, {$saleableBatch}) ELSE {$physical} END";
    return "GREATEST(0, ({$effective}) - {$reserved})";
  }

  private function baseWhere(): string
  {
    $ids = array_map(static fn (array $category): int => (int) $category['id'], $this->categories);
    return str_replace('UTC_TIMESTAMP()', $this->now, self::visibleSql())
      . ' AND p.kategori_utama_id IN (' . implode(',', $ids ?: [0]) . ')';
  }

  private function listing(array $query): array
  {
    $where = $this->baseWhere();
    $values = [];
    if ($query['productIds'] !== null)
    {
      $ids = $query['productIds'];
      $where .= $ids === [] ? ' AND 1 = 0' : ' AND p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
      array_push($values, ...$ids);
    }
    if ($query['q'] !== '')
    {
      $pattern = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], $query['q']) . '%';
      $where .= " AND (p.nama_produk LIKE ? ESCAPE '=' OR p.sku LIKE ? ESCAPE '=' OR s.sku LIKE ? ESCAPE '=')";
      array_push($values, $pattern, $pattern, $pattern);
    }
    if ($query['domain'] !== '')
    {
      $domainCategories = array_filter($this->categories,
        static fn (array $category): bool => $category['domain'] === $query['domain']);
      $domainIds = array_map(static fn (array $category): int => (int) $category['id'], $domainCategories);
      $domainList = implode(',', $domainIds ?: [0]);
      $where .= " AND (p.kategori_utama_id IN ($domainList) OR EXISTS (SELECT 1 FROM relasi_produk_kategori dc
        WHERE dc.produk_id = p.id AND dc.kategori_produk_id IN ($domainList)))";
    }
    if ($query['categories'] !== [])
    {
      $selected = array_filter($this->categories, static fn (array $category): bool => in_array($category['slug'], $query['categories'], true));
      if (count($selected) !== count($query['categories']))
      {
        throw new HttpException(404, 'CATEGORY_NOT_FOUND', 'Kategori tidak tersedia. Pilih kategori lain.');
      }
      $ids = array_map(static fn (array $category): int => (int) $category['id'], $selected);
      do
      {
        $previous = $ids;
        foreach ($this->categories as $category)
        {
          if (in_array((int) $category['parentId'], $ids, true))
          {
            $ids[] = (int) $category['id'];
          }
        }
        $ids = array_values(array_unique($ids));
      } while (count($ids) !== count($previous));
      $list = implode(',', $ids);
      $where .= " AND (p.kategori_utama_id IN ($list) OR EXISTS (SELECT 1 FROM relasi_produk_kategori c
        WHERE c.produk_id = p.id AND c.kategori_produk_id IN ($list)))";
    }
    foreach (['minPrice' => '>=', 'maxPrice' => '<='] as $field => $operator)
    {
      if ($query[$field] !== null)
      {
        $where .= " AND s.price $operator ?";
        $values[] = $query[$field];
      }
    }
    if ($query['discount'] > 0 || $query['collection'] === 'offers')
    {
      $where .= ' AND s.price < s.basePrice AND (s.basePrice - s.price) * 100 >= s.basePrice * ?';
      $values[] = $query['discount'];
    }
    if ($query['available'])
    {
      $where .= ' AND ' . $this->availableSql() . ' > 0';
    }
    $this->attributeWhere($query['attributes'], $where, $values);
    $source = ' FROM produk p JOIN ' . $this->skuSql() . ' s ON s.productId = p.id WHERE ' . $where;
    $total = (int) $this->rows('SELECT COUNT(DISTINCT p.id) AS total' . $source, $values)[0]['total'];
    $sort = match ($query['sort'])
    {
      'price_asc' => 'displayPrice, p.id', 'price_desc' => 'displayPrice DESC, p.id',
      'name' => 'p.nama_produk, p.id', 'newest' => 'p.dibuat_pada DESC, p.id DESC',
      default => 'p.jumlah_unit_terjual DESC, p.id DESC',
    };
    $page = $query['page'];
    $products = $this->rows('SELECT p.*, MIN(s.price) AS displayPrice' . $source . ' GROUP BY p.id ORDER BY '
      . $sort . ' LIMIT ' . $query['limit'] . ' OFFSET ' . (($page - 1) * $query['limit']), $values);
    $items = [];
    foreach ($products as $row)
    {
      $sku = $this->rows('SELECT s.*, ' . $this->availableSql() . ' AS availableStock' . $source
        . ' AND p.id = ? ORDER BY s.price, s.isDefault DESC, s.variantId LIMIT 1', [...$values, $row['id']])[0];
      $items[] = $this->card($row, $sku);
    }
    return ['products' => $items, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $query['limit'])),
      'limit' => $query['limit'], 'hasMore' => $page * $query['limit'] < $total,
      'metadata' => ['categories' => $this->categories, 'attributes' => $this->attributes]];
  }

  private function attributeWhere(array $filters, string &$where, array &$values): void
  {
    $attributes = array_column($this->attributes, null, 'id');
    foreach ($filters as $id => $value)
    {
      $attribute = $attributes[$id] ?? null;
      if ($attribute === null)
      {
        TaxonomyInput::fail('Filter atribut tidak tersedia.');
      }
      $variant = $attribute['variant'];
      $column = match ($attribute['type'])
      {
        'PILIHAN_TUNGGAL', 'PILIHAN_GANDA' => 'pilihan_atribut_produk_id',
        'BOOLEAN' => 'nilai_boolean', 'ANGKA_BULAT', 'ANGKA_DESIMAL' => 'nilai_angka', default => 'nilai_teks',
      };
      if ($column === 'pilihan_atribut_produk_id')
      {
        if (!ctype_digit($value) || !in_array((int) $value, array_map(static fn (array $option): int => (int) $option['id'], $attribute['options']), true))
        {
          TaxonomyInput::fail('Pilihan atribut tidak valid.');
        }
      }
      elseif (($column === 'nilai_boolean' && !in_array($value, ['0', '1'], true))
        || ($column === 'nilai_angka' && !preg_match($attribute['type'] === 'ANGKA_BULAT' ? '/^-?\d{1,10}$/D' : '/^-?\d{1,10}(?:\.\d{1,2})?$/D', $value)))
      {
        TaxonomyInput::fail('Nilai filter atribut tidak valid.');
      }
      $where .= " AND (EXISTS (SELECT 1 FROM nilai_atribut_produk n WHERE n.produk_id = p.id
        AND n.atribut_produk_id = ? AND n.$column = ?)";
      array_push($values, $id, $value);
      if ($variant)
      {
        $where .= ' OR EXISTS (SELECT 1 FROM nilai_atribut_varian n WHERE n.varian_produk_id = s.variantId
          AND n.atribut_produk_id = ? AND n.pilihan_atribut_produk_id = ?)';
        array_push($values, $id, $value);
      }
      $where .= ')';
    }
  }

  private function photos(int $id): array
  {
    return array_map(static fn (array $row): array => ['src' => '/catalog/image?key=' . rawurlencode($row['kunci_penyimpanan_berkas']),
      'alt' => $row['teks_alternatif_seo'] ?? '', 'variantId' => $row['varian_produk_id'] === null ? null : (string) $row['varian_produk_id']],
      $this->rows('SELECT kunci_penyimpanan_berkas, teks_alternatif_seo, varian_produk_id FROM gambar_produk
        WHERE produk_id = ? AND (varian_produk_id IS NULL OR EXISTS (SELECT 1 FROM varian_produk v
          WHERE v.id = gambar_produk.varian_produk_id AND v.status_varian = \'AKTIF\'))
        ORDER BY status_gambar_utama DESC, urutan_tampil, id LIMIT 8', [$id]));
  }

  private function card(array $row, array $sku): array
  {
    $stock = (int) $sku['availableStock'];
    $customBouquet = $row['jenis_produk'] === 'BUKET_KUSTOM';
    $customizationAvailable = $customBouquet && (bool) $sku['customizationAvailable'];
    $purchasable = !$customBouquet && $row['kebijakan_stok_paket'] !== 'STOK_DARI_KOMPONEN';
    $categories = array_column($this->categories, 'slug', 'id');
    $publishStart = ($row['periode_mulai_tayang'] ?? null) === null ? null : str_replace(' ', 'T', $row['periode_mulai_tayang']) . 'Z';
    $publishEnd = ($row['periode_akhir_tayang'] ?? null) === null ? null : str_replace(' ', 'T', $row['periode_akhir_tayang']) . 'Z';
    $rawPromoLabel = trim((string) ($row['label_promosi'] ?? ''));
    $isLimited = $publishStart !== null || $publishEnd !== null || $rawPromoLabel !== '';
    $promoLabel = $rawPromoLabel !== '' ? $rawPromoLabel : ($publishEnd !== null ? 'Edisi Terbatas' : '');
    $activePromoLabel = (!$customBouquet && $stock < 1) ? '' : $promoLabel;
    return ['productId' => (string) $row['id'], 'variantId' => $sku['variantId'] === null ? null : (string) $sku['variantId'],
      'slug' => $row['slug_produk'], 'name' => $row['nama_produk'], 'sku' => $sku['sku'],
      'productType' => $row['jenis_produk'], 'isKit' => $row['jenis_produk'] === 'PAKET_BERKEBUN',
      'primaryCategory' => $categories[$row['kategori_utama_id']] ?? null,
      'description' => $row['subjudul_singkat'] ?: mb_substr($row['deskripsi_produk'], 0, 220),
      'price' => (int) $sku['price'], 'basePrice' => (int) $sku['basePrice'], 'unit' => strtolower($sku['unit']),
      'availableStock' => $stock, 'available' => true, 'purchasable' => $purchasable, 'cartAvailable' => $purchasable,
      'customBouquet' => $customBouquet, 'customizationAvailable' => $customizationAvailable,
      'isLimited' => $isLimited, 'publishStart' => $publishStart, 'publishEnd' => $publishEnd,
      'promoLabel' => $promoLabel, 'activePromoLabel' => $activePromoLabel,
      'stockLabel' => $customBouquet ? ($customizationAvailable ? 'Dibuat sesuai pesanan' : 'Konfigurasi belum tersedia')
        : ($stock < 1 ? 'Stok habis' : ($stock <= (int) $sku['lowStock'] ? 'Stok terbatas' : 'Tersedia')),
      'stockTone' => !$customBouquet && $stock > 0 && $stock <= (int) $sku['lowStock'] ? 'low' : '',
      'image' => $this->photos((int) $row['id'])[0]['src'] ?? '/assets/images/storefront/logo-staff.svg',
      'hasVariants' => (bool) $row['memiliki_varian'], 'tags' => []];
  }

  private function detail(string $slug): array
  {
    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) || strlen($slug) > 180)
    {
      throw new HttpException(404, 'PRODUCT_NOT_FOUND', 'Produk tidak tersedia.');
    }
    $rows = $this->rows('SELECT p.* FROM produk p WHERE ' . $this->baseWhere() . ' AND p.slug_produk = ?', [$slug]);
    if ($rows === [])
    {
      throw new HttpException(404, 'PRODUCT_NOT_FOUND', 'Produk tidak tersedia.');
    }
    $row = $rows[0];
    $skus = $this->rows('SELECT s.*, ' . $this->availableSql() . ' AS availableStock FROM ' . $this->skuSql()
      . ' s WHERE s.productId = ? ORDER BY s.isDefault DESC, s.position, s.variantId', [$row['id']]);
    if ($skus === [])
    {
      throw new HttpException(404, 'PRODUCT_NOT_FOUND', 'Produk tidak tersedia.');
    }
    $variants = [];
    $variantAttributes = [];
    foreach ($this->rows("SELECT n.varian_produk_id, a.nama_atribut AS name, o.nilai_tampil_pilihan AS value
      FROM nilai_atribut_varian n JOIN varian_produk v ON v.id = n.varian_produk_id
      JOIN atribut_produk a ON a.id = n.atribut_produk_id JOIN pilihan_atribut_produk o ON o.id = n.pilihan_atribut_produk_id
      WHERE v.produk_id = ? AND v.status_varian = 'AKTIF' AND a.status_aktif = 'AKTIF' AND o.status_aktif = 'AKTIF'
      ORDER BY a.urutan_tampil, a.id", [$row['id']]) as $attribute)
    {
      $variantAttributes[$attribute['varian_produk_id']][] = $attribute;
    }
    foreach ($skus as $sku)
    {
      $attributes = $variantAttributes[$sku['variantId']] ?? [];
      $variants[] = ['id' => $sku['variantId'] === null ? 'product-' . $row['id'] : (string) $sku['variantId'],
        'name' => $sku['name'], 'sku' => $sku['sku'], 'price' => (int) $sku['price'], 'basePrice' => (int) $sku['basePrice'],
        'stock' => (int) $sku['availableStock'], 'unit' => strtolower($sku['unit']), 'weightGrams' => (int) $sku['weight'],
        'attributes' => implode(' · ', array_map(static fn (array $attribute): string => $attribute['name'] . ': ' . $attribute['value'], $attributes))];
    }
    $categories = $this->rows("SELECT c.slug_kategori AS slug, c.nama_kategori AS name FROM kategori_produk c
      WHERE c.status_aktif = 'AKTIF' AND (c.id = ? OR EXISTS (SELECT 1 FROM relasi_produk_kategori r
        WHERE r.kategori_produk_id = c.id AND r.produk_id = ?)) ORDER BY (c.id = ?) DESC, c.urutan_tampil, c.id",
      [$row['kategori_utama_id'], $row['id'], $row['kategori_utama_id']]);
    $specifications = $this->rows("SELECT a.nama_atribut AS name, a.satuan_atribut AS unit, a.tipe_data_atribut AS type,
      COALESCE(o.nilai_tampil_pilihan, n.nilai_teks, CAST(n.nilai_angka AS CHAR), IF(n.nilai_boolean = 1, 'Ya', 'Tidak')) AS value
      FROM nilai_atribut_produk n JOIN atribut_produk a ON a.id = n.atribut_produk_id
      LEFT JOIN pilihan_atribut_produk o ON o.id = n.pilihan_atribut_produk_id
      WHERE n.produk_id = ? AND a.status_aktif = 'AKTIF' AND (o.id IS NULL OR o.status_aktif = 'AKTIF')
      ORDER BY a.urutan_tampil, a.id, n.id", [$row['id']]);
    $gallery = $this->photos((int) $row['id']);
    return [...$this->card($row, $skus[0]), 'sku' => $row['sku'], 'description' => $row['deskripsi_produk'],
      'cartAvailable' => $row['jenis_produk'] !== 'BUKET_KUSTOM' && $row['kebijakan_stok_paket'] !== 'STOK_DARI_KOMPONEN',
      'category' => $categories[0]['name'] ?? '', 'categories' => $categories, 'specifications' => $specifications,
      'brand' => $row['merek'], 'material' => $row['bahan_utama'], 'handlingWarning' => $row['peringatan_penanganan_produk'],
      'handling' => $row['jenis_penanganan'], 'latinName' => $row['nama_spesies_tanaman'],
      'packaging' => $row['catatan_kelengkapan_jual'], 'photoMissing' => $gallery === [],
      'gallery' => $gallery ?: [['src' => '/assets/images/storefront/logo-staff.svg', 'alt' => 'Foto produk belum tersedia']], 'variants' => $variants,
      'care' => (new ProductCare($this->connection))->storefront((int) $row['id'], $row['panduan_perawatan_dan_penggunaan'])];
  }
}
