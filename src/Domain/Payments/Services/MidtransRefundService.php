<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Payments\Services;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Notifications\NotificationEvents;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Integration\IntegrationFailure;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;

final class MidtransRefundService
{
  public function __construct(private readonly PDO $connection, private readonly ?VendorPaymentGatewayAdapter $gateway = null)
  {
  }

  // Checkout and aftercare already hold the order row and the audit transaction.
  public function queue(array $order, int $products, int $shipping, string $cause, ?int $maker, ?int $complaintId = null): void
  {
    $id = (int) $order['id'];
    $total = $products + $shipping;
    $attempt = $this->rows("SELECT id, nominal_dibayar_terverifikasi_rupiah FROM percobaan_pembayaran_pesanan
      WHERE pesanan_id = ? AND nama_penyedia_gateway IN (?, ?)
        AND status_percobaan = 'BERHASIL' ORDER BY id DESC LIMIT 1 FOR UPDATE",
      [$id, VendorPaymentGatewayAdapter::SANDBOX_PROVIDER, VendorPaymentGatewayAdapter::PRODUCTION_PROVIDER])[0] ?? null;
    $reserved = (int) $this->rows("SELECT COALESCE(SUM(total_nominal_refund_rupiah), 0) AS amount
      FROM pengembalian_dana WHERE pesanan_id = ? AND status_refund <> 'DITOLAK'", [$id])[0]['amount'];
    if ($attempt === null || $total <= 0 || $order['status_pembayaran'] === 'SENGKETA'
      || $reserved + $total > (int) $attempt['nominal_dibayar_terverifikasi_rupiah'])
    {
      throw new HttpException(409, 'REFUND_NOT_ELIGIBLE', 'Pembayaran terverifikasi atau sisa nominal refund belum mencukupi.');
    }
    $automatic = $maker === null;
    $this->write('INSERT INTO pengembalian_dana
      (nomor_referensi_refund, pesanan_id, percobaan_pembayaran_pesanan_id, sebab_refund, nominal_refund_produk_rupiah,
        nominal_refund_ongkir_rupiah, total_nominal_refund_rupiah, status_refund, jenis_persetujuan, diajukan_oleh_akun_id,
        dasar_atau_alasan_keputusan, waktu_disetujui, komplain_id)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
        'RF-' . $order['nomor_pesanan'] . '-' . bin2hex(random_bytes(4)), $id, $attempt['id'], $cause,
        $products, $shipping, $total, $automatic ? 'DISETUJUI' : 'DIAJUKAN',
        $automatic ? 'OTOMATIS_SISTEM' : 'MANUAL_MAKER_CHECKER', $maker,
        $automatic ? 'Refund sesuai ketentuan pembatalan pesanan.' : 'Refund menunggu pemeriksaan staf kedua.',
        $automatic ? gmdate('Y-m-d H:i:s') : null, $complaintId,
      ]);
    (new NotificationEvents($this->connection))->refund((int) $this->connection->lastInsertId());
    if ($automatic)
    {
      $this->write("UPDATE pesanan SET status_pembayaran = 'REFUND_DIPROSES' WHERE id = ?", [$id]);
    }
  }

  public function decide(int $orderId, array $actor, bool $approved, string $reason): void
  {
    $refund = $this->rows("SELECT id, diajukan_oleh_akun_id, total_nominal_refund_rupiah FROM pengembalian_dana
      WHERE pesanan_id = ? AND status_refund = 'DIAJUKAN' ORDER BY id LIMIT 1 FOR UPDATE", [$orderId])[0] ?? null;
    if (!$refund)
    {
      throw new HttpException(409, 'REFUND_NOT_PENDING', 'Pengajuan refund sudah berubah.');
    }
    $limit = (int) (new SystemParameterStore($this->connection))->value('P-18')['rupiah'];
    if ((int) $refund['diajukan_oleh_akun_id'] === (int) $actor['id']
      || ((int) $refund['total_nominal_refund_rupiah'] > $limit && $actor['peran'] !== 'SUPERADMIN'))
    {
      throw new HttpException(403, 'REFUND_APPROVER_REQUIRED', 'Keputusan refund memerlukan staf lain dengan kewenangan yang sesuai.');
    }
    $this->write('UPDATE pengembalian_dana SET status_refund = ?, disetujui_oleh_akun_id = ?, dasar_atau_alasan_keputusan = ?,
      waktu_disetujui = ? WHERE id = ?', [$approved ? 'DISETUJUI' : 'DITOLAK', $actor['id'], $reason,
        $approved ? gmdate('Y-m-d H:i:s') : null, $refund['id']]);
    if ($approved)
    {
      $this->write("UPDATE pesanan SET status_pembayaran = 'REFUND_DIPROSES' WHERE id = ?", [$orderId]);
    }
    (new NotificationEvents($this->connection))->refund((int) $refund['id']);
  }

