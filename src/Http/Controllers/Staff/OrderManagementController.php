<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Staff;

use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Orders\OrderAftercare;
use RylvaGreen\Domain\Orders\OrderComplaints;
use RylvaGreen\Domain\Orders\OrderFulfillment;
use RylvaGreen\Domain\Orders\OrderReader;
use RylvaGreen\Http\Controllers\Customer\CheckoutController;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;
use RylvaGreen\Shipping\BiteshipTrackingService;
use RylvaGreen\Shipping\ShipmentTrackingService;

final class OrderManagementController
{
  public function __construct(private readonly PDO $connection, private readonly array $settings = [])
  {
  }

  public static function create(): self
  {
    return new self(DatabaseConnection::get(), [
      ...require dirname(__DIR__, 4) . '/config/security.php', 'baseUrl' => AppConfig::get('APP_BASE_URL'),
    ]);
  }

  public function handle(Request $request, bool|string $detail): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    try
    {
      $actor = $session->account();
      if (in_array($detail, ['action', 'aftercare'], true))
      {
        CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
      }
    }
    finally
    {
      $session->close();
    }
    $available = CheckoutController::available();
    $gateway = $this->settings['paymentGateway'] ?? CheckoutController::paymentGateway();
    $orders = new OrderReader($this->connection, $available, $gateway?->mode(), $actor['peran']);
    if ($detail === 'complaint-photo')
    {
      $directory = CatalogMediaStorage::complaintEvidenceDirectory(dirname(__DIR__, 4));
      $storage = new CatalogMediaStorage($directory, $this->settings['sessionSecret']);
      $photo = (new OrderComplaints($this->connection, $storage))->photo(TaxonomyInput::id($request->query['id'] ?? null), null);
      return new Response($photo, 200, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff', 'Cross-Origin-Resource-Policy' => 'same-origin']);
    }
    if (in_array($detail, ['action', 'aftercare'], true))
    {
      if (strlen($request->body) > 7 * 1024 * 1024)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Ukuran foto bukti maksimal 5 MB.');
      }
      $input = $request->jsonObject();
      if ($detail === 'action' && ($input['action'] ?? null) === 'track')
      {
        return $this->track($actor, $input, $orders, $available);
      }
      if (!$available)
      {
        throw new HttpException(503, 'ORDER_WORKFLOW_UNAVAILABLE', 'Aksi pesanan belum tersedia di lingkungan ini.');
      }
      $directory = $this->settings['orderEvidenceDirectory']
        ?? CatalogMediaStorage::orderEvidenceDirectory(dirname(__DIR__, 4));
      $storage = new CatalogMediaStorage($directory, $this->settings['sessionSecret']);
      if ($detail === 'aftercare' && in_array($input['action'] ?? null,
        ['complaint-review', 'complaint-decision', 'complaint-replacement'], true))
      {
        $order = (new OrderComplaints($this->connection))->staff($actor, $input);
        return Response::json($orders->detail(null, $order));
      }
      $order = $detail === 'action' ? (new OrderFulfillment($this->connection, $storage))->staff($actor, $input)
        : (new OrderAftercare($this->connection, $gateway, $storage))->act($actor, $input);
      return Response::json($orders->detail(null, $order));
    }
    return Response::json($detail
      ? $orders->detail(null, $request->query['order'] ?? null)
      : $orders->staffPage($request->query));
  }

  private function track(array $actor, array $input, OrderReader $orders, bool $workflowAvailable): Response
  {
    TaxonomyInput::fields($input, ['action', 'order']);
    $reference = TaxonomyInput::text($input, 'order', 1, 20);
    $root = dirname(__DIR__, 4);
    $config = require $root . '/config/shipping_config.php';
    if (!$config['trackingEnabled'])
    {
      throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Pelacakan kurir belum diaktifkan.');
    }
    $rate = (new MySqlRateLimiter($this->connection, $config['sessionSecret']))
      ->consume('RL-15', 'staff-order-tracking:' . $actor['id'], 20, 60);
    if (!$rate['allowed'])
    {
      throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan kurir. Coba lagi dalam beberapa saat.',
        [], ['Retry-After' => (string) $rate['retryAfter']]);
    }
    $query = $this->connection->prepare('SELECT o.id, o.akun_pengguna_id, o.status_pesanan, s.id AS shipment_id,
      s.kode_kurir, s.nomor_resi_atau_referensi
      FROM pesanan o JOIN pengiriman s ON s.id = (SELECT latest.id FROM pengiriman latest
        WHERE latest.pesanan_id = o.id ORDER BY latest.nomor_urut_pengiriman DESC, latest.id DESC LIMIT 1)
      WHERE o.nomor_pesanan = ?');
    $query->execute([$reference]);
    $shipment = $query->fetch(PDO::FETCH_ASSOC);
    if (!$shipment || ($shipment['kode_kurir'] !== 'BITESHIP_TEST' && !$shipment['nomor_resi_atau_referensi']))
    {
      throw new HttpException(404, 'TRACKING_NOT_FOUND', 'Nomor resi belum tersedia untuk pesanan ini.');
    }
    $owner = (int) $shipment['akun_pengguna_id'];
    $id = (int) $shipment['id'];
    $waybill = null;
    if ($shipment['kode_kurir'] === 'BITESHIP_TEST')
    {
      require_once $root . '/services/BiteshipTrackingService.php';
      $data = (new BiteshipTrackingService($this->connection, $owner))->trackOrder($id);
    }
    else
    {
      require_once $root . '/services/ShipmentTrackingService.php';
      $waybill = $shipment['nomor_resi_atau_referensi'];
      $data = (new ShipmentTrackingService($this->connection, $config, $owner))
        ->trackWaybill($waybill, $shipment['kode_kurir'], $id);
    }
    $updated = null;
    if ($workflowAvailable && $shipment['status_pesanan'] === 'DIKIRIM'
      && strcasecmp((string) ($data['carrierStatus'] ?? ''), 'DELIVERED') === 0)
    {
      $data['deliveryState'] = (new OrderFulfillment($this->connection))
        ->syncTrackingDelivery($owner, $id, $waybill, (int) $shipment['shipment_id']);
      if ($data['deliveryState'] === 'recorded')
      {
        $updated = $orders->detail(null, $reference);
      }
    }
    return Response::json(['tracking' => $data, 'order' => $updated]);
  }
}
