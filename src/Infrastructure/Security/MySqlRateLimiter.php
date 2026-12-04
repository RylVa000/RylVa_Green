<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Security;

use InvalidArgumentException;
use PDO;

final class MySqlRateLimiter
{
  public function __construct(private readonly PDO $connection, private readonly string $secret)
  {
    if (strlen($secret) < 32)
    {
      throw new InvalidArgumentException('A private rate-limit key is required.');
    }
  }

  public function consume(string $rule, string $subject, int $limit, int $seconds, ?int $now = null): array
  {
    if (!preg_match('/^RL-[0-9]{2}$/D', $rule) || $subject === '' || strlen($subject) > 512
      || $limit < 1 || $seconds < 1 || $seconds > 86400)
    {
      throw new InvalidArgumentException('Rate-limit policy is invalid.');
    }
    $now ??= time();
    $window = intdiv($now, $seconds) * $seconds;
    $key = hash_hmac('sha256', $rule . '|' . $seconds . '|' . $subject, $this->secret);
    $statement = $this->connection->prepare('INSERT INTO batas_laju_permintaan
      (kunci_batas_laju, awal_jendela_waktu, kode_aturan_rl, jumlah_permintaan)
      VALUES (?, ?, ?, LAST_INSERT_ID(1))
      ON DUPLICATE KEY UPDATE jumlah_permintaan = LAST_INSERT_ID(jumlah_permintaan + 1)');
    $statement->execute([$key, $window, $rule]);
    $hits = (int) $this->connection->query('SELECT LAST_INSERT_ID()')->fetchColumn();
    return ['allowed' => $hits <= $limit, 'remaining' => max(0, $limit - $hits),
      'retryAfter' => max(1, $window + $seconds - $now), 'hits' => $hits];
  }

  public function inspect(string $rule, string $subject, int $seconds): array
  {
    $now = time();
    $window = intdiv($now, $seconds) * $seconds;
    $statement = $this->connection->prepare('SELECT jumlah_permintaan FROM batas_laju_permintaan
      WHERE kunci_batas_laju = ? AND awal_jendela_waktu = ?');
    $statement->execute([hash_hmac('sha256', $rule . '|' . $seconds . '|' . $subject, $this->secret), $window]);
    return ['hits' => (int) $statement->fetchColumn(), 'retryAfter' => max(1, $window + $seconds - $now)];
  }

  public function reset(string $rule, string $subject, int $seconds): void
  {
    $statement = $this->connection->prepare('DELETE FROM batas_laju_permintaan WHERE kunci_batas_laju = ?');
    $statement->execute([hash_hmac('sha256', $rule . '|' . $seconds . '|' . $subject, $this->secret)]);
  }
}
