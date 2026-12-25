<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Payments\Services\MidtransRefundService;
use RylvaGreen\Http\Controllers\Customer\CheckoutController;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;

if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
try
{
  AppConfig::boot(getenv('RYLVA_ENV_FILE') ?: $root . '/config/.env');
  date_default_timezone_set('UTC');
  $gateway = CheckoutController::paymentGateway() ?? CheckoutController::sandboxGateway();
  if (!AppConfig::boolean('BACKEND_ENABLED') || $gateway === null)
  {
    throw new RuntimeException('Gateway pembayaran tidak aktif.');
  }
  $checked = (new MidtransRefundService(DatabaseConnection::get(), $gateway))->poll(null, 8);
  echo json_encode(['refundsChecked' => $checked], JSON_THROW_ON_ERROR) . PHP_EOL;
}
catch (Throwable $error)
{
  fwrite(STDERR, 'REFUND_RETRY_FAILED ' . get_class($error) . PHP_EOL);
  exit(1);
}
