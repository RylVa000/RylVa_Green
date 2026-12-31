<?php
declare(strict_types=1);

use RylvaGreen\Http\Controllers\Auth\AuthController;
use RylvaGreen\Http\Controllers\Customer\ProfileAndAddressController;
use RylvaGreen\Http\ErrorResponder;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Kernel;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;

require __DIR__ . '/auth-runtime.php';
$fixture = authFixture();
$queryMode = getenv('RYLVA_AUTH_QUERY_MODE') === 'true';
$seoMode = getenv('RYLVA_SEO_MODE') ?: ($queryMode ? 'query' : null);
$publicRoot = realpath($fixture['root'] . '/public');
try
{
  $request = Request::fromGlobals();
}
catch (HttpException $error)
{
  $requestId = bin2hex(random_bytes(8));
  $rawUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
  $acceptsJson = str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
    || str_starts_with($rawUri, '/api/');
  $response = (new ErrorResponder($fixture['root']))
    ->respond($error->status, $error->errorCode, $error->getMessage(), $requestId, $acceptsJson)
    ->withHeader('X-Request-Id', $requestId);
  if (($queryMode || $seoMode !== null) && str_starts_with($response->headers['Content-Type'] ?? '', 'text/html'))
  {
    require_once $fixture['root'] . '/deploy/php/StagingQueryRouting.php';
    $response = StagingQueryRouting::response($response, new Request('GET', '/'), $seoMode, $publicRoot);
  }
  $response->send(($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD');
  return;
}
$reviewAuthorization = getenv('RYLVA_CATALOG_FIXTURE_REVIEW_AUTHORIZATION');
if ($reviewAuthorization !== false && !hash_equals($reviewAuthorization, $_SERVER['HTTP_AUTHORIZATION'] ?? ''))
{
  (new Response('Masuk dengan akun peninjau staging.', 401, [
    'Content-Type' => 'text/plain; charset=utf-8',
    'WWW-Authenticate' => 'Basic realm="RylVa staging", charset="UTF-8"',
    'Cache-Control' => 'no-store'
  ]))->send($request->method === 'HEAD');
  return;
}
if ($queryMode || $seoMode !== null)
{
  require_once $fixture['root'] . '/deploy/php/StagingQueryRouting.php';
  $resolved = StagingQueryRouting::resolve($request, $seoMode);
  if ($resolved['redirect'] !== null)
  {
    (new Response('', 301, [
      'Location' => $resolved['redirect'],
      'Cache-Control' => 'no-store',
    ]))->send($request->method === 'HEAD');
    return;
  }
  $request = $resolved['request'];
}
$errorPages = ['/pages/public/error-403.html', '/pages/public/error-404.html',
  '/pages/public/error-500.html', '/pages/public/maintenance.html'];
$dynamicOnlyFiles = ['/index.php', '/api_shipping.php', '/robots.txt', '/sitemap.xml'];
$file = realpath($publicRoot . $request->path);
if ($file !== false && is_file($file) && str_starts_with($file, $publicRoot . DIRECTORY_SEPARATOR)
  && !in_array($request->path, $dynamicOnlyFiles, true)
  && !in_array($request->path, $errorPages, true)
  && in_array($request->method, ['GET', 'HEAD'], true))
{
  $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
  $types = ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
    'css' => 'text/css; charset=utf-8', 'svg' => 'image/svg+xml', 'png' => 'image/png',
    'ico' => 'image/x-icon', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'woff2' => 'font/woff2'];
  if (isset($types[$extension]))
  {
    $prepared = $fixture['directory'] . '/query' . $request->path;
    $body = file_get_contents(($queryMode || $seoMode !== null) && is_file($prepared) ? $prepared : $file);
    if ($extension === 'html')
    {
      $body = preg_replace('/<html\b/', '<html data-backend-enabled="true"', $body, 1);
    }
    $response = new Response($body, 200, ['Content-Type' => $types[$extension], 'Cache-Control' => 'no-store']);
    if (($queryMode || $seoMode !== null) && $extension === 'html')
    {
      $response = StagingQueryRouting::response($response, $request, $seoMode, $publicRoot);
    }
    $response->send($request->method === 'HEAD');
    return;
  }
}
$baseUrl = getenv('RYLVA_AUTH_FIXTURE_ORIGIN');
if (!preg_match('~^http://127\.0\.0\.1:[0-9]+$~D', $baseUrl ?: ''))
{
  throw new RuntimeException('Only the private test HTTP origin is supported.');
}
$settings = [...$fixture['settings'], 'baseUrl' => $baseUrl];
$settings['googleAvailable'] = getenv('RYLVA_GOOGLE_FIXTURE') === '1';
$settings['captchaProvider'] = 'turnstile';
$settings['captchaSiteKey'] = 'fixture-only';
$connection = authFixtureConnection($fixture);
$gateway = null;
if (getenv('RYLVA_CHECKOUT_PAYMENT_FIXTURE') === 'true' && \RylvaGreen\Http\Controllers\Customer\CheckoutController::available())
{
  require_once __DIR__ . '/midtrans-sandbox.php';
  $gateway = checkoutFixtureGateway($fixture['directory']);
}
$gateway ??= \RylvaGreen\Http\Controllers\Customer\CheckoutController::sandboxGateway();
$controller = new AuthController($connection, $settings,
  static function (string $token, string $action): void
  {
    if (!hash_equals('local-fixture-' . $action, $token))
    {
      throw new HttpException(422, 'CAPTCHA_REQUIRED', 'Selesaikan pemeriksaan keamanan.');
    }
  }, static fn (string $password): bool => false, new AuthFixtureMailTransport($fixture['directory']));
$routes = [];
$seoDiscovery = new \RylvaGreen\Http\Controllers\PublicStore\SeoDiscoveryController($connection);
$routes[] = ['method' => 'GET', 'path' => '/robots.txt',
  'handler' => static fn (Request $request): Response => $seoDiscovery->robots($request)];
$routes[] = ['method' => 'GET', 'path' => '/sitemap.xml',
  'handler' => static fn (Request $request): Response => $seoDiscovery->sitemap($request)];
$routes[] = ['method' => 'GET', 'path' => '/api/staff/dashboard',
  'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\Staff\AdminDashboardController($connection))->handle($request)];
$routes[] = ['method' => 'GET', 'path' => '/api/staff/system-status',
  'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\Staff\StaffSystemStatusController($connection))->handle($request)];
  $routes[] = ['method' => 'GET', 'path' => '/api/staff/operational-report',
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\Staff\OperationalReportController($connection))->handle($request)];
$routes[] = ['method' => 'POST', 'path' => '/api/staff/notifications/announcement',
  'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\NotificationController($connection, $baseUrl))->announce($request)];
foreach ([false, true] as $staff)
{
  $path = $staff ? '/api/staff/notifications' : '/api/customer/notifications';
  $routes[] = ['method' => 'GET', 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\NotificationController($connection, $baseUrl))->handle($request, $staff, false)];
  $routes[] = ['method' => 'POST', 'path' => $path . '/read',
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\NotificationController($connection, $baseUrl))->handle($request, $staff, true)];
}
$routes[] = ['method' => 'GET', 'path' => '/api/superadmin/financial-report',
  'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\SuperAdmin\FinancialReportController($connection, $baseUrl, $settings['sessionSecret']))
      ->handle($request, 'read')];
$routes[] = ['method' => 'POST', 'path' => '/api/superadmin/financial-report/export',
  'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\SuperAdmin\FinancialReportController($connection, $baseUrl, $settings['sessionSecret']))
      ->handle($request, 'export')];
$routes[] = ['method' => 'POST', 'path' => '/api/superadmin/financial-report/export-pdf',
  'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\SuperAdmin\FinancialReportController($connection, $baseUrl, $settings['sessionSecret']))
      ->handle($request, 'export-pdf')];
foreach ([['GET', '/api/superadmin/payment-reconciliation', 'read'],
  ['POST', '/api/superadmin/payment-reconciliation/verify', 'verify'],
  ['POST', '/api/superadmin/payment-reconciliation/propose', 'propose'],
  ['POST', '/api/superadmin/payment-reconciliation/decide', 'decide'],
  ['GET', '/api/superadmin/payment-reconciliation/evidence', 'evidence']] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\SuperAdmin\PaymentReconciliationController($connection, $baseUrl,
        $settings['sessionSecret'], $gateway, $fixture['directory'] . '/payment-review-evidence'))->handle($request, $action)];
}
$sensitiveApprovals = new \RylvaGreen\Http\Controllers\SuperAdmin\SensitiveOperationController(
  $connection,
  [...$settings, 'paymentEvidenceDirectory' => $fixture['directory'] . '/payment-review-evidence'],
  new AuthFixtureMailTransport($fixture['directory'])
);
foreach ([
  ['GET', '/api/superadmin/sensitive-approvals', 'list'],
  ['GET', '/api/superadmin/sensitive-approvals/detail', 'detail'],
  ['GET', '/api/superadmin/sensitive-approvals/terminal-orders', 'terminal-orders'],
  ['GET', '/api/superadmin/sensitive-approvals/evidence', 'evidence'],
  ['POST', '/api/superadmin/sensitive-approvals/decide', 'decide'],
  ['POST', '/api/superadmin/sensitive-approvals/propose-correction', 'propose-correction'],
] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response => $sensitiveApprovals->handle($request, $action)];
}
foreach (['/api/catalog' => false, '/api/catalog/product' => true] as $path => $detail)
{
  $routes[] = ['method' => 'GET', 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\PublicStore\CatalogController($connection, $settings))->handle($request, $detail)];
}
foreach ([
  ['GET', '/api/home-offers', 'public'],
  ['GET', '/api/staff/home-offers', 'staff-read'],
  ['POST', '/api/staff/home-offers/save', 'staff-save'],
  ['POST', '/api/staff/home-offers/delete', 'staff-delete'],
] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\PublicStore\HomepageOfferController($connection,
        [...$settings, 'catalogMediaDirectory' => $fixture['directory'] . '/catalog-media']))->handle($request, $action)];
}
$routes[] = ['method' => 'GET', 'path' => '/api_shipping.php',
  'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\PublicStore\ShippingController($connection,
      [...require $fixture['root'] . '/config/shipping_config.php', 'sessionSecret' => $settings['sessionSecret']]))->handle($request)];
