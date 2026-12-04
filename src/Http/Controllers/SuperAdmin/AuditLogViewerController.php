<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\SuperAdmin;

use PDO;
use PDOException;
use RylvaGreen\Domain\Audit\Services\AuditLogReader;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class AuditLogViewerController
{
  public function __construct(private readonly PDO $connection, private readonly array $settings)
  {
  }

  public static function create(): self
  {
    try
    {
      $settings = require dirname(__DIR__, 4) . '/config/security.php';
      return new self(DatabaseConnection::get(), $settings);
    }
    catch (\Throwable)
    {
      throw new HttpException(503, 'AUDIT_UNAVAILABLE', 'Layanan audit belum tersedia. Coba lagi nanti.');
    }
  }

  public function handle(Request $request, bool $detail = false): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    try
    {
      $limiter = new MySqlRateLimiter($this->connection, $this->settings['sessionSecret']);
      if (!$limiter->consume('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan. Coba lagi sebentar.');
      }
      $session->start();
      $actor = $session->account();
      if (!$limiter->consume('RL-15', 'audit-read-staff:' . $actor['id'], 60, 60)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak pembacaan audit. Tunggu sebentar.', [], ['Retry-After' => '60']);
      }
      $session->close();
      $reader = new AuditLogReader($this->connection);
      return Response::json($detail
        ? ['entry' => $reader->detail($actor, $request->query), 'isPreview' => false]
        : [...$reader->list($actor, $request->query), 'isPreview' => false]);
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'AUDIT_UNAVAILABLE', 'Audit belum dapat dibaca atau akses belum dapat dicatat. Coba lagi nanti.');
    }
    finally
    {
      $session->close();
    }
  }
}
