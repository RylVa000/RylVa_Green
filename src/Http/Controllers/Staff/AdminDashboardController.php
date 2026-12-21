<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Staff;

use PDO;
use RylvaGreen\Domain\Orders\OperationalDashboard;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\SessionService;

final class AdminDashboardController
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
    $dashboard = new OperationalDashboard($this->connection, $actor['peran'], (int) $actor['id']);
    return Response::json($dashboard->read($request->query, ($request->query['summary'] ?? '') === '1'));
  }
}