foreach ([['GET', '/api/cart', 'read'], ['GET', '/api/bouquet', 'bouquet-read'], ['POST', '/api/bouquet/quote', 'bouquet-quote'], ['POST', '/api/bouquet/save', 'bouquet-save'], ['POST', '/api/cart/guest', 'guest'], ['POST', '/api/cart/change', 'change'],
  ['POST', '/api/cart/merge', 'merge']]
  as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\Customer\CartController($connection, $settings))->handle($request, $action)];
}
foreach ([['GET', '/api/wishlist', 'read'], ['POST', '/api/wishlist/save', 'save'],
  ['POST', '/api/wishlist/merge', 'merge']] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\Customer\WishlistController($connection, $settings))->handle($request, $action)];
}
foreach ([['GET', '/api/checkout', 'read'], ['POST', '/api/checkout/quote', 'quote'],
  ['POST', '/api/checkout/place', 'place'], ['GET', '/api/checkout/order', 'inspect'],
  ['POST', '/api/checkout/payment', 'payment']] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\Customer\CheckoutController($connection,
        [...$settings, 'paymentGateway' => $gateway]))->handle($request, $action)];
}
$routes[] = ['method' => 'POST', 'path' => '/webhooks/midtrans',
  'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\Webhooks\PaymentWebhookController($gateway === null ? null
      : new \RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm($connection, $gateway)))->handle($request)];
