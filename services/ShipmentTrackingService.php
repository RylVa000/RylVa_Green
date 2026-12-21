<?php
declare(strict_types=1);

namespace RylvaGreen\Shipping;

use Closure;
use PDO;
use RylvaGreen\Domain\Orders\TrackingCourier;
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

  public function trackWaybill(string $waybillNumber, string $courier, ?int $orderId = null): array
  {
    $waybill = trim($waybillNumber);
    $code = TrackingCourier::code($courier);
    if (!preg_match('/^[A-Za-z0-9._-]{3,100}$/D', $waybill))
    {
      throw new HttpException(422, 'INVALID_TRACKING_INPUT', 'Format nomor resi tidak valid. Hubungi toko untuk memeriksa resi.');
    }
    if ($code === null)
    {
      throw new HttpException(422, 'UNSUPPORTED_TRACKING_COURIER', 'Pelacakan BinderByte belum tersedia untuk kurir ini.');
    }
    $stored = $this->shipment($waybill, $code, $orderId);
    $existing = $this->reuse($stored);
    if ($existing !== null)
    {
      return $existing;
    }
    $shipmentId = $stored['shipment_id'];
    return ShippingHttp::locked($this->db, 'tracking:' . $shipmentId, function () use ($waybill, $code, $shipmentId, $orderId): array
    {
      $stored = $this->shipment($waybill, $code, $orderId);
      if ($stored['shipment_id'] !== $shipmentId)
      {
        throw new HttpException(409, 'TRACKING_CHANGED', 'Resi berubah saat diperiksa. Buka ulang detail pesanan.');
      }
      $existing = $this->reuse($stored);
      if ($existing !== null)
      {
        return $existing;
      }
      $key = trim($this->config['binderByteKey']);
      if (!$this->config['trackingEnabled'] || $key === '')
      {
        throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Pelacakan BinderByte belum diaktifkan.');
      }
      $url = 'https://api.binderbyte.com/v1/track?' . http_build_query([
        'api_key' => $key, 'courier' => $code, 'awb' => $waybill
      ], '', '&', PHP_QUERY_RFC3986);
      $response = ($this->http)('GET', $url, []);
      $body = $response['body'] ?? null;
      $providerStatus = (int) ($body['status'] ?? $response['status']);
      if ($response['status'] !== 200 || $providerStatus !== 200)
      {
        $message = is_string($body['message'] ?? null) ? $body['message'] : '';
        throw $this->providerError($response['status'], $providerStatus, $message);
      }
      $reportedWaybill = $body['data']['summary']['awb'] ?? null;
      $reportedStatus = $body['data']['summary']['status'] ?? null;
      $status = is_string($reportedStatus) ? strtoupper(trim($reportedStatus)) : '';
      $events = $body['data']['history'] ?? [];
      if (!is_string($reportedWaybill) || strcasecmp(trim($reportedWaybill), $waybill) !== 0
        || !preg_match('/^[A-Z][A-Z _-]{0,29}$/D', $status) || !is_array($events))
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
      return ['source' => 'api', 'trackingStatus' => $status, 'carrierStatus' => $status, 'history' => $history,
        'lastTrackedAt' => gmdate('Y-m-d\TH:i:s\Z')];
    });
  }

  private function shipment(string $waybill, string $courier, ?int $orderId): array
  {
    $m = $this->mapping;
    $orderCondition = $orderId === null ? '' : " AND o.{$m['ordersId']} = ? AND s.{$m['id']} = (
      SELECT latest.{$m['id']} FROM {$m['table']} latest WHERE latest.{$m['orderId']} = o.{$m['ordersId']}
      ORDER BY latest.nomor_urut_pengiriman DESC, latest.{$m['id']} DESC LIMIT 1)";
    $statement = $this->db->prepare("SELECT s.{$m['id']} AS shipment_id, s.{$m['courier']} AS courier_code,
      s.{$m['shipmentStatus']} AS shipment_status, s.{$m['status']} AS tracking_status, s.{$m['history']} AS history_json,
      s.{$m['lastChecked']} AS last_checked, COALESCE(s.{$m['handoff']}, s.{$m['created']}) AS waybill_created
      FROM {$m['table']} s JOIN {$m['orders']} o ON o.{$m['ordersId']} = s.{$m['orderId']}
      WHERE s.{$m['waybill']} = ? AND o.{$m['customer']} = ?$orderCondition ORDER BY s.{$m['id']} DESC");
    $parameters = [$waybill, $this->customerId];
    if ($orderId !== null)
    {
      $parameters[] = $orderId;
    }
    $statement->execute($parameters);
    while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false)
    {
      if (TrackingCourier::code($row['courier_code']) === $courier)
      {
        $statement->closeCursor();
        return $row;
      }
    }
    throw new HttpException(404, 'TRACKING_NOT_FOUND', 'Resi tidak ditemukan untuk akun ini.');
  }

  private function providerError(int $httpStatus, int $status, string $message): HttpException
  {
    if ($httpStatus === 429 || $status === 429 || preg_match('/credit|kuota|quota/i', $message))
    {
      return new HttpException(429, 'SHIPPING_QUOTA', 'Kuota pelacakan sedang habis. Coba lagi nanti.');
    }
    if (in_array($httpStatus, [401, 403], true) || in_array($status, [401, 403], true)
      || preg_match('/api[ _-]?key/i', $message))
    {
      return new HttpException(503, 'SHIPPING_ACCESS_UNAVAILABLE', 'Akses pelacakan kurir belum tersedia. Hubungi toko untuk bantuan.');
    }
    if (in_array($httpStatus, [404, 410], true) || in_array($status, [404, 410], true)
      || preg_match('/not found|expired|tidak ditemukan|kedaluwarsa|kadaluarsa/i', $message))
    {
      return new HttpException(503, 'TRACKING_NOT_READY', 'Resi belum terbaca atau sudah kedaluwarsa di sistem kurir. Coba lagi nanti atau hubungi toko.');
    }
    return new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Pemeriksaan status kurir sedang terganggu. Coba lagi nanti.');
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
    $result = ['trackingStatus' => $status, 'carrierStatus' => $last === null && empty($history) ? null : $row['tracking_status'],
      'history' => is_array($history) ? $history : [], 'lastTrackedAt' => $last];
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
