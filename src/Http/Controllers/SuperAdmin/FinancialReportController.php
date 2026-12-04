<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\SuperAdmin;

use PDO;
use RylvaGreen\Domain\Payments\Services\FinancialReport;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\SessionService;

final class FinancialReportController
{
  public function __construct(private readonly PDO $connection)
  {
  }

  public static function create(): self
  {
    return new self(DatabaseConnection::get());
  }

  public function handle(Request $request): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    try
    {
      if ($session->account()['peran'] !== 'SUPERADMIN')
      {
        throw new HttpException(403, 'ACCESS_DENIED', 'Laporan keuangan hanya tersedia untuk SuperAdmin.');
      }
    }
    finally
    {
      $session->close();
    }
    $period = $request->query['period'] ?? 'current';
    if (!in_array($period, ['current', 'previous'], true))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Periode laporan tidak valid.');
    }
    return Response::json((new FinancialReport($this->connection))->read($period === 'previous'));
  }
}
