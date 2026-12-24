<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Payments\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Orders\DeliverySchedule;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Security\PasswordHasher;

final class FinancialReport
{
  private const MAX_CUSTOM_DAYS = 366;
  private const MAX_EXPORT_TRANSACTIONS = 5000;
  private const METHOD_LABELS = [
    'QRIS' => 'QRIS',
    'VIRTUAL_ACCOUNT' => 'Virtual Account',
    'E_WALLET' => 'E-Wallet',
    'TRANSFER_BANK' => 'Transfer Bank',
    'KARTU_KREDIT_DEBIT' => 'Kartu Kredit / Debit',
    'COD' => 'COD Lunas',
  ];
  private const REASON_LABELS = [
    'BATAL_SIAP_DIPROSES' => 'Pembatalan sebelum disiapkan',
    'BATAL_DISETUJUI' => 'Pembatalan disetujui',
    'BATAL_TOKO' => 'Pembatalan oleh toko',
    'PH_PENUH' => 'Penanganan pesanan penuh',
    'PH_SEBAGIAN' => 'Penanganan pesanan sebagian',
    'PH_TIMEOUT' => 'Batas waktu penanganan',
    'PEMBAYARAN_GANDA' => 'Pembayaran ganda',
    'KELEBIHAN_BAYAR' => 'Kelebihan bayar',
    'HILANG_RUSAK' => 'Hilang atau rusak',
    'KOMPLAIN' => 'Komplain',
    'RETUR_LAYAK' => 'Retur',
    'PEMBAYARAN_TERLAMBAT' => 'Pembayaran terlambat',
  ];

  public function __construct(private readonly PDO $connection)
  {
  }

  public function read(bool $previous = false): array
  {
    return $this->report(['period' => $previous ? 'previous' : 'current']);
  }