foreach ([['/api/orders', false], ['/api/orders/detail', true], ['/api/orders/handoff-photo', 'handoff-photo']] as [$path, $detail])
{
  $routes[] = ['method' => 'GET', 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\Customer\CustomerOrderController($connection, $baseUrl, $gateway,
        new \RylvaGreen\Domain\Catalog\CatalogMediaStorage($fixture['directory'] . '/order-evidence', $settings['sessionSecret'])))
          ->handle($request, $detail)];
}
foreach ([['/api/staff/orders', false], ['/api/staff/orders/detail', true]] as [$path, $detail])
{
  $routes[] = ['method' => 'GET', 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\Staff\OrderManagementController($connection))->handle($request, $detail)];
}
$routes[] = ['method' => 'POST', 'path' => '/api/staff/orders/action',
  'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\Staff\OrderManagementController($connection,
      [...$settings, 'orderEvidenceDirectory' => $fixture['directory'] . '/order-evidence']))->handle($request, 'action')];
$routes[] = ['method' => 'POST', 'path' => '/api/orders/complete',
  'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\Customer\CustomerOrderController($connection, $baseUrl))->handle($request, 'complete')];
$routes[] = ['method' => 'POST', 'path' => '/api/orders/aftercare',
  'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\Customer\CustomerOrderController($connection, $baseUrl, $gateway))->handle($request, 'aftercare')];
$routes[] = ['method' => 'POST', 'path' => '/api/staff/orders/aftercare',
  'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\Staff\OrderManagementController($connection,
      [...$settings, 'paymentGateway' => $gateway, 'orderEvidenceDirectory' => $fixture['directory'] . '/order-evidence']))->handle($request, 'aftercare')];
