<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetOrders;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Accounts\Services\CustomerAddressService;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Catalog\CartService;
use RylvaGreen\Domain\Catalog\PublicCatalogRepository;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Domain\Stock\Services\FefoBatchAllocatorService;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Domain\Stock\Services\StockReservationService;
use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Courier\MockCourierProviderAdapter;
use RylvaGreen\Infrastructure\Integration\MockWebhookVerifier;
use RylvaGreen\Shipping\ShippingRateService;

final class CheckoutService
{
  private const ONLINE_METHODS = [
    'qris' => ['QRIS', 'qris'],
    'wallet' => ['E_WALLET', 'wallet'],
    'va' => ['VIRTUAL_ACCOUNT', 'virtualAccount'],
    'transfer' => ['TRANSFER_BANK', 'transfer'],
    'card' => ['KARTU_KREDIT_DEBIT', 'card'],
  ];

  private readonly CartService $cart;
  private readonly SystemParameterStore $parameters;

  public function __construct(private readonly PDO $connection, private readonly string $secret,
    private readonly string $policyVersion, private readonly string $environment, private readonly ?string $paymentMode = null,
    private readonly ?\Closure $biteshipTransport = null)
  {
    $this->cart = new CartService($connection);
    $this->parameters = new SystemParameterStore($connection);
  }

  public function state(int $owner): array
  {
    $cart = $this->cart->read($owner);
    $shipping = AppConfig::boolean('SHIPPING_RATES_ENABLED')
      ? require dirname(__DIR__, 3) . '/config/shipping_config.php' : null;
    $originLocationId = $shipping['originLocationId'] ?? null;
    if ($originLocationId !== null && !empty($cart['items']))
    {
      $cart['items'] = $this->annotateOriginAvailability($cart['items'], (int) $originLocationId);
    }
    return ['cart' => $cart, 'addresses' => (new CustomerAddressService($this->connection))->list($owner),
      'addressLimit' => $this->parameters->value('P-26')['addresses'], 'giftLimit' => $this->parameters->value('P-10')['characters'],
      'schedule' => (new DeliverySchedule($this->connection))->state($cart['items']),
      'simulatedShipping' => $this->environment !== 'production' && !AppConfig::boolean('SHIPPING_RATES_ENABLED'),
      'paymentMode' => $this->paymentMode, 'sandboxPayment' => $this->paymentMode === 'sandbox',
      'paymentMethods' => array_keys($this->onlineMethods()),
      'codAvailable' => $this->environment !== 'production'];
  }

  private function onlineMethods(): array
  {
    return match ($this->paymentMode)
    {
      'sandbox' => self::ONLINE_METHODS,
      'production' => ['qris' => self::ONLINE_METHODS['qris']],
      default => [],
    };
  }

  public function quote(int $owner, array $input): array
  {
    $calculation = $this->calculate($owner, $input);
    $expires = time() + 300;
    return ['items' => $calculation['items'], 'services' => $calculation['services'],
      'packageWeightGrams' => self::packageWeight($calculation['items']), 'liveRates' => AppConfig::boolean('SHIPPING_RATES_ENABLED'),
      'shippingNotice' => $calculation['shippingNotice'], 'pickupAt' => $calculation['pickupAt'],
      'need_area_selection' => $calculation['areas'] !== [], 'areas' => $calculation['areas'],
      'destination_id' => $calculation['shippingRoute']['destinationId'] ?? null,
      'subtotal' => $calculation['subtotal'], 'shipping' => $calculation['service']['price'] ?? null,
      'total' => $calculation['total'], 'expires' => $expires,
      'signature' => $calculation['total'] === null ? null : $this->signature($owner, $expires, $calculation)];
  }

