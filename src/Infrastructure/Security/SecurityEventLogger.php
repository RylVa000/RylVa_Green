<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Security;

use PDO;
use RylvaGreen\Http\Request;

final class SecurityEventLogger
{
  public function __construct(private readonly PDO $connection)
  {
  }

  public function record(string $event, Request $request, ?int $accountId = null, array $context = [], string $level = 'WARNING'): void
  {
    if (!in_array($level, ['INFO', 'WARNING', 'ERROR', 'CRITICAL'], true))
    {
      throw new \InvalidArgumentException('Unknown security event level.');
    }
    $context = array_intersect_key($context, array_flip(['rule', 'code', 'field', 'channel']));
    $statement = $this->connection->prepare('INSERT INTO log_peristiwa_keamanan
      (id_permintaan, jenis_peristiwa, akun_pengguna_id, alamat_ip_klien,
       rute_atau_endpoint, metode_http, rincian_konteks, tingkat_keparahan) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $statement->execute([$request->headers['x-request-id'] ?? bin2hex(random_bytes(8)), $event, $accountId,
      ClientIpResolver::resolve(), $request->path, $request->method, json_encode($context, JSON_THROW_ON_ERROR), $level]);
  }
}
