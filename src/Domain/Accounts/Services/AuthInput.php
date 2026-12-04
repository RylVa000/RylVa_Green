<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use RylvaGreen\Http\HttpException;

final class AuthInput
{
  public static function text(array $input, string $field, int $maximum, bool $trim = true): string
  {
    $value = $input[$field] ?? '';
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $maximum
      || preg_match('/[\x00-\x1f\x7f]/', $value))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Periksa format isian Anda.', ['field' => $field]);
    }
    return $trim ? trim($value) : $value;
  }

  public static function email(array $input): string
  {
    $email = strtolower(self::text($input, 'email', 254));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Masukkan alamat email yang valid.', ['field' => 'email']);
    }
    return $email;
  }

  public static function name(array $input): string
  {
    $name = self::text($input, 'name', 100);
    if (mb_strlen($name) < 2)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Nama harus berisi 2–100 karakter.', ['field' => 'name']);
    }
    return $name;
  }

  public static function phone(array $input): string
  {
    $phone = preg_replace('/[\s().-]/', '', self::text($input, 'phone', 24));
    if (str_starts_with($phone, '0'))
    {
      $phone = '+62' . substr($phone, 1);
    }
    if (!preg_match('/^\+62[1-9][0-9]{6,12}$/D', $phone))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Gunakan nomor HP Indonesia yang valid, misalnya +62812….', ['field' => 'phone']);
    }
    return $phone;
  }

  public static function password(array $input): string
  {
    $password = self::text($input, 'password', 128, false);
    $confirmation = self::text($input, 'confirmPassword', 128, false);
    if ($password !== $confirmation)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Konfirmasi harus sama dengan kata sandi Anda.', ['field' => 'confirmPassword']);
    }
    return $password;
  }
}
