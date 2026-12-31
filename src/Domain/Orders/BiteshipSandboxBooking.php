<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use Closure;
use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Http\Controllers\Customer\CheckoutController;
use RylvaGreen\Http\HttpException;

final class BiteshipSandboxBooking
{
  private const SERVICES = [
    'jne' => ['reg', 'yes', 'oke'],
    'jnt' => ['ez'],
    'sicepat' => ['reg', 'best', 'gokil'],
  ];

  // Layanan parcel dengan COD yang dikonfirmasi dalam dokumentasi Rates API.
  private const COD_SERVICES = [
    'jne' => ['ctc'],
    'sicepat' => ['reg', 'best'],
  ];
  private const MAX_COD_RUPIAH = 15_000_000;
  private const COD_DISBURSEMENT = '7_days';

  public static function configured(): bool
  {
    $key = AppConfig::get('BITESHIP_TEST_API_KEY', '');
    return (CheckoutController::stagingSandboxAvailable() || CheckoutController::productionSandboxInterimAvailable())
      && str_starts_with($key, 'biteship_test.')
      && strlen($key) > strlen('biteship_test.')
      && (int) AppConfig::get('SHIPPING_ORIGIN_LOCATION_ID', '0') > 0
      && preg_match('/^[0-9]{5}$/D', AppConfig::get('SHIPPING_ORIGIN_POSTAL_CODE', '')) === 1;
  }

  public static function supportsCod(string $courier, string $service, int $amount): bool
  {
    return $amount > 0 && $amount <= self::MAX_COD_RUPIAH
      && in_array(strtolower(trim($service)), self::COD_SERVICES[strtolower(trim($courier))] ?? [], true);
  }

  public static function available(array $order): bool
  {
    if ($order['status_pesanan'] !== 'SEDANG_DISIAPKAN'
      || !self::configured())
    {
      return false;
    }

    $courier = strtolower(trim($order['kode_kurir_pilihan'] ?? ''));
    $service = strtolower(trim($order['layanan_kurir_pilihan'] ?? ''));
    if ((bool) $order['mengandung_produk_mudah_layu'])
    {
      $address = json_decode($order['snapshot_alamat_pengiriman'] ?? '{}', true);
      return $order['status_pembayaran'] === 'BERHASIL' && !(bool) $order['status_adalah_cod']
        && in_array($courier, BiteshipInstantRates::couriers(), true)
        && is_array($address['localDelivery'] ?? null) && preg_match('/^[a-z0-9_-]{1,40}$/D', $service);
    }
    if ((bool) $order['status_adalah_cod'])
    {
      return $order['status_pembayaran'] === 'MENUNGGU'
        && self::supportsCod($courier, $service, (int) $order['total_tagihan_rupiah']);
    }

    return $order['status_pembayaran'] === 'BERHASIL'
      && in_array($service, self::SERVICES[$courier] ?? [], true);
  }

