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

  public static function available(array $order): bool
  {
    $courier = strtolower($order['kode_kurir_pilihan'] ?? '');
    $service = strtolower($order['layanan_kurir_pilihan'] ?? '');
    return $order['status_pesanan'] === 'SEDANG_DISIAPKAN'
      && $order['status_pembayaran'] === 'BERHASIL'
      && !(bool) $order['status_adalah_cod']
      && !(bool) $order['mengandung_produk_mudah_layu']
      && in_array($service, self::SERVICES[$courier] ?? [], true)
      && CheckoutController::stagingSandboxAvailable()
      && str_starts_with(AppConfig::get('BITESHIP_TEST_API_KEY', ''), 'biteship_test.')
      && (int) AppConfig::get('SHIPPING_ORIGIN_LOCATION_ID', '0') > 0
      && preg_match('/^[0-9]{5}$/D', AppConfig::get('SHIPPING_ORIGIN_POSTAL_CODE', '')) === 1;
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
    $data = $send('/v1/orders', [
      'reference_id' => $reference,
      'origin_contact_name' => $origin['nama_lokasi'],
      'origin_contact_phone' => $originPhone,
      'origin_address' => $origin['alamat_lokasi'],
      'origin_postal_code' => (int) AppConfig::get('SHIPPING_ORIGIN_POSTAL_CODE'),
      'destination_contact_name' => $recipient['recipient'],
      'destination_contact_phone' => $destinationPhone,
      'destination_address' => $recipient['street'],
      'destination_postal_code' => (int) $recipient['postcode'],
      'courier_company' => strtolower($order['kode_kurir_pilihan']),
      'courier_type' => strtolower($order['layanan_kurir_pilihan']),
      'delivery_type' => 'now',
      'items' => $items,
    ]);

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
      || ($data['status'] ?? null) === 'cancelled')
    {
      throw new HttpException(502, 'BITESHIP_BOOKING_FAILED', 'Booking belum dikonfirmasi Biteship. Periksa statusnya di dashboard Testing Mode.');
    }

    return ['orderId' => $orderId, 'reference' => self::identifier($data['courier']['waybill_id'] ?? null) ?? $orderId];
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

  private static function request(string $path, ?array $payload = null): array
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
