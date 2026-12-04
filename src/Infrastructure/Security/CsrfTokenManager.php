<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Security;

use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;

final class CsrfTokenManager
{
  public static function issue(array &$session): string
  {
    if (!isset($session['csrfToken']) || !is_string($session['csrfToken'])
      || !preg_match('/^[a-f0-9]{64}$/D', $session['csrfToken']))
    {
      $session['csrfToken'] = bin2hex(random_bytes(32));
    }
    return $session['csrfToken'];
  }

  public static function validate(Request $request, array $session, string $baseUrl): void
  {
    $token = $request->headers['x-csrf-token'] ?? '';
    $origin = $request->headers['origin'] ?? ($request->headers['referer'] ?? '');
    $expected = parse_url($baseUrl);
    $actual = parse_url($origin);
    $sameOrigin = is_array($actual) && is_array($expected)
      && ($actual['scheme'] ?? '') === ($expected['scheme'] ?? '')
      && strtolower($actual['host'] ?? '') === strtolower($expected['host'] ?? '')
      && ($actual['port'] ?? (($actual['scheme'] ?? '') === 'https' ? 443 : 80))
        === ($expected['port'] ?? (($expected['scheme'] ?? '') === 'https' ? 443 : 80));
    if (!$sameOrigin || !is_string($session['csrfToken'] ?? null) || !is_string($token)
      || !preg_match('/^[a-f0-9]{64}$/D', $token) || !hash_equals($session['csrfToken'], $token))
    {
      throw new HttpException(403, 'CSRF_EXPIRED', 'Sesi formulir tidak valid. Muat ulang formulir dan coba lagi.');
    }
  }
}
