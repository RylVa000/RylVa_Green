<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\PublicStore;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\HomepageOfferService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class HomepageOfferController
{
  private readonly HomepageOfferService $service;

  public function __construct(private readonly PDO $connection, private readonly array $settings)
  {
    $root = dirname(__DIR__, 4);
    $media = new CatalogMediaStorage(
      $settings['catalogMediaDirectory'] ?? CatalogMediaStorage::directory($root),
      $settings['sessionSecret']
    );
    $this->service = new HomepageOfferService($connection, $media);
  }

  public static function create(): self
  {
    $settings = require dirname(__DIR__, 4) . '/config/security.php';
    $settings['baseUrl'] = AppConfig::get('APP_BASE_URL');
    return new self(DatabaseConnection::get(), $settings);
  }

  public function handle(Request $request, string $action): Response
  {
    $limiter = new MySqlRateLimiter($this->connection, $this->settings['sessionSecret']);
    if ($action === 'public')
    {
      try
      {
        if (!$limiter->consume('RL-15', 'home-offers-public:' . ClientIpResolver::resolve(), 120, 60)['allowed'])
        {
          throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan. Coba lagi sebentar.', [], ['Retry-After' => '60']);
        }
        return Response::json($this->service->publicList());
      }
      catch (PDOException)
      {
        throw new HttpException(503, 'OFFERS_UNAVAILABLE', 'Kartu promo belum dapat dimuat.');
      }
    }

    $session = new SessionService($this->connection, 'STAF');
    try
    {
      if (!$limiter->consume('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan.', [], ['Retry-After' => '60']);
      }
      $actor = $session->account();
      $sessionHash = hash('sha256', session_id());

      if ($action === 'staff-read')
      {
        $session->close();
        return Response::json($this->service->staffRead($actor, $sessionHash));
      }

      CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
      if (strlen($request->body) > 131072)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Ukuran formulir kartu promo terlalu besar.');
      }
      $input = $request->jsonObject();
      $session->close();

      if (!$limiter->consume('RL-13', 'home-offers-write:' . $actor['id'], 30, 60)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak perubahan kartu promo.', [], ['Retry-After' => '60']);
      }

      if ($action === 'staff-save')
      {
        return Response::json($this->service->save($actor, $sessionHash, $input));
      }
      if ($action === 'staff-delete')
      {
        return Response::json($this->service->delete($actor, $sessionHash, $input));
      }

      throw new HttpException(404, 'ROUTE_NOT_FOUND', 'Tindakan kartu promo tidak tersedia.');
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'OFFERS_UNAVAILABLE', 'Perubahan kartu promo belum dapat dikonfirmasi.');
    }
    finally
    {
      $session->close();
    }
  }
}
