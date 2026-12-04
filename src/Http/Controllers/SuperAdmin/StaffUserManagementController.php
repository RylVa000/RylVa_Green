<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\SuperAdmin;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Accounts\Services\StaffEnrollmentService;
use RylvaGreen\Domain\Accounts\Services\StaffManagementService;
use RylvaGreen\Domain\Accounts\Services\SuperAdminRecoveryService;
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
 * Antarmuka HTTP pengelolaan akun Admin untuk SuperAdmin (kanal sesi STAF, MFA wajib terverifikasi).
 * Aturan bisnis, konfirmasi kata sandi, dan audit ada di StaffManagementService.
 */
final class StaffUserManagementController
{
  private const COMMANDS = [
    'resend-invitation' => ['method' => 'resendInvitation', 'outcome' => 'invitationQueued', 'mail' => true],
    'revoke-invitation' => ['method' => 'revokeInvitation', 'outcome' => 'invitationRevoked', 'mail' => false],
    'deactivate' => ['method' => 'deactivate', 'outcome' => 'staffDeactivated', 'mail' => false],
    'reactivate' => ['method' => 'reactivate', 'outcome' => 'staffReactivated', 'mail' => false],
    'reset-mfa' => ['method' => 'resetAdminMfa', 'outcome' => 'mfaReset', 'mail' => true],
    'approve-recovery' => ['method' => 'approveRecovery', 'outcome' => 'recoveryApproved', 'mail' => true],
    'reject-recovery' => ['method' => 'rejectRecovery', 'outcome' => 'recoveryRejected', 'mail' => false],
  ];

  private readonly MySqlRateLimiter $limiter;
  private readonly AuthMailOutbox $outbox;
  private readonly StaffManagementService $service;
  private readonly SuperAdminRecoveryService $recovery;

  public function __construct(private readonly PDO $connection, private readonly array $settings,
    private readonly ?MailTransportInterface $mailTransport)
  {
    $crypto = new SecretBoxCrypto($settings['appKey'], $settings['previousAppKey'] ?? null);
    $this->limiter = new MySqlRateLimiter($connection, $settings['sessionSecret']);
    $this->outbox = new AuthMailOutbox($connection, $crypto);
    // Perintah ini tidak menetapkan kata sandi, jadi pemeriksaan kebocoran kata sandi tidak dipakai.
    $enrollment = new StaffEnrollmentService($connection, $crypto, new PasswordPolicy(static fn (string $password): bool => false),
      $this->outbox, $settings['sessionSecret'], $settings['baseUrl']);
    $this->service = new StaffManagementService($connection, $enrollment);
    $this->recovery = new SuperAdminRecoveryService($connection, $enrollment, $this->outbox,
      $settings['sessionSecret'], $settings['baseUrl']);
  }

  public static function create(): self
  {
    try
    {
      $settings = require dirname(__DIR__, 4) . '/config/security.php';
      $settings['baseUrl'] = AppConfig::get('APP_BASE_URL');
      $settings['previousAppKey'] = AppConfig::get('APP_KEY_PREVIOUS');
      if ($settings['appKey'] === '' || strlen($settings['sessionSecret']) < 32)
      {
        throw new HttpException(503, 'STAFF_MANAGEMENT_UNAVAILABLE', 'Pengelolaan staf belum dikonfigurasi. Coba lagi nanti.');
      }
      return new self(DatabaseConnection::get(), $settings, SmtpConfiguration::transport());
    }
    catch (HttpException $error)
    {
      throw $error;
    }
    catch (\Throwable)
    {
      throw new HttpException(503, 'STAFF_MANAGEMENT_UNAVAILABLE', 'Pengelolaan staf belum tersedia. Coba lagi nanti.');
    }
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
      $session->start();
      $account = $session->account();
      if ($account['peran'] !== 'SUPERADMIN')
      {
        throw new HttpException(403, 'ACCESS_DENIED', 'Hanya SuperAdmin yang dapat mengelola akun staf.');
      }
      if ($action === 'list')
      {
        return Response::json(['staff' => $this->service->list($account),
          'recoveries' => $this->recovery->pending(), 'isPreview' => false]);
      }
      $command = self::COMMANDS[$action] ?? null;
      if ($command === null)
      {
        throw new HttpException(404, 'NOT_FOUND', 'Tindakan tidak tersedia.');
      }
      CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
      if (strlen($request->body) > 8192)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Isian terlalu panjang. Periksa kembali formulir Anda.');
      }
      $input = $request->jsonObject();
      if ($command['mail'] && $this->mailTransport === null)
      {
        throw new HttpException(503, 'EMAIL_UNAVAILABLE', 'Layanan email akun belum tersedia. Silakan coba lagi nanti.');
      }
      $budget = $this->limiter->consume('RL-03', 'staff-manage:' . $account['id'], 30, 3600);
      if (!$budget['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak perubahan akun staf. Tunggu sebelum mencoba kembali.',
          [], ['Retry-After' => (string) $budget['retryAfter']]);
      }
      $result = in_array($action, ['approve-recovery', 'reject-recovery'], true)
        ? $this->recovery->decide($account, $input, $action === 'approve-recovery')
        : $this->service->{$command['method']}($account, $input);
      $messageId = $result['messageId'] ?? null;
      unset($result['messageId']);
      $session->close();
      (new AuthMailDispatcher($this->outbox, $this->mailTransport, parse_url($this->settings['baseUrl'], PHP_URL_HOST)))
        ->dispatch($messageId);
      return Response::json(['outcome' => $command['outcome'], ...$result, 'isPreview' => false]);
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'STAFF_MANAGEMENT_UNAVAILABLE', 'Perubahan akun staf belum dapat diproses. Periksa daftar staf sebelum mencoba kembali.');
    }
    finally
    {
      $session->close();
    }
  }
}
