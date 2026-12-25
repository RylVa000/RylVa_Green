<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\BouquetCustomization\Services;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Catalog\CatalogStaffAccess;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Orders\OrderFulfillment;
use RylvaGreen\Domain\Stock\Services\MaterialInventoryRepository as Materials;
use RylvaGreen\Domain\Stock\Services\MaterialStockService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;

final class BouquetProduction
{
  private readonly Materials $repository;
  private readonly BouquetRecipes $recipes;
  private readonly CatalogStaffAccess $access;
  private readonly MaterialStockService $stock;

  public function __construct(private readonly PDO $connection)
  {
    $this->repository = new Materials($connection);
    $this->recipes = new BouquetRecipes($connection);
    $this->access = new CatalogStaffAccess($connection);
    $this->stock = new MaterialStockService($connection, $this->repository);
  }

  public function read(array $actor, string $sessionHash): array
  {
    $this->access->require($actor, $sessionHash);
    return (new TransactionManager($this->connection))->run(function () use ($actor): array
    {
      $inventory = $this->repository->snapshot($actor);
      $jobs = [];
      foreach ($this->repository->rows("SELECT j.*, i.nama_produk_snapshot AS name, i.kuantitas, i.subtotal_baris_rupiah,
        o.nomor_pesanan, o.status_pesanan, o.tanggal_pengiriman, o.slot_pengiriman_kode, a.nama_lengkap AS customer,
        c.ringkasan_konfigurasi_json, c.nama_label_buket_snapshot, c.tema_warna_dominan_snapshot,
        c.pesan_kartu_ucapan_buket_snapshot, c.nama_pengirim_kartu_buket_snapshot, c.catatan_perangkai_snapshot
        FROM produksi_buket_pesanan j JOIN item_pesanan i ON i.id = j.item_pesanan_id
        JOIN pesanan o ON o.id = j.pesanan_id JOIN akun_pengguna a ON a.id = o.akun_pengguna_id
        LEFT JOIN konfigurasi_buket_pesanan c ON c.id = j.konfigurasi_buket_pesanan_id
        WHERE o.status_pesanan NOT IN ('MENUNGGU_PEMBAYARAN', 'DIBATALKAN')
        AND (o.status_pembayaran = 'BERHASIL' OR o.status_adalah_cod = 1)
        AND j.status_produksi_buket <> 'DIBATALKAN' ORDER BY j.id DESC") as $row)
      {
        $snapshot = json_decode($row['ringkasan_konfigurasi_json'] ?? '{}', true, 64, JSON_THROW_ON_ERROR);
        $needs = $this->needs($row);
        $history = $this->repository->rows("SELECT h.*, a.nama_lengkap AS actor FROM riwayat_status_produksi_buket h
          LEFT JOIN akun_pengguna a ON a.id = h.pelaku_akun_id WHERE h.produksi_buket_pesanan_id = ? ORDER BY h.id", [$row['id']]);
        $status = $row['status_produksi_buket'];
        $jobs[] = [
          'id' => (string) $row['id'],
          'code' => $row['nomor_instruksi_kerja'],
          'orderId' => $row['nomor_pesanan'],
          'orderKey' => (string) $row['pesanan_id'],
          'locationId' => (string) $row['lokasi_stok_id'],
          'customer' => $row['customer'],
          'name' => $row['name'],
          'label' => trim((string) ($row['nama_label_buket_snapshot'] ?? '')),
          'theme' => trim((string) ($row['tema_warna_dominan_snapshot'] ?? '')),
          'cardMessage' => trim((string) ($row['pesan_kartu_ucapan_buket_snapshot'] ?? '')),
          'cardSender' => trim((string) ($row['nama_pengirim_kartu_buket_snapshot'] ?? '')),
          'baseMaterials' => $snapshot['baseMaterials'] ?? [],
          'layoutPreview' => is_string($snapshot['draft']['layout']['previewImage'] ?? null) ? $snapshot['draft']['layout']['previewImage'] : '',
          'hasCustomLayout' => !empty($snapshot['draft']['layout']['offsets']) || !empty($snapshot['draft']['layout']['layers']),
          'recipeId' => $snapshot['recipeId'] ?? '',
          'recipeVersion' => $snapshot['version'] ?? 0,
          'quantity' => (int) $row['kuantitas'],
          'choices' => $snapshot['choices'] ?? [],
          'price' => (int) $row['subtotal_baris_rupiah'],
          'slot' => trim(($row['tanggal_pengiriman'] ?? '') . ' ' . ($row['slot_pengiriman_kode'] ?? '')) ?: 'Tanpa jadwal',
          'deadline' => $row['waktu_target_selesai'] ? self::iso($row['waktu_target_selesai']) : null,
          'status' => match ($status) { 'MENUNGGU_JADWAL', 'BAHAN_DISIAPKAN' => 'ready', 'SELESAI_DIRANGKAI' => 'complete', default => 'preparing' },
          'issue' => !$needs ? 'Snapshot kebutuhan bahan belum tersedia.' : ($status === 'TERKENDALA_BAHAN' ? ($row['catatan_produksi'] ?: 'Kendala bahan') : ''),
          'note' => trim((string) ($row['catatan_perangkai_snapshot'] ?? '')),
          'needs' => array_map(fn (array $need): array =>
            ['materialId' => (string) $need['bahan_produksi_id'], 'units' => Materials::minor($need['total_kuantitas_bahan_dibutuhkan'])], $needs),
          'history' => array_map(fn (array $event): array => ['label' => self::label($event['status_baru']), 'reason' => $event['catatan_perubahan'] ?? '',
            'actor' => $event['actor'] ?? 'Sistem', 'at' => self::iso($event['dibuat_pada'])], $history),
        ];
      }
      return [...$inventory, 'jobs' => $jobs, 'recipes' => $this->recipes->all(), 'products' => $this->recipes->products()];
    });
  }

  public function mutate(array $actor, string $hash, string $action, array $body): array
  {
    $this->access->require($actor, $hash);
    return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use ($actor, $hash, $action, $body): array
    {
      $this->access->require($actor, $hash, true);
      if ($action === 'save')
      {
        return $this->recipes->save($actor, $body, $audit);
      }
      if ($action === 'delete')
      {
        return $this->recipes->delete($actor, $body, $audit);
      }
      TaxonomyInput::fields($body, ['id', 'action', 'reason', 'quantities', 'idempotencyKey']);
      $id = TaxonomyInput::id($body['id'] ?? null);
      $operation = $body['action'] ?? '';
      $reason = TaxonomyInput::text($body, 'reason', 5, 380);
      $key = TaxonomyInput::text($body, 'idempotencyKey', 36, 36);
      if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $key))
      {
        TaxonomyInput::fail('Identitas tindakan tidak valid.');
      }
      $fingerprint = hash('sha256', json_encode([$actor['id'], $body], JSON_THROW_ON_ERROR));
      $replay = $this->repository->rows('SELECT sidik FROM tindakan_produksi_buket WHERE kunci = ?', [$key])[0] ?? null;
      if ($replay)
      {
        if (!hash_equals($replay['sidik'], $fingerprint))
        {
          throw new HttpException(409, 'BOUQUET_CONFLICT', 'Identitas tindakan sudah dipakai.');
        }
        return ['id' => (string) $id];
      }
      $job = $this->repository->rows('SELECT j.*, o.status_pesanan, o.status_pembayaran, o.status_adalah_cod FROM produksi_buket_pesanan j
        JOIN pesanan o ON o.id = j.pesanan_id WHERE j.id = ? FOR UPDATE', [$id])[0] ?? null;
      $needs = $job ? $this->needs($job) : [];
      if (!$job || !$needs || ($job['status_pembayaran'] !== 'BERHASIL' && !(bool) $job['status_adalah_cod']) || !in_array($job['status_pesanan'], ['SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'PERLU_PENANGANAN'], true))
      {
        throw new HttpException(409, 'PRODUCTION_JOB_UNAVAILABLE', 'Pekerjaan atau kebutuhan bahan belum tersedia untuk produksi.');
      }
      if ($this->repository->rows("SELECT id FROM permintaan_pembatalan WHERE pesanan_id = ? AND status_permintaan = 'DIAJUKAN' LIMIT 1", [$job['pesanan_id']]))
      {
        throw new HttpException(409, 'BOUQUET_CONFLICT', 'Pesanan sedang menunggu keputusan pembatalan.');
      }
      $before = $job['status_produksi_buket'];
      $target = $before;
      if (in_array($before, ['SELESAI_DIRANGKAI', 'DIBATALKAN'], true))
      {
        throw new HttpException(409, 'BOUQUET_CONFLICT', 'Produksi sudah selesai atau dibatalkan.');
      }
      if ($operation === 'start' && in_array($before, ['MENUNGGU_JADWAL', 'BAHAN_DISIAPKAN'], true))
      {
        $this->allocate($actor, $job, $needs, $reason, $key, $audit);
        (new OrderFulfillment($connection))->prepareForProduction((int) $job['pesanan_id'], $actor, $audit);
        $target = 'SEDANG_DIRANGKAI';
      }
      elseif ($operation === 'consume' && $before === 'SEDANG_DIRANGKAI')
      {
        $this->consume($actor, $job, $body['quantities'] ?? [], $reason, $key, $audit);
      }
      elseif ($operation === 'finish' && $before === 'SEDANG_DIRANGKAI')
      {
        // Completing production confirms actual use of all remaining reserved requirements.
        $this->allocate($actor, $job, $needs, $reason, $key, $audit);
        $quantities = [];
        foreach ($this->allocations($id) as $allocation)
        {
          $remaining = $this->remaining($allocation);
          if ($remaining > 0)
          {
            $quantities[(string) $allocation['id']] = $remaining;
          }
        }
        if ($quantities)
        {
          $this->consume($actor, $job, $quantities, $reason, $key, $audit);
        }
        foreach ($this->needs($job) as $need)
        {
          if (Materials::minor($need['total_kuantitas_bahan_terpakai_aktual']) !== Materials::minor($need['total_kuantitas_bahan_dibutuhkan']))
          {
            throw new HttpException(409, 'BOUQUET_REQUIREMENTS', 'Pemakaian bahan belum sesuai kebutuhan pesanan.');
          }
        }
        $target = 'SELESAI_DIRANGKAI';
      }
      elseif ($operation === 'issue' && $before !== 'TERKENDALA_BAHAN')
      {
        $target = 'TERKENDALA_BAHAN';
      }
      elseif ($operation === 'resume' && $before === 'TERKENDALA_BAHAN')
      {
        $target = $job['waktu_mulai_rangkai'] ? 'SEDANG_DIRANGKAI' : 'MENUNGGU_JADWAL';
      }
      elseif ($operation === 'release' && $before === 'SEDANG_DIRANGKAI')
      {
        foreach ($this->allocations($id) as $allocation)
        {
          if (Materials::minor($allocation['terpakai']) > 0)
          {
            throw new HttpException(409, 'BOUQUET_CONFLICT', 'Bahan sudah dipakai. Catat kendala untuk penanganan.');
          }
          if ($this->remaining($allocation) > 0)
          {
            $this->stock->release($actor, ['allocationId' => (string) $allocation['id'], 'reason' => $reason,
              'idempotencyKey' => self::uuid($key . ':release:' . $allocation['id'])], $audit);
          }
        }
        $target = 'MENUNGGU_JADWAL';
      }
      else
      {
        throw new HttpException(409, 'BOUQUET_CONFLICT', 'Tindakan tidak sesuai tahap produksi saat ini.');
      }
      $connection->prepare('UPDATE produksi_buket_pesanan SET status_produksi_buket = ?, perangkai_akun_id = ?,
        catatan_produksi = ?, waktu_mulai_rangkai = CASE WHEN ? = "MENUNGGU_JADWAL" THEN NULL WHEN ? = "SEDANG_DIRANGKAI"
          THEN COALESCE(waktu_mulai_rangkai, UTC_TIMESTAMP()) ELSE waktu_mulai_rangkai END,
        waktu_selesai_rangkai = IF(? = "SELESAI_DIRANGKAI", UTC_TIMESTAMP(), waktu_selesai_rangkai) WHERE id = ?')
        ->execute([$target, $actor['id'], $reason, $target, $target, $target, $id]);
      $connection->prepare('INSERT INTO riwayat_status_produksi_buket (produksi_buket_pesanan_id, status_sebelumnya, status_baru, pelaku_akun_id, catatan_perubahan)
        VALUES (?, ?, ?, ?, ?)')->execute([$id, $before, $target, $actor['id'], $reason]);
      $connection->prepare('INSERT INTO tindakan_produksi_buket VALUES (?, ?, ?)')->execute([$key, $id, $fingerprint]);
      $audit(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'objectType' => 'produksi_buket_pesanan',
        'objectId' => (string) $id, 'action' => 'BOUQUET_PRODUCTION_' . strtoupper($operation), 'reason' => $reason,
        'before' => ['status' => $before], 'after' => ['status' => $target]]);
      return ['id' => (string) $id];
    });
  }

  public function cancelOrder(int $orderId, array $actor, string $reason, callable $audit): void
  {
    $jobs = $this->repository->rows("SELECT * FROM produksi_buket_pesanan WHERE pesanan_id = ?
      AND status_produksi_buket NOT IN ('DIBATALKAN', 'SELESAI_DIRANGKAI') FOR UPDATE", [$orderId]);
    foreach ($jobs as $job)
    {
      foreach ($this->allocations((int) $job['id']) as $allocation)
      {
        if ($this->remaining($allocation) > 0)
        {
          $this->stock->release($actor, ['allocationId' => (string) $allocation['id'],
            'reason' => mb_substr($reason, 0, 380), 'idempotencyKey' => self::uuid('cancel:' . $orderId . ':' . $allocation['id'])], $audit);
        }
      }
      $this->connection->prepare("UPDATE kebutuhan_bahan_buket_pesanan SET status_alokasi_bahan = 'DIBATALKAN'
        WHERE konfigurasi_buket_pesanan_id = ? AND status_alokasi_bahan <> 'TERPAKAI_PRODUKSI'")->execute([$job['konfigurasi_buket_pesanan_id']]);
      $this->connection->prepare("UPDATE produksi_buket_pesanan SET status_produksi_buket = 'DIBATALKAN' WHERE id = ?")->execute([$job['id']]);
      $this->connection->prepare("INSERT INTO riwayat_status_produksi_buket (produksi_buket_pesanan_id, status_sebelumnya, status_baru, pelaku_akun_id, catatan_perubahan)
        VALUES (?, ?, 'DIBATALKAN', ?, ?)")->execute([$job['id'], $job['status_produksi_buket'], $actor['id'], $reason]);
    }
  }

  private function needs(array $job): array
  {
    return $this->repository->rows('SELECT * FROM kebutuhan_bahan_buket_pesanan WHERE konfigurasi_buket_pesanan_id = ? ORDER BY bahan_produksi_id',
      [$job['konfigurasi_buket_pesanan_id']]);
  }

  private function allocations(int $id): array
  {
    return $this->repository->rows('SELECT a.*, b.nomor_batch AS batch FROM alokasi_bahan_produksi a
      LEFT JOIN batch_bahan_produksi b ON b.id = a.batch_bahan_id WHERE a.produksi_buket_pesanan_id = ? ORDER BY a.id FOR UPDATE', [$id]);
  }

  private function remaining(array $allocation): int
  {
    return Materials::minor($allocation['jumlah']) - Materials::minor($allocation['terpakai']) - Materials::minor($allocation['dilepas']);
  }

  private function allocate(array $actor, array $job, array $needs, string $reason, string $key, callable $audit): void
  {
    $allocations = $this->allocations((int) $job['id']);
    foreach ($needs as $need)
    {
      $materialId = (int) $need['bahan_produksi_id'];
      $material = $this->repository->material($materialId, true);
      $definition = $this->repository->project($material);
      $remaining = Materials::minor($need['total_kuantitas_bahan_dibutuhkan']) - Materials::minor($need['total_kuantitas_bahan_terpakai_aktual']);
      foreach ($allocations as $allocation)
      {
        if ((int) $allocation['kebutuhan_bahan_id'] === (int) $need['id'])
        {
          $remaining -= $this->remaining($allocation);
        }
      }
      if ($remaining <= 0)
      {
        continue;
      }
      $location = (int) $job['lokasi_stok_id'];
      $batches = $definition['batchTracked']
        ? $this->repository->rows('SELECT nomor_batch AS batch, saldo - dialokasikan AS available FROM batch_bahan_produksi
            WHERE bahan_produksi_id = ? AND lokasi_stok_id = ? AND tanggal_kedaluwarsa >= ? ORDER BY tanggal_kedaluwarsa, id FOR UPDATE',
            [$materialId, $location, Materials::today()])
        : $this->repository->rows("SELECT '' AS batch, jumlah_stok_saldo - jumlah_stok_dialokasikan AS available
            FROM stok_bahan_produksi WHERE bahan_produksi_id = ? AND lokasi_stok_id = ? FOR UPDATE", [$materialId, $location]);
      foreach ($batches as $batch)
      {
        $quantity = min($remaining, Materials::minor($batch['available']));
        if ($quantity <= 0)
        {
          continue;
        }
        $this->stock->record($actor, ['materialId' => $materialId, 'locationId' => $location, 'type' => 'allocate',
          'quantity' => Materials::decimal($quantity), 'unit' => $definition['unit'], 'batchId' => $batch['batch'],
          'jobId' => (string) $job['id'], 'reference' => $job['nomor_instruksi_kerja'], 'reason' => $reason,
          'idempotencyKey' => self::uuid($key . ':allocate:' . $materialId . ':' . $batch['batch'])], $audit);
        $remaining -= $quantity;
      }
      if ($remaining > 0)
      {
        throw new HttpException(409, 'BOUQUET_STOCK_SHORTAGE', 'Stok bahan ' . $definition['name'] . ' belum mencukupi di lokasi produksi.');
      }
    }
  }

  private function consume(array $actor, array $job, mixed $quantities, string $reason, string $key, callable $audit): void
  {
    if (!is_array($quantities) || !$quantities)
    {
      TaxonomyInput::fail('Tentukan jumlah pemakaian bahan.');
    }
    $allocations = array_column($this->allocations((int) $job['id']), null, 'id');
    foreach ($quantities as $allocationId => $quantity)
    {
      $allocation = $allocations[$allocationId] ?? null;
      if (!$allocation || !is_int($quantity) || $quantity <= 0 || $quantity > $this->remaining($allocation))
      {
        TaxonomyInput::fail('Pemakaian harus sesuai sisa alokasi pekerjaan.');
      }
      $material = $this->repository->project($this->repository->material((int) $allocation['bahan_produksi_id']));
      $this->stock->record($actor, ['materialId' => $material['id'], 'locationId' => (string) $job['lokasi_stok_id'],
        'type' => 'consume', 'quantity' => Materials::decimal($quantity), 'unit' => $material['unit'], 'batchId' => $allocation['batch'] ?? '',
        'allocationId' => (string) $allocationId, 'reference' => $job['nomor_instruksi_kerja'], 'reason' => $reason,
        'idempotencyKey' => self::uuid($key . ':consume:' . $allocationId)], $audit);
    }
  }

  private static function uuid(string $value): string
  {
    $raw = substr(hash('sha256', $value), 0, 32);
    return implode('-', [substr($raw, 0, 8), substr($raw, 8, 4), substr($raw, 12, 4), substr($raw, 16, 4), substr($raw, 20)]);
  }

  private static function iso(string $value): string
  {
    return str_replace(' ', 'T', $value) . 'Z';
  }

  private static function label(string $status): string
  {
    return match ($status)
    {
      'MENUNGGU_JADWAL' => 'Menunggu produksi',
      'BAHAN_DISIAPKAN' => 'Bahan disiapkan',
      'SEDANG_DIRANGKAI' => 'Sedang dirangkai',
      'PEMERIKSAAN_KUALITAS' => 'Pemeriksaan kualitas',
      'SELESAI_DIRANGKAI' => 'Selesai dirangkai',
      'TERKENDALA_BAHAN' => 'Kendala bahan',
      default => 'Dibatalkan'
    };
  }
}
