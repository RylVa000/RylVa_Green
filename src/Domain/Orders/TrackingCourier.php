<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

final class TrackingCourier
{
  public static function code(string $label): ?string
  {
    $name = preg_split('/\s*[·|:]\s*/u', trim($label), 2)[0] ?? '';
    $key = preg_replace('/[^a-z0-9]/', '', strtolower($name));

    return match ($key)
    {
      'jt', 'jnt', 'jtexpress', 'jntexpress' => 'jnt',
      'jtcargo', 'jntcargo' => 'jnt_cargo',
      'jne', 'jneexpress', 'jalurnugrahaekakurirjne' => 'jne',
      'sicepat', 'sicepatekspres', 'sicepatexpress' => 'sicepat',
      'pos', 'posindonesia', 'posindonesiapersero' => 'pos',
      'tiki', 'anteraja', 'wahana', 'ninja', 'lion', 'ide', 'sap' => $key,
      'ninjaxpress' => 'ninja',
      'lionparcel' => 'lion',
      'idexpress' => 'ide',
      'sapexpress' => 'sap',
      default => null,
    };
  }
}