  public function place(int $owner, array $input, string $key): array
  {
    $prefix = $this->idempotencyPrefix($owner, $key);
    TaxonomyInput::fields($input, ['checkout', 'expires', 'signature', 'consent']);
    if (!is_array($input['checkout'] ?? null) || ($input['consent'] ?? null) !== true || !is_int($input['expires'] ?? null)
      || !is_string($input['signature'] ?? null))
    {
      TaxonomyInput::fail('Setujui kuotasi dan rincian pesanan sebelum membuat pesanan.');
    }
    $checkout = $input['checkout'];
    $digest = substr(hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)), 0, 32);
    $this->connection->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use
      ($owner, $input, $checkout, $prefix, $digest): array
    {
      $this->cart->lockOwner($owner);
      $previous = $this->order($owner, $prefix);
      if ($previous !== null)
      {
        if (!hash_equals($prefix . ':' . $digest, $previous['kunci_idempotensi_checkout']))
        {
          throw new HttpException(409, 'ORDER_KEY_CONFLICT', 'Kunci pesanan sudah dipakai untuk rincian yang berbeda.');
        }
        return $this->result($previous);
      }
      $method = $checkout['method'] ?? null;
      $cod = $method === 'cod';
      $onlineMethod = is_string($method) ? ($this->onlineMethods()[$method] ?? null) : null;
      if ($input['expires'] <= time() || $this->policyVersion === ''
        || ($cod && $this->environment === 'production') || (!$cod && $onlineMethod === null))
      {
        throw new HttpException(409, 'CHECKOUT_CHANGED', 'Perbarui kuotasi dan pilih metode pembayaran yang tersedia.');
      }
      $selection = $this->selection($owner, $checkout);
      $ids = array_values(array_unique(array_column($selection, 'productId')));
      $marks = implode(', ', array_fill(0, count($ids), '?'));
      $this->rows("SELECT id FROM produk WHERE id IN ($marks) ORDER BY id FOR UPDATE", $ids);
      $data = $this->calculate($owner, $checkout, true);
      if ($data['total'] === null || ($cod && !$data['service']['cod'])
        || !hash_equals($this->signature($owner, $input['expires'], $data), $input['signature']))
      {
        throw new HttpException(409, 'CHECKOUT_CHANGED', 'Rincian pesanan berubah. Perbarui total dan setujui kembali.');
      }
      $pickup = $this->schedule($data['date'], $data['slot'], $data['perishable'], true, $data['leadHours']);
      if ($pickup?->format(DATE_ATOM) !== $data['pickupAt'])
      {
        throw new HttpException(409, 'CHECKOUT_CHANGED', 'Waktu penjemputan berubah. Perbarui jadwal pengiriman.');
      }
      $number = $this->number();
      $now = gmdate('Y-m-d H:i:s');
      $minutes = $cod ? 0 : $this->parameters->value('P-40')[$onlineMethod[1]];
      if (!$cod && ($minutes < 6 || $minutes > 10080))
      {
        throw new HttpException(503, 'PAYMENT_UNAVAILABLE', 'Durasi metode pembayaran belum sesuai dengan Midtrans.');
      }
      $deadline = $cod ? null : gmdate('Y-m-d H:i:s', time() + $minutes * 60);
      if (!$cod && $pickup !== null && strtotime($deadline . ' UTC') >= $pickup->getTimestamp())
      {
        $deadline = gmdate('Y-m-d H:i:s', min(time() + 60 * 60, $pickup->getTimestamp() - 60));
      }
      $orderStatus = $cod ? 'SIAP_DIPROSES' : 'MENUNGGU_PEMBAYARAN';
      $paymentMethod = $cod ? 'COD' : $onlineMethod[0];
      $orderId = $this->insert('pesanan', [
        'nomor_pesanan' => $number, 'kunci_idempotensi_checkout' => $prefix . ':' . $digest,
        'akun_pengguna_id' => $owner, 'status_pesanan' => $orderStatus,
        'metode_pembayaran_utama' => $paymentMethod, 'status_adalah_cod' => (int) $cod,
        'snapshot_alamat_pengiriman' => json_encode($data['address'], JSON_THROW_ON_ERROR),
        'mengandung_produk_mudah_layu' => (int) $data['perishable'], 'tanggal_pengiriman' => $data['date'] ?: null,
        'slot_pengiriman_kode' => $data['slot'] ?: null, 'kode_kurir_pilihan' => $data['service']['courierCode'] ?? 'SIMULASI',
        'layanan_kurir_pilihan' => $data['service']['providerService'] ?? $data['service']['id'], 'pesan_kartu_ucapan' => $data['gift']['message'],
        'nama_pengirim_kartu' => $data['gift']['from'], 'subtotal_produk_rupiah' => $data['subtotal'],
        'biaya_pengiriman_rupiah' => $data['service']['price'], 'total_tagihan_rupiah' => $data['total'],
        'waktu_siap_diproses' => $cod ? $now : null, 'waktu_batas_pembayaran' => $deadline
      ]);
      $ledger = new StockLedgerService($connection);
      $reservations = new StockReservationService($connection);
      foreach ($data['items'] as $item)
      {
        $itemId = $this->insert('item_pesanan', [
          'pesanan_id' => $orderId, 'produk_id' => $item['productId'], 'varian_produk_id' => $item['variantId'],
          'sku_snapshot' => $item['sku'], 'nama_produk_snapshot' => $item['name'], 'nama_varian_snapshot' => $item['variant'] ?: null,
          'satuan_jual_snapshot' => strtoupper($item['unit']), 'jenis_produk_snapshot' => $item['productType'],
          'jenis_penanganan_snapshot' => $item['handling'] === 'perishable' ? 'MUDAH_LAYU' : 'TAHAN_LAMA',
          'harga_normal_satuan_snapshot' => $item['bouquetQuote']['basePrice'] ?? $item['basePrice'],
          'harga_diskon_satuan_snapshot' => $item['price'] < $item['basePrice'] ? $item['price'] : null,
          'tambahan_harga_kustomisasi_satuan' => $item['bouquetQuote']['extra'] ?? 0,
          'harga_satuan_final_snapshot' => $item['price'], 'berat_satuan_gram_snapshot' => $item['weight'],
          'kuantitas' => $item['quantity'], 'subtotal_baris_rupiah' => $item['price'] * $item['quantity'],
          'deskripsi_penting_snapshot' => $item['note'] ?: null
        ]);
        if (isset($item['bouquetQuote']))
        {
          (new BouquetOrders($connection))->createProduction($orderId, $itemId, $data['locationId'], $item['bouquetQuote'],
            $item['quantity'], $data['date'], $data['slot'], $pickup?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        }
        elseif ($cod)
        {
          $productId = (int) $item['productId'];
          $variantId = $item['variantId'] === null ? null : (int) $item['variantId'];
          if (!empty($item['batchRequired']))
          {
            $allocations = (new FefoBatchAllocatorService($connection))
              ->allocate($productId, $variantId, $data['locationId'], (int) $item['quantity']);
            foreach ($allocations as $slice)
            {
              $ledger->record(['productId' => $productId, 'variantId' => $variantId,
                'locationId' => $data['locationId'], 'batchId' => $slice['batchId'],
                'type' => 'KOMIT_COD', 'delta' => -$slice['quantity'],
                'referenceType' => 'PESANAN', 'referenceId' => $orderId,
                'idempotencyKey' => 'checkout-cod-' . $orderId . '-' . $item['lineId'] . '-b' . $slice['batchId'],
                'actorId' => $owner, 'reason' => 'Komit COD checkout (FEFO batch)']);
            }
          }
          else
          {
            $ledger->record(['productId' => $productId, 'variantId' => $variantId,
              'locationId' => $data['locationId'], 'type' => 'KOMIT_COD', 'delta' => -$item['quantity'],
              'referenceType' => 'PESANAN', 'referenceId' => $orderId, 'idempotencyKey' => 'checkout-cod-' . $orderId . '-' . $item['lineId'],
              'actorId' => $owner, 'reason' => 'Komit COD checkout lokal']);
          }
        }
        else
        {
          $reservations->reserve($orderId, $itemId, $item, $data['locationId'], $paymentMethod, $deadline);
        }
      }
      if (!$cod)
      {
        $this->insert('percobaan_pembayaran_pesanan', [
          'pesanan_id' => $orderId, 'metode_pembayaran' => $paymentMethod,
          'nama_penyedia_gateway' => VendorPaymentGatewayAdapter::providerForMode($this->paymentMode),
          'id_transaksi_gateway' => VendorPaymentGatewayAdapter::reference($number, PaymentConfirmationAlgorithm::key($number)),
          'nominal_tagihan_rupiah' => $data['total'], 'waktu_kedaluwarsa_percobaan' => $deadline,
          ...($data['provider'] !== '' ? ['instruksi_pembayaran_json' => json_encode(['provider' => $data['provider']], JSON_THROW_ON_ERROR)] : []),
        ]);
      }
      $this->insert('pengiriman', ['pesanan_id' => $orderId, 'kode_kurir' => $data['service']['courierCode'] ?? 'SIMULASI',
        'nama_layanan_kurir' => isset($data['service']['courierCode']) ? $data['service']['name'] : $data['service']['id']]);
      $this->cart->consume($owner, $data['items']);
      $reason = $cod ? 'Pelanggan menyetujui checkout COD lokal.' : 'Pelanggan menyetujui checkout Midtrans.';
      OrderHistory::append($connection, $orderId, $cod ? 'T_20' : 'T_01', null, $orderStatus, 'MENUNGGU', 'PELANGGAN', $owner, $reason);
      $audit(['actorId' => $owner, 'role' => 'CUSTOMER', 'action' => 'ORDER_PLACED', 'objectType' => 'pesanan',
        'objectId' => (string) $orderId, 'after' => ['orderNo' => $number, 'total' => $data['total'], 'policyVersion' => $this->policyVersion],
        'reason' => $reason]);
      return $this->result($this->order($owner, $prefix));
    });
  }

  public function inspect(int $owner, string $key): array
  {
    $row = $this->order($owner, $this->idempotencyPrefix($owner, $key));
    if ($row === null)
    {
      throw new HttpException(404, 'ORDER_NOT_FOUND', 'Pesanan dengan identitas ini belum tercatat.');
    }
    return $this->result($row);
  }

  private function calculate(int $owner, array $input, bool $placing = false): array
  {
    if ($this->environment === 'production' && !AppConfig::boolean('SHIPPING_RATES_ENABLED'))
    {
      throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Tarif pengiriman belum tersedia untuk Checkout.');
    }
    TaxonomyInput::fields($input, ['revision', 'items', 'addressId', 'date', 'slot', 'serviceId', 'method', 'provider', 'gift', 'destination_id']);
    $method = TaxonomyInput::text($input, 'method', 0, 12);
    $provider = TaxonomyInput::text($input, 'provider', 0, 24);
    if ($provider !== '' && !in_array($provider, VendorPaymentGatewayAdapter::channelsForMethod($this->onlineMethods()[$method][0] ?? ''), true))
    {
      TaxonomyInput::fail('Pilihan bank atau dompet digital tidak tersedia untuk metode pembayaran ini.');
    }
    $selection = $this->selection($owner, $input);
    $skus = (new PublicCatalogRepository($this->connection))->cartSkus(array_values(array_unique(array_column($selection, 'productId'))));
    $items = [];
    $productUnits = [];
    $skuShortages = [];
    foreach ($selection as $item)
    {
      if (isset($item['configurationDraft']))
      {
        $bouquets = new BouquetOrders($this->connection);
        $quote = $bouquets->quote([...$item['configurationDraft'], 'quantity' => $item['quantity']]);
        $maxBouquet = $bouquets->available($quote['needs']);
        if (!$item['available'] || $quote['version'] !== $item['configurationRevision'] || $quote['unitPrice'] !== $item['price']
          || $item['quantity'] > $maxBouquet)
        {
          $skuShortages[] = [
            'lineId' => $item['lineId'],
            'name' => $item['name'],
            'variant' => $item['variant'] ?? '',
            'requested' => (int) $item['quantity'],
            'available' => max(0, $maxBouquet),
            'reason' => $maxBouquet <= 0
              ? 'Bahan rakitan buket sedang habis.'
              : 'Bahan rakitan buket mencukupi maksimal ' . $maxBouquet . ' unit.',
          ];
          continue;
        }
        $id = $item['productId'];
        $productUnits[$id] = ($productUnits[$id] ?? 0) + $item['quantity'];
        $items[] = [...$item, 'price' => $quote['unitPrice'], 'basePrice' => $quote['unitPrice'], 'weight' => $quote['weight'],
          'productType' => 'BUKET_KUSTOM', 'bouquetQuote' => $quote];
        continue;
      }
      $sku = $skus[$item['lineId']] ?? null;
      if ($sku === null || $item['quantity'] > (int) $sku['availableStock'])
      {
        $avail = $sku === null ? 0 : max(0, (int) $sku['availableStock']);
        $physicalAvail = $sku === null ? 0 : max(0, (int) ($sku['physicalAvailableStock'] ?? $avail));
        $batchShortage = $sku !== null && !empty($sku['batchRequired']) && $avail < $physicalAvail;
        $reason = $batchShortage
          ? ($avail <= 0
            ? 'Stok batch layak jual di gudang asal habis atau kedaluwarsa.'
            : 'Stok batch layak jual di gudang asal tersisa ' . $avail . ' unit.')
          : ($avail <= 0
            ? 'Stok produk sedang habis atau tidak aktif.'
            : 'Stok produk tersisa ' . $avail . ' unit.');
        $skuShortages[] = [
          'lineId' => $item['lineId'],
          'name' => $item['name'],
          'variant' => $item['variant'] ?? '',
          'requested' => (int) $item['quantity'],
          'available' => $avail,
          'reason' => $reason,
        ];
        continue;
      }
      $id = $item['productId'];
      $productUnits[$id] = ($productUnits[$id] ?? 0) + $item['quantity'];
      $items[] = [...$item, 'price' => (int) $sku['price'], 'basePrice' => (int) $sku['basePrice'],
        'weight' => (int) $sku['weight'], 'productType' => $sku['productType'], 'batchRequired' => (bool) $sku['batchRequired']];
    }
    if ($skuShortages !== [])
    {
      $labels = array_map(
        static fn (array $s): string => $s['name'] . ' (tersedia ' . $s['available'] . ')',
        $skuShortages
      );
      throw new HttpException(
        409,
        'CHECKOUT_CHANGED',
        'Stok tidak mencukupi untuk: ' . implode(', ', $labels) . '. Kurangi jumlah atau hapus item bertanda abu-abu.',
        ['unavailableItems' => $skuShortages]
      );
    }
    $limits = $this->parameters->value('P-05');
    if (max($productUnits) > $limits['perProduct'] || array_sum($productUnits) > $limits['perOrder'])
    {
      TaxonomyInput::fail('Jumlah pesanan melewati batas pembelian.');
    }
    $date = TaxonomyInput::text($input, 'date', 0, 10);
    $slot = TaxonomyInput::text($input, 'slot', 0, 5);
    $perishable = in_array('perishable', array_column($items, 'handling'), true);
    $schedule = new DeliverySchedule($this->connection);
    $leadHours = $perishable ? $schedule->leadHours($items) : null;
    $pickup = $this->schedule($date, $slot, $perishable, false, $leadHours);
    $addresses = array_column((new CustomerAddressService($this->connection))->list($owner), null, 'id');
    $address = isset($input['addressId']) ? $addresses[TaxonomyInput::id($input['addressId'])] ?? null : null;
    if (isset($input['addressId']) && $address === null)
    {
      throw new HttpException(409, 'ADDRESS_CHANGED', 'Alamat ini tidak tersedia di buku alamat akun.');
    }
    $shipping = AppConfig::boolean('SHIPPING_RATES_ENABLED')
      ? require dirname(__DIR__, 3) . '/config/shipping_config.php' : null;
    $locationId = $this->location($items, $shipping);
    $subtotal = array_sum(array_map(static fn (array $item): int => $item['price'] * $item['quantity'], $items));
    $services = [];
    $shippingRoute = null;
    $areas = [];
    $shippingNotice = '';
    $localDelivery = null;
    if ($address !== null && $shipping === null)
    {
      $services = $this->simulationRates($locationId, $address, $items, $perishable);
    }
    elseif ($address !== null && !$perishable)
    {
      $destinationId = isset($input['destination_id']) ? TaxonomyInput::id($input['destination_id']) : null;
      $delivery = $this->postalRates($shipping, $address, self::packageWeight($items), $subtotal, $destinationId, $placing);
      $shippingRoute = $delivery['route'] ?? null;
      $areas = $delivery['areas'] ?? [];
      $services = $delivery['services'] ?? [];
      if ($shippingRoute !== null)
      {
        $address['destination_id'] = $shippingRoute['destinationId'];
        foreach (['village', 'district', 'city', 'province'] as $field)
        {
          $areaValue = $delivery['area'][$field] ?? '';
          if ($areaValue !== '' && ($destinationId !== null || trim($address[$field] ?? '') === ''))
          {
            $address[$field] = $areaValue;
          }
        }
      }
    }
    elseif ($address !== null && $perishable)
    {
      $destination = BiteshipInstantRates::point($address['point'] ?? null);
      if ($pickup === null)
      {
        $shippingNotice = 'Pilih tanggal dan slot pengiriman yang tersedia untuk melihat tarif Instan dan Same-Day.';
      }
      elseif ($destination === null)
      {
        $shippingNotice = 'Tentukan titik lokasi penerima pada peta melalui Ubah Alamat untuk menghitung ongkir Instan dan Same-Day.';
      }
      elseif (!BiteshipInstantRates::configured())
      {
        $shippingNotice = 'Layanan Biteship belum terkonfigurasi. Hubungi toko untuk pengiriman produk Mudah Layu.';
      }
      else
      {
        $rates = new BiteshipInstantRates($this->connection, $this->biteshipTransport);
        $origin = BiteshipInstantRates::origin();
        $originLocation = $this->rows('SELECT nama_lokasi, alamat_lokasi FROM lokasi_stok WHERE id = ?', [$locationId])[0] ?? null;
        if (!$originLocation || trim($originLocation['alamat_lokasi'] ?? '') === '')
        {
          throw new HttpException(503, 'SHIPPING_ORIGIN_UNAVAILABLE', 'Alamat lengkap gudang Biteship belum tersedia.');
        }
        $package = $rates->package($items);
        $services = $rates->quote($origin, $destination, $package, $pickup, $placing);
        $localDelivery = ['pickupAt' => $pickup->format(DATE_ATOM), 'origin' => $origin,
          'originLocationId' => $locationId, 'originName' => $originLocation['nama_lokasi'],
          'originAddress' => $originLocation['alamat_lokasi'], 'originPostalCode' => BiteshipInstantRates::originPostalCode(),
          'destination' => $destination, 'items' => $package, 'leadHours' => $leadHours];
        if ($services === [])
        {
          $shippingNotice = 'Belum ada layanan Instan atau Same-Day yang dapat menyelesaikan pengiriman pada hari tersebut. Pilih jadwal atau alamat lain.';
        }
      }
    }
    $service = array_column($services, null, 'id')[TaxonomyInput::text($input, 'serviceId', 0, 50)] ?? null;
    if ($service !== null && $localDelivery !== null)
    {
      $address['localDelivery'] = [...$localDelivery, 'durationMinutes' => $service['durationMinutes']];
    }
    $gift = $input['gift'] ?? [];
    if (!is_array($gift))
    {
      TaxonomyInput::fail('Rincian kartu ucapan tidak valid.');
    }
    $message = TaxonomyInput::text($gift, 'message', 0, $this->parameters->value('P-10')['characters']);
    $sender = TaxonomyInput::text($gift, 'from', 0, 100);
    return ['items' => $items, 'services' => $services, 'service' => $service, 'subtotal' => $subtotal,
      'areas' => $areas, 'shippingRoute' => $shippingRoute, 'shippingNotice' => $shippingNotice,
      'leadHours' => $leadHours, 'pickupAt' => $pickup?->format(DATE_ATOM),
      'total' => $service === null ? null : $subtotal + $service['price'],
      'address' => $address, 'locationId' => $locationId, 'date' => $date, 'slot' => $slot,
      'perishable' => $perishable, 'method' => $method, 'provider' => $provider, 'revision' => $input['revision'],
      'gift' => ['message' => $message ?: null, 'from' => $message !== '' && !($gift['anonymous'] ?? false) ? ($sender ?: null) : null]];
  }

  private function selection(int $owner, array $input): array
  {
    $cart = $this->cart->read($owner);
    if (($input['revision'] ?? null) !== $cart['revision'])
    {
      throw new HttpException(409, 'CHECKOUT_CHANGED', 'Keranjang berubah. Kembali ke Keranjang dan pilih ulang barang.');
    }
    $selected = $input['items'] ?? null;
    if (!is_array($selected) || !array_is_list($selected) || $selected === [] || count($selected) > count($cart['items']))
    {
      TaxonomyInput::fail('Pilih item yang akan dipesan dari keranjang.');
    }
    $available = array_column($cart['items'], null, 'lineId');
    $items = [];
    foreach ($selected as $row)
    {
      if (!is_array($row))
      {
        TaxonomyInput::fail('Rincian item pesanan tidak valid.');
      }
      TaxonomyInput::fields($row, ['lineId', 'quantity', 'note']);
      $id = $row['lineId'] ?? null;
      $quantity = $row['quantity'] ?? null;
      if (!is_string($id) || !isset($available[$id]) || isset($items[$id]) || !is_int($quantity) || $quantity < 1 || $quantity > 1000000)
      {
        TaxonomyInput::fail('Item terpilih harus berasal dari keranjang akun dan memiliki jumlah valid.');
      }
      $items[$id] = [...$available[$id], 'quantity' => $quantity, 'note' => TaxonomyInput::text($row, 'note', 0, 200)];
    }
    return array_values($items);
  }

  private function location(array $items, ?array $shipping): int
  {
    $held = StockReservationService::heldSql('r.');
    $origin = $shipping['originLocationId'] ?? null;
    if ($shipping !== null && $origin === null)
    {
      throw new HttpException(503, 'SHIPPING_ORIGIN_UNAVAILABLE', 'Lokasi stok asal RajaOngkir belum dikonfigurasi dengan benar.');
    }
    $locations = $this->rows("SELECT id FROM lokasi_stok WHERE status_aktif = 'AKTIF'"
      . ($origin === null ? '' : ' AND id = ?') . ' ORDER BY status_lokasi_default_jual DESC, id', $origin === null ? [] : [$origin]);
    if ($locations === [] && $origin !== null)
    {
      throw new HttpException(503, 'SHIPPING_ORIGIN_UNAVAILABLE', 'Lokasi stok asal RajaOngkir belum aktif.');
    }
    $bouquetNeeds = [];
    foreach ($items as $item)
    {
      foreach ($item['bouquetQuote']['needs'] ?? [] as $materialId => $units)
      {
        $bouquetNeeds[$materialId] = ($bouquetNeeds[$materialId] ?? 0) + $units * $item['quantity'];
      }
    }
    $bouquets = new BouquetOrders($this->connection);
    $bestShortages = null;
    foreach ($locations as $location)
    {
      $locId = (int) $location['id'];
      $shortages = $this->locationShortages($items, $locId, $held, $bouquets);
      if ($shortages === [])
      {
        return $locId;
      }
      if ($bestShortages === null || count($shortages) < count($bestShortages))
      {
        $bestShortages = $shortages;
      }
    }
    $shortages = $bestShortages ?? [];
    $labels = array_map(
      static fn (array $s): string => $s['name'] . ' (tersedia ' . $s['available'] . ')',
      $shortages
    );
    $detailText = $labels !== [] ? ' untuk: ' . implode(', ', $labels) : '';
    throw new HttpException(
      409,
      'CHECKOUT_CHANGED',
      ($origin === null
        ? 'Stok di satu lokasi pengiriman belum mencukupi' . $detailText . '. Kurangi jumlah atau hapus item bertanda abu-abu.'
        : 'Stok di gudang asal belum mencukupi' . $detailText . '. Kurangi jumlah atau hapus item bertanda abu-abu.'),
      ['unavailableItems' => $shortages]
    );
  }

  /**
   * @return list<array{lineId:string, name:string, variant:string, requested:int, available:int, reason:string}>
   */
  private function locationShortages(array $items, int $locationId, string $held, BouquetOrders $bouquets): array
  {
    $shortages = [];
    $allocator = new FefoBatchAllocatorService($this->connection);
    foreach ($items as $item)
    {
      if (isset($item['bouquetQuote']))
      {
        $needs = $item['bouquetQuote']['needs'] ?? [];
        $availBouquet = (int) $item['quantity'];
        if ($needs !== [] && !$bouquets->availableAt($needs, $locationId, $availBouquet))
        {
          $availBouquet = 0;
          for ($q = (int) $item['quantity'] - 1; $q >= 1; $q--)
          {
            if ($bouquets->availableAt($needs, $locationId, $q))
            {
              $availBouquet = $q;
              break;
            }
          }
        }
        if ($availBouquet < (int) $item['quantity'])
        {
          $shortages[] = [
            'lineId' => (string) $item['lineId'],
            'name' => (string) $item['name'],
            'variant' => (string) ($item['variant'] ?? ''),
            'requested' => (int) $item['quantity'],
            'available' => max(0, $availBouquet),
            'reason' => $availBouquet <= 0
              ? 'Bahan rakitan buket di gudang asal sedang habis.'
              : 'Bahan buket di gudang asal cukup untuk ' . $availBouquet . ' unit.',
          ];
        }
        continue;
      }

      $balance = $this->rows("SELECT s.jumlah_stok_saldo - COALESCE((SELECT SUM(r.kuantitas_direservasi)
        FROM reservasi_stok_pesanan r WHERE r.produk_id = s.produk_id AND r.varian_produk_id <=> s.varian_produk_id
        AND r.lokasi_stok_id = s.lokasi_stok_id AND $held), 0) AS available
        FROM stok_varian_produk s WHERE s.produk_id = ? AND s.varian_produk_id <=> ? AND s.lokasi_stok_id = ?",
        [$item['productId'], $item['variantId'], $locationId]);
      $locAvailable = max(0, (int) ($balance[0]['available'] ?? 0));
      $effective = $locAvailable;
      $batchShortage = false;
      if (!empty($item['batchRequired']))
      {
        $batchAvailable = $allocator->saleableAvailable(
          (int) $item['productId'],
          $item['variantId'] === null ? null : (int) $item['variantId'],
          $locationId
        );
        if ($batchAvailable < $effective)
        {
          $effective = $batchAvailable;
          $batchShortage = true;
        }
      }
      if ($effective < (int) $item['quantity'])
      {
        $reason = $batchShortage
          ? ($effective <= 0
            ? 'Stok batch layak jual di gudang asal habis atau kedaluwarsa.'
            : 'Stok batch layak jual di gudang asal tersisa ' . $effective . ' unit.')
          : ($effective <= 0
            ? 'Stok di gudang asal sedang habis.'
            : 'Stok di gudang asal tersisa ' . $effective . ' unit.');
        $shortages[] = [
          'lineId' => (string) $item['lineId'],
          'name' => (string) $item['name'],
          'variant' => (string) ($item['variant'] ?? ''),
          'requested' => (int) $item['quantity'],
          'available' => $effective,
          'reason' => $reason,
        ];
      }
    }
    return $shortages;
  }

  private function annotateOriginAvailability(array $cartItems, int $originLocationId): array
  {
    $held = StockReservationService::heldSql('r.');
    $allocator = new FefoBatchAllocatorService($this->connection);
    $productIds = array_values(array_unique(array_filter(array_map(
      static fn (array $i): int => (int) ($i['productId'] ?? 0),
      $cartItems
    ))));
    $batchFlags = [];
    if ($productIds !== [])
    {
      $in = implode(',', array_fill(0, count($productIds), '?'));
      foreach ($this->rows("SELECT id, wajib_pencatatan_batch FROM produk WHERE id IN ($in)", $productIds) as $row)
      {
        $batchFlags[(int) $row['id']] = (int) $row['wajib_pencatatan_batch'] === 1;
      }
    }
    foreach ($cartItems as &$item)
    {
      if (isset($item['configurationDraft']))
      {
        continue;
      }
      $productId = (int) ($item['productId'] ?? 0);
      $variantId = isset($item['variantId']) && $item['variantId'] !== null ? (int) $item['variantId'] : null;
      $balance = $this->rows("SELECT s.jumlah_stok_saldo - COALESCE((SELECT SUM(r.kuantitas_direservasi)
        FROM reservasi_stok_pesanan r WHERE r.produk_id = s.produk_id AND r.varian_produk_id <=> s.varian_produk_id
        AND r.lokasi_stok_id = s.lokasi_stok_id AND $held), 0) AS available
        FROM stok_varian_produk s WHERE s.produk_id = ? AND s.varian_produk_id <=> ? AND s.lokasi_stok_id = ?",
        [$productId, $variantId, $originLocationId]);
      $locAvailable = max(0, (int) ($balance[0]['available'] ?? 0));
      $effective = $locAvailable;
      $batchShortage = false;
      if ($batchFlags[$productId] ?? false)
      {
        $batchAvailable = $allocator->saleableAvailable($productId, $variantId, $originLocationId);
        if ($batchAvailable < $effective)
        {
          $effective = $batchAvailable;
          $batchShortage = true;
        }
      }
      $currentStock = max(0, (int) ($item['availableStock'] ?? 0));
      $finalAvailable = min($currentStock, $effective);
      $item['availableStock'] = $finalAvailable;
      if ($finalAvailable < (int) ($item['quantity'] ?? 1))
      {
        $existingReason = is_array($item['stockIssue'] ?? null) ? (string) ($item['stockIssue']['reason'] ?? '') : '';
        $reason = $batchShortage
          ? ($finalAvailable <= 0
            ? 'Stok batch layak jual di gudang asal habis atau kedaluwarsa.'
            : 'Stok batch layak jual di gudang asal tersisa ' . $finalAvailable . ' unit.')
          : ($existingReason !== '' && $finalAvailable === $currentStock
            ? $existingReason
            : ($finalAvailable <= 0
              ? 'Stok di gudang asal sedang habis.'
              : 'Stok di gudang asal tersisa ' . $finalAvailable . ' unit.'));
        $item['stockIssue'] = [
          'available' => $finalAvailable,
          'reason' => $reason,
        ];
      }
    }
    unset($item);
    return $cartItems;
  }

  private static function packageWeight(array $items): int
  {
    return array_sum(array_map(static fn (array $item): int => $item['weight'] * $item['quantity'], $items));
  }

  private function simulationRates(int $location, array $address, array $items, bool $perishable): array
  {
    $weight = self::packageWeight($items);
    $expiry = gmdate('Y-m-d\TH:i:s\Z', time() + 600);
    $kilograms = max(1, (int) ceil($weight / 1000));
    $options = [['serviceCode' => 'REGULER-UJI', 'serviceType' => 'REGULER', 'feeRupiah' => 12000 + $kilograms * 2000, 'validUntil' => $expiry]];
    if ($address['point'] !== null)
    {
      $options[] = ['serviceCode' => 'SAME-DAY-UJI', 'serviceType' => 'SAME_DAY', 'feeRupiah' => 20000 + $kilograms * 3000, 'validUntil' => $expiry];
    }
    $provider = new MockCourierProviderAdapter($this->environment, new MockWebhookVerifier($this->secret, 300), $options);
    return array_map(static fn (array $quote): array => [
      'id' => $quote['serviceCode'], 'name' => $quote['serviceType'] === 'REGULER' ? 'Reguler simulasi' : 'Same-day simulasi',
      'kind' => $quote['serviceType'] === 'REGULER' ? 'regular' : 'sameDay',
      'eta' => 'Tarif simulasi per paket', 'provider' => 'Kurir simulasi', 'price' => $quote['feeRupiah'], 'cod' => true
    ], $provider->quote(['originArea' => (string) $location, 'destinationArea' => $address['postcode'],
      'weightGrams' => max(1, $weight), 'handlingType' => $perishable ? 'MUDAH_LAYU' : 'TAHAN_LAMA']));
  }

  private function postalRates(array $config, array $address, int $weight, int $subtotal, ?int $destinationId,
    bool $cacheOnly): array
  {
    if ($config['checkoutCouriers'] === [] || $config['rajaOngkirKey'] === ''
      || !preg_match('/^[0-9]{5}$/D', $config['originPostalCode']))
    {
      throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Konfigurasi tarif RajaOngkir belum lengkap.');
    }
    require_once dirname(__DIR__, 3) . '/services/ShippingRateService.php';
    $service = new ShippingRateService($this->connection, $config);
    $resolution = $service->resolveRoute($address['postcode'], $destinationId, $address, $cacheOnly);
    if (!isset($resolution['route']))
    {
      return $resolution;
    }
    $options = [];
    $failure = null;
    $codAvailable = $this->environment !== 'production' && BiteshipSandboxBooking::configured();
    foreach ($config['checkoutCouriers'] as $courier)
    {
      try
      {
        $quote = $service->ratesFor($resolution['route'], $weight, $courier, $cacheOnly);
        if ($quote === null)
        {
          continue;
        }
        if ($quote['source'] === 'cache_expired')
        {
          throw new HttpException(429, 'SHIPPING_QUOTA', 'Tarif checkout menunggu kuota RajaOngkir diperbarui.');
        }
      }
      catch (HttpException $error)
      {
        $failure ??= $error;
        continue;
      }
      foreach ($quote['rates'] as $rate)
      {
        $id = $rate['code'] . '-' . substr(hash('sha256', $rate['service']), 0, 12);
        $cod = $codAvailable && BiteshipSandboxBooking::supportsCod(
          $rate['code'], $rate['service'], $subtotal + $rate['cost']
        );
        $options[$id] = ['id' => $id, 'courierCode' => $rate['code'], 'providerService' => mb_substr($rate['service'], 0, 50),
          'name' => mb_substr($rate['name'] . ' · ' . $rate['service'], 0, 100),
          'kind' => 'regular', 'eta' => $rate['eta'], 'provider' => $rate['name'], 'price' => $rate['cost'], 'cod' => $cod];
      }
    }
    if ($options === [] && $failure !== null)
    {
      throw $failure;
    }
    return [...$resolution, 'services' => array_values($options)];
  }

  private function schedule(string $date, string $slot, bool $perishable, bool $placing = false,
    ?int $leadHours = null): ?DateTimeImmutable
  {
    return (new DeliverySchedule($this->connection))->validate($date, $slot, $perishable, $placing, null, $leadHours);
  }

  private function signature(int $owner, int $expires, array $data): string
  {
    return hash_hmac('sha256', json_encode([$owner, $expires, $this->policyVersion, $data], JSON_THROW_ON_ERROR), $this->secret);
  }

  private function idempotencyPrefix(int $owner, string $key): string
  {
    if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $key))
    {
      TaxonomyInput::fail('Identitas pembuatan pesanan tidak valid.');
    }
    return 'co:' . $owner . ':' . $key;
  }

  private function order(int $owner, string $prefix): ?array
  {
    return $this->rows('SELECT o.id, o.nomor_pesanan, o.kunci_idempotensi_checkout, o.total_tagihan_rupiah, o.status_pesanan,
      o.status_adalah_cod, o.status_pembayaran, o.metode_pembayaran_utama, o.kode_kurir_pilihan,
      (SELECT p.nama_penyedia_gateway FROM percobaan_pembayaran_pesanan p WHERE p.pesanan_id = o.id
        ORDER BY p.id DESC LIMIT 1) AS provider
      FROM pesanan o WHERE o.akun_pengguna_id = ? AND o.kunci_idempotensi_checkout LIKE ?', [$owner, $prefix . ':%'])[0] ?? null;
  }

  private function result(array $row): array
  {
    return ['orderId' => (string) $row['id'], 'orderNo' => $row['nomor_pesanan'], 'isCod' => (bool) $row['status_adalah_cod'],
      'orderStatus' => ucwords(str_replace('_', ' ', strtolower($row['status_pesanan']))),
      'paymentStatus' => ucwords(str_replace('_', ' ', strtolower($row['status_pembayaran']))),
      'paymentMethod' => $row['metode_pembayaran_utama'],
      'totalAmount' => (int) $row['total_tagihan_rupiah'], 'liveRates' => $row['kode_kurir_pilihan'] !== 'SIMULASI',
      'paymentMode' => match ($row['provider'])
      {
        VendorPaymentGatewayAdapter::PRODUCTION_PROVIDER => 'production',
        VendorPaymentGatewayAdapter::SANDBOX_PROVIDER => 'sandbox',
        default => null,
      }];
  }

  private function number(): string
  {
    $day = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('ymd');
    do
    {
      $number = 'RV-' . $day . '-' . strtoupper(bin2hex(random_bytes(3)));
    }
    while ($this->rows('SELECT id FROM pesanan WHERE nomor_pesanan = ?', [$number]));
    return $number;
  }

  private function insert(string $table, array $values): int
  {
    $columns = implode(', ', array_keys($values));
    $marks = implode(', ', array_fill(0, count($values), '?'));
    $this->connection->prepare("INSERT INTO $table ($columns) VALUES ($marks)")->execute(array_values($values));
    return (int) $this->connection->lastInsertId();
  }

  private function rows(string $sql, array $values = []): array
  {
    $read = $this->connection->prepare($sql);
    $read->execute($values);
    return $read->fetchAll(PDO::FETCH_ASSOC);
  }
}
