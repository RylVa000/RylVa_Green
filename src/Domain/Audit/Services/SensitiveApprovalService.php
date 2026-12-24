<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Audit\Services;

use PDO;
use RylvaGreen\Domain\Accounts\Services\SuperAdminRecoveryService;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\CatalogStockMovements;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Notifications\NotificationEvents;
use RylvaGreen\Domain\Payments\Services\ManualPaymentEvidence;
use RylvaGreen\Domain\Payments\Services\MidtransRefundService;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Domain\Stock\Services\MaterialInventoryRepository;
use RylvaGreen\Domain\Stock\Services\MaterialInventoryService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Security\PasswordHasher;

/**
 * Pusat agregasi dan orkestrasi persetujuan sensitif SuperAdmin (D-18, 8.9, 10.3, 11, 13.2, 13.5).
 * Membaca antrean nyata dari pengembalian_dana dan persetujuan_operasi_sensitif, lalu mendelegasikan
 * keputusan langsung ke layanan domain otoritatif masing-masing tanpa menduplikasi data atau audit.
 */
final class SensitiveApprovalService
{
  private const PAGE_SIZE = 5;
  private const EXPIRY_HOURS = 24;
  private const VALID_FILTERS = ['all', 'pending', 'reviewable', 'own', 'approved', 'rejected', 'expired'];
  private const VALID_TYPES = [
    'all',
    'refund',
    'product-stock',
    'material-stock',
    'reconciliation',
    'mfa-recovery',
    'terminal-correction',
    'emergency',
  ];
  private const TYPE_LABELS = [
    'refund' => 'Refund',
    'product-stock' => 'Stok produk',
    'material-stock' => 'Bahan produksi',
    'reconciliation' => 'Rekonsiliasi',
    'mfa-recovery' => 'Pemulihan MFA',
    'terminal-correction' => 'Koreksi status akhir',
    'emergency' => 'Prosedur darurat',
  ];
  private const STATUS_LABELS = [
    'pending' => 'Menunggu keputusan',
    'approved' => 'Disetujui',
    'rejected' => 'Ditolak',
    'expired' => 'Kedaluwarsa',
  ];
  private const ORDER_STATUS_LABELS = [
    'MENUNGGU_PEMBAYARAN' => 'Menunggu Pembayaran',
    'SIAP_DIPROSES' => 'Siap Diproses',
    'SEDANG_DISIAPKAN' => 'Sedang Disiapkan',
    'DIKIRIM' => 'Dikirim',
    'TERKIRIM' => 'Terkirim',
    'SELESAI' => 'Selesai',
    'DIBATALKAN' => 'Dibatalkan',
    'PERLU_PENANGANAN' => 'Perlu Penanganan',
  ];
  private const PAYMENT_STATUS_LABELS = [
    'MENUNGGU' => 'Menunggu',
    'BERHASIL' => 'Berhasil',
    'PERLU_DITINJAU' => 'Perlu Ditinjau',
    'GAGAL' => 'Gagal',
    'KEDALUWARSA' => 'Kedaluwarsa',
    'DIBATALKAN' => 'Dibatalkan',
    'REFUND_DIPROSES' => 'Refund Diproses',
    'DIKEMBALIKAN_SEBAGIAN' => 'Dikembalikan Sebagian',
    'DIKEMBALIKAN_PENUH' => 'Dikembalikan Penuh',
    'SENGKETA' => 'Sengketa',
  ];
  private const SHIPPING_STATUS_LABELS = [
    'BELUM_DISERAHKAN' => 'Belum Diserahkan',
    'DALAM_PENGIRIMAN' => 'Dalam Pengiriman',
    'TERKENDALA' => 'Terkendala',
    'TERKIRIM' => 'Terkirim',
    'DIKEMBALIKAN' => 'Dikembalikan',
  ];
  private const REFUND_CAUSE_LABELS = [
    'BATAL_SIAP_DIPROSES' => 'Pembatalan di Siap Diproses',
    'BATAL_DISETUJUI' => 'Pembatalan disetujui toko',
    'BATAL_TOKO' => 'Pembatalan oleh toko',
    'PH_PENUH' => 'Penanganan kasus (refund penuh)',
    'PH_SEBAGIAN' => 'Penanganan kasus (refund sebagian)',
    'PH_TIMEOUT' => 'Batas waktu penanganan berakhir',
    'PEMBAYARAN_GANDA' => 'Pembayaran ganda',
    'KELEBIHAN_BAYAR' => 'Kelebihan pembayaran',
    'HILANG_RUSAK' => 'Barang hilang atau rusak',
    'KOMPLAIN' => 'Resolusi komplain pelanggan',
    'RETUR_LAYAK' => 'Retur produk layak jual',
    'PEMBAYARAN_TERLAMBAT' => 'Pembayaran terlambat',
  ];
  private const REFUND_STATUS_LABELS = [
    'DIAJUKAN' => 'Diajukan',
    'DITOLAK' => 'Ditolak',
    'DISETUJUI' => 'Disetujui (menunggu proses gateway)',
    'DIPROSES' => 'Sedang diproses gateway',
    'BERHASIL' => 'Berhasil dicairkan',
    'GAGAL' => 'Gagal diproses (antrean manual)',
  ];
  private const PAID_PAYMENT_STATUSES = [
    'BERHASIL',
    'REFUND_DIPROSES',
    'DIKEMBALIKAN_SEBAGIAN',
    'DIKEMBALIKAN_PENUH',
    'SENGKETA',
  ];

  public function __construct(private readonly PDO $connection)
  {
  }

  public function list(array $actor, array $query): array
  {
    $this->requireSuperAdmin($actor);
    $search = TaxonomyInput::text($query, 'q', 0, 120);
    $filter = is_string($query['filter'] ?? null) && in_array($query['filter'], self::VALID_FILTERS, true)
      ? $query['filter'] : 'all';
    $category = is_string($query['category'] ?? null) && in_array($query['category'], self::VALID_TYPES, true)
      ? $query['category'] : 'all';
    $sort = ($query['sort'] ?? '') === 'attention' ? 'attention' : 'newest';
    $page = $this->positiveInt($query['page'] ?? '1', 1);

    $thresholds = $this->thresholds();
    $records = $this->collectAll($actor, $thresholds);

    $summary = [
      'pending' => 0,
      'reviewable' => 0,
      'own' => 0,
      'decided' => 0,
      'expired' => 0,
    ];
    foreach ($records as $record)
    {
      if ($record['status'] === 'pending')
      {
        $summary['pending']++;
        if ($record['canApprove'])
        {
          $summary['reviewable']++;
        }
        if ($record['makerId'] === (int) $actor['id'])
        {
          $summary['own']++;
        }
      }
      elseif ($record['status'] === 'expired')
      {
        $summary['expired']++;
        $summary['decided']++;
      }
      else
      {
        $summary['decided']++;
      }
    }

    $needle = mb_strtolower($search, 'UTF-8');
    $filtered = array_values(array_filter($records, static function (array $item) use ($needle, $filter, $category, $actor): bool
    {
      if ($category !== 'all' && $item['type'] !== $category)
      {
        return false;
      }
      $matchesFilter = match ($filter)
      {
        'all' => true,
        'pending' => $item['status'] === 'pending',
        'reviewable' => $item['status'] === 'pending' && $item['canApprove'],
        'own' => $item['status'] === 'pending' && $item['makerId'] === (int) $actor['id'],
        'approved' => $item['status'] === 'approved',
        'rejected' => $item['status'] === 'rejected',
        'expired' => $item['status'] === 'expired',
        default => true,
      };
      if (!$matchesFilter)
      {
        return false;
      }
      if ($needle === '')
      {
        return true;
      }
      $haystack = mb_strtolower(implode(' ', [
        $item['id'],
        $item['code'],
        $item['title'],
        $item['sourceLabel'],
        $item['orderNo'] ?? '',
        $item['makerName'],
        $item['reason'],
        $item['typeLabel'],
      ]), 'UTF-8');
      return str_contains($haystack, $needle);
    }));

    usort($filtered, static function (array $left, array $right) use ($sort): int
    {
      if ($sort === 'attention')
      {
        $pendingDiff = (int) ($right['status'] === 'pending') <=> (int) ($left['status'] === 'pending');
        if ($pendingDiff !== 0)
        {
          return $pendingDiff;
        }
        $priorityDiff = (int) ($right['priority'] === 'urgent') <=> (int) ($left['priority'] === 'urgent');
        if ($priorityDiff !== 0)
        {
          return $priorityDiff;
        }
      }
      $timeDiff = strcmp($right['createdAt'], $left['createdAt']);
      return $timeDiff !== 0 ? $timeDiff : strcmp($right['id'], $left['id']);
    });

    $total = count($filtered);
    $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
    $page = min($page, $pages);
    $items = array_slice($filtered, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);

    return [
      'actor' => [
        'id' => (int) $actor['id'],
        'name' => $actor['nama_lengkap'],
        'role' => $actor['peran'],
      ],
      'thresholds' => $thresholds,
      'summary' => $summary,
      'items' => array_map([$this, 'listProjection'], $items),
      'total' => $total,
      'page' => $page,
      'pages' => $pages,
      'pageSize' => self::PAGE_SIZE,
      'serverNow' => gmdate(DATE_ATOM),
      'isPreview' => false,
    ];
  }

  public function detail(array $actor, string $id): array
  {
    $this->requireSuperAdmin($actor);
    [$kind, $numericId] = $this->parseId($id);
    $thresholds = $this->thresholds();
    $record = $kind === 'ref'
      ? $this->loadRefundById($numericId, $actor, $thresholds)
      : $this->loadSensitiveById($numericId, $actor, $thresholds);
    if ($record === null)
    {
      throw new HttpException(404, 'APPROVAL_NOT_FOUND', 'Pengajuan persetujuan tidak ditemukan.');
    }
    return [
      'actor' => [
        'id' => (int) $actor['id'],
        'name' => $actor['nama_lengkap'],
        'role' => $actor['peran'],
      ],
      'thresholds' => $thresholds,
      'item' => $record,
      'serverNow' => gmdate(DATE_ATOM),
      'isPreview' => false,
    ];
  }

  public function terminalOrders(array $actor, array $query): array
  {
    $this->requireSuperAdmin($actor);
    $search = TaxonomyInput::text($query, 'q', 0, 100);
    $source = TaxonomyInput::text($query, 'source', 0, 20);
    $eligibleSql = "(o.status_pesanan IN ('SELESAI', 'DIBATALKAN')
      OR (o.status_pesanan = 'PERLU_PENANGANAN'
        AND o.status_sebelum_penanganan IN ('SELESAI', 'DIBATALKAN')
        AND EXISTS (SELECT 1 FROM riwayat_status_pesanan r WHERE r.pesanan_id = o.id AND r.kode_transisi = 'T_19')))";
    $conditions = [$eligibleSql];
    $values = [];
    if ($source !== '')
    {
      $conditions = ['o.nomor_pesanan = ?'];
      $values = [$source];
    }
    elseif ($search !== '')
    {
      $like = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
      $conditions[] = "(o.nomor_pesanan LIKE ? ESCAPE '!' OR a.nama_lengkap LIKE ? ESCAPE '!')";
      $values[] = $like;
      $values[] = $like;
    }

    $where = implode(' AND ', $conditions);
    $rows = $this->rows("SELECT o.id, o.nomor_pesanan, o.status_pesanan, o.status_pembayaran,
        o.status_adalah_cod, o.status_sebelum_penanganan, o.total_tagihan_rupiah, o.versi_kunci_optimis, o.dibuat_pada,
        a.nama_lengkap AS customer_name, s.status_pengiriman,
        EXISTS (SELECT 1 FROM riwayat_status_pesanan r WHERE r.pesanan_id = o.id AND r.kode_transisi = 'T_19') AS has_t19
      FROM pesanan o
      JOIN akun_pengguna a ON a.id = o.akun_pengguna_id
      LEFT JOIN pengiriman s ON s.id = (
        SELECT latest.id FROM pengiriman latest WHERE latest.pesanan_id = o.id
        ORDER BY latest.nomor_urut_pengiriman DESC, latest.id DESC LIMIT 1
      )
      WHERE $where
      ORDER BY o.diperbarui_pada DESC, o.id DESC
      LIMIT 40", $values);

    $orders = [];
    foreach ($rows as $row)
    {
      $orders[] = $this->projectTerminalOrder($row);
    }

    return [
      'orders' => $orders,
      'statusLabels' => self::ORDER_STATUS_LABELS,
      'serverNow' => gmdate(DATE_ATOM),
      'isPreview' => false,
    ];
  }

