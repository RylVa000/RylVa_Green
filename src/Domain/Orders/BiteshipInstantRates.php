<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use Closure;
use DateTimeImmutable;
use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Http\HttpException;

final class BiteshipInstantRates
{
  public function __construct(private readonly PDO $connection, private readonly ?Closure $transport = null)
  {
  }

  public static function origin(): ?array
  {
    return self::point(['latitude' => AppConfig::get('BITESHIP_ORIGIN_LATITUDE', ''),
      'longitude' => AppConfig::get('BITESHIP_ORIGIN_LONGITUDE', '')]);
  }

  public static function point(mixed $point): ?array
  {
    if (!is_array($point) || !is_numeric($point['latitude'] ?? null) || !is_numeric($point['longitude'] ?? null))
    {
      return null;
    }
    $latitude = (float) $point['latitude'];
    $longitude = (float) $point['longitude'];
    if (!is_finite($latitude) || !is_finite($longitude) || abs($latitude) > 90 || abs($longitude) > 180
      || ($latitude === 0.0 && $longitude === 0.0))
    {
      return null;
    }
    return ['latitude' => $latitude, 'longitude' => $longitude];
  }

  public static function couriers(): array
  {
    $allowed = ['grab', 'gosend', 'lalamove', 'borzo', 'paxel'];
    $configured = preg_split('/[,\s]+/', strtolower(AppConfig::get('BITESHIP_INSTANT_COURIERS', 'grab,gosend,lalamove')),
      -1, PREG_SPLIT_NO_EMPTY);
    return array_values(array_intersect($allowed, $configured));
  }

  public static function configured(): bool
  {
    return BiteshipSandboxBooking::configured() && self::origin() !== null && self::couriers() !== []
      && preg_match('/^[0-9]{5}$/D', self::originPostalCode()) === 1;
  }

  public static function originPostalCode(): string
  {
    return trim(AppConfig::get('BITESHIP_ORIGIN_POSTAL_CODE', '') ?: AppConfig::get('SHIPPING_ORIGIN_POSTAL_CODE', ''));
  }

