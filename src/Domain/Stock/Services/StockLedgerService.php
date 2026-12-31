<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Stock\Services;

use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;

/**
 * Satu-satunya jalur perubahan stok barang dagangan (BR-05, Bagian 11).
 *
 * Satu mutasi menulis, dalam satu transaksi: saldo lokasi (stok_varian_produk), counter ringkasan
 * (varian_produk.jumlah_stok_varian dan produk.jumlah_stok_jual) dan satu baris buku besar
 * append-only (riwayat_perubahan_stok_produk), serta sisa batch bila batch dicatat.
 *
 * Baris produk dikunci lebih dulu (SELECT ... FOR UPDATE) sehingga seluruh mutasi satu produk
 * berurutan. Migrasi 0004 menambah penguat saldo dan varian NULL pada skema dasar.
 * Kode lain yang membuat reservasi atau mengubah stok produk wajib mengunci baris produk yang sama.
 *
 * Reservasi ACTIVE tidak mengubah buku besar. Stok tersedia = saldo - reservasi ACTIVE yang belum
 * kedaluwarsa, sama dengan vw_stok_tersedia_checkout. Komit reservasi (PENJUALAN, KOMIT_COD)
 * mengonsumsi reservasi yang sesuai secara atomik; reservasi pesanan lain tetap dilindungi.
 */
final class StockLedgerService
{
  private const INCREASING = ['BARANG_MASUK', 'PEMBATALAN_RESTOK', 'RETUR_LAYAK', 'TRANSFER_MASUK'];
  private const DECREASING = ['PENJUALAN', 'KOMIT_COD', 'BARANG_RUSAK_BUANG', 'TRANSFER_KELUAR', 'KONVERSI_KE_BAHAN_PRODUKSI'];
  private const SIGNED = ['PENYESUAIAN'];
  private const COMMITS = ['PENJUALAN', 'KOMIT_COD'];
  private const MOVEMENT_KEYS = ['productId', 'variantId', 'locationId', 'type', 'delta', 'referenceType',
    'referenceId', 'idempotencyKey', 'actorId', 'approverId', 'reason', 'batchId', 'reservationId'];
  private const DEADLOCK_ATTEMPTS = 3;

  public function __construct(private readonly PDO $connection)
  {
  }

  /**
   * Mencatat satu mutasi. Jika pemanggil sudah membuka transaksi, mutasi ikut transaksi itu dan
   * pemanggil yang melakukan commit; jika tidak, layanan membuka transaksinya sendiri.
   *
   * @param array{productId:int, variantId?:?int, locationId:int, type:string, delta:int, referenceType:string,
   *   referenceId?:?int, idempotencyKey:string, actorId?:?int, approverId?:?int, reason:string,
   *   batchId?:?int, reservationId?:?int} $movement
   * @return array{ledgerId:int, balanceAfter:int, replayed:bool}
   */
  public function record(array $movement): array
  {
    $movement = self::normalize($movement);
    if ($this->connection->inTransaction())
    {
      $savepoint = 'stock_' . bin2hex(random_bytes(8));
      $this->connection->exec('SAVEPOINT ' . $savepoint);
      try
      {
        $result = $this->apply($movement);
        $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
        return $result;
      }
      catch (Throwable $error)
      {
        if ($this->connection->inTransaction())
        {
          try
          {
            $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
            $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
          }
          catch (PDOException)
          {
            // InnoDB may have rolled back the whole transaction after a deadlock,
            // while MariaDB's PDO transaction flag still reports it as active.
            if ($this->connection->inTransaction())
            {
              $this->connection->rollBack();
            }
          }
        }
        if ($error instanceof PDOException && (int) ($error->errorInfo[1] ?? 0) === 1020)
        {
          throw new HttpException(409, 'STOCK_SNAPSHOT_STALE', 'Data stok berubah sejak transaksi dimulai. Batalkan dan ulangi seluruh transaksi dengan data terbaru.');
        }
        throw $error;
      }
    }
    for ($attempt = 1;; $attempt++)
    {
      try
      {
        return (new TransactionManager($this->connection))->run(fn (): array => $this->apply($movement));
      }
      catch (PDOException $error)
      {
        // Retry only this service's own transaction after deadlock or a stale MariaDB read.
        // Lock timeouts are reported without an automatic replay.
        if ($attempt >= self::DEADLOCK_ATTEMPTS
          || (($error->errorInfo[0] ?? '') !== '40001' && (int) ($error->errorInfo[1] ?? 0) !== 1020))
        {
          throw $error;
        }
        usleep(random_int(10000, 60000) * $attempt);
      }
    }
  }