  public function report(array $query = []): array
  {
    [$period, $start, $endExclusive, $comparisonStart] = $this->resolveWindow($query);
    return (new TransactionManager($this->connection))->run(function () use ($period, $start, $endExclusive, $comparisonStart): array
    {
      $paid = $this->rows("SELECT DATE(DATE_ADD(waktu_berhasil_dibayar, INTERVAL 7 HOUR)) AS day,
        metode_pembayaran AS method, COUNT(*) AS tx_count,
        COALESCE(SUM(nominal_dibayar_terverifikasi_rupiah), 0) AS amount
        FROM percobaan_pembayaran_pesanan WHERE status_percobaan = 'BERHASIL'
        AND waktu_berhasil_dibayar >= ? AND waktu_berhasil_dibayar < ?
        GROUP BY day, method", [$this->utc($comparisonStart), $this->utc($endExclusive)]);

      $refunds = $this->rows("SELECT DATE(DATE_ADD(waktu_berhasil_atau_selesai, INTERVAL 7 HOUR)) AS day,
        sebab_refund AS reason, COUNT(*) AS tx_count,
        COALESCE(SUM(total_nominal_refund_rupiah), 0) AS amount
        FROM pengembalian_dana WHERE status_refund = 'BERHASIL'
        AND waktu_berhasil_atau_selesai >= ? AND waktu_berhasil_atau_selesai < ?
        GROUP BY day, reason", [$this->utc($start), $this->utc($endExclusive)]);

      $pendingCod = $this->rows("SELECT COUNT(*) AS tx_count, COALESCE(SUM(total_tagihan_rupiah), 0) AS amount FROM pesanan
        WHERE status_adalah_cod = 1 AND status_pembayaran = 'MENUNGGU'
        AND status_pesanan IN ('SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'DIKIRIM', 'TERKIRIM', 'SELESAI', 'PERLU_PENANGANAN')")[0];

      $pendingRefunds = $this->rows("SELECT COUNT(*) AS tx_count,
        COALESCE(SUM(total_nominal_refund_rupiah), 0) AS amount
        FROM pengembalian_dana WHERE status_refund IN ('DIAJUKAN', 'DISETUJUI', 'DIPROSES', 'GAGAL')")[0];

      $disputed = $this->rows("SELECT COUNT(*) AS tx_count, COALESCE(SUM(total_tagihan_rupiah), 0) AS amount
        FROM pesanan WHERE status_pembayaran = 'SENGKETA'")[0];

      $slots = $this->buildSlots($start, $endExclusive);
      $slotCount = count($slots);
      $totalDays = max(1, (int) $start->diff($endExclusive)->days);
      $channelMap = [];
      $totals = [
        'paid' => 0,
        'previousPaid' => 0,
        'online' => 0,
        'codPaid' => 0,
        'refund' => 0,
        'afterRefund' => 0,
        'paidCount' => 0,
        'onlineCount' => 0,
        'codPaidCount' => 0,
        'refundCount' => 0,
      ];

      foreach ($paid as $entry)
      {
        $date = new DateTimeImmutable($entry['day'], $start->getTimezone());
        $amount = (int) $entry['amount'];
        $count = (int) $entry['tx_count'];
        if ($date < $start)
        {
          $slotIndex = $this->slotIndex($comparisonStart, $date, $totalDays, $slotCount);
          $slots[$slotIndex]['previous'] += $amount;
          $totals['previousPaid'] += $amount;
          continue;
        }
        $slotIndex = $this->slotIndex($start, $date, $totalDays, $slotCount);
        $slots[$slotIndex]['paid'] += $amount;
        $slots[$slotIndex]['paidCount'] += $count;
        $totals['paid'] += $amount;
        $totals['paidCount'] += $count;
        if ($entry['method'] === 'COD')
        {
          $slots[$slotIndex]['codPaid'] += $amount;
          $totals['codPaid'] += $amount;
          $totals['codPaidCount'] += $count;
        }
        else
        {
          $slots[$slotIndex]['online'] += $amount;
          $totals['online'] += $amount;
          $totals['onlineCount'] += $count;
        }
        $method = (string) $entry['method'];
        if (!isset($channelMap[$method]))
        {
          $channelMap[$method] = [
            'method' => $method,
            'label' => self::METHOD_LABELS[$method] ?? $method,
            'amount' => 0,
            'count' => 0,
          ];
        }
        $channelMap[$method]['amount'] += $amount;
        $channelMap[$method]['count'] += $count;
      }

      $reasons = [];
      $reasonCounts = [];
      foreach ($refunds as $entry)
      {
        $date = new DateTimeImmutable($entry['day'], $start->getTimezone());
        $amount = (int) $entry['amount'];
        $count = (int) $entry['tx_count'];
        $slotIndex = $this->slotIndex($start, $date, $totalDays, $slotCount);
        $slots[$slotIndex]['refund'] += $amount;
        $slots[$slotIndex]['refundCount'] += $count;
        $totals['refund'] += $amount;
        $totals['refundCount'] += $count;
        $reason = (string) $entry['reason'];
        $reasons[$reason] = ($reasons[$reason] ?? 0) + $amount;
        $reasonCounts[$reason] = ($reasonCounts[$reason] ?? 0) + $count;
      }
      arsort($reasons);
      foreach ($slots as &$slot)
      {
        $slot['afterRefund'] = $slot['paid'] - $slot['refund'];
      }
      unset($slot);
      $totals['afterRefund'] = $totals['paid'] - $totals['refund'];

      $channels = array_values($channelMap);
      usort($channels, static fn (array $left, array $right): int => $right['amount'] <=> $left['amount']);

      return [
        'period' => $period,
        'start' => $start->format('Y-m-d'),
        'end' => $endExclusive->modify('-1 day')->format('Y-m-d'),
        'previousStart' => $comparisonStart->format('Y-m-d'),
        'previousEnd' => $start->modify('-1 day')->format('Y-m-d'),
        'days' => $totalDays,
        'weeks' => $slots,
        'totals' => $totals,
        'channels' => $channels,
        'refundReasons' => $reasons,
        'refundReasonCounts' => $reasonCounts,
        'codPending' => (int) $pendingCod['amount'],
        'codPendingCount' => (int) $pendingCod['tx_count'],
        'refundPending' => (int) $pendingRefunds['amount'],
        'refundPendingCount' => (int) $pendingRefunds['tx_count'],
        'disputedTotal' => (int) $disputed['amount'],
        'disputedCount' => (int) $disputed['tx_count'],
        'review' => (new PaymentReviewQueue($this->connection))->outstanding(),
        'serverNow' => gmdate(DATE_ATOM),
      ];
    });
  }

  public function exportCsv(array $actor, array $input): array
  {
    [$period, $start, $endExclusive, $reason, $password, $report] = $this->validateExportRequest($actor, $input);

    return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use
      ($actor, $password, $reason, $period, $start, $endExclusive, $report): array
    {
      $this->verifySuperAdminPassword((int) $actor['id'], $password);
      [$paymentRows, $refundRows] = $this->fetchExportTransactions($start, $endExclusive);

      $lines = [];
      $lines[] = self::csvRow(['BAGIAN', 'KETERANGAN', 'NILAI', 'CATATAN']);
      $lines[] = self::csvRow(['RINGKASAN', 'Periode Laporan (WIB)', $report['start'] . ' s.d. ' . $report['end'], 'Periode pembanding: ' . $report['previousStart'] . ' s.d. ' . $report['previousEnd']]);
      $lines[] = self::csvRow(['RINGKASAN', 'Pembayaran Tercatat (Rp)', (string) $report['totals']['paid'], $report['totals']['paidCount'] . ' transaksi terverifikasi']);
      $lines[] = self::csvRow(['RINGKASAN', 'Online Terverifikasi (Rp)', (string) $report['totals']['online'], $report['totals']['onlineCount'] . ' transaksi']);
      $lines[] = self::csvRow(['RINGKASAN', 'COD Lunas (Rp)', (string) $report['totals']['codPaid'], $report['totals']['codPaidCount'] . ' transaksi']);
      $lines[] = self::csvRow(['RINGKASAN', 'Refund Selesai (Rp)', (string) $report['totals']['refund'], $report['totals']['refundCount'] . ' refund dicairkan']);
      $lines[] = self::csvRow(['RINGKASAN', 'Setelah Refund (Rp)', (string) $report['totals']['afterRefund'], 'Pembayaran tercatat dikurangi refund selesai (bukan laba)']);
      $lines[] = self::csvRow(['POSISI_TERKINI', 'COD Menunggu (Rp)', (string) $report['codPending'], $report['codPendingCount'] . ' pesanan (tidak dihitung sebagai pembayaran tercatat)']);
      $lines[] = self::csvRow(['POSISI_TERKINI', 'Refund Diproses/Menunggu (Rp)', (string) $report['refundPending'], $report['refundPendingCount'] . ' pengajuan belum dicairkan']);
      $lines[] = self::csvRow(['POSISI_TERKINI', 'Pesanan Sengketa (Rp)', (string) $report['disputedTotal'], $report['disputedCount'] . ' pesanan']);
      $lines[] = self::csvRow(['POSISI_TERKINI', 'Antrean Rekonsiliasi (Rp)', (string) $report['review']['difference'], $report['review']['count'] . ' kasus terbuka']);
      $lines[] = '';

      $lines[] = self::csvRow(['RINCIAN_PERIODE', 'Rentang Tanggal (WIB)', 'Pembayaran (Rp)', 'Online (Rp)', 'COD Lunas (Rp)', 'Refund Selesai (Rp)', 'Setelah Refund (Rp)', 'Periode Pembanding (Rp)']);
      foreach ($report['weeks'] as $slot)
      {
        $lines[] = self::csvRow([
          'PERIODE',
          $slot['start'] . ' s.d. ' . $slot['end'],
          (string) $slot['paid'],
          (string) $slot['online'],
          (string) $slot['codPaid'],
          (string) $slot['refund'],
          (string) $slot['afterRefund'],
          (string) $slot['previous'],
        ]);
      }
      $lines[] = '';

      $lines[] = self::csvRow(['TRANSAKSI', 'Jenis', 'Arah', 'Waktu (WIB)', 'Nomor Pesanan', 'Metode / Sebab', 'Referensi', 'Nominal (Rp)']);
      foreach ($paymentRows as $row)
      {
        $lines[] = self::csvRow([
          'TRANSAKSI',
          'PEMBAYARAN_TERVERIFIKASI',
          'MASUK',
          $row['waktu_wib'],
          $row['nomor_pesanan'],
          self::METHOD_LABELS[$row['metode_pembayaran']] ?? $row['metode_pembayaran'],
          $row['id_transaksi_gateway'],
          (string) ((int) $row['nominal']),
        ]);
      }
      foreach ($refundRows as $row)
      {
        $lines[] = self::csvRow([
          'TRANSAKSI',
          'REFUND_SELESAI',
          'KELUAR',
          $row['waktu_wib'],
          $row['nomor_pesanan'],
          self::REASON_LABELS[$row['sebab_refund']] ?? $row['sebab_refund'],
          $row['nomor_referensi_refund'],
          (string) ((int) $row['nominal']),
        ]);
      }

      $rowCount = count($paymentRows) + count($refundRows);
      $filename = 'laporan-keuangan-' . $report['start'] . '-sd-' . $report['end'] . '.csv';
      $audit($this->exportAuditEntry($actor, 'CSV', $period, $report, $rowCount, $filename, $reason));

      return [
        'format' => 'csv',
        'filename' => $filename,
        'rowCount' => $rowCount,
        'period' => $period,
        'start' => $report['start'],
        'end' => $report['end'],
        'csv' => "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n",
      ];
    });
  }

  public function exportPdf(array $actor, array $input): array
  {
    [$period, $start, $endExclusive, $reason, $password, $report] = $this->validateExportRequest($actor, $input);

    return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use
      ($actor, $password, $reason, $period, $start, $endExclusive, $report): array
    {
      $this->verifySuperAdminPassword((int) $actor['id'], $password);
      [$paymentRows, $refundRows] = $this->fetchExportTransactions($start, $endExclusive);

      $transactions = [];
      foreach ($paymentRows as $row)
      {
        $transactions[] = [
          'direction' => 'MASUK',
          'timeWib' => substr((string) $row['waktu_wib'], 0, 16),
          'orderNo' => (string) $row['nomor_pesanan'],
          'detail' => self::METHOD_LABELS[$row['metode_pembayaran']] ?? (string) $row['metode_pembayaran'],
          'reference' => (string) $row['id_transaksi_gateway'],
          'nominal' => (int) $row['nominal'],
        ];
      }
      foreach ($refundRows as $row)
      {
        $transactions[] = [
          'direction' => 'KELUAR',
          'timeWib' => substr((string) $row['waktu_wib'], 0, 16),
          'orderNo' => (string) $row['nomor_pesanan'],
          'detail' => self::REASON_LABELS[$row['sebab_refund']] ?? (string) $row['sebab_refund'],
          'reference' => (string) $row['nomor_referensi_refund'],
          'nominal' => (int) $row['nominal'],
        ];
      }
      usort($transactions, static fn (array $left, array $right): int => strcmp($right['timeWib'], $left['timeWib']));

      $nowWib = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
      $monthsId = ['01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr', '05' => 'Mei', '06' => 'Jun',
        '07' => 'Jul', '08' => 'Agu', '09' => 'Sep', '10' => 'Okt', '11' => 'Nov', '12' => 'Des'];
      $printedAtWib = (int) $nowWib->format('j') . ' ' . ($monthsId[$nowWib->format('m')] ?? $nowWib->format('M'))
        . ' ' . $nowWib->format('Y, H:i') . ' WIB';
      $pdfBinary = (new FinancialReportPdfBuilder())->build($report, $transactions, [
        'actorName' => (string) ($actor['nama_lengkap'] ?? 'SuperAdmin'),
        'printedAtWib' => $printedAtWib,
        'periodLabel' => $report['start'] . ' s.d. ' . $report['end'] . ' (WIB)',
        'reasonLabels' => self::REASON_LABELS,
      ]);

      $rowCount = count($transactions);
      $filename = 'laporan-keuangan-' . $report['start'] . '-sd-' . $report['end'] . '.pdf';
      $audit($this->exportAuditEntry($actor, 'PDF', $period, $report, $rowCount, $filename, $reason));

      return [
        'format' => 'pdf',
        'filename' => $filename,
        'rowCount' => $rowCount,
        'period' => $period,
        'start' => $report['start'],
        'end' => $report['end'],
        'pdfBase64' => base64_encode($pdfBinary),
      ];
    });
  }

  private function validateExportRequest(array $actor, array $input): array
  {
    if (($actor['peran'] ?? '') !== 'SUPERADMIN')
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Hanya SuperAdmin yang dapat mengekspor laporan keuangan.');
    }
    TaxonomyInput::fields($input, ['period', 'start', 'end', 'reason', 'currentPassword']);
    $reason = TaxonomyInput::text($input, 'reason', 5, 500);
    $password = $input['currentPassword'] ?? null;
    if (!is_string($password) || $password === '' || strlen($password) > 512)
    {
      TaxonomyInput::fail('Masukkan kata sandi SuperAdmin untuk mengekspor laporan keuangan.');
    }
    [$period, $start, $endExclusive] = $this->resolveWindow($input);
    $report = $this->report([
      'period' => $period,
      'start' => $start->format('Y-m-d'),
      'end' => $endExclusive->modify('-1 day')->format('Y-m-d'),
    ]);
    return [$period, $start, $endExclusive, $reason, $password, $report];
  }

  private function verifySuperAdminPassword(int $actorId, string $password): void
  {
    $account = $this->rows("SELECT hash_kata_sandi FROM akun_pengguna WHERE id = ? AND peran = 'SUPERADMIN'
      AND status_akun = 'AKTIF' AND status_mfa_aktif = 1 FOR UPDATE", [$actorId])[0] ?? null;
    if (!(new PasswordHasher())->verify($password, $account['hash_kata_sandi'] ?? ''))
    {
      throw new HttpException(401, 'REAUTHENTICATION_REQUIRED', 'Kata sandi SuperAdmin tidak cocok.');
    }
  }

  private function fetchExportTransactions(DateTimeImmutable $start, DateTimeImmutable $endExclusive): array
  {
    $paymentRows = $this->rows("SELECT o.nomor_pesanan, p.metode_pembayaran, p.nama_penyedia_gateway,
        p.id_transaksi_gateway, p.nominal_dibayar_terverifikasi_rupiah AS nominal,
        DATE_FORMAT(DATE_ADD(p.waktu_berhasil_dibayar, INTERVAL 7 HOUR), '%Y-%m-%d %H:%i:%s') AS waktu_wib
      FROM percobaan_pembayaran_pesanan p
      JOIN pesanan o ON o.id = p.pesanan_id
      WHERE p.status_percobaan = 'BERHASIL'
        AND p.waktu_berhasil_dibayar >= ? AND p.waktu_berhasil_dibayar < ?
      ORDER BY p.waktu_berhasil_dibayar DESC, p.id DESC
      LIMIT " . self::MAX_EXPORT_TRANSACTIONS, [$this->utc($start), $this->utc($endExclusive)]);

    $refundRows = $this->rows("SELECT o.nomor_pesanan, r.nomor_referensi_refund, r.sebab_refund,
        r.metode_pengembalian, r.total_nominal_refund_rupiah AS nominal,
        DATE_FORMAT(DATE_ADD(r.waktu_berhasil_atau_selesai, INTERVAL 7 HOUR), '%Y-%m-%d %H:%i:%s') AS waktu_wib
      FROM pengembalian_dana r
      JOIN pesanan o ON o.id = r.pesanan_id
      WHERE r.status_refund = 'BERHASIL'
        AND r.waktu_berhasil_atau_selesai >= ? AND r.waktu_berhasil_atau_selesai < ?
      ORDER BY r.waktu_berhasil_atau_selesai DESC, r.id DESC
      LIMIT " . self::MAX_EXPORT_TRANSACTIONS, [$this->utc($start), $this->utc($endExclusive)]);

    return [$paymentRows, $refundRows];
  }

  private function exportAuditEntry(
    array $actor,
    string $format,
    string $period,
    array $report,
    int $rowCount,
    string $filename,
    string $reason
  ): array
  {
    return [
      'actorId' => (int) $actor['id'],
      'role' => 'SUPERADMIN',
      'action' => 'FINANCIAL_REPORT_EXPORTED',
      'objectType' => 'laporan_keuangan',
      'objectId' => $report['start'] . ':' . $report['end'],
      'after' => [
        'format' => $format,
        'period' => $period,
        'start' => $report['start'],
        'end' => $report['end'],
        'paidTotal' => $report['totals']['paid'],
        'refundTotal' => $report['totals']['refund'],
        'transactionRows' => $rowCount,
        'filename' => $filename,
      ],
      'reason' => $reason,
    ];
  }

  private function resolveWindow(array $query): array
  {
    $wib = new DateTimeZone('Asia/Jakarta');
    $period = is_string($query['period'] ?? null) ? $query['period'] : 'current';
    if (!in_array($period, ['current', 'previous', 'month', 'prev_month', 'custom'], true))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Periode laporan keuangan tidak valid.');
    }

    if ($period === 'custom')
    {
      $startRaw = $query['start'] ?? '';
      $endRaw = $query['end'] ?? '';
      if (!is_string($startRaw) || !is_string($endRaw)
        || !DeliverySchedule::validDate($startRaw) || !DeliverySchedule::validDate($endRaw)
        || $startRaw > $endRaw)
      {
        throw new HttpException(422, 'VALIDATION_FAILED', 'Pilih rentang tanggal laporan keuangan yang valid.');
      }
      $start = new DateTimeImmutable($startRaw . ' 00:00:00', $wib);
      $endExclusive = (new DateTimeImmutable($endRaw . ' 00:00:00', $wib))->modify('+1 day');
      $days = (int) $start->diff($endExclusive)->days;
      if ($days < 1 || $days > self::MAX_CUSTOM_DAYS)
      {
        throw new HttpException(422, 'VALIDATION_FAILED', 'Rentang tanggal laporan maksimal 366 hari.');
      }
      $comparisonStart = $start->modify('-' . $days . ' days');
      return [$period, $start, $endExclusive, $comparisonStart];
    }

    if ($period === 'month')
    {
      $today = new DateTimeImmutable('today', $wib);
      $start = $today->modify('first day of this month');
      $endExclusive = $today->modify('+1 day');
      $days = max(1, (int) $start->diff($endExclusive)->days);
      $comparisonStart = $start->modify('-' . $days . ' days');
      return [$period, $start, $endExclusive, $comparisonStart];
    }

    if ($period === 'prev_month')
    {
      $today = new DateTimeImmutable('today', $wib);
      $endExclusive = $today->modify('first day of this month');
      $start = $endExclusive->modify('first day of last month');
      $days = max(1, (int) $start->diff($endExclusive)->days);
      $comparisonStart = $start->modify('-' . $days . ' days');
      return [$period, $start, $endExclusive, $comparisonStart];
    }

    $endExclusive = new DateTimeImmutable('tomorrow', $wib);
    if ($period === 'previous')
    {
      $endExclusive = $endExclusive->modify('-28 days');
    }
    $start = $endExclusive->modify('-28 days');
    $comparisonStart = $start->modify('-28 days');
    return [$period, $start, $endExclusive, $comparisonStart];
  }

  private function buildSlots(DateTimeImmutable $start, DateTimeImmutable $endExclusive): array
  {
    $totalDays = max(1, (int) $start->diff($endExclusive)->days);
    if ($totalDays === 28)
    {
      $slots = [];
      for ($week = 0; $week < 4; $week++)
      {
        $first = $start->modify('+' . ($week * 7) . ' days');
        $slots[] = [
          'start' => $first->format('Y-m-d'),
          'end' => $first->modify('+6 days')->format('Y-m-d'),
          'online' => 0,
          'codPaid' => 0,
          'paid' => 0,
          'previous' => 0,
          'refund' => 0,
          'afterRefund' => 0,
          'paidCount' => 0,
          'refundCount' => 0,
        ];
      }
      return $slots;
    }

    $bucketCount = min(4, $totalDays);
    $slots = [];
    for ($index = 0; $index < $bucketCount; $index++)
    {
      $startOffset = (int) floor(($index * $totalDays) / $bucketCount);
      $nextOffset = (int) floor((($index + 1) * $totalDays) / $bucketCount);
      $endOffset = max($startOffset, $nextOffset - 1);
      $slots[] = [
        'start' => $start->modify('+' . $startOffset . ' days')->format('Y-m-d'),
        'end' => $start->modify('+' . $endOffset . ' days')->format('Y-m-d'),
        'online' => 0,
        'codPaid' => 0,
        'paid' => 0,
        'previous' => 0,
        'refund' => 0,
        'afterRefund' => 0,
        'paidCount' => 0,
        'refundCount' => 0,
      ];
    }
    return $slots;
  }

  private function slotIndex(DateTimeImmutable $windowStart, DateTimeImmutable $date, int $totalDays, int $slotCount): int
  {
    $dayOffset = max(0, (int) $windowStart->diff($date)->days);
    if ($totalDays === 28 && $slotCount === 4)
    {
      return min(3, intdiv($dayOffset, 7));
    }
    return min($slotCount - 1, intdiv($dayOffset * $slotCount, max(1, $totalDays)));
  }

  private static function csvRow(array $cells): string
  {
    return implode(',', array_map([self::class, 'csvCell'], $cells));
  }

  private static function csvCell(string $value): string
  {
    $cleaned = str_replace(["\r", "\n"], ' ', $value);
    if ($cleaned !== '' && in_array($cleaned[0], ['=', '+', '-', '@', "\t"], true))
    {
      $cleaned = "'" . $cleaned;
    }
    return '"' . str_replace('"', '""', $cleaned) . '"';
  }

  private function utc(DateTimeImmutable $date): string
  {
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
  }

  private function rows(string $sql, array $values = []): array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }
}
