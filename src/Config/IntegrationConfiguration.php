<?php
declare(strict_types=1);

namespace RylvaGreen\Config;

use InvalidArgumentException;

final class IntegrationConfiguration
{
  public static function normalize(array $input, string $baseUrl, bool $production = false): array
  {
    $google = self::section($input, 'google');
    $payment = self::section($input, 'payment');
    $courier = self::section($input, 'courier');
    $settings = [
      'google' => [
        'enabled' => self::flag($google, 'enabled'),
        'clientId' => self::text($google, 'clientId'),
        'clientSecret' => self::text($google, 'clientSecret'),
        'redirectUri' => self::text($google, 'redirectUri'),
      ],
      'payment' => [
        'enabled' => self::flag($payment, 'enabled'),
        'provider' => self::text($payment, 'provider', 'midtrans'),
        'mode' => self::text($payment, 'mode', 'sandbox'),
        'merchantId' => self::text($payment, 'merchantId'),
        'clientKey' => self::text($payment, 'clientKey'),
        'serverKey' => self::text($payment, 'serverKey'),
        'signatureSecretKey' => self::text($payment, 'signatureSecretKey'),
      ],
      'courier' => [
        'enabled' => self::flag($courier, 'enabled'),
        'provider' => self::text($courier, 'provider', 'unconfigured'),
        'mode' => self::text($courier, 'mode', 'mock'),
        'apiKey' => self::text($courier, 'apiKey'),
        'webhookSecret' => self::text($courier, 'webhookSecret'),
        'allowBillableRequests' => self::flag($courier, 'allowBillableRequests'),
      ],
    ];
    if ($settings['payment']['provider'] !== 'midtrans'
      || !in_array($settings['payment']['mode'], $production ? ['sandbox', 'production'] : ['sandbox'], true))
    {
      throw new InvalidArgumentException('Midtrans payment mode is invalid for this environment.');
    }
    if ($settings['courier']['enabled'] || $settings['courier']['allowBillableRequests']
      || $settings['courier']['mode'] !== 'mock' || $settings['courier']['provider'] !== 'unconfigured')
    {
      throw new InvalidArgumentException('Courier development must remain offline in the approved mock mode.');
    }
    if ($settings['google']['redirectUri'] !== '')
    {
      self::validateCallback($settings['google']['redirectUri'], $baseUrl);
    }
    foreach (['google' => ['clientId', 'clientSecret', 'redirectUri'],
      'payment' => ['merchantId', 'clientKey', 'serverKey', 'signatureSecretKey']] as $section => $required)
    {
      if (!$settings[$section]['enabled'])
      {
        continue;
      }
      foreach ($required as $field)
      {
        if ($settings[$section][$field] === '')
        {
          throw new InvalidArgumentException('Missing enabled integration field: ' . $section . '.' . $field . '.');
        }
      }
    }
    return $settings;
  }

  public static function environment(array $input, string $baseUrl): array
  {
    $settings = self::normalize($input, $baseUrl);
    $mapping = [
      'google' => ['enabled' => 'GOOGLE_ENABLED', 'clientId' => 'GOOGLE_CLIENT_ID',
        'clientSecret' => 'GOOGLE_CLIENT_SECRET', 'redirectUri' => 'GOOGLE_REDIRECT_URI'],
      'payment' => ['enabled' => 'PAYMENT_ENABLED', 'provider' => 'PAYMENT_PROVIDER', 'mode' => 'PAYMENT_MODE',
        'merchantId' => 'PAYMENT_MERCHANT_ID', 'clientKey' => 'PAYMENT_CLIENT_KEY',
        'serverKey' => 'PAYMENT_SERVER_KEY', 'signatureSecretKey' => 'PAYMENT_WEBHOOK_SECRET'],
      'courier' => ['enabled' => 'COURIER_ENABLED', 'provider' => 'COURIER_PROVIDER', 'mode' => 'COURIER_MODE',
        'apiKey' => 'COURIER_API_KEY', 'webhookSecret' => 'COURIER_WEBHOOK_SECRET',
        'allowBillableRequests' => 'COURIER_ALLOW_BILLABLE_REQUESTS'],
    ];
    $environment = [];
    foreach ($mapping as $section => $fields)
    {
      foreach ($fields as $field => $key)
      {
        $value = $settings[$section][$field];
        $environment[$key] = is_bool($value) ? ($value ? 'true' : 'false') : $value;
      }
    }
    return $environment;
  }

