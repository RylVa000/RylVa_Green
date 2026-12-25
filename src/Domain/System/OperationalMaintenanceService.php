<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\System;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetProduction;
use RylvaGreen\Domain\Orders\OrderHistory;
use RylvaGreen\Domain\Stock\Services\StockReservationService;
use Throwable;

/**
 * Layanan pemeliharaan operasional terjadwal:
 * - Penutupan pesanan belum dibayar yang kedaluwarsa (tanpa memutus pembayaran Midtrans yang masih menunggu konfirmasi gateway).
 * - Pelepasan reservasi stok kedaluwarsa yang sudah aman dilepas.
 * - Pembersihan penghitung rate limit, sesi kedaluwarsa/dicabut, perangkat diingat, dan keranjang tidak aktif.
 * - Pembersihan kode verifikasi kedaluwarsa serta akun belum terverifikasi tanpa transaksi.
 */
final class OperationalMaintenanceService
{
  public function __construct(private readonly PDO $connection)
  {
  }

  public function expireOrders(int $limit = 50): array
  {
    $limit = max(1, min($limit, 200));
    $rows = $this->rows(
      "SELECT o.id, o.nomor_pesanan
       FROM pesanan o
       WHERE o.status_pesanan = 'MENUNGGU_PEMBAYARAN'
         AND o.status_pembayaran = 'MENUNGGU'
         AND o.waktu_batas_pembayaran IS NOT NULL
         AND o.waktu_batas_pembayaran <= UTC_TIMESTAMP()
         AND NOT EXISTS (
           SELECT 1
           FROM percobaan_pembayaran_pesanan p
           WHERE p.pesanan_id = o.id
             AND p.status_percobaan IN ('MENUNGGU', 'BERHASIL', 'PERLU_DITINJAU')
         )
       ORDER BY o.waktu_batas_pembayaran, o.id
       LIMIT {$limit}"
    );

    $expired = 0;
    $skipped = 0;
    foreach ($rows as $row)
    {
      if ($this->expireSingleOrder((int) $row['id']))
      {
        $expired++;
      }
      else
      {
        $skipped++;
      }
    }

    return [
      'checked' => count($rows),
      'ordersExpired' => $expired,
      'skipped' => $skipped,
    ];
  }

  public function expireStaleReservations(int $limit = 200): array
  {
    $limit = max(1, min($limit, 1000));
    $rows = $this->rows(
      "SELECT r.id
       FROM reservasi_stok_pesanan r
       LEFT JOIN pesanan o ON o.id = r.pesanan_id
       WHERE r.status_reservasi = 'ACTIVE'
         AND r.waktu_kedaluwarsa <= UTC_TIMESTAMP()
         AND (
           r.kunci_idempotensi NOT LIKE ?
           OR o.id IS NULL
           OR o.status_pesanan IN ('DIBATALKAN', 'SELESAI')
         )
       ORDER BY r.waktu_kedaluwarsa, r.id
       LIMIT {$limit}",
      [StockReservationService::SANDBOX_PREFIX . '%']
    );

    if ($rows === [])
    {
      return ['reservationsExpired' => 0];
    }

    $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
    $placeholders = implode(', ', array_fill(0, count($ids), '?'));
    $updated = $this->write(
      "UPDATE reservasi_stok_pesanan
       SET status_reservasi = 'EXPIRED',
           waktu_dilepas = UTC_TIMESTAMP(),
           alasan_pelepasan = 'PEMBERSIHAN_RESERVASI_KEDALUWARSA'
       WHERE status_reservasi = 'ACTIVE'
         AND id IN ({$placeholders})",
      $ids
    );

    return ['reservationsExpired' => $updated];
  }

