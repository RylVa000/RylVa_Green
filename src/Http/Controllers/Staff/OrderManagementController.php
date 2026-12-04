<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Staff;

use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Orders\OrderAftercare;
use RylvaGreen\Domain\Orders\OrderFulfillment;
use RylvaGreen\Domain\Orders\OrderReader;
use RylvaGreen\Http\Controllers\Customer\CheckoutController;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\SessionService;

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
    $gateway = $this->settings['paymentGateway'] ?? CheckoutController::sandboxGateway();
    $orders = new OrderReader($this->connection, $available, $available && $gateway !== null);
    if (in_array($detail, ['action', 'aftercare'], true))
    {
      if (!$available)
      {
        throw new HttpException(503, 'ORDER_WORKFLOW_UNAVAILABLE', 'Aksi pesanan belum tersedia di lingkungan ini.');
      }
      if (strlen($request->body) > 7 * 1024 * 1024)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Ukuran foto bukti maksimal 5 MB.');
      }
      $directory = $this->settings['orderEvidenceDirectory']
        ?? dirname(CatalogMediaStorage::directory(dirname(__DIR__, 4))) . '/order-evidence';
      $storage = new CatalogMediaStorage($directory, $this->settings['sessionSecret']);
      $order = $detail === 'action' ? (new OrderFulfillment($this->connection, $storage))->staff($actor, $request->jsonObject())
        : (new OrderAftercare($this->connection, $gateway, $storage))->act($actor, $request->jsonObject());
      return Response::json($orders->detail(null, $order));
    }
    return Response::json($detail
      ? $orders->detail(null, $request->query['order'] ?? null)
      : $orders->staffPage($request->query));
  }
}
