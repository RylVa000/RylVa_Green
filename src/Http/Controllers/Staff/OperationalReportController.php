<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Staff;

use PDO;
use PDOException;
use RylvaGreen\Domain\Orders\OperationalReport;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\SessionService;

final class OperationalReportController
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
      $actor = $session->account();
    }
    finally
    {
      $session->close();
    }
    try
    {
      return Response::json((new OperationalReport($this->connection))->read($request->query, $actor['peran']));
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'REPORT_UNAVAILABLE', 'Laporan operasional belum dapat dimuat. Coba lagi.');
    }
  }
}
