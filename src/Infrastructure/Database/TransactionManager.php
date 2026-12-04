<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Database;

use PDO;
use Throwable;

final class TransactionManager
{
  public function __construct(private readonly PDO $connection)
  {
  }

  public function run(callable $operation): mixed
  {
    $this->connection->beginTransaction();
    try
    {
      $result = $operation($this->connection);
      $this->connection->commit();
      return $result;
    }
    catch (Throwable $error)
    {
      if ($this->connection->inTransaction())
      {
        $this->connection->rollBack();
      }
      throw $error;
    }
  }
}