foreach ([['GET', '/api/staff/products', 'read'], ['POST', '/api/staff/products/save', 'save'],
  ['POST', '/api/staff/products/delete', 'delete'], ['POST', '/api/staff/products/variant-delete', 'variant-delete'],
  ['POST', '/api/staff/products/upload', 'upload'], ['POST', '/api/staff/products/stock-receipt', 'stock-receipt'],
  ['GET', '/api/staff/products/stock-workspace', 'stock-workspace'], ['POST', '/api/staff/products/stock-movement', 'stock-movement'],
  ['POST', '/api/staff/products/stock-decision', 'stock-decision'],
  ['GET', '/catalog/image', 'image']] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\Staff\ProductAdminController($connection,
        [...$settings, 'catalogMediaDirectory' => $fixture['directory'] . '/catalog-media']))->handle($request, $action)];
}
foreach ([['GET', '/api/staff/bouquets', 'read'], ['POST', '/api/staff/bouquets/save', 'save'], ['POST', '/api/staff/bouquets/delete', 'delete'], ['POST', '/api/staff/bouquets/job', 'job']] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path, 'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\Staff\BouquetProductionController($connection, $settings))->handle($request, $action)];
}
foreach ([['GET', '/api/staff/calendar', 'read'], ['POST', '/api/staff/calendar/add', 'add'], ['POST', '/api/staff/calendar/edit', 'edit'],
  ['POST', '/api/staff/calendar/reopen', 'reopen'], ['POST', '/api/staff/calendar/capacity', 'capacity'],
  ['POST', '/api/staff/calendar/reschedule', 'reschedule']] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path, 'handler' => static fn (Request $request): Response =>
    (new \RylvaGreen\Http\Controllers\Staff\DeliveryCalendarController($connection, $settings))->handle($request, $action)];
}
foreach ([['GET', '/api/staff/materials', 'read'], ['POST', '/api/staff/materials/save', 'save'],
  ['POST', '/api/staff/materials/toggle', 'toggle'], ['POST', '/api/staff/materials/delete', 'delete'],
  ['POST', '/api/staff/materials/movement', 'movement'], ['POST', '/api/staff/materials/release', 'release'],
  ['POST', '/api/staff/materials/decision', 'decision']] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\Staff\MaterialInventoryController($connection, $settings))->handle($request, $action)];
}
foreach ([['GET', '/api/staff/taxonomy', 'read'], ['POST', '/api/staff/taxonomy/save', 'save'],
  ['POST', '/api/staff/taxonomy/delete', 'delete'], ['POST', '/api/staff/taxonomy/option-save', 'option-save'],
  ['POST', '/api/staff/taxonomy/option-delete', 'option-delete']] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new \RylvaGreen\Http\Controllers\Staff\CategoryAndAttributeController($connection, $settings))->handle($request, $action)];
}
foreach ([['GET', '/staff/me', 'snapshot'], ['PATCH', '/staff/me', 'profile'],
  ['POST', '/staff/me/password', 'password'], ['POST', '/staff/me/sessions/revoke', 'revokeSession']] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new RylvaGreen\Http\Controllers\Auth\StaffProfileController($connection, $settings, static fn (string $password): bool => false))
        ->handle($request, $action)];
}
foreach ([['GET', '/super/parameters', 'list'], ['PUT', '/super/parameters', 'save'],
  ['GET', '/super/parameters/history', 'history']] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response =>
      (new RylvaGreen\Http\Controllers\SuperAdmin\SystemParameterController($connection, $settings))->handle($request, $action)];
}
if ($settings['googleAvailable'])
{
  require __DIR__ . '/google-provider.php';
  $google = new RylvaGreen\Http\Controllers\Auth\GoogleOidcController($connection, $settings, googleFixtureProvider($fixture),
    static function (string $token, string $action): void
    {
      if (!hash_equals('local-fixture-' . $action, $token))
      {
        throw new HttpException(422, 'CAPTCHA_REQUIRED', 'Selesaikan pemeriksaan keamanan.');
      }
    }, new AuthFixtureMailTransport($fixture['directory']));
  foreach ([['POST', 'start'], ['GET', 'callback'], ['GET', 'context'], ['POST', 'create'],
    ['POST', 'request-code'], ['POST', 'link'], ['POST', 'cancel']] as [$method, $action])
  {
    $routes[] = ['method' => $method, 'path' => '/auth/google/' . $action,
      'handler' => static function (Request $request) use ($google, $action, $connection): Response
      {
        if ($action === 'callback')
        {
          // The synthetic provider signs the nonce from the current server session, never an HTTP-supplied nonce.
          $session = new RylvaGreen\Infrastructure\Security\SessionService($connection, 'PELANGGAN');
          $session->start();
          $_SESSION['googleFixtureNonce'] = $_SESSION['googleAuthorization']['nonce'] ?? '';
        }
        return $google->handle($request, $action);
      }];
  }
}
$profile = new ProfileAndAddressController($connection, $settings, static fn (string $password): bool => false,
  new AuthFixtureMailTransport($fixture['directory']));
