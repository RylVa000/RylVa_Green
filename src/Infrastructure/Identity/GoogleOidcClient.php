<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Identity;

use Closure;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use RylvaGreen\Infrastructure\Integration\IntegrationFailure;
use Throwable;

final class GoogleOidcClient
{
  private const AUTHORIZATION_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
  private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
  private const KEYS_URL = 'https://www.googleapis.com/oauth2/v3/certs';
  private readonly ?Closure $transport;

  public function __construct(private readonly array $settings, private readonly string $cachePath,
    ?callable $transport = null)
  {
    if (($settings['enabled'] ?? false) !== true)
    {
      throw new IntegrationFailure('UNAVAILABLE', 'Google sign-in is disabled.');
    }
    foreach (['clientId', 'clientSecret', 'redirectUri'] as $field)
    {
      $value = $settings[$field] ?? '';
      if (!is_string($value) || $value === '' || strlen($value) > 4096 || strpbrk($value, "\0\r\n") !== false)
      {
        throw new IntegrationFailure('UNAVAILABLE', 'Google sign-in configuration is incomplete.');
      }
    }
    $callback = parse_url($settings['redirectUri']);
    if (!is_array($callback) || ($callback['scheme'] ?? '') !== 'https' || empty($callback['host'])
      || isset($callback['user']) || isset($callback['pass']) || isset($callback['fragment']))
    {
      throw new IntegrationFailure('UNAVAILABLE', 'Google sign-in requires an HTTPS callback.');
    }
    $this->transport = $transport === null ? null : Closure::fromCallable($transport);
  }

  public function begin(array &$session, string $returnTo): string
  {
    $state = bin2hex(random_bytes(32));
    $nonce = bin2hex(random_bytes(32));
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    $session['googleAuthorization'] = ['state' => $state, 'nonce' => $nonce,
      'verifier' => $verifier, 'expiresAt' => time() + 600, 'returnTo' => self::destination($returnTo)];
    unset($session['googleIdentity']);
    return self::AUTHORIZATION_URL . '?' . http_build_query([
      'client_id' => $this->settings['clientId'], 'response_type' => 'code', 'scope' => 'openid email profile',
      'redirect_uri' => $this->settings['redirectUri'], 'state' => $state, 'nonce' => $nonce,
      'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
      'code_challenge_method' => 'S256', 'access_type' => 'online', 'prompt' => 'select_account',
    ], '', '&', PHP_QUERY_RFC3986);
  }

  public function finish(array &$session, array $query): array
  {
    $authorization = $session['googleAuthorization'] ?? null;
    $state = $query['state'] ?? null;
    if (!is_array($authorization) || !is_string($state) || !preg_match('/^[a-f0-9]{64}$/D', $state)
      || !is_string($authorization['state'] ?? null) || !hash_equals($authorization['state'], $state)
      || (int) ($authorization['expiresAt'] ?? 0) <= time())
    {
      throw new IntegrationFailure('INVALID_STATE', 'Start Google sign-in again.');
    }
    // Consume before exchanging the code, including cancellation and provider failure.
    unset($session['googleAuthorization'], $session['googleIdentity']);
    if (isset($query['iss']) && $query['iss'] !== 'https://accounts.google.com')
    {
      throw new IntegrationFailure('INVALID_TOKEN', 'The identity provider does not match.');
    }
    if (isset($query['error']))
    {
      throw new IntegrationFailure($query['error'] === 'access_denied' ? 'CANCELLED' : 'PROVIDER_FAILURE',
        'Google sign-in was not completed.');
    }
    $code = $query['code'] ?? '';
    if (!is_string($code) || $code === '' || strlen($code) > 2048 || preg_match('/[\x00-\x20\x7f]/', $code))
    {
      throw new IntegrationFailure('INVALID_TOKEN', 'The authorization response is invalid.');
    }
    $response = $this->request('POST', self::TOKEN_URL, [
      'code' => $code, 'client_id' => $this->settings['clientId'], 'client_secret' => $this->settings['clientSecret'],
      'redirect_uri' => $this->settings['redirectUri'], 'grant_type' => 'authorization_code',
      'code_verifier' => $authorization['verifier'],
    ]);
    $token = $response['body']['id_token'] ?? '';
    if (!is_string($token) || strlen($token) > 16384 || substr_count($token, '.') !== 2)
    {
      throw new IntegrationFailure('INVALID_TOKEN', 'Google returned an invalid identity token.');
    }
    $identity = $this->verifyToken($token, $authorization['nonce']);
    return ['identity' => $identity, 'returnTo' => $authorization['returnTo']];
  }