  public static function fromEnvironment(): array
  {
    return self::normalizeEnvironment([
      'google' => self::googleSettings(),
      'payment' => self::paymentSettings(),
      'courier' => [
        'enabled' => AppConfig::boolean('COURIER_ENABLED'),
        'provider' => AppConfig::get('COURIER_PROVIDER', 'unconfigured'),
        'mode' => AppConfig::get('COURIER_MODE', 'mock'),
        'apiKey' => AppConfig::get('COURIER_API_KEY', ''),
        'webhookSecret' => AppConfig::get('COURIER_WEBHOOK_SECRET', ''),
        'allowBillableRequests' => AppConfig::boolean('COURIER_ALLOW_BILLABLE_REQUESTS'),
      ],
    ]);
  }

  public static function googleFromEnvironment(): array
  {
    return self::normalizeEnvironment(['google' => self::googleSettings()])['google'];
  }

  public static function paymentFromEnvironment(): array
  {
    return self::normalizeEnvironment(['payment' => self::paymentSettings()])['payment'];
  }

  private static function googleSettings(): array
  {
    return [
      'enabled' => AppConfig::boolean('GOOGLE_ENABLED'),
      'clientId' => AppConfig::get('GOOGLE_CLIENT_ID', ''),
      'clientSecret' => AppConfig::get('GOOGLE_CLIENT_SECRET', ''),
      'redirectUri' => AppConfig::get('GOOGLE_REDIRECT_URI', ''),
    ];
  }

  private static function paymentSettings(): array
  {
    return [
      'enabled' => AppConfig::boolean('PAYMENT_ENABLED'),
      'provider' => AppConfig::get('PAYMENT_PROVIDER', 'midtrans'),
      'mode' => AppConfig::get('PAYMENT_MODE', 'sandbox'),
      'merchantId' => AppConfig::get('PAYMENT_MERCHANT_ID', ''),
      'clientKey' => AppConfig::get('PAYMENT_CLIENT_KEY', ''),
      'serverKey' => AppConfig::get('PAYMENT_SERVER_KEY', ''),
      'signatureSecretKey' => AppConfig::get('PAYMENT_WEBHOOK_SECRET', ''),
    ];
  }

  private static function normalizeEnvironment(array $settings): array
  {
    return self::normalize($settings, AppConfig::get('APP_BASE_URL', ''), AppConfig::get('APP_ENV') === 'production');
  }

  public static function privateSecrets(array $input): array
  {
    $values = [$input['google']['clientSecret'] ?? '', $input['payment']['serverKey'] ?? '',
      $input['payment']['signatureSecretKey'] ?? '', $input['courier']['apiKey'] ?? '',
      $input['courier']['webhookSecret'] ?? ''];
    return array_values(array_filter($values, static fn ($value): bool => is_string($value) && $value !== ''));
  }

  private static function section(array $input, string $field): array
  {
    $value = $input[$field] ?? [];
    if (!is_array($value) || (array_is_list($value) && $value !== []))
    {
      throw new InvalidArgumentException('Invalid integration section: ' . $field . '.');
    }
    return $value;
  }

  private static function flag(array $input, string $field): bool
  {
    $value = $input[$field] ?? false;
    if (!is_bool($value))
    {
      throw new InvalidArgumentException('Invalid integration flag: ' . $field . '.');
    }
    return $value;
  }

  private static function text(array $input, string $field, string $default = ''): string
  {
    $value = $input[$field] ?? $default;
    if (!is_string($value) || strlen($value) > 4096 || strpbrk($value, "\0\r\n") !== false)
    {
      throw new InvalidArgumentException('Invalid integration field: ' . $field . '.');
    }
    return trim($value);
  }

  private static function validateCallback(string $callback, string $baseUrl): void
  {
    $baseUrl = rtrim($baseUrl, '/');
    $base = parse_url($baseUrl);
    $allowedCallbacks = [
      $baseUrl . '/auth/google/callback',
      $baseUrl . '/index.php/auth/google/callback',
      $baseUrl . '/index.php?route=%2Fauth%2Fgoogle%2Fcallback',
    ];
    if (!is_array($base) || ($base['scheme'] ?? '') !== 'https' || !isset($base['host'])
      || isset($base['user']) || isset($base['pass']) || isset($base['query']) || isset($base['fragment'])
      || !in_array($callback, $allowedCallbacks, true))
    {
      throw new InvalidArgumentException('Google callback must match the HTTPS application callback URL.');
    }
  }
}
