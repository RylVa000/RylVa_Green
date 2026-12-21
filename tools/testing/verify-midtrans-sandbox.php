<?php
declare(strict_types=1);

use RylvaGreen\Infrastructure\Integration\IntegrationFailure;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;
use RylvaGreen\Http\Controllers\Customer\CheckoutController;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$checks = [];
$check = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$rejects = static function (callable $operation, string $code, string $message) use ($check): void
{
  try
  {
    $operation();
  }
  catch (IntegrationFailure $error)
  {
    $check($error->errorCode === $code, $message);
    return;
  }
  throw new RuntimeException($message);
};
$settings = ['enabled' => true, 'provider' => 'midtrans', 'mode' => 'sandbox', 'merchantId' => 'synthetic-merchant',
  'serverKey' => 'SYNTHETIC-SERVER-NOT-A-REAL-KEY', 'signatureSecretKey' => 'SYNTHETIC-SIGNATURE-NOT-A-REAL-KEY'];
$rejects(static fn () => new VendorPaymentGatewayAdapter([...$settings, 'enabled' => false]), 'UNAVAILABLE', 'Disabled sandbox settings cannot make a provider request');
$rejects(static fn () => new VendorPaymentGatewayAdapter([...$settings, 'mode' => 'production']), 'UNAVAILABLE', 'Production mode is rejected before any network activity');
$request = ['idempotencyKey' => 'sandbox-attempt-one', 'orderReference' => 'RV-TEST-001', 'amountRupiah' => 125000,
  'currency' => 'IDR', 'method' => 'QRIS', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600)];
$reference = $request['orderReference'] . '-' . substr(hash('sha256', $request['idempotencyKey']), 0, 16);
$provider = ['order_id' => $reference, 'transaction_id' => 'synthetic-transaction', 'status_code' => '200',
  'merchant_id' => 'synthetic-merchant', 'transaction_status' => 'pending', 'payment_type' => 'qris',
  'gross_amount' => '125000.00', 'currency' => 'IDR', 'transaction_time' => '2026-11-23 15:30:00'];
$calls = [];
$mode = 'normal';
$transport = static function (string $method, string $url, ?array $body) use (&$provider, &$calls, &$mode): array
{
  $calls[] = ['method' => $method, 'url' => $url, 'body' => $body];
  if ($mode === 'timeout')
  {
    throw new IntegrationFailure('TIMEOUT', 'Synthetic timeout; no network request.', true);
  }
  if ($mode === 'malformed')
  {
    return ['status' => 502, 'body' => 'synthetic invalid response'];
  }
  if ($mode === 'rate-limit')
  {
    return ['status' => 429, 'body' => ['status_code' => '429'], 'retryAfterSeconds' => 17];
  }
  if (str_ends_with($url, '/status'))
  {
    return ['status' => 200, 'body' => $provider];
  }
  if (str_ends_with($url, '/refund'))
  {
    if ($mode === 'refund-funds')
    {
      return ['status' => 200, 'body' => ['status_code' => '414', 'status_message' => 'Merchant has insufficient funds']];
    }
    return ['status' => 200, 'body' => ['status_code' => '200', 'refund_key' => $body['refund_key']]];
  }
  if (str_ends_with($url, '/expire'))
  {
    $provider['status_code'] = '407';
    $provider['transaction_status'] = 'expire';
    return ['status' => 200, 'body' => $provider];
  }
  if (str_ends_with($url, '/cancel'))
  {
    return ['status' => 200, 'body' => ['canceled_at' => '2026-11-23T08:30:00.000Z']];
  }
  if ($mode === 'duplicate')
  {
    return ['status' => 406, 'body' => ['status_code' => '406']];
  }
  return ['status' => 201, 'body' => ['token' => 'synthetic-snap-token',
    'redirect_url' => $mode === 'unsafe-url' ? 'https://example.invalid/payment'
      : 'https://app.sandbox.midtrans.com/snap/v2/vtweb/synthetic-token']];
};
$adapter = new VendorPaymentGatewayAdapter($settings, $transport);
$created = $adapter->createPayment($request);
$before = count($calls);
$check($adapter->createPayment($request) === $created && count($calls) === $before,
  'A confirmed repeated payment intent returns the same result without another provider request');
$rejects(static fn () => $adapter->createPayment([...$request, 'amountRupiah' => 125001]), 'IDEMPOTENCY_CONFLICT',
  'A payment key cannot be reused with a different amount');
