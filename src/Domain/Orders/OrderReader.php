<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Domain\Catalog\PublicCatalogRepository;
use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;

final class OrderReader
{
  private const ORDER_STAGES = [
    'waiting' => 'MENUNGGU_PEMBAYARAN', 'ready' => 'SIAP_DIPROSES', 'preparing' => 'SEDANG_DISIAPKAN',
    'attention' => 'PERLU_PENANGANAN', 'shipping' => 'DIKIRIM', 'delivered' => 'TERKIRIM',
    'cancelled' => 'DIBATALKAN', 'complete' => 'SELESAI',
  ];
  private const PAYMENT_STAGES = [
    'paid' => 'BERHASIL', 'unpaid' => 'MENUNGGU', 'review' => 'PERLU_DITINJAU', 'failed' => 'GAGAL',
    'expired' => 'KEDALUWARSA', 'cancelled' => 'DIBATALKAN', 'refundProcessing' => 'REFUND_DIPROSES',
    'refundedPartial' => 'DIKEMBALIKAN_SEBAGIAN', 'refundedFull' => 'DIKEMBALIKAN_PENUH', 'dispute' => 'SENGKETA',
  ];
  private const SHIPPING_STAGES = [
    'pending' => 'BELUM_DISERAHKAN', 'shipping' => 'DALAM_PENGIRIMAN', 'delivered' => 'TERKIRIM',
    'issue' => 'TERKENDALA', 'returned' => 'DIKEMBALIKAN',
  ];
  private const SLOTS = ['morning' => 'PAGI', 'afternoon' => 'SIANG', 'evening' => 'SORE'];
  private const SHIPPING_SELECT = " LEFT JOIN pengiriman s ON s.id = (
      SELECT latest.id FROM pengiriman latest WHERE latest.pesanan_id = o.id
      ORDER BY latest.nomor_urut_pengiriman DESC, latest.id DESC LIMIT 1
    ) LEFT JOIN slot_pengiriman sp ON sp.kode_slot = o.slot_pengiriman_kode";
  private const LIST_COLUMNS = 'o.id, o.nomor_pesanan, o.status_pesanan, o.status_pembayaran, o.status_adalah_cod,
    o.total_tagihan_rupiah, o.dibuat_pada, o.waktu_batas_pembayaran, o.waktu_batas_jendela_komplain,
    o.kode_perlu_penanganan, o.batas_waktu_tindakan_awal_ph';
  private const SHIPPING_COLUMNS = 's.status_pengiriman, s.kode_kurir, s.nama_layanan_kurir';

  public function __construct(private readonly PDO $connection, private readonly bool $workflowAvailable = false,
    private readonly ?string $paymentMode = null)
  {
  }

  public function customerPage(int $owner, array $query): array
  {
    $search = $this->search($query);
    $conditions = ['o.akun_pengguna_id = ?'];
    $values = [$owner];
    if ($search !== '')
    {
      $like = $this->contains($search);
      $conditions[] = "(o.nomor_pesanan LIKE ? ESCAPE '!' OR EXISTS (
        SELECT 1 FROM item_pesanan i WHERE i.pesanan_id = o.id AND (
          i.nama_produk_snapshot LIKE ? ESCAPE '!' OR i.sku_snapshot LIKE ? ESCAPE '!'
          OR i.nama_varian_snapshot LIKE ? ESCAPE '!'
        )
      ))";
      array_push($values, $like, $like, $like, $like);
    }
    $status = $query['status'] ?? 'all';
    if ($status === 'processing')
    {
      $conditions[] = "o.status_pesanan IN ('SIAP_DIPROSES', 'SEDANG_DISIAPKAN')";
    }
    elseif (in_array($status, array_map($this->label(...), self::ORDER_STAGES), true))
    {
      $conditions[] = 'o.status_pesanan = ?';
      $values[] = str_replace(' ', '_', strtoupper($status));
    }
    $dateFrom = $this->dateFilter($query['dateFrom'] ?? '');
    $dateTo = $this->dateFilter($query['dateTo'] ?? '');
    if ($dateFrom !== null)
    {
      $conditions[] = 'o.dibuat_pada >= ?';
      $values[] = $this->utc($dateFrom);
    }
    if ($dateTo !== null)
    {
      $conditions[] = 'o.dibuat_pada < ?';
      $values[] = $this->utc($dateTo->modify('+1 day'));
    }
    if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Rentang tanggal pesanan tidak valid.');
    }
    $where = implode(' AND ', $conditions);
    $cursor = $this->number($query['cursor'] ?? '1');
    $direction = ($query['sort'] ?? '') === 'oldest' ? 'ASC' : 'DESC';
    $size = 5;

    return (new TransactionManager($this->connection))->run(function () use
      ($owner, $search, $values, $where, $cursor, $direction, $size): array
    {
      $total = (int) $this->read("SELECT COUNT(*) AS total FROM pesanan o WHERE $where", $values)[0]['total'];
      $ownTotal = (int) $this->read('SELECT COUNT(*) AS total FROM pesanan WHERE akun_pengguna_id = ?', [$owner])[0]['total'];
      $pages = max(1, (int) ceil($total / $size));
      $page = min($cursor, $pages);
      $offset = ($page - 1) * $size;
      $orders = $this->read('SELECT ' . self::LIST_COLUMNS . ', ' . self::SHIPPING_COLUMNS
        . ' FROM pesanan o' . self::SHIPPING_SELECT . " WHERE $where
          ORDER BY o.dibuat_pada $direction, o.id $direction LIMIT $size OFFSET $offset", $values);
      $items = $this->items(array_column($orders, 'id'), true);
      $records = array_map(fn (array $row): array => $this->summary($row, $items[$row['id']] ?? []), $orders);
      $now = gmdate(DATE_ATOM);
      return ['records' => $records, 'totalCount' => $total, 'ownOrderCount' => $ownTotal, 'query' => ['q' => $search],
        'serverNow' => $now, 'snapshotAt' => $now, 'pagination' => [
          'nextCursor' => $page < $pages ? (string) ($page + 1) : '',
          'previousCursor' => $page > 2 ? (string) ($page - 1) : '',
          'hasPrevious' => $page > 1, 'startIndex' => $offset, 'pageSize' => $size,
        ],
      ];
    });
  }

  public function staffPage(array $query): array
  {
    $conditions = ['1 = 1'];
    $values = [];
    $search = $this->search($query);
    if ($search !== '')
    {
      $like = $this->contains($search);
      $conditions[] = "(o.nomor_pesanan LIKE ? ESCAPE '!' OR a.nama_lengkap LIKE ? ESCAPE '!')";
      array_push($values, $like, $like);
    }
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Jakarta'));
    if (in_array($query['day'] ?? '', ['today', 'tomorrow'], true))
    {
      $conditions[] = 'o.tanggal_pengiriman = ?';
      $values[] = (($query['day'] === 'today') ? $today : $today->modify('+1 day'))->format('Y-m-d');
    }
    foreach ([
      ['stage', 'o.status_pesanan', self::ORDER_STAGES], ['slot', 'o.slot_pengiriman_kode', self::SLOTS],
      ['payment', 'o.status_pembayaran', self::PAYMENT_STAGES], ['shipping', "COALESCE(s.status_pengiriman, 'BELUM_DISERAHKAN')", self::SHIPPING_STAGES],
    ] as [$key, $column, $options])
    {
      $filter = $query[$key] ?? '';
      if (is_string($filter) && isset($options[$filter]))
      {
        $conditions[] = "$column = ?";
        $values[] = $options[$filter];
      }
    }
    if (($query['payment'] ?? '') === 'cod')
    {
      $conditions[] = "o.status_adalah_cod = 1 AND o.status_pembayaran = 'MENUNGGU'";
    }
    $tab = $query['tab'] ?? 'ready';
    $page = $this->number($query['page'] ?? '1');
    $where = implode(' AND ', $conditions);
    $from = ' FROM pesanan o JOIN akun_pengguna a ON a.id = o.akun_pengguna_id' . self::SHIPPING_SELECT;
    $size = 5;

    return (new TransactionManager($this->connection))->run(function () use
      ($values, $where, $tab, $from, $page, $size, $today): array
    {
      $counts = array_fill_keys(array_keys(self::ORDER_STAGES), 0);
      foreach ($this->read("SELECT o.status_pesanan, COUNT(*) AS total $from WHERE $where GROUP BY o.status_pesanan", $values) as $row)
      {
        $counts[array_search($row['status_pesanan'], self::ORDER_STAGES, true)] = (int) $row['total'];
      }
      $counts['all'] = array_sum($counts);
      if (is_string($tab) && isset(self::ORDER_STAGES[$tab]))
      {
        $where .= ' AND o.status_pesanan = ?';
        $values[] = self::ORDER_STAGES[$tab];
      }
      else
      {
        $tab = 'all';
      }
      $total = $counts[$tab];
      $pages = max(1, (int) ceil($total / $size));
      $page = min($page, $pages);
      $offset = ($page - 1) * $size;
      $orders = $this->read('SELECT ' . self::LIST_COLUMNS . ', ' . self::SHIPPING_COLUMNS . ',
        a.nama_lengkap, o.tanggal_pengiriman, o.slot_pengiriman_kode, sp.nama_tampil_slot, sp.jam_selesai_wib'
        . " $from WHERE $where ORDER BY o.tanggal_pengiriman IS NULL, o.tanggal_pengiriman,
          sp.jam_selesai_wib IS NULL, sp.jam_selesai_wib, o.dibuat_pada, o.id LIMIT $size OFFSET $offset", $values);
      $items = $this->items(array_column($orders, 'id'));
      $records = array_map(fn (array $row): array => $this->staffRecord($row, $items[$row['id']] ?? []), $orders);
      $morning = $this->read("SELECT COUNT(*) AS total, MIN(sp.jam_selesai_wib) AS slot_end
        $from WHERE o.tanggal_pengiriman = ? AND o.slot_pengiriman_kode = 'PAGI'
          AND o.status_pesanan IN ('SIAP_DIPROSES', 'SEDANG_DISIAPKAN')
          AND COALESCE(s.status_pengiriman, 'BELUM_DISERAHKAN') = 'BELUM_DISERAHKAN'", [$today->format('Y-m-d')])[0];
      $overdue = $this->read("SELECT o.nomor_pesanan, o.kode_perlu_penanganan, o.batas_waktu_tindakan_awal_ph,
        COUNT(*) OVER () AS total FROM pesanan o WHERE o.status_pesanan = 'PERLU_PENANGANAN'
          AND o.batas_waktu_tindakan_awal_ph < UTC_TIMESTAMP()
        ORDER BY o.batas_waktu_tindakan_awal_ph, o.id LIMIT 1")[0] ?? null;
      return ['records' => $records, 'counts' => $counts, 'page' => $page, 'pages' => $pages,
        'total' => $total, 'offset' => $offset, 'serverNow' => gmdate(DATE_ATOM),
        'hasOrders' => (bool) $this->read('SELECT id FROM pesanan LIMIT 1'),
        'morning' => ['count' => (int) $morning['total'],
          'end' => $morning['slot_end'] ? $today->format('Y-m-d') . 'T' . $morning['slot_end'] . '+07:00' : null],
        'overdue' => $overdue === null ? null : ['id' => $overdue['nomor_pesanan'], 'count' => (int) $overdue['total'],
          'deadline' => $this->timestamp($overdue['batas_waktu_tindakan_awal_ph']),
          'code' => str_replace('_', '-', $overdue['kode_perlu_penanganan'] ?? '')],
      ];
    });
  }

  public function detail(?int $owner, mixed $reference): array
  {
    $staff = $owner === null;
    if ($staff ? !is_string($reference) || !preg_match('/\A[A-Za-z0-9-]{1,20}\z/', $reference)
      : !self::validCustomerReference($reference))
    {
      throw $this->notFound();
    }
    return (new TransactionManager($this->connection))->run(function () use ($owner, $reference, $staff): array
    {
      $criteria = $staff ? 'o.nomor_pesanan = ?' : 'o.id = CAST(? AS UNSIGNED) AND o.akun_pengguna_id = ?';
      $row = $this->read('SELECT ' . self::LIST_COLUMNS . ', ' . self::SHIPPING_COLUMNS . ',
        o.snapshot_alamat_pengiriman, o.tanggal_pengiriman, o.slot_pengiriman_kode, o.waktu_dikirim,
        o.metode_pembayaran_utama, o.pesan_kartu_ucapan, o.subtotal_produk_rupiah, o.biaya_pengiriman_rupiah,
        o.kode_kurir_pilihan, o.layanan_kurir_pilihan,
        o.status_sebelum_penanganan, o.versi_kunci_optimis, o.mengandung_produk_mudah_layu,
        a.nama_lengkap, s.id AS shipping_id,
        s.nomor_resi_atau_referensi, s.tautan_pelacakan_langsung, s.hasil_inspeksi_paket_kembali, s.kunci_foto_serah_utama,
        sp.nama_tampil_slot, sp.jam_selesai_wib
        FROM pesanan o JOIN akun_pengguna a ON a.id = o.akun_pengguna_id' . self::SHIPPING_SELECT . " WHERE $criteria",
        $staff ? [$reference] : [$reference, $owner])[0] ?? null;
      if ($row === null)
      {
        throw $this->notFound();
      }
      $items = $this->items([$row['id']], true)[$row['id']] ?? [];
      $recipient = $this->recipient($row['snapshot_alamat_pengiriman']);
      $history = $this->history($row, $staff);
      $request = $this->read('SELECT status_permintaan, alasan_pengajuan, alasan_keputusan FROM permintaan_pembatalan
        WHERE pesanan_id = ? ORDER BY id DESC LIMIT 1', [$row['id']])[0] ?? null;
      $cancellation = $request === null ? null : ['status' => $this->label($request['status_permintaan']),
        'reason' => $request['alasan_pengajuan'], 'decision' => $request['alasan_keputusan']];
      $pendingCancellation = ($request['status_permintaan'] ?? '') === 'DIAJUKAN';
      $refunds = array_map(fn (array $refund): array => ['status' => $this->label($refund['status_refund']),
        'amount' => (int) $refund['total_nominal_refund_rupiah'], 'reason' => $refund['dasar_atau_alasan_keputusan'],
        'approvedAt' => $this->timestamp($refund['waktu_disetujui'])],
        $this->read('SELECT status_refund, total_nominal_refund_rupiah, dasar_atau_alasan_keputusan, waktu_disetujui
          FROM pengembalian_dana WHERE pesanan_id = ? ORDER BY id DESC', [$row['id']]));
      $midtrans = $this->paymentMode === null ? null : $this->read('SELECT instruksi_pembayaran_json
        FROM percobaan_pembayaran_pesanan WHERE pesanan_id = ? AND nama_penyedia_gateway = ? LIMIT 1',
        [$row['id'], VendorPaymentGatewayAdapter::providerForMode($this->paymentMode)])[0] ?? null;
      $canCancel = !$pendingCancellation && ($row['status_pesanan'] === 'SIAP_DIPROSES'
        || ($midtrans !== null && $row['status_pesanan'] === 'MENUNGGU_PEMBAYARAN'));
      if ($staff)
      {
        $shipped = $row['status_pesanan'] === 'DIKIRIM' || ($row['status_pesanan'] === 'PERLU_PENANGANAN'
          && $row['status_sebelum_penanganan'] === 'DIKIRIM' && in_array($row['kode_perlu_penanganan'], ['PH_04', 'PH_07'], true));
        return [...$this->staffRecord($row, $items), 'recipient' => $recipient['name'] ?? '',
          'address' => $recipient['address'] ?? '', 'tracking' => $row['nomor_resi_atau_referensi'],
          'greeting' => $row['pesan_kartu_ucapan'], 'history' => $history,
          'version' => (int) $row['versi_kunci_optimis'], 'perishable' => (bool) $row['mengandung_produk_mudah_layu'],
          'workflowAvailable' => $this->workflowAvailable,
          'biteshipBookingAvailable' => $this->workflowAvailable && BiteshipSandboxBooking::available($row),
          'cancellationRequest' => $cancellation, 'refunds' => $refunds,
          'returnInspection' => $row['hasil_inspeksi_paket_kembali'] === null ? null : $this->label($row['hasil_inspeksi_paket_kembali']),
          'aftercare' => $this->workflowAvailable ? [
            'cancel' => $canCancel,
            'approve-cancel' => $pendingCancellation && $row['status_pesanan'] === 'SEDANG_DISIAPKAN' && !$row['mengandung_produk_mudah_layu'],
            'decline-cancel' => $pendingCancellation && $row['status_pengiriman'] !== 'DIKEMBALIKAN',
            'return-received' => $shipped && in_array($row['status_pengiriman'], ['DALAM_PENGIRIMAN', 'TERKENDALA'], true),
            'return-saleable' => $shipped && $row['hasil_inspeksi_paket_kembali'] === 'BELUM_DIPERIKSA' && !$row['mengandung_produk_mudah_layu'],
            'return-damaged' => $shipped && $row['hasil_inspeksi_paket_kembali'] === 'BELUM_DIPERIKSA',
            'approve-refund' => in_array('Diajukan', array_column($refunds, 'status'), true),
            'decline-refund' => in_array('Diajukan', array_column($refunds, 'status'), true),
            'check-refund' => $midtrans !== null && array_intersect(['Disetujui', 'Diproses'], array_column($refunds, 'status')) !== [],
          ] : [],
          'previousStatus' => $row['status_sebelum_penanganan'] === null ? null : $this->label($row['status_sebelum_penanganan']),
          'serverNow' => gmdate(DATE_ATOM),
        ];
      }
      $amount = $this->read("SELECT SUM(nominal_dibayar_terverifikasi_rupiah) AS amount
        FROM percobaan_pembayaran_pesanan WHERE pesanan_id = ? AND status_percobaan = 'BERHASIL'", [$row['id']])[0]['amount'];
      $canOpen = $midtrans !== null && $row['status_pesanan'] === 'MENUNGGU_PEMBAYARAN'
        && strtotime($row['waktu_batas_pembayaran'] . ' UTC') > time();
      $paid = $row['status_pembayaran'] === 'BERHASIL' && $amount !== null
        && (int) $amount >= (int) $row['total_tagihan_rupiah'];
      $unpaidCod = (bool) $row['status_adalah_cod'] && $row['status_pembayaran'] === 'MENUNGGU'
        && in_array($row['status_pesanan'], ['SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'DIKIRIM', 'TERKIRIM', 'SELESAI'], true);
      return [...$this->summary($row, $items), 'subtotalAmount' => (int) $row['subtotal_produk_rupiah'],
        'shippingAmount' => (int) $row['biaya_pengiriman_rupiah'], 'recipient' => $recipient,
        'trackingUrl' => $row['tautan_pelacakan_langsung'], 'trackingNumber' => $row['nomor_resi_atau_referensi'],
        'trackingCourier' => TrackingCourier::code($row['kode_kurir'] ?? ''),
        'liveTracking' => \RylvaGreen\Config\AppConfig::boolean('SHIPPING_TRACKING_ENABLED'),
        'handoffPhotoAvailable' => self::validHandoffPhotoKey($row['kunci_foto_serah_utama']),
        'deliveryDate' => $row['tanggal_pengiriman'], 'deliverySlot' => $this->slotLabel($row),
        'paymentMethod' => $row['metode_pembayaran_utama'], 'verifiedPaidAmount' => $amount === null ? null : (int) $amount,
        'invoiceStatus' => $paid ? 'Lunas' : ($unpaidCod ? 'Belum Lunas' : null),
        'greeting' => $row['pesan_kartu_ucapan'], 'history' => $history,
        'cancellationRequest' => $cancellation, 'refunds' => $refunds,
        'version' => (int) $row['versi_kunci_optimis'],
        'sandboxPayment' => $midtrans !== null && $this->paymentMode === 'sandbox',
        'paymentMode' => $midtrans === null ? null : $this->paymentMode,
        'canOpenPayment' => $canOpen,
        'paymentUrl' => $canOpen ? PaymentConfirmationAlgorithm::paymentUrl($midtrans['instruksi_pembayaran_json'], $this->paymentMode) : null,
        'allowedActions' => ['confirmReceipt' => $this->workflowAvailable && $row['status_pesanan'] === 'TERKIRIM'
          && !$this->read("SELECT id FROM komplain WHERE pesanan_id = ? AND status_komplain <> 'SELESAI' LIMIT 1", [$row['id']]),
          'cancel' => $this->workflowAvailable && $canCancel,
          'requestCancel' => $this->workflowAvailable && !$pendingCancellation
            && in_array($row['status_pesanan'], ['SEDANG_DISIAPKAN', 'DIKIRIM'], true)],
        'snapshotAt' => gmdate(DATE_ATOM), 'serverNow' => gmdate(DATE_ATOM),
      ];
    });
  }

  public function handoffPhotoKey(int $owner, mixed $reference): string
  {
    if (!self::validCustomerReference($reference))
    {
      throw $this->notFound();
    }
    $key = $this->read('SELECT s.kunci_foto_serah_utama FROM pesanan o' . self::SHIPPING_SELECT
      . ' WHERE o.id = CAST(? AS UNSIGNED) AND o.akun_pengguna_id = ?', [$reference, $owner])[0]['kunci_foto_serah_utama'] ?? null;
    if (!self::validHandoffPhotoKey($key))
    {
      throw new HttpException(404, 'IMAGE_NOT_FOUND', 'Foto bukti penyerahan tidak tersedia.');
    }
    return $key;
  }

  private static function validCustomerReference(mixed $reference): bool
  {
    return is_string($reference) && preg_match('/\A[1-9][0-9]{0,19}\z/', $reference)
      && (strlen($reference) < 20 || strcmp($reference, '18446744073709551615') <= 0);
  }

  private static function validHandoffPhotoKey(mixed $key): bool
  {
    return is_string($key) && preg_match('/\A[a-f0-9]{48}\.webp\z/', $key);
  }

  private function read(string $sql, array $values = []): array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }

  private function items(array $ids, bool $includeImages = false): array
  {
    if ($ids === [])
    {
      return [];
    }
    $marks = implode(', ', array_fill(0, count($ids), '?'));
    $groups = [];
    $imageSql = $includeImages ? PublicCatalogRepository::skuImageSql('item.produk_id', 'item.varian_produk_id') : 'NULL';
    foreach ($this->read("SELECT pesanan_id, sku_snapshot, nama_produk_snapshot, nama_varian_snapshot,
      satuan_jual_snapshot, kuantitas, harga_satuan_final_snapshot, subtotal_baris_rupiah, $imageSql AS image_key
      FROM item_pesanan item WHERE pesanan_id IN ($marks) ORDER BY item.id", $ids) as $item)
    {
      $groups[$item['pesanan_id']][] = ['sku' => $item['sku_snapshot'], 'name' => $item['nama_produk_snapshot'],
        'variant' => $item['nama_varian_snapshot'] ?: 'Varian utama', 'unit' => strtolower($item['satuan_jual_snapshot']),
        'quantity' => (int) $item['kuantitas'], 'amount' => (int) $item['harga_satuan_final_snapshot'],
        'lineTotal' => (int) $item['subtotal_baris_rupiah'],
        'image' => $item['image_key'] === null ? null : '/catalog/image?key=' . rawurlencode($item['image_key']),
      ];
    }
    return $groups;
  }

  private function summary(array $row, array $items): array
  {
    return ['orderId' => (string) $row['id'], 'orderNo' => $row['nomor_pesanan'],
      'orderStatus' => $this->label($row['status_pesanan']), 'paymentStatus' => $this->label($row['status_pembayaran']),
      'shippingStatus' => $this->label($row['status_pengiriman'] ?? 'BELUM_DISERAHKAN'),
      'isCod' => (bool) $row['status_adalah_cod'], 'courierName' => $this->courier($row),
      'createdAt' => $this->timestamp($row['dibuat_pada']), 'expiresAt' => $this->timestamp($row['waktu_batas_pembayaran']),
      'complaintDeadline' => $this->timestamp($row['waktu_batas_jendela_komplain']),
      'totalAmount' => (int) $row['total_tagihan_rupiah'], 'items' => $items, 'allowedActions' => (object) [],
    ];
  }

  private function staffRecord(array $row, array $items): array
  {
    return ['id' => $row['nomor_pesanan'], 'customer' => $row['nama_lengkap'],
      'status' => array_search($row['status_pesanan'], self::ORDER_STAGES, true),
      'payment' => array_search($row['status_pembayaran'], self::PAYMENT_STAGES, true),
      'shipping' => array_search($row['status_pengiriman'] ?? 'BELUM_DISERAHKAN', self::SHIPPING_STAGES, true),
      'method' => $row['status_adalah_cod'] ? 'COD' : 'Online', 'courier' => $this->courier($row),
      'deliveryDay' => $row['tanggal_pengiriman'],
      'slot' => array_search($row['slot_pengiriman_kode'], self::SLOTS, true) ?: null,
      'slotLabel' => $this->slotLabel($row),
      'slotEnd' => $row['tanggal_pengiriman'] && $row['jam_selesai_wib']
        ? $row['tanggal_pengiriman'] . 'T' . $row['jam_selesai_wib'] . '+07:00' : null,
      'createdAt' => $this->timestamp($row['dibuat_pada']), 'total' => (int) $row['total_tagihan_rupiah'],
      'caseInfo' => $this->handling($row),
      'shippingCost' => isset($row['biaya_pengiriman_rupiah']) ? (int) $row['biaya_pengiriman_rupiah'] : null,
      'subtotal' => isset($row['subtotal_produk_rupiah']) ? (int) $row['subtotal_produk_rupiah'] : null,
      'items' => array_map(static fn (array $item): array => [...$item, 'price' => $item['amount']], $items),
    ];
  }

  private function handling(array $row): ?array
  {
    if ($row['kode_perlu_penanganan'] === null)
    {
      return null;
    }
    return ['code' => str_replace('_', '-', $row['kode_perlu_penanganan']),
      'title' => $this->label($row['status_pesanan']),
      'deadline' => $this->timestamp($row['batas_waktu_tindakan_awal_ph']),
    ];
  }

  private function history(array $order, bool $staff): array
  {
    $history = [];
    $currentRecorded = false;
    foreach ($this->read('SELECT status_pesanan_tujuan, alasan_transisi, jenis_pelaku, dibuat_pada
      FROM riwayat_status_pesanan WHERE pesanan_id = ? ORDER BY dibuat_pada DESC, id DESC LIMIT 100', [$order['id']]) as $row)
    {
      $isCurrent = !$currentRecorded && $row['status_pesanan_tujuan'] === $order['status_pesanan'];
      $currentRecorded = $currentRecorded || $isCurrent;
      $history[] = ['title' => $this->label($row['status_pesanan_tujuan']), 'at' => $this->timestamp($row['dibuat_pada']),
        'isCurrent' => $isCurrent,
        'actor' => $this->label($row['jenis_pelaku']), 'detail' => $staff ? $row['alasan_transisi'] : '',
      ];
    }
    if ($order['waktu_dikirim'] !== null)
    {
      $history[] = ['title' => 'Diserahkan ke kurir', 'at' => $this->timestamp($order['waktu_dikirim']),
        'isCurrent' => false, 'actor' => 'Toko', 'detail' => ''];
    }
    if ($order['shipping_id'] !== null)
    {
      foreach ($this->read('SELECT deskripsi_peristiwa, waktu_peristiwa_kurir FROM peristiwa_pengiriman
        WHERE pengiriman_id = ? ORDER BY waktu_peristiwa_kurir DESC, id DESC LIMIT 100', [$order['shipping_id']]) as $row)
      {
        $history[] = ['title' => 'Pembaruan pengiriman', 'at' => $this->timestamp($row['waktu_peristiwa_kurir']),
          'isCurrent' => false, 'actor' => 'Pengiriman', 'detail' => $row['deskripsi_peristiwa']];
      }
    }
    $history[] = ['title' => 'Pesanan dibuat', 'at' => $this->timestamp($order['dibuat_pada']),
      'isCurrent' => !$currentRecorded && $history === [], 'actor' => 'Pelanggan', 'detail' => ''];
    usort($history, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
    return $history;
  }

  private function recipient(string $json): ?array
  {
    $address = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($address))
    {
      return null;
    }
    $parts = array_intersect_key($address, array_flip(['street', 'village', 'district', 'city', 'province', 'postcode']));
    return ['name' => $address['recipient'] ?? '', 'phone' => $address['recipientPhone'] ?? '',
      'address' => implode(', ', array_filter($parts, static fn ($value): bool => is_string($value) && $value !== '')),
    ];
  }

  private function slotLabel(array $row): ?string
  {
    return $row['nama_tampil_slot'] ?? ($row['slot_pengiriman_kode'] !== null ? $this->label($row['slot_pengiriman_kode']) : null);
  }

  private function courier(array $row): ?string
  {
    return match ($row['kode_kurir'])
    {
      'SIMULASI' => 'Kurir simulasi · ' . $row['nama_layanan_kurir'],
      'BITESHIP_TEST' => $row['nama_layanan_kurir'] . ' · Biteship Sandbox',
      default => $row['nama_layanan_kurir'],
    };
  }

  private function label(string $code): string
  {
    return ucwords(str_replace('_', ' ', strtolower($code)));
  }

  private function timestamp(?string $value): ?string
  {
    return $value === null ? null : str_replace(' ', 'T', $value) . 'Z';
  }

  private function utc(DateTimeImmutable $value): string
  {
    return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
  }

  private function dateFilter(mixed $value): ?DateTimeImmutable
  {
    if ($value === '')
    {
      return null;
    }
    $date = is_string($value) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)
      ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Jakarta')) : false;
    if (!$date || $date->format('Y-m-d') !== $value)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Tanggal pencarian pesanan tidak valid.');
    }
    return $date;
  }

  private function search(array $query): string
  {
    $value = $query['q'] ?? '';
    if (!is_string($value) || mb_strlen($value) > 100)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Pencarian pesanan maksimal 100 karakter.');
    }
    return trim($value);
  }

  private function contains(string $search): string
  {
    return '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
  }

  private function number(mixed $value): int
  {
    return is_string($value) && preg_match('/\A[1-9][0-9]{0,8}\z/', $value) ? (int) $value : 1;
  }

  private function notFound(): HttpException
  {
    return new HttpException(404, 'ORDER_NOT_FOUND', 'Pesanan tidak ditemukan atau tidak dapat diakses.');
  }
}
