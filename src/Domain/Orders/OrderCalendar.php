<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Domain\Settings\SystemParameterStore;

final class OrderCalendar
{
  public static function reviewDeadline(PDO $connection): string
  {
    $parameters = new SystemParameterStore($connection);
    $hours = $parameters->value('P-09');
    $remaining = (int) $parameters->value('P-15')['hours'] * 3600;
    $zone = new DateTimeZone('Asia/Jakarta');
    $point = new DateTimeImmutable('now', $zone);
    $reader = $connection->prepare('SELECT tanggal_libur FROM tanggal_tutup WHERE tanggal_libur >= ?');
    $reader->execute([$point->format('Y-m-d')]);
    $closed = array_fill_keys($reader->fetchAll(PDO::FETCH_COLUMN), true);
    while ($remaining > 0)
    {
      $day = $point->format('Y-m-d');
      $open = new DateTimeImmutable($day . ' ' . $hours['open'], $zone);
      $close = new DateTimeImmutable($day . ' ' . $hours['close'], $zone);
      $start = max($point, $open);
      $seconds = isset($closed[$day]) ? 0 : max(0, $close->getTimestamp() - $start->getTimestamp());
      if ($seconds >= $remaining)
      {
        return gmdate('Y-m-d H:i:s', $start->getTimestamp() + $remaining);
      }
      $remaining -= $seconds;
      $point = $point->modify('tomorrow midnight');
    }
    return gmdate('Y-m-d H:i:s', $point->getTimestamp());
  }
}
