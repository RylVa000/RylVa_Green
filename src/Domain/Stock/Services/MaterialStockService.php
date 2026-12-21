<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Stock\Services;

use PDO;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Security\PasswordHasher;

final class MaterialStockService
{
  private const TYPES = ['receipt' => 'PENERIMAAN_BAHAN', 'adjustment' => 'PENYESUAIAN_OPNAME_BAHAN', 'damage' => 'BAHAN_LAYU_RUSAK_BUANG',
    'transfer' => 'PENYESUAIAN_OPNAME_BAHAN', 'transferIn' => 'PENYESUAIAN_OPNAME_BAHAN', 'allocate' => 'ALOKASI_PRODUKSI_BUKET',
    'consume' => 'PEMAKAIAN_PRODUKSI_BUKET', 'release' => 'PEMBATALAN_ALOKASI_BUKET'];
  private const PENDING = 'MENUNGGU_PERSETUJUAN_KEDUA';
  private const MAX_MINOR = 999999999999;

  public function __construct(private readonly PDO $connection, private readonly MaterialInventoryRepository $repository)
  {
  }

  public function record(array $actor, array $body, callable $audit): array
  {
    TaxonomyInput::fields($body, ['materialId', 'locationId', 'type', 'quantity', 'unit', 'batchId', 'expires', 'destination', 'jobId', 'allocationId', 'reference', 'reason', 'idempotencyKey']);
    $type = $body['type'] ?? null;
    $quantity = MaterialInventoryRepository::minor($body['quantity'] ?? null);
    if (!in_array($type, ['receipt', 'adjustment', 'damage', 'transfer', 'allocate', 'consume'], true)
      || $quantity === 0 || ($type !== 'adjustment' && $quantity < 0))
    {
      TaxonomyInput::fail('Jenis dan jumlah mutasi bahan tidak valid.');
    }
    $input = ['materialId' => TaxonomyInput::id($body['materialId'] ?? null), 'locationId' => ($body['locationId'] ?? '') === 'initial' ? 'initial' : TaxonomyInput::id($body['locationId'] ?? null),
      'type' => $type, 'quantity' => $quantity, 'unit' => TaxonomyInput::text($body, 'unit', 1, 20), 'batch' => strtoupper(TaxonomyInput::text($body, 'batchId', 0, 64)),
      'expires' => TaxonomyInput::text($body, 'expires', 0, 10), 'destination' => $type === 'transfer' ? TaxonomyInput::id($body['destination'] ?? null) : null,
      'jobId' => $type === 'allocate' ? TaxonomyInput::id($body['jobId'] ?? null) : null, 'allocationId' => $type === 'consume' ? TaxonomyInput::id($body['allocationId'] ?? null) : null,
      'reference' => TaxonomyInput::text($body, 'reference', 1, 100), 'reason' => TaxonomyInput::text($body, 'reason', 5, 380), 'key' => $this->key($body)];
    $fingerprint = hash('sha256', json_encode([$actor['id'], $input], JSON_THROW_ON_ERROR));
    if ($replay = $this->replay($input['key'], $fingerprint))
    {
      return $replay;
    }
    $material = $this->repository->material($input['materialId'], true);
    $definition = $this->repository->project($material);
    if ($input['unit'] !== $definition['unit'])
    {
      $pack = array_column($definition['packaging'], 'factor', 'name');
      if ($type !== 'receipt' || !isset($pack[$input['unit']]))
      {
        TaxonomyInput::fail('Satuan mutasi tidak sesuai konfigurasi bahan.');
      }
      $factor = MaterialInventoryRepository::minor($pack[$input['unit']]);
      if ($quantity > intdiv(PHP_INT_MAX, $factor) || ($quantity * $factor) % 100 !== 0)
      {
        TaxonomyInput::fail('Konversi kemasan melebihi ketelitian saldo bahan.');
      }
      $input['quantity'] = intdiv($quantity * $factor, 100);
    }
    if (abs($input['quantity']) > self::MAX_MINOR)
    {
      TaxonomyInput::fail('Jumlah melebihi kapasitas saldo bahan.');
    }
    if ($input['locationId'] === 'initial')
    {
      if ($type !== 'receipt' || $actor['peran'] !== 'SUPERADMIN' || $this->repository->rows('SELECT id FROM lokasi_stok LIMIT 1 FOR UPDATE'))
      {
        throw new HttpException(409, 'LOCATION_INACTIVE', 'Pilih lokasi stok aktif. Hanya SuperAdmin yang dapat menyiapkan lokasi pertama.');
      }
      $this->connection->exec("INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi, jenis_lokasi, status_lokasi_default_jual, status_aktif)
        VALUES ('GUDANG-PUSAT', 'Gudang Pusat', 'GUDANG_PENYIMPANAN', 1, 'AKTIF')");
      $input['locationId'] = (int) $this->connection->lastInsertId();
      $audit(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'STOCK_LOCATION_CREATED', 'objectType' => 'lokasi_stok',
        'objectId' => (string) $input['locationId'], 'reason' => 'Menyiapkan lokasi penerimaan bahan pertama.']);
    }
    if ($type === 'adjustment' && abs($input['quantity']) > (int) (new SystemParameterStore($this->connection))->value('P-23')['units'] * 100)
    {
      // An approval is a proposal. No inventory or batch is created while it is pending.
      $context = $this->context($material, $input);
      $this->checkPosition($context, $input['quantity'], 0);
      $input['fingerprint'] = $fingerprint;
      $this->connection->prepare("INSERT INTO persetujuan_operasi_sensitif (jenis_operasi, jenis_objek_target, id_objek_target,
        pengaju_akun_id, alasan_tertulis_pengajuan, usulan_perubahan_json) VALUES ('PENYESUAIAN_STOK_DI_ATAS_P23', 'bahan_produksi', ?, ?, ?, ?)")
        ->execute([$input['materialId'], $actor['id'], $input['reason'], json_encode($input, JSON_THROW_ON_ERROR)]);
      $id = (int) $this->connection->lastInsertId();
      $audit($this->entry($actor, $input['materialId'], 'MATERIAL_ADJUSTMENT_REQUESTED', $input['reason'], ['approvalId' => $id, 'quantity' => $input['quantity']]));
      return ['id' => (string) $input['materialId'], 'approvalId' => (string) $id, 'status' => self::PENDING];
    }
    return $this->apply($actor, $material, $input, $fingerprint, $audit);
  }

