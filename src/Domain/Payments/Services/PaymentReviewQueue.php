<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Payments\Services;

use PDO;
use RylvaGreen\Domain\Audit\Services\SensitiveApprovalService;
use RylvaGreen\Http\HttpException;

final class PaymentReviewQueue
{
  private const OPEN_CONDITION = "p.nama_penyedia_gateway <> 'COD_INTERNAL' AND (
      p.status_percobaan = 'PERLU_DITINJAU'
      OR (o.status_pesanan = 'PERLU_PENANGANAN' AND o.kode_perlu_penanganan IN ('PH_01', 'PH_02', 'PH_03'))
      OR (o.status_pesanan = 'MENUNGGU_PEMBAYARAN' AND p.status_percobaan = 'MENUNGGU'
        AND o.waktu_batas_pembayaran <= UTC_TIMESTAMP()))";
  private const FROM = ' FROM percobaan_pembayaran_pesanan p JOIN pesanan o ON o.id = p.pesanan_id WHERE ' . self::OPEN_CONDITION;
  private const FIELDS = 'SELECT p.id, p.pesanan_id, p.id_transaksi_gateway, p.status_percobaan, p.nama_penyedia_gateway,
    p.metode_pembayaran, p.nominal_tagihan_rupiah, p.nominal_dibayar_terverifikasi_rupiah, p.mata_uang,
    p.dibuat_pada, p.diperbarui_pada, o.nomor_pesanan, o.status_pesanan, o.status_pembayaran,
    o.kode_perlu_penanganan, o.waktu_batas_pembayaran, o.batas_waktu_tindakan_awal_ph, o.versi_kunci_optimis';
  private const VALID_FILTERS = ['all', 'review', 'awaiting', 'resolved', 'urgent'];
  private const UNAVAILABLE_RESULTS = ['UNAVAILABLE', 'TIMEOUT', 'RATE_LIMITED'];
  private const CHECK_LABELS = [
    'none' => 'Belum diperiksa',
    'match' => 'Data cocok',
    'mismatch' => 'Data berbeda',
    'pending' => 'Masih menunggu',
    'unavailable' => 'API tidak tersedia',
  ];

  public function __construct(private readonly PDO $connection)
  {
  }

  public function page(
    string $search,
    int $page,
    string $filter = 'all',
    string $sort = 'newest',
    int $pageSize = 20,
    bool $includeResolved = false
  ): array
  {
    $filter = in_array($filter, self::VALID_FILTERS, true) ? $filter : 'all';
    $sort = $sort === 'attention' ? 'attention' : 'newest';
    $pageSize = max(1, min($pageSize, 50));

    $rows = $this->loadCases($includeResolved || $filter === 'resolved');
    $hydrated = $this->hydrateMany($rows);

    $summary = [
      'review' => 0,
      'awaiting' => 0,
      'resolved' => 0,
      'urgent' => 0,
    ];
    foreach ($hydrated as $item)
    {
      if ($item['caseStatus'] === 'review')
      {
        $summary['review']++;
      }
      elseif ($item['caseStatus'] === 'awaiting')
      {
        $summary['awaiting']++;
      }
      elseif ($item['caseStatus'] === 'resolved')
      {
        $summary['resolved']++;
      }
      if ($item['priority'] === 'urgent' && $item['caseStatus'] !== 'resolved')
      {
        $summary['urgent']++;
      }
    }

    $needle = mb_strtolower(trim($search), 'UTF-8');
    $filtered = array_values(array_filter($hydrated, static function (array $item) use ($needle, $filter): bool
    {
      $matchesFilter = match ($filter)
      {
        'review' => $item['caseStatus'] === 'review',
        'awaiting' => $item['caseStatus'] === 'awaiting',
        'resolved' => $item['caseStatus'] === 'resolved',
        'urgent' => $item['priority'] === 'urgent' && $item['caseStatus'] !== 'resolved',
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
        $item['orderNo'],
        $item['reference'],
        $item['method'],
        $item['case'] ?? '',
      ]), 'UTF-8');
      return str_contains($haystack, $needle);
    }));

    usort($filtered, static function (array $left, array $right) use ($sort): int
    {
      if ($sort === 'attention')
      {
        $openDiff = (int) ($right['caseStatus'] !== 'resolved') <=> (int) ($left['caseStatus'] !== 'resolved');
        if ($openDiff !== 0)
        {
          return $openDiff;
        }
        $urgentDiff = (int) ($right['priority'] === 'urgent') <=> (int) ($left['priority'] === 'urgent');
        if ($urgentDiff !== 0)
        {
          return $urgentDiff;
        }
      }
      $timeDiff = strcmp($right['updatedAt'], $left['updatedAt']);
      return $timeDiff !== 0 ? $timeDiff : ((int) $right['id'] <=> (int) $left['id']);
    });

    $total = count($filtered);
    $pages = max(1, (int) ceil($total / $pageSize));
    $page = max(1, min($page, $pages));
    $items = array_slice($filtered, ($page - 1) * $pageSize, $pageSize);

    return [
      'items' => $items,
      'summary' => $summary,
      'total' => $total,
      'page' => $page,
      'pages' => $pages,
      'pageSize' => $pageSize,
    ];
  }

  public function detail(int $id): array
  {
    $openRow = $this->read(self::FIELDS . self::FROM . ' AND p.id = ?', [$id])[0] ?? null;
    $isOpen = $openRow !== null;
    $row = $openRow;
    if ($row === null)
    {
      $row = $this->loadResolvedById($id);
    }
    if ($row === null)
    {
      throw new HttpException(404, 'PAYMENT_REVIEW_NOT_FOUND', 'Pembayaran ini tidak ada dalam antrean pemeriksaan.');
    }

    $row['is_open_case'] = $isOpen ? 1 : 0;
    $view = $this->hydrateMany([$row])[0];

    $activity = $this->read('SELECT jenis_peristiwa, hasil_pemrosesan, waktu_selesai_diproses, isi_mentah_webhook
      FROM peristiwa_pembayaran WHERE percobaan_pembayaran_pesanan_id = ? ORDER BY id DESC LIMIT 15', [$id]);
    $checks = $this->read("SELECT waktu_kejadian, alasan_tindakan AS alasan, hasil_tindakan AS hasil,
        nilai_sesudah_json, pelaku_akun_id
      FROM vw_log_audit
      WHERE jenis_objek = 'percobaan_pembayaran' AND id_objek = ? AND kode_tindakan = 'PAYMENT_REVIEW_CHECK'
      ORDER BY id DESC LIMIT 15", [(string) $id]);
    $actorNames = $this->actorNames(array_values(array_filter(array_map(
      static fn (array $entry): int => (int) ($entry['pelaku_akun_id'] ?? 0),
      $checks
    ))));

    $timeline = [];
    foreach ($checks as $check)
    {
      $after = json_decode($check['nilai_sesudah_json'] ?? '{}', true) ?: [];
      $checkState = $this->classifyCheckResult($check['hasil'], $after);
      $timeline[] = [
        'kind' => 'gateway-check',
        'title' => 'Pemeriksaan gateway · ' . self::CHECK_LABELS[$checkState],
        'reason' => $check['alasan'] ?: 'Pemeriksaan status transaksi ke gateway.',
        'actor' => $actorNames[(int) ($check['pelaku_akun_id'] ?? 0)] ?? 'SuperAdmin',
        'result' => $check['hasil'],
        'at' => $this->iso($check['waktu_kejadian']),
      ];
    }
    foreach ($activity as $event)
    {
      $timeline[] = [
        'kind' => 'webhook',
        'title' => 'Peristiwa pembayaran · ' . $event['jenis_peristiwa'],
        'reason' => 'Hasil pemrosesan: ' . $this->humanize($event['hasil_pemrosesan']),
        'actor' => 'Gateway Pembayaran',
        'result' => $event['hasil_pemrosesan'],
        'at' => $this->iso($event['waktu_selesai_diproses']),
      ];
    }
    $manualIds = array_map(
      static fn (array $entry): string => (string) $entry['id'],
      $this->read("SELECT id FROM persetujuan_operasi_sensitif
        WHERE jenis_operasi = 'REKONSILIASI_TANPA_API' AND jenis_objek_target = 'percobaan_pembayaran'
          AND id_objek_target = ?
        ORDER BY id DESC LIMIT 15", [$id])
    );
    $manualAudit = [];
    if ($manualIds)
    {
      $placeholders = implode(',', array_fill(0, count($manualIds), '?'));
      $manualAudit = $this->read("SELECT waktu_kejadian, kode_tindakan, alasan_tindakan, hasil_tindakan, pelaku_akun_id
        FROM vw_log_audit
        WHERE jenis_objek = 'persetujuan_operasi_sensitif' AND id_objek IN ($placeholders)
        ORDER BY id DESC LIMIT 15", $manualIds);
    }
    $manualActorNames = $this->actorNames(array_values(array_filter(array_map(
      static fn (array $entry): int => (int) ($entry['pelaku_akun_id'] ?? 0),
      $manualAudit
    ))));
    foreach ($manualAudit as $entry)
    {
      $title = match ($entry['kode_tindakan'])
      {
        'PAYMENT_EVIDENCE_SUBMITTED' => 'Bukti manual diajukan',
        'PAYMENT_EVIDENCE_APPROVED' => 'Bukti manual disetujui & diterapkan',
        'PAYMENT_EVIDENCE_REJECTED' => 'Bukti manual ditolak',
        default => $this->humanize($entry['kode_tindakan']),
      };
      $timeline[] = [
        'kind' => 'manual-evidence',
        'title' => $title,
        'reason' => $entry['alasan_tindakan'] ?: '-',
        'actor' => $manualActorNames[(int) ($entry['pelaku_akun_id'] ?? 0)] ?? 'SuperAdmin',
        'result' => $entry['hasil_tindakan'],
        'at' => $this->iso($entry['waktu_kejadian']),
      ];
    }
    usort($timeline, static fn (array $left, array $right): int => strcmp($right['at'] ?? '', $left['at'] ?? ''));

    $cleanActivity = array_map(static fn (array $event): array => [
      'jenis_peristiwa' => $event['jenis_peristiwa'],
      'hasil_pemrosesan' => $event['hasil_pemrosesan'],
      'waktu_selesai_diproses' => $event['waktu_selesai_diproses'],
    ], $activity);
    $cleanChecks = array_map(static fn (array $check): array => [
      'waktu_kejadian' => $check['waktu_kejadian'],
      'alasan' => $check['alasan'],
      'hasil' => $check['hasil'],
    ], $checks);

    return [
      ...$view,
      'activity' => $cleanActivity,
      'checks' => $cleanChecks,
      'timeline' => $timeline,
    ];
  }

  public function outstanding(): array
  {
    $rows = $this->read("SELECT COUNT(*) AS count, COALESCE(SUM(ABS(CAST(p.nominal_tagihan_rupiah AS SIGNED)
      - CAST(COALESCE(p.nominal_dibayar_terverifikasi_rupiah, 0) AS SIGNED))), 0) AS difference,
      COALESCE(SUM(ABS(CAST(p.nominal_tagihan_rupiah AS SIGNED)
      - CAST(p.nominal_dibayar_terverifikasi_rupiah AS SIGNED))), 0) AS verified_difference" . self::FROM);
    $openRows = $this->loadCases(false);
    $hydrated = $this->hydrateMany($openRows);
    $awaiting = 0;
    $urgent = 0;
    foreach ($hydrated as $item)
    {
      if ($item['caseStatus'] === 'awaiting')
      {
        $awaiting++;
      }
      if ($item['priority'] === 'urgent')
      {
        $urgent++;
      }
    }
    $first = $hydrated[0] ?? null;
    $verifiedDiff = (int) $rows[0]['verified_difference'];
    $unverifiedDiff = (int) $rows[0]['difference'];
    return [
      'count' => (int) $rows[0]['count'],
      'difference' => $verifiedDiff > 0 ? $verifiedDiff : $unverifiedDiff,
      'verifiedDifference' => $verifiedDiff,
      'exposureDifference' => $unverifiedDiff,
      'awaitingCount' => $awaiting,
      'urgentCount' => $urgent,
      'firstCaseId' => $first['id'] ?? null,
      'firstCaseCode' => $first['code'] ?? null,
      'firstOrderNo' => $first['orderNo'] ?? null,
    ];
  }

  private function loadCases(bool $includeResolved): array
  {
    $openRows = $this->read(self::FIELDS . ', 1 AS is_open_case' . self::FROM . ' ORDER BY p.diperbarui_pada DESC, p.id DESC LIMIT 200');
    if (!$includeResolved)
    {
      return $openRows;
    }
    $openIds = [];
    foreach ($openRows as $row)
    {
      $openIds[(int) $row['id']] = true;
    }
    $resolvedIds = $this->recentReviewedIds();
    $missing = array_values(array_filter($resolvedIds, static fn (int $id): bool => !isset($openIds[$id])));
    if (!$missing)
    {
      return $openRows;
    }
    $placeholders = implode(',', array_fill(0, count($missing), '?'));
    $resolvedRows = $this->read(self::FIELDS . ", 0 AS is_open_case
      FROM percobaan_pembayaran_pesanan p JOIN pesanan o ON o.id = p.pesanan_id
      WHERE p.nama_penyedia_gateway <> 'COD_INTERNAL' AND p.id IN ($placeholders)
      ORDER BY p.diperbarui_pada DESC, p.id DESC LIMIT 100", $missing);
    return [...$openRows, ...$resolvedRows];
  }

  private function loadResolvedById(int $id): ?array
  {
    $hasCheck = $this->read("SELECT id FROM vw_log_audit
      WHERE jenis_objek = 'percobaan_pembayaran' AND id_objek = ? AND kode_tindakan = 'PAYMENT_REVIEW_CHECK' LIMIT 1", [(string) $id]);
    $hasManual = $this->read("SELECT id FROM persetujuan_operasi_sensitif
      WHERE jenis_operasi = 'REKONSILIASI_TANPA_API' AND jenis_objek_target = 'percobaan_pembayaran' AND id_objek_target = ? LIMIT 1", [$id]);
    if (!$hasCheck && !$hasManual)
    {
      return null;
    }
    return $this->read(self::FIELDS . ", 0 AS is_open_case
      FROM percobaan_pembayaran_pesanan p JOIN pesanan o ON o.id = p.pesanan_id
      WHERE p.nama_penyedia_gateway <> 'COD_INTERNAL' AND p.id = ?", [$id])[0] ?? null;
  }

  private function recentReviewedIds(): array
  {
    $auditIds = $this->read("SELECT DISTINCT CAST(id_objek AS UNSIGNED) AS attempt_id
      FROM vw_log_audit
      WHERE jenis_objek = 'percobaan_pembayaran' AND kode_tindakan = 'PAYMENT_REVIEW_CHECK'
      ORDER BY attempt_id DESC LIMIT 80");
    $manualIds = $this->read("SELECT DISTINCT id_objek_target AS attempt_id
      FROM persetujuan_operasi_sensitif
      WHERE jenis_operasi = 'REKONSILIASI_TANPA_API' AND jenis_objek_target = 'percobaan_pembayaran'
      ORDER BY attempt_id DESC LIMIT 80");
    $ids = [];
    foreach ([...$auditIds, ...$manualIds] as $row)
    {
      $id = (int) ($row['attempt_id'] ?? 0);
      if ($id > 0)
      {
        $ids[$id] = $id;
      }
    }
    return array_values($ids);
  }

  private function hydrateMany(array $rows): array
  {
    if (!$rows)
    {
      return [];
    }
    $ids = array_values(array_map(static fn (array $row): int => (int) $row['id'], $rows));
    $activeProposals = $this->activeProposalsByAttempt($ids);
    $latestChecks = $this->latestChecksByAttempt($ids);
    $latestWebhooks = $this->latestWebhooksByAttempt($ids);

    $items = [];
    foreach ($rows as $row)
    {
      $id = (int) $row['id'];
      $isOpen = (int) ($row['is_open_case'] ?? 1) === 1;
      $proposal = $activeProposals[$id] ?? null;
      $check = $latestChecks[$id] ?? null;
      $webhook = $latestWebhooks[$id] ?? null;
      $items[] = $this->view($row, $isOpen, $proposal, $check, $webhook);
    }
    return $items;
  }

  private function activeProposalsByAttempt(array $ids): array
  {
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $rows = $this->read("SELECT id, id_objek_target, pengaju_akun_id, dibuat_pada
      FROM persetujuan_operasi_sensitif
      WHERE jenis_operasi = 'REKONSILIASI_TANPA_API' AND jenis_objek_target = 'percobaan_pembayaran'
        AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'
        AND dibuat_pada > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)
        AND id_objek_target IN ($placeholders)
      ORDER BY id DESC", $ids);
    $map = [];
    foreach ($rows as $row)
    {
      $attemptId = (int) $row['id_objek_target'];
      if (!isset($map[$attemptId]))
      {
        $map[$attemptId] = [
          'id' => (string) $row['id'],
          'approvalId' => 'sen-' . (int) $row['id'],
          'approvalCode' => SensitiveApprovalService::sensitiveCode((int) $row['id']),
          'makerId' => (int) $row['pengaju_akun_id'],
          'createdAt' => $this->iso($row['dibuat_pada']),
        ];
      }
    }
    return $map;
  }

  private function latestChecksByAttempt(array $ids): array
  {
    $strIds = array_map('strval', $ids);
    $placeholders = implode(',', array_fill(0, count($strIds), '?'));
    $rows = $this->read("SELECT id, id_objek, waktu_kejadian, hasil_tindakan, alasan_tindakan, nilai_sesudah_json
      FROM vw_log_audit
      WHERE jenis_objek = 'percobaan_pembayaran' AND kode_tindakan = 'PAYMENT_REVIEW_CHECK'
        AND id_objek IN ($placeholders)
      ORDER BY id DESC", $strIds);
    $map = [];
    foreach ($rows as $row)
    {
      $attemptId = (int) $row['id_objek'];
      if (!isset($map[$attemptId]))
      {
        $after = json_decode($row['nilai_sesudah_json'] ?? '{}', true) ?: [];
        $map[$attemptId] = [
          'state' => $this->classifyCheckResult($row['hasil_tindakan'], $after),
          'result' => $row['hasil_tindakan'],
          'reason' => $row['alasan_tindakan'],
          'at' => $this->iso($row['waktu_kejadian']),
          'after' => $after,
        ];
      }
    }
    return $map;
  }

  private function latestWebhooksByAttempt(array $ids): array
  {
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $rows = $this->read("SELECT percobaan_pembayaran_pesanan_id, jenis_peristiwa, hasil_pemrosesan,
        waktu_selesai_diproses, isi_mentah_webhook
      FROM peristiwa_pembayaran
      WHERE percobaan_pembayaran_pesanan_id IN ($placeholders)
      ORDER BY id DESC", $ids);
    $map = [];
    foreach ($rows as $row)
    {
      $attemptId = (int) $row['percobaan_pembayaran_pesanan_id'];
      if (!isset($map[$attemptId]))
      {
        $payload = json_decode($row['isi_mentah_webhook'] ?? '{}', true);
        $map[$attemptId] = [
          'event' => $row['jenis_peristiwa'],
          'result' => $row['hasil_pemrosesan'],
          'at' => $this->iso($row['waktu_selesai_diproses']),
          'payload' => is_array($payload) ? $payload : [],
        ];
      }
    }
    return $map;
  }

  private function classifyCheckResult(string $result, array $after): string
  {
    if ($result === 'GAGAL')
    {
      $gatewayResult = $after['gatewayResult'] ?? null;
      return in_array($gatewayResult, self::UNAVAILABLE_RESULTS, true) ? 'unavailable' : 'mismatch';
    }
    if (($after['matched'] ?? false) === true)
    {
      return 'match';
    }
    if (($after['gatewayStatus'] ?? null) === 'MENUNGGU')
    {
      return 'pending';
    }
    return 'mismatch';
  }

  private function view(array $row, bool $isOpen, ?array $proposal, ?array $check, ?array $webhook): array
  {
    $id = (int) $row['id'];
    $caseCode = $row['kode_perlu_penanganan'];
    $caseStatus = !$isOpen ? 'resolved' : ($proposal !== null ? 'awaiting' : 'review');
    $deadline = $row['batas_waktu_tindakan_awal_ph'] ?? $row['waktu_batas_pembayaran'] ?? null;
    $overdue = $deadline !== null && (strtotime($deadline . ' UTC') ?: PHP_INT_MAX) <= time();
    $priority = $isOpen && (in_array($caseCode, ['PH_01', 'PH_02', 'PH_03'], true) || $overdue) ? 'urgent' : 'normal';
    $lastCheck = $check['state'] ?? 'none';

    $after = $check['after'] ?? [];
    $webhookPayload = $webhook['payload'] ?? [];
    $gatewayOrder = $after['gatewayOrder'] ?? ($webhookPayload['orderReference'] ?? null);
    $gatewayAmount = isset($after['verifiedAmount']) ? (int) $after['verifiedAmount']
      : (isset($webhookPayload['amountRupiah']) ? (int) $webhookPayload['amountRupiah']
      : ($row['nominal_dibayar_terverifikasi_rupiah'] === null ? null : (int) $row['nominal_dibayar_terverifikasi_rupiah']));
    $gatewayCurrency = $after['gatewayCurrency'] ?? ($webhookPayload['currency'] ?? null);
    $gatewayMethod = $after['gatewayMethod'] ?? ($webhookPayload['method'] ?? null);
    $gatewayStatus = $after['gatewayStatus'] ?? ($webhookPayload['status'] ?? null);

    $title = match (true)
    {
      $caseCode === 'PH_03' => 'Selisih nominal atau identitas pembayaran',
      $caseCode === 'PH_02' => 'Pembayaran terlambat diterima',
      $caseCode === 'PH_01' => 'Pembayaran berhasil, stok tidak cukup',
      $row['status_percobaan'] === 'PERLU_DITINJAU' => 'Pembayaran perlu ditinjau',
      !$isOpen && $row['status_percobaan'] === 'BERHASIL' => 'Pembayaran terverifikasi selesai',
      !$isOpen => 'Rekonsiliasi pembayaran ditutup',
      default => 'Pembayaran melewati batas waktu',
    };

    return [
      'id' => (string) $id,
      'code' => 'REC-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT),
      'title' => $title,
      'orderNo' => $row['nomor_pesanan'],
      'reference' => $row['id_transaksi_gateway'],
      'status' => $row['status_percobaan'],
      'orderStatus' => $row['status_pesanan'],
      'paymentStatus' => $row['status_pembayaran'],
      'caseStatus' => $caseStatus,
      'priority' => $priority,
      'method' => $row['metode_pembayaran'],
      'provider' => $row['nama_penyedia_gateway'],
      'case' => $caseCode,
      'currency' => $row['mata_uang'],
      'expected' => (int) $row['nominal_tagihan_rupiah'],
      'verified' => $row['nominal_dibayar_terverifikasi_rupiah'] === null ? null : (int) $row['nominal_dibayar_terverifikasi_rupiah'],
      'version' => (int) ($row['versi_kunci_optimis'] ?? 1),
      'lastCheck' => $lastCheck,
      'lastCheckLabel' => self::CHECK_LABELS[$lastCheck] ?? 'Belum diperiksa',
      'lastCheckedAt' => $check['at'] ?? null,
      'activeApprovalId' => $proposal['approvalId'] ?? null,
      'activeApprovalCode' => $proposal['approvalCode'] ?? null,
      'comparison' => [
        'gatewayOrder' => $lastCheck === 'unavailable' ? null : $gatewayOrder,
        'gatewayAmount' => $lastCheck === 'unavailable' ? null : $gatewayAmount,
        'gatewayCurrency' => $lastCheck === 'unavailable' ? null : $gatewayCurrency,
        'gatewayMethod' => $lastCheck === 'unavailable' ? null : $gatewayMethod,
        'gatewayStatus' => $lastCheck === 'unavailable' ? null : $gatewayStatus,
        'gatewayResult' => $after['gatewayResult'] ?? null,
        'matched' => isset($after['matched']) ? (bool) $after['matched'] : null,
        'checkedAt' => $check['at'] ?? ($webhook['at'] ?? null),
      ],
      'createdAt' => $this->iso($row['dibuat_pada']),
      'updatedAt' => $this->iso($row['diperbarui_pada']),
    ];
  }

  private function actorNames(array $ids): array
  {
    $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    if (!$ids)
    {
      return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $rows = $this->read("SELECT id, nama_lengkap FROM akun_pengguna WHERE id IN ($placeholders)", $ids);
    $map = [];
    foreach ($rows as $row)
    {
      $map[(int) $row['id']] = $row['nama_lengkap'];
    }
    return $map;
  }

  private function iso(?string $value): ?string
  {
    return $value === null ? null : str_replace(' ', 'T', $value) . 'Z';
  }

  private function humanize(?string $value): string
  {
    return $value === null ? '-' : ucfirst(strtolower(str_replace('_', ' ', $value)));
  }

  private function read(string $sql, array $values = []): array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }
}
