<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Customer;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Config\IntegrationConfiguration;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Orders\CheckoutService;
use RylvaGreen\Domain\Orders\OrderReader;
use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Integration\IntegrationFailure;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class CheckoutController
{
  public function __construct(private readonly PDO $connection, private readonly array $settings)
  {
  }

  public static function create(): self
  {
    return new self(DatabaseConnection::get(), [
      ...require dirname(__DIR__, 4) . '/config/security.php', 'baseUrl' => AppConfig::get('APP_BASE_URL')
    ]);
  }

  public static function available(): bool
  {
    if (AppConfig::get('APP_ENV') === 'production')
    {
      return self::productionGateway() !== null;
    }
    $host = parse_url(AppConfig::get('APP_BASE_URL', ''), PHP_URL_HOST);
    return self::stagingSandboxAvailable() || (in_array(AppConfig::get('APP_ENV'), ['development', 'testing'], true)
      && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true));
  }

  public static function paymentGateway(): ?VendorPaymentGatewayAdapter
  {
    return AppConfig::get('APP_ENV') === 'production' ? self::productionGateway() : self::sandboxGateway();
  }

  private static function productionGateway(): ?VendorPaymentGatewayAdapter
  {
    if (self::productionSandboxInterimAvailable())
    {
      return self::configuredGateway();
    }
    $url = parse_url(AppConfig::get('APP_BASE_URL', ''));
    if (!AppConfig::boolean('BACKEND_ENABLED') || !AppConfig::boolean('PAYMENT_ENABLED')
      || AppConfig::get('PAYMENT_MODE') !== 'production' || !function_exists('curl_init')
      || !is_array($url) || ($url['scheme'] ?? '') !== 'https' || empty($url['host'])
      || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
      || in_array($url['host'], ['localhost', '127.0.0.1', '[::1]'], true))
    {
      return null;
    }
    return self::configuredGateway();
  }

  public static function productionSandboxInterimAvailable(): bool
  {
    $url = parse_url(AppConfig::get('APP_BASE_URL', ''));
    return AppConfig::get('APP_ENV') === 'production'
      && AppConfig::boolean('BACKEND_ENABLED')
      && AppConfig::boolean('PAYMENT_ENABLED')
      && AppConfig::boolean('PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION')
      && AppConfig::boolean('RYLVA_MIDTRANS_SANDBOX')
      && AppConfig::get('PAYMENT_MODE') === 'sandbox'
      && function_exists('curl_init')
      && is_array($url) && ($url['scheme'] ?? '') === 'https' && !empty($url['host'])
      && !isset($url['user']) && !isset($url['pass']) && !isset($url['query']) && !isset($url['fragment'])
      && !in_array($url['host'], ['localhost', '127.0.0.1', '[::1]'], true);
  }

  private static function configuredGateway(): ?VendorPaymentGatewayAdapter
  {
    try
    {
      return new VendorPaymentGatewayAdapter(IntegrationConfiguration::paymentFromEnvironment());
    }
    catch (\InvalidArgumentException | \RuntimeException)
    {
      return null;
    }
  }

  public static function stagingSandboxAvailable(): bool
  {
    $base = AppConfig::get('APP_BASE_URL', '');
    $host = AppConfig::get('RYLVA_ORDER_UAT_HOST', '');
    $database = AppConfig::get('RYLVA_ORDER_UAT_DB_NAME', '');
    return AppConfig::get('APP_ENV') === 'staging' && AppConfig::boolean('RYLVA_MIDTRANS_SANDBOX')
      && AppConfig::boolean('PAYMENT_ENABLED') && AppConfig::get('PAYMENT_MODE') === 'sandbox'
      && $host !== '' && parse_url($base, PHP_URL_SCHEME) === 'https' && parse_url($base, PHP_URL_HOST) === $host
      && $database !== '' && AppConfig::get('DB_NAME') === $database;
  }

  public static function sandboxGateway(): ?VendorPaymentGatewayAdapter
  {
    if (self::productionSandboxInterimAvailable())
    {
      return self::configuredGateway();
    }
    if (AppConfig::get('APP_ENV') === 'production' || !self::available() || !AppConfig::boolean('RYLVA_MIDTRANS_SANDBOX'))
    {
      return null;
    }
    if (self::stagingSandboxAvailable())
    {
      return self::configuredGateway();
    }
    $path = dirname(__DIR__, 4) . '/config/integrations.local.json';
    if (!is_readable($path))
    {
      return null;
    }
    $json = file_get_contents($path);
    $settings = $json === false ? [] : (json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $json), true)['payment'] ?? []);
    if (!is_array($settings))
    {
      return null;
    }
    try
    {
      return ($settings['mode'] ?? null) === 'sandbox' ? new VendorPaymentGatewayAdapter([...$settings, 'enabled' => true]) : null;
    }
    catch (IntegrationFailure)
    {
      return null;
    }
  }

  public function handle(Request $request, string $action): Response
  {
    if (!self::available())
    {
      throw new HttpException(503, 'CHECKOUT_UNAVAILABLE', 'Layanan checkout belum tersedia.');
    }
    $session = new SessionService($this->connection, 'PELANGGAN');
    try
    {
      $owner = (int) $session->account()['id'];
      $token = CsrfTokenManager::issue($_SESSION);
      $input = [];
      if ($request->method === 'POST')
      {
        CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
        if (strlen($request->body) > 32768)
        {
          throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Rincian checkout terlalu panjang.');
        }
        $input = $request->jsonObject();
      }
      $session->close();
      if ($action === 'place')
      {
        $limit = (new SystemParameterStore($this->connection))->value('P-41')['checkoutHour'];
        $rate = (new MySqlRateLimiter($this->connection, $this->settings['sessionSecret']))
          ->consume('RL-09', 'checkout:' . $owner, $limit, 3600);
        if (!$rate['allowed'])
        {
          throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan pesanan. Coba lagi nanti.',
            [], ['Retry-After' => (string) $rate['retryAfter']]);
        }
      }
      $gateway = $this->settings['paymentGateway'] ?? self::paymentGateway();
      $payments = $gateway === null ? null : new PaymentConfirmationAlgorithm($this->connection, $gateway);
      $service = new CheckoutService($this->connection, $this->settings['sessionSecret'], $this->settings['policyVersion'] ?? '',
        self::stagingSandboxAvailable() ? 'testing' : AppConfig::get('APP_ENV'), $gateway?->mode());
      if ($action === 'payment')
      {
        if ($payments === null)
        {
          throw new HttpException(503, 'PAYMENT_UNAVAILABLE', 'Layanan pembayaran belum tersedia.');
        }
        TaxonomyInput::fields($input, ['orderId', 'operation']);
        $orderId = OrderReader::resolveCustomerOrderId($this->connection, $owner, $input['orderId'] ?? null);
        $operation = TaxonomyInput::text($input, 'operation', 4, 8);
        $parameters = (new SystemParameterStore($this->connection))->value('P-41');
        $limiter = new MySqlRateLimiter($this->connection, $this->settings['sessionSecret']);
        $rate = $operation === 'open' ? $limiter->consume('RL-10', 'sandbox-open:' . $owner, $parameters['paymentHour'], 3600)
          : $limiter->consume('RL-15', 'sandbox-status:' . $owner, 12, 60);
        if (!$rate['allowed'])
        {
          throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan pembayaran.', [],
            ['Retry-After' => (string) $rate['retryAfter']]);
        }
        if ($operation === 'open')
        {
          $payments->initialize($owner, $orderId);
        }
        elseif ($operation === 'refresh')
        {
          $payments->refresh($owner, $orderId);
        }
        else
        {
          TaxonomyInput::fail('Tindakan pembayaran tidak tersedia.');
        }
        $detail = (new OrderReader($this->connection, true, $gateway->mode()))->detail($owner, (string) $orderId);
        if ($operation === 'open')
        {
          $detail = [...$detail, ...$payments->presentation($owner, $orderId)];
        }
        return Response::json($detail);
      }
      if ($action === 'inspect')
      {
        TaxonomyInput::fields($request->query, ['key']);
        $order = $service->inspect($owner, TaxonomyInput::text($request->query, 'key', 36, 36));
        if ($payments !== null && $order['paymentMode'] === $gateway->mode())
        {
          $order = [...$order, ...$payments->presentation($owner, (int) $order['orderId'])];
        }
        return Response::json($order);
      }
      if ($action === 'place')
      {
        $order = $service->place($owner, $input, $request->headers['idempotency-key'] ?? '');
        try
        {
          if ($payments !== null && $order['paymentMode'] === $gateway->mode())
          {
            $orderId = (int) $order['orderId'];
            $payments->initialize($owner, $orderId);
            $order = [...$order, ...$payments->presentation($owner, $orderId)];
          }
        }
        catch (IntegrationFailure)
        {
          // Checkout has committed. The order can be recovered without creating a second reservation.
          $order['paymentUrl'] = null;
        }
        return Response::json($order);
      }
      return Response::json($action === 'quote' ? $service->quote($owner, $input) : [...$service->state($owner), 'csrfToken' => $token]);
    }
    catch (IntegrationFailure)
    {
      throw new HttpException(503, 'PAYMENT_UNAVAILABLE', 'Status pembayaran belum dapat dikonfirmasi. Coba periksa kembali dari Detail Pesanan.');
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'CHECKOUT_UNAVAILABLE', 'Checkout belum mengonfirmasi hasil. Periksa pesanan sebelum mencoba lagi.');
    }
    finally
    {
      $session->close();
    }
  }
}
