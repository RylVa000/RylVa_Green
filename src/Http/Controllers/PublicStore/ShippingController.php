<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\PublicStore;

use PDO;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;
use RylvaGreen\Shipping\ShipmentTrackingService;
use RylvaGreen\Shipping\ShippingRateService;

final class ShippingController
{
  public function __construct(private readonly PDO $connection, private readonly array $config)
  {
  }

  public static function create(): self
  {
    return new self(DatabaseConnection::get(), require dirname(__DIR__, 4) . '/config/shipping_config.php');
  }

  public function handle(Request $request): Response
  {
    require_once dirname(__DIR__, 4) . '/services/ShippingRateService.php';
    require_once dirname(__DIR__, 4) . '/services/ShipmentTrackingService.php';
    try
    {
      $action = $request->query['action'] ?? null;
      if ($request->method !== 'GET')
      {
        throw new HttpException(405, 'METHOD_NOT_ALLOWED', 'Gunakan GET untuk permintaan ini.', [], ['Allow' => 'GET']);
      }
      if (!in_array($action, ['rates', 'track'], true))
      {
        throw new HttpException(422, 'VALIDATION_FAILED', 'Pilih tindakan rates atau track.');
      }
      $courier = TaxonomyInput::text($request->query, 'courier', 1, $action === 'track' ? 50 : 20);
      if (!$this->config[$action === 'rates' ? 'ratesEnabled' : 'trackingEnabled'])
      {
        throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Layanan kurir ini belum diaktifkan.');
      }
      $rate = (new MySqlRateLimiter($this->connection, $this->config['sessionSecret']))
        ->consume('RL-15', 'shipping-endpoint:' . $action . ':' . ClientIpResolver::resolve(), 20, 60);
      if (!$rate['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan kurir. Coba lagi dalam beberapa saat.',
          [], ['Retry-After' => (string) $rate['retryAfter']]);
      }
      if ($action === 'rates')
      {
        $weight = TaxonomyInput::id($request->query['weight_gram'] ?? null);
        $postalCode = TaxonomyInput::text($request->query, 'postal_code', 5, 5);
        $destinationId = isset($request->query['destination_id']) ? TaxonomyInput::id($request->query['destination_id']) : null;
        $data = (new ShippingRateService($this->connection, $this->config))->getRates($postalCode, $weight, $courier, $destinationId);
        if ($data['need_area_selection'] ?? false)
        {
          return Response::json(['status' => true, 'source' => $data['source'], 'need_area_selection' => true,
            'message' => 'Pilih kelurahan atau area tujuan.', 'areas' => $data['areas'], 'data' => null]);
        }
      }
      else
      {
        $session = new SessionService($this->connection, 'PELANGGAN');
        try
        {
          $owner = (int) $session->account()['id'];
        }
        finally
        {
          $session->close();
        }
        $waybill = TaxonomyInput::text($request->query, 'waybill', 3, 100);
        $data = (new ShipmentTrackingService($this->connection, $this->config, $owner))->trackWaybill($waybill, $courier);
      }
      $source = $data['source'];
      $message = $data['message'] ?? ($source === 'cache_expired' ? 'Tarif terakhir ditampilkan karena kuota habis.' : 'Data kurir tersedia.');
      unset($data['source'], $data['message']);
      return Response::json(['status' => true, 'source' => $source, 'message' => $message, 'data' => $data]);
    }
    catch (HttpException $error)
    {
      $response = Response::json(['status' => false, 'source' => null, 'message' => $error->getMessage(),
        'data' => null, 'error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $error->status);
      foreach ($error->headers as $name => $value)
      {
        $response = $response->withHeader($name, $value);
      }
      return $response;
    }
    catch (\PDOException)
    {
      return Response::json(['status' => false, 'source' => null, 'message' => 'Penyimpanan data kurir belum tersedia.',
        'data' => null, 'error' => ['code' => 'SHIPPING_STORAGE_UNAVAILABLE', 'message' => 'Penyimpanan data kurir belum tersedia.']], 503);
    }
  }
}