  public function proposeCorrection(array $actor, array $input): array
  {
    $this->requireSuperAdmin($actor);
    TaxonomyInput::fields($input, ['orderNo', 'orderVersion', 'targetStatus', 'reference', 'reason', 'currentPassword']);
    $orderNo = TaxonomyInput::text($input, 'orderNo', 1, 20);
    $orderVersion = TaxonomyInput::id($input['orderVersion'] ?? null);
    $targetStatus = TaxonomyInput::text($input, 'targetStatus', 1, 40);
    $reference = TaxonomyInput::text($input, 'reference', 5, 160);
    $reason = TaxonomyInput::text($input, 'reason', 10, 500);
    $password = $input['currentPassword'] ?? null;
    if (!is_string($password) || $password === '' || strlen($password) > 512)
    {
      TaxonomyInput::fail('Masukkan kata sandi SuperAdmin untuk mengonfirmasi pengajuan.');
    }
    if (!isset(self::ORDER_STATUS_LABELS[$targetStatus]))
    {
      TaxonomyInput::fail('Status tujuan koreksi tidak valid.');
    }

    $approvalId = (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use
      ($actor, $orderNo, $orderVersion, $targetStatus, $reference, $reason, $password): int
    {
      $this->verifySuperAdminPassword($connection, (int) $actor['id'], $password);
      $order = $this->row("SELECT o.id, o.nomor_pesanan, o.status_pesanan, o.status_pembayaran,
          o.status_adalah_cod, o.status_sebelum_penanganan, o.versi_kunci_optimis,
          a.nama_lengkap AS customer_name, s.status_pengiriman,
          EXISTS (SELECT 1 FROM riwayat_status_pesanan r WHERE r.pesanan_id = o.id AND r.kode_transisi = 'T_19') AS has_t19
        FROM pesanan o
        JOIN akun_pengguna a ON a.id = o.akun_pengguna_id
        LEFT JOIN pengiriman s ON s.id = (
          SELECT latest.id FROM pengiriman latest WHERE latest.pesanan_id = o.id
          ORDER BY latest.nomor_urut_pengiriman DESC, latest.id DESC LIMIT 1
        )
        WHERE o.nomor_pesanan = ? FOR UPDATE", [$orderNo]);
      if ($order === null)
      {
        throw new HttpException(404, 'ORDER_NOT_FOUND', 'Pesanan sumber koreksi tidak ditemukan.');
      }
      if (!$this->isCorrectionEligible($order))
      {
        throw new HttpException(409, 'ORDER_NOT_TERMINAL', 'Koreksi T-19 hanya berlaku untuk pesanan berstatus Selesai, Dibatalkan, atau pemulihan hasil koreksi T-19 sebelumnya.');
      }
      if ((int) $order['versi_kunci_optimis'] !== $orderVersion)
      {
        throw new HttpException(409, 'ORDER_CONFLICT', 'Pesanan sudah berubah sejak terakhir dibuka. Muat ulang sumber koreksi.');
      }
      $allowedTargets = $this->allowedCorrectionTargets($order);
      if (!in_array($targetStatus, $allowedTargets, true))
      {
        throw new HttpException(422, 'INVALID_CORRECTION_TARGET',
          'Status usulan tidak sesuai dengan status pembayaran saat ini. Koreksi tidak boleh mengubah status pembayaran tanpa bukti gateway.');
      }
      $pending = $this->row("SELECT id FROM persetujuan_operasi_sensitif
        WHERE jenis_operasi = 'KOREKSI_STATUS_TERMINAL_T19' AND jenis_objek_target = 'pesanan'
          AND id_objek_target = ? AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA' LIMIT 1 FOR UPDATE",
        [(int) $order['id']]);
      if ($pending !== null)
      {
        throw new HttpException(409, 'CORRECTION_ALREADY_PENDING', 'Sudah ada pengajuan koreksi aktif untuk pesanan ini.');
      }
      $latestEvent = $this->latestOrderEvent((int) $order['id']);
      $payload = [
        'orderNo' => $order['nomor_pesanan'],
        'customerName' => $order['customer_name'],
        'orderVersion' => (int) $order['versi_kunci_optimis'],
        'fromStatus' => $order['status_pesanan'],
        'targetStatus' => $targetStatus,
        'paymentStatus' => $order['status_pembayaran'],
        'shippingStatus' => $order['status_pengiriman'] ?? 'BELUM_DISERAHKAN',
        'reference' => $reference,
        'originalEventId' => $latestEvent !== null ? (int) $latestEvent['id'] : null,
        'originalEvent' => $latestEvent,
      ];
      $connection->prepare("INSERT INTO persetujuan_operasi_sensitif
        (jenis_operasi, jenis_objek_target, id_objek_target, pengaju_akun_id, alasan_tertulis_pengajuan, usulan_perubahan_json)
        VALUES ('KOREKSI_STATUS_TERMINAL_T19', 'pesanan', ?, ?, ?, ?)")
        ->execute([(int) $order['id'], (int) $actor['id'], $reason, json_encode($payload, JSON_THROW_ON_ERROR)]);
      $newId = (int) $connection->lastInsertId();
      $audit([
        'actorId' => (int) $actor['id'],
        'role' => 'SUPERADMIN',
        'action' => 'TERMINAL_STATUS_CORRECTION_REQUESTED',
        'objectType' => 'persetujuan_operasi_sensitif',
        'objectId' => (string) $newId,
        'after' => [
          'orderId' => (int) $order['id'],
          'orderNo' => $order['nomor_pesanan'],
          'fromStatus' => $order['status_pesanan'],
          'targetStatus' => $targetStatus,
          'reference' => $reference,
          'originalEventId' => $payload['originalEventId'],
        ],
        'reason' => $reason,
      ]);
      return $newId;
    });

    $publicId = 'sen-' . $approvalId;
    return [
      'id' => $publicId,
      'code' => self::sensitiveCode($approvalId),
      'status' => 'pending',
      'detail' => $this->detail($actor, $publicId)['item'],
    ];
  }

  public function decide(
    array $actor,
    string $sessionHash,
    array $input,
    ?CatalogMediaStorage $paymentEvidenceStorage = null,
    ?SuperAdminRecoveryService $recoveryService = null,
    bool $mailAvailable = true
  ): array
  {
    $this->requireSuperAdmin($actor);
    TaxonomyInput::fields($input, ['id', 'approve', 'reason', 'currentPassword', 'version', 'identityVerified']);
    $id = TaxonomyInput::text($input, 'id', 4, 32);
    $approve = $input['approve'] ?? null;
    $password = $input['currentPassword'] ?? null;
    $version = TaxonomyInput::text($input, 'version', 1, 64);
    if (!is_bool($approve) || !is_string($password) || $password === '' || strlen($password) > 512)
    {
      TaxonomyInput::fail('Pilih keputusan dan konfirmasi kata sandi SuperAdmin.');
    }

    [$kind, $numericId] = $this->parseId($id);
    $current = $this->detail($actor, $id)['item'];
    if (!hash_equals($current['version'], $version))
    {
      throw new HttpException(409, 'APPROVAL_CONFLICT', 'Data pengajuan atau objek target telah berubah. Muat ulang detail sebelum memutuskan.');
    }
    if ($current['status'] !== 'pending')
    {
      throw new HttpException(409, 'APPROVAL_STALE', 'Pengajuan sudah diputuskan atau kedaluwarsa.');
    }
    if ($approve && !$current['canApprove'])
    {
      $code = $current['makerId'] === (int) $actor['id'] ? 'SECOND_APPROVER_REQUIRED' : 'APPROVAL_BLOCKED';
      throw new HttpException($code === 'SECOND_APPROVER_REQUIRED' ? 403 : 409, $code,
        $current['approvalBlock'] ?? 'Pengajuan tidak memenuhi syarat persetujuan.');
    }
    if (!$approve && !$current['canReject'])
    {
      $code = $current['makerId'] === (int) $actor['id'] ? 'SECOND_APPROVER_REQUIRED' : 'APPROVAL_BLOCKED';
      throw new HttpException($code === 'SECOND_APPROVER_REQUIRED' ? 403 : 409, $code,
        $current['rejectionBlock'] ?? 'Pengajuan tidak dapat ditolak saat ini.');
    }

    $minLength = $current['minReasonLength'];
    $reason = TaxonomyInput::text($input, 'reason', $minLength, 500);
    $messageId = null;

    if ($kind === 'ref')
    {
      $this->decideRefund($actor, $numericId, $approve, $reason, $password);
    }
    else
    {
      $raw = $this->row('SELECT id, jenis_operasi, jenis_objek_target FROM persetujuan_operasi_sensitif WHERE id = ?', [$numericId]);
      if ($raw === null)
      {
        throw new HttpException(404, 'APPROVAL_NOT_FOUND', 'Pengajuan persetujuan tidak ditemukan.');
      }
      $operation = $raw['jenis_operasi'];
      $target = $raw['jenis_objek_target'];

      if ($operation === 'PENYESUAIAN_STOK_DI_ATAS_P23' && $target === 'produk')
      {
        (new CatalogStockMovements($this->connection))->decide($actor, $sessionHash, [
          'id' => $numericId,
          'approve' => $approve,
          'reason' => $reason,
          'currentPassword' => $password,
        ]);
      }
      elseif ($operation === 'PENYESUAIAN_STOK_DI_ATAS_P23' && $target === 'bahan_produksi')
      {
        (new MaterialInventoryService($this->connection))->mutate($actor, $sessionHash, 'decision', [
          'id' => $numericId,
          'approve' => $approve,
          'reason' => $reason,
          'currentPassword' => $password,
        ]);
      }
      elseif ($operation === 'REKONSILIASI_TANPA_API' && $target === 'percobaan_pembayaran')
      {
        if ($paymentEvidenceStorage === null)
        {
          throw new HttpException(503, 'PAYMENT_EVIDENCE_UNAVAILABLE', 'Penyimpanan bukti rekonsiliasi belum tersedia.');
        }
        (new ManualPaymentEvidence($this->connection, $paymentEvidenceStorage))->decide((int) $actor['id'], [
          'id' => $numericId,
          'approve' => $approve,
          'reason' => $reason,
          'currentPassword' => $password,
        ]);
      }
      elseif ($operation === 'RESET_MFA_SUPERADMIN' && $target === 'akun_pengguna')
      {
        if ($recoveryService === null)
        {
          throw new HttpException(503, 'RECOVERY_SERVICE_UNAVAILABLE', 'Layanan pemulihan MFA belum tersedia.');
        }
        if ($approve && !$mailAvailable)
        {
          throw new HttpException(503, 'EMAIL_UNAVAILABLE', 'Layanan email akun belum tersedia. Silakan coba lagi nanti.');
        }
        $result = $recoveryService->decide($actor, [
          'requestId' => $numericId,
          'reason' => $reason,
          'currentPassword' => $password,
          'identityVerified' => ($input['identityVerified'] ?? false) === true,
        ], $approve);
        $messageId = $result['messageId'] ?? null;
      }
      elseif ($operation === 'KOREKSI_STATUS_TERMINAL_T19' && $target === 'pesanan')
      {
        $this->decideTerminalCorrection($actor, $numericId, $approve, $reason, $password);
      }
      else
      {
        throw new HttpException(409, 'UNSUPPORTED_SENSITIVE_OPERATION',
          'Jenis operasi ini tidak dapat dieksekusi melalui pusat persetujuan web.');
      }
    }

    $updated = $this->detail($actor, $id)['item'];
    return [
      'id' => $id,
      'status' => $updated['status'],
      'messageId' => $messageId,
      'detail' => $updated,
    ];
  }

  public static function sensitiveCode(int $id): string
  {
    return 'SEN-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
  }

  private function decideRefund(array $actor, int $refundId, bool $approve, string $reason, string $password): void
  {
    (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use
      ($actor, $refundId, $approve, $reason, $password): void
    {
      $this->verifySuperAdminPassword($connection, (int) $actor['id'], $password);
      $refund = $this->row("SELECT r.*, o.versi_kunci_optimis, o.status_pembayaran
        FROM pengembalian_dana r
        JOIN pesanan o ON o.id = r.pesanan_id
        WHERE r.id = ? FOR UPDATE", [$refundId]);
      if ($refund === null || $refund['jenis_persetujuan'] !== 'MANUAL_MAKER_CHECKER' || $refund['status_refund'] !== 'DIAJUKAN')
      {
        throw new HttpException(409, 'REFUND_NOT_PENDING', 'Pengajuan refund sudah diputuskan atau tidak lagi tersedia.');
      }
      if ((int) $refund['diajukan_oleh_akun_id'] === (int) $actor['id'])
      {
        throw new HttpException(403, 'SECOND_APPROVER_REQUIRED', 'Pengajuan refund wajib diputuskan oleh staf berbeda.');
      }
      $orderId = (int) $refund['pesanan_id'];
      $earliest = $this->row("SELECT id FROM pengembalian_dana
        WHERE pesanan_id = ? AND status_refund = 'DIAJUKAN' ORDER BY id LIMIT 1 FOR UPDATE", [$orderId]);
      if ($earliest === null || (int) $earliest['id'] !== $refundId)
      {
        throw new HttpException(409, 'REFUND_ORDER_CONFLICT', 'Putuskan pengajuan refund yang lebih awal pada pesanan ini terlebih dahulu.');
      }
      if ($approve && $refund['status_pembayaran'] === 'SENGKETA')
      {
        throw new HttpException(409, 'REFUND_DISPUTED', 'Pesanan sedang dalam status sengketa pembayaran sehingga refund ditahan.');
      }
      (new MidtransRefundService($connection))->decide($orderId, $actor, $approve, $reason);
      $connection->prepare('UPDATE pesanan SET versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?')
        ->execute([$orderId]);
      $audit([
        'actorId' => (int) $actor['id'],
        'role' => 'SUPERADMIN',
        'action' => $approve ? 'REFUND_APPROVAL_APPROVED' : 'REFUND_APPROVAL_REJECTED',
        'objectType' => 'pengembalian_dana',
        'objectId' => (string) $refundId,
        'before' => ['status' => 'DIAJUKAN'],
        'after' => [
          'orderId' => $orderId,
          'refundReference' => $refund['nomor_referensi_refund'],
          'amountRupiah' => (int) $refund['total_nominal_refund_rupiah'],
          'status' => $approve ? 'DISETUJUI' : 'DITOLAK',
        ],
        'reason' => $reason,
      ]);
    });
  }

  private function decideTerminalCorrection(array $actor, int $approvalId, bool $approve, string $reason, string $password): void
  {
    (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use
      ($actor, $approvalId, $approve, $reason, $password): void
    {
      $this->verifySuperAdminPassword($connection, (int) $actor['id'], $password);
      $request = $this->row("SELECT * FROM persetujuan_operasi_sensitif
        WHERE id = ? AND jenis_operasi = 'KOREKSI_STATUS_TERMINAL_T19' AND jenis_objek_target = 'pesanan' FOR UPDATE",
        [$approvalId]);
      if ($request === null || $request['status_persetujuan'] !== 'MENUNGGU_PERSETUJUAN_KEDUA')
      {
        throw new HttpException(409, 'APPROVAL_STALE', 'Pengajuan koreksi sudah diputuskan atau tidak tersedia.');
      }
      if ((int) $request['pengaju_akun_id'] === (int) $actor['id'])
      {
        throw new HttpException(403, 'SECOND_APPROVER_REQUIRED', 'Koreksi status akhir wajib diputuskan oleh SuperAdmin lain.');
      }
      $payload = json_decode($request['usulan_perubahan_json'], true, 32, JSON_THROW_ON_ERROR);
      $orderId = (int) $request['id_objek_target'];
      $order = $this->row("SELECT o.*,
        EXISTS (SELECT 1 FROM riwayat_status_pesanan r WHERE r.pesanan_id = o.id AND r.kode_transisi = 'T_19') AS has_t19
        FROM pesanan o WHERE o.id = ? FOR UPDATE", [$orderId]);
      if ($order === null)
      {
        throw new HttpException(409, 'ORDER_NOT_FOUND', 'Pesanan target koreksi tidak ditemukan.');
      }
      $state = $approve ? 'DISETUJUI_DAN_DIEKSEKUSI' : 'DITOLAK';
      $historyId = null;

      if ($approve)
      {
        $fromStatus = (string) ($payload['fromStatus'] ?? '');
        $targetStatus = (string) ($payload['targetStatus'] ?? '');
        $expectedVersion = (int) ($payload['orderVersion'] ?? 0);
        $expectedPayment = (string) ($payload['paymentStatus'] ?? '');
        if ($order['status_pesanan'] !== $fromStatus
          || (int) $order['versi_kunci_optimis'] !== $expectedVersion
          || $order['status_pembayaran'] !== $expectedPayment
          || !in_array($targetStatus, $this->allowedCorrectionTargets($order), true))
        {
          throw new HttpException(409, 'APPROVAL_STALE',
            'Status atau versi pesanan telah berubah sejak usulan dibuat. Tolak usulan ini lalu ajukan ulang dari kondisi terbaru.');
        }
        $originalEventId = isset($payload['originalEventId']) && is_int($payload['originalEventId'])
          ? $payload['originalEventId'] : null;
        if ($originalEventId !== null)
        {
          $exists = $this->row('SELECT id FROM riwayat_status_pesanan WHERE id = ? AND pesanan_id = ?',
            [$originalEventId, $orderId]);
          if ($exists === null)
          {
            throw new HttpException(409, 'APPROVAL_STALE', 'Catatan riwayat asli tidak ditemukan.');
          }
        }
        $referenceText = (string) ($payload['reference'] ?? '');
        $transitionReason = mb_substr('Koreksi status akhir (T-19): ' . $reason
          . ($referenceText !== '' ? ' [Rujukan: ' . $referenceText . ']' : ''), 0, 500, 'UTF-8');
        $connection->prepare("INSERT INTO riwayat_status_pesanan
          (pesanan_id, kode_transisi, status_pesanan_asal, status_pesanan_tujuan, status_pembayaran_saat_itu,
           kode_ph_terkait, jenis_pelaku, pelaku_akun_id, referensi_koreksi_riwayat_id, alasan_transisi, dibuat_pada)
          VALUES (?, 'T_19', ?, ?, ?, ?, 'SUPERADMIN', ?, ?, ?, UTC_TIMESTAMP())")
          ->execute([
            $orderId,
            $fromStatus,
            $targetStatus,
            $order['status_pembayaran'],
            $targetStatus === 'PERLU_PENANGANAN' ? ($order['kode_perlu_penanganan'] ?? 'PH_06') : null,
            (int) $actor['id'],
            $originalEventId,
            $transitionReason,
          ]);
        $historyId = (int) $connection->lastInsertId();

        // Koreksi status akhir hanya memperbarui status pesanan & versi; pembayaran, stok, dan pengiriman tidak diubah.
        if ($targetStatus === 'PERLU_PENANGANAN')
        {
          $connection->prepare("UPDATE pesanan
            SET status_pesanan = 'PERLU_PENANGANAN',
                status_sebelum_penanganan = ?,
                kode_perlu_penanganan = COALESCE(kode_perlu_penanganan, 'PH_06'),
                versi_kunci_optimis = versi_kunci_optimis + 1
            WHERE id = ?")->execute([$fromStatus, $orderId]);
        }
        elseif ($targetStatus === 'SELESAI')
        {
          $connection->prepare("UPDATE pesanan
            SET status_pesanan = 'SELESAI',
                waktu_selesai = COALESCE(waktu_selesai, UTC_TIMESTAMP()),
                kode_perlu_penanganan = NULL,
                status_sebelum_penanganan = NULL,
                versi_kunci_optimis = versi_kunci_optimis + 1
            WHERE id = ?")->execute([$orderId]);
        }
        elseif ($targetStatus === 'DIBATALKAN')
        {
          $connection->prepare("UPDATE pesanan
            SET status_pesanan = 'DIBATALKAN',
                alasan_pembatalan_kode = COALESCE(alasan_pembatalan_kode, 'ADMIN'),
                keterangan_pembatalan = COALESCE(keterangan_pembatalan, ?),
                waktu_dibatalkan = COALESCE(waktu_dibatalkan, UTC_TIMESTAMP()),
                kode_perlu_penanganan = NULL,
                status_sebelum_penanganan = NULL,
                versi_kunci_optimis = versi_kunci_optimis + 1
            WHERE id = ?")->execute([$transitionReason, $orderId]);
        }
        else
        {
          $connection->prepare('UPDATE pesanan
            SET status_pesanan = ?,
                kode_perlu_penanganan = NULL,
                status_sebelum_penanganan = NULL,
                versi_kunci_optimis = versi_kunci_optimis + 1
            WHERE id = ?')->execute([$targetStatus, $orderId]);
        }
        $payload['correctionHistoryId'] = $historyId;
        (new NotificationEvents($connection))->history($orderId, $historyId, 'T_19', $order['status_pembayaran']);
      }

      $connection->prepare('UPDATE persetujuan_operasi_sensitif
        SET status_persetujuan = ?, penyetuju_kedua_akun_id = ?, catatan_penyetuju_kedua = ?,
            waktu_diputuskan = UTC_TIMESTAMP(), waktu_dieksekusi = ?, usulan_perubahan_json = ?
        WHERE id = ?')->execute([
          $state,
          (int) $actor['id'],
          $reason,
          $approve ? gmdate('Y-m-d H:i:s') : null,
          json_encode($payload, JSON_THROW_ON_ERROR),
          $approvalId,
        ]);

      $audit([
        'actorId' => (int) $actor['id'],
        'role' => 'SUPERADMIN',
        'action' => $approve ? 'TERMINAL_STATUS_CORRECTION_APPROVED' : 'TERMINAL_STATUS_CORRECTION_REJECTED',
        'objectType' => 'persetujuan_operasi_sensitif',
        'objectId' => (string) $approvalId,
        'before' => ['status' => $order['status_pesanan'], 'paymentStatus' => $order['status_pembayaran']],
        'after' => [
          'orderId' => $orderId,
          'orderNo' => $order['nomor_pesanan'],
          'status' => $approve ? $payload['targetStatus'] : $order['status_pesanan'],
          'decision' => $state,
          'correctionHistoryId' => $historyId,
        ],
        'reason' => $reason,
      ]);
    });
  }

  private function collectAll(array $actor, array $thresholds): array
  {
    $records = [];

    $sensitiveRows = $this->rows("SELECT s.*, maker.nama_lengkap AS maker_name, maker.peran AS maker_role,
        checker.nama_lengkap AS checker_name
      FROM persetujuan_operasi_sensitif s
      JOIN akun_pengguna maker ON maker.id = s.pengaju_akun_id
      LEFT JOIN akun_pengguna checker ON checker.id = s.penyetuju_kedua_akun_id
      ORDER BY s.dibuat_pada DESC, s.id DESC
      LIMIT 250");
    foreach ($sensitiveRows as $row)
    {
      $records[] = $this->hydrateSensitiveRow($row, $actor, $thresholds, false);
    }

    $refundRows = $this->rows("SELECT r.*, o.nomor_pesanan, o.status_pesanan, o.status_pembayaran,
        o.total_tagihan_rupiah, o.total_dana_dikembalikan_rupiah, o.versi_kunci_optimis,
        p.nominal_dibayar_terverifikasi_rupiah, p.id_transaksi_gateway, p.metode_pembayaran,
        k.nomor_tiket_komplain,
        maker.nama_lengkap AS maker_name, maker.peran AS maker_role,
        checker.nama_lengkap AS checker_name
      FROM pengembalian_dana r
      JOIN pesanan o ON o.id = r.pesanan_id
      JOIN percobaan_pembayaran_pesanan p ON p.id = r.percobaan_pembayaran_pesanan_id
      LEFT JOIN komplain k ON k.id = r.komplain_id
      LEFT JOIN akun_pengguna maker ON maker.id = r.diajukan_oleh_akun_id
      LEFT JOIN akun_pengguna checker ON checker.id = r.disetujui_oleh_akun_id
      WHERE r.jenis_persetujuan = 'MANUAL_MAKER_CHECKER'
      ORDER BY r.dibuat_pada DESC, r.id DESC
      LIMIT 250");
    foreach ($refundRows as $row)
    {
      $records[] = $this->hydrateRefundRow($row, $actor, $thresholds, false);
    }

    return $records;
  }

  private function loadSensitiveById(int $id, array $actor, array $thresholds): ?array
  {
    $row = $this->row("SELECT s.*, maker.nama_lengkap AS maker_name, maker.peran AS maker_role,
        checker.nama_lengkap AS checker_name
      FROM persetujuan_operasi_sensitif s
      JOIN akun_pengguna maker ON maker.id = s.pengaju_akun_id
      LEFT JOIN akun_pengguna checker ON checker.id = s.penyetuju_kedua_akun_id
      WHERE s.id = ?", [$id]);
    return $row === null ? null : $this->hydrateSensitiveRow($row, $actor, $thresholds, true);
  }

  private function loadRefundById(int $id, array $actor, array $thresholds): ?array
  {
    $row = $this->row("SELECT r.*, o.nomor_pesanan, o.status_pesanan, o.status_pembayaran,
        o.total_tagihan_rupiah, o.total_dana_dikembalikan_rupiah, o.versi_kunci_optimis,
        p.nominal_dibayar_terverifikasi_rupiah, p.id_transaksi_gateway, p.metode_pembayaran,
        k.nomor_tiket_komplain,
        maker.nama_lengkap AS maker_name, maker.peran AS maker_role,
        checker.nama_lengkap AS checker_name
      FROM pengembalian_dana r
      JOIN pesanan o ON o.id = r.pesanan_id
      JOIN percobaan_pembayaran_pesanan p ON p.id = r.percobaan_pembayaran_pesanan_id
      LEFT JOIN komplain k ON k.id = r.komplain_id
      LEFT JOIN akun_pengguna maker ON maker.id = r.diajukan_oleh_akun_id
      LEFT JOIN akun_pengguna checker ON checker.id = r.disetujui_oleh_akun_id
      WHERE r.id = ? AND r.jenis_persetujuan = 'MANUAL_MAKER_CHECKER'", [$id]);
    return $row === null ? null : $this->hydrateRefundRow($row, $actor, $thresholds, true);
  }

  private function hydrateSensitiveRow(array $row, array $actor, array $thresholds, bool $includeActivity): array
  {
    $id = (int) $row['id'];
    $operation = $row['jenis_operasi'];
    $target = $row['jenis_objek_target'];
    $payload = json_decode($row['usulan_perubahan_json'] ?? '{}', true) ?: [];
    $makerId = (int) $row['pengaju_akun_id'];
    $actorId = (int) $actor['id'];
    $createdAt = $this->iso($row['dibuat_pada']);
    $decidedAt = $this->iso($row['waktu_diputuskan']);
    $executedAt = $this->iso($row['waktu_dieksekusi']);
    $hasExpiry = in_array($operation, ['REKONSILIASI_TANPA_API', 'RESET_MFA_SUPERADMIN'], true);
    $createdEpoch = strtotime($row['dibuat_pada'] . ' UTC') ?: time();
    $expiresAt = $hasExpiry ? gmdate(DATE_ATOM, $createdEpoch + self::EXPIRY_HOURS * 3600) : null;
    $isExpiredByTime = $hasExpiry && $row['status_persetujuan'] === 'MENUNGGU_PERSETUJUAN_KEDUA'
      && ($createdEpoch + self::EXPIRY_HOURS * 3600) <= time();

    $status = match (true)
    {
      $row['status_persetujuan'] === 'DISETUJUI_DAN_DIEKSEKUSI' => 'approved',
      $row['status_persetujuan'] === 'DITOLAK' => 'rejected',
      $row['status_persetujuan'] === 'KEDALUWARSA' || $isExpiredByTime => 'expired',
      default => 'pending',
    };

    $type = match (true)
    {
      $operation === 'PENYESUAIAN_STOK_DI_ATAS_P23' && $target === 'produk' => 'product-stock',
      $operation === 'PENYESUAIAN_STOK_DI_ATAS_P23' && $target === 'bahan_produksi' => 'material-stock',
      $operation === 'REKONSILIASI_TANPA_API' => 'reconciliation',
      $operation === 'RESET_MFA_SUPERADMIN' => 'mfa-recovery',
      $operation === 'KOREKSI_STATUS_TERMINAL_T19' => 'terminal-correction',
      default => 'emergency',
    };

    $base = [
      'id' => 'sen-' . $id,
      'code' => self::sensitiveCode($id),
      'type' => $type,
      'typeLabel' => self::TYPE_LABELS[$type],
      'status' => $status,
      'statusLabel' => self::STATUS_LABELS[$status],
      'priority' => 'normal',
      'title' => self::TYPE_LABELS[$type],
      'sourceLabel' => $target . ' #' . $row['id_objek_target'],
      'orderNo' => null,
      'impactHeadline' => self::TYPE_LABELS[$type],
      'impactCaption' => self::TYPE_LABELS[$type],
      'makerId' => $makerId,
      'makerName' => $row['maker_name'],
      'makerRole' => $row['maker_role'],
      'checkerId' => $row['penyetuju_kedua_akun_id'] === null ? null : (int) $row['penyetuju_kedua_akun_id'],
      'checkerName' => $row['checker_name'],
      'reason' => $row['alasan_tertulis_pengajuan'],
      'decisionReason' => $row['catatan_penyetuju_kedua'],
      'createdAt' => $createdAt,
      'decidedAt' => $decidedAt,
      'executedAt' => $executedAt,
      'expiresAt' => $expiresAt,
      'requiresIdentityVerification' => $type === 'mfa-recovery',
      'minReasonLength' => $type === 'mfa-recovery' ? 10 : 5,
      'outcome' => $this->defaultOutcome($status, $row['checker_name'], $row['catatan_penyetuju_kedua'], $isExpiredByTime),
      'approveEffect' => 'Keputusan diterapkan secara atomik dan dicatat di audit log.',
      'rejectEffect' => 'Pengajuan ditutup sebagai ditolak. Saldo, status transaksi, dan akun target tidak berubah.',
      'summaryRows' => [],
      'impactRows' => [],
      'evidence' => [],
      'evidenceNote' => 'Periksa bukti dan rujukan dari modul sumber sebelum memutuskan.',
      'links' => [],
      'activity' => [],
    ];

    $versionParts = ['sen', $id, $row['status_persetujuan'], (string) ($row['waktu_diputuskan'] ?? '')];
    $extraBlock = null;

    if ($type === 'product-stock')
    {
      $input = $payload['input'] ?? [];
      $productId = (int) $row['id_objek_target'];
      $variantId = isset($input['variantId']) ? (int) $input['variantId'] : null;
      $locationId = isset($input['locationId']) ? (int) $input['locationId'] : 0;
      $quantity = (int) ($input['quantity'] ?? 0);
      $sku = (string) ($payload['sku'] ?? '');
      $unit = (string) ($payload['unit'] ?? 'unit');
      $locationName = (string) ($payload['location'] ?? 'Lokasi stok');

      $product = $this->row('SELECT id, sku, nama_produk, satuan_jual, memiliki_varian FROM produk WHERE id = ?', [$productId]);
      $variant = $variantId !== null
        ? $this->row('SELECT sku_varian, nama_varian, satuan_jual_varian FROM varian_produk WHERE id = ? AND produk_id = ?', [$variantId, $productId])
        : null;
      $stock = $this->row('SELECT jumlah_stok_saldo, jumlah_stok_direservasi, diperbarui_pada FROM stok_varian_produk
        WHERE produk_id = ? AND varian_produk_id <=> ? AND lokasi_stok_id = ?', [$productId, $variantId, $locationId]);
      $balance = (int) ($stock['jumlah_stok_saldo'] ?? 0);
      $reserved = (int) ($stock['jumlah_stok_direservasi'] ?? 0);
      $free = $balance - $reserved;
      $currentSku = $variant ? $variant['sku_varian'] : ($product['sku'] ?? '');
      $currentUnit = $variant ? $variant['satuan_jual_varian'] : ($product['satuan_jual'] ?? '');
      $productLabel = $product ? ($product['nama_produk'] . ($variant ? ' — ' . $variant['nama_varian'] : '')) : 'Produk tidak tersedia';
      $signed = ($quantity > 0 ? '+' : '') . $quantity . ' ' . $unit;

      $base['title'] = 'Penyesuaian stok ' . $productLabel;
      $base['sourceLabel'] = ($sku !== '' ? $sku . ' · ' : '') . $locationName;
      $base['impactHeadline'] = $signed;
      $base['impactCaption'] = 'Stok produk (> P-23: ' . $thresholds['stockLimitUnits'] . ')';
      $base['priority'] = abs($quantity) >= max(1, $thresholds['stockLimitUnits'] * 2) ? 'urgent' : 'normal';
      $base['approveEffect'] = 'Saldo stok produk pada lokasi ' . $locationName . ' diperbarui melalui buku besar stok (StockLedgerService) sekali.';
      $base['summaryRows'] = [
        ['Jenis', $base['typeLabel']],
        ['Produk / SKU', $productLabel . ($sku !== '' ? ' (' . $sku . ')' : '')],
        ['Lokasi stok', $locationName],
        ['Perubahan diajukan', $signed],
        ['Pengaju', $base['makerName']],
        ['Alasan pengajuan', $base['reason']],
        ['Dibuat', $base['createdAt']],
        ['Hasil', $base['outcome']],
      ];
      $base['impactRows'] = [
        ['Objek', $productLabel],
        ['Lokasi', $locationName],
        ['Saldo fisik saat ini', $balance . ' ' . $unit],
        ['Stok direservasi aktif', $reserved . ' ' . $unit],
        ['Stok bebas tersedia', $free . ' ' . $unit],
        ['Perubahan diajukan', $signed],
        ['Perkiraan saldo setelah disetujui', ($balance + $quantity) . ' ' . $unit],
        ['Ambang batas P-23', $thresholds['stockLimitUnits'] . ' unit'],
      ];
      $base['evidence'] = [
        [
          'title' => 'Rujukan mutasi stok produk',
          'detail' => 'Kunci idempotensi: ' . ($input['key'] ?? '-') . ' · SKU: ' . ($sku ?: '-')
            . (!empty($input['batch']) ? ' · Batch: ' . $input['batch'] : ''),
          'kind' => 'reference',
        ],
      ];
      $base['links'] = [
        ['label' => 'Buka Produk & Varian', 'href' => '../staff/products.html', 'primary' => false],
      ];
      $versionParts[] = (string) $balance;
      $versionParts[] = (string) $reserved;
      $versionParts[] = (string) $currentSku;
      if ($status === 'pending')
      {
        if ($product === null)
        {
          $extraBlock = 'Produk target tidak lagi tersedia. Tolak pengajuan ini.';
        }
        elseif ($currentSku !== $sku || $currentUnit !== $unit)
        {
          $extraBlock = 'SKU atau satuan produk telah berubah sejak pengajuan dibuat. Tolak pengajuan lalu ajukan ulang.';
        }
        elseif ($quantity < 0 && $free < -$quantity)
        {
          $extraBlock = 'Stok bebas di lokasi (' . $free . ' ' . $unit . ') tidak mencukupi untuk pengurangan ' . abs($quantity) . ' ' . $unit . '.';
        }
      }
    }
    elseif ($type === 'material-stock')
    {
      $materialId = (int) $row['id_objek_target'];
      $locationId = isset($payload['locationId']) ? (int) $payload['locationId'] : 0;
      $quantityMinor = (int) ($payload['quantity'] ?? 0);
      $unit = (string) ($payload['unit'] ?? 'unit');
      $material = $this->row('SELECT id, kode_bahan, nama_bahan, satuan_bahan, jumlah_stok_bahan, status_aktif FROM bahan_produksi WHERE id = ?', [$materialId]);
      $location = $locationId > 0 ? $this->row('SELECT nama_lokasi FROM lokasi_stok WHERE id = ?', [$locationId]) : null;
      $stock = $this->row('SELECT jumlah_stok_saldo, jumlah_stok_dialokasikan FROM stok_bahan_produksi WHERE bahan_produksi_id = ? AND lokasi_stok_id = ?', [$materialId, $locationId]);
      $balanceMinor = MaterialInventoryRepository::minor($stock['jumlah_stok_saldo'] ?? '0');
      $allocatedMinor = MaterialInventoryRepository::minor($stock['jumlah_stok_dialokasikan'] ?? '0');
      $freeMinor = $balanceMinor - $allocatedMinor;
      $deltaText = ($quantityMinor > 0 ? '+' : '') . $this->formatMinor($quantityMinor) . ' ' . $unit;
      $locationName = $location['nama_lokasi'] ?? 'Lokasi #' . $locationId;
      $materialName = $material ? $material['nama_bahan'] : 'Bahan tidak tersedia';
      $materialCode = $material ? $material['kode_bahan'] : '';

      $base['title'] = 'Penyesuaian bahan ' . $materialName;
      $base['sourceLabel'] = ($materialCode !== '' ? $materialCode . ' · ' : '') . $locationName;
      $base['impactHeadline'] = $deltaText;
      $base['impactCaption'] = 'Bahan produksi (> P-23: ' . $thresholds['stockLimitUnits'] . ')';
      $base['priority'] = abs($quantityMinor) >= max(100, $thresholds['stockLimitUnits'] * 200) ? 'urgent' : 'normal';
      $base['approveEffect'] = 'Saldo bahan produksi pada lokasi ' . $locationName . ' diperbarui melalui buku besar bahan sekali.';
      $base['summaryRows'] = [
        ['Jenis', $base['typeLabel']],
        ['Bahan produksi', $materialName . ($materialCode !== '' ? ' (' . $materialCode . ')' : '')],
        ['Lokasi stok', $locationName],
        ['Perubahan diajukan', $deltaText],
        ['Referensi dokumen', (string) ($payload['reference'] ?? '-')],
        ['Pengaju', $base['makerName']],
        ['Alasan pengajuan', $base['reason']],
        ['Dibuat', $base['createdAt']],
        ['Hasil', $base['outcome']],
      ];
      $base['impactRows'] = [
        ['Objek', $materialName],
        ['Lokasi', $locationName],
        ['Saldo fisik saat ini', $this->formatMinor($balanceMinor) . ' ' . $unit],
        ['Dialokasikan untuk produksi', $this->formatMinor($allocatedMinor) . ' ' . $unit],
        ['Saldo bebas tersedia', $this->formatMinor($freeMinor) . ' ' . $unit],
        ['Perubahan diajukan', $deltaText],
        ['Perkiraan saldo setelah disetujui', $this->formatMinor($balanceMinor + $quantityMinor) . ' ' . $unit],
        ['Ambang batas P-23', $thresholds['stockLimitUnits'] . ' unit'],
      ];
      $base['evidence'] = [
        [
          'title' => 'Referensi mutasi bahan',
          'detail' => 'Dokumen: ' . ($payload['reference'] ?? '-')
            . (!empty($payload['batch']) ? ' · Batch: ' . $payload['batch'] : ''),
          'kind' => 'reference',
        ],
      ];
      $base['links'] = [
        ['label' => 'Buka Bahan Produksi', 'href' => '../staff/production-materials.html', 'primary' => false],
      ];
      $versionParts[] = (string) $balanceMinor;
      $versionParts[] = (string) $allocatedMinor;
      if ($status === 'pending')
      {
        $expectedDbUnit = MaterialInventoryRepository::UNITS[$unit] ?? null;
        if ($material === null)
        {
          $extraBlock = 'Bahan produksi target tidak tersedia. Tolak pengajuan ini.';
        }
        elseif ($expectedDbUnit === null || $material['satuan_bahan'] !== $expectedDbUnit)
        {
          $extraBlock = 'Satuan bahan berubah sejak pengajuan dibuat. Tolak lalu ajukan kembali.';
        }
        elseif ($quantityMinor < 0 && $freeMinor < -$quantityMinor)
        {
          $extraBlock = 'Saldo bebas bahan tidak mencukupi untuk pengurangan ini.';
        }
      }
    }
    elseif ($type === 'reconciliation')
    {
      $attemptId = (int) $row['id_objek_target'];
      $attempt = $this->row("SELECT p.id, p.pesanan_id, p.id_transaksi_gateway, p.status_percobaan,
          p.metode_pembayaran, p.nominal_tagihan_rupiah, p.nominal_dibayar_terverifikasi_rupiah, p.mata_uang,
          o.nomor_pesanan, o.status_pesanan, o.status_pembayaran, o.kode_perlu_penanganan, o.versi_kunci_optimis
        FROM percobaan_pembayaran_pesanan p
        JOIN pesanan o ON o.id = p.pesanan_id
        WHERE p.id = ?", [$attemptId]);
      $amount = (int) ($payload['amount'] ?? ($attempt['nominal_tagihan_rupiah'] ?? 0));
      $orderNo = $attempt['nomor_pesanan'] ?? ('Percobaan #' . $attemptId);
      $gatewayRef = (string) ($payload['reference'] ?? ($attempt['id_transaksi_gateway'] ?? '-'));
      $base['priority'] = 'urgent';
      $base['title'] = 'Bukti manual pembayaran ' . $orderNo;
      $base['sourceLabel'] = $orderNo;
      $base['orderNo'] = $attempt['nomor_pesanan'] ?? null;
      $base['impactHeadline'] = $this->rupiah($amount);
      $base['impactCaption'] = 'Rekonsiliasi tanpa API';
      $base['approveEffect'] = 'Pembayaran dikonfirmasi berdasarkan bukti dasbor resmi dan pesanan masuk antrean pemenuhan sesuai algoritma konfirmasi.';
      $base['summaryRows'] = [
        ['Jenis', $base['typeLabel']],
        ['Pesanan', $orderNo],
        ['Referensi gateway', $gatewayRef],
        ['Nominal pada bukti', $this->rupiah($amount)],
        ['Status percobaan', $attempt ? $this->paymentLabel($attempt['status_percobaan']) : 'Tidak tersedia'],
        ['Pengaju', $base['makerName']],
        ['Alasan pengajuan', $base['reason']],
        ['Dibuat', $base['createdAt']],
        ['Batas waktu pengajuan', $base['expiresAt'] ?? '-'],
        ['Hasil', $base['outcome']],
      ];
      $base['impactRows'] = [
        ['Pesanan', $orderNo],
        ['Tagihan pesanan', $attempt ? $this->rupiah((int) $attempt['nominal_tagihan_rupiah']) : '-'],
        ['Nominal pada bukti manual', $this->rupiah($amount)],
        ['Status pembayaran saat ini', $attempt ? $this->paymentLabel($attempt['status_pembayaran']) : '-'],
        ['Status pesanan saat ini', $attempt ? $this->orderLabel($attempt['status_pesanan']) : '-'],
        ['Versi pesanan', $attempt ? 'v' . $attempt['versi_kunci_optimis'] . ' (usulan: v' . ($payload['version'] ?? '-') . ')' : '-'],
        ['Jika disetujui', 'Konfirmasi bukti manual diterapkan oleh PaymentConfirmationAlgorithm::settleApprovedEvidence()'],
      ];
      $base['evidence'] = [];
      if (!empty($payload['photo']))
      {
        $base['evidence'][] = [
          'title' => 'Foto bukti dasbor payment gateway',
          'detail' => 'Bukti terunggah di penyimpanan privat. Tinjau kesesuaian referensi ' . $gatewayRef . ' dan nominal ' . $this->rupiah($amount) . '.',
          'url' => '/api/superadmin/sensitive-approvals/evidence?id=' . $id,
          'kind' => 'image',
        ];
      }
      $base['evidenceNote'] = 'Cocokkan nomor pesanan, referensi gateway, dan nominal pada foto bukti asli sebelum menyetujui.';
      $base['links'] = [
        ['label' => 'Buka Rekonsiliasi Pembayaran', 'href' => '../superadmin/payment-reconciliation.html', 'primary' => false],
      ];
      if ($attempt !== null)
      {
        $base['links'][] = ['label' => 'Buka Manajemen Pesanan', 'href' => '../staff/orders-queue.html?tab=attention&order=' . rawurlencode($attempt['nomor_pesanan']), 'primary' => false];
      }
      $versionParts[] = (string) ($attempt['status_percobaan'] ?? '');
      $versionParts[] = (string) ($attempt['versi_kunci_optimis'] ?? '');
      if ($status === 'pending' && ($attempt === null || !in_array($attempt['status_percobaan'], ['PERLU_DITINJAU', 'MENUNGGU'], true)))
      {
        $extraBlock = 'Status percobaan pembayaran sudah berubah sehingga bukti manual tidak dapat diterapkan.';
      }
    }
    elseif ($type === 'mfa-recovery')
    {
      $targetAccountId = (int) $row['id_objek_target'];
      $targetAccount = $this->row('SELECT id, nama_lengkap, email, status_akun, status_mfa_aktif FROM akun_pengguna WHERE id = ?', [$targetAccountId]);
      $targetName = $targetAccount ? $targetAccount['nama_lengkap'] : 'SuperAdmin #' . $targetAccountId;
      $maskedEmail = $targetAccount ? self::maskEmail($targetAccount['email']) : '-';
      $proofMode = (string) ($payload['identityProof'] ?? '');
      $isLostCredentials = $proofMode === 'EMAIL_ONLY_LOST_CREDENTIALS';
      $base['priority'] = 'urgent';
      $base['title'] = ($isLostCredentials ? 'Banding hilang sandi/MFA ' : 'Pemulihan MFA ') . $targetName;
      $base['sourceLabel'] = $maskedEmail;
      $base['impactHeadline'] = $isLostCredentials ? 'Reset sandi & MFA' : 'Reset MFA';
      $base['impactCaption'] = $isLostCredentials ? 'Banding hilang sandi / MFA SuperAdmin' : 'Pemulihan akun SuperAdmin';
      $base['approveEffect'] = 'MFA dan kata sandi akun target direset, seluruh sesi dicabut, dan tautan pendaftaran ulang 24 jam dikirim hanya ke email pemilik akun.';
      $proofLabel = match ($proofMode)
      {
        'PASSWORD_AND_EMAIL' => 'Kata sandi & kode verifikasi email terverifikasi',
        'EMAIL_ONLY_LOST_CREDENTIALS' => 'Kode verifikasi email 6 digit (pemohon lupa sandi / kehilangan MFA)',
        default => 'Tidak tersedia',
      };
      $base['summaryRows'] = [
        ['Jenis', $base['typeLabel']],
        ['Akun SuperAdmin target', $targetName . ' (' . $maskedEmail . ')'],
        ['Bukti identitas awal', $proofLabel],
        ['Pengaju', $base['makerName']],
        ['Alasan pengajuan', $base['reason']],
        ['Dibuat', $base['createdAt']],
        ['Batas waktu pengajuan', $base['expiresAt'] ?? '-'],
        ['Hasil', $base['outcome']],
      ];
      $base['impactRows'] = [
        ['Akun target', $targetName],
        ['Status akun saat ini', $targetAccount['status_akun'] ?? '-'],
        ['MFA aktif saat ini', $targetAccount ? ((int) $targetAccount['status_mfa_aktif'] === 1 ? 'Aktif' : 'Belum aktif') : '-'],
        ['Jika disetujui', 'Sesi aktif dicabut, kredensial/MFA lama dihapus, dan email aktivasi ulang 24 jam dikirim'],
        ['Jika ditolak', 'Kredensial, MFA, dan sesi akun tetap tidak berubah'],
      ];
      $base['evidence'] = [
        [
          'title' => $isLostCredentials ? 'Banding via verifikasi email (tanpa kata sandi)' : 'Verifikasi awal pemilik akun',
          'detail' => $isLostCredentials
            ? 'Pemilik akun mengajukan banding karena lupa kata sandi atau kehilangan kata sandi sekaligus MFA, dengan bukti kode email 6 digit. Wajib lakukan verifikasi identitas langsung (tatap muka/telepon) sebelum menyetujui.'
            : 'Pemilik akun telah membuktikan kata sandi pada sesi MFA tertunda dan kode email 6 digit. Konfirmasi identitas di luar sistem tetap wajib sebelum menyetujui.',
          'kind' => 'reference',
        ],
      ];
      $base['evidenceNote'] = $isLostCredentials
        ? 'Perhatian: pengajuan ini tidak menggunakan kata sandi lama. Pastikan Anda sudah memverifikasi langsung identitas pemilik akun sebelum menyetujui.'
        : 'Pastikan Anda telah memverifikasi langsung bahwa pemilik akun benar-benar mengajukan pemulihan MFA.';
      $base['links'] = [
        ['label' => 'Buka Akun Staf', 'href' => '../superadmin/staff-accounts.html', 'primary' => false],
      ];
      $versionParts[] = (string) ($targetAccount['status_akun'] ?? '');
      $versionParts[] = (string) ($targetAccount['status_mfa_aktif'] ?? '');
      if ($status === 'pending' && ($targetAccount === null || $targetAccount['status_akun'] !== 'AKTIF' || (int) $targetAccount['status_mfa_aktif'] !== 1))
      {
        $extraBlock = 'Status keamanan akun target telah berubah. Pemilik perlu mengajukan permintaan baru bila masih diperlukan.';
      }
    }
    elseif ($type === 'terminal-correction')
    {
      $orderId = (int) $row['id_objek_target'];
      $order = $this->row("SELECT o.id, o.nomor_pesanan, o.status_pesanan, o.status_pembayaran,
          o.status_adalah_cod, o.versi_kunci_optimis, a.nama_lengkap AS customer_name, s.status_pengiriman
        FROM pesanan o
        JOIN akun_pengguna a ON a.id = o.akun_pengguna_id
        LEFT JOIN pengiriman s ON s.id = (
          SELECT latest.id FROM pengiriman latest WHERE latest.pesanan_id = o.id
          ORDER BY latest.nomor_urut_pengiriman DESC, latest.id DESC LIMIT 1
        )
        WHERE o.id = ?", [$orderId]);
      $orderNo = (string) ($payload['orderNo'] ?? ($order['nomor_pesanan'] ?? ('Pesanan #' . $orderId)));
      $fromStatus = (string) ($payload['fromStatus'] ?? '');
      $targetStatus = (string) ($payload['targetStatus'] ?? '');
      $reference = (string) ($payload['reference'] ?? '-');
      $originalEvent = is_array($payload['originalEvent'] ?? null) ? $payload['originalEvent'] : null;
      $originalEventId = $payload['originalEventId'] ?? null;

      $base['priority'] = 'urgent';
      $base['title'] = 'Koreksi status akhir ' . $orderNo;
      $base['sourceLabel'] = $orderNo;
      $base['orderNo'] = $orderNo;
      $base['impactHeadline'] = $this->orderLabel($targetStatus);
      $base['impactCaption'] = 'Dari ' . $this->orderLabel($fromStatus);
      $base['approveEffect'] = 'Menambahkan catatan koreksi T-19 tertaut pada riwayat asli dan memperbarui status pesanan ke '
        . $this->orderLabel($targetStatus) . '. Pembayaran, stok, pengiriman, dan riwayat lama tidak diubah.';
      $base['summaryRows'] = [
        ['Jenis', $base['typeLabel']],
        ['Pesanan', $orderNo . (isset($payload['customerName']) ? ' — ' . $payload['customerName'] : '')],
        ['Perubahan status', $this->orderLabel($fromStatus) . ' → ' . $this->orderLabel($targetStatus)],
        ['Rujukan pemeriksaan', $reference],
        ['Pengaju', $base['makerName']],
        ['Alasan pengajuan', $base['reason']],
        ['Dibuat', $base['createdAt']],
        ['Hasil', $base['outcome']],
      ];
      $base['impactRows'] = [
        ['Status asal saat diajukan', $this->orderLabel($fromStatus)],
        ['Status saat ini di database', $order ? $this->orderLabel($order['status_pesanan']) : 'Tidak tersedia'],
        ['Status usulan', $this->orderLabel($targetStatus)],
        ['Riwayat asli yang dirujuk', $originalEventId !== null ? 'Riwayat #' . $originalEventId : 'Snapshot pesanan'],
        ['Pembayaran tetap', $this->paymentLabel((string) ($payload['paymentStatus'] ?? ($order['status_pembayaran'] ?? '')))],
        ['Pengiriman tetap', $this->shippingLabel((string) ($payload['shippingStatus'] ?? ($order['status_pengiriman'] ?? 'BELUM_DISERAHKAN')))],
        ['Dampak stok dan refund', 'Tidak dijalankan otomatis'],
        ['Versi pesanan', $order ? 'v' . $order['versi_kunci_optimis'] . ' (usulan: v' . ($payload['orderVersion'] ?? '-') . ')' : '-'],
      ];
      $base['evidence'] = [
        [
          'title' => 'Rujukan catatan riwayat asli',
          'detail' => $originalEvent !== null
            ? ('ID #' . $originalEvent['id'] . ' · ' . $originalEvent['transition'] . ' · '
              . $this->orderLabel($originalEvent['toStatus']) . ' · ' . ($originalEvent['reason'] ?: '-')
              . ' · Pelaku: ' . ($originalEvent['actorName'] ?: $originalEvent['actorType']))
            : 'Pesanan belum memiliki baris transisi sebelumnya; koreksi ditautkan ke snapshot pesanan.',
          'kind' => 'reference',
        ],
        [
          'title' => 'Rujukan pemeriksaan internal',
          'detail' => $reference,
          'kind' => 'reference',
        ],
      ];
      $base['evidenceNote'] = 'Koreksi T-19 tidak menimpa riwayat lama dan tidak mengubah status pembayaran tanpa bukti gateway.';
      $base['links'] = [
        ['label' => 'Buka detail pesanan', 'href' => '../staff/orders-queue.html?tab=all&order=' . rawurlencode($orderNo), 'primary' => false],
      ];
      $versionParts[] = (string) ($order['status_pesanan'] ?? '');
      $versionParts[] = (string) ($order['versi_kunci_optimis'] ?? '');
      if ($status === 'pending')
      {
        if ($order === null)
        {
          $extraBlock = 'Pesanan target tidak ditemukan.';
        }
        elseif ($order['status_pesanan'] !== $fromStatus || (int) $order['versi_kunci_optimis'] !== (int) ($payload['orderVersion'] ?? 0)
          || $order['status_pembayaran'] !== (string) ($payload['paymentStatus'] ?? ''))
        {
          $extraBlock = 'Pesanan sudah berubah sejak usulan dibuat. Tolak pengajuan ini lalu ajukan ulang dari kondisi terbaru.';
        }
      }
    }
    else
    {
      $base['title'] = 'Prosedur darurat sistem #' . $id;
      $base['sourceLabel'] = $target . ' #' . $row['id_objek_target'];
      $base['impactHeadline'] = 'Prosedur darurat';
      $base['impactCaption'] = 'Eksekusi CLI terkontrol';
      $base['summaryRows'] = [
        ['Jenis', $base['typeLabel']],
        ['Objek target', $target . ' #' . $row['id_objek_target']],
        ['Pengaju', $base['makerName']],
        ['Alasan', $base['reason']],
        ['Dibuat', $base['createdAt']],
        ['Hasil', $base['outcome']],
      ];
      $base['impactRows'] = [
        ['Prosedur', 'Operasi darurat sistem Bagian 13.6 dijalankan lewat prosedur CLI/migrasi tertinjau.'],
      ];
      $extraBlock = 'Prosedur darurat sistem tidak dieksekusi langsung melalui antarmuka web.';
    }

    $base['version'] = substr(hash('sha256', implode('|', $versionParts)), 0, 16);
    [$canApprove, $approvalBlock, $canReject, $rejectionBlock] = $this->decisionGates($status, $makerId, $actorId, $extraBlock, $type === 'emergency');
    $base['canApprove'] = $canApprove;
    $base['approvalBlock'] = $approvalBlock;
    $base['canReject'] = $canReject;
    $base['rejectionBlock'] = $rejectionBlock;

    if ($includeActivity)
    {
      $base['activity'] = $this->sensitiveActivity($row, $payload);
    }

    return $base;
  }

  private function hydrateRefundRow(array $row, array $actor, array $thresholds, bool $includeActivity): array
  {
    $id = (int) $row['id'];
    $orderId = (int) $row['pesanan_id'];
    $amount = (int) $row['total_nominal_refund_rupiah'];
    $productAmount = (int) $row['nominal_refund_produk_rupiah'];
    $shippingAmount = (int) $row['nominal_refund_ongkir_rupiah'];
    $verifiedPaid = (int) ($row['nominal_dibayar_terverifikasi_rupiah'] ?? 0);
    $otherReserved = (int) $this->row("SELECT COALESCE(SUM(total_nominal_refund_rupiah), 0) AS total
      FROM pengembalian_dana WHERE pesanan_id = ? AND status_refund <> 'DITOLAK' AND id <> ?", [$orderId, $id])['total'];
    $remainingRight = max(0, $verifiedPaid - $otherReserved);
    $makerId = $row['diajukan_oleh_akun_id'] === null ? 0 : (int) $row['diajukan_oleh_akun_id'];
    $actorId = (int) $actor['id'];
    $rawStatus = $row['status_refund'];
    $status = match ($rawStatus)
    {
      'DIAJUKAN' => 'pending',
      'DITOLAK' => 'rejected',
      default => 'approved',
    };
    $aboveLimit = $amount > $thresholds['refundLimitRupiah'];
    $causeLabel = self::REFUND_CAUSE_LABELS[$row['sebab_refund']] ?? $row['sebab_refund'];
    $refundStatusLabel = self::REFUND_STATUS_LABELS[$rawStatus] ?? $rawStatus;

    $outcome = match ($rawStatus)
    {
      'DIAJUKAN' => $aboveLimit
        ? 'Menunggu keputusan SuperAdmin berbeda (nominal melebihi batas Admin P-18 ' . $this->rupiah($thresholds['refundLimitRupiah']) . ').'
        : 'Menunggu keputusan staf berbeda (maker-checker BR-17).',
      'DITOLAK' => 'Ditolak' . ($row['checker_name'] ? ' oleh ' . $row['checker_name'] : '')
        . ($row['dasar_atau_alasan_keputusan'] ? ': ' . $row['dasar_atau_alasan_keputusan'] : '.'),
      'BERHASIL' => 'Disetujui dan dana refund telah terkonfirmasi berhasil di payment gateway.',
      'GAGAL' => 'Disetujui, namun eksekusi gateway gagal dan masuk antrean penanganan manual.',
      default => 'Disetujui (' . $refundStatusLabel . '). Pencairan dana mengikuti konfirmasi payment gateway.',
    };

    $extraBlock = null;
    if ($status === 'pending')
    {
      if ($row['status_pembayaran'] === 'SENGKETA')
      {
        $extraBlock = 'Pembayaran pesanan sedang dalam status Sengketa. Keputusan refund ditahan.';
      }
      elseif ($amount > $remainingRight)
      {
        $extraBlock = 'Nominal refund melebihi sisa dana pembayaran terverifikasi yang tersedia (' . $this->rupiah($remainingRight) . ').';
      }
    }

    [$canApprove, $approvalBlock, $canReject, $rejectionBlock] = $this->decisionGates($status, $makerId, $actorId, $extraBlock, false);

    $version = substr(hash('sha256', implode('|', [
      'ref',
      $id,
      $rawStatus,
      (string) $row['versi_kunci_optimis'],
      (string) ($row['waktu_disetujui'] ?? ''),
      (string) $otherReserved,
    ])), 0, 16);

    $evidence = [
      [
        'title' => 'Referensi transaksi pembayaran asal',
        'detail' => 'Referensi gateway: ' . $row['id_transaksi_gateway'] . ' · Metode: ' . $row['metode_pembayaran']
          . ' · Dana terverifikasi: ' . $this->rupiah($verifiedPaid),
        'kind' => 'reference',
      ],
    ];
    if (!empty($row['nomor_tiket_komplain']))
    {
      $evidence[] = [
        'title' => 'Tiket komplain terkait',
        'detail' => $row['nomor_tiket_komplain'] . ' — sebab refund: ' . $causeLabel,
        'kind' => 'reference',
      ];
    }
    if (!empty($row['referensi_refund_gateway']))
    {
      $evidence[] = [
        'title' => 'Referensi refund gateway',
        'detail' => $row['referensi_refund_gateway'] . ' · Status eksekusi: ' . $refundStatusLabel,
        'kind' => 'reference',
      ];
    }

    $record = [
      'id' => 'ref-' . $id,
      'code' => $row['nomor_referensi_refund'],
      'type' => 'refund',
      'typeLabel' => self::TYPE_LABELS['refund'],
      'status' => $status,
      'statusLabel' => self::STATUS_LABELS[$status],
      'priority' => ($aboveLimit || $rawStatus === 'GAGAL' || !empty($row['komplain_id'])) ? 'urgent' : 'normal',
      'title' => ($aboveLimit ? 'Refund di atas P-18 — ' : 'Refund pesanan — ') . $row['nomor_pesanan'],
      'sourceLabel' => $row['nomor_pesanan'],
      'orderNo' => $row['nomor_pesanan'],
      'impactHeadline' => $this->rupiah($amount),
      'impactCaption' => $aboveLimit ? 'Refund (> P-18 · khusus SuperAdmin)' : 'Refund manual (maker-checker)',
      'makerId' => $makerId,
      'makerName' => $row['maker_name'] ?? 'Staf / Sistem',
      'makerRole' => $row['maker_role'] ?? 'SYSTEM',
      'checkerId' => $row['disetujui_oleh_akun_id'] === null ? null : (int) $row['disetujui_oleh_akun_id'],
      'checkerName' => $row['checker_name'],
      'reason' => $causeLabel . (!empty($row['dasar_atau_alasan_keputusan']) ? ' — ' . $row['dasar_atau_alasan_keputusan'] : ''),
      'decisionReason' => $status === 'pending' ? null : $row['dasar_atau_alasan_keputusan'],
      'createdAt' => $this->iso($row['dibuat_pada']),
      'decidedAt' => $this->iso($row['waktu_disetujui'] ?? ($rawStatus === 'DITOLAK' ? $row['diperbarui_pada'] : null)),
      'executedAt' => $this->iso($row['waktu_berhasil_atau_selesai']),
      'expiresAt' => null,
      'version' => $version,
      'canApprove' => $canApprove,
      'approvalBlock' => $approvalBlock,
      'canReject' => $canReject,
      'rejectionBlock' => $rejectionBlock,
      'requiresIdentityVerification' => false,
      'minReasonLength' => 5,
      'outcome' => $outcome,
      'approveEffect' => 'Hak refund disetujui dan status pembayaran pesanan menjadi Refund Diproses. Pencairan dana dijalankan terpisah melalui payment gateway.',
      'rejectEffect' => 'Pengajuan refund ditutup sebagai ditolak. Dana tidak dikembalikan dan tidak dikirim ke payment gateway.',
      'summaryRows' => [
        ['Jenis', $aboveLimit ? 'Refund di atas P-18 (khusus SuperAdmin)' : 'Refund manual (maker-checker)'],
        ['Nomor referensi', $row['nomor_referensi_refund']],
        ['Pesanan', $row['nomor_pesanan'] . ' (' . $this->orderLabel($row['status_pesanan']) . ')'],
        ['Sebab refund', $causeLabel],
        ['Nominal diajukan', $this->rupiah($amount) . ' (produk ' . $this->rupiah($productAmount) . ', ongkir ' . $this->rupiah($shippingAmount) . ')'],
        ['Status eksekusi refund', $refundStatusLabel],
        ['Pengaju', $row['maker_name'] ?? 'Staf / Sistem'],
        ['Dibuat', $this->iso($row['dibuat_pada'])],
        ['Hasil', $outcome],
      ],
      'impactRows' => [
        ['Nominal pengajuan', $this->rupiah($amount)],
        ['Dana pembayaran terverifikasi', $this->rupiah($verifiedPaid)],
        ['Sisa hak refund pada pesanan', $this->rupiah($remainingRight)],
        ['Batas persetujuan Admin (P-18)', $this->rupiah($thresholds['refundLimitRupiah'])],
        ['Status pembayaran pesanan', $this->paymentLabel($row['status_pembayaran'])],
        ['Jika disetujui', 'Status refund menjadi Disetujui dan pembayaran menjadi Refund Diproses; pencairan menunggu gateway'],
        ['Jika ditolak', 'Dana tidak dicairkan; pengajuan refund ditutup sebagai Ditolak'],
      ],
      'evidence' => $evidence,
      'evidenceNote' => 'Persetujuan refund menetapkan hak pengembalian dana; konfirmasi dana cair tetap berasal dari payment gateway.',
      'links' => [
        ['label' => 'Buka Manajemen Pesanan', 'href' => '../staff/orders-queue.html?tab=all&order=' . rawurlencode($row['nomor_pesanan']), 'primary' => false],
      ],
      'activity' => [],
    ];

    if ($includeActivity)
    {
      $record['activity'] = $this->refundActivity($row, $causeLabel, $refundStatusLabel);
    }

    return $record;
  }

  private function decisionGates(string $status, int $makerId, int $actorId, ?string $extraBlock, bool $readOnly): array
  {
    if ($readOnly)
    {
      return [false, $extraBlock ?? 'Operasi ini hanya dapat ditinjau di pusat persetujuan.', false, $extraBlock ?? 'Operasi ini tidak dapat ditolak dari halaman ini.'];
    }
    if ($status === 'expired')
    {
      $message = 'Pengajuan sudah melewati batas waktu 24 jam dan kedaluwarsa.';
      return [false, $message, false, $message];
    }
    if ($status !== 'pending')
    {
      $message = 'Pengajuan ini sudah memiliki keputusan akhir.';
      return [false, $message, false, $message];
    }
    if ($makerId > 0 && $makerId === $actorId)
    {
      $message = 'Pengaju tidak dapat memutuskan usulannya sendiri (maker-checker D-18/BR-17). Diperlukan SuperAdmin berbeda.';
      return [false, $message, false, $message];
    }
    if ($extraBlock !== null)
    {
      return [false, $extraBlock, true, null];
    }
    return [true, null, true, null];
  }

  private function listProjection(array $item): array
  {
    return [
      'id' => $item['id'],
      'code' => $item['code'],
      'type' => $item['type'],
      'typeLabel' => $item['typeLabel'],
      'title' => $item['title'],
      'sourceLabel' => $item['sourceLabel'],
      'orderNo' => $item['orderNo'],
      'impactHeadline' => $item['impactHeadline'],
      'impactCaption' => $item['impactCaption'],
      'makerId' => $item['makerId'],
      'makerName' => $item['makerName'],
      'status' => $item['status'],
      'statusLabel' => $item['statusLabel'],
      'priority' => $item['priority'],
      'canApprove' => $item['canApprove'],
      'canReject' => $item['canReject'],
      'createdAt' => $item['createdAt'],
      'version' => $item['version'],
    ];
  }

  private function projectTerminalOrder(array $row): array
  {
    $orderId = (int) $row['id'];
    $latestEvent = $this->latestOrderEvent($orderId);
    $pending = $this->row("SELECT id FROM persetujuan_operasi_sensitif
      WHERE jenis_operasi = 'KOREKSI_STATUS_TERMINAL_T19' AND jenis_objek_target = 'pesanan'
        AND id_objek_target = ? AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'
      ORDER BY id DESC LIMIT 1", [$orderId]);
    $corrections = $this->rows("SELECT s.id AS approval_id, s.alasan_tertulis_pengajuan, s.catatan_penyetuju_kedua,
        s.usulan_perubahan_json, s.waktu_diputuskan,
        maker.nama_lengkap AS maker_name, checker.nama_lengkap AS checker_name
      FROM persetujuan_operasi_sensitif s
      JOIN akun_pengguna maker ON maker.id = s.pengaju_akun_id
      LEFT JOIN akun_pengguna checker ON checker.id = s.penyetuju_kedua_akun_id
      WHERE s.jenis_operasi = 'KOREKSI_STATUS_TERMINAL_T19' AND s.jenis_objek_target = 'pesanan'
        AND s.id_objek_target = ? AND s.status_persetujuan = 'DISETUJUI_DAN_DIEKSEKUSI'
      ORDER BY s.id DESC LIMIT 20", [$orderId]);

    $projectedCorrections = [];
    foreach ($corrections as $entry)
    {
      $data = json_decode($entry['usulan_perubahan_json'] ?? '{}', true) ?: [];
      $projectedCorrections[] = [
        'requestId' => 'sen-' . $entry['approval_id'],
        'code' => self::sensitiveCode((int) $entry['approval_id']),
        'before' => $data['fromStatus'] ?? '',
        'beforeLabel' => $this->orderLabel((string) ($data['fromStatus'] ?? '')),
        'after' => $data['targetStatus'] ?? '',
        'afterLabel' => $this->orderLabel((string) ($data['targetStatus'] ?? '')),
        'reference' => $data['reference'] ?? '',
        'reason' => $entry['alasan_tertulis_pengajuan'],
        'decisionReason' => $entry['catatan_penyetuju_kedua'],
        'originalEventId' => $data['originalEventId'] ?? null,
        'maker' => $entry['maker_name'],
        'checker' => $entry['checker_name'] ?? '-',
        'at' => $this->iso($entry['waktu_diputuskan']),
      ];
    }

    $allowed = $this->allowedCorrectionTargets($row);
    $recoveryFromCorrection = $this->isRecoveryFromCorrection($row);
    $blockReason = $this->correctionBlockReason($row, $allowed);
    return [
      'orderId' => $orderId,
      'orderNo' => $row['nomor_pesanan'],
      'customerName' => $row['customer_name'],
      'status' => $row['status_pesanan'],
      'statusLabel' => $this->orderLabel($row['status_pesanan']),
      'isTerminal' => $this->isCorrectionEligible($row),
      'isRecoveryFromCorrection' => $recoveryFromCorrection,
      'previousStatusLabel' => !empty($row['status_sebelum_penanganan']) ? $this->orderLabel((string) $row['status_sebelum_penanganan']) : null,
      'correctionBlockReason' => $blockReason,
      'paymentStatus' => $row['status_pembayaran'],
      'paymentLabel' => $this->paymentLabel($row['status_pembayaran']),
      'shippingStatus' => $row['status_pengiriman'] ?? 'BELUM_DISERAHKAN',
      'shippingLabel' => $this->shippingLabel($row['status_pengiriman'] ?? 'BELUM_DISERAHKAN'),
      'totalRupiah' => (int) $row['total_tagihan_rupiah'],
      'version' => (int) $row['versi_kunci_optimis'],
      'latestEvent' => $latestEvent,
      'pendingApprovalId' => $pending !== null ? 'sen-' . $pending['id'] : null,
      'allowedTargets' => array_map(fn (string $code): array => [
        'value' => $code,
        'label' => $this->orderLabel($code),
      ], $allowed),
      'corrections' => $projectedCorrections,
    ];
  }

  private function isRecoveryFromCorrection(array $order): bool
  {
    return ($order['status_pesanan'] ?? '') === 'PERLU_PENANGANAN'
      && in_array($order['status_sebelum_penanganan'] ?? '', ['SELESAI', 'DIBATALKAN'], true)
      && !empty($order['has_t19']);
  }

  private function isCorrectionEligible(array $order): bool
  {
    return in_array($order['status_pesanan'] ?? '', ['SELESAI', 'DIBATALKAN'], true)
      || $this->isRecoveryFromCorrection($order);
  }

  private function allowedCorrectionTargets(array $order): array
  {
    $current = $order['status_pesanan'];
    $payment = $order['status_pembayaran'];
    $paidOrCod = in_array($payment, self::PAID_PAYMENT_STATUSES, true)
      || ((int) ($order['status_adalah_cod'] ?? 0) === 1 && $payment === 'MENUNGGU');

    if ($this->isRecoveryFromCorrection($order))
    {
      $targets = [(string) $order['status_sebelum_penanganan']];
      if ($paidOrCod)
      {
        foreach (['SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'DIKIRIM', 'TERKIRIM', 'SELESAI', 'DIBATALKAN'] as $candidate)
        {
          if (!in_array($candidate, $targets, true))
          {
            $targets[] = $candidate;
          }
        }
      }
      return $targets;
    }

    if (!in_array($current, ['SELESAI', 'DIBATALKAN'], true))
    {
      return [];
    }

    if ($current === 'SELESAI')
    {
      return ['TERKIRIM', 'DIBATALKAN'];
    }

    if ($paidOrCod)
    {
      return ['SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'DIKIRIM', 'TERKIRIM', 'SELESAI'];
    }

    // Sesuai Bagian 8.8 & 8.9 (5): pesanan dibatalkan dengan pembayaran belum lunas
    // tidak boleh dikoreksi ke status pemenuhan atau PH-06 buntu sebelum pembayaran diverifikasi gateway.
    return [];
  }

  private function correctionBlockReason(array $order, array $allowed): ?string
  {
    if ($allowed !== [])
    {
      return null;
    }
    if (($order['status_pesanan'] ?? '') === 'DIBATALKAN')
    {
      return 'Pembayaran pesanan ini berstatus ' . $this->paymentLabel((string) $order['status_pembayaran'])
        . ' (belum terverifikasi lunas). Sesuai aturan 8.9, koreksi status pesanan tidak dapat dilakukan sebelum pembayaran diverifikasi melalui Rekonsiliasi Pembayaran.';
    }
    return 'Pesanan tidak memiliki status tujuan koreksi yang valid untuk kondisi pembayaran saat ini.';
  }

  private function latestOrderEvent(int $orderId): ?array
  {
    $row = $this->row("SELECT r.id, r.kode_transisi, r.status_pesanan_asal, r.status_pesanan_tujuan,
        r.jenis_pelaku, r.alasan_transisi, r.dibuat_pada, a.nama_lengkap AS actor_name
      FROM riwayat_status_pesanan r
      LEFT JOIN akun_pengguna a ON a.id = r.pelaku_akun_id
      WHERE r.pesanan_id = ?
      ORDER BY r.id DESC LIMIT 1", [$orderId]);
    if ($row === null)
    {
      return null;
    }
    return [
      'id' => (int) $row['id'],
      'transition' => $row['kode_transisi'],
      'fromStatus' => $row['status_pesanan_asal'],
      'toStatus' => $row['status_pesanan_tujuan'],
      'actorType' => $row['jenis_pelaku'],
      'actorName' => $row['actor_name'] ?? $this->humanize($row['jenis_pelaku']),
      'reason' => $row['alasan_transisi'],
      'at' => $this->iso($row['dibuat_pada']),
    ];
  }

  private function sensitiveActivity(array $row, array $payload): array
  {
    $events = [
      [
        'title' => 'Pengajuan dibuat',
        'detail' => $row['alasan_tertulis_pengajuan'],
        'actor' => $row['maker_name'],
        'at' => $this->iso($row['dibuat_pada']),
      ],
    ];
    if ($row['waktu_diputuskan'] !== null)
    {
      $events[] = [
        'title' => $row['status_persetujuan'] === 'DISETUJUI_DAN_DIEKSEKUSI'
          ? 'Disetujui dan dieksekusi' : ($row['status_persetujuan'] === 'DITOLAK' ? 'Pengajuan ditolak' : 'Status diperbarui'),
        'detail' => $row['catatan_penyetuju_kedua'] ?? '-',
        'actor' => $row['checker_name'] ?? 'SuperAdmin',
        'at' => $this->iso($row['waktu_diputuskan']),
      ];
    }

    $auditRows = $this->rows("SELECT l.waktu_kejadian, l.kode_tindakan, l.alasan_tindakan, l.hasil_tindakan,
        a.nama_lengkap AS actor_name
      FROM vw_log_audit l
      LEFT JOIN akun_pengguna a ON a.id = l.pelaku_akun_id
      WHERE (l.jenis_objek = 'persetujuan_operasi_sensitif' AND l.id_objek = ?)
         OR (l.jenis_objek = ? AND l.id_objek = ? AND JSON_UNQUOTE(JSON_EXTRACT(l.nilai_sesudah_json, '$.approvalId')) = ?)
         OR (l.jenis_objek = 'akun_pengguna' AND l.id_objek = ? AND JSON_UNQUOTE(JSON_EXTRACT(l.nilai_sesudah_json, '$.requestId')) = ?)
      ORDER BY l.id DESC LIMIT 20", [
        (string) $row['id'],
        $row['jenis_objek_target'],
        (string) $row['id_objek_target'],
        (string) $row['id'],
        (string) $row['id_objek_target'],
        (string) $row['id'],
      ]);
    foreach ($auditRows as $audit)
    {
      $events[] = [
        'title' => 'Audit: ' . $audit['kode_tindakan'] . ' (' . $audit['hasil_tindakan'] . ')',
        'detail' => $audit['alasan_tindakan'] ?? 'Tercatat pada rantai audit log.',
        'actor' => $audit['actor_name'] ?? 'Sistem',
        'at' => $this->iso($audit['waktu_kejadian']),
      ];
    }
    usort($events, static fn (array $left, array $right): int => strcmp((string) $right['at'], (string) $left['at']));
    return $events;
  }

  private function refundActivity(array $row, string $causeLabel, string $refundStatusLabel): array
  {
    $events = [
      [
        'title' => 'Refund diajukan (' . $row['nomor_referensi_refund'] . ')',
        'detail' => $causeLabel . ' — ' . $this->rupiah((int) $row['total_nominal_refund_rupiah']),
        'actor' => $row['maker_name'] ?? 'Staf / Sistem',
        'at' => $this->iso($row['dibuat_pada']),
      ],
    ];
    if ($row['status_refund'] !== 'DIAJUKAN')
    {
      $events[] = [
        'title' => 'Keputusan refund: ' . $refundStatusLabel,
        'detail' => $row['dasar_atau_alasan_keputusan'],
        'actor' => $row['checker_name'] ?? 'Staf berwenang',
        'at' => $this->iso($row['waktu_disetujui'] ?? $row['diperbarui_pada']),
      ];
    }
    if ($row['waktu_berhasil_atau_selesai'] !== null)
    {
      $events[] = [
        'title' => 'Konfirmasi refund berhasil dari gateway',
        'detail' => 'Referensi gateway: ' . ($row['referensi_refund_gateway'] ?? '-'),
        'actor' => 'Gateway Pembayaran',
        'at' => $this->iso($row['waktu_berhasil_atau_selesai']),
      ];
    }
    $auditRows = $this->rows("SELECT l.waktu_kejadian, l.kode_tindakan, l.alasan_tindakan, l.hasil_tindakan,
        a.nama_lengkap AS actor_name
      FROM vw_log_audit l
      LEFT JOIN akun_pengguna a ON a.id = l.pelaku_akun_id
      WHERE (l.jenis_objek = 'pengembalian_dana' AND l.id_objek = ?)
         OR (l.jenis_objek = 'pesanan' AND l.id_objek = ? AND l.kode_tindakan IN ('ORDER_AFTERCARE_UPDATED', 'ORDER_REFUND_CONFIRMED'))
      ORDER BY l.id DESC LIMIT 15", [(string) $row['id'], (string) $row['pesanan_id']]);
    foreach ($auditRows as $audit)
    {
      $events[] = [
        'title' => 'Audit: ' . $audit['kode_tindakan'] . ' (' . $audit['hasil_tindakan'] . ')',
        'detail' => $audit['alasan_tindakan'] ?? 'Tercatat pada rantai audit log.',
        'actor' => $audit['actor_name'] ?? 'Sistem',
        'at' => $this->iso($audit['waktu_kejadian']),
      ];
    }
    usort($events, static fn (array $left, array $right): int => strcmp((string) $right['at'], (string) $left['at']));
    return $events;
  }

  private function verifySuperAdminPassword(PDO $connection, int $actorId, string $password): void
  {
    $stmt = $connection->prepare("SELECT hash_kata_sandi FROM akun_pengguna
      WHERE id = ? AND peran = 'SUPERADMIN' AND status_akun = 'AKTIF' AND status_mfa_aktif = 1 FOR UPDATE");
    $stmt->execute([$actorId]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$account || !(new PasswordHasher())->verify($password, (string) ($account['hash_kata_sandi'] ?? '')))
    {
      throw new HttpException(401, 'REAUTHENTICATION_REQUIRED', 'Kata sandi SuperAdmin tidak cocok.');
    }
  }

  private function thresholds(): array
  {
    $store = new SystemParameterStore($this->connection);
    return [
      'refundLimitRupiah' => (int) ($store->value('P-18')['rupiah'] ?? 500000),
      'stockLimitUnits' => (int) ($store->value('P-23')['units'] ?? 20),
    ];
  }

  private function requireSuperAdmin(array $actor): void
  {
    if (($actor['peran'] ?? '') !== 'SUPERADMIN')
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Pusat Persetujuan Sensitif hanya tersedia untuk SuperAdmin.');
    }
  }

  private function parseId(string $id): array
  {
    if (!preg_match('/^(sen|ref)-([1-9][0-9]{0,18})$/D', $id, $matches))
    {
      throw new HttpException(404, 'APPROVAL_NOT_FOUND', 'Pengajuan persetujuan tidak ditemukan.');
    }
    return [$matches[1], (int) $matches[2]];
  }

  private function defaultOutcome(string $status, ?string $checker, ?string $decisionReason, bool $expiredByTime): string
  {
    return match ($status)
    {
      'pending' => 'Menunggu pemeriksaan dan keputusan SuperAdmin berbeda.',
      'approved' => 'Disetujui dan diterapkan' . ($checker ? ' oleh ' . $checker : '')
        . ($decisionReason ? ': ' . $decisionReason : '.'),
      'rejected' => 'Ditolak' . ($checker ? ' oleh ' . $checker : '')
        . ($decisionReason ? ': ' . $decisionReason : '.'),
      'expired' => $expiredByTime
        ? 'Melewati batas waktu 24 jam sebelum diputuskan.'
        : 'Pengajuan kedaluwarsa dan tidak lagi berlaku.',
      default => 'Menunggu keputusan.',
    };
  }

  private function formatMinor(int $minor): string
  {
    $sign = $minor < 0 ? '-' : '';
    $abs = abs($minor);
    $whole = intdiv($abs, 100);
    $fraction = $abs % 100;
    if ($fraction === 0)
    {
      return $sign . number_format($whole, 0, ',', '.');
    }
    return $sign . number_format($whole, 0, ',', '.') . ',' . rtrim(str_pad((string) $fraction, 2, '0', STR_PAD_LEFT), '0');
  }

  private function rupiah(int $amount): string
  {
    return 'Rp ' . number_format($amount, 0, ',', '.');
  }

  private function orderLabel(string $code): string
  {
    return self::ORDER_STATUS_LABELS[$code] ?? $this->humanize($code);
  }

  private function paymentLabel(string $code): string
  {
    return self::PAYMENT_STATUS_LABELS[$code] ?? $this->humanize($code);
  }

  private function shippingLabel(string $code): string
  {
    return self::SHIPPING_STATUS_LABELS[$code] ?? $this->humanize($code);
  }

  private function humanize(string $code): string
  {
    return ucwords(str_replace('_', ' ', strtolower($code)));
  }

  private function iso(?string $value): ?string
  {
    return $value === null ? null : str_replace(' ', 'T', $value) . 'Z';
  }

  private function positiveInt(mixed $value, int $fallback): int
  {
    if (is_int($value) && $value > 0)
    {
      return $value;
    }
    return is_string($value) && preg_match('/^[1-9][0-9]{0,8}$/D', $value) === 1 ? (int) $value : $fallback;
  }

  private static function maskEmail(string $email): string
  {
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2)
    {
      return '***';
    }
    $local = $parts[0];
    $prefix = mb_substr($local, 0, min(2, mb_strlen($local, 'UTF-8')), 'UTF-8');
    return $prefix . '***@' . $parts[1];
  }

  private function rows(string $sql, array $values = []): array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }

  private function row(string $sql, array $values = []): ?array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
  }
}
