<?php
declare(strict_types=1);

use RylvaGreen\Http\ErrorResponder;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Http\SeoUrlRouter;

ini_set('display_errors', '0');
$root = dirname(__DIR__);
$request = null;
$activeMode = null;

try
{
  $kernel = require $root . '/src/Bootstrap.php';
  require_once $root . '/deploy/php/StagingQueryRouting.php';
  $resolved = SeoUrlRouter::resolveIncoming(Request::fromGlobals());
  $activeMode = $resolved['mode'];

  if ($resolved['redirect'] !== null)
  {
    $response = new Response('', 301, [
      'Location' => $resolved['redirect'],
      'Cache-Control' => 'no-store',
    ]);
    $response->send(($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD');
    return;
  }

  $request = $resolved['request'];
  $errorPages = ['/pages/public/error-403.html', '/pages/public/error-404.html',
    '/pages/public/error-500.html', '/pages/public/maintenance.html'];
  $dynamicOnlyFiles = ['/index.php', '/api_shipping.php', '/robots.txt', '/sitemap.xml'];
  $publicRoot = realpath($root . '/public');
  $file = realpath($root . '/public' . $request->path);

  if ($file !== false && is_file($file) && $publicRoot !== false
    && str_starts_with($file, $publicRoot . DIRECTORY_SEPARATOR)
    && !in_array($request->path, $dynamicOnlyFiles, true)
    && !in_array($request->path, $errorPages, true))
  {
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mimeTypes = [
      'html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8',
      'js' => 'application/javascript; charset=utf-8', 'json' => 'application/json; charset=utf-8',
      'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
      'webp' => 'image/webp', 'avif' => 'image/avif', 'gif' => 'image/gif', 'ico' => 'image/x-icon',
      'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
      'txt' => 'text/plain; charset=utf-8', 'xml' => 'application/xml',
      'webmanifest' => 'application/manifest+json', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
    ];
    if (isset($mimeTypes[$extension]))
    {
      if (!in_array($request->method, ['GET', 'HEAD'], true))
      {
        $response = Response::json(['error' => ['code' => 'METHOD_NOT_ALLOWED', 'message' => 'Gunakan GET atau HEAD.']], 405)
          ->withHeader('Allow', 'GET, HEAD');
      }
      else
      {
        $response = new Response((string) file_get_contents($file), 200, [
          'Content-Type' => $mimeTypes[$extension],
          'Cache-Control' => $extension === 'html' ? 'no-store' : 'public, max-age=3600',
        ]);
        if ($extension === 'html')
        {
          $response = StagingQueryRouting::response($response, $request, $activeMode, $publicRoot);
        }
      }
      $response->send($request->method === 'HEAD');
      return;
    }
  }

  $response = $kernel->handle($request);
  if (str_starts_with($response->headers['Content-Type'] ?? '', 'text/html'))
  {
    $response = StagingQueryRouting::response($response, $request, $activeMode, $publicRoot ?: null);
  }
}
catch (Throwable $error)
{
  $requestId = bin2hex(random_bytes(8));
  error_log('request=' . $requestId . ' bootstrap_exception=' . get_class($error));
  $status = $error instanceof HttpException ? $error->status : 500;
  $code = $error instanceof HttpException ? $error->errorCode : 'INTERNAL_ERROR';
  $message = $error instanceof HttpException ? $error->getMessage() : 'Layanan mengalami gangguan. Silakan coba lagi.';
  if (class_exists(ErrorResponder::class))
  {
    $rawUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $acceptsJson = str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
      || str_starts_with($rawUri, '/api/')
      || str_starts_with($rawUri, '/auth/')
      || str_starts_with($rawUri, '/staff/auth/')
      || str_starts_with($rawUri, '/me/')
      || $rawUri === '/me'
      || str_starts_with($rawUri, '/webhooks/')
      || str_contains($rawUri, 'route=%2Fapi%2F')
      || str_contains($rawUri, 'route=/api/');
    $response = (new ErrorResponder($root))->respond($status, $code, $message, $requestId, $acceptsJson);
    $response = $response->withHeader('X-Request-Id', $requestId);
    if (class_exists(StagingQueryRouting::class) && str_starts_with($response->headers['Content-Type'] ?? '', 'text/html'))
    {
      $response = StagingQueryRouting::response($response, $request ?? new Request('GET', '/'), $activeMode, $root . '/public');
    }
  }
  else
  {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD')
    {
      echo '{"error":{"code":"INTERNAL_ERROR","message":"Layanan belum tersedia."}}';
    }
    return;
  }
}
$response->send(($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD');
