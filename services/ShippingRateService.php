<?php
declare(strict_types=1);

namespace RylvaGreen\Shipping;

use Closure;
use PDO;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;

require_once __DIR__ . '/ShippingHttp.php';

final class ShippingRateService
{
  private const ORIGIN = 'https://rajaongkir.komerce.id/api/v1';
  private const DAILY_LIMIT = 100;
  private readonly array $mapping;
  private readonly Closure $http;

  public function __construct(private readonly PDO $db, private readonly array $config, ?callable $http = null)
  {
    $this->mapping = array_map(ShippingHttp::identifier(...), $config['rateCache']);
    $this->http = $http === null ? ShippingHttp::request(...) : Closure::fromCallable($http);
  }

  public function getRates(string $destinationPostalCode, int $weightGram, string $courier): array
  {
    $route = $this->route($destinationPostalCode, $weightGram, $courier);
    $cached = $this->cached($route, false);
    if ($cached !== null)
    {
      return $this->result($cached, $route, 'cache');
    }
    return ShippingHttp::locked($this->db, implode(':', $route), function () use ($route): array
    {
      $cached = $this->cached($route, false);
      if ($cached !== null)
      {
        return $this->result($cached, $route, 'cache');
      }
      try
      {
        [$origin, $destination, $weight, $courier] = $route;
        $originId = $this->area($origin, $this->config['originDestinationId']);
        $destinationId = $this->area($destination, $this->config['destinationIds'][$destination] ?? '');
        $fresh = $this->request('POST', '/calculate/domestic-cost', ['origin' => $originId, 'destination' => $destinationId,
          'weight' => $weight * 1000, 'courier' => $courier, 'price' => 'lowest']);
        $this->save($route, $fresh);
        return $this->result($fresh, $route, 'api');
      }
      catch (HttpException $error)
      {
        if ($error->errorCode !== 'SHIPPING_QUOTA')
        {
          throw $error;
        }
        $expired = $this->cached($route, true);
        if ($expired === null)
        {
          throw $error;
        }
        return $this->result($expired, $route, 'cache_expired');
      }
    });
  }

  public function getCachedRates(string $destinationPostalCode, int $weightGram, string $courier): ?array
  {
    $route = $this->route($destinationPostalCode, $weightGram, $courier);
    $cached = $this->cached($route, false);
    return $cached === null ? null : $this->result($cached, $route, 'cache');
  }

  private function route(string $destinationPostalCode, int $weightGram, string $courier): array
  {
    $origin = $this->postcode($this->config['originPostalCode']);
    $destination = $this->postcode($destinationPostalCode);
    $courier = strtolower(trim($courier));
    if (!isset($this->config['courierAliases'][$courier]) || $weightGram < 1 || $weightGram > 1000000)
    {
      throw new HttpException(422, 'INVALID_SHIPPING_INPUT', 'Kurir atau berat paket tidak valid.');
    }
    return [$origin, $destination, max(1, (int) ceil($weightGram / 1000)), $this->config['courierAliases'][$courier]];
  }

  private function postcode(string $code): string
  {
    $code = trim($code);
    if (!preg_match('/^[0-9]{5}$/D', $code))
    {
      throw new HttpException(422, 'INVALID_POSTAL_CODE', 'Kode pos harus terdiri dari lima angka.');
    }
    return $code;
  }

  private function area(string $postcode, mixed $configured): int
  {
    if ((is_string($configured) || is_int($configured)) && ctype_digit((string) $configured) && (int) $configured > 0)
    {
      return (int) $configured;
    }
    $response = $this->request('GET', '/destination/domestic-destination?'
      . http_build_query(['search' => $postcode, 'limit' => 100, 'offset' => 0]));
    $matches = [];
    foreach ($response['data'] as $area)
    {
      if ((string) ($area['zip_code'] ?? '') === $postcode && (int) ($area['id'] ?? 0) > 0)
      {
        $matches[(int) $area['id']] = true;
      }
    }
    if (count($matches) !== 1)
    {
      throw new HttpException(422, 'SHIPPING_DESTINATION_UNRESOLVED', $matches === []
        ? 'Kode pos belum ditemukan di RajaOngkir.'
        : 'Kode pos memiliki beberapa tujuan. Tentukan ID area yang sesuai pada konfigurasi.');
    }
    return (int) array_key_first($matches);
  }