$check($created['providerReference'] === $reference && $created['isSimulation'] && $created['environment'] === 'sandbox',
  'Creation uses a stable attempt reference and explicit sandbox labels');
$sent = $calls[0]['body'];
$expiry = (new DateTimeImmutable($sent['expiry']['start_time']))->modify('+' . $sent['expiry']['duration'] . ' minutes');
$check($expiry->getTimestamp() === strtotime($request['expiresAt']), 'The configured expiry never extends the caller deadline');
$check($sent['page_expiry']['duration'] === $sent['expiry']['duration'], 'The Snap page has a bounded lifetime as well as the payment channel');
$check($sent['enabled_payments'] === ['other_qris'], 'QRIS uses the documented Snap channel instead of an e-wallet alias');
$paymentTypes = [
  'E_WALLET' => ['gopay', 'gopay'],
  'TRANSFER_BANK' => ['echannel', 'echannel'],
  'VIRTUAL_ACCOUNT' => ['bca_va', 'bank_transfer'],
  'KARTU_KREDIT_DEBIT' => ['credit_card', 'credit_card'],
];
foreach ($paymentTypes as $method => [$channel, $type])
{
  $other = $adapter->createPayment([...$request, 'idempotencyKey' => 'sandbox-' . $method, 'method' => $method]);
  $payload = end($calls)['body'];
  $check(in_array($channel, $payload['enabled_payments'], true), 'Snap forwards the selected payment group ' . $method);
  $previous = $provider;
  $provider['order_id'] = $other['providerReference'];
  $provider['payment_type'] = $type;
  $check($adapter->getStatus($other['providerReference'])['method'] === $method,
    'Provider status is normalized to the same selected payment group ' . $method);
  $provider = $previous;
}
$check(($payload['credit_card']['secure'] ?? false) === true, 'Card checkout requires 3-D Secure');
foreach (['VIRTUAL_ACCOUNT' => 'bni_va', 'E_WALLET' => 'dana'] as $method => $channel)
{
  $specific = [...$request, 'idempotencyKey' => 'sandbox-specific-' . $channel, 'method' => $method, 'provider' => $channel];
  $adapter->createPayment($specific);
  $check(end($calls)['body']['enabled_payments'] === [$channel], 'Snap uses only the selected channel.');
  $rejects(static fn () => $adapter->createPayment([...$specific, 'provider' => 'credit_card']),
    'INVALID_REQUEST', 'A provider cannot bypass its payment category.');
}
$check(VendorPaymentGatewayAdapter::matchesPaymentMethod('E_WALLET', 'QRIS')
  && !VendorPaymentGatewayAdapter::matchesPaymentMethod('QRIS', 'E_WALLET')
  && !VendorPaymentGatewayAdapter::matchesPaymentMethod('VIRTUAL_ACCOUNT', 'QRIS'),
  'Only wallet checkout accepts a QRIS scan as its alternative reported payment method');
$check($adapter->getStatus($reference)['status'] === 'MENUNGGU', 'Pending API state remains unpaid');
$provider['transaction_status'] = 'capture';
$provider['fraud_status'] = 'challenge';
$check($adapter->getStatus($reference)['status'] !== 'BERHASIL', 'A fraud challenge is never treated as a successful payment');
$provider['transaction_status'] = 'settlement';
$check($adapter->getStatus($reference)['status'] === 'BERHASIL', 'Settlement is normalized from authenticated API state');
$refund = $adapter->requestRefund(['idempotencyKey' => 'refund-one', 'providerReference' => $reference,
  'amountRupiah' => 50000, 'currency' => 'IDR', 'reason' => 'Synthetic contract verification']);
$check($refund['status'] === 'DIPROSES', 'A refund request does not claim that funds have already arrived');
$before = count($calls);
$check($adapter->requestRefund(['idempotencyKey' => 'refund-one', 'providerReference' => $reference,
  'amountRupiah' => 50000, 'currency' => 'IDR', 'reason' => 'Synthetic contract verification']) === $refund
  && count($calls) === $before, 'A confirmed refund intent is not submitted twice');
$rejects(static fn () => $adapter->requestRefund(['idempotencyKey' => 'refund-over', 'providerReference' => $reference,
  'amountRupiah' => 125001, 'reason' => 'Synthetic rejection']), 'REFUND_REJECTED', 'Refunds larger than the paid amount are rejected');