  public function poll(?int $orderId = null, int $limit = 4): int
  {
    if ($this->gateway === null)
    {
      return 0;
    }
    $limit = max(1, min(12, $limit));
    $filter = $orderId === null ? '' : ' AND r.pesanan_id = ?';
    $rows = $this->rows("SELECT r.id FROM pengembalian_dana r JOIN percobaan_pembayaran_pesanan p
      ON p.id = r.percobaan_pembayaran_pesanan_id WHERE p.nama_penyedia_gateway = ?
      AND r.status_refund IN ('DISETUJUI', 'DIPROSES') AND r.masuk_antrean_manual = 0
      AND (r.waktu_percobaan_berikutnya IS NULL OR r.waktu_percobaan_berikutnya <= UTC_TIMESTAMP())
      $filter ORDER BY r.waktu_percobaan_berikutnya, r.id LIMIT $limit",
      [$this->gateway->providerName(), ...($orderId === null ? [] : [$orderId])]);
    foreach ($rows as $row)
    {
      $this->dispatch((int) $row['id']);
    }
    return count($rows);
  }

  public function confirm(array $status): void
  {
    if ($this->gateway === null || empty($status['refunds']))
    {
      return;
    }
    (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use ($status): void
    {
      $rows = $this->rows("SELECT r.*, p.nominal_dibayar_terverifikasi_rupiah, p.metode_pembayaran, p.mata_uang
        FROM pengembalian_dana r JOIN percobaan_pembayaran_pesanan p ON p.id = r.percobaan_pembayaran_pesanan_id
        JOIN pesanan o ON o.id = r.pesanan_id WHERE p.nama_penyedia_gateway = ?
        AND p.id_transaksi_gateway = ? AND r.status_refund IN ('DISETUJUI', 'DIPROSES', 'GAGAL')
        ORDER BY r.pesanan_id, r.id FOR UPDATE", [$this->gateway->providerName(), $status['providerReference']]);
      foreach ($rows as $refund)
      {
        $entry = $status['refunds'][VendorPaymentGatewayAdapter::refundKey($refund['nomor_referensi_refund'])] ?? null;
        $paid = (int) $refund['nominal_dibayar_terverifikasi_rupiah'];
        if ($entry === null || $entry['amount'] !== (int) $refund['total_nominal_refund_rupiah']
          || $status['amountRupiah'] !== $paid || $status['currency'] !== $refund['mata_uang']
          || !VendorPaymentGatewayAdapter::matchesPaymentMethod($refund['metode_pembayaran'], $status['method']))
        {
          continue;
        }
        if ($entry['confirmedAt'] === null)
        {
          $this->write("UPDATE pengembalian_dana SET status_refund = 'DIPROSES',
            referensi_refund_gateway = COALESCE(referensi_refund_gateway, ?),
            waktu_percobaan_berikutnya = TIMESTAMPADD(MINUTE, 5, UTC_TIMESTAMP()) WHERE id = ?",
            [VendorPaymentGatewayAdapter::refundKey($refund['nomor_referensi_refund']), $refund['id']]);
          (new NotificationEvents($connection))->refund((int) $refund['id']);
          continue;
        }
        $id = (int) $refund['pesanan_id'];
        $total = (int) $this->rows("SELECT COALESCE(SUM(total_nominal_refund_rupiah), 0) AS amount FROM pengembalian_dana
          WHERE pesanan_id = ? AND status_refund = 'BERHASIL'", [$id])[0]['amount'] + $entry['amount'];
        if ($total > $paid || $total > ($status['refundedAmountRupiah'] ?? 0))
        {
          continue;
        }
        $this->write("UPDATE pengembalian_dana SET status_refund = 'BERHASIL', waktu_berhasil_atau_selesai = ?,
          waktu_percobaan_berikutnya = NULL, masuk_antrean_manual = 0 WHERE id = ?",
          [str_replace('T', ' ', rtrim($entry['confirmedAt'], 'Z')), $refund['id']]);
        $this->write('UPDATE pesanan SET total_dana_dikembalikan_rupiah = ?, status_pembayaran = ?,
          versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?',
          [$total, $total === $paid ? 'DIKEMBALIKAN_PENUH' : 'DIKEMBALIKAN_SEBAGIAN', $id]);
        (new NotificationEvents($connection))->refund((int) $refund['id']);
        $audit(['actorType' => 'GATEWAY_PEMBAYARAN', 'role' => 'GATEWAY', 'action' => 'ORDER_REFUND_CONFIRMED',
          'objectType' => 'pesanan', 'objectId' => (string) $id, 'after' => ['refundAmount' => $entry['amount']],
          'reason' => 'Nominal dan pengenal refund dikonfirmasi Midtrans.']);
      }
    });
  }

  private function dispatch(int $id): void
  {
    $lock = 'rylva-refund-' . substr(hash('sha256', $this->connection->query('SELECT DATABASE()')->fetchColumn() . ':' . $id), 0, 40);
    if ((int) $this->rows('SELECT GET_LOCK(?, 0) AS acquired', [$lock])[0]['acquired'] !== 1)
    {
      return;
    }
    try
    {
      $refund = $this->rows("SELECT r.*, p.id_transaksi_gateway, o.status_pembayaran FROM pengembalian_dana r
        JOIN percobaan_pembayaran_pesanan p ON p.id = r.percobaan_pembayaran_pesanan_id JOIN pesanan o ON o.id = r.pesanan_id
        WHERE r.id = ? AND p.nama_penyedia_gateway = ?
          AND r.status_refund IN ('DISETUJUI', 'DIPROSES') AND o.status_pembayaran <> 'SENGKETA'
          AND r.masuk_antrean_manual = 0
          AND (r.waktu_percobaan_berikutnya IS NULL OR r.waktu_percobaan_berikutnya <= UTC_TIMESTAMP())",
        [$id, $this->gateway->providerName()])[0] ?? null;
      if (!$refund)
      {
        return;
      }
      $due = 'TIMESTAMPADD(MINUTE, 5, UTC_TIMESTAMP())';
      $this->write("UPDATE pengembalian_dana SET waktu_percobaan_berikutnya = $due WHERE id = ?", [$id]);
      try
      {
        $current = $this->gateway->getStatus($refund['id_transaksi_gateway']);
        if (isset($current['refunds'][VendorPaymentGatewayAdapter::refundKey($refund['nomor_referensi_refund'])]))
        {
          $this->confirm($current);
          return;
        }
        if ($refund['referensi_refund_gateway'] !== null)
        {
          return;
        }
        $policy = (new SystemParameterStore($this->connection))->value('P-20');
        $cutoff = strtotime($refund['waktu_disetujui'] . ' UTC') + min(168, (int) $policy['hours']) * 3600;
        if ((int) $refund['jumlah_percobaan_eksekusi'] >= min(3, (int) $policy['attempts']) || time() >= $cutoff)
        {
          $this->manual($id);
          return;
        }
        $claimed = (new TransactionManager($this->connection))->run(function () use ($id): int
        {
          $changed = $this->write("UPDATE pengembalian_dana r JOIN pesanan o ON o.id = r.pesanan_id
            SET r.status_refund = 'DIPROSES', r.jumlah_percobaan_eksekusi = r.jumlah_percobaan_eksekusi + 1
            WHERE r.id = ? AND r.status_refund IN ('DISETUJUI', 'DIPROSES') AND r.masuk_antrean_manual = 0
              AND r.referensi_refund_gateway IS NULL AND o.status_pembayaran <> 'SENGKETA'", [$id]);
          if ($changed === 1)
          {
            (new NotificationEvents($this->connection))->refund($id);
          }
          return $changed;
        });
        if ($claimed !== 1)
        {
          return;
        }
        $result = $this->gateway->requestRefund(['providerReference' => $refund['id_transaksi_gateway'],
          'idempotencyKey' => $refund['nomor_referensi_refund'], 'amountRupiah' => (int) $refund['total_nominal_refund_rupiah'],
          'currency' => 'IDR', 'reason' => 'Pengembalian dana pesanan']);
        $this->write("UPDATE pengembalian_dana SET referensi_refund_gateway = ? WHERE id = ? AND status_refund = 'DIPROSES'",
          [$result['refundReference'], $id]);
        $this->confirm($this->gateway->getStatus($refund['id_transaksi_gateway']));
      }
      catch (IntegrationFailure $error)
      {
        error_log('midtrans_refund_error=' . $error->errorCode . ' provider_http=' . ($error->providerHttpStatus ?? 0));
        if ($error->retryAfterSeconds !== null && $error->retryAfterSeconds > 300)
        {
          $this->write("UPDATE pengembalian_dana SET waktu_percobaan_berikutnya = TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP())
            WHERE id = ? AND status_refund IN ('DISETUJUI', 'DIPROSES') AND referensi_refund_gateway IS NULL",
            [$error->retryAfterSeconds, $id]);
        }
        elseif (!$error->retryable && !in_array($error->errorCode, ['IDEMPOTENCY_CONFLICT', 'UNAVAILABLE'], true))
        {
          $this->manual($id);
        }
      }
    }
    finally
    {
      $this->rows('SELECT RELEASE_LOCK(?)', [$lock]);
    }
  }

  private function manual(int $id): void
  {
    (new TransactionManager($this->connection))->run(function () use ($id): void
    {
      $changed = $this->write("UPDATE pengembalian_dana SET masuk_antrean_manual = 1, status_refund = 'GAGAL',
        waktu_percobaan_berikutnya = NULL WHERE id = ? AND status_refund IN ('DISETUJUI', 'DIPROSES')", [$id]);
      if ($changed === 1)
      {
        (new NotificationEvents($this->connection))->refund($id);
      }
    });
  }

  private function rows(string $sql, array $values): array
  {
    $query = $this->connection->prepare($sql);
    $query->execute($values);
    return $query->fetchAll(PDO::FETCH_ASSOC);
  }

  private function write(string $sql, array $values): int
  {
    $query = $this->connection->prepare($sql);
    $query->execute($values);
    return $query->rowCount();
  }
}