  private function request(string $method, string $path, ?array $form = null): array
  {
    $key = $this->config['rajaOngkirKey'];
    if (!$this->config['ratesEnabled'] || $key === '' || preg_match('/[\r\n]/', $key))
    {
      throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Cek ongkir RajaOngkir belum diaktifkan.');
    }
    // Count each external request, including area searches, within the same Jakarta calendar day.
    $budget = (new MySqlRateLimiter($this->db, $this->config['sessionSecret']))
      ->consume('RL-15', 'rajaongkir:daily:' . hash('sha256', $key), self::DAILY_LIMIT, 86400, time() + 25200);
    if (!$budget['allowed'])
    {
      throw new HttpException(429, 'SHIPPING_QUOTA', 'Kuota cek ongkir harian telah tercapai.',
        [], ['Retry-After' => (string) $budget['retryAfter']]);
    }
    $response = ($this->http)($method, self::ORIGIN . $path,
      ['key: ' . $key, 'Content-Type: application/x-www-form-urlencoded'], $form);
    $body = $response['body'] ?? null;
    $meta = (int) ($body['meta']['code'] ?? $response['status']);
    $message = (string) ($body['meta']['message'] ?? '');
    if ($response['status'] === 429 || $meta === 429 || preg_match('/kuota|quota|rate.limit|limit.exceeded/i', $message))
    {
      throw new HttpException(429, 'SHIPPING_QUOTA', 'Kuota RajaOngkir sedang habis.');
    }
    if ($response['status'] !== 200 || $meta !== 200 || !is_array($body['data'] ?? null))
    {
      throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Tarif dari RajaOngkir belum dapat dimuat.');
    }
    return $body;
  }

  private function cached(array $route, bool $expired): ?array
  {
    $m = $this->mapping;
    $comparison = $expired ? '<=' : '>';
    $statement = $this->db->prepare("SELECT {$m['response']} FROM {$m['table']} WHERE {$m['origin']} = ?
      AND {$m['destination']} = ? AND {$m['weight']} = ? AND {$m['courier']} = ?
      AND {$m['expires']} $comparison UTC_TIMESTAMP() ORDER BY {$m['expires']} DESC LIMIT 1");
    $statement->execute($route);
    $value = $statement->fetchColumn();
    $decoded = is_string($value) ? json_decode($value, true) : null;
    return is_array($decoded['data'] ?? null) ? $decoded : null;
  }

  private function save(array $route, array $response): void
  {
    $m = $this->mapping;
    $json = json_encode($response, JSON_THROW_ON_ERROR);
    $update = $this->db->prepare("UPDATE {$m['table']} SET {$m['response']} = ?, {$m['expires']} = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY)
      WHERE {$m['origin']} = ? AND {$m['destination']} = ? AND {$m['weight']} = ? AND {$m['courier']} = ?");
    $update->execute([$json, ...$route]);
    if ($update->rowCount() === 0)
    {
      $this->db->prepare("INSERT INTO {$m['table']} ({$m['origin']}, {$m['destination']}, {$m['weight']}, {$m['courier']},
        {$m['response']}, {$m['expires']}) VALUES (?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY))")
        ->execute([...$route, $json]);
    }
  }

  private function result(array $response, array $route, string $source): array
  {
    $rates = [];
    foreach ($response['data'] as $item)
    {
      $cost = filter_var($item['cost'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
      $service = $item['service'] ?? '';
      if ($cost !== false && is_string($service) && $service !== '')
      {
        $rates[] = ['code' => $route[3], 'name' => (string) ($item['name'] ?? strtoupper($route[3])),
          'service' => $service, 'cost' => $cost, 'eta' => (string) ($item['etd'] ?? '')];
      }
    }
    return ['source' => $source, 'originPostalCode' => $route[0], 'destinationPostalCode' => $route[1],
      'weightKg' => $route[2], 'courier' => $route[3], 'rates' => $rates];
  }
}