$mode = 'refund-funds';
$rejects(static fn () => $adapter->requestRefund(['idempotencyKey' => 'refund-funds', 'providerReference' => $reference,
  'amountRupiah' => 50000, 'currency' => 'IDR', 'reason' => 'Synthetic insufficient funds verification']),
  'REFUND_INSUFFICIENT_FUNDS', 'Midtrans HTTP 200 with provider code 414 and insufficient funds is not a successful refund');
$mode = 'normal';
$event = ['order_id' => $reference, 'transaction_id' => 'synthetic-transaction', 'status_code' => '200',
  'gross_amount' => '125000.00', 'transaction_status' => 'settlement'];
$sign = static fn (array $event, string $key): string => hash('sha512', $event['order_id'] . $event['status_code'] . $event['gross_amount'] . $key);
$event['signature_key'] = $sign($event, $settings['signatureSecretKey']);
$provider['transaction_status'] = 'pending';
$verified = $adapter->verifyWebhook(json_encode($event, JSON_THROW_ON_ERROR), []);
$check($verified['status'] === 'MENUNGGU', 'Unsigned status fields in a signed webhook cannot override authoritative API state');
$check($adapter->verifyWebhook(json_encode($event, JSON_THROW_ON_ERROR), [])['eventId'] === $verified['eventId'],
  'Repeated notifications produce the same canonical event identity');
$provider['merchant_id'] = 'different-merchant';
$rejects(static fn () => $adapter->getStatus($reference), 'INVALID_WEBHOOK', 'A response belonging to another merchant cannot be accepted');
$provider['merchant_id'] = 'synthetic-merchant';
$provider['transaction_status'] = 'partial_refund';
$provider['refund_amount'] = '50000.00';
$partial = $adapter->verifyWebhook(json_encode($event, JSON_THROW_ON_ERROR), []);
$check($partial['eventType'] === 'refund.updated' && $partial['refundedAmountRupiah'] === 50000,
  'Refund updates are separated from ordinary payment confirmation');
$provider['refund_amount'] = '75000.00';
$check($adapter->verifyWebhook(json_encode($event, JSON_THROW_ON_ERROR), [])['eventId'] !== $partial['eventId'],
  'Distinct cumulative partial refunds receive distinct canonical event identities');
$provider['refund_amount'] = '125001.00';
$rejects(static fn () => $adapter->getStatus($reference), 'INVALID_WEBHOOK', 'An impossible provider refund total cannot enter the contract');
unset($provider['refund_amount']);
$rejects(static fn () => $adapter->getStatus($reference), 'UNAVAILABLE', 'An unconfirmed refund total requires reconciliation instead of a guessed result');
$provider['transaction_status'] = 'pending';
$bad = [...$event, 'signature_key' => $sign($event, $settings['serverKey'])];
$before = count($calls);
$rejects(static fn () => $adapter->verifyWebhook(json_encode($bad, JSON_THROW_ON_ERROR), []), 'INVALID_SIGNATURE',
  'A Server Key cannot replace the separate Signature Secret Key');
$check(count($calls) === $before, 'Invalid signatures are rejected without a provider call');
$decimal = [...$event, 'gross_amount' => '125000.50'];
$decimal['signature_key'] = $sign($decimal, $settings['signatureSecretKey']);
$rejects(static fn () => $adapter->verifyWebhook(json_encode($decimal, JSON_THROW_ON_ERROR), []), 'INVALID_WEBHOOK',
  'Fractional rupiah values are rejected even when the notification signature matches');
