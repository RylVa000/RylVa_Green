<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Payment;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RylvaGreen\Infrastructure\Integration\ContractPayload;
use RylvaGreen\Infrastructure\Integration\IntegrationFailure;

final class VendorPaymentGatewayAdapter implements PaymentGatewayInterface
{
  public const SANDBOX_PROVIDER = 'MIDTRANS_SANDBOX';
  public const PRODUCTION_PROVIDER = 'MIDTRANS_PRODUCTION';

  private readonly ?Closure $transport;
  private array $intents = [];

  public function __construct(private readonly array $settings, ?callable $transport = null)
  {
    if (($settings['enabled'] ?? false) !== true || ($settings['provider'] ?? '') !== 'midtrans'
      || !in_array($settings['mode'] ?? '', ['sandbox', 'production'], true))
    {
      throw new IntegrationFailure('UNAVAILABLE', 'Midtrans is not enabled for this environment.');
    }
    foreach (['serverKey', 'signatureSecretKey', 'merchantId'] as $field)
    {
      ContractPayload::text($settings, $field);
    }
    if ($this->mode() === 'production' && (!str_starts_with($settings['serverKey'], 'Mid-server-')
      || !str_starts_with($settings['clientKey'] ?? '', 'Mid-client-')
      || str_starts_with($settings['signatureSecretKey'], 'SB-Mid-')))
    {
      throw new IntegrationFailure('UNAVAILABLE', 'Midtrans production credentials do not match the environment.');
    }
    $this->transport = $transport === null ? null : Closure::fromCallable($transport);
  }

  public function mode(): string
  {
    return $this->settings['mode'];
  }

  public function providerName(): string
  {
    return self::providerForMode($this->mode());
  }

  public static function providerForMode(string $mode): string
  {
    return $mode === 'production' ? self::PRODUCTION_PROVIDER : self::SANDBOX_PROVIDER;
  }

  public static function matchesPaymentMethod(string $expected, string $reported): bool
  {
    // Snap can report an e-wallet payment made by scanning as QRIS on the same transaction reference.
    return $expected === $reported || ($expected === 'E_WALLET' && $reported === 'QRIS');
  }

  private static function host(string $mode, string $subdomain): string
  {
    return $subdomain . ($mode === 'production' ? '.midtrans.com' : '.sandbox.midtrans.com');
  }

  public static function validPaymentUrl(string $url, string $mode): bool
  {
    $parts = parse_url($url);
    return is_array($parts) && !preg_match('/[\s\\\\]/', $url) && ($parts['scheme'] ?? '') === 'https'
      && ($parts['host'] ?? '') === self::host($mode, 'app') && str_starts_with($parts['path'] ?? '', '/snap/')
      && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port']) && !isset($parts['fragment']);
  }

  private function context(): array
  {
    return ['provider' => 'midtrans', 'environment' => $this->mode(), 'isSimulation' => $this->mode() === 'sandbox'];
  }

