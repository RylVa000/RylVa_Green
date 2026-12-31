<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use PDO;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;

final class ProductRepository
{
  private array $foreignKeys = [];

  public function __construct(private readonly PDO $connection)
  {
  }

  public function rows(string $sql, array $values = []): array
  {
    $read = $this->connection->prepare($sql);
    $read->execute($values);
    return $read->fetchAll(PDO::FETCH_ASSOC);
  }

  public function product(int $id, bool $lock = false): array
  {
    $rows = $this->rows('SELECT * FROM produk WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
    if ($rows === [])
    {
      throw new HttpException(404, 'PRODUCT_NOT_FOUND', 'Produk tidak tersedia. Muat ulang daftar.');
    }
    return $rows[0];
  }

  public function variants(int $id): array
  {
    return $this->rows('SELECT * FROM varian_produk WHERE produk_id = ? ORDER BY id', [$id]);
  }

  public function version(int $id): string
  {
    $audit = $this->rows("SELECT COALESCE(MAX(id), 0) AS revision FROM vw_log_audit
      WHERE jenis_objek = 'produk' AND id_objek = ? AND hasil_tindakan = 'BERHASIL'", [(string) $id]);
    return hash('sha256', json_encode([$this->product($id), $this->variants($id), $this->categories($id),
      $this->attributes($id), $this->rows('SELECT * FROM nilai_atribut_varian WHERE varian_produk_id IN
        (SELECT id FROM varian_produk WHERE produk_id = ?) ORDER BY id', [$id]), $this->images($id),
      (new ProductCare($this->connection))->read($id), $audit[0]['revision']], JSON_THROW_ON_ERROR));
  }

  public function categories(int $id): array
  {
    return $this->rows('SELECT * FROM relasi_produk_kategori WHERE produk_id = ? ORDER BY kategori_produk_id', [$id]);
  }

  public function attributes(int $id): array
  {
    return $this->rows('SELECT n.*, a.tipe_data_atribut FROM nilai_atribut_produk n JOIN atribut_produk a
      ON a.id = n.atribut_produk_id WHERE n.produk_id = ? ORDER BY n.id', [$id]);
  }

  public function images(int $id): array
  {
    return $this->rows('SELECT * FROM gambar_produk WHERE produk_id = ? ORDER BY urutan_tampil, id', [$id]);
  }

  public function detail(int $id): array
  {
    $row = $this->product($id);
    $item = $this->map($row, ProductInput::FIELDS);
    $item['id'] = (string) $id;
    $item['updatedAt'] = str_replace(' ', 'T', $row['diperbarui_pada']) . 'Z';
    $item['skus'] = (new StaffCatalogProjection($this))->skus($id);
    $held = \RylvaGreen\Domain\Stock\Services\StockReservationService::heldSql();
    $item['stockByLocation'] = $this->rows("SELECT sku, locationId, SUM(balance) AS balance, SUM(reserved) AS reserved FROM (
      SELECT varian_produk_id AS sku, lokasi_stok_id AS locationId, jumlah_stok_saldo AS balance, 0 AS reserved
        FROM stok_varian_produk WHERE produk_id = ?
      UNION ALL SELECT varian_produk_id, lokasi_stok_id, 0, kuantitas_direservasi
        FROM reservasi_stok_pesanan WHERE produk_id = ? AND $held
      ) stock GROUP BY sku, locationId", [$id, $id]);
    $item['stockBatches'] = (bool) $row['wajib_pencatatan_batch'] ? $this->rows("SELECT b.varian_produk_id AS sku,
      b.lokasi_stok_id AS location, l.nama_lokasi AS locationName, b.nomor_kode_batch AS id,
      b.tanggal_kedaluwarsa AS expires, b.jumlah_tersisa_batch AS quantity, b.status_batch AS batchStatus,
      (b.tanggal_kedaluwarsa IS NOT NULL AND b.tanggal_kedaluwarsa < UTC_DATE()) AS isExpired
      FROM batch_persediaan b
      LEFT JOIN lokasi_stok l ON l.id = b.lokasi_stok_id
      WHERE b.produk_id = ? AND b.status_batch <> 'KEDALUWARSA_DITARIK'
      ORDER BY b.tanggal_kedaluwarsa, b.id", [$id]) : [];
    $item['version'] = $this->version($id);
    $item['categoryIds'] = array_values(array_unique([(int) $row['kategori_utama_id'],
      ...array_map(static fn (array $category): int => (int) $category['kategori_produk_id'], $this->categories($id))]));
    $item['primaryCategory'] = (int) $row['kategori_utama_id'];
    $item['attributes'] = $this->groupAttributes($this->attributes($id));
    $item['careSections'] = (new ProductCare($this->connection))->read($id);
    $item['images'] = array_map(static fn (array $image): array => ['key' => $image['kunci_penyimpanan_berkas'],
      'alt' => $image['teks_alternatif_seo']], $this->images($id));
    $ledger = new StockLedgerService($this->connection);
    $item['stock'] = $ledger->availability($id);
    $item['variants'] = [];
    foreach ($this->variants($id) as $variant)
    {
      $item['variants'][] = [...$this->map($variant, ProductInput::VARIANT_FIELDS), 'id' => (string) $variant['id'],
        'attributes' => $this->groupAttributes($this->rows('SELECT atribut_produk_id, pilihan_atribut_produk_id
          FROM nilai_atribut_varian WHERE varian_produk_id = ? ORDER BY id', [$variant['id']])),
        'stock' => $ledger->availability($id, (int) $variant['id'])];
    }
    $item['unpaidOrders'] = $this->unpaidOrders($id);
    $item['history'] = $this->rows("SELECT waktu_kejadian, kode_tindakan, alasan_tindakan, hasil_tindakan
      FROM vw_log_audit WHERE jenis_objek = 'produk' AND id_objek = ? ORDER BY id DESC LIMIT 30", [(string) $id]);
    return $item;
  }

  public function listing(array $query): array
  {
    TaxonomyInput::fields($query, ['id', 'q', 'status', 'category', 'availability', 'handling', 'sort', 'location', 'page']);
    return (new StaffCatalogProjection($this))->read($query);
  }

  public function metadata(): array
  {
    $categories = (new TaxonomyRepository($this->connection))->categories();
    $attributes = $this->rows('SELECT * FROM atribut_produk ORDER BY nama_atribut, id LIMIT 501');
    if (count($attributes) > 500)
    {
      throw new HttpException(503, 'CATALOG_CAPACITY', 'Daftar atribut memerlukan pemilih bertahap. Hubungi pengelola.');
    }
    foreach ($attributes as &$attribute)
    {
      $attribute['options'] = $this->rows('SELECT * FROM pilihan_atribut_produk WHERE atribut_produk_id = ? ORDER BY urutan_tampil, id', [$attribute['id']]);
    }
    return ['categories' => $categories, 'attributes' => $attributes, 'types' => ProductInput::TYPES, 'locations' => $this->stockLocations(),
      'units' => ProductInput::UNITS];
  }

  public function stockLocations(): array
  {
    return $this->rows("SELECT id, nama_lokasi AS name FROM lokasi_stok WHERE status_aktif = 'AKTIF'
      ORDER BY status_lokasi_default_jual DESC, nama_lokasi, id");
  }

  public function hasStockLocations(): bool
  {
    return (bool) $this->connection->query('SELECT 1 FROM lokasi_stok LIMIT 1')->fetchColumn();
  }

  public function unpaidOrders(int $id): int
  {
    return (int) $this->rows("SELECT COUNT(DISTINCT p.id) AS count FROM pesanan p JOIN item_pesanan i ON i.pesanan_id = p.id
      WHERE i.produk_id = ? AND p.status_pesanan = 'MENUNGGU_PEMBAYARAN'", [$id])[0]['count'];
  }

  public function references(string $table, int $id): int
  {
    if (!isset($this->foreignKeys[$table]))
    {
      $this->foreignKeys[$table] = $this->rows('SELECT TABLE_NAME AS tableName, COLUMN_NAME AS columnName
        FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE()
        AND REFERENCED_TABLE_NAME = ?', [$table]);
    }
    $internal = $table === 'produk' ? ['varian_produk', 'gambar_produk', 'relasi_produk_kategori', 'nilai_atribut_produk', 'poin_informasi_produk']
      : ['nilai_atribut_varian', 'gambar_produk'];
    $count = 0;
    foreach ($this->foreignKeys[$table] as $foreignKey)
    {
      if (in_array($foreignKey['tableName'], $internal, true))
      {
        continue;
      }
      foreach ($foreignKey as $identifier)
      {
        if (!preg_match('/^[a-z0-9_]+$/D', $identifier))
        {
          throw new HttpException(503, 'CATALOG_SCHEMA_UNAVAILABLE', 'Relasi katalog perlu diperiksa pengelola.');
        }
      }
      $count += (int) $this->rows('SELECT COUNT(*) AS count FROM `' . $foreignKey['tableName'] . '` WHERE `'
        . $foreignKey['columnName'] . '` = ?', [$id])[0]['count'];
    }
    $target = $table === 'produk' ? 'id_objek_target = ?' : "JSON_UNQUOTE(JSON_EXTRACT(usulan_perubahan_json, '$.input.variantId')) = ?";
    $count += (int) $this->rows("SELECT COUNT(*) AS count FROM persetujuan_operasi_sensitif
      WHERE jenis_operasi = 'PENYESUAIAN_STOK_DI_ATAS_P23' AND jenis_objek_target = 'produk'
        AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA' AND $target", [$id])[0]['count'];
    return $count;
  }

  private function map(array $row, array $fields): array
  {
    $result = [];
    foreach ($fields as $key => $column)
    {
      $value = $row[$column];
      if (in_array($key, ['active', 'hasVariants', 'batchRequired'], true))
      {
        $value = $key === 'active' ? $value === 'AKTIF' : (bool) $value;
      }
      elseif (in_array($key, ['saleStart', 'saleEnd', 'publishStart', 'publishEnd'], true))
      {
        $value = $value === null ? null : str_replace(' ', 'T', $value) . 'Z';
      }
      elseif (in_array($key, ['price', 'salePrice', 'weight', 'length', 'width', 'height', 'lowStock'], true))
      {
        $value = $value === null ? null : (int) $value;
      }
      $result[$key] = $value ?? (in_array($key, ['salePrice', 'saleStart', 'saleEnd', 'publishStart', 'publishEnd'], true) ? null : '');
    }
    return $result;
  }

  private function groupAttributes(array $rows): array
  {
    $groups = [];
    foreach ($rows as $row)
    {
      $id = (string) $row['atribut_produk_id'];
      $groups[$id] ??= ['attributeId' => $id, 'optionIds' => []];
      if ($row['pilihan_atribut_produk_id'] !== null)
      {
        $groups[$id]['optionIds'][] = (int) $row['pilihan_atribut_produk_id'];
      }
      elseif ($row['nilai_teks'] !== null)
      {
        $groups[$id]['text'] = $row['nilai_teks'];
      }
      elseif ($row['nilai_angka'] !== null)
      {
        $groups[$id]['number'] = ($row['tipe_data_atribut'] ?? '') === 'ANGKA_BULAT'
          ? (string) (int) $row['nilai_angka'] : (string) $row['nilai_angka'];
      }
      else
      {
        $groups[$id]['boolean'] = (bool) $row['nilai_boolean'];
      }
    }
    return array_values($groups);
  }
}
