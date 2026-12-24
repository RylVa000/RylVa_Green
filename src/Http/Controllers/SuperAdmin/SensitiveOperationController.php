<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\SuperAdmin;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Accounts\Services\StaffEnrollmentService;
use RylvaGreen\Domain\Accounts\Services\SuperAdminRecoveryService;
use RylvaGreen\Domain\Audit\Services\SensitiveApprovalService;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Payments\Services\ManualPaymentEvidence;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Mail\AuthMailDispatcher;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Mail\MailTransportInterface;
use RylvaGreen\Infrastructure\Mail\SmtpConfiguration;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\SessionService;

/**
 * Antarmuka HTTP Pusat Persetujuan Sensitif SuperAdmin (kanal sesi STAF + MFA).
 * Seluruh agregasi antrean, validasi maker-checker, dan delegasi domain berada di SensitiveApprovalService.
 */
final class SensitiveOperationController
{
  private readonly MySqlRateLimiter $limiter;
  private readonly SensitiveApprovalService $service;
  private readonly CatalogMediaStorage $paymentEvidenceStorage;
  private readonly ?AuthMailOutbox $outbox;
  private readonly ?SuperAdminRecoveryService $recovery;

  public function __construct(
    private readonly PDO $connection,
    private readonly array $settings,
    private readonly ?MailTransportInterface $mailTransport = null
  )
  {
    $root = dirname(__DIR__, 4);
    $this->limiter = new MySqlRateLimiter($connection, $settings['sessionSecret']);
    $this->service = new SensitiveApprovalService($connection);
    $evidenceDir = $settings['paymentEvidenceDirectory']
      ?? (dirname(CatalogMediaStorage::directory($root)) . '/payment-review-evidence');
    $this->paymentEvidenceStorage = new CatalogMediaStorage($evidenceDir, $settings['sessionSecret']);

    $appKey = (string) ($settings['appKey'] ?? '');
    if ($appKey !== '')
    {
      $crypto = new SecretBoxCrypto($appKey, $settings['previousAppKey'] ?? null);
      $this->outbox = new AuthMailOutbox($connection, $crypto);
      $enrollment = new StaffEnrollmentService(
        $connection,
        $crypto,
        new PasswordPolicy(static fn (string $password): bool => false),
        $this->outbox,
        $settings['sessionSecret'],
        $settings['baseUrl']
      );
      $this->recovery = new SuperAdminRecoveryService(
        $connection,
        $enrollment,
        $this->outbox,
        $settings['sessionSecret'],
        $settings['baseUrl']
      );
    }
    else
    {
      $this->outbox = null;
      $this->recovery = null;
    }
  }

  public static function create(): self
  {
    $settings = require dirname(__DIR__, 4) . '/config/security.php';
    $settings['baseUrl'] = AppConfig::get('APP_BASE_URL');
    $settings['previousAppKey'] = AppConfig::get('APP_KEY_PREVIOUS');
    return new self(DatabaseConnection::get(), $settings, SmtpConfiguration::transport());
  }

  public function handle(Request $request, string $action): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    try
    {
      $global = $this->limiter->consume('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60);
      if (!$global['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan. Coba lagi sebentar.',
          [], ['Retry-After' => (string) $global['retryAfter']]);
      }

      $actor = $session->account();
      if ($actor['peran'] !== 'SUPERADMIN')
      {
        throw new HttpException(403, 'ACCESS_DENIED', 'Pusat Persetujuan Sensitif hanya tersedia untuk SuperAdmin.');
      }
      $sessionHash = hash('sha256', session_id());

      if (in_array($action, ['decide', 'propose-correction'], true))
      {
        CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
      }
      $session->close();

      if ($action === 'list')
      {
        return Response::json($this->service->list($actor, $request->query));
      }
      if ($action === 'detail')
      {
        $id = TaxonomyInput::text($request->query, 'id', 4, 32);
        return Response::json($this->service->detail($actor, $id));
      }
      if ($action === 'terminal-orders')
      {
        return Response::json($this->service->terminalOrders($actor, $request->query));
      }
      if ($action === 'evidence')
      {
        $evidence = new ManualPaymentEvidence($this->connection, $this->paymentEvidenceStorage);
        return new Response($evidence->image(TaxonomyInput::id($request->query['id'] ?? null)), 200, [
          'Content-Type' => 'image/webp',
          'Cache-Control' => 'private, no-store',
          'X-Content-Type-Options' => 'nosniff',
        ]);
      }

      if (!in_array($action, ['decide', 'propose-correction'], true))
      {
        throw new HttpException(404, 'NOT_FOUND', 'Tindakan persetujuan tidak tersedia.');
      }

      $writeBudget = $this->limiter->consume('RL-15', 'sensitive-approval:' . $actor['id'], 30, 60);
      if (!$writeBudget['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak tindakan persetujuan. Tunggu sebentar.',
          [], ['Retry-After' => (string) $writeBudget['retryAfter']]);
      }
      if (strlen($request->body) > 16384)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Muatan permintaan terlalu panjang.');
      }
      $input = $request->jsonObject();

      if ($action === 'propose-correction')
      {
        return Response::json($this->service->proposeCorrection($actor, $input));
      }

      $result = $this->service->decide(
        $actor,
        $sessionHash,
        $input,
        $this->paymentEvidenceStorage,
        $this->recovery,
        $this->mailTransport !== null
      );
      $messageId = $result['messageId'] ?? null;
      unset($result['messageId']);
      if ($messageId !== null && $this->outbox !== null && $this->mailTransport !== null)
      {
        (new AuthMailDispatcher($this->outbox, $this->mailTransport, parse_url($this->settings['baseUrl'], PHP_URL_HOST)))
          ->dispatch($messageId);
      }
      return Response::json($result);
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'SENSITIVE_APPROVALS_UNAVAILABLE',
        'Pusat Persetujuan Sensitif belum dapat diproses. Muat ulang daftar sebelum mencoba kembali.');
    }
    finally
    {
      $session->close();
    }
  }
}
