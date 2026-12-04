<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Security;

use InvalidArgumentException;

final class PasswordHasher
{
  private const BCRYPT_PREFIX = 'rg-bcrypt-sha384:';
  // Non-account timing hashes; neither value identifies an application account.
  private const ARGON_DUMMY = '$argon2id$v=19$m=65536,t=3,p=1$WkVxTjNnRmNnVmxsU25kcQ$adzjzGPFS3CD1bZf9Dg5vzq7h/gAcNIL1k0AhMRwrm4';
  private const BCRYPT_DUMMY = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';

  public function __construct(private readonly bool $preferArgon2 = true)
  {
  }

  public function hash(string $password): string
  {
    if (!mb_check_encoding($password, 'UTF-8') || $password === '' || mb_strlen($password) > 128
      || str_contains($password, "\0"))
    {
      throw new InvalidArgumentException('Password format is invalid.');
    }
    if ($this->preferArgon2 && defined('PASSWORD_ARGON2ID'))
    {
      return password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 3, 'threads' => 1]);
    }
    return self::BCRYPT_PREFIX . password_hash($this->prehash($password), PASSWORD_BCRYPT, ['cost' => 12]);
  }

  public function verify(string $password, string $hash): bool
  {
    if (!mb_check_encoding($password, 'UTF-8') || mb_strlen($password) > 128 || str_contains($password, "\0"))
    {
      return false;
    }
    if (str_starts_with($hash, self::BCRYPT_PREFIX))
    {
      return password_verify($this->prehash($password), substr($hash, strlen(self::BCRYPT_PREFIX)));
    }
    if (str_starts_with($hash, '$2') && strlen($password) > 72)
    {
      return false;
    }
    return password_verify($password, $hash);
  }

  public function verifyDummyPassword(string $password): void
  {
    $hash = $this->preferArgon2 && defined('PASSWORD_ARGON2ID')
      ? self::ARGON_DUMMY : self::BCRYPT_PREFIX . self::BCRYPT_DUMMY;
    $this->verify($password, $hash);
  }

  private function prehash(string $password): string
  {
    return base64_encode(hash('sha384', $password, true));
  }
}
