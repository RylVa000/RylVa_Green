<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Security;

use RylvaGreen\Http\HttpException;

final class PwnedPasswordChecker
{
  public function __invoke(string $password): bool
  {
    $digest = strtoupper(sha1($password));
    $handle = curl_init('https://api.pwnedpasswords.com/range/' . substr($digest, 0, 5));
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8,
      CURLOPT_HTTPHEADER => ['Add-Padding: true'], CURLOPT_USERAGENT => 'RylVa-password-policy']);
    $body = curl_exec($handle);
    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    if (!is_string($body) || $status !== 200)
    {
      throw new HttpException(503, 'PASSWORD_CHECK_UNAVAILABLE', 'Pemeriksaan kata sandi belum tersedia. Coba lagi tanpa mengganti isian.');
    }
    $validLines = 0;
    foreach (explode("\n", $body) as $line)
    {
      if (!preg_match('/^[A-F0-9]{35}:[0-9]+$/D', trim($line)))
      {
        continue;
      }
      $validLines++;
      $parts = explode(':', trim($line), 2);
      if (count($parts) === 2 && hash_equals(substr($digest, 5), $parts[0]) && (int) $parts[1] > 0)
      {
        return true;
      }
    }
    if ($validLines === 0)
    {
      throw new HttpException(503, 'PASSWORD_CHECK_UNAVAILABLE', 'Pemeriksaan kata sandi belum dapat dikonfirmasi. Coba lagi.');
    }
    return false;
  }
}
