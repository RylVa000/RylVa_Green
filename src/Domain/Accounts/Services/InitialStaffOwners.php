<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use InvalidArgumentException;

final class InitialStaffOwners
{
  public static function validate(array $owners): array
  {
    if (!array_is_list($owners) || count($owners) !== 2)
    {
      throw new InvalidArgumentException('Exactly two named SuperAdmin owners are required.');
    }
    $result = [];
    foreach ($owners as $owner)
    {
      if (!is_array($owner) || array_diff(array_keys($owner), ['name', 'email']) !== [])
      {
        throw new InvalidArgumentException('Owner entries must contain only a name and email.');
      }
      $result[] = ['name' => AuthInput::name($owner), 'email' => AuthInput::email($owner)];
    }
    if ($result[0]['email'] === $result[1]['email'])
    {
      throw new InvalidArgumentException('The two SuperAdmin owners must have distinct email addresses.');
    }
    return $result;
  }
}
