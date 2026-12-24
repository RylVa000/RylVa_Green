<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\SuperAdmin;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Payments\Services\FinancialReport;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class FinancialReportController
{
  public function __construct(
    private readonly PDO $connection,
    private readonly ?string $baseUrl = null,
    private readonly ?string $sessionSecret = null
  )
  {
  }

  public static function create(): self
  {
    try
    {
      $settings = require dirname(__DIR__, 4) . '/config/security.php';
      return new self(
        DatabaseConnection::get(),
        AppConfig::get('APP_BASE_URL'),
        $settings['sessionSecret']
      );
    }
    catch (\Throwable)
    {
      throw new HttpException(503, 'FINANCIAL_REPORT_UNAVAILABLE', 'Laporan keuangan belum tersedia. Coba lagi.');
    }
  }

  public function handle(Request $request, string $action = 'read'): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    $limiter = $this->sessionSecret !== null
      ? new MySqlRateLimiter($this->connection, $this->sessionSecret) : null;
    try
    {
      if ($limiter !== null)
      {
        $global = $limiter->consume('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60);
        if (!$global['allowed'])
        {
          throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan. Coba lagi sebentar.',
            [], ['Retry-After' => (string) $global['retryAfter']]);
        }
      }
      $actor = $session->account();
      if ($actor['peran'] !== 'SUPERADMIN')
      {
        throw new HttpException(403, 'ACCESS_DENIED', 'Laporan keuangan hanya tersedia untuk SuperAdmin.');
      }
      if (in_array($action, ['export', 'export-pdf'], true))
      {
        $baseUrl = $this->baseUrl ?? AppConfig::get('APP_BASE_URL');
        CsrfTokenManager::validate($request, $_SESSION, $baseUrl);
      }
    }
    finally
    {
      $session->close();
    }

    try
    {
      $service = new FinancialReport($this->connection);
      if (in_array($action, ['export', 'export-pdf'], true))
      {
        if (strlen($request->body) > 16384)
        {
          throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Isian ekspor laporan terlalu panjang.');
        }
        if ($limiter !== null)
        {
          $budget = $limiter->consume('RL-03', 'financial-report-export:' . $actor['id'], 10, 3600);
          if (!$budget['allowed'])
          {
            throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak ekspor laporan keuangan. Tunggu sebentar.',
              [], ['Retry-After' => (string) $budget['retryAfter']]);
          }
        }
        $input = $request->jsonObject();
        return Response::json($action === 'export-pdf'
          ? $service->exportPdf($actor, $input)
          : $service->exportCsv($actor, $input));
      }

      $data = $service->report($request->query);
      return Response::json([
        ...$data,
        'actor' => [
          'id' => (int) $actor['id'],
          'name' => $actor['nama_lengkap'] ?? 'SuperAdmin',
          'role' => $actor['peran'],
        ],
      ]);
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'FINANCIAL_REPORT_UNAVAILABLE', 'Laporan keuangan belum dapat dimuat. Coba lagi.');
    }
  }
}