  public static function destination(string $candidate): string
  {
    $parts = parse_url($candidate);
    $path = is_array($parts) ? ($parts['path'] ?? '') : '';
    if (is_array($parts) && $path !== '' && !isset($parts['scheme']) && !isset($parts['host'])
      && !str_starts_with($path, '/pages/'))
    {
      $query = [];
      parse_str($parts['query'] ?? '', $query);
      $mapped = \RylvaGreen\Http\SeoUrlRouter::toLogical($path, $query);
      if ($mapped['path'] !== $path)
      {
        $path = $mapped['path'];
        $candidate = $path . ($mapped['query'] !== []
          ? '?' . http_build_query($mapped['query'], '', '&', PHP_QUERY_RFC3986)
          : '');
      }
    }
    if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || isset($parts['fragment'])
      || preg_match('/[\x00-\x20\x7f\\\\]/', $candidate)
      || !preg_match('~^/pages/customer/(?:cart|checkout|account|my-orders|order-detail|payment|bouquet-customizer|wishlist)\.html$~D', $path)
      || strlen($candidate) > 2048)
    {
      return '/pages/customer/account.html';
    }
    return $candidate;
  }

  private function verifyToken(string $token, string $nonce): array
  {
    try
    {
      $header = json_decode(JWT::urlsafeB64Decode(explode('.', $token, 2)[0]), true, 8, JSON_THROW_ON_ERROR);
      $kid = $header['kid'] ?? '';
      if (($header['alg'] ?? '') !== 'RS256' || !is_string($kid) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $kid))
      {
        throw new IntegrationFailure('INVALID_TOKEN', 'Unsupported identity token.');
      }
      // Unverified kid selects only a key from Google's fixed endpoint; it never selects a URL or algorithm.
      $keys = $this->keys($kid);
      $claims = (array) JWT::decode($token, $keys);
      $audience = $claims['aud'] ?? null;
      $validAudience = $audience === $this->settings['clientId']
        || (is_array($audience) && in_array($this->settings['clientId'], $audience, true)
          && ($claims['azp'] ?? null) === $this->settings['clientId']);
      if (!$validAudience || (isset($claims['azp']) && $claims['azp'] !== $this->settings['clientId'])
        || !in_array($claims['iss'] ?? null, ['https://accounts.google.com', 'accounts.google.com'], true)
        || !is_int($claims['exp'] ?? null) || $claims['exp'] <= time()
        || !is_int($claims['iat'] ?? null) || $claims['iat'] > time() + 60 || $claims['iat'] > $claims['exp']
        || !is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])
        || !is_string($claims['sub'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $claims['sub']))
      {
        throw new IntegrationFailure('INVALID_TOKEN', 'The identity token does not match this sign-in request.');
      }
      if (($claims['email_verified'] ?? null) !== true)
      {
        throw new IntegrationFailure('EMAIL_UNVERIFIED', 'A verified Google email is required.');
      }
      $email = $claims['email'] ?? '';
      if (!is_string($email) || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL))
      {
        throw new IntegrationFailure('INVALID_TOKEN', 'The identity email is invalid.');
      }
      $name = is_string($claims['name'] ?? null) && mb_check_encoding($claims['name'], 'UTF-8')
        ? mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/u', '', $claims['name'])), 0, 100) : '';
      return ['subject' => $claims['sub'], 'email' => strtolower($email), 'name' => $name, 'emailVerified' => true];
    }
    catch (IntegrationFailure $error)
    {
      throw $error;
    }
    catch (Throwable)
    {
      throw new IntegrationFailure('INVALID_TOKEN', 'Google identity could not be verified.');
    }
  }

  private function keys(string $kid): array
  {
    $cache = null;
    if (is_file($this->cachePath) && !is_link($this->cachePath) && filesize($this->cachePath) <= 65536)
    {
      try
      {
        $cache = json_decode(file_get_contents($this->cachePath), true, 16, JSON_THROW_ON_ERROR);
      }
      catch (Throwable)
      {
      }
    }
    if (is_array($cache) && (int) ($cache['expiresAt'] ?? 0) > time())
    {
      try
      {
        $keys = $this->parseKeys($cache['jwks'] ?? []);
        if (isset($keys[$kid]))
        {
          return $keys;
        }
      }
      catch (Throwable)
      {
      }
    }
    $response = $this->request('GET', self::KEYS_URL);
    $jwks = $response['body'];
    $keys = $this->parseKeys($jwks);
    if (!isset($keys[$kid]))
    {
      throw new IntegrationFailure('INVALID_TOKEN', 'The identity signing key is unknown.');
    }
    $ttl = 300;
    if (preg_match('/(?:^|,)\s*max-age=([0-9]+)/i', $response['cacheControl'] ?? '', $match))
    {
      $ttl = min(86400, (int) $match[1]);
    }
    $directory = dirname($this->cachePath);
    if (!is_dir($directory))
    {
      mkdir($directory, 0700, true);
    }
    if (!is_link($this->cachePath))
    {
      $temporary = $this->cachePath . '.' . bin2hex(random_bytes(8)) . '.tmp';
      file_put_contents($temporary, json_encode(['expiresAt' => time() + $ttl, 'jwks' => $jwks], JSON_THROW_ON_ERROR), LOCK_EX);
      chmod($temporary, 0600);
      rename($temporary, $this->cachePath);
    }
    return $keys;
  }

  private function parseKeys(array $jwks): array
  {
    $keys = $jwks['keys'] ?? [];
    if (!is_array($keys) || count($keys) < 1 || count($keys) > 10)
    {
      throw new IntegrationFailure('PROVIDER_FAILURE', 'Google signing keys are unavailable.', true);
    }
    foreach ($keys as $key)
    {
      if (($key['kty'] ?? '') !== 'RSA' || ($key['alg'] ?? '') !== 'RS256' || ($key['use'] ?? '') !== 'sig'
        || !is_string($key['kid'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $key['kid']))
      {
        throw new IntegrationFailure('PROVIDER_FAILURE', 'Google signing keys are invalid.', true);
      }
    }
    return JWK::parseKeySet($jwks, 'RS256');
  }

  private function request(string $method, string $url, ?array $fields = null): array
  {
    try
    {
      $response = $this->transport === null ? $this->nativeRequest($method, $url, $fields)
        : ($this->transport)($method, $url, $fields);
      if (($response['status'] ?? 0) !== 200 || !is_array($response['body'] ?? null))
      {
        throw new IntegrationFailure('PROVIDER_FAILURE', 'Google sign-in is temporarily unavailable.', true);
      }
      return $response;
    }
    catch (IntegrationFailure $error)
    {
      throw $error;
    }
    catch (Throwable)
    {
      throw new IntegrationFailure('PROVIDER_FAILURE', 'Google sign-in is temporarily unavailable.', true);
    }
  }

  private function nativeRequest(string $method, string $url, ?array $fields): array
  {
    if (!(($method === 'GET' && $url === self::KEYS_URL) || ($method === 'POST' && $url === self::TOKEN_URL)))
    {
      throw new IntegrationFailure('PROVIDER_FAILURE', 'Unsupported Google endpoint.');
    }
    $headers = "Accept: application/json\r\n";
    if ($fields !== null)
    {
      $headers .= "Content-Type: application/x-www-form-urlencoded\r\n";
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => $headers,
      'content' => $fields === null ? '' : http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
      'timeout' => 8, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0],
      'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]]);
    $stream = @fopen($url, 'rb', false, $context);
    if ($stream === false)
    {
      throw new IntegrationFailure('PROVIDER_FAILURE', 'Google could not be reached.', true);
    }
    try
    {
      $body = stream_get_contents($stream, 65537);
      $metadata = stream_get_meta_data($stream);
    }
    finally
    {
      fclose($stream);
    }
    if (!is_string($body) || strlen($body) > 65536 || !empty($metadata['timed_out']))
    {
      throw new IntegrationFailure('PROVIDER_FAILURE', 'Google returned an incomplete response.', true);
    }
    $status = 0;
    $cacheControl = '';
    foreach ($metadata['wrapper_data'] ?? [] as $header)
    {
      if (preg_match('~^HTTP/\S+ ([0-9]{3})~', $header, $match))
      {
        $status = (int) $match[1];
      }
      if (stripos($header, 'Cache-Control:') === 0)
      {
        $cacheControl = trim(substr($header, 14));
      }
    }
    return ['status' => $status, 'body' => json_decode($body, true, 32, JSON_THROW_ON_ERROR), 'cacheControl' => $cacheControl];
  }
}
