<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Http\HttpException;

final class OrderFulfillment
{
  private const AUTO_COMPLETE_ELIGIBLE = "o.status_pesanan = 'TERKIRIM'
    AND (o.waktu_batas_jendela_komplain <= UTC_TIMESTAMP()
      OR EXISTS (SELECT 1 FROM komplain k WHERE k.pesanan_id = o.id AND k.status_komplain = 'SELESAI'))
    AND NOT EXISTS (SELECT 1 FROM komplain k WHERE k.pesanan_id = o.id AND k.status_komplain <> 'SELESAI')";
  private const STAFF_TRANSITIONS = [
    'prepare' => ['SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'T_07', 'Pesanan mulai disiapkan.'],
    'handoff' => ['SEDANG_DISIAPKAN', 'DIKIRIM', 'T_09', 'Paket diserahkan kepada kurir.'],
    'delivered' => ['DIKIRIM', 'TERKIRIM', 'T_12', 'Staf mencatat bukti penerimaan paket.'],
  ];

  public function __construct(private readonly PDO $connection, private readonly ?CatalogMediaStorage $evidence = null)
  {
  }

  public function staff(array $actor, array $input): string
  {
    TaxonomyInput::fields($input, ['order', 'action', 'version', 'tracking', 'recipient', 'amount', 'evidence',
      'bookWithBiteship', 'biteshipOriginPhone']);
    $reference = TaxonomyInput::text($input, 'order', 1, 20);
    $action = TaxonomyInput::text($input, 'action', 1, 16);
    $version = TaxonomyInput::id($input['version'] ?? null);
    if ($action !== 'cod-paid' && !isset(self::STAFF_TRANSITIONS[$action]))
    {
      TaxonomyInput::fail('Pilih tindakan pesanan yang tersedia.');
    }

    (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use
      ($actor, $input, $reference, $action, $version): void
    {
      $order = $this->order('nomor_pesanan = ?', [$reference]);
      $this->requireVersion($order, $version);
      $id = (int) $order['id'];
      $actorId = (int) $actor['id'];
      $before = $order['status_pesanan'];
      $payment = $order['status_pembayaran'];
      $shipment = $this->read('SELECT * FROM pengiriman WHERE pesanan_id = ?
        ORDER BY nomor_urut_pengiriman DESC, id DESC LIMIT 1 FOR UPDATE', [$id]);

      if ($action === 'cod-paid')
      {
        $this->confirmCod($order, $shipment, $input, $actorId);
        $audit(['actorId' => $actorId, 'role' => $actor['peran'], 'action' => 'ORDER_COD_CONFIRMED',
          'objectType' => 'pesanan', 'objectId' => (string) $id,
          'before' => ['payment' => $payment], 'after' => ['payment' => 'BERHASIL', 'amount' => (int) $order['total_tagihan_rupiah']],
          'reason' => 'Staf mengonfirmasi nominal COD dengan bukti setor.']);
        return;
      }

      [$required, $target, $transition, $reason] = self::STAFF_TRANSITIONS[$action];
      $booking = null;
      if ($before !== $required || !$shipment)
      {
        $this->conflict();
      }
      if ($action === 'prepare')
      {
        $this->recordPreparation($order, $actor, $audit);
        return;
      }
      if ($action === 'handoff')
      {
        $this->requirePaidOrCommittedCod($order);
        $calendar = new DeliverySchedule($connection);
        if ($order['tanggal_pengiriman'] && $calendar->closed($order['tanggal_pengiriman']))
        {
          throw new HttpException(409, 'CALENDAR_CONFLICT', 'Tanggal pengiriman ditandai tutup. Jadwalkan ulang pesanan melalui Kalender Tutup.');
        }
        if ($calendar->closed(DeliverySchedule::now()->format('Y-m-d')))
        {
          throw new HttpException(409, 'CALENDAR_CONFLICT', 'Toko tutup hari ini. Penyerahan ke kurir dapat dilanjutkan pada hari operasional.');
        }
        if ($this->read("SELECT i.id FROM item_pesanan i LEFT JOIN produksi_buket_pesanan j ON j.item_pesanan_id = i.id
          WHERE i.pesanan_id = ? AND i.jenis_produk_snapshot = 'BUKET_KUSTOM'
          AND (j.id IS NULL OR j.status_produksi_buket <> 'SELESAI_DIRANGKAI') LIMIT 1", [$id]))
        {
          throw new HttpException(409, 'BOUQUET_PRODUCTION_PENDING', 'Selesaikan produksi buket sebelum menyerahkan paket ke kurir.');
        }
        $bookWithBiteship = ($input['bookWithBiteship'] ?? false) === true;
        $tracking = $bookWithBiteship ? null : TaxonomyInput::text($input, 'tracking', 3, 150);
        if ($shipment['status_pengiriman'] !== 'BELUM_DISERAHKAN' || !$shipment['nama_layanan_kurir'])
        {
          $this->conflict();
        }
        $photo = $this->photo($input, $actorId, (bool) $order['mengandung_produk_mudah_layu']);
        $courier = $shipment['kode_kurir'];
        if ($bookWithBiteship)
        {
          $booking = BiteshipSandboxBooking::create($connection, $order, $input['biteshipOriginPhone'] ?? null);
          $tracking = $booking['reference'];
          $courier = 'BITESHIP_TEST';
          $reason = 'Paket dicatat untuk booking Biteship Sandbox.';
        }
        $this->write("UPDATE pengiriman SET status_pengiriman = 'DALAM_PENGIRIMAN', nomor_resi_atau_referensi = ?,
          kode_kurir = ?, diserahkan_oleh_akun_id = ?, waktu_diserahkan_ke_kurir = UTC_TIMESTAMP(),
          kunci_foto_serah_utama = ? WHERE id = ?", [$tracking, $courier, $actorId, $photo, $shipment['id']]);
        if ($booking !== null && AppConfig::boolean('SHIPPING_TRACKING_ENABLED'))
        {
          $trackingReference = json_encode([
            'biteshipOrderId' => $booking['orderId'],
            'biteshipTrackingId' => $booking['trackingId'],
          ], JSON_THROW_ON_ERROR);
          $this->write('UPDATE pengiriman SET riwayat_pelacakan_json = ?, terakhir_dilacak_pada = NULL WHERE id = ?',
            [$trackingReference, $shipment['id']]);
        }
        $this->write('UPDATE pesanan SET waktu_dikirim = UTC_TIMESTAMP() WHERE id = ?', [$id]);
        $this->shippingPhoto((int) $shipment['id'], $photo, 'BUKTI_SERAH_KE_KURIR', $actorId);
      }
      else
      {
        if ($shipment['status_pengiriman'] !== 'DALAM_PENGIRIMAN')
        {
          $this->conflict();
        }
        $recipient = TaxonomyInput::text($input, 'recipient', 2, 100);
        $photo = $this->photo($input, $actorId, true);
        $hours = (int) (new SystemParameterStore($this->connection))->value('P-11')['hours'];
        $this->write("UPDATE pengiriman SET status_pengiriman = 'TERKIRIM', waktu_terkirim = UTC_TIMESTAMP(),
          nama_penerima_aktual = ?, kunci_bukti_terkirim_utama = ? WHERE id = ?", [$recipient, $photo, $shipment['id']]);
        $this->write('UPDATE pesanan SET waktu_terkirim = UTC_TIMESTAMP(),
          waktu_batas_jendela_komplain = TIMESTAMPADD(HOUR, ?, UTC_TIMESTAMP()) WHERE id = ?', [$hours, $id]);
        $this->shippingPhoto((int) $shipment['id'], $photo, 'BUKTI_TERKIRIM_PENERIMA', $actorId);
      }
      $this->write('UPDATE pesanan SET status_pesanan = ?, versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?', [$target, $id]);
      OrderHistory::append($connection, $id, $transition, $before, $target, $payment, $actor['peran'], $actorId, $reason);
      $audit(['actorId' => $actorId, 'role' => $actor['peran'], 'action' => 'ORDER_FULFILLMENT_UPDATED',
        'objectType' => 'pesanan', 'objectId' => (string) $id, 'before' => ['status' => $before],
        'after' => $booking === null ? ['status' => $target, 'payment' => $payment]
          : ['status' => $target, 'payment' => $payment, 'biteshipOrderId' => $booking['orderId']], 'reason' => $reason]);
    });
    return $reference;
  }

  public function prepareForProduction(int $orderId, array $actor, callable $audit): void
  {
    $order = $this->order('id = ?', [$orderId]);
    if ($order['status_pesanan'] === 'SIAP_DIPROSES')
    {
      if (!$this->read('SELECT id FROM pengiriman WHERE pesanan_id = ? LIMIT 1 FOR UPDATE', [$orderId]))
      {
        $this->conflict();
      }
      $this->recordPreparation($order, $actor, $audit);
    }
  }

  private function recordPreparation(array $order, array $actor, callable $audit): void
  {
    $this->requirePaidOrCommittedCod($order);
    [$before, $target, $transition, $reason] = self::STAFF_TRANSITIONS['prepare'];
    $id = (int) $order['id'];
    $actorId = (int) $actor['id'];
    $this->write('UPDATE pesanan SET waktu_mulai_disiapkan = UTC_TIMESTAMP(), status_pesanan = ?,
      versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?', [$target, $id]);
    OrderHistory::append($this->connection, $id, $transition, $before, $target, $order['status_pembayaran'],
      $actor['peran'], $actorId, $reason);
    $audit(['actorId' => $actorId, 'role' => $actor['peran'], 'action' => 'ORDER_FULFILLMENT_UPDATED',
      'objectType' => 'pesanan', 'objectId' => (string) $id, 'before' => ['status' => $before],
      'after' => ['status' => $target, 'payment' => $order['status_pembayaran']], 'reason' => $reason]);
  }

  public function complete(int $owner, array $input): string
  {
    TaxonomyInput::fields($input, ['orderId', 'version']);
    $id = OrderReader::resolveCustomerOrderId($this->connection, $owner, $input['orderId'] ?? null);
    $version = TaxonomyInput::id($input['version'] ?? null);
    (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use ($owner, $id, $version): void
    {
      $order = $this->order('id = ? AND akun_pengguna_id = ?', [$id, $owner]);
      $this->requireVersion($order, $version);
      if ($order['status_pesanan'] !== 'TERKIRIM'
        || $this->read("SELECT id FROM komplain WHERE pesanan_id = ? AND status_komplain <> 'SELESAI' LIMIT 1", [$id]))
      {
        $this->conflict();
      }
      $reason = 'Pelanggan mengonfirmasi paket diterima.';
      $this->finish($order, 'PELANGGAN', $owner, $reason);
      $audit(['actorId' => $owner, 'role' => 'CUSTOMER', 'action' => 'ORDER_RECEIPT_CONFIRMED',
        'objectType' => 'pesanan', 'objectId' => (string) $id, 'after' => ['status' => 'SELESAI'], 'reason' => $reason]);
    });
    return (string) $id;
  }

  public function completeExpired(int $limit = 30): int
  {
    $limit = max(1, min($limit, 50));
    $ids = $this->connection->query('SELECT o.id FROM pesanan o WHERE ' . self::AUTO_COMPLETE_ELIGIBLE
      . " ORDER BY o.waktu_batas_jendela_komplain, o.id LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN);
    $completed = 0;
    foreach ($ids as $id)
    {
      $completed += (int) (new AuditLogService($this->connection))->run(
        fn (PDO $db, callable $audit): bool => $this->completeExpiredOrder((int) $id, $audit)
      );
    }
    return $completed;
  }

  public function completeExpiredOrder(int $id, callable $audit): bool
  {
    if (!$this->connection->inTransaction())
    {
      throw new \LogicException('Penyelesaian otomatis memerlukan transaksi audit.');
    }
    $order = $this->order('id = ?', [$id]);
    if (!$this->read('SELECT o.id FROM pesanan o WHERE o.id = ? AND ' . self::AUTO_COMPLETE_ELIGIBLE, [$id]))
    {
      return false;
    }
    $reason = 'Pesanan selesai setelah jendela komplain berakhir atau komplain ditutup.';
    $this->finish($order, 'SISTEM', null, $reason);
    $audit(['actorType' => 'SISTEM', 'role' => 'SYSTEM', 'action' => 'ORDER_AUTO_COMPLETED',
      'objectType' => 'pesanan', 'objectId' => (string) $id, 'before' => ['status' => 'TERKIRIM'],
      'after' => ['status' => 'SELESAI'], 'reason' => $reason]);
    return true;
  }

  private function finish(array $order, string $actor, ?int $actorId, string $reason): void
  {
    $id = (int) $order['id'];
    $this->write("UPDATE pesanan SET status_pesanan = 'SELESAI', waktu_selesai = UTC_TIMESTAMP(),
      versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?", [$id]);
    $this->write('UPDATE produk p JOIN (SELECT produk_id, SUM(kuantitas) AS quantity FROM item_pesanan
      WHERE pesanan_id = ? GROUP BY produk_id) i ON i.produk_id = p.id
      SET p.jumlah_unit_terjual = p.jumlah_unit_terjual + i.quantity', [$id]);
    OrderHistory::append($this->connection, $id, 'T_13', 'TERKIRIM', 'SELESAI', $order['status_pembayaran'], $actor, $actorId, $reason);
  }

  public function syncTrackingDelivery(int $owner, int $id, ?string $waybill, ?int $expectedShipmentId = null): string
  {
    return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use
      ($owner, $id, $waybill, $expectedShipmentId): string
    {
      $order = $this->order('id = ? AND akun_pengguna_id = ?', [$id, $owner]);
      if (in_array($order['status_pesanan'], ['TERKIRIM', 'SELESAI'], true))
      {
        return 'recorded';
      }
      if ($order['status_pesanan'] !== 'DIKIRIM')
      {
        return 'unconfirmed';
      }
      $shipment = $this->read('SELECT id, kode_kurir, nomor_resi_atau_referensi, status_pengiriman,
        waktu_diserahkan_ke_kurir, status_pelacakan_terakhir, riwayat_pelacakan_json FROM pengiriman WHERE pesanan_id = ?
        ORDER BY nomor_urut_pengiriman DESC, id DESC LIMIT 1 FOR UPDATE', [$id]);
      $biteship = ($shipment['kode_kurir'] ?? null) === 'BITESHIP_TEST';
      if (($shipment['status_pengiriman'] ?? null) !== 'DALAM_PENGIRIMAN'
        || ($expectedShipmentId !== null && $expectedShipmentId !== (int) $shipment['id'])
        || ($biteship ? $waybill !== null : $waybill !== $shipment['nomor_resi_atau_referensi'])
        || strtoupper((string) $shipment['status_pelacakan_terakhir']) !== 'DELIVERED')
      {
        return 'unconfirmed';
      }

      $cached = json_decode($shipment['riwayat_pelacakan_json'] ?? '[]', true);
      $dates = $biteship ? [$cached['tracking']['updatedAt'] ?? null]
        : array_column(is_array($cached) ? $cached : [], 'date');
      $deliveredAt = null;
      foreach ($dates as $value)
      {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})?$/D', $value))
        {
          continue;
        }
        try
        {
          $parsed = new DateTimeImmutable($value, new DateTimeZone('Asia/Jakarta'));
        }
        catch (\Exception)
        {
          continue;
        }
        if (!DateTimeImmutable::getLastErrors())
        {
          $deliveredAt = max($deliveredAt ?? 0, $parsed->getTimestamp());
        }
      }
      $handoffAt = strtotime(($shipment['waktu_diserahkan_ke_kurir'] ?? '') . ' UTC');
      if ($shipment['waktu_diserahkan_ke_kurir'] === null || $handoffAt === false
        || $deliveredAt === null || $deliveredAt > time())
      {
        return 'unconfirmed';
      }
      if ($deliveredAt < $handoffAt)
      {
        return 'older_waybill';
      }

      $time = gmdate('Y-m-d H:i:s', $deliveredAt);
      $hours = (int) (new SystemParameterStore($connection))->value('P-11')['hours'];
      $this->write("UPDATE pengiriman SET status_pengiriman = 'TERKIRIM', waktu_terkirim = ? WHERE id = ?",
        [$time, $shipment['id']]);
      $this->write("UPDATE pesanan SET status_pesanan = 'TERKIRIM', waktu_terkirim = ?,
        waktu_batas_jendela_komplain = TIMESTAMPADD(HOUR, ?, ?),
        versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?", [$time, $hours, $time, $id]);
      $reason = 'Status terkirim diverifikasi dari sistem kurir.';
      OrderHistory::append($connection, $id, 'T_12', 'DIKIRIM', 'TERKIRIM', $order['status_pembayaran'], 'KURIR', null, $reason);
      $audit(['actorType' => 'KURIR', 'role' => 'GATEWAY', 'action' => 'ORDER_TRACKING_DELIVERED',
        'objectType' => 'pesanan', 'objectId' => (string) $id, 'before' => ['status' => 'DIKIRIM'],
        'after' => ['status' => 'TERKIRIM', 'shipmentId' => (int) $shipment['id']], 'reason' => $reason]);
      return 'recorded';
    });
  }

  private function confirmCod(array $order, array $shipment, array $input, int $actorId): void
  {
    $amount = $input['amount'] ?? null;
    if (!$order['status_adalah_cod'] || $order['status_pembayaran'] !== 'MENUNGGU'
      || !in_array($order['status_pesanan'], ['TERKIRIM', 'SELESAI'], true)
      || ($shipment['status_pengiriman'] ?? '') !== 'TERKIRIM')
    {
      $this->conflict();
    }
    if (!is_int($amount) || $amount !== (int) $order['total_tagihan_rupiah'])
    {
      TaxonomyInput::fail('Nominal setoran harus sama dengan total tagihan COD.');
    }
    $photo = $this->photo($input, $actorId, true);
    $id = (int) $order['id'];
    $this->write("INSERT INTO percobaan_pembayaran_pesanan
      (pesanan_id, metode_pembayaran, nama_penyedia_gateway, id_transaksi_gateway, nominal_tagihan_rupiah,
        nominal_dibayar_terverifikasi_rupiah, status_percobaan, waktu_kedaluwarsa_percobaan, waktu_berhasil_dibayar,
        dikonfirmasi_cod_oleh_akun_id, bukti_setor_cod_kunci_berkas)
      VALUES (?, 'COD', 'COD_INTERNAL', ?, ?, ?, 'BERHASIL', UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, ?)",
      [$id, 'cod:' . $id, $amount, $amount, $actorId, $photo]);
    $this->write("UPDATE pesanan SET status_pembayaran = 'BERHASIL', waktu_pembayaran_terverifikasi = UTC_TIMESTAMP(),
      versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?", [$id]);
  }

  private function requirePaidOrCommittedCod(array $order): void
  {
    $id = (int) $order['id'];
    $cod = (bool) $order['status_adalah_cod'];
    $ledgerType = $cod ? 'KOMIT_COD' : 'PENJUALAN';
    if ((!$cod && $order['status_pembayaran'] !== 'BERHASIL')
      || ($cod && !in_array($order['status_pembayaran'], ['MENUNGGU', 'BERHASIL'], true))
      || ($this->read("SELECT id FROM item_pesanan WHERE pesanan_id = ? AND jenis_produk_snapshot <> 'BUKET_KUSTOM' LIMIT 1", [$id])
        && !$this->read("SELECT id FROM riwayat_perubahan_stok_produk WHERE jenis_referensi = 'PESANAN'
          AND referensi_id = ? AND jenis_mutasi_stok = ? LIMIT 1", [$id, $ledgerType]))
      || (!$this->read("SELECT id FROM item_pesanan WHERE pesanan_id = ? AND jenis_produk_snapshot <> 'BUKET_KUSTOM' LIMIT 1", [$id])
        && !$this->read("SELECT id FROM produksi_buket_pesanan WHERE pesanan_id = ? LIMIT 1", [$id]))
      || $this->read("SELECT id FROM permintaan_pembatalan WHERE pesanan_id = ? AND status_permintaan = 'DIAJUKAN' LIMIT 1", [$id]))
    {
      $this->conflict();
    }
  }

  private function photo(array $input, int $actorId, bool $required): ?string
  {
    return OrderAftercare::photo($this->evidence, $input, $actorId, $required);
  }

  private function shippingPhoto(int $id, ?string $photo, string $type, int $actor): void
  {
    if ($photo !== null)
    {
      $this->write('INSERT INTO foto_pengiriman
        (pengiriman_id, jenis_foto_pengiriman, kunci_penyimpanan_berkas, diunggah_oleh_akun_id) VALUES (?, ?, ?, ?)',
        [$id, $type, $photo, $actor]);
    }
  }

  private function order(string $condition, array $parameters): array
  {
    $order = $this->read("SELECT * FROM pesanan WHERE $condition FOR UPDATE", $parameters);
    if (!$order)
    {
      throw new HttpException(404, 'ORDER_NOT_FOUND', 'Pesanan tidak ditemukan atau tidak dapat diakses.');
    }
    return $order;
  }

  private function requireVersion(array $order, int $version): void
  {
    if ((int) $order['versi_kunci_optimis'] !== $version)
    {
      $this->conflict();
    }
  }

  private function conflict(): never
  {
    throw new HttpException(409, 'ORDER_CONFLICT', 'Pesanan berubah atau belum memenuhi syarat. Perbarui rincian sebelum melanjutkan.');
  }

  private function read(string $sql, array $values): array
  {
    $read = $this->connection->prepare($sql);
    $read->execute($values);
    return $read->fetch(PDO::FETCH_ASSOC) ?: [];
  }

  private function write(string $sql, array $values): void
  {
    $this->connection->prepare($sql)->execute($values);
  }
}
