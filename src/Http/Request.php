<?php
declare(strict_types=1);

namespace RylvaGreen\Http;

use JsonException;

final class Request
{
  public function __construct(
    public readonly string $method,
    public readonly string $path,
    public readonly array $query = [],
    public readonly array $headers = [],
    public readonly string $body = ''
  )
  {
  }

  public static function fromGlobals(): self
  {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $target = $_SERVER['REQUEST_URI'] ?? '/';
    if (!preg_match('/^[A-Z]+$/', $method) || !str_starts_with($target, '/')
      || preg_match('/%(?![0-9A-Fa-f]{2})/', $target))
    {
      throw new HttpException(400, 'INVALID_REQUEST', 'Permintaan tidak valid. Periksa alamat dan coba lagi.');
    }
    $path = explode('?', $target, 2)[0];
    $path = rawurldecode($path);
    if (preg_match('//u', $path) !== 1 || preg_match('/[\x00-\x1F\x7F\\\\]/', $path)
      || preg_match('~(?:^|/)\.\.?(?:/|$)~', $path))
    {
      throw new HttpException(400, 'INVALID_PATH', 'Alamat permintaan tidak valid.');
    }
    $headers = [];
    foreach ($_SERVER as $key => $value)
    {
      if (str_starts_with($key, 'HTTP_') && is_string($value))
      {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
      }
    }
    if (isset($_SERVER['CONTENT_TYPE']))
    {
      $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
    }
    $body = file_get_contents('php://input', false, null, 0, 8 * 1024 * 1024 + 1) ?: '';
    if (strlen($body) > 8 * 1024 * 1024)
    {
      throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Isi permintaan terlalu besar.');
    }
    self::assertSafeQuery($_GET, 0);
    return new self($method, $path, $_GET, $headers, $body);
  }

  public function prefersJson(): bool
  {
    return str_starts_with($this->path, '/api/')
      || $this->path === '/me' || str_starts_with($this->path, '/me/')
      || str_starts_with($this->path, '/auth/') || str_starts_with($this->path, '/staff/auth/')
      || str_contains(strtolower($this->headers['accept'] ?? ''), 'application/json')
      || $this->path === '/health';
  }

  public function jsonObject(): array
  {
    $contentType = strtolower(trim(explode(';', $this->headers['content-type'] ?? '')[0]));
    if ($contentType !== 'application/json')
    {
      throw new HttpException(415, 'UNSUPPORTED_MEDIA_TYPE', 'Gunakan Content-Type application/json.');
    }
    try
    {
      $value = json_decode($this->body, false, 512, JSON_THROW_ON_ERROR);
    }
    catch (JsonException)
    {
      throw new HttpException(400, 'INVALID_JSON', 'Isi JSON tidak valid. Periksa format dan coba lagi.');
    }
    if (!$value instanceof \stdClass)
    {
      throw new HttpException(422, 'INVALID_PAYLOAD', 'Isi permintaan harus berupa objek JSON.');
    }
    $decoded = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
    self::assertSafeJsonValue($decoded, 0);
    return $decoded;
  }

  private static function assertSafeQuery(mixed $value, int $depth): void
  {
    if ($depth > 8)
    {
      throw new HttpException(400, 'INVALID_REQUEST', 'Parameter permintaan tidak valid.');
    }
    if (is_array($value))
    {
      foreach ($value as $key => $item)
      {
        if (is_string($key) && (preg_match('//u', $key) !== 1 || str_contains($key, "\0")))
        {
          throw new HttpException(400, 'INVALID_REQUEST', 'Parameter permintaan tidak valid.');
        }
        self::assertSafeQuery($item, $depth + 1);
      }
      return;
    }
    if (is_string($value) && (preg_match('//u', $value) !== 1 || str_contains($value, "\0")))
    {
      throw new HttpException(400, 'INVALID_REQUEST', 'Parameter permintaan tidak valid.');
    }
  }

  private static function assertSafeJsonValue(mixed $value, int $depth): void
  {
    if ($depth > 32)
    {
      throw new HttpException(422, 'INVALID_PAYLOAD', 'Struktur data JSON terlalu dalam.');
    }
    if (is_array($value))
    {
      foreach ($value as $key => $item)
      {
        if (is_string($key) && (preg_match('//u', $key) !== 1 || str_contains($key, "\0")))
        {
          throw new HttpException(422, 'VALIDATION_FAILED', 'Periksa format isian Anda.');
        }
        self::assertSafeJsonValue($item, $depth + 1);
      }
      return;
    }
    if (is_string($value) && (preg_match('//u', $value) !== 1 || str_contains($value, "\0")))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Periksa format isian Anda.');
    }
  }
}
