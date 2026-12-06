<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\PublicStore;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\PublicCatalogRepository;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;

final class CatalogController
{
  public function __construct(private readonly PDO $connection, private readonly array $settings)
  {
  }

  public static function create(): self
  {
    return new self(DatabaseConnection::get(), require dirname(__DIR__, 4) . '/config/security.php');
  }

  public function handle(Request $request, bool $detail = false): Response
  {
    try
    {
      $limiter = new MySqlRateLimiter($this->connection, $this->settings['sessionSecret']);
      if (!$limiter->consume('RL-15', 'catalog-public:' . ClientIpResolver::resolve(), 120, 60)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan. Coba lagi sebentar.', [], ['Retry-After' => '60']);
      }
      $slug = null;
      if ($detail)
      {
        TaxonomyInput::fields($request->query, ['slug']);
        $slug = TaxonomyInput::text($request->query, 'slug', 1, 180);
      }
      $data = (new PublicCatalogRepository($this->connection))->read($detail ? [] : $request->query, $slug);
      if ($detail && AppConfig::boolean('SHIPPING_RATES_ENABLED') && $data['product']['cartAvailable']
        && $data['product']['handling'] === 'TAHAN_LAMA')
      {
        $config = require dirname(__DIR__, 4) . '/config/shipping_config.php';
        if ($config['rajaOngkirKey'] !== '' && preg_match('/^[0-9]{5}$/D', $config['originPostalCode'])
          && $config['checkoutCouriers'] !== [])
        {
          $data['product']['shippingCouriers'] = $config['checkoutCouriers'];
        }
        else
        {
          $data['product']['shippingAvailability'] = 'configuration';
        }
      }
      return Response::json($data);
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'CATALOG_UNAVAILABLE', 'Koleksi belum dapat dimuat. Coba lagi sebentar.');
    }
  }
}
