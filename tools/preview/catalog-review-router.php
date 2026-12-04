<?php
declare(strict_types=1);

use RylvaGreen\Http\Controllers\Auth\AuthController;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Security\TotpMfaService;

// Development router only. Never register this route in the application kernel.
$root = dirname(__DIR__, 2);
$path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
if ($path !== '/__local/catalog-admin')
{
  require $root . '/tests/fixtures/auth-router.php';
  return;
}

$origin = getenv('RYLVA_AUTH_FIXTURE_ORIGIN') ?: '';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$allowed = PHP_SAPI === 'cli-server' && getenv('RYLVA_LOCAL_CATALOG_REVIEW') === '1'
  && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1'
  && preg_match('~^http://127\.0\.0\.1:[0-9]+$~D', $origin)
  && ($_SERVER['HTTP_HOST'] ?? '') === parse_url($origin, PHP_URL_HOST) . ':' . parse_url($origin, PHP_URL_PORT)
  && in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'none', ['none', 'same-origin'], true)
  && in_array($method, ['GET', 'POST'], true)
  && ($method !== 'POST' || ($_SERVER['HTTP_ORIGIN'] ?? '') === $origin);
if (!$allowed)
{
  http_response_code(404);
  return;
}

require $root . '/tests/fixtures/auth-runtime.php';
try
{
  // authFixture independently rejects every nonlocal database and fixture path.
  $fixture = authFixture();
  if ($method === 'GET')
  {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'");
    echo <<<'HTML'
<!doctype html>
<html lang="id">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin katalog lokal | RylVa Green</title>
    <link rel="stylesheet" href="/assets/css/storefront/homepage.css">
  </head>
  <body class="home-page">
    <main class="home-main home-section">
      <h1>Admin katalog lokal</h1>
      <p>Produk yang disimpan di sini tampil pada katalog lokal port 4186.</p>
      <p>Gunakan akun uji yang sudah disiapkan. Data hosting tidak diubah.</p>
      <form method="post" action="/__local/catalog-admin">
        <button class="home-button" type="submit">Buka Admin lokal</button>
      </form>
      <p><a href="/pages/public/catalog.html">Buka katalog lokal</a></p>
    </main>
  </body>
</html>
HTML;
    return;
  }
  $settings = [...$fixture['settings'], 'baseUrl' => $origin];
  $controller = new AuthController(authFixtureConnection($fixture), $settings,
    static function (string $token, string $action): void
    {
      if (!hash_equals('local-fixture-' . $action, $token))
      {
        throw new HttpException(422, 'CAPTCHA_REQUIRED', 'Pemeriksaan lokal gagal.');
      }
    }, static fn (string $password): bool => false, new AuthFixtureMailTransport($fixture['directory']));
  $headers = ['origin' => $origin, 'content-type' => 'application/json'];
  $read = static function (string $action) use ($controller): Response
  {
    return $controller->handle(new Request('GET', '/staff/auth/' . $action), $action, 'STAF');
  };
  $write = static function (string $action, array $input, string $csrfToken) use ($controller, $headers): Response
  {
    // Keep the regenerated session within this one local HTTP request.
    $_COOKIE[session_name()] = session_id();
    return $controller->handle(new Request('POST', '/staff/auth/' . $action, [],
      [...$headers, 'x-csrf-token' => $csrfToken], json_encode($input, JSON_THROW_ON_ERROR)), $action, 'STAF');
  };
  $authenticated = false;
  try
  {
    $authenticated = $read('session')->status === 200;
  }
  catch (HttpException $error)
  {
    if ($error->status !== 401)
    {
      throw $error;
    }
  }
  if (!$authenticated)
  {
    $config = json_decode($read('config')->body, true, 16, JSON_THROW_ON_ERROR);
    $login = $write('login', ['email' => 'superadmin@auth.example.test', 'password' => $fixture['password'],
      'captchaToken' => 'local-fixture-staff-login'], $config['csrfToken']);
    $pending = json_decode($login->body, true, 16, JSON_THROW_ON_ERROR);
    if ($login->status !== 200 || ($pending['outcome'] ?? '') !== 'mfaRequired')
    {
      throw new HttpException(503, $pending['error']['code'] ?? 'LOCAL_LOGIN_FAILED', 'Local fixture login failed.');
    }
    $mfa = $write('mfa', ['code' => (new TotpMfaService())->code($fixture['totpSecret'], time()),
      'method' => 'totp', 'captchaToken' => 'local-fixture-staff-mfa'], $pending['csrfToken']);
    if ($mfa->status !== 200)
    {
      $failure = json_decode($mfa->body, true, 16, JSON_THROW_ON_ERROR);
      throw new HttpException(503, $failure['error']['code'] ?? 'LOCAL_MFA_FAILED', 'Local fixture MFA failed.');
    }
  }
  $failureReport = $root . '/storage/reports/local-catalog-preview-failure.json';
  if (is_file($failureReport))
  {
    unlink($failureReport);
  }
  Response::redirect('/pages/staff/products.html')->send();
}
catch (Throwable $error)
{
  file_put_contents($root . '/storage/reports/local-catalog-preview-failure.json', json_encode([
    'type' => get_class($error), 'line' => $error->getLine(), 'file' => basename($error->getFile()),
    'code' => $error instanceof HttpException ? $error->errorCode : null,
  ], JSON_THROW_ON_ERROR));
  http_response_code(503);
  header('Content-Type: text/plain; charset=utf-8');
  header('Cache-Control: no-store');
  echo 'Admin lokal belum dapat dibuka. Tunggu 30 detik lalu coba kembali.';
}