  public function createPayment(array $request): array
  {
    $key = ContractPayload::text($request, 'idempotencyKey');
    $order = ContractPayload::text($request, 'orderReference');
    $amount = ContractPayload::positiveInteger($request, 'amountRupiah');
    $method = ContractPayload::choice($request, 'method',
      ['QRIS', 'E_WALLET', 'TRANSFER_BANK', 'VIRTUAL_ACCOUNT', 'KARTU_KREDIT_DEBIT']);
    $this->requireRupiah($request);
    if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $order))
    {
      throw new IntegrationFailure('INVALID_REQUEST', 'Use a safe order reference of at most 32 characters.');
    }
    $expires = ContractPayload::utcTimestamp($request, 'expiresAt');
    $remaining = $expires->getTimestamp() - time();
    if ($remaining < 300 || $remaining > 7 * 86400)
    {
      throw new IntegrationFailure('INVALID_REQUEST', 'Midtrans payment expiry must be between five minutes and seven days.');
    }
    $minutes = (int) ceil($remaining / 60);
    $start = $expires->modify('-' . $minutes . ' minutes')->setTimezone(new DateTimeZone('Asia/Jakarta'));
    $reference = self::reference($order, $key);
    $channels = self::channelsForMethod($method);
    $provider = $request['provider'] ?? null;
    if ($provider !== null)
    {
      if (!in_array($provider, $channels, true))
      {
        throw new IntegrationFailure('INVALID_REQUEST', 'Payment channel is not valid for the selected method.');
      }
      $channels = [$provider];
    }
    $fingerprint = hash('sha256', json_encode([$order, $amount, $method, $request['expiresAt'], 'IDR', $provider], JSON_THROW_ON_ERROR));
    return $this->idempotent('payment', $key, $fingerprint, function () use ($reference, $amount, $channels, $start, $minutes, $order, $method, $request): array
    {
      $result = $this->request('POST', 'snap', '/snap/v1/transactions', [
        'transaction_details' => ['order_id' => $reference, 'gross_amount' => $amount],
        'enabled_payments' => $channels,
        ...($method === 'KARTU_KREDIT_DEBIT' ? ['credit_card' => ['secure' => true]] : []),
        'expiry' => ['start_time' => $start->format('Y-m-d H:i:s O'), 'duration' => $minutes, 'unit' => 'minute'],
        'page_expiry' => ['duration' => $minutes, 'unit' => 'minute'],
        'custom_field1' => $order,
        'custom_field2' => $method,
      ]);
      $token = ContractPayload::text($result, 'token');
      $url = ContractPayload::text($result, 'redirect_url');
      if (!self::validPaymentUrl($url, $this->mode()))
      {
        throw new IntegrationFailure('UNAVAILABLE', 'The Midtrans payment page response is not valid.');
      }
      return [...$this->context(),
        'providerReference' => $reference, 'orderReference' => $order, 'amountRupiah' => $amount,
        'currency' => 'IDR', 'method' => $method, 'status' => 'MENUNGGU', 'expiresAt' => $request['expiresAt'],
        'paymentUrl' => $url, 'snapToken' => $token];
    });
  }

  public static function channelsForMethod(string $method): array
  {
    return match ($method)
    {
      'QRIS' => ['other_qris'],
      'E_WALLET' => ['gopay', 'shopeepay', 'ovo', 'dana'],
      'TRANSFER_BANK' => ['echannel'],
      'VIRTUAL_ACCOUNT' => ['bca_va', 'bni_va', 'bri_va', 'permata_va', 'cimb_va', 'danamon_va', 'bsi_va'],
      'KARTU_KREDIT_DEBIT' => ['credit_card'],
      default => [],
    };
  }

  public function clientKey(): ?string
  {
    $key = $this->settings['clientKey'] ?? null;
    return is_string($key) && $key !== '' ? $key : null;
  }

  public static function reference(string $orderNumber, string $key): string
  {
    return $orderNumber . '-' . substr(hash('sha256', $key), 0, 16);
  }

  public function getStatus(string $providerReference): array
  {
    $this->requireReference($providerReference);
    $result = $this->request('GET', 'core', '/v2/' . rawurlencode($providerReference) . '/status', null,
      ['200', '201', '202', '405', '406', '407']);
    return $this->normalize($result, $providerReference);
  }

  public function expirePayment(string $providerReference): void
  {
    $this->requireReference($providerReference);
    $this->request('POST', 'core', '/v2/' . rawurlencode($providerReference) . '/expire', null,
      ['200', '201', '202', '407']);
  }

  public function cancelPayment(string $providerReference): void
  {
    $this->requireReference($providerReference);
    $this->request('POST', 'core', '/v2/' . rawurlencode($providerReference) . '/cancel', null,
      ['200', '201', '202', '406']);
  }

  public function cancelSnapPage(string $token): bool
  {
    if (!preg_match('/^[A-Za-z0-9_-]{12,200}$/D', $token))
    {
      throw new IntegrationFailure('INVALID_REQUEST', 'The Snap session identifier is invalid.');
    }
    $result = $this->request('POST', 'snap', '/snap/v1/transactions/' . rawurlencode($token) . '/cancel');
    return is_string($result['canceled_at'] ?? null) && strtotime($result['canceled_at']) !== false;
  }

  public function requestRefund(array $request): array
  {
    $this->requireRupiah($request);
    $reference = ContractPayload::text($request, 'providerReference');
    $key = ContractPayload::text($request, 'idempotencyKey');
    $amount = ContractPayload::positiveInteger($request, 'amountRupiah');
    $reason = ContractPayload::text($request, 'reason');
    $fingerprint = hash('sha256', json_encode([$reference, $amount, $reason, 'IDR'], JSON_THROW_ON_ERROR));
    return $this->idempotent('refund', $key, $fingerprint, function () use ($reference, $key, $amount, $reason): array
    {
      $current = $this->getStatus($reference);
      $refundKey = self::refundKey($key);
      if (isset($current['refunds'][$refundKey]) && $current['refunds'][$refundKey]['amount'] === $amount)
      {
        return [...$this->context(),
          'refundReference' => $refundKey, 'providerReference' => $reference,
          'amountRupiah' => $amount, 'currency' => 'IDR', 'status' => 'DIPROSES'];
      }
      if (!in_array($current['providerStatus'], ['settlement', 'partial_refund'], true)
        || $amount > $current['amountRupiah'] - ($current['refundedAmountRupiah'] ?? 0))
      {
        throw new IntegrationFailure('REFUND_REJECTED', 'The payment status or refund amount does not allow this request.');
      }
      $result = $this->request('POST', 'core', '/v2/' . rawurlencode($reference) . '/refund', [
        'refund_key' => $refundKey, 'amount' => $amount, 'reason' => $reason,
      ]);
      $refundReference = $result['refund_chargeback_id'] ?? $result['refund_key'] ?? null;
      if ((!is_string($refundReference) && !is_int($refundReference)) || (string) $refundReference === '')
      {
        throw new IntegrationFailure('UNAVAILABLE', 'The refund response needs reconciliation before retrying.');
      }
      return [...$this->context(),
        'refundReference' => (string) $refundReference, 'providerReference' => $reference,
        'amountRupiah' => $amount, 'currency' => 'IDR', 'status' => 'DIPROSES'];
    });
  }

  public static function refundKey(string $key): string
  {
    return substr(hash('sha256', $key), 0, 32);
  }

  public function verifyWebhook(string $rawBody, array $headers): array
  {
    if (strlen($rawBody) > 65536)
    {
      throw new IntegrationFailure('INVALID_WEBHOOK', 'The notification is too large.');
    }
    try
    {
      $event = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException)
    {
      throw new IntegrationFailure('INVALID_WEBHOOK', 'The notification format is invalid.');
    }
    if (!is_array($event) || array_is_list($event))
    {
      throw new IntegrationFailure('INVALID_WEBHOOK', 'A notification object is required.');
    }
    foreach (['order_id', 'status_code', 'gross_amount', 'signature_key'] as $field)
    {
      if (!is_string($event[$field] ?? null) || strlen($event[$field]) > 200)
      {
        throw new IntegrationFailure('INVALID_WEBHOOK', 'Required notification fields are missing.');
      }
    }
    $signature = hash('sha512', $event['order_id'] . $event['status_code'] . $event['gross_amount'] . $this->settings['signatureSecretKey']);
    if (!hash_equals($signature, strtolower($event['signature_key'])))
    {
      throw new IntegrationFailure('INVALID_SIGNATURE', 'The notification signature is invalid.');
    }
    // Midtrans signs selected fields, not transaction_status. Always read authoritative API state.
    $current = $this->getStatus($event['order_id']);
    if ($current['amountRupiah'] !== $this->amount($event['gross_amount'])
      || (isset($event['transaction_id']) && $event['transaction_id'] !== $current['providerTransactionId']))
    {
      throw new IntegrationFailure('INVALID_WEBHOOK', 'The notification does not match the provider transaction.');
    }
    return [...$current, 'eventType' => $current['refundStatus'] === null ? 'payment.updated' : 'refund.updated',
      'eventId' => hash('sha256', json_encode([$current['providerTransactionId'], $current['status'],
        $current['providerStatus'], $current['amountRupiah'], $current['refundedAmountRupiah'], $current['refunds']], JSON_THROW_ON_ERROR)),
      'occurredAt' => $current['providerUpdatedAt']];
  }

  private function normalize(array $result, string $reference): array
  {
    if (($result['order_id'] ?? null) !== $reference || ($result['currency'] ?? null) !== 'IDR'
      || (isset($result['merchant_id']) && $result['merchant_id'] !== $this->settings['merchantId']))
    {
      throw new IntegrationFailure('INVALID_WEBHOOK', 'The provider transaction identity does not match.');
    }
    $status = match ($result['transaction_status'] ?? '')
    {
      'settlement', 'refund', 'partial_refund' => 'BERHASIL',
      'capture' => ($result['fraud_status'] ?? '') === 'accept' ? 'BERHASIL' : 'MENUNGGU',
      'pending', 'authorize' => 'MENUNGGU',
      'deny', 'failure' => 'GAGAL',
      'expire' => 'KEDALUWARSA',
      'cancel' => 'DIBATALKAN',
      default => throw new IntegrationFailure('INVALID_WEBHOOK', 'Unknown provider payment status.'),
    };
    $method = match ($result['payment_type'] ?? '')
    {
      'qris' => 'QRIS',
      'gopay', 'shopeepay', 'ovo', 'dana' => 'E_WALLET',
      'bank_transfer' => 'VIRTUAL_ACCOUNT',
      'echannel' => 'TRANSFER_BANK',
      'credit_card' => 'KARTU_KREDIT_DEBIT',
      default => throw new IntegrationFailure('INVALID_WEBHOOK', 'Unsupported provider payment method.'),
    };
    $refunded = in_array($result['transaction_status'], ['refund', 'partial_refund'], true);
    if ($refunded && !isset($result['refund_amount']))
    {
      throw new IntegrationFailure('UNAVAILABLE', 'Refund totals need reconciliation before the notification can be processed.');
    }
    $amount = $this->amount($result['gross_amount'] ?? null);
    $refundedAmount = $refunded ? $this->amount($result['refund_amount']) : null;
    if ($refundedAmount !== null && $refundedAmount > $amount)
    {
      throw new IntegrationFailure('INVALID_WEBHOOK', 'Refund totals exceed the original payment amount.');
    }
    $refunds = [];
    foreach ($refunded && is_array($result['refunds'] ?? null) ? $result['refunds'] : [] as $refund)
    {
      $key = $refund['refund_key'] ?? null;
      if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $key))
      {
        continue;
      }
      $confirmedAt = $refund['bank_confirmed_at'] ?? null;
      $refunds[$key] = ['amount' => $this->amount($refund['refund_amount'] ?? null),
        'confirmedAt' => $confirmedAt === null || $confirmedAt === '' ? null : $this->timestamp($confirmedAt)];
    }
    ksort($refunds);
    return [...$this->context(),
      'providerReference' => $reference, 'providerTransactionId' => ContractPayload::text($result, 'transaction_id'),
      'orderReference' => substr($reference, 0, -17), 'amountRupiah' => $amount,
      'currency' => 'IDR', 'method' => $method, 'status' => $status,
      'refundStatus' => $refunded ? 'BERHASIL' : null,
      'refundedAmountRupiah' => $refundedAmount,
      'refunds' => $refunds,
      'providerStatus' => $result['transaction_status'],
      'expiresAt' => isset($result['expiry_time']) ? $this->timestamp($result['expiry_time']) : null,
      'paidAt' => $status === 'BERHASIL' && isset($result['settlement_time']) ? $this->timestamp($result['settlement_time']) : null,
      'providerUpdatedAt' => $this->timestamp($result['settlement_time'] ?? $result['transaction_time'] ?? '')];
  }

  private function request(string $method, string $api, string $path, ?array $body = null,
    array $acceptedCodes = ['200', '201', '202']): array
  {
    $origin = 'https://' . self::host($this->mode(), $api === 'snap' ? 'app' : 'api');
    if ($this->transport !== null)
    {
      $response = ($this->transport)($method, $origin . $path, $body);
    }
    else
    {
      if (!function_exists('curl_init'))
      {
        throw new IntegrationFailure('UNAVAILABLE', 'The HTTP transport is not available.');
      }
      $buffer = '';
      $retryAfter = null;
      $handle = curl_init($origin . $path);
      curl_setopt_array($handle, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json',
          'Authorization: Basic ' . base64_encode($this->settings['serverKey'] . ':')],
        CURLOPT_HEADERFUNCTION => static function ($stream, string $header) use (&$retryAfter): int
        {
          if (preg_match('/^Retry-After:\s*([0-9]{1,4})$/iD', trim($header), $matches))
          {
            $retryAfter = (int) $matches[1];
          }
          return strlen($header);
        },
        CURLOPT_WRITEFUNCTION => static function ($stream, string $chunk) use (&$buffer): int
        {
          if (strlen($buffer) + strlen($chunk) > 65536)
          {
            return 0;
          }
          $buffer .= $chunk;
          return strlen($chunk);
        }]);
      if ($body !== null)
      {
        curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
      }
      $success = curl_exec($handle);
      $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
      $timedOut = curl_errno($handle) === CURLE_OPERATION_TIMEDOUT;
      curl_close($handle);
      if ($success === false)
      {
        throw new IntegrationFailure($timedOut ? 'TIMEOUT' : 'UNAVAILABLE',
          'The provider response was not confirmed. Reconcile the original reference before retrying.', true);
      }
      try
      {
        $response = ['status' => $status, 'body' => json_decode($buffer, true, 32, JSON_THROW_ON_ERROR), 'retryAfterSeconds' => $retryAfter];
      }
      catch (\JsonException)
      {
        throw new IntegrationFailure('UNAVAILABLE', 'The provider response format is invalid.');
      }
    }
    if (!is_array($response))
    {
      throw new IntegrationFailure('UNAVAILABLE', 'The provider response format is invalid.');
    }
    $status = $response['status'] ?? 0;
    $result = $response['body'] ?? null;
    if (!is_int($status) || $status < 100 || $status > 599 || !is_array($result) || array_is_list($result))
    {
      throw new IntegrationFailure('UNAVAILABLE', 'The provider response format is invalid.');
    }
    $providerCode = is_array($result) && is_scalar($result['status_code'] ?? null) ? (string) $result['status_code'] : '';
    if ($status < 200 || $status >= 300 || !is_array($result) || array_is_list($result)
      || (isset($result['status_code']) && !in_array((string) $result['status_code'], $acceptedCodes, true)))
    {
      $message = is_string($result['status_message'] ?? null) ? $result['status_message'] : '';
      if ($method === 'POST' && str_ends_with($path, '/refund') && $providerCode === '414'
        && preg_match('/\b(?:insufficient|payable)\b/i', $message))
      {
        throw new IntegrationFailure('REFUND_INSUFFICIENT_FUNDS', 'The Midtrans merchant has insufficient funds for a refund.',
          true, 3600, $status);
      }
      $code = match (true)
      {
        $status === 404 || $providerCode === '404' => 'NOT_FOUND',
        $status === 401 || $status === 403 => 'UNAVAILABLE',
        $status === 429 => 'RATE_LIMITED',
        $status === 406 || $status === 409 => 'IDEMPOTENCY_CONFLICT',
        $status >= 500 => 'UNAVAILABLE',
        default => 'INVALID_REQUEST',
      };
      $retryAfter = $response['retryAfterSeconds'] ?? null;
      throw new IntegrationFailure($code, 'Midtrans did not accept the request.', $status === 429 || $status >= 500,
        is_int($retryAfter) && $retryAfter > 0 && $retryAfter <= 3600 ? $retryAfter : null, $status);
    }
    return $result;
  }

  private function idempotent(string $operation, string $key, string $fingerprint, callable $perform): array
  {
    $identity = $operation . ':' . hash('sha256', $key);
    $previous = $this->intents[$identity] ?? null;
    if ($previous !== null && !hash_equals($previous['fingerprint'], $fingerprint))
    {
      throw new IntegrationFailure('IDEMPOTENCY_CONFLICT', 'An existing attempt key cannot be reused with different values.');
    }
    if (isset($previous['result']))
    {
      return $previous['result'];
    }
    $this->intents[$identity] = ['fingerprint' => $fingerprint];
    $result = $perform();
    $this->intents[$identity]['result'] = $result;
    return $result;
  }

  private function amount(mixed $value): int
  {
    if (!is_string($value) || !preg_match('/^[1-9][0-9]*(?:\.0{1,2})?$/D', $value))
    {
      throw new IntegrationFailure('INVALID_WEBHOOK', 'The provider amount is not an integer rupiah value.');
    }
    $integer = explode('.', $value)[0];
    if ((string) (int) $integer !== $integer)
    {
      throw new IntegrationFailure('INVALID_WEBHOOK', 'The provider amount is outside the supported range.');
    }
    return (int) $integer;
  }

  private function timestamp(mixed $value): string
  {
    if (!is_string($value))
    {
      throw new IntegrationFailure('INVALID_WEBHOOK', 'The provider timestamp is invalid.');
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('Asia/Jakarta'));
    if ($date === false || $date->format('Y-m-d H:i:s') !== $value)
    {
      throw new IntegrationFailure('INVALID_WEBHOOK', 'The provider timestamp is invalid.');
    }
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
  }

  private function requireReference(string $reference): void
  {
    if (!preg_match('/^[A-Za-z0-9_-]{1,32}-[a-f0-9]{16}$/D', $reference))
    {
      throw new IntegrationFailure('INVALID_REQUEST', 'The Midtrans payment reference is invalid.');
    }
  }

  private function requireRupiah(array $request): void
  {
    if (($request['currency'] ?? 'IDR') !== 'IDR')
    {
      throw new IntegrationFailure('INVALID_REQUEST', 'Only IDR is supported.');
    }
  }
}
