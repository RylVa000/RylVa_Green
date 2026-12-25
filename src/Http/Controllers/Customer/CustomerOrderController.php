<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Customer;

use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Orders\OrderAftercare;
use RylvaGreen\Domain\Orders\OrderComplaints;
use RylvaGreen\Domain\Orders\OrderFulfillment;
use RylvaGreen\Domain\Orders\OrderReader;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class CustomerOrderController
{
  public function __construct(private readonly PDO $connection, private readonly ?string $baseUrl = null,
    private readonly ?VendorPaymentGatewayAdapter $gateway = null, private readonly ?CatalogMediaStorage $evidence = null)
  {
  }

  public static function create(): self
  {
    return new self(DatabaseConnection::get(), AppConfig::get('APP_BASE_URL'), CheckoutController::paymentGateway());
  }

  public function handle(Request $request, bool|string $detail): Response
  {
    $session = new SessionService($this->connection, 'PELANGGAN');
    try
    {
      $owner = (int) $session->account()['id'];
      if (in_array($detail, ['complete', 'aftercare', 'complaint-upload'], true))
      {
        CsrfTokenManager::validate($request, $_SESSION, $this->baseUrl);
      }
    }
    finally
    {
      $session->close();
    }
    $available = CheckoutController::available();
    $orders = new OrderReader($this->connection, $available, $this->gateway?->mode());
    $secret = AppConfig::get('SESSION_SECRET', '');
    $evidenceDirectory = CatalogMediaStorage::complaintEvidenceDirectory(dirname(__DIR__, 4));
    if ($detail === 'complaint-photo')
    {
      $storage = new CatalogMediaStorage($evidenceDirectory, $secret);
      $photo = (new OrderComplaints($this->connection, $storage))->photo(TaxonomyInput::id($request->query['id'] ?? null), $owner);
      return new Response($photo, 200, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff', 'Cross-Origin-Resource-Policy' => 'same-origin']);
    }
    if ($detail === 'complaint-upload')
    {
      if (!$available)
      {
        throw new HttpException(503, 'ORDER_WORKFLOW_UNAVAILABLE', 'Pengajuan komplain belum tersedia.');
      }
      if (strlen($request->body) > 7 * 1024 * 1024)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Ukuran foto bukti maksimal 5 MB.');
      }
      $rate = (new MySqlRateLimiter($this->connection, $secret))->consume('RL-15', 'complaint-evidence:' . $owner, 20, 600);
      if (!$rate['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak unggahan. Coba lagi dalam beberapa menit.',
          [], ['Retry-After' => (string) $rate['retryAfter']]);
      }
      $input = $request->jsonObject();
      $id = OrderReader::resolveCustomerOrderId($this->connection, $owner, $input['order'] ?? null);
      $storage = new CatalogMediaStorage($evidenceDirectory, hash_hmac('sha256', 'complaint:' . $id, $secret));
      return Response::json((new OrderComplaints($this->connection, $storage))->upload($owner, $id, $input));
    }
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
      if (strlen($request->body) > ($detail === 'aftercare' ? 16384 : 4096))
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Rincian konfirmasi terlalu panjang.');
      }
      $input = $request->jsonObject();
      if ($detail === 'aftercare' && in_array($input['action'] ?? null, ['complain', 'appeal'], true))
      {
        $id = OrderReader::resolveCustomerOrderId($this->connection, $owner, $input['order'] ?? null);
        $storage = new CatalogMediaStorage($evidenceDirectory, hash_hmac('sha256', 'complaint:' . $id, $secret));
        $complaints = new OrderComplaints($this->connection, $storage);
        if ($input['action'] === 'complain')
        {
          $complaints->submit($owner, $id, $input);
        }
        else
        {
          $complaints->appeal($owner, $id, $input);
        }
        return Response::json($orders->detail($owner, (string) $id));
      }
      $order = $detail === 'complete' ? (new OrderFulfillment($this->connection))->complete($owner, $input)
        : (new OrderAftercare($this->connection, $this->gateway))->act(['id' => $owner, 'peran' => 'CUSTOMER'], $input);
      return Response::json($orders->detail($owner, $order));
    }
    return Response::json($detail
      ? $orders->detail($owner, $request->query['orderId'] ?? null)
      : $orders->customerPage($owner, $request->query));
  }
}
