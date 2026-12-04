<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Database;

use RuntimeException;

/** Splits reviewed migration files, including compound statements with DELIMITER. */
final class SqlScript
{
  public static function statements(string $script): array
  {
    $delimiter = ';';
    $buffer = '';
    $statements = [];
    foreach (explode("\n", str_replace("\r\n", "\n", $script)) as $line)
    {
      $trimmed = trim($line);
      if ($trimmed === '' || str_starts_with($trimmed, '--'))
      {
        continue;
      }
      if (preg_match('/^DELIMITER\s+(\S+)$/i', $trimmed, $match))
      {
        if (trim($buffer) !== '')
        {
          throw new RuntimeException('A SQL delimiter changed inside a statement.');
        }
        $delimiter = $match[1];
        continue;
      }
      $buffer .= $line . "\n";
      if (str_ends_with($trimmed, $delimiter))
      {
        $statements[] = substr(rtrim($buffer), 0, -strlen($delimiter));
        $buffer = '';
      }
    }
    if (trim($buffer) !== '')
    {
      throw new RuntimeException('An incomplete SQL statement remains.');
    }
    return $statements;
  }
}
