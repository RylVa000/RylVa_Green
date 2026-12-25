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
  private const CLOSED_SCHEDULE = "(o.status_pesanan IN ('MENUNGGU_PEMBAYARAN', 'SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'PERLU_PENANGANAN')
    AND COALESCE(s.status_pengiriman, 'BELUM_DISERAHKAN') = 'BELUM_DISERAHKAN'
    AND EXISTS (SELECT 1 FROM tanggal_tutup t WHERE t.tanggal_libur = o.tanggal_pengiriman))";
  private const OPEN_COMPLAINT = "EXISTS (SELECT 1 FROM komplain k WHERE k.pesanan_id = o.id AND k.status_komplain <> 'SELESAI')";
  private const OVERDUE_COMPLAINT = 'EXISTS (SELECT 1 FROM komplain k WHERE k.pesanan_id = o.id AND '
    . OrderComplaints::DEADLINE_ESCALATED . ')';

  public function __construct(private readonly PDO $connection, private readonly bool $workflowAvailable = false,
    private readonly ?string $paymentMode = null, private readonly ?string $staffRole = null)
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
        . ', c.status_komplain AS complaint_status, c.jumlah_pengajuan_banding AS complaint_appeals'
        . ' FROM pesanan o' . self::SHIPPING_SELECT
        . ' LEFT JOIN komplain c ON c.id = (SELECT id FROM komplain WHERE pesanan_id = o.id '
        . OrderComplaints::LATEST_TICKET_ORDER . ") WHERE $where
          ORDER BY o.dibuat_pada $direction, o.id $direction LIMIT $size OFFSET $offset", $values);
      $items = $this->items(array_column($orders, 'id'), true);
      $records = array_map(fn (array $row): array => [
        ...$this->summary($row, $items[$row['id']] ?? []),
        'complaintStatus' => OrderComplaints::statusLabel($row['complaint_status'], (int) $row['complaint_appeals']),
      ], $orders);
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

  public function staffPage(array $query, bool $dashboard = false): array
  {
    $conditions = ['1 = 1'];
    $values = [];
    if ($dashboard)
    {
      $conditions[] = "o.status_pesanan IN ('SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'DIKIRIM', 'PERLU_PENANGANAN')";
    }
    $search = $this->search($query);
    $ticketSearch = preg_match('/^KP-[A-Z0-9-]*$/iD', $search) === 1;
    if ($ticketSearch)
    {
      $conditions[] = 'o.id IN (SELECT k.pesanan_id FROM komplain k WHERE k.nomor_tiket_komplain LIKE ?)';
      $values[] = $search . '%';
    }
    elseif ($search !== '')
    {
      $like = $this->contains($search);
      $conditions[] = "(o.nomor_pesanan LIKE ? ESCAPE '!' OR a.nama_lengkap LIKE ? ESCAPE '!')";
      array_push($values, $like, $like);
      if ($dashboard)
      {
        $conditions[count($conditions) - 1] = "(o.nomor_pesanan LIKE ? ESCAPE '!' OR a.nama_lengkap LIKE ? ESCAPE '!'
          OR EXISTS (SELECT 1 FROM item_pesanan i WHERE i.pesanan_id = o.id AND i.nama_produk_snapshot LIKE ? ESCAPE '!'))";
        $values[] = $like;
      }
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
      if ($key === 'stage' && $filter === 'attention')
      {
        $conditions[] = "(o.status_pesanan = 'PERLU_PENANGANAN' OR " . self::OPEN_COMPLAINT . ')';
      }
      elseif (is_string($filter) && isset($options[$filter]))
      {
        $conditions[] = "$column = ?";
        $values[] = $options[$filter];
      }
    }
    if (($query['payment'] ?? '') === 'cod')
    {
      $conditions[] = "o.status_adalah_cod = 1 AND o.status_pembayaran = 'MENUNGGU'";
    }
    $tab = $query['tab'] ?? ($ticketSearch ? 'all' : 'ready');
    $page = $this->number($query['page'] ?? '1');
    $where = implode(' AND ', $conditions);
    $from = ' FROM pesanan o JOIN akun_pengguna a ON a.id = o.akun_pengguna_id' . self::SHIPPING_SELECT;
    $size = $dashboard ? 8 : 5;

    return (new TransactionManager($this->connection))->run(function () use
      ($values, $where, $tab, $from, $page, $size, $today): array
    {
      $counts = array_fill_keys(array_keys(self::ORDER_STAGES), 0);
      foreach ($this->read("SELECT o.status_pesanan, COUNT(*) AS total $from WHERE $where GROUP BY o.status_pesanan", $values) as $row)
      {
        $counts[array_search($row['status_pesanan'], self::ORDER_STAGES, true)] = (int) $row['total'];
      }
      $counts['all'] = array_sum($counts);
      $attention = "(o.status_pesanan = 'PERLU_PENANGANAN' OR " . self::OPEN_COMPLAINT . ' OR ' . self::CLOSED_SCHEDULE . ')';
      $counts['attention'] = (int) $this->read("SELECT COUNT(*) AS total $from WHERE $where AND $attention", $values)[0]['total'];
      if ($tab === 'attention')
      {
        $where .= ' AND ' . $attention;
      }
      elseif (is_string($tab) && isset(self::ORDER_STAGES[$tab]))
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
      $prioritizeEscalations = $tab === 'attention' && $this->staffRole === 'SUPERADMIN' ? 'complaint_overdue DESC, ' : '';
      $orders = $this->read('SELECT ' . self::LIST_COLUMNS . ', ' . self::SHIPPING_COLUMNS . ',
        a.nama_lengkap, o.tanggal_pengiriman, o.slot_pengiriman_kode, sp.nama_tampil_slot, sp.jam_selesai_wib, '
        . self::OPEN_COMPLAINT . ' AS complaint_open, ' . self::OVERDUE_COMPLAINT . ' AS complaint_overdue, '
        . self::CLOSED_SCHEDULE . ' AS schedule_closed'
        . " $from WHERE $where ORDER BY {$prioritizeEscalations}o.tanggal_pengiriman IS NULL, o.tanggal_pengiriman,
          sp.jam_selesai_wib IS NULL, sp.jam_selesai_wib, o.dibuat_pada, o.id LIMIT $size OFFSET $offset", $values);
      $items = $this->items(array_column($orders, 'id'));
      $production = $this->productionForOrders(array_column($orders, 'id'));
      $records = array_map(fn (array $row): array => $this->staffRecord($row, $items[$row['id']] ?? [],
        $production[$row['id']] ?? null), $orders);
      $morning = $this->read("SELECT COUNT(*) AS total, MIN(sp.jam_selesai_wib) AS slot_end
        $from WHERE o.tanggal_pengiriman = ? AND o.slot_pengiriman_kode = 'PAGI'
          AND o.status_pesanan IN ('SIAP_DIPROSES', 'SEDANG_DISIAPKAN')
          AND COALESCE(s.status_pengiriman, 'BELUM_DISERAHKAN') = 'BELUM_DISERAHKAN'", [$today->format('Y-m-d')])[0];
      $overdue = $this->read("SELECT o.nomor_pesanan, o.kode_perlu_penanganan, o.batas_waktu_tindakan_awal_ph,
        COUNT(*) OVER () AS total FROM pesanan o WHERE o.status_pesanan = 'PERLU_PENANGANAN'
          AND o.batas_waktu_tindakan_awal_ph < UTC_TIMESTAMP()
        ORDER BY o.batas_waktu_tindakan_awal_ph, o.id LIMIT 1")[0] ?? null;
      $overdueComplaint = $this->staffRole === 'SUPERADMIN' ? ($this->read(
        "SELECT o.nomor_pesanan, k.nomor_tiket_komplain, COUNT(*) OVER () AS total
        FROM komplain k JOIN pesanan o ON o.id = k.pesanan_id
        WHERE o.status_pesanan = 'TERKIRIM' AND " . OrderComplaints::DEADLINE_ESCALATED
        . ' ORDER BY k.batas_waktu_respons_awal, k.id LIMIT 1'
      )[0] ?? null) : null;
      return ['records' => $records, 'counts' => $counts, 'page' => $page, 'pages' => $pages,
        'total' => $total, 'offset' => $offset, 'serverNow' => gmdate(DATE_ATOM),
        'hasOrders' => (bool) $this->read('SELECT id FROM pesanan LIMIT 1'),
        'morning' => ['count' => (int) $morning['total'],
          'end' => $morning['slot_end'] ? $today->format('Y-m-d') . 'T' . $morning['slot_end'] . '+07:00' : null],
        'overdue' => $overdue === null ? null : ['id' => $overdue['nomor_pesanan'], 'count' => (int) $overdue['total'],
          'deadline' => $this->timestamp($overdue['batas_waktu_tindakan_awal_ph']),
          'code' => str_replace('_', '-', $overdue['kode_perlu_penanganan'] ?? '')],
        'overdueComplaint' => $overdueComplaint === null ? null : [
          'id' => $overdueComplaint['nomor_pesanan'], 'count' => (int) $overdueComplaint['total'],
          'code' => $overdueComplaint['nomor_tiket_komplain'],
        ],
      ];
    });
  }

  public static function resolveCustomerOrderId(PDO $connection, int $owner, mixed $reference): int
  {
    if (self::validOrderNumber($reference))
    {
      $statement = $connection->prepare('SELECT id FROM pesanan WHERE nomor_pesanan = ? AND akun_pengguna_id = ? LIMIT 1');
      $statement->execute([$reference, $owner]);
    }
    elseif (self::validCustomerReference($reference))
    {
      $statement = $connection->prepare('SELECT id FROM pesanan WHERE id = CAST(? AS UNSIGNED) AND akun_pengguna_id = ? LIMIT 1');
      $statement->execute([$reference, $owner]);
    }
    else
    {
      throw new HttpException(404, 'ORDER_NOT_FOUND', 'Pesanan tidak ditemukan atau tidak dapat diakses.');
    }
    $id = $statement->fetchColumn();
    if ($id === false)
    {
      throw new HttpException(404, 'ORDER_NOT_FOUND', 'Pesanan tidak ditemukan atau tidak dapat diakses.');
    }
    return (int) $id;
  }

  public static function validOrderNumber(mixed $reference): bool
  {
    return is_string($reference) && preg_match('/\A[A-Za-z][A-Za-z0-9-]{3,31}\z/', $reference) === 1;
  }

  public function detail(?int $owner, mixed $reference): array
  {
    $staff = $owner === null;
    $byOrderNo = !$staff && self::validOrderNumber($reference);
    if ($staff ? !is_string($reference) || !preg_match('/\A[A-Za-z0-9-]{1,20}\z/', $reference)
      : (!$byOrderNo && !self::validCustomerReference($reference)))
    {
      throw $this->notFound();
    }
    return (new TransactionManager($this->connection))->run(function () use ($owner, $reference, $staff, $byOrderNo): array
    {
      $criteria = $staff
        ? 'o.nomor_pesanan = ?'
        : ($byOrderNo ? 'o.nomor_pesanan = ? AND o.akun_pengguna_id = ?' : 'o.id = CAST(? AS UNSIGNED) AND o.akun_pengguna_id = ?');
      $row = $this->read('SELECT ' . self::LIST_COLUMNS . ', ' . self::SHIPPING_COLUMNS . ',
        o.snapshot_alamat_pengiriman, o.tanggal_pengiriman, o.slot_pengiriman_kode, o.waktu_dikirim,
        o.metode_pembayaran_utama, o.pesan_kartu_ucapan, o.subtotal_produk_rupiah, o.biaya_pengiriman_rupiah,
        o.kode_kurir_pilihan, o.layanan_kurir_pilihan,
        o.status_sebelum_penanganan, o.versi_kunci_optimis, o.mengandung_produk_mudah_layu,
        a.nama_lengkap, s.id AS shipping_id,
        s.nomor_resi_atau_referensi, s.tautan_pelacakan_langsung, s.hasil_inspeksi_paket_kembali, s.kunci_foto_serah_utama,
        sp.nama_tampil_slot, sp.jam_selesai_wib, ' . self::CLOSED_SCHEDULE . ' AS schedule_closed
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
      $complaints = new OrderComplaints($this->connection);
      $ticket = $complaints->ticket((int) $row['id']);
      $ticketStatus = $ticket['status_komplain'] ?? null;
      $complaint = $complaints->display($ticket);
      if ($staff)
      {
        $canActOnComplaint = $row['status_pesanan'] === 'TERKIRIM'
          && ($this->staffRole === 'SUPERADMIN' || !OrderComplaints::requiresSuperAdmin($ticket));
        $shipped = $row['status_pesanan'] === 'DIKIRIM' || ($row['status_pesanan'] === 'PERLU_PENANGANAN'
          && $row['status_sebelum_penanganan'] === 'DIKIRIM' && in_array($row['kode_perlu_penanganan'], ['PH_04', 'PH_07'], true));
        $production = $this->productionForOrders([$row['id']]);
        return [...$this->staffRecord($row, $items, $production[$row['id']] ?? null), 'recipient' => $recipient['name'] ?? '',
          'address' => $recipient['address'] ?? '', 'tracking' => $row['nomor_resi_atau_referensi'],
          'trackingAvailable' => \RylvaGreen\Config\AppConfig::boolean('SHIPPING_TRACKING_ENABLED')
            && ($row['kode_kurir'] === 'BITESHIP_TEST'
              || ($row['nomor_resi_atau_referensi'] && TrackingCourier::code($row['kode_kurir'] ?? '') !== null)),
          'greeting' => $row['pesan_kartu_ucapan'], 'history' => $history,
          'version' => (int) $row['versi_kunci_optimis'], 'perishable' => (bool) $row['mengandung_produk_mudah_layu'],
          'workflowAvailable' => $this->workflowAvailable,
          'biteshipBookingAvailable' => $this->workflowAvailable && BiteshipSandboxBooking::available($row),
          'cancellationRequest' => $cancellation, 'refunds' => $refunds, 'complaint' => $complaint,
          'canRefundComplaint' => $midtrans !== null && !$row['status_adalah_cod']
            && in_array($row['status_pembayaran'], ['BERHASIL', 'DIKEMBALIKAN_SEBAGIAN'], true),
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
            'complaint-review' => $canActOnComplaint && $ticketStatus === 'DIAJUKAN',
            'complaint-decision' => $canActOnComplaint
              && in_array($ticketStatus, ['DIAJUKAN', 'DALAM_TINJAUAN', 'DIESKALASI'], true),
            'complaint-replacement' => $row['status_pesanan'] === 'TERKIRIM' && $ticketStatus === 'DISETUJUI'
              && ($ticket['jenis_resolusi'] ?? null) === 'KIRIM_PENGGANTI_TANPA_BIAYA',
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
      $canComplain = $this->workflowAvailable && $ticket === [] && $complaints->canSubmit($row);
      return [...$this->summary($row, $items), 'subtotalAmount' => (int) $row['subtotal_produk_rupiah'],
        'shippingAmount' => (int) $row['biaya_pengiriman_rupiah'], 'recipient' => $recipient,
        'trackingUrl' => $row['tautan_pelacakan_langsung'], 'trackingNumber' => $row['nomor_resi_atau_referensi'],
        'trackingProvider' => $row['kode_kurir'] === 'BITESHIP_TEST' ? 'biteship' : 'binderbyte',
        'trackingCourier' => TrackingCourier::code($row['kode_kurir'] ?? ''),
        'liveTracking' => \RylvaGreen\Config\AppConfig::boolean('SHIPPING_TRACKING_ENABLED'),
        'handoffPhotoAvailable' => self::validHandoffPhotoKey($row['kunci_foto_serah_utama']),
        'deliveryDate' => $row['tanggal_pengiriman'], 'deliverySlot' => $this->slotLabel($row),
        'scheduleClosed' => (bool) $row['schedule_closed'],
        'paymentMethod' => $row['metode_pembayaran_utama'], 'verifiedPaidAmount' => $amount === null ? null : (int) $amount,
        'invoiceStatus' => $paid ? 'Lunas' : ($unpaidCod ? 'Belum Lunas' : null),
        'greeting' => $row['pesan_kartu_ucapan'], 'history' => $history,
        'cancellationRequest' => $cancellation, 'refunds' => $refunds, 'complaint' => $complaint,
        'complaintForm' => $canComplain ? $complaints->form($row) : null,
        'version' => (int) $row['versi_kunci_optimis'],
        'sandboxPayment' => $midtrans !== null && $this->paymentMode === 'sandbox',
        'paymentMode' => $midtrans === null ? null : $this->paymentMode,
        'canOpenPayment' => $canOpen,
        'paymentUrl' => $canOpen ? PaymentConfirmationAlgorithm::paymentUrl($midtrans['instruksi_pembayaran_json'], $this->paymentMode) : null,
        'allowedActions' => ['confirmReceipt' => $this->workflowAvailable && $row['status_pesanan'] === 'TERKIRIM'
          && ($ticketStatus === null || $ticketStatus === 'SELESAI'),
          'complain' => $canComplain, 'appeal' => $this->workflowAvailable && $row['status_pesanan'] === 'TERKIRIM'
            && strtotime($complaint['appealDeadline'] ?? '') > time(),
          'cancel' => $this->workflowAvailable && $canCancel,
          'requestCancel' => $this->workflowAvailable && !$pendingCancellation
            && in_array($row['status_pesanan'], ['SEDANG_DISIAPKAN', 'DIKIRIM'], true)],
        'snapshotAt' => gmdate(DATE_ATOM), 'serverNow' => gmdate(DATE_ATOM),
      ];
    });
  }

  public function handoffPhotoKey(int $owner, mixed $reference): string
  {
    $id = self::resolveCustomerOrderId($this->connection, $owner, $reference);
    $key = $this->read('SELECT s.kunci_foto_serah_utama FROM pesanan o' . self::SHIPPING_SELECT
      . ' WHERE o.id = ? AND o.akun_pengguna_id = ?', [$id, $owner])[0]['kunci_foto_serah_utama'] ?? null;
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
    foreach ($this->read("SELECT item.id, pesanan_id, sku_snapshot, nama_produk_snapshot, nama_varian_snapshot,
      satuan_jual_snapshot, kuantitas, harga_satuan_final_snapshot, subtotal_baris_rupiah, $imageSql AS image_key,
      c.ringkasan_konfigurasi_json
      FROM item_pesanan item LEFT JOIN konfigurasi_buket_pesanan c ON c.item_pesanan_id = item.id
      WHERE item.pesanan_id IN ($marks) ORDER BY item.id", $ids) as $item)
    {
      $configuration = json_decode($item['ringkasan_konfigurasi_json'] ?? '{}', true);
      $choices = is_array($configuration['choices'] ?? null) ? array_filter($configuration['choices'], 'is_string') : [];
      $base = [];
      foreach ($configuration['baseMaterials'] ?? [] as $material)
      {
        if (isset($material['name'], $material['quantity'], $material['unit']))
        {
          $quantity = rtrim(rtrim(number_format((float) $material['quantity'], 2, ',', ''), '0'), ',');
          $base[] = 'Bahan dasar: ' . $material['name'] . ' ' . $quantity . ' ' . $material['unit'] . ' per buket';
        }
      }
      $choices = [...$base, ...$choices];
      $groups[$item['pesanan_id']][] = ['configuration' => $choices ? implode(' · ', $choices) : null, 'itemId' => (string) $item['id'], 'sku' => $item['sku_snapshot'], 'name' => $item['nama_produk_snapshot'],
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

  private function productionForOrders(array $ids): array
  {
    if (!$ids)
    {
      return [];
    }
    $marks = implode(', ', array_fill(0, count($ids), '?'));
    $production = [];
    foreach ($this->read("SELECT i.pesanan_id, j.id, j.status_produksi_buket
      FROM item_pesanan i LEFT JOIN produksi_buket_pesanan j ON j.item_pesanan_id = i.id
      WHERE i.pesanan_id IN ($marks) AND i.jenis_produk_snapshot = 'BUKET_KUSTOM' ORDER BY i.id", $ids) as $row)
    {
      $id = $row['pesanan_id'];
      $production[$id] ??= ['total' => 0, 'completed' => 0, 'attention' => 0, 'started' => 0, 'jobIds' => []];
      $production[$id]['total']++;
      $status = $row['status_produksi_buket'];
      if ($status === 'SELESAI_DIRANGKAI')
      {
        $production[$id]['completed']++;
      }
      elseif ($status === null || in_array($status, ['TERKENDALA_BAHAN', 'DIBATALKAN'], true))
      {
        $production[$id]['attention']++;
      }
      elseif ($status !== 'MENUNGGU_JADWAL')
      {
        $production[$id]['started']++;
      }
      if ($row['id'] !== null && $status !== 'DIBATALKAN')
      {
        $production[$id]['jobIds'][] = (string) $row['id'];
      }
    }
    return $production;
  }

  private function staffRecord(array $row, array $items, ?array $production = null): array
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
      'caseInfo' => $this->handling($row), 'production' => $production, 'scheduleClosed' => (bool) ($row['schedule_closed'] ?? false),
      'complaintOpen' => (bool) ($row['complaint_open'] ?? false),
      'complaintOverdue' => (bool) ($row['complaint_overdue'] ?? false),
      'shippingCost' => isset($row['biaya_pengiriman_rupiah']) ? (int) $row['biaya_pengiriman_rupiah'] : null,
      'subtotal' => isset($row['subtotal_produk_rupiah']) ? (int) $row['subtotal_produk_rupiah'] : null,
      'items' => array_map(static fn (array $item): array => [...$item, 'price' => $item['amount']], $items),
    ];
  }

  private function handling(array $row): ?array
  {
    $code = $row['kode_perlu_penanganan'];
    if ($code === null)
    {
      return null;
    }
    $paidOrCod = in_array($row['status_pembayaran'] ?? '', ['BERHASIL', 'REFUND_DIPROSES', 'DIKEMBALIKAN_SEBAGIAN', 'DIKEMBALIKAN_PENUH', 'SENGKETA'], true)
      || ((int) ($row['status_adalah_cod'] ?? 0) === 1 && ($row['status_pembayaran'] ?? '') === 'MENUNGGU');
    $superadmin = $this->staffRole === 'SUPERADMIN';
    $orderNo = (string) ($row['nomor_pesanan'] ?? '');

    if (!$paidOrCod && in_array($code, ['PH_01', 'PH_02', 'PH_03', 'PH_06'], true))
    {
      $reconcilePayment = in_array($row['status_pembayaran'] ?? '', ['PERLU_DITINJAU', 'MENUNGGU'], true);
      $description = $reconcilePayment
        ? 'Pembayaran belum terverifikasi lunas. Periksa status transaksi atau ajukan bukti melalui Rekonsiliasi Pembayaran sebelum melanjutkan pemenuhan.'
        : 'Pembayaran berstatus ' . $this->label((string) $row['status_pembayaran']) . ' (belum lunas), sehingga pemenuhan tidak dapat dilanjutkan. Verifikasi bukti bayar di Rekonsiliasi Pembayaran atau kembalikan status melalui Pusat Persetujuan Sensitif (T-19).';
      $action = null;
      if ($superadmin && $orderNo !== '')
      {
        $action = $reconcilePayment
          ? ['actionLabel' => 'Buka Rekonsiliasi Pembayaran', 'actionHref' => '/pages/superadmin/payment-reconciliation.html']
          : ['actionLabel' => 'Pulihkan status di Persetujuan Sensitif', 'actionHref' => '/pages/superadmin/sensitive-approvals.html?source=' . rawurlencode($orderNo)];
      }
      return [
        'code' => str_replace('_', '-', $code),
        'title' => $reconcilePayment ? 'Pembayaran perlu ditinjau' : 'Pembayaran belum terverifikasi lunas',
        'description' => $description,
        'nextAction' => $description,
        'deadline' => $this->timestamp($row['batas_waktu_tindakan_awal_ph']),
        ...($action ?? []),
      ];
    }

    [$title, $description] = match ($code)
    {
      'PH_01' => [
        'Pembayaran berhasil, stok tidak cukup',
        'Tawarkan substitusi produk setara, pemenuhan sebagian dengan refund item, atau refund penuh atas persetujuan pelanggan.',
      ],
      'PH_02' => [
        'Pembayaran terlambat diterima',
        'Verifikasi transaksi melalui Rekonsiliasi Pembayaran; sepakati jadwal pengiriman baru dengan pelanggan atau proses refund penuh.',
      ],
      'PH_03' => [
        'Nominal atau identitas pembayaran tidak cocok',
        'Periksa kecocokan transaksi di Rekonsiliasi Pembayaran. Lanjutkan pemenuhan hanya jika pembayaran sah terverifikasi.',
      ],
      'PH_04' => [
        'Pengiriman terkendala atau paket dikembalikan',
        'Catat penerimaan retur atau inspeksi paket pada tab Purnajual dan koordinasikan pengiriman ulang atau refund.',
      ],
      'PH_05' => [
        'Barang hilang atau rusak di perjalanan',
        'Selesaikan investigasi bersama kurir lalu tindak lanjuti pengiriman pengganti atau refund penuh.',
      ],
      'PH_06' => [
        'Barang tidak tersedia saat disiapkan',
        'Catat penyesuaian selisih stok pada buku besar lalu koordinasikan substitusi, pemenuhan sebagian, atau refund penuh.',
      ],
      'PH_07' => [
        'Permintaan pembatalan setelah dikirim',
        'Tinjau permintaan pembatalan pada tab Purnajual dan hentikan pengiriman bersama kurir bila masih memungkinkan.',
      ],
      default => [
        $this->label($row['status_pesanan']),
        'Tinjau riwayat pesanan dan prasyarat transaksi sebelum melanjutkan pemenuhan.',
      ],
    };

    $extra = [];
    if ($superadmin && in_array($code, ['PH_02', 'PH_03'], true))
    {
      $extra = ['actionLabel' => 'Buka Rekonsiliasi Pembayaran', 'actionHref' => '/pages/superadmin/payment-reconciliation.html'];
    }
    return [
      'code' => str_replace('_', '-', $code),
      'title' => $title,
      'description' => $description,
      'nextAction' => $description,
      'deadline' => $this->timestamp($row['batas_waktu_tindakan_awal_ph']),
      ...$extra,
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
    foreach ($this->read("SELECT waktu_kejadian, nilai_sebelum_json, nilai_sesudah_json FROM vw_log_audit
      WHERE jenis_objek = 'pesanan' AND id_objek = ? AND kode_tindakan = 'ORDER_SCHEDULE_CHANGED' AND hasil_tindakan = 'BERHASIL'
      ORDER BY id DESC LIMIT 100", [(string) $order['id']]) as $event)
    {
      $before = json_decode($event['nilai_sebelum_json'] ?? '{}', true);
      $after = json_decode($event['nilai_sesudah_json'] ?? '{}', true);
      $history[] = ['title' => 'Jadwal pengiriman diperbarui', 'at' => $this->timestamp($event['waktu_kejadian']),
        'isCurrent' => false, 'actor' => 'Toko', 'detail' => DeliveryCalendar::scheduleLabel($before['date'] ?? null, $before['slot'] ?? null)
          . ' → ' . DeliveryCalendar::scheduleLabel($after['date'] ?? null, $after['slot'] ?? null)];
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
    $label = $row['nama_tampil_slot'] ?? ($row['slot_pengiriman_kode'] !== null ? $this->label($row['slot_pengiriman_kode']) : null);
    $address = json_decode($row['snapshot_alamat_pengiriman'] ?? '{}', true);
    $planned = $address['localDelivery']['pickupAt'] ?? null;
    $pickup = is_string($planned) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $planned) : false;
    return $pickup ? $label . ' · Jemput mulai ' . $pickup->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('H:i') . ' WIB' : $label;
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
