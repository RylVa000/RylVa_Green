<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Payments\Services;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Orders\OrderCalendar;
use RylvaGreen\Domain\Orders\OrderHistory;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Domain\Stock\Services\StockReservationService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Integration\IntegrationFailure;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;

final class PaymentConfirmationAlgorithm
{
  private readonly string $provider;

  public function __construct(private readonly PDO $connection, private readonly ?VendorPaymentGatewayAdapter $gateway)
  {
    $this->provider = $gateway?->providerName() ?? VendorPaymentGatewayAdapter::SANDBOX_PROVIDER;
  }

  public static function key(string $orderNumber): string
  {
    return 'checkout-snap:' . $orderNumber;
  }

  public function initialize(int $owner, int $order): ?string
  {
    $lock = $this->snapLock($order);
    if ((int) $this->rows('SELECT GET_LOCK(?, 0) AS acquired', [$lock])[0]['acquired'] !== 1)
    {
      return null;
    }
    try
    {
      $row = $this->ownedAttempt($owner, $order);
      if ($row['status_pesanan'] !== 'MENUNGGU_PEMBAYARAN' || $row['status_pembayaran'] !== 'MENUNGGU'
        || strtotime($row['waktu_batas_pembayaran'] . ' UTC') <= time())
      {
        return null;
      }
      $saved = self::paymentUrl($row['instruksi_pembayaran_json'], $this->gateway->mode());
      if ($saved !== null)
      {
        return $saved;
      }
      if (strtotime($row['waktu_batas_pembayaran'] . ' UTC') - time() < 300)
      {
        return null;
      }
      $this->write("UPDATE percobaan_pembayaran_pesanan SET status_percobaan = 'MENUNGGU'
        WHERE id = ? AND status_percobaan = 'DIBUAT' AND waktu_kedaluwarsa_percobaan > UTC_TIMESTAMP()", [$row['attempt_id']]);
      $provider = json_decode($row['instruksi_pembayaran_json'] ?? '{}', true)['provider'] ?? null;
      $session = $this->gateway->createPayment([
        'orderReference' => $row['nomor_pesanan'], 'idempotencyKey' => self::key($row['nomor_pesanan']),
        'amountRupiah' => (int) $row['total_tagihan_rupiah'], 'method' => $row['metode_pembayaran_utama'],
        'expiresAt' => str_replace(' ', 'T', $row['waktu_batas_pembayaran']) . 'Z', 'currency' => 'IDR',
        ...($provider !== null ? ['provider' => $provider] : []),
      ]);
      if ($session['providerReference'] !== $row['id_transaksi_gateway'])
      {
        throw new IntegrationFailure('UNAVAILABLE', 'The Midtrans session reference does not match its order.');
      }
      $this->write("UPDATE percobaan_pembayaran_pesanan SET instruksi_pembayaran_json = ?
        WHERE id = ? AND status_percobaan = 'MENUNGGU' AND waktu_kedaluwarsa_percobaan > UTC_TIMESTAMP()",
        [json_encode(['paymentUrl' => $session['paymentUrl'], 'snapToken' => $session['snapToken'], 'provider' => $provider], JSON_THROW_ON_ERROR), $row['attempt_id']]);
      return self::paymentUrl($this->ownedAttempt($owner, $order)['instruksi_pembayaran_json'], $this->gateway->mode());
    }
    finally
    {
      $this->rows('SELECT RELEASE_LOCK(?)', [$lock]);
    }
  }

  public function cancelUnpaid(int $owner, int $id, int $version, array $actor, string $reason): void
  {
    $lock = $this->snapLock($id);
    if ((int) $this->rows('SELECT GET_LOCK(?, 0) AS acquired', [$lock])[0]['acquired'] !== 1)
    {
      throw new HttpException(409, 'ORDER_CONFLICT', 'Pembayaran sedang diperiksa. Muat ulang status pesanan.');
    }
    try
    {
      $order = $this->ownedAttempt($owner, $id);
      $this->requireCancellable($order, $version);
      if ($order['status_percobaan'] !== 'DIBUAT')
      {
        $this->closeGatewayPayment($order);
      }
      (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use
        ($order, $id, $version, $actor, $reason): void
      {
        $row = $this->rows('SELECT * FROM pesanan WHERE id = ? FOR UPDATE', [$id])[0];
        $this->requireCancellable($row, $version);
        (new StockReservationService($connection))->release($id, false, 'Pembatalan setelah penutupan pembayaran dikonfirmasi.');
        $this->write("UPDATE percobaan_pembayaran_pesanan SET status_percobaan = 'DIBATALKAN'
          WHERE id = ?", [$order['attempt_id']]);
        $customer = $actor['peran'] === 'CUSTOMER';
        $this->write("UPDATE pesanan SET status_pesanan = 'DIBATALKAN', status_pembayaran = 'DIBATALKAN',
          alasan_pembatalan_kode = ?, keterangan_pembatalan = ?, waktu_dibatalkan = UTC_TIMESTAMP(),
          versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?", [$customer ? 'PELANGGAN' : 'ADMIN', $reason, $id]);
        OrderHistory::append($connection, $id, $customer ? 'T_05' : 'T_06', 'MENUNGGU_PEMBAYARAN', 'DIBATALKAN',
          'DIBATALKAN', $customer ? 'PELANGGAN' : $actor['peran'], (int) $actor['id'], $reason);
        $audit(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'ORDER_CANCELLED',
          'objectType' => 'pesanan', 'objectId' => (string) $id, 'after' => ['status' => 'DIBATALKAN'], 'reason' => $reason]);
      });
    }
    finally
    {
      $this->rows('SELECT RELEASE_LOCK(?)', [$lock]);
    }
  }

  private function snapLock(int $order): string
  {
    return 'rylva-snap-' . substr(hash('sha256', $this->connection->query('SELECT DATABASE()')->fetchColumn() . ':' . $order), 0, 40);
  }

  private function requireCancellable(array $order, int $version): void
  {
    if ($order['status_pesanan'] !== 'MENUNGGU_PEMBAYARAN' || $order['status_pembayaran'] !== 'MENUNGGU'
      || (int) $order['versi_kunci_optimis'] !== $version)
    {
      throw new HttpException(409, 'ORDER_CONFLICT', 'Status pesanan atau pembayaran sudah berubah. Muat ulang rincian.');
    }
  }

  private function closeGatewayPayment(array $order): void
  {
    $reference = $order['id_transaksi_gateway'];
    try
    {
      $status = $this->gateway->getStatus($reference);
    }
    catch (IntegrationFailure $error)
    {
      if ($error->errorCode !== 'NOT_FOUND')
      {
        throw $error;
      }
      $token = json_decode($order['instruksi_pembayaran_json'] ?? '{}', true)['snapToken'] ?? null;
      if (is_string($token) && $this->gateway->cancelSnapPage($token))
      {
        return;
      }
      throw new IntegrationFailure('UNAVAILABLE', 'Closing the Snap page could not be verified.');
    }
    if ($status['status'] === 'MENUNGGU')
    {
      $this->gateway->cancelPayment($reference);
      $status = $this->gateway->getStatus($reference);
    }
    if (!in_array($status['status'], ['DIBATALKAN', 'KEDALUWARSA', 'GAGAL'], true)
      || !VendorPaymentGatewayAdapter::matchesPaymentMethod($order['metode_pembayaran_utama'], $status['method'])
      || $status['amountRupiah'] !== (int) $order['total_tagihan_rupiah'])
    {
      throw new HttpException(409, 'ORDER_CONFLICT', 'Gateway belum mengonfirmasi penutupan pembayaran. Periksa status pesanan.');
    }
  }

  public static function paymentUrl(?string $instructions, string $mode): ?string
  {
    $url = $instructions === null ? null : (json_decode($instructions, true)['paymentUrl'] ?? null);
    return is_string($url) && VendorPaymentGatewayAdapter::validPaymentUrl($url, $mode) ? $url : null;
  }

  public function presentation(int $owner, int $order): array
  {
    $row = $this->ownedAttempt($owner, $order);
    $mode = $this->gateway->mode();
    if ($row['status_pesanan'] !== 'MENUNGGU_PEMBAYARAN' || $row['status_pembayaran'] !== 'MENUNGGU'
      || strtotime($row['waktu_batas_pembayaran'] . ' UTC') <= time())
    {
      return ['paymentMode' => $mode, 'paymentUrl' => null, 'snap' => null];
    }
    $instructions = $row['instruksi_pembayaran_json'];
    $url = self::paymentUrl($instructions, $mode);
    $token = json_decode($instructions ?? '{}', true)['snapToken'] ?? null;
    $clientKey = $this->gateway->clientKey();
    $snap = $url !== null && is_string($token) && $token !== '' && $clientKey !== null;
    return ['paymentMode' => $mode, 'paymentUrl' => $url,
      'snap' => $snap ? ['token' => $token, 'clientKey' => $clientKey] : null];
  }

  public function refresh(int $owner, int $order): void
  {
    $row = $this->ownedAttempt($owner, $order);
    $due = strtotime($row['waktu_batas_pembayaran'] . ' UTC') <= time();
    if ($row['status_percobaan'] === 'DIBUAT')
    {
      if ($due)
      {
        $this->recordClosedPage($row, 'never_started');
      }
      return;
    }
    try
    {
      $status = $this->gateway->getStatus($row['id_transaksi_gateway']);
    }
    catch (IntegrationFailure $error)
    {
      if ($error->errorCode === 'NOT_FOUND')
      {
        $token = $row['instruksi_pembayaran_json'] === null ? null
          : (json_decode($row['instruksi_pembayaran_json'], true)['snapToken'] ?? null);
        if ($due && $row['status_pesanan'] === 'MENUNGGU_PEMBAYARAN' && is_string($token) && $this->gateway->cancelSnapPage($token))
        {
          $this->recordClosedPage($row, 'snap_page_closed');
        }
        return;
      }
      throw $error;
    }
    if ($due && $status['status'] === 'MENUNGGU' && $row['status_pesanan'] === 'MENUNGGU_PEMBAYARAN')
    {
      $this->gateway->expirePayment($row['id_transaksi_gateway']);
      $status = $this->gateway->getStatus($row['id_transaksi_gateway']);
    }
    $this->apply([...$status, 'signed' => false], json_encode($status, JSON_THROW_ON_ERROR), '127.0.0.1');
  }

  private function recordClosedPage(array $row, string $event): void
  {
    $this->apply(['status' => 'KEDALUWARSA', 'providerStatus' => $event,
      'providerReference' => $row['id_transaksi_gateway'], 'providerTransactionId' => $row['id_transaksi_gateway'],
      'orderReference' => $row['nomor_pesanan'], 'amountRupiah' => (int) $row['total_tagihan_rupiah'],
      'currency' => 'IDR', 'method' => $row['metode_pembayaran_utama'], 'refundStatus' => null, 'signed' => false], '', '127.0.0.1');
  }

  public function notify(string $body, array $headers, string $ip): void
  {
    $this->apply([...$this->gateway->verifyWebhook($body, $headers), 'signed' => true], $body, $ip);
  }

  public function review(int $attempt, string $reference, int $actor, string $reason): array
  {
    $row = $this->rows($this->attemptSql() . ' WHERE p.id = ?', [$this->provider, $attempt])[0] ?? null;
    if ($row === null || !hash_equals($row['id_transaksi_gateway'], $reference))
    {
      throw new HttpException(422, 'PAYMENT_REFERENCE_MISMATCH', 'Referensi harus sama dengan transaksi gateway pesanan ini.');
    }
    $entry = ['actorId' => $actor, 'role' => 'SUPERADMIN', 'action' => 'PAYMENT_REVIEW_CHECK',
      'objectType' => 'percobaan_pembayaran', 'objectId' => (string) $attempt, 'reason' => $reason];
    try
    {
      $status = $this->gateway->getStatus($reference);
    }
    catch (IntegrationFailure $error)
    {
      (new AuditLogService($this->connection))->recordStandalone([...$entry, 'result' => 'GAGAL',
        'after' => ['gatewayResult' => $error->errorCode]]);
      throw new HttpException($error->errorCode === 'NOT_FOUND' ? 404 : 503, 'PAYMENT_GATEWAY_CHECK_FAILED',
        'Pembayaran belum dapat diverifikasi di gateway. Status pesanan tetap tercatat sesuai hasil sebelumnya.');
    }
    $matched = $status['status'] === 'BERHASIL' && $status['refundStatus'] === null
      && $status['orderReference'] === $row['nomor_pesanan']
      && $status['currency'] === 'IDR'
      && VendorPaymentGatewayAdapter::matchesPaymentMethod($row['metode_pembayaran_utama'], $status['method'])
      && $status['amountRupiah'] === (int) $row['total_tagihan_rupiah'];
    $entry['after'] = [
      'gatewayStatus' => $status['status'],
      'gatewayOrder' => $status['orderReference'],
      'gatewayCurrency' => $status['currency'],
      'gatewayMethod' => $status['method'],
      'verifiedAmount' => $status['amountRupiah'],
      'matched' => $matched,
    ];
    $terminalUnpaid = $row['status_pesanan'] === 'MENUNGGU_PEMBAYARAN'
      && in_array($status['status'], ['KEDALUWARSA', 'GAGAL', 'DIBATALKAN'], true)
      && $status['orderReference'] === $row['nomor_pesanan']
      && $status['refundStatus'] === null;
    if (($matched && $row['status_pesanan'] === 'MENUNGGU_PEMBAYARAN') || $terminalUnpaid)
    {
      $this->apply([...$status, 'signed' => false], json_encode($status, JSON_THROW_ON_ERROR), '127.0.0.1', $entry);
    }
    elseif ($matched && $row['kode_perlu_penanganan'] === 'PH_03')
    {
      $this->recoverReviewedMismatch($attempt, $actor, $entry, $status);
    }
    else
    {
      (new AuditLogService($this->connection))->recordStandalone($entry);
    }
    $current = $this->rows($this->attemptSql() . ' WHERE p.id = ?', [$this->provider, $attempt])[0];
    return [
      'gatewayStatus' => $status['status'],
      'gatewayOrder' => $status['orderReference'],
      'gatewayCurrency' => $status['currency'],
      'gatewayMethod' => $status['method'],
      'amount' => $status['amountRupiah'],
      'matched' => $matched,
      'paymentStatus' => $current['status_pembayaran'],
      'orderStatus' => $current['status_pesanan'],
    ];
  }

  private function recoverReviewedMismatch(int $attempt, int $actor, array $entry, array $status): void
  {
    (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use ($attempt, $actor, $entry, $status): void
    {
      $current = $this->rows($this->attemptSql() . ' WHERE p.id = ? FOR UPDATE', [$this->provider, $attempt])[0];
      $id = (int) $current['id'];
      if ($current['status_pesanan'] === 'PERLU_PENANGANAN' && $current['kode_perlu_penanganan'] === 'PH_03'
        && $current['status_percobaan'] === 'PERLU_DITINJAU'
        && $status['amountRupiah'] === (int) $current['total_tagihan_rupiah'] && $this->commitStock($id))
      {
        $this->write("UPDATE percobaan_pembayaran_pesanan SET status_percobaan = 'BERHASIL',
          nominal_dibayar_terverifikasi_rupiah = ?, waktu_berhasil_dibayar = UTC_TIMESTAMP() WHERE id = ?",
          [$status['amountRupiah'], $attempt]);
        $this->updateOrder($id, $current, 'SIAP_DIPROSES', 'BERHASIL', null);
        OrderHistory::append($connection, $id, 'T_15', 'PERLU_PENANGANAN', 'SIAP_DIPROSES', 'BERHASIL',
          'SUPERADMIN', $actor, $entry['reason'], 'PH_03');
        $entry['after']['restored'] = true;
      }
      $audit($entry);
    });
  }

  public function settleApprovedEvidence(int $attempt, int $actor, array $proof, string $reason): void
  {
    if (!$this->connection->inTransaction())
    {
      throw new \LogicException('Manual payment approval requires an atomic transaction.');
    }
    $row = $this->rows("SELECT o.*, p.id AS attempt_id, p.id_transaksi_gateway, p.instruksi_pembayaran_json, p.status_percobaan
      FROM pesanan o JOIN percobaan_pembayaran_pesanan p ON p.pesanan_id = o.id
      WHERE p.id = ? AND p.nama_penyedia_gateway IN ('MIDTRANS_SANDBOX', 'MIDTRANS_PRODUCTION') FOR UPDATE", [$attempt])[0] ?? null;
    $before = $row['status_pesanan'] ?? null;
    $mismatch = $before === 'PERLU_PENANGANAN' && $row['kode_perlu_penanganan'] === 'PH_03'
      && $row['status_percobaan'] === 'PERLU_DITINJAU';
    if ($row === null || ($before !== 'MENUNGGU_PEMBAYARAN' && !$mismatch)
      || (int) $row['versi_kunci_optimis'] !== $proof['version']
      || (int) $row['total_tagihan_rupiah'] !== $proof['amount']
      || $row['id_transaksi_gateway'] !== $proof['reference'] || !$this->commitStock((int) $row['id']))
    {
      throw new HttpException(409, 'PAYMENT_REVIEW_STALE', 'Pesanan atau reservasi berubah. Pembayaran tetap menunggu penanganan.');
    }
    $this->write("UPDATE percobaan_pembayaran_pesanan SET status_percobaan = 'BERHASIL',
      nominal_dibayar_terverifikasi_rupiah = ?, waktu_berhasil_dibayar = UTC_TIMESTAMP() WHERE id = ?",
      [$proof['amount'], $attempt]);
    $this->updateOrder((int) $row['id'], $row, 'SIAP_DIPROSES', 'BERHASIL', null);
    OrderHistory::append($this->connection, (int) $row['id'], $mismatch ? 'T_15' : 'T_02', $before, 'SIAP_DIPROSES', 'BERHASIL',
      'SUPERADMIN', $actor, $reason, $mismatch ? 'PH_03' : null);
  }

  public function reconcile(int $limit = 12): array
  {
    $limit = max(1, min($limit, 50));
    $rows = $this->rows("SELECT o.id, o.akun_pengguna_id FROM pesanan o
      JOIN percobaan_pembayaran_pesanan p ON p.pesanan_id = o.id
      WHERE p.nama_penyedia_gateway = ? AND o.status_pesanan = 'MENUNGGU_PEMBAYARAN'
        AND p.status_percobaan IN ('DIBUAT', 'MENUNGGU')
        AND p.diperbarui_pada <= TIMESTAMPADD(MINUTE, -1, UTC_TIMESTAMP())
      ORDER BY p.diperbarui_pada, p.id LIMIT $limit", [$this->provider]);
    $errors = 0;
    foreach ($rows as $row)
    {
      try
      {
        $this->refresh((int) $row['akun_pengguna_id'], (int) $row['id']);
      }
      catch (IntegrationFailure)
      {
        $errors++;
      }
      $this->write("UPDATE percobaan_pembayaran_pesanan SET diperbarui_pada = UTC_TIMESTAMP()
        WHERE pesanan_id = ? AND nama_penyedia_gateway = ? AND status_percobaan IN ('DIBUAT', 'MENUNGGU')",
        [$row['id'], $this->provider]);
    }
    return ['checked' => count($rows), 'errors' => $errors];
  }

  private function apply(array $status, string $body, string $ip, ?array $manualAudit = null): void
  {
    if ($status['refundStatus'] !== null)
    {
      (new MidtransRefundService($this->connection, $this->gateway))->confirm($status);
      return;
    }
    if ($status['status'] === 'MENUNGGU')
    {
      return;
    }
    (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use ($status, $body, $ip, $manualAudit): void
    {
      if ($manualAudit !== null)
      {
        $audit($manualAudit);
      }
      $row = $this->rows($this->attemptSql() . ' WHERE p.id_transaksi_gateway = ? FOR UPDATE',
        [$this->provider, $status['providerReference']])[0] ?? null;
      if ($row === null || $row['nomor_pesanan'] !== $status['orderReference'])
      {
        return;
      }
      $event = $status['providerStatus'];
      $transaction = $status['providerTransactionId'];
      if ($this->rows('SELECT id FROM peristiwa_pembayaran WHERE percobaan_pembayaran_pesanan_id = ?
        AND id_transaksi_gateway = ? AND jenis_peristiwa = ?', [$row['attempt_id'], $transaction, $event])
        || in_array($row['status_percobaan'], ['BERHASIL', 'PERLU_DITINJAU'], true))
      {
        return;
      }
      $id = (int) $row['id'];
      $before = $row['status_pesanan'];
      $amount = $status['amountRupiah'];
      $result = 'BERHASIL_DIPROSES';
      $case = null;
      $payment = $status['status'];
      $settledAt = strtotime($status['paidAt'] ?? 'now') ?: time();
      $reservations = new StockReservationService($connection);

      if ($event === 'never_started' && $row['status_percobaan'] !== 'DIBUAT')
      {
        return;
      }
      if (!in_array($before, ['MENUNGGU_PEMBAYARAN', 'DIBATALKAN'], true)
        || ($before === 'DIBATALKAN' && $payment !== 'BERHASIL'))
      {
        return;
      }
      if ($amount !== (int) $row['total_tagihan_rupiah'] || $status['currency'] !== 'IDR'
        || !VendorPaymentGatewayAdapter::matchesPaymentMethod($row['metode_pembayaran_utama'], $status['method']))
      {
        $case = 'PH_03';
        $result = 'PERLU_DITINJAU_PH03';
        $payment = 'PERLU_DITINJAU';
      }
      elseif ($payment === 'BERHASIL')
      {
        if ($before === 'DIBATALKAN' || strtotime($row['waktu_batas_pembayaran'] . ' UTC') <= $settledAt)
        {
          $case = 'PH_02';
          $result = 'PEMBAYARAN_TERLAMBAT_PH02';
          $reservations->release($id, true, 'Pembayaran terverifikasi setelah batas reservasi.');
        }
        elseif (!$this->commitStock($id))
        {
          $case = 'PH_01';
          $payment = 'PERLU_DITINJAU';
        }
      }
      else
      {
        $reservations->release($id, $payment === 'KEDALUWARSA', 'Percobaan pembayaran berakhir tanpa pelunasan.');
      }

      $after = $case !== null ? 'PERLU_PENANGANAN' : ($payment === 'BERHASIL' ? 'SIAP_DIPROSES' : 'DIBATALKAN');
      $transition = match ($after)
      {
        'SIAP_DIPROSES' => 'T_02',
        'DIBATALKAN' => 'T_04',
        default => $before === 'DIBATALKAN' ? 'T_18' : 'T_03',
      };
      $paid = $payment === 'BERHASIL';
      $reason = $case !== null ? 'Pembayaran memerlukan peninjauan ' . str_replace('_', '-', $case) . '.'
        : ($paid ? 'Pembayaran terverifikasi dan stok dikomit.' : 'Gateway mengonfirmasi pembayaran telah ditutup.');
      $this->write('UPDATE percobaan_pembayaran_pesanan SET status_percobaan = ?,
        nominal_dibayar_terverifikasi_rupiah = ?, waktu_berhasil_dibayar = ? WHERE id = ?',
        [$payment, $status['status'] === 'BERHASIL' ? $amount : null, $paid ? gmdate('Y-m-d H:i:s', $settledAt) : null, $row['attempt_id']]);
      $this->updateOrder($id, $row, $after, $payment, $case);
      if ($case === 'PH_02' && in_array($row['alasan_pembatalan_kode'], ['PELANGGAN', 'ADMIN'], true))
      {
        (new MidtransRefundService($connection, $this->gateway))->queue($row, (int) $row['subtotal_produk_rupiah'],
          (int) $row['biaya_pengiriman_rupiah'], 'PEMBAYARAN_TERLAMBAT', null);
      }
      OrderHistory::append($connection, $id, $transition, $before, $after, $payment, 'GATEWAY_PEMBAYARAN', null, $reason, $case);
      $this->write('INSERT INTO peristiwa_pembayaran
        (percobaan_pembayaran_pesanan_id, id_transaksi_gateway, jenis_peristiwa, status_tanda_tangan_valid,
          alamat_ip_pengirim, isi_mentah_webhook, hasil_pemrosesan, waktu_selesai_diproses)
        VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
        [$row['attempt_id'], $transaction, $event, (int) $status['signed'], $ip, $body, $result]);
      $audit(['actorType' => 'GATEWAY_PEMBAYARAN', 'role' => 'GATEWAY', 'action' => 'ORDER_MIDTRANS_PAYMENT_UPDATED',
        'objectType' => 'pesanan', 'objectId' => (string) $id, 'before' => ['status' => $before],
        'after' => ['status' => $after, 'payment' => $payment, 'amount' => $amount], 'reason' => $reason]);
    });
  }

  private function updateOrder(int $id, array $order, string $status, string $payment, ?string $case): void
  {
    $now = gmdate('Y-m-d H:i:s');
    $caseDeadline = $case === null ? null : OrderCalendar::reviewDeadline($this->connection);
    $this->write('UPDATE pesanan SET status_pesanan = ?, status_pembayaran = ?, kode_perlu_penanganan = ?,
      status_sebelum_penanganan = ?, batas_waktu_tindakan_awal_ph = ?, waktu_siap_diproses = ?,
      waktu_pembayaran_terverifikasi = ?, waktu_dibatalkan = COALESCE(waktu_dibatalkan, ?),
      alasan_pembatalan_kode = COALESCE(alasan_pembatalan_kode, ?), versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?',
      [$status, $payment, $case, $case === null ? null : $order['status_pesanan'], $caseDeadline,
        $status === 'SIAP_DIPROSES' ? $now : null, $payment === 'BERHASIL' ? $now : null,
        $status === 'DIBATALKAN' ? $now : null, $status === 'DIBATALKAN' ? 'KEDALUWARSA' : null, $id]);
  }

  private function commitStock(int $id): bool
  {
    $reservations = $this->rows("SELECT r.* FROM reservasi_stok_pesanan r WHERE pesanan_id = ?
      AND status_reservasi = 'ACTIVE' AND waktu_kedaluwarsa > UTC_TIMESTAMP() ORDER BY produk_id, id", [$id]);
    $itemCount = (int) $this->rows("SELECT COUNT(*) AS total FROM item_pesanan WHERE pesanan_id = ? AND jenis_produk_snapshot <> 'BUKET_KUSTOM'", [$id])[0]['total'];
    if (count($reservations) !== $itemCount || ($itemCount === 0 && !$this->rows("SELECT id FROM produksi_buket_pesanan WHERE pesanan_id = ? LIMIT 1", [$id])))
    {
      return false;
    }
    $ledger = new StockLedgerService($this->connection);
    $this->connection->exec('SAVEPOINT payment_stock');
    try
    {
      foreach ($reservations as $row)
      {
        $ledger->record(['productId' => (int) $row['produk_id'],
          'variantId' => $row['varian_produk_id'] === null ? null : (int) $row['varian_produk_id'],
          'locationId' => (int) $row['lokasi_stok_id'], 'type' => 'PENJUALAN', 'delta' => -(int) $row['kuantitas_direservasi'],
          'reservationId' => (int) $row['id'], 'referenceType' => 'PESANAN', 'referenceId' => $id,
          'idempotencyKey' => 'sandbox-paid:' . $id . ':' . $row['id'], 'reason' => 'Pembayaran terverifikasi.']);
      }
      return true;
    }
    catch (HttpException $error)
    {
      if ($error->status !== 409)
      {
        throw $error;
      }
      $this->connection->exec('ROLLBACK TO SAVEPOINT payment_stock');
      return false;
    }
  }

  private function attemptSql(): string
  {
    return "SELECT o.*, p.id AS attempt_id, p.id_transaksi_gateway, p.instruksi_pembayaran_json, p.status_percobaan
      FROM pesanan o JOIN percobaan_pembayaran_pesanan p ON p.pesanan_id = o.id AND p.nama_penyedia_gateway = ?";
  }

  private function ownedAttempt(int $owner, int $id): array
  {
    $row = $this->rows($this->attemptSql() . ' WHERE o.id = ? AND o.akun_pengguna_id = ?', [$this->provider, $id, $owner])[0] ?? null;
    if ($row === null)
    {
      throw new HttpException(404, 'ORDER_NOT_FOUND', 'Pembayaran pesanan tidak ditemukan.');
    }
    return $row;
  }

  private function rows(string $sql, array $values): array
  {
    $query = $this->connection->prepare($sql);
    $query->execute($values);
    return $query->fetchAll(PDO::FETCH_ASSOC);
  }

  private function write(string $sql, array $values): void
  {
    $this->connection->prepare($sql)->execute($values);
  }
}
