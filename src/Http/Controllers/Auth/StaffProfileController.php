<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Auth;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Accounts\Services\StaffProfileService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Mail\SmtpConfiguration;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\PwnedPasswordChecker;
use RylvaGreen\Infrastructure\Security\SessionService;

final class StaffProfileController
{
  private readonly StaffProfileService $profiles;

  public function __construct(private readonly PDO $connection, private readonly array $settings,
    callable $breachChecker, bool $mailAvailable = true)
  {
    $this->profiles = new StaffProfileService($connection, $settings, $breachChecker, $mailAvailable);
  }

  public static function create(): self
  {
    try
    {
      $settings = require dirname(__DIR__, 4) . '/config/security.php';
      $settings['baseUrl'] = AppConfig::get('APP_BASE_URL');
      return new self(DatabaseConnection::get(), $settings, new PwnedPasswordChecker(), SmtpConfiguration::transport() !== null);
    }
    catch (\Throwable)
    {
      throw new HttpException(503, 'STAFF_PROFILE_UNAVAILABLE', 'Informasi akun staf belum tersedia. Coba lagi nanti.');
    }
  }

  public function handle(Request $request, string $action): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    $limiter = new MySqlRateLimiter($this->connection, $this->settings['sessionSecret']);
    try
    {
      if (!$limiter->consume('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan.', [], ['Retry-After' => '60']);
      }
      $actor = $session->account();
      $sessionHash = hash('sha256', session_id());
      if ($action === 'snapshot')
      {
        $session->close();
        return Response::json(['account' => $this->profiles->snapshot($actor, $sessionHash), 'isPreview' => false]);
      }
      CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
      if (strlen($request->body) > 8192)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Isian terlalu panjang. Periksa formulir Anda.');
      }
      $input = $request->jsonObject();
      // Release the PHP session lock before acquiring the audit/account transaction locks.
      $session->close();
      $subject = 'staff-self-reauth:' . $actor['id'];
      $budget = $limiter->inspect('RL-02', $subject, 900);
      if ($action !== 'profile' && $budget['hits'] >= 5)
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Konfirmasi sandi terlalu sering gagal. Tunggu sebelum mencoba lagi.',
          [], ['Retry-After' => (string) max(1, $budget['retryAfter'])]);
      }
      if (!$limiter->consume('RL-15', 'staff-self-write:' . $actor['id'], 30, 3600)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak perubahan akun. Coba lagi nanti.', [], ['Retry-After' => '3600']);
      }
      try
      {
        return Response::json($this->profiles->mutate($actor, $sessionHash, $action, $input));
      }
      catch (HttpException $error)
      {
        if ($error->errorCode === 'WRONG_PASSWORD')
        {
          $limiter->consume('RL-02', $subject, 5, 900);
        }
        throw $error;
      }
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'STAFF_PROFILE_UNAVAILABLE', 'Perubahan belum dapat dikonfirmasi. Periksa data terbaru sebelum mencoba lagi.');
    }
    finally
    {
      $session->close();
    }
  }
}
