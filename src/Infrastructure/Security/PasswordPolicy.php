<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Security;

use Closure;
use RylvaGreen\Http\HttpException;

final class PasswordPolicy
{
  private readonly Closure $breachChecker;

  public function __construct(callable $breachChecker)
  {
    $this->breachChecker = Closure::fromCallable($breachChecker);
  }

  public function validate(string $password, string $role = 'CUSTOMER'): void
  {
    $minimum = $role === 'CUSTOMER' ? 8 : 12;
    if (!mb_check_encoding($password, 'UTF-8') || mb_strlen($password) < $minimum
      || mb_strlen($password) > 128 || str_contains($password, "\0"))
    {
      throw new HttpException(422, 'PASSWORD_INVALID', 'Kata sandi harus berisi ' . $minimum . '–128 karakter.');
    }
    if (in_array(mb_strtolower($password), ['password', 'password123', '12345678', '123456789', 'qwerty123', 'admin123'], true)
      || ($this->breachChecker)($password))
    {
      throw new HttpException(422, 'PASSWORD_COMMON', 'Gunakan kata sandi lain yang tidak umum atau pernah bocor.');
    }
  }
}