  public function release(array $actor, array $body, callable $audit): array
  {
    TaxonomyInput::fields($body, ['allocationId', 'reason', 'idempotencyKey']);
    $id = TaxonomyInput::id($body['allocationId'] ?? null);
    $reason = TaxonomyInput::text($body, 'reason', 5, 380);
    $key = $this->key($body);
    $fingerprint = hash('sha256', json_encode([$actor['id'], $id, $reason, $key], JSON_THROW_ON_ERROR));
    if ($replay = $this->replay($key, $fingerprint))
    {
      return $replay;
    }
    $allocation = $this->allocation($id);
    $material = $this->repository->material((int) $allocation['bahan_produksi_id'], true);
    $input = ['materialId' => (int) $material['id'], 'locationId' => (int) $allocation['lokasi_stok_id'], 'type' => 'release',
      'quantity' => $this->remaining($allocation), 'unit' => array_search($material['satuan_bahan'], MaterialInventoryRepository::UNITS, true),
      'batch' => $allocation['batch'] ?? '', 'expires' => '', 'destination' => null, 'jobId' => null, 'allocationId' => $id,
      'reference' => $allocation['code'], 'reason' => $reason, 'key' => $key];
    if ($input['quantity'] <= 0)
    {
      throw new HttpException(409, 'ALLOCATION_CLOSED', 'Alokasi sudah habis atau dilepas.');
    }
    return $this->apply($actor, $material, $input, $fingerprint, $audit);
  }

