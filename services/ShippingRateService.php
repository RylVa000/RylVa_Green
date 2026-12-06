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

  public function getRates(string $destinationPostalCode, int $weightGram, string $courier, ?int $destinationId = null): array
  {
    $resolution = $this->resolveRoute($destinationPostalCode, $destinationId);
    return isset($resolution['route']) ? $this->ratesFor($resolution['route'], $weightGram, $courier)
      : ['source' => 'area_selection', ...$resolution];
  }

  public function ratesFor(array $route, int $weightGram, string $courier, bool $cacheOnly = false): ?array
  {
    $courier = strtolower(trim($courier));
    if (!$this->config['ratesEnabled'])
    {
      throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Cek ongkir RajaOngkir belum diaktifkan.');
    }
    if (!isset($this->config['courierAliases'][$courier]) || $weightGram < 1 || $weightGram > 1000000)
    {
      throw new HttpException(422, 'INVALID_SHIPPING_INPUT', 'Kurir atau berat paket tidak valid.');
    }
    $route['weight'] = max(1, (int) ceil($weightGram / 1000));
    $route['courier'] = $this->config['courierAliases'][$courier];
    $cached = $this->cached($route, false);
    if ($cached !== null || $cacheOnly)
    {
      return $cached === null ? null : $this->result($cached, $route, 'cache');
    }
    return ShippingHttp::locked($this->db, 'rates:' . implode(':', $this->rateKey($route)), function () use ($route): array
    {
      $cached = $this->cached($route, false);
      if ($cached !== null)
      {
        return $this->result($cached, $route, 'cache');
      }
      try
      {
        $fresh = $this->request('POST', '/calculate/domestic-cost', [
          'origin' => $route['originId'], 'destination' => $route['destinationId'],
          'weight' => $route['weight'] * 1000, 'courier' => $route['courier'], 'price' => 'lowest']);
        $result = $this->result($fresh, $route, 'api');
        if ($fresh['data'] !== [] && $result['rates'] === [])
        {
          throw new HttpException(502, 'SHIPPING_PROVIDER_RESPONSE', 'Rincian tarif yang dikirim RajaOngkir tidak dapat dibaca.');
        }
        $this->save($route, $fresh);
        return $result;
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

  public function getCachedRates(string $destinationPostalCode, int $weightGram, string $courier, ?int $destinationId = null): ?array
  {
    $resolution = $this->resolveRoute($destinationPostalCode, $destinationId, cacheOnly: true);
    return isset($resolution['route']) ? $this->ratesFor($resolution['route'], $weightGram, $courier, true) : null;
  }

  public function resolveRoute(string $destinationPostalCode, ?int $destinationId = null, ?array $address = null,
    bool $cacheOnly = false): array
  {
    $origin = $this->postcode($this->config['originPostalCode']);
    $destination = $this->postcode($destinationPostalCode);
    $area = null;
    if ($destinationId !== null && $address !== null)
    {
      // A checkout quote must use an area belonging to the saved postal code.
      $area = array_column($this->areas($destination, $cacheOnly), null, 'id')[$destinationId] ?? null;
      if ($area === null)
      {
        throw new HttpException(422, 'SHIPPING_AREA_MISMATCH', 'Pilih area yang sesuai dengan kode pos alamat pengiriman.');
      }
    }
    $destinationId ??= self::areaId($this->config['destinationIds'][$destination] ?? null);
    if ($destinationId === null)
    {
      $areas = $this->areas($destination, $cacheOnly);
      if ($areas === [])
      {
        throw new HttpException(422, 'SHIPPING_DESTINATION_UNRESOLVED', 'Kode pos tujuan belum ditemukan di RajaOngkir.');
      }
      $area = count($areas) === 1 ? $areas[0] : $this->matchArea($areas, $address);
      if ($area === null)
      {
        return ['need_area_selection' => true, 'areas' => array_map(static fn (array $option): array =>
          ['id' => $option['id'], 'label' => $option['label']], $areas)];
      }
      $destinationId = $area['id'];
    }
    $originId = self::areaId($this->config['originDestinationId']) ?? ($this->areas($origin, $cacheOnly)[0]['id'] ?? null);
    if ($originId === null)
    {
      throw new HttpException(503, 'SHIPPING_ORIGIN_UNAVAILABLE', 'Kode pos gudang asal belum ditemukan di RajaOngkir.');
    }
    return ['route' => ['origin' => $origin, 'destination' => $destination,
      'originId' => $originId, 'destinationId' => $destinationId], 'area' => $area];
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

  private static function areaId(mixed $value): ?int
  {
    if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value))
    {
      return null;
    }
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $id === false ? null : $id;
  }

  private function areas(string $postcode, bool $cacheOnly): array
  {
    $cached = $this->cachedAreas($postcode);
    if ($cached !== null)
    {
      return $cached;
    }
    if ($cacheOnly)
    {
      throw new HttpException(409, 'CHECKOUT_CHANGED', 'Pilihan area perlu dimuat ulang. Perbarui rincian pengiriman.');
    }
    return ShippingHttp::locked($this->db, 'areas:' . $postcode, function () use ($postcode): array
    {
      $cached = $this->cachedAreas($postcode);
      if ($cached !== null)
      {
        return $cached;
      }
      try
      {
        $response = $this->request('GET', '/destination/domestic-destination?'
          . http_build_query(['search' => $postcode, 'limit' => 100, 'offset' => 0]));
      }
      catch (HttpException $error)
      {
        $expired = $error->errorCode === 'SHIPPING_QUOTA' ? $this->cachedAreas($postcode, true) : null;
        if ($expired !== null)
        {
          return $expired;
        }
        throw $error;
      }
      $areas = [];
      foreach ($response['data'] as $item)
      {
        if (!is_array($item) || (!is_int($item['zip_code'] ?? null) && !is_string($item['zip_code'] ?? null)))
        {
          continue;
        }
        $id = self::areaId($item['id'] ?? null);
        if ($id === null || (string) $item['zip_code'] !== $postcode || isset($areas[$id]))
        {
          continue;
        }
        $fields = [];
        foreach (['village' => 'subdistrict_name', 'district' => 'district_name',
          'city' => 'city_name', 'province' => 'province_name'] as $field => $providerField)
        {
          $fields[$field] = is_string($item[$providerField] ?? null) ? mb_substr(trim($item[$providerField]), 0, 100) : '';
        }
        $names = implode(', ', array_filter($fields));
        $label = $names === '' && is_string($item['label'] ?? null) ? mb_substr($item['label'], 0, 400)
          : trim($names . ' (' . $postcode . ')');
        $areas[$id] = ['id' => $id, 'label' => $label, ...$fields];
      }
      $areas = array_values($areas);
      $days = $areas === [] ? 1 : 30;
      $this->db->prepare("INSERT INTO cache_area_ongkir (kode_pos, daftar_area_json, kedaluwarsa_pada)
        VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL $days DAY))
        ON DUPLICATE KEY UPDATE daftar_area_json = VALUES(daftar_area_json), kedaluwarsa_pada = VALUES(kedaluwarsa_pada)")
        ->execute([$postcode, json_encode($areas, JSON_THROW_ON_ERROR)]);
      return $areas;
    });
  }

  private function cachedAreas(string $postcode, bool $expired = false): ?array
  {
    $comparison = $expired ? '<=' : '>';
    $statement = $this->db->prepare("SELECT daftar_area_json FROM cache_area_ongkir
      WHERE kode_pos = ? AND kedaluwarsa_pada $comparison UTC_TIMESTAMP()");
    $statement->execute([$postcode]);
    $value = $statement->fetchColumn();
    $areas = is_string($value) ? json_decode($value, true) : null;
    return is_array($areas) && array_is_list($areas) ? $areas : null;
  }

  private function matchArea(array $areas, ?array $address): ?array
  {
    $normalize = static function (string $text): string
    {
      return preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower($text));
    };
    $city = static fn (string $text): string => preg_replace('/^(?:kabupaten|kab\.?|kota)\s+/iu', '', trim($text));
    $expected = array_filter(['village' => $normalize($address['village'] ?? ''),
      'district' => $normalize($address['district'] ?? ''), 'city' => $normalize($city($address['city'] ?? ''))]);
    if (!isset($expected['city']) || (!isset($expected['village']) && !isset($expected['district'])))
    {
      return null;
    }
    $matches = array_values(array_filter($areas, static function (array $area) use ($expected, $normalize, $city): bool
    {
      foreach ($expected as $field => $value)
      {
        $actual = $field === 'city' ? $city($area[$field]) : $area[$field];
        if ($normalize($actual) !== $value)
        {
          return false;
        }
      }
      return true;
    }));
    return count($matches) === 1 ? $matches[0] : null;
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
    $status = $response['status'];
    $meta = filter_var($body['meta']['code'] ?? $status, FILTER_VALIDATE_INT);
    $message = $body['meta']['message'] ?? '';
    if ($status === 429 || $meta === 429 || (is_string($message) && preg_match('/kuota|quota|rate.limit|limit.exceeded/i', $message)))
    {
      throw new HttpException(429, 'SHIPPING_QUOTA', 'Kuota RajaOngkir sedang habis.');
    }
    if (in_array($status, [401, 403], true) || in_array($meta, [401, 403], true))
    {
      throw new HttpException(503, 'SHIPPING_PROVIDER_AUTH', 'RajaOngkir menolak akses aplikasi. Periksa izin API tarif.');
    }
    if (in_array($status, [400, 422], true) || in_array($meta, [400, 422], true))
    {
      throw new HttpException(502, 'SHIPPING_PROVIDER_REQUEST', 'RajaOngkir menolak rincian rute atau kurir.');
    }
    if ($method === 'GET' && ($status === 404 || $meta === 404))
    {
      return ['data' => []];
    }
    if ($status !== 200 || $meta !== 200)
    {
      throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Tarif dari RajaOngkir belum dapat dimuat.');
    }
    if (!is_array($body['data'] ?? null) || !array_is_list($body['data']))
    {
      throw new HttpException(502, 'SHIPPING_PROVIDER_RESPONSE', 'Respons tarif RajaOngkir tidak dapat dibaca.');
    }
    return $body;
  }

  private function cached(array $route, bool $expired): ?array
  {
    $m = $this->mapping;
    $comparison = $expired ? '<=' : '>';
    $statement = $this->db->prepare("SELECT {$m['response']} FROM {$m['table']} WHERE {$m['originId']} = ?
      AND {$m['destinationId']} = ? AND {$m['weight']} = ? AND {$m['courier']} = ?
      AND {$m['expires']} $comparison UTC_TIMESTAMP()");
    $statement->execute($this->rateKey($route));
    $value = $statement->fetchColumn();
    $decoded = is_string($value) ? json_decode($value, true) : null;
    return is_array($decoded['data'] ?? null) && array_is_list($decoded['data']) ? $decoded : null;
  }

  private function save(array $route, array $response): void
  {
    $m = $this->mapping;
    $json = json_encode($response, JSON_THROW_ON_ERROR);
    $this->db->prepare("INSERT INTO {$m['table']} ({$m['origin']}, {$m['destination']}, {$m['originId']}, {$m['destinationId']},
      {$m['weight']}, {$m['courier']}, {$m['response']}, {$m['expires']})
      VALUES (?, ?, ?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY))
      ON DUPLICATE KEY UPDATE {$m['response']} = VALUES({$m['response']}), {$m['expires']} = VALUES({$m['expires']})")
      ->execute([$route['origin'], $route['destination'], ...$this->rateKey($route), $json]);
  }

  private function rateKey(array $route): array
  {
    return [$route['originId'], $route['destinationId'], $route['weight'], $route['courier']];
  }

  private function result(array $response, array $route, string $source): array
  {
    $rates = [];
    foreach ($response['data'] as $item)
    {
      if (!is_array($item))
      {
        continue;
      }
      $cost = filter_var($item['cost'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
      $service = $item['service'] ?? '';
      if ($cost !== false && is_string($service) && $service !== '')
      {
        $rates[] = ['code' => $route['courier'], 'name' => is_string($item['name'] ?? null) ? $item['name'] : strtoupper($route['courier']),
          'service' => $service, 'cost' => $cost, 'eta' => is_string($item['etd'] ?? null) ? $item['etd'] : ''];
      }
    }
    return ['source' => $source, 'originPostalCode' => $route['origin'], 'destinationPostalCode' => $route['destination'],
      'origin_destination_id' => $route['originId'], 'destination_id' => $route['destinationId'],
      'weightKg' => $route['weight'], 'courier' => $route['courier'], 'rates' => $rates];
  }
}
