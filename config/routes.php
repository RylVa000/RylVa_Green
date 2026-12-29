<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Http\Controllers\System\HealthController;
use RylvaGreen\Http\Controllers\Auth\AuthControllerFactory;
use RylvaGreen\Http\Controllers\Auth\GoogleOidcController;
use RylvaGreen\Http\Controllers\Customer\ProfileAndAddressController;
use RylvaGreen\Http\Controllers\Customer\CustomerOrderController;
use RylvaGreen\Http\Controllers\Staff\OrderManagementController;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Http\Controllers\SuperAdmin\StaffUserManagementController;
use RylvaGreen\Http\Controllers\SuperAdmin\CustomerDeletionController;
use RylvaGreen\Http\Controllers\SuperAdmin\AuditLogViewerController;
use RylvaGreen\Http\Controllers\SuperAdmin\SystemParameterController;
use RylvaGreen\Http\Controllers\Auth\StaffProfileController;

$routes = [];
$redirects = ['/' => '/pages/public/home.html', '/index.php' => '/pages/public/home.html'];
$legacyPaths = json_decode(file_get_contents(__DIR__ . '/preview-pages.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($legacyPaths as $alias => $destination)
{
  $redirects['/' . $alias] = '/' . $destination;
}
foreach ($redirects as $path => $destination)
{
  $routes[] = [
    'method' => 'GET',
    'path' => $path,
    'handler' => static function (Request $request) use ($destination): Response
    {
      $query = http_build_query($request->query, '', '&', PHP_QUERY_RFC3986);
      return Response::redirect($destination . ($query !== '' ? '?' . $query : ''));
    },
  ];
}
foreach ([403 => 'error-403.html', 404 => 'error-404.html', 500 => 'error-500.html', 503 => 'maintenance.html'] as $status => $page)
{
  $routes[] = [
    'method' => 'GET',
    'path' => '/pages/public/' . $page,
    'handler' => static fn (Request $request): Response => throw new HttpException($status, 'HTTP_' . $status, 'Halaman tidak tersedia.'),
  ];
}
$routes[] = [
  'method' => 'GET',
  'path' => '/robots.txt',
  'handler' => static fn (Request $request): Response => \RylvaGreen\Http\Controllers\PublicStore\SeoDiscoveryController::create()->robots($request),
];
$routes[] = [
  'method' => 'GET',
  'path' => '/sitemap.xml',
  'handler' => static fn (Request $request): Response => \RylvaGreen\Http\Controllers\PublicStore\SeoDiscoveryController::create()->sitemap($request),
];
if (in_array(AppConfig::get('APP_ENV'), ['development', 'testing'], true))
{
  $routes[] = [
    'method' => 'GET',
    'path' => '/health',
    'handler' => new HealthController(static fn (): PDO => DatabaseConnection::get()),
  ];
}
if (AppConfig::boolean('BACKEND_ENABLED'))
{
  $routes[] = ['method' => 'GET', 'path' => '/api/staff/dashboard',
    'handler' => static fn (Request $request): Response => \RylvaGreen\Http\Controllers\Staff\AdminDashboardController::create()->handle($request)];
  $routes[] = ['method' => 'GET', 'path' => '/api/staff/system-status',
    'handler' => static fn (Request $request): Response => \RylvaGreen\Http\Controllers\Staff\StaffSystemStatusController::create()->handle($request)];
  $routes[] = ['method' => 'GET', 'path' => '/api/staff/operational-report',
    'handler' => static fn (Request $request): Response => \RylvaGreen\Http\Controllers\Staff\OperationalReportController::create()->handle($request)];
  $routes[] = ['method' => 'POST', 'path' => '/api/staff/notifications/announcement',
    'handler' => static fn (Request $request): Response => \RylvaGreen\Http\Controllers\NotificationController::create()->announce($request)];
  foreach ([false, true] as $staff)
  {
    $path = $staff ? '/api/staff/notifications' : '/api/customer/notifications';
    $routes[] = ['method' => 'GET', 'path' => $path,
      'handler' => static fn (Request $request): Response => \RylvaGreen\Http\Controllers\NotificationController::create()->handle($request, $staff, false)];
    $routes[] = ['method' => 'POST', 'path' => $path . '/read',
      'handler' => static fn (Request $request): Response => \RylvaGreen\Http\Controllers\NotificationController::create()->handle($request, $staff, true)];
  }
  $routes[] = ['method' => 'GET', 'path' => '/api_shipping.php',
    'handler' => static fn (Request $request): Response =>
      \RylvaGreen\Http\Controllers\PublicStore\ShippingController::create()->handle($request)];
  $routes[] = ['method' => 'GET', 'path' => '/api/catalog',
    'handler' => static fn (Request $request): Response =>
      \RylvaGreen\Http\Controllers\PublicStore\CatalogController::create()->handle($request)];
  $routes[] = ['method' => 'GET', 'path' => '/api/catalog/product',
    'handler' => new \RylvaGreen\Http\Controllers\PublicStore\ProductDetailController()];
  foreach ([
    ['GET', '/api/home-offers', 'public'],
    ['GET', '/api/staff/home-offers', 'staff-read'],
    ['POST', '/api/staff/home-offers/save', 'staff-save'],
    ['POST', '/api/staff/home-offers/delete', 'staff-delete'],
  ] as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path,
      'handler' => static fn (Request $request): Response =>
        \RylvaGreen\Http\Controllers\PublicStore\HomepageOfferController::create()->handle($request, $action)];
  }
  $routes[] = ['method' => 'GET', 'path' => '/api/superadmin/financial-report',
    'handler' => static fn (Request $request): Response =>
      \RylvaGreen\Http\Controllers\SuperAdmin\FinancialReportController::create()->handle($request, 'read')];
  $routes[] = ['method' => 'POST', 'path' => '/api/superadmin/financial-report/export',
    'handler' => static fn (Request $request): Response =>
      \RylvaGreen\Http\Controllers\SuperAdmin\FinancialReportController::create()->handle($request, 'export')];
  $routes[] = ['method' => 'POST', 'path' => '/api/superadmin/financial-report/export-pdf',
    'handler' => static fn (Request $request): Response =>
      \RylvaGreen\Http\Controllers\SuperAdmin\FinancialReportController::create()->handle($request, 'export-pdf')];
  foreach ([['GET', '/api/superadmin/payment-reconciliation', 'read'],
    ['POST', '/api/superadmin/payment-reconciliation/verify', 'verify'],
    ['POST', '/api/superadmin/payment-reconciliation/propose', 'propose'],
    ['POST', '/api/superadmin/payment-reconciliation/decide', 'decide'],
    ['GET', '/api/superadmin/payment-reconciliation/evidence', 'evidence']] as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path,
      'handler' => static fn (Request $request): Response =>
      \RylvaGreen\Http\Controllers\SuperAdmin\PaymentReconciliationController::create()->handle($request, $action)];
  }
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
      'handler' => static fn (Request $request): Response =>
      \RylvaGreen\Http\Controllers\SuperAdmin\SensitiveOperationController::create()->handle($request, $action)];
  }
  foreach ([['GET', '/api/cart', 'read'], ['GET', '/api/bouquet', 'bouquet-read'], ['POST', '/api/bouquet/quote', 'bouquet-quote'], ['POST', '/api/bouquet/save', 'bouquet-save'], ['POST', '/api/cart/guest', 'guest'], ['POST', '/api/cart/change', 'change'],
    ['POST', '/api/cart/merge', 'merge']]
    as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path,
      'handler' => static fn (Request $request): Response =>
        \RylvaGreen\Http\Controllers\Customer\CartController::create()->handle($request, $action)];
  }
  foreach ([['GET', '/api/wishlist', 'read'], ['POST', '/api/wishlist/save', 'save'],
    ['POST', '/api/wishlist/merge', 'merge']] as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path,
      'handler' => static fn (Request $request): Response =>
        \RylvaGreen\Http\Controllers\Customer\WishlistController::create()->handle($request, $action)];
  }
  foreach ([['GET', '/api/checkout', 'read'], ['POST', '/api/checkout/quote', 'quote'],
    ['POST', '/api/checkout/place', 'place'], ['GET', '/api/checkout/order', 'inspect'],
    ['POST', '/api/checkout/payment', 'payment']] as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path,
      'handler' => static fn (Request $request): Response =>
        \RylvaGreen\Http\Controllers\Customer\CheckoutController::create()->handle($request, $action)];
  }
  $routes[] = ['method' => 'POST', 'path' => '/webhooks/midtrans',
    'handler' => static fn (Request $request): Response =>
      \RylvaGreen\Http\Controllers\Webhooks\PaymentWebhookController::create()->handle($request)];
  foreach ([['/api/orders', false], ['/api/orders/detail', true], ['/api/orders/handoff-photo', 'handoff-photo'],
    ['/api/orders/complaint-photo', 'complaint-photo']] as [$path, $detail])
  {
    $routes[] = ['method' => 'GET', 'path' => $path,
      'handler' => static fn (Request $request): Response => CustomerOrderController::create()->handle($request, $detail)];
  }
  foreach ([['/api/staff/orders', false], ['/api/staff/orders/detail', true],
    ['/api/staff/orders/complaint-photo', 'complaint-photo']] as [$path, $detail])
  {
    $routes[] = ['method' => 'GET', 'path' => $path,
      'handler' => static fn (Request $request): Response => OrderManagementController::create()->handle($request, $detail)];
  }
  $routes[] = ['method' => 'POST', 'path' => '/api/staff/orders/action',
    'handler' => static fn (Request $request): Response => OrderManagementController::create()->handle($request, 'action')];
  $routes[] = ['method' => 'POST', 'path' => '/api/orders/complete',
    'handler' => static fn (Request $request): Response => CustomerOrderController::create()->handle($request, 'complete')];
  $routes[] = ['method' => 'POST', 'path' => '/api/orders/aftercare',
    'handler' => static fn (Request $request): Response => CustomerOrderController::create()->handle($request, 'aftercare')];
  $routes[] = ['method' => 'POST', 'path' => '/api/orders/complaint-upload',
    'handler' => static fn (Request $request): Response => CustomerOrderController::create()->handle($request, 'complaint-upload')];
  $routes[] = ['method' => 'POST', 'path' => '/api/staff/orders/aftercare',
    'handler' => static fn (Request $request): Response => OrderManagementController::create()->handle($request, 'aftercare')];
  foreach ([['GET', '/api/staff/products', 'read'], ['POST', '/api/staff/products/save', 'save'],
    ['POST', '/api/staff/products/delete', 'delete'], ['POST', '/api/staff/products/variant-delete', 'variant-delete'],
    ['POST', '/api/staff/products/upload', 'upload'], ['POST', '/api/staff/products/stock-receipt', 'stock-receipt'],
    ['GET', '/api/staff/products/stock-workspace', 'stock-workspace'], ['POST', '/api/staff/products/stock-movement', 'stock-movement'],
    ['POST', '/api/staff/products/stock-decision', 'stock-decision'],
    ['GET', '/catalog/image', 'image']] as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path,
      'handler' => static fn (Request $request): Response =>
        \RylvaGreen\Http\Controllers\Staff\ProductAdminController::create()->handle($request, $action)];
  }
  foreach ([
    ['GET', '/api/staff/bouquets', 'read'],
    ['POST', '/api/staff/bouquets/save', 'save'],
    ['POST', '/api/staff/bouquets/delete', 'delete'],
    ['POST', '/api/staff/bouquets/job', 'job'],
  ] as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path, 'handler' => static fn (Request $request): Response =>
      \RylvaGreen\Http\Controllers\Staff\BouquetProductionController::create()->handle($request, $action)];
  }
  foreach ([['GET', '/api/staff/calendar', 'read'], ['POST', '/api/staff/calendar/add', 'add'],
    ['POST', '/api/staff/calendar/edit', 'edit'], ['POST', '/api/staff/calendar/reopen', 'reopen'],
    ['POST', '/api/staff/calendar/capacity', 'capacity'], ['POST', '/api/staff/calendar/reschedule', 'reschedule']] as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path, 'handler' => static fn (Request $request): Response =>
      \RylvaGreen\Http\Controllers\Staff\DeliveryCalendarController::create()->handle($request, $action)];
  }
  foreach ([['GET', '/api/staff/materials', 'read'], ['POST', '/api/staff/materials/save', 'save'],
    ['POST', '/api/staff/materials/toggle', 'toggle'], ['POST', '/api/staff/materials/delete', 'delete'],
    ['POST', '/api/staff/materials/movement', 'movement'], ['POST', '/api/staff/materials/release', 'release'],
    ['POST', '/api/staff/materials/decision', 'decision']] as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path,
      'handler' => static fn (Request $request): Response =>
        \RylvaGreen\Http\Controllers\Staff\MaterialInventoryController::create()->handle($request, $action)];
  }
  foreach ([['GET', '/api/staff/taxonomy', 'read'], ['POST', '/api/staff/taxonomy/save', 'save'],
    ['POST', '/api/staff/taxonomy/delete', 'delete'], ['POST', '/api/staff/taxonomy/option-save', 'option-save'],
    ['POST', '/api/staff/taxonomy/option-delete', 'option-delete']] as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path,
      'handler' => static fn (Request $request): Response =>
        \RylvaGreen\Http\Controllers\Staff\CategoryAndAttributeController::create()->handle($request, $action)];
  }
  foreach ([['GET', '/staff/me', 'snapshot'], ['PATCH', '/staff/me', 'profile'],
    ['POST', '/staff/me/password', 'password'], ['POST', '/staff/me/sessions/revoke', 'revokeSession']] as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path,
      'handler' => static fn (Request $request): Response => StaffProfileController::create()->handle($request, $action)];
  }
  foreach ([['GET', '/super/parameters', 'list'], ['PUT', '/super/parameters', 'save'],
    ['GET', '/super/parameters/history', 'history']] as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path,
      'handler' => static fn (Request $request): Response => SystemParameterController::create()->handle($request, $action)];
  }
  foreach ([['POST', 'start'], ['GET', 'callback'], ['GET', 'context'], ['POST', 'create'],
    ['POST', 'request-code'], ['POST', 'link'], ['POST', 'cancel']] as [$method, $action])
  {
    $routes[] = ['method' => $method, 'path' => '/auth/google/' . $action,
      'handler' => static fn (Request $request): Response => GoogleOidcController::create()->handle($request, $action)];
  }
  foreach ([['GET', '/me', 'snapshot'], ['PATCH', '/me', 'profile'],
    ['POST', '/me/password', 'password'], ['POST', '/me/deletion', 'deletion'], ['POST', '/me/sessions/revoke', 'revokeSession'],
    ['POST', '/me/addresses/save', 'address'], ['POST', '/me/addresses/primary', 'primary'],
    ['POST', '/me/addresses/remove', 'removeAddress'], ['POST', '/me/email', 'email'],
    ['POST', '/me/email/verify', 'verifyEmail'], ['POST', '/me/email/resend', 'resend']] as [$method, $path, $action])
  {
    $routes[] = ['method' => $method, 'path' => $path,
      'handler' => static fn (Request $request): Response => ProfileAndAddressController::create()->handle($request, $action)];
  }
  $routes[] = ['method' => 'GET', 'path' => '/api/staff/customer-deletions',
    'handler' => static fn (Request $request): Response => CustomerDeletionController::create()->handle($request)];
  $routes[] = ['method' => 'GET', 'path' => '/api/staff/audit',
    'handler' => static fn (Request $request): Response => AuditLogViewerController::create()->handle($request)];
  $routes[] = ['method' => 'GET', 'path' => '/api/staff/audit/entry',
    'handler' => static fn (Request $request): Response => AuditLogViewerController::create()->handle($request, true)];
  $routes[] = ['method' => 'POST', 'path' => '/api/staff/customer-deletions/anonymize',
    'handler' => static fn (Request $request): Response => CustomerDeletionController::create()->handle($request, true)];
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
      'handler' => static fn (Request $request): Response =>
        \RylvaGreen\Http\Controllers\Staff\CustomerAdminController::create()->handle($request, $action)];
  }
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
      'handler' => static fn (Request $request): Response => StaffUserManagementController::create()->handle($request, $action)];
  }
  $authRoutes = [
    ['GET', '/auth/config', 'config', 'PELANGGAN'],
    ['GET', '/auth/session', 'session', 'PELANGGAN'],
    ['POST', '/auth/register', 'register', 'PELANGGAN'],
    ['POST', '/auth/login', 'login', 'PELANGGAN'],
    ['POST', '/auth/logout', 'logout', 'PELANGGAN'],
    ['POST', '/auth/verify-email', 'verify', 'PELANGGAN'],
    ['POST', '/auth/resend-code', 'resend', 'PELANGGAN'],
    ['POST', '/auth/request-verification', 'request-verification', 'PELANGGAN'],
    ['POST', '/auth/forgot-password', 'forgot', 'PELANGGAN'],
    ['POST', '/auth/reset-context', 'reset-context', 'PELANGGAN'],
    ['POST', '/auth/reset-password', 'reset', 'PELANGGAN'],
    ['GET', '/staff/auth/config', 'config', 'STAF'],
    ['GET', '/staff/auth/session', 'session', 'STAF'],
    ['POST', '/staff/auth/login', 'login', 'STAF'],
    ['POST', '/staff/auth/mfa', 'mfa', 'STAF'],
    ['POST', '/staff/auth/recovery-code', 'recovery-code', 'STAF'],
    ['POST', '/staff/auth/recovery-request', 'recovery-request', 'STAF'],
    ['POST', '/staff/auth/lost-access-code', 'lost-access-code', 'STAF'],
    ['POST', '/staff/auth/lost-access-request', 'lost-access-request', 'STAF'],
    ['POST', '/staff/auth/logout', 'logout', 'STAF'],
    ['POST', '/staff/auth/invite', 'invite', 'STAF'],
    ['POST', '/staff/auth/enrollment-begin', 'enrollment-begin', 'STAF'],
    ['POST', '/staff/auth/enrollment-complete', 'enrollment-complete', 'STAF'],
  ];
  foreach ($authRoutes as [$method, $path, $action, $channel])
  {
    $routes[] = ['method' => $method, 'path' => $path,
      'handler' => static fn (Request $request): Response => AuthControllerFactory::create()->handle($request, $action, $channel)];
  }
}
return $routes;