foreach ([['GET', '/me', 'snapshot'], ['PATCH', '/me', 'profile'],
  ['POST', '/me/password', 'password'], ['POST', '/me/deletion', 'deletion'], ['POST', '/me/sessions/revoke', 'revokeSession'],
  ['POST', '/me/addresses/save', 'address'], ['POST', '/me/addresses/primary', 'primary'],
  ['POST', '/me/addresses/remove', 'removeAddress'], ['POST', '/me/email', 'email'],
  ['POST', '/me/email/verify', 'verifyEmail'], ['POST', '/me/email/resend', 'resend']] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response => $profile->handle($request, $action)];
}
$privacy = new RylvaGreen\Http\Controllers\SuperAdmin\CustomerDeletionController($connection, $settings);
$audit = new RylvaGreen\Http\Controllers\SuperAdmin\AuditLogViewerController($connection, $settings);
$routes[] = ['method' => 'GET', 'path' => '/api/staff/audit',
  'handler' => static fn (Request $request): Response => $audit->handle($request)];
$routes[] = ['method' => 'GET', 'path' => '/api/staff/audit/entry',
  'handler' => static fn (Request $request): Response => $audit->handle($request, true)];
$routes[] = ['method' => 'GET', 'path' => '/api/staff/customer-deletions',
  'handler' => static fn (Request $request): Response => $privacy->handle($request)];
