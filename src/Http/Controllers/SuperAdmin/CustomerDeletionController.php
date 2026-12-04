<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\SuperAdmin;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Accounts\Services\CustomerDeletionService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class CustomerDeletionController
{
  public function __construct(private readonly PDO $connection, private readonly array $settings)
  {
  }

  public static function create(): self
  {
    try
    {
      $settings = require dirname(__DIR__, 4) . '/config/security.php';
      $settings['baseUrl'] = AppConfig::get('APP_BASE_URL');
      return new self(DatabaseConnection::get(), $settings);
    }
    catch (\Throwable)
    {
      throw new HttpException(503, 'DELETION_UNAVAILABLE', 'Layanan penghapusan akun belum tersedia.');
    }
  }

  public function handle(Request $request, bool $mutate = false): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    try
    {
      $limiter = new MySqlRateLimiter($this->connection, $this->settings['sessionSecret']);
      if (!$limiter->consume('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan. Coba lagi sebentar.');
      }
      $session->start();
      $actor = $session->account();
      if ($actor['peran'] !== 'SUPERADMIN')
      {
        throw new HttpException(403, 'ACCESS_DENIED', 'Hanya SuperAdmin yang dapat meninjau penghapusan akun.');
      }
      $service = new CustomerDeletionService($this->connection);
      if (!$mutate)
      {
        return Response::json(['requests' => $service->pending(), 'available' => $service->available(), 'isPreview' => false]);
      }
      CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
      if (strlen($request->body) > 8192)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Isian terlalu panjang.');
      }
      if (!$limiter->consume('RL-03', 'customer-anonymize:' . $actor['id'], 20, 3600)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak perubahan. Periksa daftar sebelum mencoba kembali.');
      }
      return Response::json(['outcome' => 'anonymized', ...$service->anonymize($actor, $request->jsonObject()), 'isPreview' => false]);
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'DELETION_UNAVAILABLE', 'Konfirmasi belum diterima. Periksa status akun sebelum mencoba kembali.');
    }
    finally
    {
      $session->close();
    }
  }
}