  public static function create(PDO $connection, array $order, mixed $originPhoneInput, ?Closure $transport = null): array
  {
    if (!self::available($order))
    {
      throw new HttpException(409, 'BITESHIP_UNAVAILABLE', 'Booking Biteship Sandbox belum tersedia untuk pesanan ini.');
    }

    $originQuery = $connection->prepare("SELECT nama_lokasi, alamat_lokasi FROM lokasi_stok WHERE id = ? AND status_aktif = 'AKTIF'");
    $originQuery->execute([(int) AppConfig::get('SHIPPING_ORIGIN_LOCATION_ID')]);
    $origin = $originQuery->fetch(PDO::FETCH_ASSOC);
    $recipient = json_decode($order['snapshot_alamat_pengiriman'], true, 32, JSON_THROW_ON_ERROR);
    $local = (bool) $order['mengandung_produk_mudah_layu'] ? $recipient['localDelivery'] ?? null : null;
    if (is_array($local))
    {
      $origin = ['nama_lokasi' => $local['originName'] ?? '', 'alamat_lokasi' => $local['originAddress'] ?? ''];
    }
    $destinationPhone = self::phone($recipient['recipientPhone'] ?? '');
    $originPhone = self::phone(is_string($originPhoneInput) ? $originPhoneInput : '');
    if (!$origin || trim($origin['alamat_lokasi'] ?? '') === '' || $originPhone === null || $destinationPhone === null
      || !preg_match('/^[0-9]{5}$/D', $recipient['postcode'] ?? '') || empty($recipient['street']) || empty($recipient['recipient']))
    {
      throw new HttpException(422, 'BITESHIP_ADDRESS', 'Lengkapi alamat dan nomor telepon gudang serta penerima.');
    }

    $itemQuery = $connection->prepare('SELECT nama_produk_snapshot, sku_snapshot, kuantitas,
      harga_satuan_final_snapshot, berat_satuan_gram_snapshot FROM item_pesanan WHERE pesanan_id = ? ORDER BY id');
    $itemQuery->execute([(int) $order['id']]);
    $items = array_map(static fn (array $item): array => [
      'name' => $item['nama_produk_snapshot'], 'sku' => $item['sku_snapshot'], 'quantity' => (int) $item['kuantitas'],
      'value' => (int) $item['harga_satuan_final_snapshot'], 'weight' => (int) $item['berat_satuan_gram_snapshot'],
    ], $itemQuery->fetchAll(PDO::FETCH_ASSOC));
    if ($items === [] || min(array_column($items, 'weight')) < 1)
    {
      throw new HttpException(422, 'BITESHIP_ITEMS', 'Lengkapi berat barang sebelum booking Biteship Sandbox.');
    }

    $reference = 'rylva-uat-' . $order['nomor_pesanan'];
    $send = $transport ?? self::request(...);
    $cod = (bool) $order['status_adalah_cod'];
    $amount = (int) ($order['total_tagihan_rupiah'] ?? 0);
    $courier = strtolower(trim($order['kode_kurir_pilihan']));
    $service = strtolower(trim($order['layanan_kurir_pilihan']));
    $payload = [
      'reference_id' => $reference,
      'origin_contact_name' => $origin['nama_lokasi'],
      'origin_contact_phone' => $originPhone,
      'origin_address' => $origin['alamat_lokasi'],
      'origin_postal_code' => (int) AppConfig::get('SHIPPING_ORIGIN_POSTAL_CODE'),
      'destination_contact_name' => $recipient['recipient'],
      'destination_contact_phone' => $destinationPhone,
      'destination_address' => $recipient['street'],
      'destination_postal_code' => (int) $recipient['postcode'],
      'courier_company' => $courier,
      'courier_type' => $service,
      'delivery_type' => 'now',
      'items' => $items,
    ];
    if (is_array($local))
    {
      $originPoint = BiteshipInstantRates::point($local['origin'] ?? null);
      $destinationPoint = BiteshipInstantRates::point($local['destination'] ?? null);
      $pickup = \DateTimeImmutable::createFromFormat(DATE_ATOM, $local['pickupAt'] ?? '');
      $now = DeliverySchedule::now();
      $slotQuery = $connection->prepare('SELECT jam_selesai_wib FROM slot_pengiriman WHERE kode_slot = ?');
      $slotQuery->execute([$order['slot_pengiriman_kode']]);
      $end = $slotQuery->fetchColumn();
      if (!$originPoint || !$destinationPoint || !$pickup || !$end || !is_array($local['items'] ?? null)
        || !preg_match('/^[0-9]{5}$/D', (string) ($local['originPostalCode'] ?? '')))
      {
        throw new HttpException(422, 'BITESHIP_ADDRESS', 'Rincian lokasi atau jadwal Biteship belum lengkap.');
      }
      $until = new \DateTimeImmutable($order['tanggal_pengiriman'] . ' ' . $end, $now->getTimezone());
      if ($now < $pickup || $now >= $until
        || $now->getTimestamp() + (int) $local['durationMinutes'] * 60 >= $now->modify('tomorrow')->getTimestamp())
      {
        throw new HttpException(409, 'CALENDAR_CONFLICT', 'Booking Instan dilakukan saat paket siap dalam jadwal penjemputan. Jika lewat, jadwalkan ulang.');
      }
      $payload['origin_postal_code'] = (int) $local['originPostalCode'];
      $payload['origin_coordinate'] = $originPoint;
      $payload['destination_coordinate'] = $destinationPoint;
      $payload['items'] = $local['items'];
    }
    if ($cod)
    {
      $payload['destination_cash_on_delivery'] = $amount;
      $payload['destination_cash_on_delivery_type'] = self::COD_DISBURSEMENT;
    }
    $data = $send('/v1/orders', $payload);

    if ((string) ($data['code'] ?? '') === '40002060')
    {
      $existing = self::identifier($data['details']['order_id'] ?? null);
      if ($existing !== null && ($data['details']['reference_id'] ?? null) === $reference)
      {
        $data = $send('/v1/orders/' . $existing);
      }
    }
    $orderId = self::identifier($data['id'] ?? null);
    if (($data['success'] ?? false) !== true || $orderId === null || ($data['reference_id'] ?? null) !== $reference
      || in_array($data['status'] ?? null, ['cancelled', 'rejected'], true))
    {
      if ($cod)
      {
        self::reportCodRejection((string) ($data['code'] ?? ''));
      }
      throw new HttpException(502, 'BITESHIP_BOOKING_FAILED', 'Booking belum dikonfirmasi Biteship. Periksa statusnya di dashboard Testing Mode.');
    }
    if (is_array($local) && (($data['courier']['company'] ?? null) !== $courier
      || ($data['courier']['type'] ?? null) !== $service || ($data['status'] ?? null) === 'courier_not_found'))
    {
      throw new HttpException(502, 'BITESHIP_BOOKING_FAILED', 'Kurir Biteship belum dikonfirmasi. Periksa pesanan yang sama di dashboard Testing.');
    }

    if ($cod)
    {
      $confirmed = $data['destination']['cash_on_delivery'] ?? [];
      if (($confirmed['amount'] ?? null) !== $amount || ($confirmed['amount_currency'] ?? null) !== 'IDR'
        || ($data['courier']['company'] ?? null) !== $courier || ($data['courier']['type'] ?? null) !== $service)
      {
        throw new HttpException(502, 'BITESHIP_COD_MISMATCH',
          'Nominal COD atau layanan pada booking belum cocok. Periksa pesanan yang sama di Biteship Testing.');
      }
    }

    return [
      'orderId' => $orderId,
      'reference' => self::identifier($data['courier']['waybill_id'] ?? null) ?? $orderId,
      'trackingId' => self::identifier($data['courier']['tracking_id'] ?? null),
    ];
  }

  private static function reportCodRejection(string $code): void
  {
    $message = match ($code)
    {
      '40002009', '40002031' => 'Biteship Testing menolak COD untuk layanan atau rute ini.',
      '40002028', '42200002' => 'Akun Testing ini belum diizinkan memakai COD Biteship.',
      '40002070' => 'Layanan ini belum aktif pada integrasi kurir di akun Biteship Testing.',
      default => null,
    };
    if ($message !== null)
    {
      throw new HttpException(409, 'BITESHIP_COD_UNAVAILABLE', $message);
    }
  }

  private static function phone(string $value): ?string
  {
    $number = preg_replace('/^\+?62/', '0', trim($value));
    return preg_match('/^08[0-9]{7,12}$/D', $number) ? $number : null;
  }

  private static function identifier(mixed $value): ?string
  {
    return is_string($value) && preg_match('/^[a-zA-Z0-9_-]{3,100}$/D', $value) ? $value : null;
  }

  public static function request(string $path, ?array $payload = null): array
  {
    if (!function_exists('curl_init'))
    {
      throw new HttpException(503, 'BITESHIP_UNAVAILABLE', 'Koneksi Biteship belum tersedia.');
    }
    $request = curl_init('https://api.biteship.com' . $path);
    curl_setopt_array($request, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_CONNECTTIMEOUT => 4,
      CURLOPT_TIMEOUT => 10,
      CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'Content-Type: application/json',
        'Authorization: Bearer ' . AppConfig::get('BITESHIP_TEST_API_KEY'),
      ],
    ]);
    if ($payload !== null)
    {
      curl_setopt($request, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
    }
    $body = curl_exec($request);
    curl_close($request);
    if (!is_string($body))
    {
      throw new HttpException(503, 'BITESHIP_UNAVAILABLE', 'Biteship belum merespons. Coba ulang dengan pesanan yang sama.');
    }
    $data = json_decode($body, true, 32);
    return is_array($data) ? $data : [];
  }
}