  public function purgeRateLimitsAndSessions(
    int $rateLimitRetentionHours = 48,
    int $sessionRetentionDays = 30,
    int $cartRetentionDays = 30
  ): array
  {
    $rateLimitRetentionHours = max(1, min($rateLimitRetentionHours, 720));
    $sessionRetentionDays = max(1, min($sessionRetentionDays, 365));
    $cartRetentionDays = max(1, min($cartRetentionDays, 365));

    $cutoffEpoch = time() - ($rateLimitRetentionHours * 3600);
    $rateLimitsRemoved = $this->write(
      'DELETE FROM batas_laju_permintaan WHERE awal_jendela_waktu < ? LIMIT 5000',
      [$cutoffEpoch]
    );

    $rememberedRemoved = 0;
    if ($this->tableExists('perangkat_pelanggan_diingat'))
    {
      $rememberedRemoved = $this->write(
        'DELETE FROM perangkat_pelanggan_diingat WHERE waktu_kedaluwarsa < UTC_TIMESTAMP() LIMIT 2000'
      );
    }

    $sessionsRemoved = $this->write(
      'DELETE FROM sesi_login
       WHERE waktu_kedaluwarsa < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)
          OR (waktu_dicabut IS NOT NULL AND waktu_dicabut < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY))
       LIMIT 2000',
      [$sessionRetentionDays, $sessionRetentionDays]
    );

    $cartsExpired = $this->write(
      "UPDATE keranjang
       SET status_keranjang = 'KEDALUWARSA',
           diperbarui_pada = UTC_TIMESTAMP()
       WHERE status_keranjang = 'AKTIF'
         AND waktu_aktivitas_terakhir < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)
       LIMIT 1000",
      [$cartRetentionDays]
    );

    return [
      'rateLimitsRemoved' => $rateLimitsRemoved,
      'rememberedDevicesRemoved' => $rememberedRemoved,
      'sessionsRemoved' => $sessionsRemoved,
      'cartsExpired' => $cartsExpired,
    ];
  }

  public function cleanupUnverifiedAccounts(int $unverifiedHours = 72, int $tokenRetentionDays = 14): array
  {
    $unverifiedHours = max(1, min($unverifiedHours, 720));
    $tokenRetentionDays = max(1, min($tokenRetentionDays, 365));

    $tokensRemoved = $this->write(
      'DELETE FROM kode_verifikasi
       WHERE (
         waktu_kedaluwarsa < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)
         OR (waktu_digunakan IS NOT NULL AND waktu_digunakan < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY))
         OR (waktu_dibatalkan IS NOT NULL AND waktu_dibatalkan < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY))
       )
       LIMIT 2000',
      [$tokenRetentionDays, $tokenRetentionDays, $tokenRetentionDays]
    );

    $hasCustomerNotes = $this->tableExists('catatan_pelanggan');
    $notesCondition = $hasCustomerNotes
      ? 'AND NOT EXISTS (SELECT 1 FROM catatan_pelanggan cp WHERE cp.akun_pelanggan_id = a.id)'
      : '';

    $candidates = $this->rows(
      "SELECT a.id
       FROM akun_pengguna a
       WHERE a.peran = 'CUSTOMER'
         AND a.status_akun = 'BELUM_TERVERIFIKASI'
         AND a.dibuat_pada < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR)
         AND NOT EXISTS (SELECT 1 FROM pesanan p WHERE p.akun_pengguna_id = a.id)
         AND NOT EXISTS (SELECT 1 FROM komplain k WHERE k.akun_pengguna_id = a.id)
         AND NOT EXISTS (SELECT 1 FROM catatan_pesanan cp2 WHERE cp2.penulis_akun_id = a.id)
         {$notesCondition}
       ORDER BY a.dibuat_pada, a.id
       LIMIT 200",
      [$unverifiedHours]
    );

    $accountsRemoved = 0;
    $skipped = 0;
    foreach ($candidates as $candidate)
    {
      $accountId = (int) $candidate['id'];
      try
      {
        $deleted = $this->write(
          "DELETE FROM akun_pengguna WHERE id = ? AND peran = 'CUSTOMER' AND status_akun = 'BELUM_TERVERIFIKASI'",
          [$accountId]
        );
        if ($deleted === 1)
        {
          $accountsRemoved++;
        }
        else
        {
          $skipped++;
        }
      }
      catch (Throwable)
      {
        // Lewati jika akun memiliki referensi relasi lain agar tidak memutus integritas data.
        $skipped++;
      }
    }

    if ($accountsRemoved > 0)
    {
      (new AuditLogService($this->connection))->run(static function (PDO $connection, callable $audit) use ($accountsRemoved, $unverifiedHours): void
      {
        $audit([
          'actorType' => 'SISTEM',
          'role' => 'SYSTEM',
          'action' => 'UNVERIFIED_ACCOUNTS_CLEANED',
          'objectType' => 'akun_pengguna',
          'objectId' => 'batch',
          'after' => ['removedCount' => $accountsRemoved, 'thresholdHours' => $unverifiedHours],
          'reason' => 'Pembersihan berkala akun pelanggan belum terverifikasi tanpa transaksi.',
        ]);
      });
    }

    return [
      'verificationTokensRemoved' => $tokensRemoved,
      'unverifiedAccountsRemoved' => $accountsRemoved,
      'skipped' => $skipped,
    ];
  }

  private function expireSingleOrder(int $orderId): bool
  {
    $lock = 'rylva-expire-' . substr(
      hash('sha256', (string) $this->connection->query('SELECT DATABASE()')->fetchColumn() . ':' . $orderId),
      0,
      40
    );
    if ((int) ($this->rows('SELECT GET_LOCK(?, 0) AS acquired', [$lock])[0]['acquired'] ?? 0) !== 1)
    {
      return false;
    }

    try
    {
      $didExpire = false;
      (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use ($orderId, &$didExpire): void
      {
        $order = $this->rows(
          "SELECT id, status_pesanan, status_pembayaran, waktu_batas_pembayaran
           FROM pesanan
           WHERE id = ?
           FOR UPDATE",
          [$orderId]
        )[0] ?? null;

        if ($order === null
          || $order['status_pesanan'] !== 'MENUNGGU_PEMBAYARAN'
          || $order['status_pembayaran'] !== 'MENUNGGU'
          || $order['waktu_batas_pembayaran'] === null
          || strtotime($order['waktu_batas_pembayaran'] . ' UTC') > time())
        {
          return;
        }

        $activeAttempt = $this->rows(
          "SELECT id FROM percobaan_pembayaran_pesanan
           WHERE pesanan_id = ? AND status_percobaan IN ('MENUNGGU', 'BERHASIL', 'PERLU_DITINJAU')
           LIMIT 1 FOR UPDATE",
          [$orderId]
        );
        if ($activeAttempt !== [])
        {
          return;
        }

        (new StockReservationService($connection))->release(
          $orderId,
          true,
          'Batas waktu pembayaran berakhir tanpa inisiasi pelunasan.'
        );
        $this->write(
          "UPDATE percobaan_pembayaran_pesanan
           SET status_percobaan = 'KEDALUWARSA'
           WHERE pesanan_id = ? AND status_percobaan = 'DIBUAT'",
          [$orderId]
        );
        $this->write(
          "UPDATE pesanan
           SET status_pesanan = 'DIBATALKAN',
               status_pembayaran = 'KEDALUWARSA',
               alasan_pembatalan_kode = 'KEDALUWARSA',
               keterangan_pembatalan = 'Batas waktu pembayaran berakhir.',
               waktu_dibatalkan = UTC_TIMESTAMP(),
               versi_kunci_optimis = versi_kunci_optimis + 1
           WHERE id = ?",
          [$orderId]
        );

        try
        {
          (new BouquetProduction($connection))->cancelOrder(
            $orderId,
            ['id' => null, 'peran' => 'SISTEM'],
            'Pesanan dibatalkan otomatis karena batas waktu pembayaran berakhir.',
            $audit
          );
        }
        catch (Throwable)
        {
          // Abaikan jika pesanan tidak memiliki entri produksi buket.
        }

        OrderHistory::append(
          $connection,
          $orderId,
          'T_04',
          'MENUNGGU_PEMBAYARAN',
          'DIBATALKAN',
          'KEDALUWARSA',
          'SISTEM',
          null,
          'Batas waktu pembayaran berakhir.'
        );

        $audit([
          'actorType' => 'SISTEM',
          'role' => 'SYSTEM',
          'action' => 'ORDER_EXPIRED_BY_SYSTEM',
          'objectType' => 'pesanan',
          'objectId' => (string) $orderId,
          'before' => ['status' => 'MENUNGGU_PEMBAYARAN'],
          'after' => ['status' => 'DIBATALKAN', 'payment' => 'KEDALUWARSA'],
          'reason' => 'Batas waktu pembayaran berakhir tanpa pelunasan.',
        ]);
        $didExpire = true;
      });
      return $didExpire;
    }
    finally
    {
      $this->rows('SELECT RELEASE_LOCK(?)', [$lock]);
    }
  }

  private function tableExists(string $table): bool
  {
    $count = $this->rows(
      'SELECT COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
      [$table]
    )[0]['total'] ?? 0;
    return (int) $count === 1;
  }

  private function rows(string $sql, array $values = []): array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }

  private function write(string $sql, array $values = []): int
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->rowCount();
  }
}
