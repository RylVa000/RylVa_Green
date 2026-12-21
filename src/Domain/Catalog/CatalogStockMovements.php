<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Security\PasswordHasher;

final class CatalogStockMovements
{
  private const APPROVAL_KIND = 'PENYESUAIAN_STOK_DI_ATAS_P23';
  private const PENDING = 'MENUNGGU_PERSETUJUAN_KEDUA';
  private const APPROVED = 'DISETUJUI_DAN_DIEKSEKUSI';
  private readonly ProductRepository $repository;
  private readonly CatalogStaffAccess $access;

  public function __construct(private readonly PDO $connection)
  {
    $this->repository = new ProductRepository($connection);
    $this->access = new CatalogStaffAccess($connection);
  }

  public function read(array $actor, string $sessionHash, array $query): array
  {
    $this->access->require($actor, $sessionHash);
    TaxonomyInput::fields($query, ['workspace', 'location', 'page']);
    $workspace = $query['workspace'] ?? 'movements';
    $page = TaxonomyInput::id($query['page'] ?? 1);
    $location = ($query['location'] ?? '') === '' ? null : TaxonomyInput::id($query['location']);
    $pending = (int) $this->repository->rows("SELECT COUNT(*) AS total FROM persetujuan_operasi_sensitif WHERE jenis_operasi = ? AND jenis_objek_target = 'produk' AND status_persetujuan = ?",
      [self::APPROVAL_KIND, self::PENDING])[0]['total'];
    $limit = (int) (new SystemParameterStore($this->connection))->value('P-23')['units'];
    if ($workspace === 'summary')
    {
      return ['pending' => $pending, 'adjustmentLimit' => $limit];
    }
    if ($workspace === 'movements')
    {
      $source = ' FROM riwayat_perubahan_stok_produk r JOIN produk p ON p.id = r.produk_id
        LEFT JOIN varian_produk v ON v.id = r.varian_produk_id JOIN lokasi_stok l ON l.id = r.lokasi_stok_id
        LEFT JOIN akun_pengguna a ON a.id = r.pelaku_akun_id LEFT JOIN batch_persediaan b ON b.id = r.batch_persediaan_id';
      $where = $location === null ? '' : ' WHERE r.lokasi_stok_id = ?';
      $values = $location === null ? [] : [$location];
      $total = (int) $this->repository->rows('SELECT COUNT(*) AS total' . $source . $where, $values)[0]['total'];
      $page = min($page, max(1, (int) ceil($total / 20)));
      $items = $this->repository->rows('SELECT r.id, p.id AS productId, p.nama_produk AS product, COALESCE(v.sku_varian, p.sku) AS sku,
        COALESCE(v.satuan_jual_varian, p.satuan_jual) AS unit, l.nama_lokasi AS location, r.jenis_mutasi_stok AS type,
        r.perubahan_kuantitas AS quantity, r.saldo_setelah_mutasi AS balance, r.alasan_mutasi AS reason,
        r.jenis_referensi AS referenceType, r.referensi_id AS referenceId, a.nama_lengkap AS actor, b.nomor_kode_batch AS batch,
        r.dibuat_pada AS createdAt' . $source . $where . ' ORDER BY r.id DESC LIMIT 20 OFFSET ' . (($page - 1) * 20), $values);
    }
    elseif ($workspace === 'approvals')
    {
      $source = ' FROM persetujuan_operasi_sensitif s LEFT JOIN produk p ON p.id = s.id_objek_target
        JOIN akun_pengguna a ON a.id = s.pengaju_akun_id LEFT JOIN akun_pengguna c ON c.id = s.penyetuju_kedua_akun_id
        WHERE s.jenis_operasi = ? AND s.jenis_objek_target = \'produk\'';
      $total = (int) $this->repository->rows('SELECT COUNT(*) AS total' . $source, [self::APPROVAL_KIND])[0]['total'];
      $page = min($page, max(1, (int) ceil($total / 20)));
      $rows = $this->repository->rows('SELECT s.*, p.nama_produk AS product, a.nama_lengkap AS actor, c.nama_lengkap AS checker'
        . $source . ' ORDER BY (s.status_persetujuan = ?) DESC, s.id DESC LIMIT 20 OFFSET ' . (($page - 1) * 20), [self::APPROVAL_KIND, self::PENDING]);
      $items = [];
      foreach ($rows as $row)
      {
        $payload = json_decode($row['usulan_perubahan_json'], true, 32, JSON_THROW_ON_ERROR);
        $item = $payload['input'] ?? [];
        $items[] = ['id' => (string) $row['id'], 'productId' => $row['id_objek_target'], 'product' => $row['product'] ?? 'Produk tidak tersedia',
          'sku' => $payload['sku'] ?? '', 'unit' => $payload['unit'] ?? '', 'location' => $payload['location'] ?? '',
          'quantity' => $item['quantity'] ?? 0, 'reason' => $row['alasan_tertulis_pengajuan'], 'actor' => $row['actor'],
          'createdAt' => $row['dibuat_pada'], 'status' => $row['status_persetujuan'], 'checker' => $row['checker'],
          'decisionReason' => $row['catatan_penyetuju_kedua'], 'canDecide' => $actor['peran'] === 'SUPERADMIN'
            && (int) $row['pengaju_akun_id'] !== (int) $actor['id'] && $row['status_persetujuan'] === self::PENDING];
      }
    }
    else
    {
      TaxonomyInput::fail('Ruang kerja stok tidak valid.');
    }
    return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / 20)),
      'pending' => $pending, 'adjustmentLimit' => $limit];
  }

  public function record(array $actor, string $sessionHash, array $body): array
  {
    $this->access->require($actor, $sessionHash);
    $input = $this->normalize($body);
    return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use ($actor, $sessionHash, $input): array
    {
      $this->access->require($actor, $sessionHash, true);
      $prior = $this->repository->rows("SELECT * FROM persetujuan_operasi_sensitif WHERE jenis_operasi = ? AND jenis_objek_target = 'produk'
        AND JSON_UNQUOTE(JSON_EXTRACT(usulan_perubahan_json, '$.input.key')) = ? FOR UPDATE", [self::APPROVAL_KIND, $input['key']]);
      if ($prior)
      {
        $payload = json_decode($prior[0]['usulan_perubahan_json'], true, 32, JSON_THROW_ON_ERROR);
        if ($payload['input'] != $input || (int) $prior[0]['pengaju_akun_id'] !== (int) $actor['id'])
        {
          throw new HttpException(409, 'STOCK_IDEMPOTENCY_CONFLICT', 'Kunci mutasi sudah dipakai untuk pengajuan lain.');
        }
        return ['approvalId' => (string) $prior[0]['id'], 'status' => $prior[0]['status_persetujuan'], 'replayed' => true];
      }
      [$product, $sku, $location] = $this->validateTarget($input);
      $limit = (int) (new SystemParameterStore($connection))->value('P-23')['units'];
      $existing = $this->repository->rows('SELECT id FROM riwayat_perubahan_stok_produk WHERE kunci_idempotensi = ?', [$input['key']]);
      if ($input['type'] === 'adjustment' && abs($input['quantity']) > $limit && !$existing)
      {
        $this->validateAvailability($input, $product);
        $payload = ['input' => $input, 'sku' => $sku['sku'], 'unit' => $sku['unit'], 'location' => $location['name']];
        $connection->prepare('INSERT INTO persetujuan_operasi_sensitif
          (jenis_operasi, jenis_objek_target, id_objek_target, pengaju_akun_id, alasan_tertulis_pengajuan, usulan_perubahan_json)
          VALUES (?, ?, ?, ?, ?, ?)')->execute([self::APPROVAL_KIND, 'produk', $input['productId'], $actor['id'], $input['reason'],
          json_encode($payload, JSON_THROW_ON_ERROR)]);
        $id = (int) $connection->lastInsertId();
        $audit($this->auditEntry($actor, $input['productId'], 'STOCK_ADJUSTMENT_REQUESTED', $input['reason'], ['approvalId' => $id, 'quantity' => $input['quantity']]));
        return ['approvalId' => (string) $id, 'status' => self::PENDING, 'replayed' => false];
      }
      return $this->apply($actor, $input, $product, $audit);
    });
  }

  public function decide(array $actor, string $sessionHash, array $input): array
  {
    $this->access->require($actor, $sessionHash);
    if ($actor['peran'] !== 'SUPERADMIN')
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Keputusan penyesuaian memerlukan SuperAdmin.');
    }
    TaxonomyInput::fields($input, ['id', 'approve', 'reason', 'currentPassword']);
    $id = TaxonomyInput::id($input['id'] ?? null);
    $reason = TaxonomyInput::text($input, 'reason', 5, 500);
    $password = $input['currentPassword'] ?? null;
    if (!is_bool($input['approve'] ?? null) || !is_string($password) || $password === '' || strlen($password) > 512)
    {
      TaxonomyInput::fail('Pilih keputusan dan konfirmasi kata sandi SuperAdmin.');
    }
    return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use ($actor, $sessionHash, $input, $id, $reason, $password): array
    {
      $this->access->require($actor, $sessionHash, true);
      $account = $this->repository->rows('SELECT hash_kata_sandi FROM akun_pengguna WHERE id = ?', [$actor['id']])[0];
      if (!(new PasswordHasher())->verify($password, $account['hash_kata_sandi'] ?? ''))
      {
        throw new HttpException(401, 'REAUTHENTICATION_REQUIRED', 'Kata sandi SuperAdmin tidak cocok.');
      }
      $request = $this->repository->rows("SELECT * FROM persetujuan_operasi_sensitif WHERE id = ? AND jenis_operasi = ? AND jenis_objek_target = 'produk' FOR UPDATE",
        [$id, self::APPROVAL_KIND])[0] ?? null;
      if (!$request || $request['status_persetujuan'] !== self::PENDING)
      {
        throw new HttpException(409, 'STOCK_APPROVAL_STALE', 'Pengajuan tidak tersedia atau sudah diputuskan.');
      }
      if ((int) $request['pengaju_akun_id'] === (int) $actor['id'])
      {
        throw new HttpException(403, 'SECOND_APPROVER_REQUIRED', 'Pengajuan harus diputuskan oleh SuperAdmin lain.');
      }
      $payload = json_decode($request['usulan_perubahan_json'], true, 32, JSON_THROW_ON_ERROR);
      $state = $input['approve'] ? self::APPROVED : 'DITOLAK';
      if ($input['approve'])
      {
        $movement = $payload['input'];
        [$product, $sku] = $this->validateTarget($movement);
        if ($sku['sku'] !== $payload['sku'] || $sku['unit'] !== $payload['unit'])
        {
          throw new HttpException(409, 'STOCK_APPROVAL_STALE', 'SKU atau satuan berubah. Tolak pengajuan lalu buat pengajuan baru.');
        }
        $batchId = $this->batch($movement, $product, $movement['locationId'], $movement['quantity'] > 0);
        $payload['approvedMovement'] = $this->ledgerInput($movement, (int) $request['pengaju_akun_id'], $batchId, $id, (int) $actor['id']);
      }
      $connection->prepare('UPDATE persetujuan_operasi_sensitif SET status_persetujuan = ?, penyetuju_kedua_akun_id = ?,
        catatan_penyetuju_kedua = ?, waktu_diputuskan = UTC_TIMESTAMP(), waktu_dieksekusi = ?, usulan_perubahan_json = ? WHERE id = ?')
        ->execute([$state, $actor['id'], $reason, $input['approve'] ? gmdate('Y-m-d H:i:s') : null, json_encode($payload, JSON_THROW_ON_ERROR), $id]);
      if ($input['approve'])
      {
        (new StockLedgerService($connection))->record($payload['approvedMovement']);
      }
      $audit($this->auditEntry($actor, (int) $request['id_objek_target'], $input['approve'] ? 'STOCK_ADJUSTMENT_APPROVED' : 'STOCK_ADJUSTMENT_REJECTED',
        $reason, ['approvalId' => $id, 'state' => $state]));
      return ['id' => (string) $id, 'status' => $state];
    });
  }

  private function normalize(array $body): array
  {
    TaxonomyInput::fields($body, ['productId', 'variantId', 'locationId', 'destinationId', 'type', 'quantity', 'reference', 'reason', 'idempotencyKey', 'batch', 'expires']);
    $type = $body['type'] ?? null;
    $quantity = $body['quantity'] ?? null;
    if (!in_array($type, ['adjustment', 'damage', 'transfer'], true) || !is_int($quantity) || $quantity === 0
      || abs($quantity) > 2147483647 || ($type !== 'adjustment' && $quantity < 1))
    {
      TaxonomyInput::fail('Jenis dan jumlah mutasi tidak valid.');
    }
    $key = TaxonomyInput::text($body, 'idempotencyKey', 36, 36);
    if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $key))
    {
      TaxonomyInput::fail('Identitas formulir mutasi tidak valid.');
    }
    $location = TaxonomyInput::id($body['locationId'] ?? null);
    $destination = $type === 'transfer' ? TaxonomyInput::id($body['destinationId'] ?? null) : null;
    if ($destination === $location || ($type !== 'transfer' && isset($body['destinationId'])))
    {
      TaxonomyInput::fail('Lokasi tujuan harus berbeda dari lokasi sumber.');
    }
    $reference = TaxonomyInput::text($body, 'reference', 1, 100);
    $reason = TaxonomyInput::text($body, 'reason', 1, 380) . '. Referensi: ' . $reference;
    $expires = TaxonomyInput::text($body, 'expires', 0, 10);
    if ($expires !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $expires) || !checkdate((int) substr($expires, 5, 2), (int) substr($expires, 8, 2), (int) substr($expires, 0, 4))))
    {
      TaxonomyInput::fail('Tanggal kedaluwarsa tidak valid.');
    }
    return ['productId' => TaxonomyInput::id($body['productId'] ?? null), 'variantId' => isset($body['variantId']) ? TaxonomyInput::id($body['variantId']) : null,
      'locationId' => $location, 'destinationId' => $destination, 'type' => $type, 'quantity' => $type === 'adjustment' ? $quantity : -$quantity,
      'reason' => $reason, 'key' => 'movement-' . $key, 'batch' => TaxonomyInput::text($body, 'batch', 0, 64), 'expires' => $expires];
  }

  private function validateTarget(array $input): array
  {
    $product = $this->repository->product($input['productId'], true);
    if ($product['kebijakan_stok_paket'] === 'STOK_DARI_KOMPONEN' || $product['jenis_produk'] === 'BUKET_KUSTOM')
    {
      throw new HttpException(422, 'STOCK_COMPONENTS', 'Catat stok pada SKU komponen atau bahan produksi.');
    }
    $sku = ['sku' => $product['sku'], 'unit' => $product['satuan_jual']];
    if ((bool) $product['memiliki_varian'] !== ($input['variantId'] !== null))
    {
      throw new HttpException(422, 'VARIANT_MISMATCH', 'Pilih SKU yang sesuai.');
    }
    if ($input['variantId'] !== null)
    {
      $sku = $this->repository->rows('SELECT sku_varian AS sku, satuan_jual_varian AS unit FROM varian_produk WHERE id = ? AND produk_id = ? FOR UPDATE',
        [$input['variantId'], $input['productId']])[0] ?? null;
      if ($sku === null)
      {
        throw new HttpException(422, 'VARIANT_MISMATCH', 'Varian bukan milik produk ini.');
      }
    }
    $location = $this->repository->rows("SELECT nama_lokasi AS name FROM lokasi_stok WHERE id = ? AND status_aktif = 'AKTIF' FOR UPDATE", [$input['locationId']])[0] ?? null;
    if ($location === null || ($input['destinationId'] !== null && !$this->repository->rows("SELECT id FROM lokasi_stok WHERE id = ? AND status_aktif = 'AKTIF' FOR UPDATE", [$input['destinationId']])))
    {
      throw new HttpException(422, 'LOCATION_INACTIVE', 'Pilih lokasi stok yang aktif.');
    }
    return [$product, $sku, $location];
  }

  private function validateAvailability(array $input, array $product): void
  {
    if ($input['quantity'] < 0)
    {
      $detail = $this->repository->detail($input['productId']);
      $balance = 0;
      foreach ($detail['stockByLocation'] as $row)
      {
        if ((int) $row['locationId'] === $input['locationId'] && ($row['sku'] === null ? null : (int) $row['sku']) === $input['variantId'])
        {
          $balance = (int) $row['balance'] - (int) $row['reserved'];
        }
      }
      if ($balance < -$input['quantity'])
      {
        throw new HttpException(409, 'INSUFFICIENT_STOCK', 'Stok bebas di lokasi tidak mencukupi.');
      }
    }
    // Validate the batch without creating physical stock while approval is pending.
    $batchId = $this->batch($input, $product, $input['locationId'], $input['quantity'] > 0, false);
    if ($batchId !== null && $input['quantity'] < 0)
    {
      $balance = (int) $this->repository->rows('SELECT jumlah_tersisa_batch FROM batch_persediaan WHERE id = ?', [$batchId])[0]['jumlah_tersisa_batch'];
      if ($balance < -$input['quantity'])
      {
        throw new HttpException(409, 'INSUFFICIENT_BATCH_STOCK', 'Sisa batch tidak mencukupi.');
      }
    }
  }

  private function batch(array $input, array $product, int $locationId, bool $inbound, bool $create = true): ?int
  {
    if (!(bool) $product['wajib_pencatatan_batch'])
    {
      if ($input['batch'] !== '' || $input['expires'] !== '')
      {
        TaxonomyInput::fail('Produk ini tidak menggunakan batch.');
      }
      return null;
    }
    if ($input['batch'] === '')
    {
      TaxonomyInput::fail('Isi nomor batch atau lot.');
    }
    $rows = $this->repository->rows('SELECT id, tanggal_kedaluwarsa FROM batch_persediaan WHERE produk_id = ? AND varian_produk_id <=> ?
      AND lokasi_stok_id = ? AND nomor_kode_batch = ? FOR UPDATE', [$input['productId'], $input['variantId'], $locationId, $input['batch']]);
    if (count($rows) > 1)
    {
      throw new HttpException(409, 'BATCH_AMBIGUOUS', 'Nomor batch ambigu.');
    }
    if ($rows)
    {
      if ($input['expires'] !== '' && $input['expires'] !== $rows[0]['tanggal_kedaluwarsa'])
      {
        TaxonomyInput::fail('Tanggal kedaluwarsa harus sesuai batch.');
      }
      return (int) $rows[0]['id'];
    }
    if (!$inbound || $input['expires'] === '' || $input['expires'] < gmdate('Y-m-d'))
    {
      TaxonomyInput::fail('Pilih batch yang tersedia atau isi kedaluwarsa batch baru.');
    }
    if (!$create)
    {
      return null;
    }
    $this->connection->prepare('INSERT INTO batch_persediaan
      (produk_id, varian_produk_id, lokasi_stok_id, nomor_kode_batch, tanggal_kedaluwarsa, jumlah_awal_batch, jumlah_tersisa_batch)
      VALUES (?, ?, ?, ?, ?, ?, 0)')->execute([$input['productId'], $input['variantId'], $locationId, $input['batch'], $input['expires'], abs($input['quantity'])]);
    return (int) $this->connection->lastInsertId();
  }

  private function ledgerInput(array $input, int $actor, ?int $batchId, ?int $approval = null, ?int $checker = null): array
  {
    $types = ['adjustment' => 'PENYESUAIAN', 'damage' => 'BARANG_RUSAK_BUANG', 'transfer' => 'TRANSFER_KELUAR'];
    $references = ['adjustment' => 'STOK_OPNAME', 'damage' => 'PEMUSNAHAN', 'transfer' => 'TRANSFER_LOKASI'];
    return ['productId' => $input['productId'], 'variantId' => $input['variantId'], 'locationId' => $input['locationId'],
      'type' => $types[$input['type']], 'delta' => $input['quantity'], 'referenceType' => $approval === null ? $references[$input['type']] : 'PERSETUJUAN_STOK',
      'referenceId' => $approval, 'idempotencyKey' => $input['key'], 'actorId' => $actor, 'approverId' => $checker,
      'reason' => $input['reason'], 'batchId' => $batchId, 'reservationId' => null];
  }

  private function apply(array $actor, array $input, array $product, callable $audit): array
  {
    $batch = $this->batch($input, $product, $input['locationId'], $input['quantity'] > 0);
    $ledger = new StockLedgerService($this->connection);
    $movement = $this->ledgerInput($input, (int) $actor['id'], $batch);
    $result = $ledger->record($movement);
    if ($input['type'] === 'transfer')
    {
      if ($batch !== null)
      {
        $source = $this->repository->rows('SELECT tanggal_kedaluwarsa AS expires FROM batch_persediaan WHERE id = ?', [$batch])[0];
        $input['expires'] = $source['expires'] ?? '';
      }
      $destinationBatch = $this->batch($input, $product, $input['destinationId'], true);
      $ledger->record([...$movement, 'type' => 'TRANSFER_MASUK', 'delta' => -$movement['delta'], 'locationId' => $input['destinationId'],
        'idempotencyKey' => $input['key'] . '-in', 'batchId' => $destinationBatch]);
    }
    if (!$result['replayed'])
    {
      $audit($this->auditEntry($actor, $input['productId'], 'STOCK_MOVEMENT_RECORDED', $input['reason'],
        ['ledgerId' => $result['ledgerId'], 'type' => $input['type'], 'quantity' => $input['quantity'], 'locationId' => $input['locationId'],
          'destinationId' => $input['destinationId']]));
    }
    return $result;
  }

  private function auditEntry(array $actor, int $productId, string $action, string $reason, array $after): array
  {
    return ['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => $action, 'objectType' => 'produk',
      'objectId' => (string) $productId, 'reason' => $reason, 'after' => $after];
  }
}
