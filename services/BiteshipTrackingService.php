<?php
declare(strict_types=1);

namespace RylvaGreen\Shipping;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Orders\BiteshipSandboxBooking;
use RylvaGreen\Http\HttpException;

require_once __DIR__ . '/ShippingHttp.php';

final class BiteshipTrackingService
{
  private const CACHE_SECONDS = 120;
  private const FINAL = ['delivered', 'rejected', 'cancelled', 'returned'];
  private const STATUSES = [
    'confirmed' => ['Pesanan Dikonfirmasi', 'blue'],
    'allocated' => ['Kurir Ditugaskan', 'blue'],
    'picking_up' => ['Kurir Menuju Lokasi Penjemputan', 'yellow'],
    'picked' => ['Paket Telah Dijemput Kurir', 'yellow'],
    'in_transit' => ['Sedang dalam Perjalanan', 'yellow'],
    'on_hold' => ['Pengiriman Ditahan Sementara', 'orange'],
    'dropping_off' => ['Kurir Sedang Mengantar ke Alamatmu', 'light-green'],
    'delivered' => ['Paket Telah Diterima', 'green'],
    'rejected' => ['Pengiriman Dibatalkan / Dikembalikan', 'red'],
    'cancelled' => ['Pengiriman Dibatalkan / Dikembalikan', 'red'],
    'returned' => ['Pengiriman Dibatalkan / Dikembalikan', 'red'],
  ];
  private readonly Closure $http;

  public function __construct(private readonly PDO $db, private readonly int $customerId, ?callable $http = null)
  {
    $this->http = $http === null ? ShippingHttp::request(...) : Closure::fromCallable($http);
  }

  public function trackOrder(int $orderId): array
  {
    $row = $this->shipment($orderId);
    $cached = $this->cached($row);
    if ($cached !== null)
    {
      return $cached;
    }
    $shipmentId = (int) $row['shipment_id'];
    return ShippingHttp::locked($this->db, 'biteship-tracking:' . $shipmentId, function () use ($orderId, $shipmentId): array
    {
      $row = $this->shipment($orderId);
      if ((int) $row['shipment_id'] !== $shipmentId)
      {
        throw new HttpException(409, 'TRACKING_CHANGED', 'Pengiriman berubah. Buka ulang detail pesanan.');
      }
      $cached = $this->cached($row);
      if ($cached !== null)
      {
        return $cached;
      }
      return $this->refresh($row);
    });
  }