$routes[] = ['method' => 'POST', 'path' => '/api/staff/customer-deletions/anonymize',
  'handler' => static fn (Request $request): Response => $privacy->handle($request, true)];
$customerAdmin = new RylvaGreen\Http\Controllers\Staff\CustomerAdminController($connection, $settings);
foreach ([
  ['GET', '/api/staff/customers', 'list'],
  ['GET', '/api/staff/customers/detail', 'detail'],
  ['POST', '/api/staff/customers/note', 'note'],
  ['POST', '/api/staff/customers/note-resolve', 'note-resolve'],
  ['POST', '/api/staff/customers/deactivate', 'deactivate'],
  ['POST', '/api/staff/customers/reactivate', 'reactivate'],
  ['POST', '/api/staff/customers/anonymize', 'anonymize'],
  ['POST', '/api/staff/customers/export', 'export'],
] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response => $customerAdmin->handle($request, $action)];
}
$staffManagement = new RylvaGreen\Http\Controllers\SuperAdmin\StaffUserManagementController($connection, $settings,
  new AuthFixtureMailTransport($fixture['directory']));
foreach ([['GET', '/api/staff/accounts', 'list'],
  ['POST', '/api/staff/accounts/resend-invitation', 'resend-invitation'],
  ['POST', '/api/staff/accounts/revoke-invitation', 'revoke-invitation'],
  ['POST', '/api/staff/accounts/deactivate', 'deactivate'],
  ['POST', '/api/staff/accounts/reactivate', 'reactivate'],
  ['POST', '/api/staff/accounts/reset-mfa', 'reset-mfa'],
  ['POST', '/api/staff/accounts/approve-recovery', 'approve-recovery'],
  ['POST', '/api/staff/accounts/reject-recovery', 'reject-recovery']] as [$method, $path, $action])
{
  $routes[] = ['method' => $method, 'path' => $path,
    'handler' => static fn (Request $request): Response => $staffManagement->handle($request, $action)];
}
foreach (['PELANGGAN' => '/auth/', 'STAF' => '/staff/auth/'] as $channel => $prefix)
{
  $actions = $channel === 'STAF' ? ['login', 'mfa', 'logout', 'invite', 'enrollment-begin', 'enrollment-complete', 'recovery-code', 'recovery-request', 'lost-access-code', 'lost-access-request']
    : ['login', 'register', 'logout', 'verify-email', 'resend-code', 'request-verification', 'forgot-password', 'reset-context', 'reset-password'];
  $names = ['verify-email' => 'verify', 'resend-code' => 'resend', 'forgot-password' => 'forgot', 'reset-password' => 'reset'];
  foreach (['config', 'session', ...$actions] as $name)
  {
    $action = $names[$name] ?? $name;
    $routes[] = ['method' => in_array($name, ['config', 'session'], true) ? 'GET' : 'POST', 'path' => $prefix . $name,
      'handler' => static fn (Request $request) => $controller->handle($request, $action, $channel)];
  }
}
foreach ([403 => 'error-403.html', 404 => 'error-404.html', 500 => 'error-500.html', 503 => 'maintenance.html'] as $status => $page)
{
  $routes[] = [
    'method' => 'GET',
    'path' => '/pages/public/' . $page,
    'handler' => static fn (Request $request): Response => throw new HttpException($status, 'HTTP_' . $status, 'Halaman tidak tersedia.'),
  ];
}
$response = (new Kernel($routes, new ErrorResponder($fixture['root'])))->handle($request);
if ($queryMode || $seoMode !== null)
{
  $response = StagingQueryRouting::response($response, $request, $seoMode, $publicRoot);
}
$response->send($request->method === 'HEAD');
