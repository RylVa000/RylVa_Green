<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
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
  $gateway = ($sandboxOnly ?? false) ? CheckoutController::sandboxGateway() : CheckoutController::paymentGateway();
  if (!AppConfig::boolean('BACKEND_ENABLED') || $gateway === null)
  {
    throw new RuntimeException('Midtrans polling is disabled.');
  }
  $connection = DatabaseConnection::get();
  $result = (new PaymentConfirmationAlgorithm($connection, $gateway))->reconcile(4);
  $result['refundsChecked'] = (new MidtransRefundService($connection, $gateway))->poll(null, 4);
  echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
  exit($result['errors'] === 0 ? 0 : 1);
}
catch (Throwable)
{
  fwrite(STDERR, "Pemeriksaan pembayaran Midtrans belum tersedia. Periksa konfigurasi.\n");
  exit(1);
}
