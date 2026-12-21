<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Http\HttpException;

final class DeliverySchedule
{
  private readonly SystemParameterStore $parameters;

  public function __construct(private readonly PDO $connection)
  {
    $this->parameters = new SystemParameterStore($connection);
  }

  public static function now(): DateTimeImmutable
  {
    return new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
  }

  public static function validDate(string $date): bool
  {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Asia/Jakarta'));
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
  }

  public function closed(string $date): bool
  {
    return (bool) $this->rows('SELECT tanggal_libur FROM tanggal_tutup WHERE tanggal_libur = ?', [$date]);
  }

  public function leadByProduct(array $items): array
  {
    $ids = array_values(array_unique(array_map('intval', array_column($items, 'productId'))));
    if ($ids === [])
    {
      return [];
    }
    $marks = implode(', ', array_fill(0, count($ids), '?'));
    $lead = $this->parameters->value('P-06');
    $result = [];
    foreach ($this->rows("SELECT p.id, p.jenis_produk, p.jenis_penanganan, p.satuan_jual, k.slug_kategori,
      k.nama_kategori FROM produk p LEFT JOIN kategori_produk k ON k.id = p.kategori_utama_id WHERE p.id IN ($marks)", $ids) as $row)
    {
      if ($row['jenis_penanganan'] !== 'MUDAH_LAYU')
      {
        continue;
      }
      $bouquet = $row['satuan_jual'] === 'BUKET' || str_contains(strtolower(($row['slug_kategori'] ?? '') . ' ' . ($row['nama_kategori'] ?? '')), 'buket');
      $result[(string) $row['id']] = $row['jenis_produk'] === 'BUKET_KUSTOM'
        ? (int) $lead['perishableHours'] : ($bouquet ? 3 : 2);
    }
    return $result;
  }

  public function leadHours(array $items): int
  {
    $lead = $this->leadByProduct($items);
    return $lead === [] ? (int) $this->parameters->value('P-06')['perishableHours'] : max($lead);
  }

  public static function pickupWithinSlot(string $date, string $start, string $end, int $hours, DateTimeImmutable $now): ?DateTimeImmutable
  {
    $zone = new DateTimeZone('Asia/Jakarta');
    $from = new DateTimeImmutable($date . ' ' . $start, $zone);
    $until = new DateTimeImmutable($date . ' ' . $end, $zone);
    // Round up to a quarter hour, so repeated quotes within that interval remain stable.
    $ready = (int) (ceil(($now->getTimestamp() + $hours * 3600) / 900) * 900);
    $pickup = max($ready, $from->getTimestamp());
    return $pickup < $until->getTimestamp() ? (new DateTimeImmutable('@' . $pickup))->setTimezone($zone) : null;
  }

  public function capacityOverrides(string $first, string $last): array
  {
    $overrides = [];
    foreach ($this->rows('SELECT c.tanggal_pengiriman, s.kode_slot, c.kapasitas_pesanan
      FROM kapasitas_slot_tanggal c JOIN slot_pengiriman s ON s.id = c.slot_pengiriman_id
      WHERE c.tanggal_pengiriman BETWEEN ? AND ?', [$first, $last]) as $row)
    {
      $overrides[$row['tanggal_pengiriman']][$row['kode_slot']] = (int) $row['kapasitas_pesanan'];
    }
    return $overrides;
  }

  public function state(array $items = []): array
  {
    $now = self::now();
    $lead = $this->parameters->value('P-06');
    $days = (int) $this->parameters->value('P-07')['days'];
    $first = $now->format('Y-m-d');
    $last = $now->modify("+$days days")->format('Y-m-d');
    $slots = [];
    $details = [];
    foreach ($this->rows("SELECT * FROM slot_pengiriman WHERE status_aktif = 'AKTIF' ORDER BY urutan_tampil, id") as $slot)
    {
      $code = $slot['kode_slot'];
      $start = substr($slot['jam_mulai_wib'], 0, 5);
      $end = substr($slot['jam_selesai_wib'], 0, 5);
      $slots[$code] = "{$start}–{$end} WIB";
      $details[$code] = ['start' => $start, 'end' => $end, 'leadHours' => (int) $lead['perishableHours'],
        'capacity' => (int) $slot['kuota_maksimum_pesanan_harian']];
    }
    $closed = array_column($this->rows('SELECT tanggal_libur FROM tanggal_tutup WHERE tanggal_libur BETWEEN ? AND ? ORDER BY tanggal_libur',
      [$first, $last]), 'tanggal_libur');
    $used = [];
    foreach ($this->rows("SELECT tanggal_pengiriman, slot_pengiriman_kode, COUNT(*) AS total FROM pesanan
      WHERE tanggal_pengiriman BETWEEN ? AND ? AND slot_pengiriman_kode IS NOT NULL
      AND mengandung_produk_mudah_layu = 1 AND status_pesanan <> 'DIBATALKAN'
      GROUP BY tanggal_pengiriman, slot_pengiriman_kode", [$first, $last]) as $row)
    {
      $used[$row['tanggal_pengiriman']][$row['slot_pengiriman_kode']] = (int) $row['total'];
    }
    $availability = [];
    $capacityByDate = [];
    $overrides = $this->capacityOverrides($first, $last);
    for ($date = $now; $date->format('Y-m-d') <= $last; $date = $date->modify('+1 day'))
    {
      $key = $date->format('Y-m-d');
      foreach ($details as $code => $slot)
      {
        $capacity = $overrides[$key][$code] ?? $slot['capacity'];
        $capacityByDate[$key][$code] = $capacity;
        $availability[$key][$code] = in_array($key, $closed, true) ? 0 : max(0, $capacity - ($used[$key][$code] ?? 0));
      }
    }
    return ['lead' => $lead, 'days' => $days, 'slots' => $slots, 'slotDetails' => $details,
      'closedDates' => $closed, 'availability' => $availability, 'capacityByDate' => $capacityByDate, 'today' => $first,
      'leadByProduct' => (object) $this->leadByProduct($items), 'now' => $now->format(DATE_ATOM)];
  }

  public function validate(string $date, string $slot, bool $perishable, bool $placing = false,
    ?int $excludeOrder = null, ?int $leadHours = null): ?DateTimeImmutable
  {
    if ($date === '' && $slot === '' && (!$perishable || !$placing) && $excludeOrder === null)
    {
      return null;
    }
    $now = self::now();
    $lead = $this->parameters->value('P-06');
    $days = $this->parameters->value('P-07')['days'];
    if (!self::validDate($date) || $date < $now->format('Y-m-d') || $date > $now->modify("+$days days")->format('Y-m-d')
      || (!$perishable && ($slot !== '' || $date < $now->modify('+' . $lead['durableDays'] . ' days')->format('Y-m-d'))))
    {
      throw new HttpException(422, 'CUTOFF_CHANGED', 'Tanggal pengiriman tidak tersedia. Pilih jadwal lain.');
    }
    if ($this->closed($date))
    {
      throw new HttpException(422, 'CUTOFF_CHANGED', 'Toko tutup pada tanggal tersebut. Pilih tanggal pengiriman lain.');
    }
    if (!$perishable || ($slot === '' && !$placing))
    {
      return null;
    }
    $row = $this->rows("SELECT * FROM slot_pengiriman WHERE kode_slot = ? AND status_aktif = 'AKTIF'"
      . ($placing ? ' FOR UPDATE' : ''), [$slot])[0] ?? null;
    $pickup = $row === null ? null : self::pickupWithinSlot($date, $row['jam_mulai_wib'], $row['jam_selesai_wib'],
      $leadHours ?? (int) $lead['perishableHours'], $now);
    if ($pickup === null)
    {
      throw new HttpException(422, 'CUTOFF_CHANGED', 'Slot pengiriman sudah lewat atau belum tersedia.');
    }
    $override = $this->rows('SELECT kapasitas_pesanan FROM kapasitas_slot_tanggal WHERE tanggal_pengiriman = ?
      AND slot_pengiriman_id = ?', [$date, $row['id']])[0] ?? null;
    $capacity = (int) ($override['kapasitas_pesanan'] ?? $row['kuota_maksimum_pesanan_harian']);
    if ($capacity === 0)
    {
      throw new HttpException(422, 'CUTOFF_CHANGED', 'Slot pengiriman ditutup pada tanggal ini.');
    }
    $count = $this->rows("SELECT COUNT(*) AS total FROM pesanan WHERE tanggal_pengiriman = ? AND slot_pengiriman_kode = ?
      AND mengandung_produk_mudah_layu = 1 AND status_pesanan <> 'DIBATALKAN' AND (? IS NULL OR id <> ?)",
      [$date, $slot, $excludeOrder, $excludeOrder]);
    if ((int) $count[0]['total'] >= $capacity)
    {
      throw new HttpException(422, 'CUTOFF_CHANGED', 'Slot pengiriman sudah penuh.');
    }
    return $pickup;
  }

  public function productionTarget(string $date, string $slot): ?string
  {
    if ($slot === '' || $date === '')
    {
      return null;
    }
    $start = $this->rows('SELECT jam_mulai_wib FROM slot_pengiriman WHERE kode_slot = ?', [$slot])[0]['jam_mulai_wib'] ?? null;
    return $start === null ? null : (new DateTimeImmutable($date . ' ' . $start, new DateTimeZone('Asia/Jakarta')))
      ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
  }

  private function rows(string $sql, array $values = []): array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }
}
