<?php
declare(strict_types=1);

namespace RylvaGreen\Config;

use InvalidArgumentException;

final class EnvironmentFile
{
  public static function encode(array $values): string
  {
    $lines = [];
    foreach ($values as $key => $value)
    {
      if (!is_string($key) || !preg_match('/^[A-Z][A-Z0-9_]*$/D', $key)
        || !is_string($value) || strpbrk($value, "\0\r\n") !== false)
      {
        throw new InvalidArgumentException('Invalid deployment environment assignment.');
      }
      // AppConfig removes the outer quotes without interpolation or escape decoding.
      $lines[] = $key . '="' . $value . '"';
    }
    return implode("\n", $lines) . "\n";
  }
}
