<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Customer;

use PDO;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetOrders;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\CartService;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class CartController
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

  public function handle(Request $request, string $action): Response
  {
    $session = new SessionService($this->connection, 'PELANGGAN');
    try
    {
      $rate = (new MySqlRateLimiter($this->connection, $this->settings['sessionSecret']))
        ->consume('RL-15', 'cart:' . ClientIpResolver::resolve(), 120, 60);
      if (!$rate['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak perubahan keranjang. Coba lagi sebentar.',
          [], ['Retry-After' => (string) $rate['retryAfter']]);
      }
      $session->start();
      $owner = isset($_SESSION['accountId']) ? (int) $session->account()['id'] : null;
      $csrf = CsrfTokenManager::issue($_SESSION);
      $input = [];
      if (!in_array($action, ['read', 'bouquet-read'], true))
      {
        CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
        if (strlen($request->body) > 32768)
        {
          throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Isi keranjang terlalu panjang.');
        }
        $input = $request->jsonObject();
      }
      $session->close();
      $service = new CartService($this->connection);
      $checkoutAvailable = CheckoutController::available();
      if (str_starts_with($action, 'bouquet-'))
      {
        $bouquets = new BouquetOrders($this->connection);
        if ($action === 'bouquet-read')
        {
          $cartPayload = $owner !== null
            ? [...$service->read($owner), 'checkoutAvailable' => $checkoutAvailable]
            : ['mode' => 'guest', 'items' => [], 'revision' => '', 'limits' => ['perProduct' => 20, 'perOrder' => 50], 'checkoutAvailable' => $checkoutAvailable];
          return Response::json([
            'mode' => $owner !== null ? 'account' : 'guest',
            'authenticated' => $owner !== null,
            'csrfToken' => $csrf,
            'recipes' => $bouquets->configurations(),
            'cart' => $cartPayload,
          ]);
        }
        if ($action === 'bouquet-quote')
        {
          $quote = $bouquets->quote($input, false);
          return Response::json([
            'unitPrice' => $quote['unitPrice'],
            'subtotal' => $quote['subtotal'],
            'version' => $quote['version'],
            'availableStock' => $quote['availableStock'],
            'stockSufficient' => $quote['stockSufficient'],
          ]);
        }
        if ($owner === null)
        {
          throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Masuk sebagai pelanggan untuk menyimpan rakitan buket ke keranjang.');
        }
        $result = $service->saveBouquet($owner, $input);
        return Response::json([...$result, 'cart' => [...$result['cart'], 'checkoutAvailable' => $checkoutAvailable]]);
      }
      if ($action === 'merge')
      {
        if ($owner === null)
        {
          throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Masuk sebagai pelanggan untuk menggabungkan keranjang.');
        }
        return Response::json([...$service->merge($owner, $input), 'checkoutAvailable' => $checkoutAvailable]);
      }
      if ($action === 'guest')
      {
        TaxonomyInput::fields($input, ['items']);
        if ($owner !== null)
        {
          throw new HttpException(409, 'CART_CHANGED', 'Sesi keranjang berubah. Muat ulang keranjang.');
        }
        if (!isset($input['items']) || !is_array($input['items']))
        {
          TaxonomyInput::fail('Isi keranjang tamu tidak valid.');
        }
        return Response::json([...$service->read(null, $input['items']), 'checkoutAvailable' => $checkoutAvailable]);
      }
      $data = [...($action === 'change' ? $service->change($owner, $input) : $service->read($owner)),
        'checkoutAvailable' => $checkoutAvailable];
      return Response::json($action === 'read' ? [...$data, 'csrfToken' => $csrf] : $data);
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'CART_UNAVAILABLE', 'Keranjang belum dapat dimuat atau disimpan. Coba lagi.');
    }
    finally
    {
      $session->close();
    }
  }
}
