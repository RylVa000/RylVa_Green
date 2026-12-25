<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use PDO;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetProduction;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Catalog\CatalogImageProcessor;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
use RylvaGreen\Domain\Payments\Services\MidtransRefundService;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Integration\IntegrationFailure;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;

final class OrderAftercare
{
  public function __construct(private readonly PDO $connection, private readonly ?VendorPaymentGatewayAdapter $gateway = null,
    private readonly ?CatalogMediaStorage $evidence = null)
  {
  }

  public function act(array $actor, array $input): string
  {
    TaxonomyInput::fields($input, ['order', 'version', 'action', 'reason', 'evidence', 'unpacked']);
    $staff = $actor['peran'] !== 'CUSTOMER';
    $reference = $staff
      ? TaxonomyInput::text($input, 'order', 1, 20)
      : OrderReader::resolveCustomerOrderId($this->connection, (int) $actor['id'], $input['order'] ?? null);
    $version = TaxonomyInput::id($input['version'] ?? null);
    $action = TaxonomyInput::text($input, 'action', 1, 20);
    $actions = $staff ? ['cancel', 'approve-cancel', 'decline-cancel', 'return-received', 'return-saleable',
      'return-damaged', 'approve-refund', 'decline-refund', 'check-refund'] : ['cancel', 'requestCancel'];
    if (!in_array($action, $actions, true))
    {
      TaxonomyInput::fail('Tindakan purnajual tidak tersedia.');
    }
    $reason = TaxonomyInput::text($input, 'reason', $action === 'check-refund' ? 0 : 5, 500);
    $condition = $staff ? 'nomor_pesanan = ?' : 'id = ? AND akun_pengguna_id = ?';
    $parameters = $staff ? [$reference] : [$reference, $actor['id']];
    $order = $this->order($condition, $parameters);
    $id = (int) $order['id'];
    if ($action === 'check-refund')
    {
      (new MidtransRefundService($this->connection, $this->gateway))->poll($id);
      return (string) $reference;
    }
    $this->requireVersion($order, $version);
    if ($action === 'cancel' && $order['status_pesanan'] === 'MENUNGGU_PEMBAYARAN')
    {
      if ($this->gateway === null)
      {
        throw new HttpException(503, 'PAYMENT_UNAVAILABLE', 'Penutupan pembayaran belum dapat diperiksa.');
      }
      try
      {
        (new PaymentConfirmationAlgorithm($this->connection, $this->gateway))
          ->cancelUnpaid((int) $order['akun_pengguna_id'], $id, $version, $actor, $reason);
      }
      catch (IntegrationFailure)
      {
        throw new HttpException(503, 'PAYMENT_UNAVAILABLE', 'Gateway belum mengonfirmasi penutupan pembayaran. Reservasi tetap tercatat.');
      }
      return (string) $reference;
    }
    (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use
      ($actor, $input, $parameters, $condition, $version, $action, $reason): void
    {
      $order = $this->order($condition, $parameters, true);
      $this->requireVersion($order, $version);
      $id = (int) $order['id'];
      $shipment = $this->rows('SELECT * FROM pengiriman WHERE pesanan_id = ?
        ORDER BY nomor_urut_pengiriman DESC, id DESC LIMIT 1 FOR UPDATE', [$id])[0] ?? [];
      $request = $this->rows("SELECT * FROM permintaan_pembatalan WHERE pesanan_id = ? AND status_permintaan = 'DIAJUKAN'
        ORDER BY id DESC LIMIT 1 FOR UPDATE", [$id])[0] ?? null;
      $refunds = new MidtransRefundService($connection);
      match ($action)
      {
        'cancel' => $this->cancelReady($order, $shipment, $request, $refunds, $actor, $reason),
        'requestCancel' => $this->requestCancellation($order, $shipment, $request, $actor, $reason),
        'approve-cancel', 'decline-cancel' => $this->decideCancellation($order, $shipment, $request, $refunds, $actor, $action,
          $reason, ($input['unpacked'] ?? false) === true),
        'return-received' => $this->receiveReturn($order, $shipment, $actor, $reason, $input),
        'return-saleable', 'return-damaged' => $this->inspectReturn($order, $shipment, $request, $refunds, $actor, $reason,
          $action === 'return-saleable'),
        'approve-refund', 'decline-refund' => $refunds->decide($id, $actor, $action === 'approve-refund', $reason),
      };
      if ($this->rows("SELECT id FROM pesanan WHERE id = ? AND status_pesanan = 'DIBATALKAN'", [$id]))
      {
        (new BouquetProduction($connection))->cancelOrder($id, $actor, $reason, $audit);
      }
      $this->write('UPDATE pesanan SET versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?', [$id]);
      $audit(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'ORDER_AFTERCARE_UPDATED',
        'objectType' => 'pesanan', 'objectId' => (string) $id, 'after' => ['operation' => $action], 'reason' => $reason]);
    });
    return (string) $reference;
  }

  private function cancelReady(array $order, array $shipment, ?array $request, MidtransRefundService $refunds,
    array $actor, string $reason): void
  {
    if ($order['status_pesanan'] !== 'SIAP_DIPROSES' || ($shipment['status_pengiriman'] ?? '') !== 'BELUM_DISERAHKAN'
      || $order['waktu_mulai_disiapkan'] !== null || $request !== null)
    {
      $this->conflict();
    }
    $this->restock($order, (int) $actor['id'], 'PEMBATALAN_RESTOK', false, $reason);
    if (!$order['status_adalah_cod'])
    {
      $this->queueRefund($refunds, $order, (int) $order['subtotal_produk_rupiah'], (int) $order['biaya_pengiriman_rupiah'],
        'BATAL_SIAP_DIPROSES', null);
    }
    $this->closeOrder($order, $actor, 'T_08', $reason);
  }

  private function requestCancellation(array $order, array $shipment, ?array $request, array $actor, string $reason): void
  {
    $stage = $order['status_pesanan'];
    if (!in_array($stage, ['SEDANG_DISIAPKAN', 'DIKIRIM'], true) || $request !== null
      || !in_array($shipment['status_pengiriman'] ?? '', ['BELUM_DISERAHKAN', 'DALAM_PENGIRIMAN', 'TERKENDALA'], true))
    {
      $this->conflict();
    }
    $deadline = OrderCalendar::reviewDeadline($this->connection);
    $this->write('INSERT INTO permintaan_pembatalan
      (pesanan_id, diajukan_oleh_akun_id, tahap_pesanan_saat_diajukan, alasan_pengajuan, batas_waktu_keputusan)
      VALUES (?, ?, ?, ?, ?)', [$order['id'], $actor['id'], $stage, $reason, $deadline]);
    if ($stage === 'DIKIRIM')
    {
      $this->recordCase($order, $actor, 'PH_07', $deadline, $reason);
    }
  }

  private function decideCancellation(array $order, array $shipment, ?array $request, MidtransRefundService $refunds,
    array $actor, string $action, string $reason, bool $unpacked): void
  {
    if (!$request || !in_array($order['status_pesanan'], ['SEDANG_DISIAPKAN', 'PERLU_PENANGANAN'], true)
      || ($shipment['status_pengiriman'] ?? '') === 'DIKEMBALIKAN')
    {
      $this->conflict();
    }
    $approve = $action === 'approve-cancel';
    if ($approve)
    {
      if ($order['status_pesanan'] !== 'SEDANG_DISIAPKAN' || $request['tahap_pesanan_saat_diajukan'] !== 'SEDANG_DISIAPKAN'
        || ($shipment['status_pengiriman'] ?? '') !== 'BELUM_DISERAHKAN' || $order['mengandung_produk_mudah_layu'] || !$unpacked)
      {
        throw new HttpException(409, 'CANCELLATION_NOT_ELIGIBLE',
          'Persetujuan tahap persiapan memerlukan produk tahan lama yang belum dikemas dan sudah diperiksa.');
      }
      $this->restock($order, (int) $actor['id'], 'PEMBATALAN_RESTOK', true, $reason);
      if (!$order['status_adalah_cod'])
      {
        $this->queueRefund($refunds, $order, (int) $order['subtotal_produk_rupiah'], (int) $order['biaya_pengiriman_rupiah'],
          'BATAL_DISETUJUI', (int) $request['diajukan_oleh_akun_id']);
        $refunds->decide((int) $order['id'], $actor, true, $reason);
      }
      $this->closeOrder($order, $actor, 'T_10', $reason);
    }
    elseif ($order['kode_perlu_penanganan'] === 'PH_07' && $order['status_sebelum_penanganan'] === 'DIKIRIM'
      && ($shipment['status_pengiriman'] ?? '') !== 'DIKEMBALIKAN')
    {
      $this->write("UPDATE pesanan SET status_pesanan = 'DIKIRIM', kode_perlu_penanganan = NULL,
        status_sebelum_penanganan = NULL, batas_waktu_tindakan_awal_ph = NULL WHERE id = ?", [$order['id']]);
      OrderHistory::append($this->connection, (int) $order['id'], 'T_14', 'PERLU_PENANGANAN', 'DIKIRIM',
        $order['status_pembayaran'], $actor['peran'], (int) $actor['id'], $reason, 'PH_07');
    }
    $this->recordDecision($request, $actor, $approve, $reason);
  }

  private function receiveReturn(array $order, array $shipment, array $actor, string $reason, array $input): void
  {
    if (!$this->shipped($order) || !in_array($shipment['status_pengiriman'] ?? '', ['DALAM_PENGIRIMAN', 'TERKENDALA'], true)
      || $shipment['waktu_diserahkan_ke_kurir'] === null || $shipment['waktu_dikembalikan_ke_toko'] !== null)
    {
      $this->conflict();
    }
    $photo = self::photo($this->evidence, $input, (int) $actor['id'], true);
    $this->write("UPDATE pengiriman SET status_pengiriman = 'DIKEMBALIKAN',
      waktu_dikembalikan_ke_toko = UTC_TIMESTAMP(), hasil_inspeksi_paket_kembali = 'BELUM_DIPERIKSA' WHERE id = ?", [$shipment['id']]);
    $this->write("INSERT INTO foto_pengiriman (pengiriman_id, jenis_foto_pengiriman, kunci_penyimpanan_berkas, diunggah_oleh_akun_id)
      VALUES (?, 'BUKTI_KONDISI_PAKET_KEMBALI', ?, ?)", [$shipment['id'], $photo, $actor['id']]);
    $this->write("INSERT INTO peristiwa_pengiriman
      (pengiriman_id, status_pelacakan_kurir, deskripsi_peristiwa, sumber_pembaruan, pelaku_akun_id)
      VALUES (?, 'RETURNED', 'Paket kembali ke toko dan menunggu inspeksi.', 'MANUAL_ADMIN', ?)", [$shipment['id'], $actor['id']]);
    if ($order['status_pesanan'] === 'DIKIRIM')
    {
      $this->recordCase($order, $actor, 'PH_04', OrderCalendar::reviewDeadline($this->connection), $reason);
    }
  }

  private function inspectReturn(array $order, array $shipment, ?array $request, MidtransRefundService $refunds,
    array $actor, string $reason, bool $saleable): void
  {
    if (!$this->shipped($order) || ($shipment['status_pengiriman'] ?? '') !== 'DIKEMBALIKAN'
      || $shipment['waktu_dikembalikan_ke_toko'] === null || $shipment['hasil_inspeksi_paket_kembali'] !== 'BELUM_DIPERIKSA')
    {
      $this->conflict();
    }
    $result = 'RUSAK_ATAU_LAYU_BUANG';
    if ($saleable)
    {
      if ($order['mengandung_produk_mudah_layu'])
      {
        throw new HttpException(422, 'RETURN_NOT_SALEABLE', 'Retur stok otomatis hanya tersedia untuk pesanan berisi produk tahan lama.');
      }
      $this->restock($order, (int) $actor['id'], 'RETUR_LAYAK', true, $reason);
      $result = 'LAYAK_JUAL_RESTOK';
      if (!$order['status_adalah_cod'])
      {
        $this->queueRefund($refunds, $order, (int) $order['subtotal_produk_rupiah'], 0, 'RETUR_LAYAK', (int) $actor['id']);
      }
    }
    $this->write('UPDATE pengiriman SET hasil_inspeksi_paket_kembali = ?, diperiksa_oleh_akun_id = ? WHERE id = ?',
      [$result, $actor['id'], $shipment['id']]);
    $this->closeOrder($order, $actor, 'T_17', $reason);
    if ($request !== null)
    {
      $this->recordDecision($request, $actor, true, $reason);
    }
  }

  private function shipped(array $order): bool
  {
    return $order['status_pesanan'] === 'DIKIRIM' || ($order['status_pesanan'] === 'PERLU_PENANGANAN'
      && $order['status_sebelum_penanganan'] === 'DIKIRIM' && in_array($order['kode_perlu_penanganan'], ['PH_04', 'PH_07'], true));
  }

  private function queueRefund(MidtransRefundService $refunds, array $order, int $products, int $shipping, string $cause, ?int $maker): void
  {
    if ($order['status_pembayaran'] !== 'BERHASIL')
    {
      $this->conflict();
    }
    if ($products + $shipping > 0)
    {
      $refunds->queue($order, $products, $shipping, $cause, $maker);
    }
  }

  private function closeOrder(array $order, array $actor, string $transition, string $reason): void
  {
    $id = (int) $order['id'];
    $this->write("UPDATE pesanan SET status_pesanan = 'DIBATALKAN',
      status_pembayaran = IF(status_adalah_cod = 1 AND status_pembayaran = 'MENUNGGU', 'DIBATALKAN', status_pembayaran),
      alasan_pembatalan_kode = ?, keterangan_pembatalan = ?, waktu_dibatalkan = UTC_TIMESTAMP(),
      kode_perlu_penanganan = NULL, status_sebelum_penanganan = NULL, batas_waktu_tindakan_awal_ph = NULL
      WHERE id = ?", [$actor['peran'] === 'CUSTOMER' ? 'PELANGGAN' : 'ADMIN', $reason, $id]);
    $payment = $this->rows('SELECT status_pembayaran FROM pesanan WHERE id = ?', [$id])[0]['status_pembayaran'];
    OrderHistory::append($this->connection, $id, $transition, $order['status_pesanan'], 'DIBATALKAN', $payment,
      $this->historyActor($actor), (int) $actor['id'], $reason, $order['kode_perlu_penanganan']);
  }

  private function recordCase(array $order, array $actor, string $case, string $deadline, string $reason): void
  {
    $this->write("UPDATE pesanan SET status_pesanan = 'PERLU_PENANGANAN', status_sebelum_penanganan = 'DIKIRIM',
      kode_perlu_penanganan = ?, batas_waktu_tindakan_awal_ph = ? WHERE id = ?", [$case, $deadline, $order['id']]);
    OrderHistory::append($this->connection, (int) $order['id'], 'T_11', 'DIKIRIM', 'PERLU_PENANGANAN',
      $order['status_pembayaran'], $this->historyActor($actor), (int) $actor['id'], $reason, $case);
  }

  private function recordDecision(array $request, array $actor, bool $approve, string $reason): void
  {
    $this->write('UPDATE permintaan_pembatalan SET status_permintaan = ?, diputuskan_oleh_akun_id = ?,
      alasan_keputusan = ?, waktu_diputuskan = UTC_TIMESTAMP() WHERE id = ?',
      [$approve ? 'DISETUJUI' : 'DITOLAK', $actor['id'], $reason, $request['id']]);
  }

  private function restock(array $order, int $actor, string $type, bool $inspected, string $reason): void
  {
    $id = (int) $order['id'];
    $movements = $this->rows("SELECT m.*, b.tanggal_kedaluwarsa FROM riwayat_perubahan_stok_produk m
      LEFT JOIN batch_persediaan b ON b.id = m.batch_persediaan_id
      WHERE m.jenis_referensi = 'PESANAN' AND m.referensi_id = ? AND m.jenis_mutasi_stok = ? ORDER BY m.produk_id, m.id",
      [$id, $order['status_adalah_cod'] ? 'KOMIT_COD' : 'PENJUALAN']);
    $items = $this->rows("SELECT produk_id, varian_produk_id, kuantitas FROM item_pesanan WHERE pesanan_id = ? AND jenis_produk_snapshot <> 'BUKET_KUSTOM'", [$id]);
    $expected = [];
    $recorded = [];
    foreach ($items as $item)
    {
      $key = $item['produk_id'] . ':' . $item['varian_produk_id'];
      $expected[$key] = ($expected[$key] ?? 0) + (int) $item['kuantitas'];
    }
    foreach ($movements as $movement)
    {
      $key = $movement['produk_id'] . ':' . $movement['varian_produk_id'];
      $recorded[$key] = ($recorded[$key] ?? 0) - (int) $movement['perubahan_kuantitas'];
    }
    ksort($expected);
    ksort($recorded);
    if ($expected !== $recorded || (!$expected && !$this->rows("SELECT id FROM produksi_buket_pesanan WHERE pesanan_id = ? LIMIT 1", [$id])))
    {
      throw new HttpException(409, 'STOCK_COMMIT_MISMATCH', 'Mutasi asal belum cocok dengan rincian pesanan. Periksa buku besar stok.');
    }
    $ledger = new StockLedgerService($this->connection);
    foreach ($movements as $movement)
    {
      if ($movement['batch_persediaan_id'] !== null && ($inspected
        || ($movement['tanggal_kedaluwarsa'] !== null && $movement['tanggal_kedaluwarsa'] < gmdate('Y-m-d'))))
      {
        throw new HttpException(409, 'RETURN_BATCH_REVIEW', 'Barang batch perlu diperiksa sebelum stok dapat ditambahkan.');
      }
      $ledger->record(['productId' => (int) $movement['produk_id'],
        'variantId' => $movement['varian_produk_id'] === null ? null : (int) $movement['varian_produk_id'],
        'locationId' => (int) $movement['lokasi_stok_id'], 'batchId' => $movement['batch_persediaan_id'] === null
          ? null : (int) $movement['batch_persediaan_id'], 'type' => $type, 'delta' => -(int) $movement['perubahan_kuantitas'],
        'referenceType' => 'PESANAN', 'referenceId' => $id, 'idempotencyKey' => 'aftercare-stock:' . $movement['id'],
        'actorId' => $actor, 'reason' => $reason]);
    }
  }

  public static function photo(?CatalogMediaStorage $storage, array $input, int $actorId, bool $required): ?string
  {
    $encoded = $input['evidence'] ?? '';
    if ($encoded === '' && !$required)
    {
      return null;
    }
    $bytes = is_string($encoded) && strlen($encoded) <= ceil(CatalogImageProcessor::MAX_BYTES / 3) * 4
      ? base64_decode($encoded, true) : false;
    if (!$bytes)
    {
      TaxonomyInput::fail('Lampirkan foto bukti yang sah, maksimal 5 MB.');
    }
    if ($storage === null)
    {
      throw new HttpException(503, 'MEDIA_UNAVAILABLE', 'Penyimpanan foto belum tersedia.');
    }
    return $storage->upload($bytes, $actorId)['key'];
  }

  private function order(string $condition, array $values, bool $lock = false): array
  {
    return $this->rows("SELECT * FROM pesanan WHERE $condition" . ($lock ? ' FOR UPDATE' : ''), $values)[0]
      ?? throw new HttpException(404, 'ORDER_NOT_FOUND', 'Pesanan tidak ditemukan atau tidak dapat diakses.');
  }

  private function requireVersion(array $order, int $version): void
  {
    if ((int) $order['versi_kunci_optimis'] !== $version)
    {
      $this->conflict();
    }
  }

  private function historyActor(array $actor): string
  {
    return $actor['peran'] === 'CUSTOMER' ? 'PELANGGAN' : $actor['peran'];
  }

  private function conflict(): never
  {
    throw new HttpException(409, 'ORDER_CONFLICT', 'Pesanan berubah atau belum memenuhi syarat. Muat ulang rincian.');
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