  public function decide(array $actor, array $body, callable $audit): array
  {
    if ($actor['peran'] !== 'SUPERADMIN')
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Keputusan memerlukan SuperAdmin.');
    }
    TaxonomyInput::fields($body, ['id', 'approve', 'reason', 'currentPassword']);
    $id = TaxonomyInput::id($body['id'] ?? null);
    $reason = TaxonomyInput::text($body, 'reason', 5, 500);
    $password = $body['currentPassword'] ?? null;
    if (!is_bool($body['approve'] ?? null) || !is_string($password) || $password === '' || strlen($password) > 512)
    {
      TaxonomyInput::fail('Pilih keputusan dan isi kata sandi SuperAdmin.');
    }
    $account = $this->repository->rows('SELECT hash_kata_sandi FROM akun_pengguna WHERE id = ?', [$actor['id']])[0];
    if (!(new PasswordHasher())->verify($password, $account['hash_kata_sandi'] ?? ''))
    {
      throw new HttpException(401, 'REAUTHENTICATION_REQUIRED', 'Kata sandi SuperAdmin tidak cocok.');
    }
    $request = $this->repository->rows("SELECT * FROM persetujuan_operasi_sensitif WHERE id = ? AND jenis_operasi = 'PENYESUAIAN_STOK_DI_ATAS_P23'
      AND jenis_objek_target = 'bahan_produksi' FOR UPDATE", [$id])[0] ?? null;
    if (!$request || $request['status_persetujuan'] !== self::PENDING)
    {
      throw new HttpException(409, 'MATERIAL_APPROVAL_STALE', 'Pengajuan sudah diputuskan atau tidak ditemukan.');
    }
    if ((int) $request['pengaju_akun_id'] === (int) $actor['id'])
    {
      throw new HttpException(403, 'SECOND_APPROVER_REQUIRED', 'Pengajuan harus diputuskan oleh SuperAdmin lain.');
    }
    $input = json_decode($request['usulan_perubahan_json'], true, 32, JSON_THROW_ON_ERROR);
    $state = $body['approve'] ? 'DISETUJUI_DAN_DIEKSEKUSI' : 'DITOLAK';
    if ($body['approve'])
    {
      $material = $this->repository->material((int) $request['id_objek_target'], true);
      if (MaterialInventoryRepository::UNITS[$input['unit']] !== $material['satuan_bahan'])
      {
        throw new HttpException(409, 'MATERIAL_APPROVAL_STALE', 'Satuan bahan berubah. Tolak lalu ajukan kembali.');
      }
      $this->apply($actor, $material, $input, $input['fingerprint'], $audit, $id);
    }
    $this->connection->prepare('UPDATE persetujuan_operasi_sensitif SET status_persetujuan = ?, penyetuju_kedua_akun_id = ?,
      catatan_penyetuju_kedua = ?, waktu_diputuskan = UTC_TIMESTAMP(), waktu_dieksekusi = ? WHERE id = ?')
      ->execute([$state, $actor['id'], $reason, $body['approve'] ? gmdate('Y-m-d H:i:s') : null, $id]);
    $audit($this->entry($actor, (int) $request['id_objek_target'], 'MATERIAL_ADJUSTMENT_DECIDED', $reason, ['approvalId' => $id, 'status' => $state]));
    return ['id' => (string) $request['id_objek_target'], 'status' => $state];
  }

  private function key(array $body): string
  {
    $key = TaxonomyInput::text($body, 'idempotencyKey', 36, 36);
    if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $key))
    {
      TaxonomyInput::fail('Identitas pencatatan bahan tidak valid.');
    }
    return 'material-' . $key;
  }

  private function replay(string $key, string $fingerprint): ?array
  {
    $ledger = $this->repository->rows('SELECT r.bahan_produksi_id, d.fingerprint FROM riwayat_perubahan_stok_bahan r
      JOIN detail_mutasi_bahan d ON d.riwayat_id = r.id WHERE r.kunci_idempotensi = ?', [$key])[0] ?? null;
    $approval = $this->repository->rows("SELECT id, id_objek_target, status_persetujuan, usulan_perubahan_json FROM persetujuan_operasi_sensitif
      WHERE jenis_operasi = 'PENYESUAIAN_STOK_DI_ATAS_P23' AND jenis_objek_target = 'bahan_produksi'
      AND JSON_UNQUOTE(JSON_EXTRACT(usulan_perubahan_json, '$.key')) = ?", [$key])[0] ?? null;
    if ($ledger === null && $approval === null)
    {
      return null;
    }
    $original = $ledger['fingerprint'] ?? json_decode($approval['usulan_perubahan_json'], true, 32, JSON_THROW_ON_ERROR)['fingerprint'];
    if (!hash_equals($original, $fingerprint))
    {
      throw new HttpException(409, 'MATERIAL_IDEMPOTENCY_CONFLICT', 'Identitas pencatatan sudah digunakan untuk mutasi lain.');
    }
    return ['id' => (string) ($ledger['bahan_produksi_id'] ?? $approval['id_objek_target']), 'replayed' => true,
      ...($approval ? ['approvalId' => (string) $approval['id'], 'status' => $approval['status_persetujuan']] : [])];
  }

  private function context(array $material, array $input, bool $createBatch = false): array
  {
    $type = $input['type'];
    $location = $this->repository->rows('SELECT status_aktif FROM lokasi_stok WHERE id = ? FOR UPDATE', [$input['locationId']])[0] ?? null;
    $inbound = $type === 'receipt' || ($type === 'adjustment' && $input['quantity'] > 0);
    if (!$location || (($inbound || in_array($type, ['allocate', 'consume'], true)) && $location['status_aktif'] !== 'AKTIF'))
    {
      throw new HttpException(422, 'LOCATION_INACTIVE', 'Lokasi stok tidak tersedia untuk pencatatan ini.');
    }
    if ($material['status_aktif'] !== 'AKTIF' && !in_array($type, ['damage', 'adjustment', 'release'], true))
    {
      throw new HttpException(409, 'MATERIAL_INACTIVE', 'Bahan nonaktif hanya dapat dikoreksi, dibuang, atau dilepas alokasinya.');
    }
    $total = $this->repository->rows('SELECT COALESCE(SUM(jumlah_stok_saldo), 0) AS saldo FROM stok_bahan_produksi WHERE bahan_produksi_id = ?', [$material['id']])[0];
    if (MaterialInventoryRepository::minor($total['saldo']) !== MaterialInventoryRepository::minor($material['jumlah_stok_bahan']))
    {
      throw new HttpException(409, 'MATERIAL_STOCK_INCONSISTENT', 'Saldo ringkasan bahan berbeda dari saldo lokasi. Periksa persediaan sebelum mutasi.');
    }
    $row = $this->repository->rows('SELECT * FROM stok_bahan_produksi WHERE bahan_produksi_id = ? AND lokasi_stok_id = ? FOR UPDATE',
      [$material['id'], $input['locationId']])[0] ?? null;
    $balance = MaterialInventoryRepository::minor($row['jumlah_stok_saldo'] ?? '0');
    $allocated = MaterialInventoryRepository::minor($row['jumlah_stok_dialokasikan'] ?? '0');
    $batch = null;
    if ((bool) $material['lacak_batch'])
    {
      $sum = $this->repository->rows('SELECT COALESCE(SUM(saldo), 0) AS saldo, COALESCE(SUM(dialokasikan), 0) AS allocated
        FROM batch_bahan_produksi WHERE bahan_produksi_id = ? AND lokasi_stok_id = ?', [$material['id'], $input['locationId']])[0];
      if (MaterialInventoryRepository::minor($sum['saldo']) !== $balance || MaterialInventoryRepository::minor($sum['allocated']) !== $allocated)
      {
        throw new HttpException(409, 'MATERIAL_BATCH_INCONSISTENT', 'Saldo batch berbeda dari saldo lokasi. Periksa saldo sebelum mutasi.');
      }
      $batch = $this->batch($input, $input['locationId'], $type === 'receipt', $createBatch);
      if ($batch && $batch['tanggal_kedaluwarsa'] < MaterialInventoryRepository::today() && ($inbound || in_array($type, ['transfer', 'allocate', 'consume'], true)))
      {
        throw new HttpException(409, 'MATERIAL_BATCH_EXPIRED', 'Batch lewat batas pakai. Lepaskan alokasi atau catat rusak/buang.');
      }
    }
    elseif ($input['batch'] !== '' || $input['expires'] !== '')
    {
      TaxonomyInput::fail('Bahan ini tidak menggunakan pencatatan batch.');
    }
    return ['stock' => $row, 'balance' => $balance, 'allocated' => $allocated, 'batch' => $batch];
  }

  private function batch(array $input, int $location, bool $mayCreate, bool $create): ?array
  {
    if (!preg_match('/^[A-Z0-9][A-Z0-9._-]{1,63}$/D', $input['batch']))
    {
      TaxonomyInput::fail('Pilih atau isi kode batch yang valid.');
    }
    if ($mayCreate && (!$this->validDate($input['expires']) || $input['expires'] < MaterialInventoryRepository::today()))
    {
      TaxonomyInput::fail('Penerimaan batch memerlukan batas pakai hari ini atau setelahnya.');
    }
    $rows = $this->repository->rows('SELECT * FROM batch_bahan_produksi WHERE bahan_produksi_id = ? AND nomor_batch = ? FOR UPDATE',
      [$input['materialId'], $input['batch']]);
    $existing = null;
    foreach ($rows as $row)
    {
      if ($input['expires'] !== '' && $row['tanggal_kedaluwarsa'] !== $input['expires'])
      {
        TaxonomyInput::fail('Kode batch sudah mempunyai batas pakai berbeda.');
      }
      if ((int) $row['lokasi_stok_id'] === $location)
      {
        $existing = $row;
      }
    }
    if ($existing !== null)
    {
      return $existing;
    }
    if (!$mayCreate || !$this->validDate($input['expires']) || $input['expires'] < MaterialInventoryRepository::today())
    {
      TaxonomyInput::fail('Batch baru memerlukan tanggal batas pakai yang valid.');
    }
    if (!$create)
    {
      return null;
    }
    $received = $rows[0]['tanggal_terima'] ?? MaterialInventoryRepository::today();
    $this->connection->prepare('INSERT INTO batch_bahan_produksi (bahan_produksi_id, lokasi_stok_id, nomor_batch, tanggal_terima, tanggal_kedaluwarsa)
      VALUES (?, ?, ?, ?, ?)')->execute([$input['materialId'], $location, $input['batch'], $received, $input['expires']]);
    return $this->repository->rows('SELECT * FROM batch_bahan_produksi WHERE id = ?', [(int) $this->connection->lastInsertId()])[0];
  }

  private function validDate(string $date): bool
  {
    return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
  }

  private function checkPosition(array $context, int $delta, int $reserved): void
  {
    $balance = $context['balance'] + $delta;
    $allocated = $context['allocated'] + $reserved;
    if ($balance < 0 || $allocated < 0 || $allocated > $balance || $balance > self::MAX_MINOR)
    {
      throw new HttpException(409, 'MATERIAL_STOCK_RESERVED', 'Saldo bebas bahan tidak mencukupi atau melebihi kapasitas.');
    }
    if ($context['batch'] !== null)
    {
      $batchBalance = MaterialInventoryRepository::minor($context['batch']['saldo']) + $delta;
      $batchAllocated = MaterialInventoryRepository::minor($context['batch']['dialokasikan']) + $reserved;
      if ($batchBalance < 0 || $batchAllocated < 0 || $batchAllocated > $batchBalance || $batchBalance > self::MAX_MINOR)
      {
        throw new HttpException(409, 'MATERIAL_BATCH_RESERVED', 'Saldo bebas pada batch tidak mencukupi.');
      }
    }
  }

  private function allocation(int $id): array
  {
    $row = $this->repository->rows('SELECT a.*, b.nomor_batch AS batch, j.nomor_instruksi_kerja AS code, j.status_produksi_buket AS jobStatus, o.status_pesanan AS orderStatus
      FROM alokasi_bahan_produksi a JOIN produksi_buket_pesanan j ON j.id = a.produksi_buket_pesanan_id
      JOIN pesanan o ON o.id = j.pesanan_id
      LEFT JOIN batch_bahan_produksi b ON b.id = a.batch_bahan_id WHERE a.id = ? FOR UPDATE', [$id])[0] ?? null;
    if (!$row)
    {
      throw new HttpException(404, 'ALLOCATION_NOT_FOUND', 'Alokasi bahan tidak ditemukan.');
    }
    return $row;
  }

  private function remaining(array $allocation): int
  {
    return MaterialInventoryRepository::minor($allocation['jumlah']) - MaterialInventoryRepository::minor($allocation['terpakai']) - MaterialInventoryRepository::minor($allocation['dilepas']);
  }

  private function allocate(array $actor, array $input, array $context): array
  {
    $job = $this->repository->rows('SELECT j.*, o.status_pesanan FROM produksi_buket_pesanan j JOIN pesanan o ON o.id = j.pesanan_id WHERE j.id = ? FOR UPDATE', [$input['jobId']])[0] ?? null;
    if (!$job || (int) $job['lokasi_stok_id'] !== $input['locationId'] || in_array($job['status_produksi_buket'], ['SELESAI_DIRANGKAI', 'DIBATALKAN'], true)
      || !in_array($job['status_pesanan'], ['SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'PERLU_PENANGANAN'], true))
    {
      throw new HttpException(409, 'PRODUCTION_JOB_UNAVAILABLE', 'Pilih pekerjaan produksi aktif di lokasi sumber.');
    }
    $need = null;
    if ($job['konfigurasi_buket_pesanan_id'] !== null)
    {
      $need = $this->repository->rows('SELECT * FROM kebutuhan_bahan_buket_pesanan WHERE konfigurasi_buket_pesanan_id = ? AND bahan_produksi_id = ? FOR UPDATE',
        [$job['konfigurasi_buket_pesanan_id'], $input['materialId']])[0] ?? null;
    }
    if ($job['konfigurasi_buket_pesanan_id'] !== null && !$need)
    {
      throw new HttpException(409, 'MATERIAL_REQUIREMENT_MISSING', 'Bahan tidak terdaftar dalam snapshot produksi.');
    }
    if ($need)
    {
      $held = $this->repository->rows('SELECT COALESCE(SUM(jumlah - terpakai - dilepas), 0) AS total FROM alokasi_bahan_produksi WHERE kebutuhan_bahan_id = ?', [$need['id']])[0]['total'];
      if ($need['status_alokasi_bahan'] === 'DIBATALKAN' || MaterialInventoryRepository::minor($held) + MaterialInventoryRepository::minor($need['total_kuantitas_bahan_terpakai_aktual']) + $input['quantity']
        > MaterialInventoryRepository::minor($need['total_kuantitas_bahan_dibutuhkan']))
      {
        throw new HttpException(409, 'MATERIAL_REQUIREMENT_EXCEEDED', 'Alokasi melebihi kebutuhan bahan pesanan.');
      }
    }
    $this->connection->prepare('INSERT INTO alokasi_bahan_produksi (bahan_produksi_id, lokasi_stok_id, batch_bahan_id,
      produksi_buket_pesanan_id, kebutuhan_bahan_id, jumlah, pengaju_akun_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
      ->execute([$input['materialId'], $input['locationId'], $context['batch']['id'] ?? null, $input['jobId'], $need['id'] ?? null,
        MaterialInventoryRepository::decimal($input['quantity']), $actor['id']]);
    return $this->allocation((int) $this->connection->lastInsertId());
  }

  private function requirement(?int $id, int $consumed): void
  {
    if ($id === null)
    {
      return;
    }
    $row = $this->repository->rows('SELECT * FROM kebutuhan_bahan_buket_pesanan WHERE id = ? FOR UPDATE', [$id])[0];
    $actual = MaterialInventoryRepository::minor($row['total_kuantitas_bahan_terpakai_aktual']) + $consumed;
    $held = MaterialInventoryRepository::minor($this->repository->rows('SELECT COALESCE(SUM(jumlah - terpakai - dilepas), 0) AS held FROM alokasi_bahan_produksi WHERE kebutuhan_bahan_id = ?', [$id])[0]['held']);
    $status = $row['status_alokasi_bahan'] === 'DIBATALKAN' ? 'DIBATALKAN' : ($actual >= MaterialInventoryRepository::minor($row['total_kuantitas_bahan_dibutuhkan'])
      ? 'TERPAKAI_PRODUKSI' : ($held > 0 ? 'DIALOKASIKAN' : 'DIHITUNG'));
    $this->connection->prepare('UPDATE kebutuhan_bahan_buket_pesanan SET total_kuantitas_bahan_terpakai_aktual = ?, status_alokasi_bahan = ? WHERE id = ?')
      ->execute([MaterialInventoryRepository::decimal($actual), $status, $id]);
  }

  private function apply(array $actor, array $material, array $input, string $fingerprint, callable $audit, ?int $approvalId = null): array
  {
    $context = $this->context($material, $input, true);
    $quantity = $input['quantity'];
    $type = $input['type'];
    $delta = match ($type) { 'receipt', 'adjustment' => $quantity, 'damage', 'transfer', 'consume' => -$quantity, default => 0 };
    $reserved = match ($type) { 'allocate' => $quantity, 'consume', 'release' => -$quantity, default => 0 };
    $this->checkPosition($context, $delta, $reserved);
    $allocation = null;
    if ($type === 'allocate')
    {
      $allocation = $this->allocate($actor, $input, $context);
    }
    elseif (in_array($type, ['consume', 'release'], true))
    {
      $allocation = $this->allocation($input['allocationId']);
      if ((int) $allocation['bahan_produksi_id'] !== $input['materialId'] || (int) $allocation['lokasi_stok_id'] !== $input['locationId']
        || ($allocation['batch'] ?? '') !== $input['batch'] || $quantity > $this->remaining($allocation)
        || ($type === 'consume' && (in_array($allocation['jobStatus'], ['SELESAI_DIRANGKAI', 'DIBATALKAN'], true)
          || !in_array($allocation['orderStatus'], ['SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'PERLU_PENANGANAN'], true))))
      {
        throw new HttpException(409, 'ALLOCATION_MISMATCH', 'Alokasi tidak sesuai atau sisa alokasi sudah berubah.');
      }
      $column = $type === 'consume' ? 'terpakai' : 'dilepas';
      $this->connection->prepare("UPDATE alokasi_bahan_produksi SET $column = $column + ? WHERE id = ?")
        ->execute([MaterialInventoryRepository::decimal($quantity), $allocation['id']]);
    }
    $ledger = $this->writePosition($actor, $material, $input, $context, $delta, $reserved, $fingerprint, $allocation, $approvalId);
    if ($type === 'transfer')
    {
      if ($input['destination'] === $input['locationId'])
      {
        TaxonomyInput::fail('Lokasi sumber dan tujuan harus berbeda.');
      }
      $target = [...$input, 'locationId' => $input['destination'], 'type' => 'receipt', 'quantity' => $quantity,
        'expires' => $context['batch']['tanggal_kedaluwarsa'] ?? '', 'key' => $input['key'] . '-in'];
      $destination = $this->context($this->repository->material((int) $material['id'], true), $target, true);
      $this->checkPosition($destination, $quantity, 0);
      $this->writePosition($actor, $material, [...$target, 'type' => 'transferIn'], $destination, $quantity, 0, $fingerprint, null, null);
    }
    if ($allocation)
    {
      $this->requirement($allocation['kebutuhan_bahan_id'] === null ? null : (int) $allocation['kebutuhan_bahan_id'], $type === 'consume' ? $quantity : 0);
    }
    $audit($this->entry($actor, $input['materialId'], 'MATERIAL_STOCK_RECORDED', $input['reason'], ['ledgerId' => $ledger, 'type' => $type,
      'physicalDelta' => $delta, 'allocatedDelta' => $reserved, 'locationId' => $input['locationId'], 'batch' => $input['batch'], 'approvalId' => $approvalId]));
    return ['id' => (string) $input['materialId'], 'ledgerId' => (string) $ledger];
  }

  private function writePosition(array $actor, array $material, array $input, array $context, int $delta, int $reserved, string $fingerprint, ?array $allocation, ?int $approvalId): int
  {
    $after = $context['balance'] + $delta;
    $held = $context['allocated'] + $reserved;
    $this->connection->prepare('INSERT INTO stok_bahan_produksi (bahan_produksi_id, lokasi_stok_id, jumlah_stok_saldo, jumlah_stok_dialokasikan)
      VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE jumlah_stok_saldo = VALUES(jumlah_stok_saldo), jumlah_stok_dialokasikan = VALUES(jumlah_stok_dialokasikan)')
      ->execute([$input['materialId'], $input['locationId'], MaterialInventoryRepository::decimal($after), MaterialInventoryRepository::decimal($held)]);
    if ($delta !== 0)
    {
      $total = MaterialInventoryRepository::minor($this->repository->rows('SELECT jumlah_stok_bahan FROM bahan_produksi WHERE id = ?', [$material['id']])[0]['jumlah_stok_bahan']) + $delta;
      if ($total < 0 || $total > self::MAX_MINOR)
      {
        throw new HttpException(409, 'MATERIAL_STOCK_LIMIT', 'Saldo total bahan melebihi kapasitas.');
      }
      $this->connection->prepare('UPDATE bahan_produksi SET jumlah_stok_bahan = ? WHERE id = ?')->execute([MaterialInventoryRepository::decimal($total), $material['id']]);
    }
    if ($context['batch'] !== null)
    {
      $this->connection->prepare('UPDATE batch_bahan_produksi SET saldo = saldo + ?, dialokasikan = dialokasikan + ? WHERE id = ?')
        ->execute([MaterialInventoryRepository::decimal($delta), MaterialInventoryRepository::decimal($reserved), $context['batch']['id']]);
    }
    $referenceType = $approvalId !== null ? 'PERSETUJUAN_STOK_BAHAN' : ($allocation ? 'PRODUKSI_BUKET' : match ($input['type'])
    { 'receipt' => 'PENERIMAAN_BAHAN', 'transfer', 'transferIn' => 'TRANSFER_BAHAN', 'damage' => 'PEMUSNAHAN_BAHAN', default => 'OPNAME_BAHAN' });
    $this->connection->prepare('INSERT INTO riwayat_perubahan_stok_bahan (bahan_produksi_id, lokasi_stok_id, jenis_mutasi_bahan,
      perubahan_kuantitas, saldo_setelah_mutasi, jenis_referensi, referensi_id, kunci_idempotensi, pelaku_akun_id, alasan_mutasi)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$material['id'], $input['locationId'], self::TYPES[$input['type']],
      MaterialInventoryRepository::decimal($delta !== 0 ? $delta : $reserved), MaterialInventoryRepository::decimal($after), $referenceType,
      $approvalId ?? $allocation['produksi_buket_pesanan_id'] ?? null, $input['key'], $actor['id'], $input['reason'] . '. Referensi: ' . $input['reference']]);
    $id = (int) $this->connection->lastInsertId();
    $this->connection->prepare('INSERT INTO detail_mutasi_bahan (riwayat_id, jenis_ui, batch_bahan_id, alokasi_bahan_id, referensi_dokumen, fingerprint)
      VALUES (?, ?, ?, ?, ?, ?)')->execute([$id, $input['type'], $context['batch']['id'] ?? null, $allocation['id'] ?? null, $input['reference'], $fingerprint]);
    return $id;
  }

  private function entry(array $actor, int $id, string $action, string $reason, array $after): array
  {
    return ['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'objectType' => 'bahan_produksi', 'objectId' => (string) $id,
      'action' => $action, 'reason' => $reason, 'after' => $after];
  }
}