  private function shipment(int $orderId): array
  {
    $query = $this->db->prepare('SELECT o.id AS order_id, o.nomor_pesanan, s.id AS shipment_id, s.kode_kurir,
      s.nomor_resi_atau_referensi, s.riwayat_pelacakan_json, s.terakhir_dilacak_pada
      FROM pesanan o JOIN pengiriman s ON s.pesanan_id = o.id
      WHERE o.id = ? AND o.akun_pengguna_id = ?
      ORDER BY s.nomor_urut_pengiriman DESC, s.id DESC LIMIT 1');
    $query->execute([$orderId, $this->customerId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['kode_kurir'] !== 'BITESHIP_TEST')
    {
      throw new HttpException(404, 'TRACKING_NOT_FOUND', 'Pengiriman Biteship tidak ditemukan untuk pesanan ini.');
    }
    return $row;
  }

  private function cached(array $row): ?array
  {
    $cache = json_decode($row['riwayat_pelacakan_json'] ?? '{}', true);
    $result = $cache['tracking'] ?? null;
    if (!is_array($result))
    {
      return null;
    }
    if (in_array($result['carrierStatus'] ?? null, self::FINAL, true))
    {
      return ['source' => 'database_final', ...$result];
    }
    if ($row['terakhir_dilacak_pada'] !== null
      && time() - strtotime($row['terakhir_dilacak_pada'] . ' UTC') < self::CACHE_SECONDS)
    {
      return ['source' => isset($result['message']) ? 'pending' : 'database_cooldown', ...$result];
    }
    return null;
  }

  private function refresh(array $row): array
  {
    if (!BiteshipSandboxBooking::configured())
    {
      throw new HttpException(503, 'TRACKING_ACCESS_UNAVAILABLE', 'Akses pelacakan Biteship Testing belum tersedia.');
    }
    $cache = json_decode($row['riwayat_pelacakan_json'] ?? '{}', true);
    $orderId = self::identifier($cache['biteshipOrderId'] ?? null) ?? $this->previousBookingId((string) $row['order_id']);
    $trackingId = self::identifier($cache['biteshipTrackingId'] ?? null);
    if ($orderId === null)
    {
      throw new HttpException(404, 'TRACKING_NOT_FOUND', 'Referensi pelacakan Biteship belum ditemukan untuk pengiriman ini.');
    }
    if ($trackingId === null)
    {
      $order = $this->retrieve('orders', $orderId);
      $waybill = $row['nomor_resi_atau_referensi'];
      if (($order['id'] ?? null) !== $orderId || ($order['reference_id'] ?? null) !== 'rylva-uat-' . $row['nomor_pesanan']
        || ($waybill !== null && $waybill !== $orderId && $waybill !== ($order['courier']['waybill_id'] ?? null)))
      {
        throw new HttpException(409, 'TRACKING_CHANGED', 'Referensi booking dan pengiriman belum cocok. Hubungi toko.');
      }
      $trackingId = self::identifier($order['courier']['tracking_id'] ?? null);
    }
    if ($trackingId === null)
    {
      $pending = $this->save($row, $orderId, null, ['carrierStatus' => null, 'history' => [],
        'message' => 'Booking sudah tercatat. Riwayat kurir akan muncul setelah pelacakan tersedia.']);
      return [...$pending, 'source' => 'pending'];
    }

    $body = $this->retrieve('trackings', $trackingId);
    if (($body['id'] ?? null) !== $trackingId
      || (isset($body['order_id']) && $body['order_id'] !== $orderId)
      || !is_array($body['history'] ?? null))
    {
      throw new HttpException(503, 'TRACKING_UNAVAILABLE', 'Data pelacakan dari Biteship belum dapat dibaca.');
    }
    $history = [];
    foreach ($body['history'] as $event)
    {
      if (!is_array($event))
      {
        continue;
      }
      $date = self::date($event['updated_at'] ?? null);
      $note = self::clean($event['note'] ?? null, 500);
      $label = self::status($event['status'] ?? null)[0];
      if ($note !== '' || $date !== null)
      {
        $history[] = ['date' => $date, 'description' => $note !== '' ? $note : $label, 'location' => ''];
      }
    }
    usort($history, static fn (array $a, array $b): int => strcmp($b['date'] ?? '', $a['date'] ?? ''));
    $status = self::statusCode($body['status'] ?? null);
    [$label, $tone] = self::status($status);
    return $this->save($row, $orderId, $trackingId, [
      'carrierStatus' => $status,
      'statusLabel' => $label,
      'statusTone' => $tone,
      'courierName' => self::courierName($body['courier']['company'] ?? null),
      'waybill' => self::waybill($body['waybill_id'] ?? null),
      'origin' => self::clean($body['origin']['address'] ?? null, 300) ?: self::clean($body['origin']['city'] ?? null, 100),
      'destination' => self::clean($body['destination']['address'] ?? null, 300)
        ?: self::clean($body['destination']['city'] ?? null, 100),
      'updatedAt' => self::date($body['updated_at'] ?? null) ?? ($history[0]['date'] ?? null),
      'history' => array_slice($history, 0, 100),
    ]);
  }

  private function previousBookingId(string $orderId): ?string
  {
    $query = $this->db->prepare("SELECT nilai_sesudah_json FROM vw_log_audit
      WHERE jenis_objek = 'pesanan' AND id_objek = ? AND kode_tindakan = 'ORDER_FULFILLMENT_UPDATED'
      AND hasil_tindakan = 'BERHASIL' AND JSON_EXTRACT(nilai_sesudah_json, '$.biteshipOrderId') IS NOT NULL
      ORDER BY id DESC LIMIT 1");
    $query->execute([$orderId]);
    $saved = json_decode((string) $query->fetchColumn(), true);
    return self::identifier($saved['biteshipOrderId'] ?? null);
  }

  private function save(array $row, string $orderId, ?string $trackingId, array $result): array
  {
    $payload = json_encode(['biteshipOrderId' => $orderId, 'biteshipTrackingId' => $trackingId, 'tracking' => $result],
      JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    $statement = $this->db->prepare("UPDATE pengiriman SET riwayat_pelacakan_json = ?, status_pelacakan_terakhir = ?,
      terakhir_dilacak_pada = UTC_TIMESTAMP() WHERE id = ? AND kode_kurir = 'BITESHIP_TEST'
      AND COALESCE(nomor_resi_atau_referensi, '') = COALESCE(?, '')");
    $statement->execute([
      $payload, $result['carrierStatus'] ?? 'PENDING', $row['shipment_id'], $row['nomor_resi_atau_referensi'],
    ]);
    if ($statement->rowCount() !== 1)
    {
      throw new HttpException(409, 'TRACKING_CHANGED', 'Pengiriman berubah. Buka ulang detail pesanan.');
    }
    return ['source' => 'api', ...$result];
  }

  private function retrieve(string $resource, string $id): array
  {
    $response = ($this->http)('GET', 'https://api.biteship.com/v1/' . $resource . '/' . rawurlencode($id), [
      'Authorization: Bearer ' . AppConfig::get('BITESHIP_TEST_API_KEY'),
    ]);
    $body = $response['body'] ?? null;
    if ($response['status'] === 200 && is_array($body) && ($body['success'] ?? false) === true)
    {
      return $body;
    }
    $code = (string) ($body['code'] ?? '');
    if ($response['status'] === 404 || in_array($code, ['40003001', '40002057'], true))
    {
      throw new HttpException(404, 'TRACKING_NOT_FOUND', 'Resi belum ditemukan di sistem Biteship. Buka kembali setelah kurir memperbarui data.');
    }
    if ($code === '40003002')
    {
      throw new HttpException(503, 'TRACKING_NOT_READY', 'Riwayat kurir belum tersedia dari Biteship.');
    }
    throw new HttpException(503, 'TRACKING_UNAVAILABLE', 'Pelacakan Biteship sedang tidak tersedia. Coba lagi nanti.');
  }

  private static function identifier(mixed $value): ?string
  {
    return is_string($value) && preg_match('/^[A-Za-z0-9_-]{3,100}$/D', $value) ? $value : null;
  }

  private static function waybill(mixed $value): ?string
  {
    return is_string($value) && preg_match('/^[A-Za-z0-9._-]{3,100}$/D', $value) ? $value : null;
  }

  private static function clean(mixed $value, int $length): string
  {
    return is_string($value) ? mb_substr(trim($value), 0, $length) : '';
  }

  private static function date(mixed $value): ?string
  {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?$/D', $value))
    {
      return null;
    }
    try
    {
      return (new DateTimeImmutable($value, new DateTimeZone('Asia/Jakarta')))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
    catch (\Exception)
    {
      return null;
    }
  }

  private static function statusCode(mixed $value): ?string
  {
    if (!is_string($value) || !preg_match('/^[A-Za-z_]{2,30}$/D', $value))
    {
      return null;
    }
    return strtolower(preg_replace('/(?<=[a-z])(?=[A-Z])/', '_', $value));
  }

  private static function status(mixed $value): array
  {
    return self::STATUSES[self::statusCode($value) ?? ''] ?? ['Status kurir belum diperbarui', 'neutral'];
  }

  private static function courierName(mixed $value): string
  {
    $code = self::clean($value, 40);
    return match (strtolower($code))
    {
      'jnt' => 'J&T Express',
      'jne' => 'JNE',
      'sicepat' => 'SiCepat Express',
      'pos' => 'Pos Indonesia',
      default => $code,
    };
  }
}
