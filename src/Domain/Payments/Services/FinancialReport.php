<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Payments\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Infrastructure\Database\TransactionManager;

final class FinancialReport
{
  public function __construct(private readonly PDO $connection)
  {
  }

  public function read(bool $previous): array
  {
    $wib = new DateTimeZone('Asia/Jakarta');
    $end = new DateTimeImmutable('tomorrow', $wib);
    if ($previous)
    {
      $end = $end->modify('-28 days');
    }
    $start = $end->modify('-28 days');
    $comparison = $start->modify('-28 days');
    return (new TransactionManager($this->connection))->run(function () use ($start, $end, $comparison): array
    {
      $paid = $this->rows("SELECT DATE(DATE_ADD(waktu_berhasil_dibayar, INTERVAL 7 HOUR)) AS day,
        metode_pembayaran AS method, SUM(nominal_dibayar_terverifikasi_rupiah) AS amount
        FROM percobaan_pembayaran_pesanan WHERE status_percobaan = 'BERHASIL'
        AND waktu_berhasil_dibayar >= ? AND waktu_berhasil_dibayar < ?
        GROUP BY day, method", [$this->utc($comparison), $this->utc($end)]);
      $refunds = $this->rows("SELECT DATE(DATE_ADD(waktu_berhasil_atau_selesai, INTERVAL 7 HOUR)) AS day,
        sebab_refund AS reason, SUM(total_nominal_refund_rupiah) AS amount
        FROM pengembalian_dana WHERE status_refund = 'BERHASIL'
        AND waktu_berhasil_atau_selesai >= ? AND waktu_berhasil_atau_selesai < ?
        GROUP BY day, reason", [$this->utc($start), $this->utc($end)]);
      $pending = $this->rows("SELECT COALESCE(SUM(total_tagihan_rupiah), 0) AS amount FROM pesanan
        WHERE status_adalah_cod = 1 AND status_pembayaran = 'MENUNGGU'
        AND status_pesanan IN ('SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'DIKIRIM', 'TERKIRIM', 'SELESAI', 'PERLU_PENANGANAN')")[0];
      $slots = [];
      for ($week = 0; $week < 4; $week++)
      {
        $first = $start->modify('+' . $week * 7 . ' days');
        $slots[] = ['start' => $first->format('Y-m-d'), 'end' => $first->modify('+6 days')->format('Y-m-d'),
          'online' => 0, 'codPaid' => 0, 'paid' => 0, 'previous' => 0, 'refund' => 0];
      }
      foreach ($paid as $entry)
      {
        $date = new DateTimeImmutable($entry['day'], $start->getTimezone());
        $amount = (int) $entry['amount'];
        if ($date < $start)
        {
          $slots[intdiv($comparison->diff($date)->days, 7)]['previous'] += $amount;
          continue;
        }
        $week = intdiv($start->diff($date)->days, 7);
        $slots[$week]['paid'] += $amount;
        $slots[$week][$entry['method'] === 'COD' ? 'codPaid' : 'online'] += $amount;
      }
      $reasons = [];
      foreach ($refunds as $entry)
      {
        $date = new DateTimeImmutable($entry['day'], $start->getTimezone());
        $amount = (int) $entry['amount'];
        $slots[intdiv($start->diff($date)->days, 7)]['refund'] += $amount;
        $reasons[$entry['reason']] = ($reasons[$entry['reason']] ?? 0) + $amount;
      }
      arsort($reasons);
      return ['start' => $start->format('Y-m-d'), 'end' => $end->modify('-1 day')->format('Y-m-d'),
        'previousStart' => $comparison->format('Y-m-d'), 'previousEnd' => $start->modify('-1 day')->format('Y-m-d'),
        'weeks' => $slots, 'refundReasons' => $reasons, 'codPending' => (int) $pending['amount'],
        'review' => (new PaymentReviewQueue($this->connection))->outstanding()];
    });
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
