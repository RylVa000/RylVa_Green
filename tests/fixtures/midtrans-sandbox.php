<?php
declare(strict_types=1);

use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;

function checkoutFixtureGateway(string $directory, string $mode = 'sandbox'): VendorPaymentGatewayAdapter
{
  $production = $mode === 'production';
  $domain = $production ? 'midtrans.com' : 'sandbox.midtrans.com';
  return new VendorPaymentGatewayAdapter([
    'provider' => 'midtrans', 'mode' => $mode, 'enabled' => true,
    'serverKey' => $production ? 'Mid-server-fixture-only' : 'fixture-checkout-server',
    'signatureSecretKey' => 'fixture-checkout-signature',
    'merchantId' => 'fixture-checkout', 'clientKey' => $production ? 'Mid-client-fixture-only' : 'fixture-checkout-client',
  ], static function (string $method, string $url, ?array $payload) use ($directory, $domain): array
  {
    if (!in_array(parse_url($url, PHP_URL_HOST), ['app.' . $domain, 'api.' . $domain], true))
    {
      throw new RuntimeException('Midtrans fixture reached the wrong environment.');
    }
    if ($method === 'POST' && str_ends_with($url, '/snap/v1/transactions'))
    {
      $reference = $payload['transaction_details']['order_id'];
      $file = $directory . '/provider-' . $reference . '.json';
      if (is_file($file))
      {
        return ['status' => 406, 'body' => ['status_code' => '406']];
      }
      $type = match ($payload['enabled_payments'][0] ?? '')
      {
        'credit_card' => 'credit_card',
        'echannel' => 'echannel',
        'bca_va' => 'bank_transfer',
        default => 'qris',
      };
      file_put_contents($file, json_encode([
        'order_id' => $reference, 'transaction_id' => 'fixture-' . $reference,
        'gross_amount' => $payload['transaction_details']['gross_amount'] . '.00',
        'currency' => 'IDR', 'payment_type' => $type, 'merchant_id' => 'fixture-checkout',
        'status_code' => '201', 'transaction_status' => 'pending',
        'transaction_time' => gmdate('Y-m-d H:i:s', time() + 7 * 3600),
      ], JSON_THROW_ON_ERROR));
      return ['status' => 201, 'body' => [
        'token' => 'fixture-' . $reference, 'redirect_url' => 'https://app.' . $domain . '/snap/v4/redirection/' . urlencode($reference)
      ]];
    }
    if ($method === 'GET' && preg_match('~/v2/([A-Za-z0-9-]+)/status$~D', $url, $parts))
    {
      $file = $directory . '/provider-' . $parts[1] . '.json';
      if (is_file($file))
      {
        $state = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        if (isset($state['fixture_status_http']))
        {
          return ['status' => (int) $state['fixture_status_http'], 'body' => ['status_code' => (string) $state['fixture_status_http']]];
        }
        return ['status' => 200, 'body' => $state];
      }
    }
    if ($method === 'POST' && preg_match('~/v2/([A-Za-z0-9-]+)/(cancel|refund)$~D', $url, $parts))
    {
      $file = $directory . '/provider-' . $parts[1] . '.json';
      $state = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
      if ($parts[2] === 'cancel' && $state['transaction_status'] === 'pending')
      {
        if ($state['fixture_cancel_unavailable'] ?? false)
        {
          return ['status' => 503, 'body' => ['status_code' => '503']];
        }
        $state['transaction_status'] = 'cancel';
        $state['status_code'] = '200';
        file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR));
        return ['status' => 200, 'body' => ['status_code' => '200']];
      }
      if ($parts[2] === 'refund' && in_array($state['transaction_status'], ['settlement', 'refund', 'partial_refund'], true))
      {
        $key = $payload['refund_key'];
        $state['fixture_refund_posts'] = ($state['fixture_refund_posts'] ?? 0) + 1;
        $existing = array_column($state['refunds'] ?? [], null, 'refund_key');
        if (!isset($existing[$key]))
        {
          $state['refunds'][] = ['refund_key' => $key, 'refund_amount' => $payload['amount'] . '.00'];
        }
        $cumulative = (int) array_sum(array_column($state['refunds'], 'refund_amount'));
        $state['refund_amount'] = $cumulative . '.00';
        $state['transaction_status'] = $cumulative === (int) $state['gross_amount'] ? 'refund' : 'partial_refund';
        file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR));
        return ['status' => 200, 'body' => ['status_code' => '200', 'refund_key' => $key]];
      }
    }
    return ['status' => 404, 'body' => ['status_code' => '404']];
  });
}
