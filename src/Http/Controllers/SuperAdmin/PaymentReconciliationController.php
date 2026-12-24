<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\SuperAdmin;

use PDO;
use PDOException;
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
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class PaymentReconciliationController
{
  public function __construct(
    private readonly PDO $connection,
    private readonly string $baseUrl,
    private readonly string $sessionSecret,
    private readonly ?VendorPaymentGatewayAdapter $gateway,
    private readonly ?string $evidenceDirectory = null
  )
  {
  }

  public static function create(): self
  {
    try
    {
      $settings = require dirname(__DIR__, 4) . '/config/security.php';
      $gateway = method_exists(CheckoutController::class, 'paymentGateway')
        ? CheckoutController::paymentGateway()
        : CheckoutController::sandboxGateway();
      return new self(
        DatabaseConnection::get(),
        AppConfig::get('APP_BASE_URL'),
        $settings['sessionSecret'],
        $gateway
      );
    }
    catch (\Throwable)
    {
      throw new HttpException(503, 'PAYMENT_RECONCILIATION_UNAVAILABLE', 'Layanan rekonsiliasi pembayaran belum tersedia.');
    }
  }

  public function handle(Request $request, string $action): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    $limiter = new MySqlRateLimiter($this->connection, $this->sessionSecret);
    try
    {
      $global = $limiter->consume('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60);
      if (!$global['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan. Coba lagi sebentar.',
          [], ['Retry-After' => (string) $global['retryAfter']]);
      }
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

    try
    {
      $queue = new PaymentReviewQueue($this->connection);
      $directory = $this->evidenceDirectory
        ?? (dirname(CatalogMediaStorage::directory(dirname(__DIR__, 4))) . '/payment-review-evidence');
      $evidence = new ManualPaymentEvidence($this->connection, new CatalogMediaStorage($directory, $this->sessionSecret));
      $actorView = [
        'id' => (int) $actor['id'],
        'name' => $actor['nama_lengkap'] ?? 'SuperAdmin',
        'role' => $actor['peran'],
      ];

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
          $gatewayAvailable = $this->gatewayProvider() === $item['provider'];
          $manualProposal = $evidence->pending((int) $item['id'], (int) $actor['id']);
          $manualProposals = $evidence->historyForAttempt((int) $item['id'], (int) $actor['id']);
          $canProposeManual = $item['caseStatus'] === 'review'
            && $evidence->canProposeWithoutApi((int) $item['id'], $item['provider'], $item['status'], $gatewayAvailable, (int) $actor['id']);
          return Response::json([
            'actor' => $actorView,
            'item' => $item,
            'gatewayAvailable' => $gatewayAvailable,
            'canProposeManual' => $canProposeManual,
            'manualProposal' => $manualProposal,
            'manualProposals' => $manualProposals,
            'serverNow' => gmdate(DATE_ATOM),
          ]);
        }

        $search = TaxonomyInput::text($request->query, 'q', 0, 128);
        $page = TaxonomyInput::id($request->query['page'] ?? 1);
        $filter = is_string($request->query['filter'] ?? null) ? $request->query['filter'] : 'all';
        $sort = is_string($request->query['sort'] ?? null) ? $request->query['sort'] : 'newest';
        $pageSize = isset($request->query['pageSize']) ? TaxonomyInput::id($request->query['pageSize']) : 20;
        $includeResolved = ($request->query['includeResolved'] ?? '') === '1' || isset($request->query['filter']);

        $result = $queue->page($search, $page, $filter, $sort, $pageSize, $includeResolved);
        return Response::json([
          ...$result,
          'actor' => $actorView,
          'gatewayAvailable' => $this->gateway !== null,
          'serverNow' => gmdate(DATE_ATOM),
        ]);
      }

      $rate = $limiter->consume('RL-15', 'payment-reconciliation:' . $actor['id'], 12, 60);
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
        $gatewayAvailable = $this->gatewayProvider() === $item['provider'];
        return Response::json($evidence->propose((int) $actor['id'], $item, $input, $gatewayAvailable));
      }

      TaxonomyInput::fields($input, ['id', 'reference', 'reason']);
      if ($this->gateway === null || $item['provider'] !== $this->gatewayProvider())
      {
        throw new HttpException(503, 'PAYMENT_GATEWAY_UNAVAILABLE', 'Gateway untuk transaksi ini belum terhubung.');
      }
      $reference = TaxonomyInput::text($input, 'reference', 1, 128);
      $reason = TaxonomyInput::text($input, 'reason', 5, 500);
      return Response::json((new PaymentConfirmationAlgorithm($this->connection, $this->gateway))
        ->review($id, $reference, (int) $actor['id'], $reason));
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'PAYMENT_RECONCILIATION_UNAVAILABLE', 'Layanan rekonsiliasi sedang tidak tersedia. Coba lagi.');
    }
  }

  private function gatewayProvider(): ?string
  {
    if ($this->gateway === null)
    {
      return null;
    }
    return method_exists($this->gateway, 'providerName')
      ? $this->gateway->providerName()
      : 'MIDTRANS_SANDBOX';
  }
}
