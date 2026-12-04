<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\SuperAdmin;

use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Payments\Services\ManualPaymentEvidence;
use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
use RylvaGreen\Domain\Payments\Services\PaymentReviewQueue;
use RylvaGreen\Http\Controllers\Customer\CheckoutController;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class PaymentReconciliationController
{
  public function __construct(private readonly PDO $connection, private readonly string $baseUrl,
    private readonly string $sessionSecret, private readonly ?VendorPaymentGatewayAdapter $gateway)
  {
  }

  public static function create(): self
  {
    $settings = require dirname(__DIR__, 4) . '/config/security.php';
    return new self(DatabaseConnection::get(), AppConfig::get('APP_BASE_URL'), $settings['sessionSecret'], CheckoutController::sandboxGateway());
  }

  public function handle(Request $request, string $action): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    try
    {
      $actor = $session->account();
      if ($actor['peran'] !== 'SUPERADMIN')
      {
        throw new HttpException(403, 'ACCESS_DENIED', 'Rekonsiliasi hanya tersedia untuk SuperAdmin.');
      }
      if (in_array($action, ['verify', 'propose', 'decide'], true))
      {
        CsrfTokenManager::validate($request, $_SESSION, $this->baseUrl);
      }
    }
    finally
    {
      $session->close();
    }
    $queue = new PaymentReviewQueue($this->connection);
    $directory = dirname(CatalogMediaStorage::directory(dirname(__DIR__, 4))) . '/payment-review-evidence';
    $evidence = new ManualPaymentEvidence($this->connection, new CatalogMediaStorage($directory, $this->sessionSecret));
    if ($action === 'evidence')
    {
      return new Response($evidence->image(TaxonomyInput::id($request->query['id'] ?? null)), 200,
        ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
    if ($action === 'read')
    {
      if (isset($request->query['id']))
      {
        $item = $queue->detail(TaxonomyInput::id($request->query['id']));
        return Response::json(['item' => $item, 'gatewayAvailable' => $this->gateway !== null && $item['provider'] === 'MIDTRANS_SANDBOX',
          'manualProposal' => $evidence->pending((int) $item['id'], (int) $actor['id'])]);
      }
      $search = TaxonomyInput::text($request->query, 'q', 0, 128);
      $page = TaxonomyInput::id($request->query['page'] ?? 1);
      return Response::json($queue->page($search, $page));
    }
    $rate = (new MySqlRateLimiter($this->connection, $this->sessionSecret))
      ->consume('RL-15', 'payment-reconciliation:' . $actor['id'], 12, 60);
    if (!$rate['allowed'])
    {
      throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak pemeriksaan gateway. Coba lagi sebentar.',
        [], ['Retry-After' => (string) $rate['retryAfter']]);
    }
    if (strlen($request->body) > ($action === 'propose' ? 7 * 1024 * 1024 : 4096))
    {
      throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Rincian pemeriksaan terlalu panjang.');
    }
    $input = $request->jsonObject();
    if ($action === 'decide')
    {
      return Response::json($evidence->decide((int) $actor['id'], $input));
    }
    $id = TaxonomyInput::id($input['id'] ?? null);
    $item = $queue->detail($id);
    if ($action === 'propose')
    {
      return Response::json($evidence->propose((int) $actor['id'], $item, $input, $this->gateway !== null));
    }
    TaxonomyInput::fields($input, ['id', 'reference', 'reason']);
    if ($this->gateway === null || $item['provider'] !== 'MIDTRANS_SANDBOX')
    {
      throw new HttpException(503, 'PAYMENT_GATEWAY_UNAVAILABLE', 'Gateway untuk transaksi ini belum terhubung.');
    }
    $reference = TaxonomyInput::text($input, 'reference', 1, 128);
    $reason = TaxonomyInput::text($input, 'reason', 5, 500);
    return Response::json((new PaymentConfirmationAlgorithm($this->connection, $this->gateway))
      ->review($id, $reference, (int) $actor['id'], $reason));
  }
}