  /**
   * Mengomit satu baris reservasi pesanan ke buku besar stok.
   * Mendukung produk reguler maupun produk wajib batch dengan alokasi FEFO
   * (termasuk pemecahan otomatis lintas beberapa batch dalam satu SAVEPOINT atomik).
   *
   * @return list<array{ledgerId:int, balanceAfter:int, replayed:bool}>
   */
  public function commitOrderReservation(
    array $reservationRow,
    int $orderId,
    string $idempotencyKey,
    string $reason,
    ?int $actorId = null
  ): array
  {
    $productId = (int) $reservationRow['produk_id'];
    $variantId = $reservationRow['varian_produk_id'] === null ? null : (int) $reservationRow['varian_produk_id'];
    $locationId = (int) $reservationRow['lokasi_stok_id'];
    $quantity = (int) $reservationRow['kuantitas_direservasi'];
    $reservationId = (int) $reservationRow['id'];
    $type = ($reservationRow['metode_pembayaran'] ?? '') === 'COD' ? 'KOMIT_COD' : 'PENJUALAN';

    $run = function () use ($productId, $variantId, $locationId, $quantity, $reservationId, $orderId, $type, $idempotencyKey, $reason, $actorId): array
    {
      $product = $this->lockProduct($productId);
      if ((int) $product['wajib_pencatatan_batch'] !== 1)
      {
        return [$this->record([
          'productId' => $productId,
          'variantId' => $variantId,
          'locationId' => $locationId,
          'type' => $type,
          'delta' => -$quantity,
          'reservationId' => $reservationId,
          'referenceType' => 'PESANAN',
          'referenceId' => $orderId,
          'idempotencyKey' => $idempotencyKey,
          'actorId' => $actorId,
          'reason' => $reason,
        ])];
      }

      $allocations = (new FefoBatchAllocatorService($this->connection))
        ->allocate($productId, $variantId, $locationId, $quantity);
      if (count($allocations) === 1)
      {
        return [$this->record([
          'productId' => $productId,
          'variantId' => $variantId,
          'locationId' => $locationId,
          'batchId' => $allocations[0]['batchId'],
          'type' => $type,
          'delta' => -$quantity,
          'reservationId' => $reservationId,
          'referenceType' => 'PESANAN',
          'referenceId' => $orderId,
          'idempotencyKey' => $idempotencyKey,
          'actorId' => $actorId,
          'reason' => $reason,
        ])];
      }

      // Pemecahan multi-batch atomik: kunci & validasi reservasi, tandai COMMITTED dalam SAVEPOINT aktif
      // sementara baris produk sudah dikunci FOR UPDATE, lalu catat setiap potongan batch via record().
      $this->lockReservation([
        'reservationId' => $reservationId,
        'productId' => $productId,
        'variantId' => $variantId,
        'locationId' => $locationId,
        'delta' => -$quantity,
        'type' => $type,
        'referenceType' => 'PESANAN',
        'referenceId' => $orderId,
      ]);
      $commit = $this->connection->prepare("UPDATE reservasi_stok_pesanan SET status_reservasi = 'COMMITTED',
        waktu_dikomit = UTC_TIMESTAMP() WHERE id = ?");
      $commit->execute([$reservationId]);

      $results = [];
      foreach ($allocations as $slice)
      {
        $results[] = $this->record([
          'productId' => $productId,
          'variantId' => $variantId,
          'locationId' => $locationId,
          'batchId' => $slice['batchId'],
          'type' => $type,
          'delta' => -$slice['quantity'],
          'referenceType' => 'PESANAN',
          'referenceId' => $orderId,
          'idempotencyKey' => $idempotencyKey . ':b' . $slice['batchId'],
          'actorId' => $actorId,
          'reason' => $reason,
        ]);
      }
      return $results;
    };

    if ($this->connection->inTransaction())
    {
      $savepoint = 'commit_res_' . bin2hex(random_bytes(8));
      $this->connection->exec('SAVEPOINT ' . $savepoint);
      try
      {
        $results = $run();
        $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
        return $results;
      }
      catch (Throwable $error)
      {
        if ($this->connection->inTransaction())
        {
          $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
          $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
        }
        throw $error;
      }
    }

    return (new TransactionManager($this->connection))->run($run);
  }

  /**
   * @return array{balance:int, reserved:int, available:int}
   */
  public function availability(int $productId, ?int $variantId = null): array
  {
    if ($variantId === null)
    {
      $statement = $this->connection->prepare('SELECT jumlah_stok_jual FROM produk WHERE id = ?');
      $statement->execute([$productId]);
    }
    else
    {
      $statement = $this->connection->prepare('SELECT jumlah_stok_varian FROM varian_produk WHERE id = ? AND produk_id = ?');
      $statement->execute([$variantId, $productId]);
    }
    $balance = $statement->fetchColumn();
    if ($balance === false)
    {
      throw new HttpException(404, 'STOCK_ITEM_NOT_FOUND', 'Produk atau varian tidak ditemukan.');
    }
    $reserved = $this->activeReservations($productId, $variantId, aggregateVariants: $variantId === null);
    return ['balance' => (int) $balance, 'reserved' => $reserved, 'available' => max(0, (int) $balance - $reserved)];
  }

  /**
   * Membandingkan counter ringkasan, saldo lokasi, dan buku besar. Hanya membaca.
   *
   * @return list<array{code:string, productId:int, variantId:?int, locationId:?int, expected:int, actual:int}>
   */
  public function verifyIntegrity(?int $productId = null): array
  {
    $problems = [];
    $filter = $productId === null ? '' : ' AND s.produk_id = ' . $productId;
    $rows = $this->connection->query('SELECT s.produk_id, s.varian_produk_id, s.lokasi_stok_id, s.jumlah_stok_saldo,
        COALESCE((SELECT SUM(r.perubahan_kuantitas) FROM riwayat_perubahan_stok_produk r WHERE r.produk_id = s.produk_id
          AND r.varian_produk_id <=> s.varian_produk_id AND r.lokasi_stok_id = s.lokasi_stok_id), 0) AS ledger
      FROM stok_varian_produk s WHERE 1 = 1' . $filter)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row)
    {
      $variantId = $row['varian_produk_id'] === null ? null : (int) $row['varian_produk_id'];
      if ((int) $row['jumlah_stok_saldo'] < 0)
      {
        $problems[] = self::problem('LOCATION_NEGATIVE', (int) $row['produk_id'], $variantId, (int) $row['lokasi_stok_id'], 0, (int) $row['jumlah_stok_saldo']);
      }
      if ((int) $row['jumlah_stok_saldo'] !== (int) $row['ledger'])
      {
        $problems[] = self::problem('LOCATION_LEDGER_MISMATCH', (int) $row['produk_id'], $variantId, (int) $row['lokasi_stok_id'],
          (int) $row['ledger'], (int) $row['jumlah_stok_saldo']);
      }
    }
    $where = $productId === null ? '' : ' WHERE v.produk_id = ' . $productId;
    foreach ($this->connection->query('SELECT v.id, v.produk_id, v.jumlah_stok_varian AS counter,
        COALESCE((SELECT SUM(s.jumlah_stok_saldo) FROM stok_varian_produk s WHERE s.varian_produk_id = v.id), 0) AS total
      FROM varian_produk v' . $where)->fetchAll(PDO::FETCH_ASSOC) as $row)
    {
      if ((int) $row['counter'] !== (int) $row['total'])
      {
        $problems[] = self::problem('VARIANT_COUNTER_MISMATCH', (int) $row['produk_id'], (int) $row['id'], null, (int) $row['total'], (int) $row['counter']);
      }
    }
    $where = $productId === null ? '' : ' WHERE p.id = ' . $productId;
    foreach ($this->connection->query('SELECT p.id, p.memiliki_varian, p.jumlah_stok_jual AS counter,
        COALESCE((SELECT SUM(s.jumlah_stok_saldo) FROM stok_varian_produk s WHERE s.produk_id = p.id), 0) AS total
      FROM produk p' . $where)->fetchAll(PDO::FETCH_ASSOC) as $row)
    {
      if ((int) $row['counter'] !== (int) $row['total'])
      {
        $problems[] = self::problem('PRODUCT_COUNTER_MISMATCH', (int) $row['id'], null, null, (int) $row['total'], (int) $row['counter']);
      }
    }
    return $problems;
  }

  private function apply(array $m): array
  {
    $product = $this->lockProduct($m['productId']);
    $legacyReturn = $m['variantId'] === null && (bool) $product['memiliki_varian'] && $m['referenceType'] === 'PESANAN'
      && in_array($m['type'], ['PEMBATALAN_RESTOK', 'RETUR_LAYAK'], true);
    if ($legacyReturn)
    {
      // Pesanan lama tetap menunjuk produk tanpa varian. SKU yang sama menandai varian penerima stok lama.
      $statement = $this->connection->prepare('SELECT id FROM varian_produk WHERE produk_id = ? AND sku_varian = ? FOR UPDATE');
      $statement->execute([$m['productId'], $product['sku']]);
      $variantId = $statement->fetchColumn();
      $m['variantId'] = $variantId === false ? null : (int) $variantId;
    }
    $variant = $this->lockVariant($product, $m['variantId']);
    $replay = $this->findReplay($m, $legacyReturn);
    if ($replay !== null)
    {
      return $replay;
    }
    $this->requireLocation($m['locationId'], $m['delta'] > 0);
    $balance = $this->lockBalance($m['productId'], $m['variantId'], $m['locationId'], $m['delta']);
    $newBalance = $balance['saldo'] + $m['delta'];
    if ($newBalance < 0)
    {
      throw new HttpException(409, 'INSUFFICIENT_STOCK', 'Stok di lokasi ini tidak mencukupi.', ['available' => $balance['saldo']]);
    }
    if ($m['type'] === 'PENYESUAIAN')
    {
      $adjustmentLimit = (new \RylvaGreen\Domain\Settings\SystemParameterStore($this->connection))->value('P-23')['units'];
      if (abs($m['delta']) > $adjustmentLimit && !$this->approvedAdjustment($m))
      {
        throw new HttpException(409, 'STOCK_APPROVAL_REQUIRED', 'Penyesuaian di atas ' . $adjustmentLimit . ' unit memerlukan persetujuan SuperAdmin yang tercatat.');
      }
    }
    $reservation = $this->lockReservation($m);
    if ($m['delta'] < 0)
    {
      $summary = $m['variantId'] === null ? (int) $product['jumlah_stok_jual'] : (int) $variant['jumlah_stok_varian'];
      $reserved = $this->activeReservations($m['productId'], $m['variantId']);
      $localReserved = $this->activeReservations($m['productId'], $m['variantId'], $m['locationId']);
      $ownReservation = $reservation === null ? 0 : (int) $reservation['kuantitas_direservasi'];
      if ($summary + $m['delta'] < $reserved - $ownReservation || $newBalance < $localReserved - $ownReservation)
      {
        throw new HttpException(409, 'STOCK_RESERVED', 'Stok tersisa sedang dicadangkan untuk checkout.',
          ['available' => max(0, $summary - $reserved)]);
      }
    }
    $this->applyBatch($product, $m);
    if ($balance['id'] === null)
    {
      $insert = $this->connection->prepare('INSERT INTO stok_varian_produk (produk_id, varian_produk_id, lokasi_stok_id,
        jumlah_stok_saldo) VALUES (?, ?, ?, ?)');
      $insert->execute([$m['productId'], $m['variantId'], $m['locationId'], $newBalance]);
    }
    else
    {
      $update = $this->connection->prepare('UPDATE stok_varian_produk SET jumlah_stok_saldo = ? WHERE id = ?');
      $update->execute([$newBalance, $balance['id']]);
    }
    if ($m['variantId'] !== null)
    {
      $counter = $this->connection->prepare('UPDATE varian_produk SET jumlah_stok_varian = jumlah_stok_varian + ? WHERE id = ?');
      $counter->execute([$m['delta'], $m['variantId']]);
    }
    $counter = $this->connection->prepare('UPDATE produk SET jumlah_stok_jual = jumlah_stok_jual + ? WHERE id = ?');
    $counter->execute([$m['delta'], $m['productId']]);
    $ledger = $this->connection->prepare('INSERT INTO riwayat_perubahan_stok_produk (produk_id, varian_produk_id, lokasi_stok_id,
        batch_persediaan_id, jenis_mutasi_stok, perubahan_kuantitas, saldo_setelah_mutasi, jenis_referensi, referensi_id,
        kunci_idempotensi, pelaku_akun_id, disetujui_oleh_akun_id, alasan_mutasi, dibuat_pada)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())');
    try
    {
      $ledger->execute([$m['productId'], $m['variantId'], $m['locationId'], $m['batchId'], $m['type'], $m['delta'], $newBalance,
        $m['referenceType'], $m['referenceId'], $m['idempotencyKey'], $m['actorId'], $m['approverId'], $m['reason']]);
    }
    catch (PDOException $error)
    {
      // Pembacaan replay memakai snapshot; transaksi pemanggil yang lebih tua dapat melewatkan baris yang baru di-commit.
      if (($error->errorInfo[1] ?? 0) === 1062 && str_contains($error->getMessage(), 'uk_riwayat_stok_produk_idempotensi'))
      {
        throw new HttpException(409, 'STOCK_DUPLICATE_REQUEST', 'Mutasi stok dengan kunci ini sudah diproses.');
      }
      throw $error;
    }
    $ledgerId = (int) $this->connection->lastInsertId();
    if ($reservation !== null)
    {
      $commit = $this->connection->prepare("UPDATE reservasi_stok_pesanan SET status_reservasi = 'COMMITTED',
        waktu_dikomit = UTC_TIMESTAMP() WHERE id = ?");
      $commit->execute([$reservation['id']]);
    }
    return ['ledgerId' => $ledgerId, 'balanceAfter' => $newBalance, 'replayed' => false];
  }

  private function approvedAdjustment(array $movement): bool
  {
    if ($movement['referenceType'] !== 'PERSETUJUAN_STOK' || $movement['referenceId'] === null
      || $movement['actorId'] === null || $movement['approverId'] === null || $movement['actorId'] === $movement['approverId'])
    {
      return false;
    }
    $read = $this->connection->prepare("SELECT s.usulan_perubahan_json FROM persetujuan_operasi_sensitif s
      JOIN akun_pengguna a ON a.id = s.penyetuju_kedua_akun_id
      WHERE s.id = ? AND s.jenis_operasi = 'PENYESUAIAN_STOK_DI_ATAS_P23' AND s.jenis_objek_target = 'produk'
        AND s.id_objek_target = ? AND s.pengaju_akun_id = ? AND s.penyetuju_kedua_akun_id = ?
        AND s.status_persetujuan = 'DISETUJUI_DAN_DIEKSEKUSI' AND a.peran = 'SUPERADMIN' AND a.status_akun = 'AKTIF' FOR UPDATE");
    $read->execute([$movement['referenceId'], $movement['productId'], $movement['actorId'], $movement['approverId']]);
    $row = $read->fetchColumn();
    if ($row === false)
    {
      return false;
    }
    $approved = json_decode($row, true, 32, JSON_THROW_ON_ERROR)['approvedMovement'] ?? null;
    return is_array($approved) && count($approved) === count($movement)
      && array_diff_key($movement, $approved) === [] && $approved == $movement;
  }

  private function lockProduct(int $productId): array
  {
    $statement = $this->connection->prepare('SELECT id, sku, memiliki_varian, wajib_pencatatan_batch, jumlah_stok_jual
      FROM produk WHERE id = ? FOR UPDATE');
    $statement->execute([$productId]);
    $product = $statement->fetch(PDO::FETCH_ASSOC);
    if ($product === false)
    {
      throw new HttpException(404, 'STOCK_ITEM_NOT_FOUND', 'Produk tidak ditemukan.');
    }
    return $product;
  }

  private function lockVariant(array $product, ?int $variantId): ?array
  {
    if ((int) $product['memiliki_varian'] === 1 && $variantId === null)
    {
      throw new HttpException(422, 'VARIANT_REQUIRED', 'Produk ini memiliki varian; pilih varian untuk mutasi stok.');
    }
    if ((int) $product['memiliki_varian'] === 0 && $variantId !== null)
    {
      throw new HttpException(422, 'VARIANT_NOT_ALLOWED', 'Produk ini tidak memiliki varian.');
    }
    if ($variantId === null)
    {
      return null;
    }
    $statement = $this->connection->prepare('SELECT id, jumlah_stok_varian FROM varian_produk WHERE id = ? AND produk_id = ? FOR UPDATE');
    $statement->execute([$variantId, $product['id']]);
    $variant = $statement->fetch(PDO::FETCH_ASSOC);
    if ($variant === false)
    {
      throw new HttpException(422, 'VARIANT_MISMATCH', 'Varian tidak termasuk produk ini.');
    }
    return $variant;
  }

  private function findReplay(array $m, bool $legacyReturn): ?array
  {
    $statement = $this->connection->prepare('SELECT id, produk_id, varian_produk_id, lokasi_stok_id, jenis_mutasi_stok,
        perubahan_kuantitas, saldo_setelah_mutasi, batch_persediaan_id, jenis_referensi, referensi_id,
        pelaku_akun_id, disetujui_oleh_akun_id, alasan_mutasi
      FROM riwayat_perubahan_stok_produk WHERE kunci_idempotensi = ? FOR UPDATE');
    $statement->execute([$m['idempotencyKey']]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    if ($row === false)
    {
      return null;
    }
    $sameVariant = $row['varian_produk_id'] === null ? $m['variantId'] === null || $legacyReturn
      : (int) $row['varian_produk_id'] === $m['variantId'];
    if ((int) $row['produk_id'] !== $m['productId'] || !$sameVariant || (int) $row['lokasi_stok_id'] !== $m['locationId']
      || $row['jenis_mutasi_stok'] !== $m['type'] || (int) $row['perubahan_kuantitas'] !== $m['delta']
      || $row['jenis_referensi'] !== $m['referenceType'] || $row['alasan_mutasi'] !== $m['reason']
      || ($row['batch_persediaan_id'] === null ? null : (int) $row['batch_persediaan_id']) !== $m['batchId']
      || ($row['referensi_id'] === null ? null : (int) $row['referensi_id']) !== $m['referenceId']
      || ($row['pelaku_akun_id'] === null ? null : (int) $row['pelaku_akun_id']) !== $m['actorId']
      || ($row['disetujui_oleh_akun_id'] === null ? null : (int) $row['disetujui_oleh_akun_id']) !== $m['approverId'])
    {
      throw new HttpException(409, 'STOCK_IDEMPOTENCY_CONFLICT', 'Kunci idempotensi ini sudah dipakai untuk mutasi yang berbeda.');
    }
    return ['ledgerId' => (int) $row['id'], 'balanceAfter' => (int) $row['saldo_setelah_mutasi'], 'replayed' => true];
  }

  private function requireLocation(int $locationId, bool $inbound): void
  {
    $statement = $this->connection->prepare('SELECT status_aktif FROM lokasi_stok WHERE id = ?');
    $statement->execute([$locationId]);
    $status = $statement->fetchColumn();
    if ($status === false)
    {
      throw new HttpException(404, 'LOCATION_NOT_FOUND', 'Lokasi stok tidak ditemukan.');
    }
    if ($inbound && $status !== 'AKTIF')
    {
      throw new HttpException(409, 'LOCATION_INACTIVE', 'Lokasi stok nonaktif tidak dapat menerima stok.');
    }
  }

  /**
   * @return array{id:?int, saldo:int}
   */
  private function lockBalance(int $productId, ?int $variantId, int $locationId, int $delta): array
  {
    $statement = $this->connection->prepare('SELECT id, jumlah_stok_saldo FROM stok_varian_produk
      WHERE produk_id = ? AND varian_produk_id <=> ? AND lokasi_stok_id = ? FOR UPDATE');
    $statement->execute([$productId, $variantId, $locationId]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    if ($row !== false && $statement->fetch(PDO::FETCH_ASSOC) !== false)
    {
      throw new HttpException(409, 'STOCK_BALANCE_AMBIGUOUS', 'Saldo lokasi berisi baris ganda. Rekonsiliasi data sebelum mutasi.');
    }
    if ($row === false)
    {
      if ($delta < 0)
      {
        throw new HttpException(409, 'INSUFFICIENT_STOCK', 'Stok di lokasi ini tidak mencukupi.', ['available' => 0]);
      }
      return ['id' => null, 'saldo' => 0];
    }
    return ['id' => (int) $row['id'], 'saldo' => (int) $row['jumlah_stok_saldo']];
  }

  private function applyBatch(array $product, array $m): void
  {
    if ((int) $product['wajib_pencatatan_batch'] === 1 && $m['batchId'] === null)
    {
      throw new HttpException(422, 'BATCH_REQUIRED', 'Produk ini wajib mencatat batch pada setiap mutasi stok.');
    }
    if ($m['batchId'] === null)
    {
      return;
    }
    $statement = $this->connection->prepare('SELECT id, produk_id, varian_produk_id, lokasi_stok_id, jumlah_tersisa_batch, status_batch
        , tanggal_kedaluwarsa
      FROM batch_persediaan WHERE id = ? FOR UPDATE');
    $statement->execute([$m['batchId']]);
    $batch = $statement->fetch(PDO::FETCH_ASSOC);
    $sameVariant = $batch !== false && ($batch['varian_produk_id'] === null ? $m['variantId'] === null
      : (int) $batch['varian_produk_id'] === $m['variantId']);
    if ($batch === false || (int) $batch['produk_id'] !== $m['productId'] || !$sameVariant
      || (int) $batch['lokasi_stok_id'] !== $m['locationId'])
    {
      throw new HttpException(422, 'BATCH_MISMATCH', 'Batch tidak sesuai dengan produk, varian, dan lokasi mutasi.');
    }
    if ($m['delta'] > 0 && $batch['status_batch'] === 'KEDALUWARSA_DITARIK')
    {
      throw new HttpException(409, 'BATCH_WITHDRAWN', 'Batch yang ditarik tidak dapat menerima stok.');
    }
    if (in_array($m['type'], self::COMMITS, true)
      && ($batch['status_batch'] !== 'AKTIF' || ($batch['tanggal_kedaluwarsa'] !== null && $batch['tanggal_kedaluwarsa'] < gmdate('Y-m-d'))))
    {
      throw new HttpException(409, 'BATCH_UNSALEABLE', 'Batch sudah ditarik, habis, atau kedaluwarsa dan tidak dapat dijual.');
    }
    $remaining = (int) $batch['jumlah_tersisa_batch'] + $m['delta'];
    if ($remaining < 0)
    {
      throw new HttpException(409, 'INSUFFICIENT_BATCH_STOCK', 'Sisa batch tidak mencukupi.',
        ['available' => (int) $batch['jumlah_tersisa_batch']]);
    }
    $status = $batch['status_batch'] === 'KEDALUWARSA_DITARIK' ? 'KEDALUWARSA_DITARIK' : ($remaining === 0 ? 'HABIS' : 'AKTIF');
    $update = $this->connection->prepare('UPDATE batch_persediaan SET jumlah_tersisa_batch = ?, status_batch = ? WHERE id = ?');
    $update->execute([$remaining, $status, $m['batchId']]);
  }

  private function lockReservation(array $m): ?array
  {
    if ($m['reservationId'] === null)
    {
      return null;
    }
    $read = $this->connection->prepare("SELECT * FROM reservasi_stok_pesanan WHERE id = ?
      AND status_reservasi = 'ACTIVE' AND waktu_kedaluwarsa > UTC_TIMESTAMP() FOR UPDATE");
    $read->execute([$m['reservationId']]);
    $row = $read->fetch(PDO::FETCH_ASSOC);
    if (!$row || !in_array($m['type'], self::COMMITS, true)
      || (int) $row['produk_id'] !== $m['productId'] || (int) $row['lokasi_stok_id'] !== $m['locationId']
      || ($row['varian_produk_id'] === null ? null : (int) $row['varian_produk_id']) !== $m['variantId']
      || (int) $row['kuantitas_direservasi'] !== -$m['delta']
      || $m['referenceType'] !== 'PESANAN' || $m['referenceId'] !== (int) $row['pesanan_id']
      || ($row['metode_pembayaran'] === 'COD') !== ($m['type'] === 'KOMIT_COD'))
    {
      throw new HttpException(409, 'RESERVATION_MISMATCH', 'Reservasi aktif, pesanan, produk, lokasi, metode, dan kuantitas harus sesuai.');
    }
    return $row;
  }

  private function activeReservations(int $productId, ?int $variantId, ?int $locationId = null, bool $aggregateVariants = false): int
  {
    $statement = $this->connection->prepare("SELECT kuantitas_direservasi FROM reservasi_stok_pesanan
      WHERE produk_id = ?" . ($aggregateVariants ? '' : ' AND varian_produk_id <=> ?')
      . ' AND ' . StockReservationService::heldSql()
      . ($locationId === null ? '' : ' AND lokasi_stok_id = ?')
      . ($this->connection->inTransaction() ? ' FOR UPDATE' : ''));
    $values = $aggregateVariants ? [$productId] : [$productId, $variantId];
    if ($locationId !== null)
    {
      $values[] = $locationId;
    }
    $statement->execute($values);
    return (int) array_sum($statement->fetchAll(PDO::FETCH_COLUMN));
  }

  private static function normalize(array $movement): array
  {
    $unknown = array_diff(array_keys($movement), self::MOVEMENT_KEYS);
    if ($unknown !== [])
    {
      throw new InvalidArgumentException('Bidang mutasi stok tidak dikenal: ' . implode(', ', $unknown));
    }
    $m = [
      'productId' => self::positiveId($movement['productId'] ?? null, 'productId', false),
      'variantId' => self::positiveId($movement['variantId'] ?? null, 'variantId', true),
      'locationId' => self::positiveId($movement['locationId'] ?? null, 'locationId', false),
      'type' => $movement['type'] ?? null,
      'delta' => $movement['delta'] ?? null,
      'referenceType' => $movement['referenceType'] ?? null,
      'referenceId' => self::positiveId($movement['referenceId'] ?? null, 'referenceId', true),
      'idempotencyKey' => $movement['idempotencyKey'] ?? null,
      'actorId' => self::positiveId($movement['actorId'] ?? null, 'actorId', true),
      'approverId' => self::positiveId($movement['approverId'] ?? null, 'approverId', true),
      'reason' => is_string($movement['reason'] ?? null) ? trim($movement['reason']) : null,
      'batchId' => self::positiveId($movement['batchId'] ?? null, 'batchId', true),
      'reservationId' => self::positiveId($movement['reservationId'] ?? null, 'reservationId', true),
    ];
    $allTypes = [...self::INCREASING, ...self::DECREASING, ...self::SIGNED];
    if (!is_string($m['type']) || !in_array($m['type'], $allTypes, true))
    {
      throw new InvalidArgumentException('Jenis mutasi stok tidak dikenal.');
    }
    if (!is_int($m['delta']) || $m['delta'] === 0 || $m['delta'] > 2147483647 || $m['delta'] < -2147483647)
    {
      throw new InvalidArgumentException('Perubahan kuantitas harus bilangan bulat bukan nol.');
    }
    if ((in_array($m['type'], self::INCREASING, true) && $m['delta'] < 0) || (in_array($m['type'], self::DECREASING, true) && $m['delta'] > 0))
    {
      throw new InvalidArgumentException('Tanda perubahan kuantitas tidak sesuai dengan jenis mutasi.');
    }
    if (!is_string($m['referenceType']) || preg_match('/^[A-Z][A-Z0-9_]{1,49}$/D', $m['referenceType']) !== 1)
    {
      throw new InvalidArgumentException('Jenis referensi mutasi harus UPPER_SNAKE_CASE.');
    }
    if (!is_string($m['idempotencyKey']) || preg_match('/^[A-Za-z0-9_.:-]{8,100}$/D', $m['idempotencyKey']) !== 1)
    {
      throw new InvalidArgumentException('Kunci idempotensi wajib 8–100 karakter aman.');
    }
    if ($m['reason'] === null || $m['reason'] === '' || mb_strlen($m['reason']) > 500
      || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $m['reason']) === 1)
    {
      throw new InvalidArgumentException('Alasan mutasi wajib 1–500 karakter tanpa karakter kontrol.');
    }
    return $m;
  }

  private static function positiveId(mixed $value, string $field, bool $nullable): ?int
  {
    if ($value === null && $nullable)
    {
      return null;
    }
    if (!is_int($value) || $value < 1)
    {
      throw new InvalidArgumentException('Bidang ' . $field . ' harus bilangan bulat positif.');
    }
    return $value;
  }

  private static function problem(string $code, int $productId, ?int $variantId, ?int $locationId, int $expected, int $actual): array
  {
    return ['code' => $code, 'productId' => $productId, 'variantId' => $variantId, 'locationId' => $locationId,
      'expected' => $expected, 'actual' => $actual];
  }
}
