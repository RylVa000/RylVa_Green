<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Captcha;

use RylvaGreen\Http\HttpException;

final class TurnstileVerifier
{
  public function __construct(private readonly string $secret, private readonly string $hostname)
  {
  }

  public function __invoke(string $token, string $action): void
  {
    if ($this->secret === '')
    {
      throw new HttpException(503, 'CAPTCHA_UNAVAILABLE', 'Pemeriksaan keamanan belum tersedia. Silakan coba lagi nanti.');
    }
    if ($token === '' || strlen($token) > 2048)
    {
      throw new HttpException(422, 'CAPTCHA_REQUIRED', 'Selesaikan pemeriksaan keamanan lalu coba lagi.');
    }
    $handle = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
      CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10,
      CURLOPT_POSTFIELDS => http_build_query(['secret' => $this->secret, 'response' => $token])]);
    $body = curl_exec($handle);
    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $result = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || !is_array($result))
    {
      throw new HttpException(503, 'CAPTCHA_UNAVAILABLE', 'Pemeriksaan keamanan belum dapat dihubungi. Coba lagi.');
    }
    if (($result['success'] ?? false) !== true || ($result['hostname'] ?? '') !== $this->hostname
      || ($result['action'] ?? '') !== $action)
    {
      throw new HttpException(422, 'CAPTCHA_REQUIRED', 'Pemeriksaan keamanan kedaluwarsa atau tidak cocok. Ulangi pemeriksaan.');
    }
  }
}
