<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Http\HttpException;

final class OrderFulfillment
{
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
      if ($action === 'prepare' || $action === 'handoff')
      {
        $this->requirePaidOrCommittedCod($order);
      }
      if ($action === 'prepare')
      {
        $this->write('UPDATE pesanan SET waktu_mulai_disiapkan = UTC_TIMESTAMP() WHERE id = ?', [$id]);
      }
      elseif ($action === 'handoff')
      {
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

  public function complete(int $owner, array $input): string
  {
    TaxonomyInput::fields($input, ['orderId', 'version']);
    $id = TaxonomyInput::id($input['orderId'] ?? null);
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
      $this->write("UPDATE pesanan SET status_pesanan = 'SELESAI', waktu_selesai = UTC_TIMESTAMP(),
        versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?", [$id]);
      $this->write('UPDATE produk p JOIN (SELECT produk_id, SUM(kuantitas) AS quantity FROM item_pesanan
        WHERE pesanan_id = ? GROUP BY produk_id) i ON i.produk_id = p.id
        SET p.jumlah_unit_terjual = p.jumlah_unit_terjual + i.quantity', [$id]);
      $reason = 'Pelanggan mengonfirmasi paket diterima.';
      OrderHistory::append($connection, $id, 'T_13', 'TERKIRIM', 'SELESAI', $order['status_pembayaran'], 'PELANGGAN', $owner, $reason);
      $audit(['actorId' => $owner, 'role' => 'CUSTOMER', 'action' => 'ORDER_RECEIPT_CONFIRMED',
        'objectType' => 'pesanan', 'objectId' => (string) $id, 'after' => ['status' => 'SELESAI'], 'reason' => $reason]);
    });
    return (string) $id;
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
      || !$this->read("SELECT id FROM riwayat_perubahan_stok_produk WHERE jenis_referensi = 'PESANAN'
        AND referensi_id = ? AND jenis_mutasi_stok = ? LIMIT 1", [$id, $ledgerType])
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
