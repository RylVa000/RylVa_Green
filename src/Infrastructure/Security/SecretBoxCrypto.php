<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Security;

use InvalidArgumentException;
use RuntimeException;

final class SecretBoxCrypto
{
  private array $keys;

  public function __construct(string $key, ?string $previousKey = null)
  {
    $this->keys = [$this->decodeKey($key)];
    if ($previousKey !== null && $previousKey !== '')
    {
      $this->keys[] = $this->decodeKey($previousKey);
    }
  }

  public function encrypt(string $plaintext): string
  {
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plaintext, $nonce, $this->keys[0]));
  }

  public function decrypt(string $ciphertext): string
  {
    $payload = str_starts_with($ciphertext, 'v1:') ? base64_decode(substr($ciphertext, 3), true) : false;
    if (!is_string($payload) || strlen($payload) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES)
    {
      throw new RuntimeException('Encrypted value is invalid.');
    }
    $nonce = substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $encrypted = substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    foreach ($this->keys as $key)
    {
      $plaintext = sodium_crypto_secretbox_open($encrypted, $nonce, $key);
      if ($plaintext !== false)
      {
        return $plaintext;
      }
    }
    throw new RuntimeException('Encrypted value could not be authenticated.');
  }

  private function decodeKey(string $key): string
  {
    $decoded = preg_match('/^[a-f0-9]{64}$/iD', $key) ? hex2bin($key) : base64_decode($key, true);
    if (!is_string($decoded) || strlen($decoded) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES)
    {
      throw new InvalidArgumentException('An explicit 32-byte encryption key is required.');
    }
    return $decoded;
  }
}
