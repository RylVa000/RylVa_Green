<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use DateTimeImmutable;
use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Http\HttpException;

final class CatalogStockReceipt
{
  public const INITIAL_LOCATION_NAME = 'Gudang Pusat';
  private const INITIAL_LOCATION_CODE = 'GUDANG-PUSAT';

  public function __construct(private readonly PDO $connection)
  {
  }

  public function record(array $actor, string $sessionHash, array $input): array
  {
    $access = new CatalogStaffAccess($this->connection);
    $access->require($actor, $sessionHash);
    TaxonomyInput::fields($input, ['productId', 'variantId', 'locationId', 'quantity', 'reference', 'reason', 'idempotencyKey', 'batch', 'expires']);
    $productId = TaxonomyInput::id($input['productId'] ?? null);
    $variantId = isset($input['variantId']) ? TaxonomyInput::id($input['variantId']) : null;
    $createInitialLocation = array_key_exists('locationId', $input) && $input['locationId'] === null;
    if ($createInitialLocation && $actor['peran'] !== 'SUPERADMIN')
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'SuperAdmin perlu menyiapkan lokasi stok pertama.');
    }
    $locationId = $createInitialLocation ? null : TaxonomyInput::id($input['locationId'] ?? null);
    $quantity = $input['quantity'] ?? null;
    if (!is_int($quantity) || $quantity < 1 || $quantity > 2147483647)
    {
      TaxonomyInput::fail('Jumlah diterima harus bilangan bulat positif.');
    }
    $reference = TaxonomyInput::text($input, 'reference', 1, 100);
    $reason = TaxonomyInput::text($input, 'reason', 1, 380) . '. Referensi: ' . $reference;
    $key = TaxonomyInput::text($input, 'idempotencyKey', 36, 36);
    if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $key))
    {
      TaxonomyInput::fail('Identitas formulir penerimaan tidak valid. Buka kembali formulir.');
    }
    $ledgerKey = 'receipt-' . $key;
    $batch = TaxonomyInput::text($input, 'batch', 0, 64);
    $expires = TaxonomyInput::text($input, 'expires', 0, 10);
    $expiryDate = $expires === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $expires);
    if ($expires !== '' && (!$expiryDate || $expiryDate->format('Y-m-d') !== $expires))
    {
      TaxonomyInput::fail('Tanggal kedaluwarsa batch tidak valid.');
    }
    $repository = new ProductRepository($this->connection);
    return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $record) use
      ($access, $actor, $sessionHash, $repository, $productId, $variantId, $locationId, $quantity, $reason, $ledgerKey, $batch, $expires): array
    {
      $access->require($actor, $sessionHash, true);
      $product = $repository->product($productId, true);
      if ($product['kebijakan_stok_paket'] === 'STOK_DARI_KOMPONEN' || $product['jenis_produk'] === 'BUKET_KUSTOM')
      {
        throw new HttpException(422, 'STOCK_COMPONENTS', 'Catat stok pada SKU komponen atau bahan yang digunakan.');
      }
      if ((bool) $product['memiliki_varian'] !== ($variantId !== null)
        || ($variantId !== null && !$repository->rows('SELECT id FROM varian_produk WHERE id = ? AND produk_id = ?', [$variantId, $productId])))
      {
        throw new HttpException(422, 'VARIANT_MISMATCH', 'Pilih SKU yang sesuai dengan produk.');
      }
      $previous = $repository->rows(
        'SELECT lokasi_stok_id FROM riwayat_perubahan_stok_produk WHERE kunci_idempotensi = ?',
        [$ledgerKey]
      );
      if ($locationId === null)
      {
        $locationId = $previous ? (int) $previous[0]['lokasi_stok_id'] : $this->createInitialLocation($actor, $record);
      }
      if (!$previous && !$repository->rows("SELECT id FROM lokasi_stok WHERE id = ? AND status_aktif = 'AKTIF' FOR UPDATE", [$locationId]))
      {
        throw new HttpException(422, 'LOCATION_INACTIVE', 'Pilih lokasi stok yang aktif.');
      }
      $batchId = null;
      if ((bool) $product['wajib_pencatatan_batch'])
      {
        $batchId = $this->batchId($repository, $productId, $variantId, $locationId, $batch, $expires, $quantity, $previous !== []);
      }
      elseif ($batch !== '' || $expires !== '')
      {
        TaxonomyInput::fail('Produk ini tidak memakai pencatatan batch.');
      }
      $result = (new StockLedgerService($connection))->record([
        'productId' => $productId, 'variantId' => $variantId, 'locationId' => $locationId, 'type' => 'BARANG_MASUK',
        'delta' => $quantity, 'referenceType' => 'PENERIMAAN_BARANG', 'idempotencyKey' => $ledgerKey,
        'actorId' => (int) $actor['id'], 'reason' => $reason, 'batchId' => $batchId,
      ]);
      if (!$result['replayed'])
      {
        $record(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'STOCK_RECEIPT_RECORDED',
          'objectType' => 'produk', 'objectId' => (string) $productId, 'before' => ['balance' => $result['balanceAfter'] - $quantity],
          'after' => ['balance' => $result['balanceAfter'], 'variantId' => $variantId, 'locationId' => $locationId,
            'batchId' => $batchId, 'ledgerId' => $result['ledgerId']], 'reason' => $reason]);
      }
      return $result;
    });
  }

  private function createInitialLocation(array $actor, callable $record): int
  {
    if ($this->connection->query('SELECT id FROM lokasi_stok LIMIT 1 FOR UPDATE')->fetchColumn() !== false)
    {
      throw new HttpException(409, 'STOCK_LOCATION_EXISTS',
        'Lokasi stok sudah tercatat. Kembali ke detail produk dan pilih lokasi aktif sebelum menyimpan.');
    }
    $insert = $this->connection->prepare("INSERT INTO lokasi_stok
      (kode_lokasi, nama_lokasi, jenis_lokasi, status_lokasi_default_jual, status_aktif)
      VALUES (?, ?, 'GUDANG_PENYIMPANAN', 1, 'AKTIF')");
    $insert->execute([self::INITIAL_LOCATION_CODE, self::INITIAL_LOCATION_NAME]);
    $locationId = (int) $this->connection->lastInsertId();
    $record([
      'actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'STOCK_LOCATION_CREATED',
      'objectType' => 'lokasi_stok', 'objectId' => (string) $locationId,
      'after' => ['code' => self::INITIAL_LOCATION_CODE, 'name' => self::INITIAL_LOCATION_NAME, 'active' => true],
      'reason' => 'Menyiapkan lokasi untuk penerimaan barang pertama.'
    ]);
    return $locationId;
  }

  private function batchId(ProductRepository $repository, int $productId, ?int $variantId, int $locationId,
    string $batch, string $expires, int $quantity, bool $replay): int
  {
    if ($batch === '')
    {
      TaxonomyInput::fail('Isi nomor batch atau lot untuk penerimaan ini.');
    }
    $rows = $repository->rows('SELECT id, tanggal_kedaluwarsa FROM batch_persediaan
      WHERE produk_id = ? AND varian_produk_id <=> ? AND lokasi_stok_id = ? AND nomor_kode_batch = ? FOR UPDATE',
      [$productId, $variantId, $locationId, $batch]);
    if (count($rows) > 1)
    {
      throw new HttpException(409, 'BATCH_AMBIGUOUS', 'Nomor batch ini punya lebih dari satu catatan di lokasi tersebut.');
    }
    if ($rows)
    {
      $previous = $rows[0]['tanggal_kedaluwarsa'];
      if (($expires !== '' && $previous !== $expires) || (!$replay && $previous !== null && $previous < gmdate('Y-m-d')))
      {
        TaxonomyInput::fail('Tanggal kedaluwarsa harus sesuai dengan batch aktif yang dipilih.');
      }
      return (int) $rows[0]['id'];
    }
    if ($expires === '' || $expires < gmdate('Y-m-d'))
    {
      TaxonomyInput::fail('Batch baru memerlukan tanggal kedaluwarsa yang belum lewat.');
    }
    $insert = $this->connection->prepare('INSERT INTO batch_persediaan
      (produk_id, varian_produk_id, lokasi_stok_id, nomor_kode_batch, tanggal_kedaluwarsa, jumlah_awal_batch, jumlah_tersisa_batch)
      VALUES (?, ?, ?, ?, ?, ?, 0)');
    $insert->execute([$productId, $variantId, $locationId, $batch, $expires, $quantity]);
    return (int) $this->connection->lastInsertId();
  }
}
