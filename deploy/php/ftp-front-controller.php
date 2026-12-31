<?php
declare(strict_types=1);

// Serve private release pages through the SEO/query router and the normal application kernel.
use RylvaGreen\Http\ErrorResponder;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Http\Controllers\Customer\CheckoutController;

ini_set('display_errors', '0');
$releaseRoot ??= dirname(__DIR__) . '/_rylva_green_private/releases/__RYLVA_RELEASE_ID__';
$webAssets ??= __DIR__;
$productionFrontController ??= false;
ini_set('error_log', $releaseRoot . '/storage/logs/application.log');
header_remove('X-Powered-By');
if (!$productionFrontController)
{
  header('X-Robots-Tag: noindex, nofollow, noarchive');
}
header('Cache-Control: no-store');
$request = null;

try
{
  if (!$productionFrontController)
  {
    $webhook = false;
    $requestUriPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $isMidtransWebhook = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
      && (
        $requestUriPath === '/webhooks/midtrans'
        || $requestUriPath === '/index.php/webhooks/midtrans'
        || ($requestUriPath === '/index.php' && ($_GET['route'] ?? null) === '/webhooks/midtrans')
      );
    if ($isMidtransWebhook)
    {
      require_once $releaseRoot . '/vendor/autoload.php';
      AppConfig::boot($releaseRoot . '/config/.env', preferFileForShipping: true);
      $webhook = AppConfig::boolean('BACKEND_ENABLED') && CheckoutController::stagingSandboxAvailable()
        && CheckoutController::sandboxGateway() !== null;
    }
    $access = require $releaseRoot . '/config/staging-access.php';
    $username = $_SERVER['PHP_AUTH_USER'] ?? '';
    $password = $_SERVER['PHP_AUTH_PW'] ?? '';
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($username === '' && preg_match('/^Basic\s+(.+)$/i', $authorization, $matches))
    {
      $decoded = base64_decode($matches[1], true);
      if (is_string($decoded) && str_contains($decoded, ':'))
      {
        [$username, $password] = explode(':', $decoded, 2);
      }
    }
    if (!$webhook && (!hash_equals($access['username'], $username) || !password_verify($password, $access['passwordHash'])))
    {
      http_response_code(401);
      header('WWW-Authenticate: Basic realm="RylVa staging", charset="UTF-8"');
      header('Content-Type: text/plain; charset=utf-8');
      if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD')
      {
        echo 'Masuk dengan akun peninjau staging.';
      }
      return;
    }
  }
  require_once $releaseRoot . '/vendor/autoload.php';
  AppConfig::boot($releaseRoot . '/config/.env', preferFileForShipping: true);
  if ($productionFrontController)
  {
    $baseUrl = parse_url(AppConfig::get('APP_BASE_URL', ''));
    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
    $expectedHost = strtolower($baseUrl['host'] ?? '');
    if (AppConfig::get('APP_ENV') !== 'production' || ($baseUrl['scheme'] ?? '') !== 'https'
      || $expectedHost === '' || !in_array($host, [$expectedHost, $expectedHost . ':443'], true))
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Host produksi tidak sesuai konfigurasi.');
    }
  }
  date_default_timezone_set('UTC');
  require_once $releaseRoot . '/deploy/php/StagingQueryRouting.php';
  $resolved = StagingQueryRouting::resolve(Request::fromGlobals());
  if ($resolved['redirect'] !== null)
  {
    (new Response('', 301, [
      'Location' => $resolved['redirect'],
      'Cache-Control' => $productionFrontController ? 'public, max-age=300' : 'no-store',
    ]))->send(($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD');
    return;
  }
  $request = $resolved['request'];
  if (preg_match('~(?:^|/)\.(?!well-known(?:/|$))~', $request->path))
  {
    throw new HttpException(403, 'ACCESS_DENIED', 'Akses tidak diizinkan.');
  }
  $errorPages = ['/pages/public/error-403.html', '/pages/public/error-404.html',
    '/pages/public/error-500.html', '/pages/public/maintenance.html'];
  $dynamicOnlyFiles = ['/index.php', '/api_shipping.php', '/robots.txt', '/sitemap.xml'];
  $publicRoot = realpath($releaseRoot . '/public');
  $file = realpath($releaseRoot . '/public' . $request->path);
  if ($file === false && (str_starts_with($request->path, '/assets/') || $request->path === '/favicon.ico'))
  {
    $publicRoot = realpath($webAssets);
    $file = realpath($webAssets . $request->path);
  }
  $mimeTypes = [
    'html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8',
    'js' => 'application/javascript; charset=utf-8', 'json' => 'application/json; charset=utf-8',
    'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'webp' => 'image/webp', 'avif' => 'image/avif', 'gif' => 'image/gif', 'ico' => 'image/x-icon',
    'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
    'txt' => 'text/plain; charset=utf-8', 'xml' => 'application/xml',
    'webmanifest' => 'application/manifest+json', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
  ];
  if ($file !== false && is_file($file) && !in_array($request->path, $dynamicOnlyFiles, true)
    && !in_array($request->path, $errorPages, true))
  {
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if (!str_starts_with($file, $publicRoot . DIRECTORY_SEPARATOR) || !isset($mimeTypes[$extension]))
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Akses tidak diizinkan.');
    }
    if (!in_array($request->method, ['GET', 'HEAD'], true))
    {
      Response::json(['error' => ['code' => 'METHOD_NOT_ALLOWED', 'message' => 'Gunakan GET atau HEAD.']], 405)
        ->withHeader('Allow', 'GET, HEAD')->send();
      return;
    }
    $response = new Response(file_get_contents($file), 200, [
      'Content-Type' => $mimeTypes[$extension], 'Cache-Control' => 'no-store',
    ]);
    StagingQueryRouting::response($response, $request, $resolved['mode'], $webAssets)->send($request->method === 'HEAD');
    return;
  }
  if ($file !== false && is_dir($file) && $request->path !== '/')
  {
    throw new HttpException(403, 'ACCESS_DENIED', 'Daftar direktori tidak tersedia.');
  }
  $kernel = require $releaseRoot . '/src/Bootstrap.php';
  StagingQueryRouting::response($kernel->handle($request), $request, $resolved['mode'], $webAssets)->send($request->method === 'HEAD');
}
catch (Throwable $error)
{
  $requestId = bin2hex(random_bytes(8));
  error_log('request=' . $requestId . ' staging_exception=' . get_class($error));
  $status = $error instanceof HttpException ? $error->status : 503;
  $code = $error instanceof HttpException ? $error->errorCode : 'STAGING_UNAVAILABLE';
  $message = $error instanceof HttpException ? $error->getMessage() : 'Halaman belum tersedia. Silakan coba lagi.';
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
    $response = (new ErrorResponder($releaseRoot))->respond($status, $code, $message, $requestId, $acceptsJson)
      ->withHeader('X-Request-Id', $requestId);
    if (class_exists(StagingQueryRouting::class))
    {
      $response = StagingQueryRouting::response($response, $request ?? new Request('GET', '/'), null, $webAssets);
    }
    $response->send(($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD');
  }
  else
  {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD')
    {
      echo 'Layanan belum tersedia. Silakan coba lagi.';
    }
  }
}
