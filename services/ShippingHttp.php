<?php
declare(strict_types=1);

namespace RylvaGreen\Shipping;

use PDO;
use RylvaGreen\Http\HttpException;

final class ShippingHttp
{
  public static function identifier(string $name): string
  {
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/D', $name))
    {
      throw new \InvalidArgumentException('Invalid shipping database mapping.');
    }
    return chr(96) . $name . chr(96);
  }

  public static function locked(PDO $connection, string $key, callable $operation): mixed
  {
    $name = 'shipping:' . substr(hash('sha256', $key), 0, 50);
    $statement = $connection->prepare('SELECT GET_LOCK(?, 3)');
    $statement->execute([$name]);
    if ((int) $statement->fetchColumn() !== 1)
    {
      throw new HttpException(503, 'SHIPPING_BUSY', 'Permintaan kurir sedang diproses. Coba lagi sebentar.');
    }
    try
    {
      return $operation();
    }
    finally
    {
      $connection->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
    }
  }

  public static function request(string $method, string $url, array $headers, ?array $form = null): array
  {
    if (!function_exists('curl_init'))
    {
      throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'cURL belum tersedia untuk layanan kurir.');
    }
    $buffer = '';
    $handle = curl_init($url);
    curl_setopt_array($handle, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 12,
      CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true,
      CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_HTTPHEADER => ['Accept: application/json', ...$headers],
      CURLOPT_WRITEFUNCTION => static function ($stream, string $data) use (&$buffer): int
      {
        if (strlen($buffer) + strlen($data) > 1024 * 1024)
        {
          return 0;
        }
        $buffer .= $data;
        return strlen($data);
      }]);
    if ($form !== null)
    {
      curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($form, '', '&', PHP_QUERY_RFC3986));
    }
    $success = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if ($success === false)
    {
      throw new HttpException(503, 'SHIPPING_UNAVAILABLE', 'Penyedia kurir belum dapat dihubungi.');
    }
    return ['status' => $status, 'body' => json_decode($buffer, true)];
  }
}
