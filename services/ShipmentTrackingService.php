<?php
declare(strict_types=1);

namespace RylvaGreen\Shipping;

use Closure;
use PDO;
use RylvaGreen\Http\HttpException;

require_once __DIR__ . '/ShippingHttp.php';

final class ShipmentTrackingService
{
  private const FIRST_DELAY = 21600;
  private const COOLDOWN = 14400;
  private const FINAL = ['DELIVERED', 'RETURNED'];
  private readonly array $mapping;
  private readonly Closure $http;

  public function __construct(private readonly PDO $db, private readonly array $config, private readonly int $customerId,
    ?callable $http = null)
  {
    $this->mapping = array_map(ShippingHttp::identifier(...), $config['tracking']);
    $this->http = $http === null ? ShippingHttp::request(...) : Closure::fromCallable($http);
  }

  public function trackWaybill(string $waybillNumber, string $courier): array
  {
    $waybill = trim($waybillNumber);
    $courier = strtolower(trim($courier));
    if (!preg_match('/^[A-Za-z0-9._-]{3,100}$/D', $waybill) || !isset($this->config['courierAliases'][$courier]))
    {
      throw new HttpException(422, 'INVALID_TRACKING_INPUT', 'Nomor resi atau kode kurir tidak valid.');
    }
    $code = $this->config['courierAliases'][$courier];
    $stored = $this->shipment($waybill, $code);
    $existing = $this->reuse($stored);
    if ($existing !== null)
    {
      return $existing;
    }
    return ShippingHttp::locked($this->db, 'tracking:' . $stored['shipment_id'], function () use ($waybill, $code): array
    {
      $stored = $this->shipment($waybill, $code);
      $existing = $this->reuse($stored);
      if ($existing !== null)
      {
        return $existing;
      }
      $key = $this->config['binderByteKey'];
      if (!$this->config['trackingEnabled'] || $key === '')
      {
        throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Pelacakan BinderByte belum diaktifkan.');
      }
      $url = 'https://api.binderbyte.com/v1/track?' . http_build_query([
        'api_key' => $key, 'courier' => $code, 'awb' => $waybill
      ], '', '&', PHP_QUERY_RFC3986);
      $response = ($this->http)('GET', $url, []);
      $body = $response['body'] ?? null;
      if ($response['status'] !== 200 || (int) ($body['status'] ?? 0) !== 200
        || strcasecmp((string) ($body['data']['summary']['awb'] ?? ''), $waybill) !== 0)
      {
        if ($response['status'] === 429 || preg_match('/credit|kuota|quota/i', (string) ($body['message'] ?? '')))
        {
          throw new HttpException(429, 'SHIPPING_QUOTA', 'Kuota pelacakan sedang habis.');
        }
        throw new HttpException(503, 'TRACKING_NOT_READY', 'Kurir belum menyediakan pembaruan untuk resi ini.');
      }
      $status = strtoupper(trim((string) ($body['data']['summary']['status'] ?? '')));
      $events = $body['data']['history'] ?? [];
      if (!preg_match('/^[A-Z][A-Z _-]{0,29}$/D', $status) || !is_array($events))
      {
        throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Status pelacakan dari kurir belum dapat dibaca.');
      }
      $history = [];
      foreach (array_slice($events, 0, 100) as $event)
      {
        if (is_array($event))
        {
          $history[] = ['date' => mb_substr((string) ($event['date'] ?? ''), 0, 32),
            'description' => mb_substr(trim((string) ($event['desc'] ?? '')), 0, 500),
            'location' => mb_substr(trim((string) ($event['location'] ?? '')), 0, 150)];
        }
      }
      $m = $this->mapping;
      $statement = $this->db->prepare("UPDATE {$m['table']} SET {$m['status']} = ?, {$m['history']} = ?,
        {$m['lastChecked']} = UTC_TIMESTAMP() WHERE {$m['id']} = ? AND {$m['waybill']} = ? AND {$m['courier']} = ?");
      $statement->execute([$status, json_encode($history, JSON_THROW_ON_ERROR), $stored['shipment_id'], $waybill, $stored['courier_code']]);
      if ($statement->rowCount() !== 1)
      {
        throw new HttpException(409, 'TRACKING_CHANGED', 'Resi berubah saat diperiksa. Buka ulang detail pesanan.');
      }
      return ['source' => 'api', 'trackingStatus' => $status, 'history' => $history,
        'lastTrackedAt' => gmdate('Y-m-d\TH:i:s\Z')];
    });
  }

  private function shipment(string $waybill, string $courier): array
  {
    $m = $this->mapping;
    $aliases = array_keys($this->config['courierAliases'], $courier, true);
    $marks = implode(', ', array_fill(0, count($aliases), '?'));
    $statement = $this->db->prepare("SELECT s.{$m['id']} AS shipment_id, s.{$m['courier']} AS courier_code,
      s.{$m['shipmentStatus']} AS shipment_status, s.{$m['status']} AS tracking_status, s.{$m['history']} AS history_json,
      s.{$m['lastChecked']} AS last_checked, COALESCE(s.{$m['handoff']}, s.{$m['created']}) AS waybill_created
      FROM {$m['table']} s JOIN {$m['orders']} o ON o.{$m['ordersId']} = s.{$m['orderId']}
      WHERE s.{$m['waybill']} = ? AND o.{$m['customer']} = ? AND LOWER(s.{$m['courier']}) IN ($marks)
      ORDER BY s.{$m['id']} DESC LIMIT 1");
    $statement->execute([$waybill, $this->customerId, ...$aliases]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    if ($row === false)
    {
      throw new HttpException(404, 'TRACKING_NOT_FOUND', 'Resi tidak ditemukan untuk akun ini.');
    }
    return $row;
  }

  private function reuse(array $row): ?array
  {
    $status = match ($row['shipment_status'])
    {
      'TERKIRIM' => 'DELIVERED',
      'DIKEMBALIKAN' => 'RETURNED',
      default => $row['tracking_status'],
    };
    $history = json_decode($row['history_json'] ?? '[]', true);
    $last = $row['last_checked'] === null ? null : str_replace(' ', 'T', $row['last_checked']) . 'Z';
    $result = ['trackingStatus' => $status, 'history' => is_array($history) ? $history : [], 'lastTrackedAt' => $last];
    if (in_array($status, self::FINAL, true))
    {
      return ['source' => 'database_final', ...$result];
    }
    if ($result['history'] === [] && time() - strtotime($row['waybill_created'] . ' UTC') < self::FIRST_DELAY)
    {
      return ['source' => 'pending', ...$result, 'message' => 'Paket baru diproses kurir. Riwayat bisa muncul setelah enam jam.'];
    }
    if ($last !== null && time() - strtotime($last) < self::COOLDOWN)
    {
      return ['source' => 'database_cooldown', ...$result];
    }
    return null;
  }
}
