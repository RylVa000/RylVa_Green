<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Security;

use InvalidArgumentException;

final class TotpMfaService
{
  private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

  public function generateSecret(): string
  {
    $bits = '';
    foreach (unpack('C*', random_bytes(20)) as $byte)
    {
      $bits .= str_pad(decbin($byte), 8, '0', STR_PAD_LEFT);
    }
    $secret = '';
    foreach (str_split($bits, 5) as $chunk)
    {
      $secret .= self::ALPHABET[bindec($chunk)];
    }
    return $secret;
  }

  public function code(string $secret, int $timestamp, int $digits = 6): string
  {
    if ($timestamp < 0 || !in_array($digits, [6, 8], true))
    {
      throw new InvalidArgumentException('TOTP parameters are invalid.');
    }
    $counter = intdiv($timestamp, 30);
    $message = pack('N2', intdiv($counter, 4294967296), $counter % 4294967296);
    $digest = hash_hmac('sha1', $message, $this->decode($secret), true);
    $offset = ord($digest[19]) & 15;
    $binary = unpack('N', substr($digest, $offset, 4))[1] & 0x7fffffff;
    return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
  }

  public function matchCounter(string $secret, string $code, int $timestamp, ?int $lastCounter = null): ?int
  {
    if (!preg_match('/^[0-9]{6}$/D', $code))
    {
      return null;
    }
    $counter = intdiv($timestamp, 30);
    foreach ([-1, 0, 1] as $skew)
    {
      $candidate = $counter + $skew;
      if ($candidate >= 0 && ($lastCounter === null || $candidate > $lastCounter)
        && hash_equals($this->code($secret, $candidate * 30), $code))
      {
        return $candidate;
      }
    }
    return null;
  }

  private function decode(string $secret): string
  {
    if (!preg_match('/^[A-Z2-7]{32,64}$/D', $secret))
    {
      throw new InvalidArgumentException('A valid Base32 MFA secret is required.');
    }
    $bits = '';
    foreach (str_split($secret) as $character)
    {
      $bits .= str_pad(decbin(strpos(self::ALPHABET, $character)), 5, '0', STR_PAD_LEFT);
    }
    $bytes = '';
    foreach (str_split($bits, 8) as $chunk)
    {
      if (strlen($chunk) === 8)
      {
        $bytes .= chr(bindec($chunk));
      }
    }
    return $bytes;
  }
}