$rejects(static fn () => $adapter->getStatus('../outside'), 'INVALID_REQUEST', 'Untrusted transaction references cannot alter the API path');
$rejects(static fn () => $adapter->createPayment([...$request, 'currency' => 'USD']), 'INVALID_REQUEST', 'Foreign currency cannot enter the IDR contract');
$rejects(static fn () => $adapter->createPayment([...$request, 'amountRupiah' => 125000.5]), 'INVALID_REQUEST', 'Request amounts must be integer rupiah');
$mode = 'unsafe-url';
$rejects(static fn () => $adapter->createPayment([...$request, 'idempotencyKey' => 'unsafe-url-attempt']), 'UNAVAILABLE', 'Payment redirects outside the sandbox host are rejected');
$mode = 'duplicate';
$rejects(static fn () => $adapter->createPayment([...$request, 'idempotencyKey' => 'duplicate-attempt']), 'IDEMPOTENCY_CONFLICT', 'Duplicate attempt responses require reconciliation');
$mode = 'malformed';
$rejects(static fn () => $adapter->getStatus($reference), 'UNAVAILABLE', 'Malformed provider errors do not leak response bodies or raise PHP warnings');
$mode = 'rate-limit';
try
{
  $adapter->getStatus($reference);
}
catch (IntegrationFailure $error)
{
  $check($error->errorCode === 'RATE_LIMITED' && $error->retryAfterSeconds === 17, 'Provider retry delays are retained when supplied');
}
$mode = 'timeout';
$before = count($calls);
$rejects(static fn () => $adapter->createPayment([...$request, 'idempotencyKey' => 'timeout-attempt']), 'TIMEOUT', 'Unconfirmed provider writes remain uncertain instead of successful');
$check(count($calls) === $before + 1, 'A timed-out creation is never retried automatically');
$mode = 'normal';
$adapter->expirePayment($reference);
$check($adapter->getStatus($reference)['status'] === 'KEDALUWARSA', 'A pending reference can be expired and then verified through status');
$check($adapter->cancelSnapPage('9e28cad6-ebf4-4a76-891f-27f972bcd6ff'), 'A Snap page cancellation requires a provider confirmation timestamp');
$rejects(static fn () => $adapter->cancelSnapPage('../outside'), 'INVALID_REQUEST', 'An invalid Snap session identifier is rejected before an API call');
$check(array_reduce($calls, static fn (bool $safe, array $call): bool => $safe
  && in_array(parse_url($call['url'], PHP_URL_HOST), ['app.sandbox.midtrans.com', 'api.sandbox.midtrans.com'], true), true),
  'Every configured request targets a fixed Midtrans sandbox host');
foreach ([
  'APP_ENV' => 'staging', 'APP_BASE_URL' => 'https://orders-uat.example.test', 'DB_NAME' => 'rylva_green_order_uat',
  'PAYMENT_ENABLED' => 'true', 'PAYMENT_MODE' => 'sandbox', 'RYLVA_MIDTRANS_SANDBOX' => 'true',
  'RYLVA_ORDER_UAT_HOST' => 'orders-uat.example.test', 'RYLVA_ORDER_UAT_DB_NAME' => 'rylva_green_order_uat',
] as $name => $value)
{
  putenv($name . '=' . $value);
}
$check(CheckoutController::available() && CheckoutController::stagingSandboxAvailable(), 'Explicit HTTPS staging and UAT database enable the sandbox gate');
putenv('DB_NAME=rylva_green_ordinary');
$check(!CheckoutController::available(), 'The staging gate rejects a database that does not match the UAT configuration');
putenv('DB_NAME=rylva_green_order_uat');
putenv('APP_BASE_URL=https://different.example.test');
$check(!CheckoutController::available(), 'The staging gate rejects an unconfigured host');
putenv('APP_BASE_URL=https://orders-uat.example.test');
putenv('APP_ENV=production');
$check(!CheckoutController::available(), 'The production environment cannot enable the test order workflow');
foreach ([
  'BACKEND_ENABLED' => 'true', 'PAYMENT_MODE' => 'production', 'PAYMENT_PROVIDER' => 'midtrans', 'GOOGLE_ENABLED' => 'false',
  'PAYMENT_CLIENT_KEY' => 'Mid-client-fixture-only', 'PAYMENT_SERVER_KEY' => 'Mid-server-fixture-only',
  'PAYMENT_MERCHANT_ID' => 'fixture-midtrans', 'PAYMENT_WEBHOOK_SECRET' => 'fixture-signature',
] as $name => $value)
{
  putenv($name . '=' . $value);
}
if (function_exists('curl_init'))
{
  $check(CheckoutController::available() && CheckoutController::paymentGateway()?->mode() === 'production'
    && CheckoutController::sandboxGateway() === null, 'The production gateway uses production credentials and excludes Sandbox');
}
putenv('PAYMENT_SERVER_KEY=SB-Mid-server-fixture');
$check(!CheckoutController::available(), 'A Sandbox key cannot enable production checkout');
putenv('PAYMENT_SERVER_KEY=Mid-server-fixture-only');
putenv('APP_ENV=staging');
$check(CheckoutController::paymentGateway() === null, 'Staging cannot select production endpoints');
$report = ['passed' => true, 'count' => count($checks), 'checks' => $checks,
  'networkRequestsMade' => 0, 'providerCredentialsValidated' => false, 'productionEnabled' => false];
file_put_contents($root . '/storage/reports/midtrans-sandbox-contract.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks), 'networkRequestsMade' => 0], JSON_THROW_ON_ERROR) . "\n";