  public function package(array $items): array
  {
    $result = [];
    $read = $this->connection->prepare('SELECT COALESCE(v.panjang_milimeter, p.panjang_milimeter) AS length,
      COALESCE(v.lebar_milimeter, p.lebar_milimeter) AS width, COALESCE(v.tinggi_milimeter, p.tinggi_milimeter) AS height
      FROM produk p LEFT JOIN varian_produk v ON v.produk_id = p.id AND v.id = ? WHERE p.id = ?');
    foreach ($items as $item)
    {
      $read->execute([$item['variantId'], $item['productId']]);
      $dimensions = $read->fetch(PDO::FETCH_ASSOC);
      if (!$dimensions || min(array_map('intval', $dimensions)) < 1 || (int) $item['weight'] < 1)
      {
        throw new HttpException(422, 'BITESHIP_ITEMS', 'Berat atau dimensi kemasan produk belum lengkap.');
      }
      $result[] = [
        'name' => mb_substr($item['name'], 0, 100),
        'value' => (int) $item['price'],
        'quantity' => (int) $item['quantity'],
        'weight' => (int) $item['weight'],
        'length' => (int) ceil($dimensions['length'] / 10),
        'width' => (int) ceil($dimensions['width'] / 10),
        'height' => (int) ceil($dimensions['height'] / 10),
      ];
    }
    return $result;
  }

  public function quote(array $origin, array $destination, array $items, DateTimeImmutable $pickup, bool $cacheOnly): array
  {
    $couriers = self::couriers();
    $payload = ['origin_latitude' => $origin['latitude'], 'origin_longitude' => $origin['longitude'],
      'destination_latitude' => $destination['latitude'], 'destination_longitude' => $destination['longitude'],
      'couriers' => implode(',', $couriers), 'items' => $items];
    $key = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    $read = $this->connection->prepare('SELECT tarif_json FROM cache_tarif_biteship
      WHERE kunci = ? AND kedaluwarsa_pada > UTC_TIMESTAMP()');
    $read->execute([$key]);
    $stored = $read->fetchColumn();
    if ($stored === false)
    {
      if ($cacheOnly)
      {
        throw new HttpException(409, 'CHECKOUT_CHANGED', 'Tarif Biteship sudah kedaluwarsa. Perbarui pilihan kurir.');
      }
      $send = $this->transport ?? BiteshipSandboxBooking::request(...);
      $response = $send('/v1/rates/couriers', $payload);
      if (($response['success'] ?? false) !== true || !is_array($response['pricing'] ?? null))
      {
        throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Tarif Biteship belum dapat diperoleh. Coba lagi.');
      }
      $rates = self::normalize($response['pricing'], $couriers);
      $write = $this->connection->prepare('INSERT INTO cache_tarif_biteship (kunci, tarif_json, kedaluwarsa_pada)
        VALUES (?, ?, TIMESTAMPADD(MINUTE, 5, UTC_TIMESTAMP())) ON DUPLICATE KEY UPDATE
        tarif_json = VALUES(tarif_json), kedaluwarsa_pada = VALUES(kedaluwarsa_pada)');
      $write->execute([$key, json_encode($rates, JSON_THROW_ON_ERROR)]);
    }
    else
    {
      $rates = json_decode($stored, true, 32, JSON_THROW_ON_ERROR);
    }
    // MySQL JSON storage can reorder object keys. Keep signed quotes identical on cache reads.
    $rates = array_map(static function (array $rate): array
    {
      ksort($rate);
      return $rate;
    }, $rates);
    return array_values(array_filter($rates, static fn (array $rate): bool =>
      $pickup->getTimestamp() + $rate['durationMinutes'] * 60 < $pickup->modify('tomorrow')->getTimestamp()));
  }

  public static function normalize(array $pricing, array $couriers): array
  {
    $rates = [];
    foreach ($pricing as $rate)
    {
      if (!is_array($rate))
      {
        continue;
      }
      $courier = strtolower((string) ($rate['courier_code'] ?? ''));
      $service = strtolower((string) ($rate['courier_service_code'] ?? ''));
      $range = (string) ($rate['shipment_duration_range'] ?? '');
      $unit = strtolower((string) ($rate['shipment_duration_unit'] ?? ''));
      $price = filter_var($rate['price'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
      if (!in_array($courier, $couriers, true) || !in_array($rate['service_type'] ?? '', ['same_day', 'instant'], true)
        || !preg_match('/^[a-z0-9_-]{1,40}$/D', $service) || $price === false
        || !is_array($rate['available_collection_method'] ?? null)
        || !in_array('pickup', $rate['available_collection_method'], true)
        || ($rate['currency'] ?? 'IDR') !== 'IDR'
        || !in_array($unit, ['hour', 'hours', 'minute', 'minutes'], true)
        || !preg_match('/^\s*(\d+(?:\.\d+)?)(?:\s*[-–]\s*(\d+(?:\.\d+)?))?\s*$/u', $range, $match))
      {
        continue;
      }
      $minutes = (int) ceil((float) ($match[2] ?? $match[1]) * (str_starts_with($unit, 'hour') ? 60 : 1));
      if ($minutes < 1 || $minutes > 1440)
      {
        continue;
      }
      $name = mb_substr((string) ($rate['courier_name'] ?? $courier), 0, 45);
      $label = mb_substr((string) ($rate['courier_service_name'] ?? $service), 0, 45);
      $id = 'biteship-' . $courier . '-' . substr(hash('sha256', $service), 0, 12);
      $rates[$id] = ['id' => $id, 'courierCode' => $courier, 'providerService' => $service,
        'name' => $name . ' · ' . $label, 'kind' => str_contains($service, 'instant') ? 'instant' : 'sameDay',
        'eta' => $range . (str_starts_with($unit, 'hour') ? ' jam' : ' menit') . ' sejak dijemput',
        'provider' => $name, 'price' => $price, 'cod' => false, 'durationMinutes' => $minutes];
    }
    ksort($rates);
    return array_values($rates);
  }
}
