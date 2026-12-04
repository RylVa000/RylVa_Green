<?php
declare(strict_types=1);

use RylvaGreen\Infrastructure\Integration\IntegrationFailure;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;

if (PHP_SAPI !== 'cli' || !in_array('--sandbox', $argv, true))
{
  fwrite(STDERR, "Use this CLI checker with --sandbox. Production is never supported.\n");
  exit(1);
}
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$report = ['checkedAt' => gmdate(DATE_ATOM), 'environment' => 'sandbox', 'passed' => false,
  'networkOperationsAttempted' => 0, 'serverKeyAccepted' => false, 'snapSessionCreated' => false,
  'signatureKeyValidated' => false, 'clientKeyValidated' => false, 'moneyMoved' => false,
  'applicationEnabledChanged' => false, 'productionContacted' => false];
try
{
  $source = file_get_contents($root . '/config/integrations.local.json');
  $configuration = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $source), true, 32, JSON_THROW_ON_ERROR);
  $settings = $configuration['payment'] ?? [];
  if (($settings['mode'] ?? '') !== 'sandbox' || ($settings['provider'] ?? '') !== 'midtrans')
  {
    throw new RuntimeException('Select Midtrans sandbox before running this checker.');
  }
  // Enable only this isolated CLI instance. Never rewrite the owner's configuration file.
  $adapter = new VendorPaymentGatewayAdapter([...$settings, 'enabled' => true]);
  $checkReference = 'RV-CHECK-' . gmdate('ymdHis') . '-' . bin2hex(random_bytes(8));
  $report['networkOperationsAttempted']++;
  try
  {
    $adapter->getStatus($checkReference);
    throw new RuntimeException('Unexpected existing test reference. Retry with a fresh checker run.');
  }
  catch (IntegrationFailure $error)
  {
    if ($error->errorCode !== 'NOT_FOUND')
    {
      throw $error;
    }
    $report['serverKeyAccepted'] = true;
    $report['readOnlyResult'] = 'Authenticated API returned the expected not-found result for a new test reference.';
  }
  if (in_array('--create-session', $argv, true))
  {
    $id = gmdate('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $request = ['orderReference' => 'RV-UAT-' . gmdate('ymdHis') . '-' . bin2hex(random_bytes(4)),
      'idempotencyKey' => bin2hex(random_bytes(16)), 'amountRupiah' => 1000,
      'currency' => 'IDR', 'method' => 'QRIS', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900)];
    $intentPath = $root . '/storage/cache/midtrans-sandbox-intent-' . $id . '.json';
    file_put_contents($intentPath, json_encode($request, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    $report['networkOperationsAttempted']++;
    $result = $adapter->createPayment($request);
    $report['snapSessionCreated'] = $result['provider'] === 'midtrans' && $result['isSimulation'] === true
      && parse_url($result['paymentUrl'], PHP_URL_HOST) === 'app.sandbox.midtrans.com';
    $report['testAmountRupiah'] = 1000;
    $report['customerDataSubmitted'] = false;
    $report['providerReference'] = $result['providerReference'];
    // Tokens and checkout URLs stay in memory and are deliberately absent from the report.
  }
  $report['passed'] = $report['serverKeyAccepted']
    && (!in_array('--create-session', $argv, true) || $report['snapSessionCreated']);
}
catch (IntegrationFailure $error)
{
  $report['failure'] = ['code' => $error->errorCode, 'providerHttpStatus' => $error->providerHttpStatus,
    'retryable' => $error->retryable];
}
catch (Throwable)
{
  $report['failure'] = ['code' => 'CHECK_CONFIGURATION_OR_RUNTIME'];
}
file_put_contents($root . '/storage/reports/midtrans-sandbox-live.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
exit($report['passed'] ? 0 : 1);
