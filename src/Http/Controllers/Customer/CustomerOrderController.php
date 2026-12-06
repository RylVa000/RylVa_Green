<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Customer;

use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Orders\OrderAftercare;
use RylvaGreen\Domain\Orders\OrderFulfillment;
use RylvaGreen\Domain\Orders\OrderReader;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\SessionService;

final class CustomerOrderController
{
  public function __construct(private readonly PDO $connection, private readonly ?string $baseUrl = null,
    private readonly ?VendorPaymentGatewayAdapter $gateway = null, private readonly ?CatalogMediaStorage $evidence = null)
  {
  }

  public static function create(): self
  {
    return new self(DatabaseConnection::get(), AppConfig::get('APP_BASE_URL'), CheckoutController::sandboxGateway());
  }

  public function handle(Request $request, bool|string $detail): Response
  {
    $session = new SessionService($this->connection, 'PELANGGAN');
    try
    {
      $owner = (int) $session->account()['id'];
      if (in_array($detail, ['complete', 'aftercare'], true))
      {
        CsrfTokenManager::validate($request, $_SESSION, $this->baseUrl);
      }
    }
    finally
    {
      $session->close();
    }
    $available = CheckoutController::available();
    $orders = new OrderReader($this->connection, $available, $available && $this->gateway !== null);
    if ($detail === 'handoff-photo')
    {
      $key = $orders->handoffPhotoKey($owner, $request->query['orderId'] ?? null);
      $storage = $this->evidence ?? new CatalogMediaStorage(CatalogMediaStorage::orderEvidenceDirectory(dirname(__DIR__, 4)),
        AppConfig::get('SESSION_SECRET', ''));
      return new Response($storage->bytes($key), 200, ['Content-Type' => 'image/webp',
        'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        'Cross-Origin-Resource-Policy' => 'same-origin']);
    }
    if (in_array($detail, ['complete', 'aftercare'], true))
    {
      if (!$available)
      {
        throw new HttpException(503, 'ORDER_WORKFLOW_UNAVAILABLE', 'Konfirmasi pesanan belum tersedia.');
      }
      if (strlen($request->body) > 4096)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Rincian konfirmasi terlalu panjang.');
      }
      $order = $detail === 'complete' ? (new OrderFulfillment($this->connection))->complete($owner, $request->jsonObject())
        : (new OrderAftercare($this->connection, $this->gateway))->act(['id' => $owner, 'peran' => 'CUSTOMER'], $request->jsonObject());
      return Response::json($orders->detail($owner, $order));
    }
    return Response::json($detail
      ? $orders->detail($owner, $request->query['orderId'] ?? null)
      : $orders->customerPage($owner, $request->query));
  }
}
