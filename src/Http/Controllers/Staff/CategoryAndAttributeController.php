<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Staff;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\TaxonomyService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class CategoryAndAttributeController
{
  public function __construct(private readonly PDO $connection, private readonly array $settings)
  {
  }

  public static function create(): self
  {
    $settings = require dirname(__DIR__, 4) . '/config/security.php';
    $settings['baseUrl'] = AppConfig::get('APP_BASE_URL');
    return new self(DatabaseConnection::get(), $settings);
  }

  public function handle(Request $request, string $action): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    $limiter = new MySqlRateLimiter($this->connection, $this->settings['sessionSecret']);
    try
    {
      if (!$limiter->consume('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan.', [], ['Retry-After' => '60']);
      }
      $actor = $session->account();
      $sessionHash = hash('sha256', session_id());
      $service = new TaxonomyService($this->connection);
      if ($action === 'read')
      {
        $session->close();
        return Response::json($service->read($actor, $sessionHash, $request->query));
      }
      CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
      if (strlen($request->body) > 16384)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Formulir terlalu panjang. Periksa isian Anda.');
      }
      $input = $request->jsonObject();
      $session->close();
      if (!$limiter->consume('RL-15', 'taxonomy-write:' . $actor['id'], 60, 3600)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak perubahan katalog. Coba lagi nanti.', [], ['Retry-After' => '3600']);
      }
      return Response::json($service->mutate($actor, $sessionHash, $action, $input));
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'TAXONOMY_UNAVAILABLE', 'Hasil belum dapat dikonfirmasi. Periksa data terbaru sebelum mengirim lagi.');
    }
    finally
    {
      $session->close();
    }
  }
}
