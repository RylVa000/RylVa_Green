<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Staff;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Accounts\Services\CustomerManagementService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class CustomerAdminController
{
  private const WRITE_ACTIONS = ['note', 'note-resolve', 'deactivate', 'reactivate', 'anonymize', 'export'];

  public function __construct(private readonly PDO $connection, private readonly array $settings)
  {
  }

  public static function create(): self
  {
    try
    {
      $settings = require dirname(__DIR__, 4) . '/config/security.php';
      $settings['baseUrl'] = AppConfig::get('APP_BASE_URL');
      return new self(DatabaseConnection::get(), $settings);
    }
    catch (\Throwable)
    {
      throw new HttpException(503, 'CUSTOMER_SERVICE_UNAVAILABLE', 'Layanan manajemen pelanggan belum tersedia.');
    }
  }

  public function handle(Request $request, string $action): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    $limiter = new MySqlRateLimiter($this->connection, $this->settings['sessionSecret']);
    try
    {
      $global = $limiter->consume('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60);
      if (!$global['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan. Coba lagi sebentar.',
          [], ['Retry-After' => (string) $global['retryAfter']]);
      }
      $session->start();
      $actor = $session->account();
      if (!in_array($actor['peran'] ?? '', ['ADMIN', 'SUPERADMIN'], true))
      {
        throw new HttpException(403, 'ACCESS_DENIED', 'Akses manajemen pelanggan hanya tersedia untuk staf.');
      }

      $service = new CustomerManagementService($this->connection);
      if ($action === 'list')
      {
        $session->close();
        $readBudget = $limiter->consume('RL-15', 'customers-read:' . $actor['id'], 120, 60);
        if (!$readBudget['allowed'])
        {
          throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan daftar pelanggan. Tunggu sebentar.',
            [], ['Retry-After' => (string) $readBudget['retryAfter']]);
        }
        return Response::json($service->list($actor, $request->query));
      }

      if ($action === 'detail')
      {
        $session->close();
        $readBudget = $limiter->consume('RL-15', 'customers-read:' . $actor['id'], 120, 60);
        if (!$readBudget['allowed'])
        {
          throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan detail pelanggan. Tunggu sebentar.',
            [], ['Retry-After' => (string) $readBudget['retryAfter']]);
        }
        $rawId = $request->query['id'] ?? '';
        $id = $this->parseDetailId($rawId);
        return Response::json($service->detail($actor, $id, true));
      }

      if (!in_array($action, self::WRITE_ACTIONS, true))
      {
        throw new HttpException(404, 'NOT_FOUND', 'Tindakan manajemen pelanggan tidak tersedia.');
      }

      CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
      if (strlen($request->body) > 16384)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Isian terlalu panjang. Periksa kembali formulir Anda.');
      }
      $input = $request->jsonObject();
      $session->close();

      $limitKey = $action === 'export' ? 'customers-export:' . $actor['id'] : 'customers-write:' . $actor['id'];
      $limitMax = $action === 'export' ? 10 : 30;
      $limitWindow = $action === 'export' ? 3600 : 600;
      $budget = $limiter->consume('RL-03', $limitKey, $limitMax, $limitWindow);
      if (!$budget['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak perubahan pada data pelanggan. Tunggu sebentar.',
          [], ['Retry-After' => (string) $budget['retryAfter']]);
      }

      return Response::json(match ($action)
      {
        'note' => $service->addNote($actor, $input),
        'note-resolve' => $service->resolveNote($actor, $input),
        'deactivate' => $service->deactivate($actor, $input),
        'reactivate' => $service->reactivate($actor, $input),
        'anonymize' => $service->anonymize($actor, $input),
        'export' => $service->exportCsv($actor, $input),
      });
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'CUSTOMER_SERVICE_UNAVAILABLE',
        'Konfirmasi data pelanggan belum dapat diterima. Muat ulang untuk memeriksa status terbaru.');
    }
    finally
    {
      $session->close();
    }
  }

  private function parseDetailId(mixed $value): int
  {
    if (is_string($value) && preg_match('/^PLG-0*([1-9][0-9]{0,17})$/iD', trim($value), $match) === 1)
    {
      return (int) $match[1];
    }
    $text = is_scalar($value) ? trim((string) $value) : '';
    if (preg_match('/^[1-9][0-9]{0,17}$/D', $text) !== 1)
    {
      throw new HttpException(404, 'CUSTOMER_NOT_FOUND', 'Akun pelanggan tidak ditemukan.');
    }
    return (int) $text;
  }
}
