<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Staff;

use PDO;
use RylvaGreen\Domain\System\StaffSystemStatusService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\SessionService;

final class StaffSystemStatusController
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

    $role = (string) ($actor['peran'] ?? '');
    if (!in_array($role, ['ADMIN', 'SUPERADMIN'], true))
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Akses status sistem hanya tersedia untuk akun staf.');
    }

    $service = new StaffSystemStatusService($this->connection);
    return Response::json($service->snapshot($role));
  }
}
