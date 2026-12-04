<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\SuperAdmin;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Settings\SystemParameterService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class SystemParameterController
{
  public function __construct(private readonly PDO $connection, private readonly array $settings)
  {
  }

  public static function create(): self
  {
    try
    {
      $settings = require dirname(__DIR__, 4) . '/config/security.php';
      $settings['baseUrl'] = AppConfig::get('APP_BASE_URL');
      $settings['previousAppKey'] = AppConfig::get('APP_KEY_PREVIOUS');
      return new self(DatabaseConnection::get(), $settings);
    }
    catch (\Throwable)
    {
      throw new HttpException(503, 'PARAMETERS_UNAVAILABLE', 'Pengaturan sistem belum dapat dimuat. Coba lagi nanti.');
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
      $session->start();
      $actor = $session->account();
      if ($actor['peran'] !== 'SUPERADMIN')
      {
        $session->close();
        (new AuditLogService($this->connection))->recordBestEffort(['actorId' => (int) $actor['id'], 'role' => $actor['peran'],
          'action' => 'SYSTEM_PARAMETERS_ACCESS_DENIED', 'objectType' => 'pengaturan_sistem', 'objectId' => 'registry', 'result' => 'DITOLAK']);
        throw new HttpException(403, 'ACCESS_DENIED', 'Pengaturan sistem hanya tersedia untuk SuperAdmin.');
      }
      if ($action !== 'save')
      {
        $session->close();
        $service = new SystemParameterService($this->connection, $this->settings);
        return Response::json($action === 'history' ? $service->history() : $service->list());
      }
      CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
      if (strlen($request->body) > 32768)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Draf terlalu besar. Simpan dalam kelompok yang lebih kecil.');
      }
      $input = $request->jsonObject();
      $session->close();
      $subject = 'parameter-reauth:' . $actor['id'];
      $budget = $limiter->inspect('RL-03', $subject, 900);
      if ($budget['hits'] >= 5)
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Konfirmasi keamanan terlalu sering gagal. Tunggu sebelum mencoba lagi.',
          [], ['Retry-After' => (string) max(1, $budget['retryAfter'])]);
      }
      if (!$limiter->consume('RL-15', 'parameter-write:' . $actor['id'], 30, 3600)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak perubahan pengaturan. Coba lagi nanti.', [], ['Retry-After' => '3600']);
      }
      try
      {
        return Response::json((new SystemParameterService($this->connection, $this->settings))->save($actor, $input));
      }
      catch (HttpException $error)
      {
        if (in_array($error->errorCode, ['REAUTHENTICATION_REQUIRED', 'PARAMETER_MFA_REQUIRED'], true))
        {
          $limiter->consume('RL-03', $subject, 5, 900);
        }
        throw $error;
      }
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'PARAMETERS_UNAVAILABLE', 'Pengaturan belum dapat diproses. Periksa nilai terbaru sebelum mencoba lagi.');
    }
    finally
    {
      $session->close();
    }
  }
}
