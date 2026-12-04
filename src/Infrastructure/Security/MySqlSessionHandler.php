<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Security;

use InvalidArgumentException;
use PDO;
use RylvaGreen\Http\HttpException;
use RuntimeException;
use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;

final class MySqlSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
  private ?string $lockName = null;

  public function __construct(
    private readonly PDO $connection,
    private readonly string $channel,
    private readonly string $ip,
    private readonly string $userAgent
  )
  {
    if (!in_array($channel, ['PELANGGAN', 'STAF'], true) || !filter_var($ip, FILTER_VALIDATE_IP))
    {
      throw new InvalidArgumentException('Session channel or client address is invalid.');
    }
  }

  public function open(string $path, string $name): bool
  {
    return true;
  }

  public function close(): bool
  {
    if ($this->lockName !== null)
    {
      $statement = $this->connection->prepare('SELECT RELEASE_LOCK(?)');
      $statement->execute([$this->lockName]);
      $this->lockName = null;
    }
    return true;
  }

  public function validateId(string $id): bool
  {
    return $this->findValid($id) !== false;
  }

  public function read(string $id): string|false
  {
    $this->acquireLock($id);
    $row = $this->findValid($id);
    if ($row === false || $row['muatan_sesi'] === null)
    {
      return '';
    }
    $payload = @unserialize((string) $row['muatan_sesi'], ['allowed_classes' => false, 'max_depth' => 16]);
    return is_array($payload) && $this->validPayload($payload) ? serialize($payload) : '';
  }

  public function write(string $id, string $data): bool
  {
    if (strlen($data) > 65536)
    {
      throw new RuntimeException('Session payload exceeds the allowed size.');
    }
    $this->acquireLock($id);
    $now = time();
    $role = $_SESSION['role'] ?? 'CUSTOMER';
    $created = (int) ($_SESSION['issuedAt'] ?? $now);
    $idle = $this->channel === 'PELANGGAN' ? 14 * 86400 : ($role === 'SUPERADMIN' ? 900 : 1800);
    $absolute = $this->channel === 'PELANGGAN' ? $now + $idle : $created + ($role === 'SUPERADMIN' ? 14400 : 28800);
    $expires = min($now + $idle, $absolute);
    $accountId = $_SESSION['accountId'] ?? null;
    if ($accountId !== null && (!is_int($accountId) || $accountId < 1))
    {
      throw new RuntimeException('Session account identity is invalid.');
    }
    $csrf = CsrfTokenManager::issue($_SESSION);
    $statement = $this->connection->prepare('INSERT INTO sesi_login
      (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi, token_csrf_sesi,
       alamat_ip_awal, prefiks_ip_terakhir, hash_agen_pengguna, info_agen_pengguna,
       status_mfa_terverifikasi, waktu_dibuat, waktu_terlihat_terakhir, waktu_kedaluwarsa, muatan_sesi)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
      ON DUPLICATE KEY UPDATE
        akun_pengguna_id = IF(waktu_dicabut IS NULL, VALUES(akun_pengguna_id), akun_pengguna_id),
        token_csrf_sesi = IF(waktu_dicabut IS NULL, VALUES(token_csrf_sesi), token_csrf_sesi),
        prefiks_ip_terakhir = IF(waktu_dicabut IS NULL, VALUES(prefiks_ip_terakhir), prefiks_ip_terakhir),
        status_mfa_terverifikasi = IF(waktu_dicabut IS NULL, VALUES(status_mfa_terverifikasi), 0),
        waktu_terlihat_terakhir = IF(waktu_dicabut IS NULL, VALUES(waktu_terlihat_terakhir), waktu_terlihat_terakhir),
        waktu_kedaluwarsa = IF(waktu_dicabut IS NULL, VALUES(waktu_kedaluwarsa), waktu_kedaluwarsa),
        muatan_sesi = IF(waktu_dicabut IS NULL, VALUES(muatan_sesi), NULL)');
    $statement->execute([hash('sha256', $id), $accountId, $this->channel, $csrf, $this->ip,
      $this->ipPrefix(), hash('sha256', $this->userAgent), mb_substr($this->userAgent, 0, 255),
      !empty($_SESSION['mfaVerified']) ? 1 : 0, gmdate('Y-m-d H:i:s', $created), gmdate('Y-m-d H:i:s', $now),
      gmdate('Y-m-d H:i:s', $expires), $data]);
    return true;
  }

  public function updateTimestamp(string $id, string $data): bool
  {
    return $this->write($id, $data);
  }

  public function destroy(string $id): bool
  {
    $statement = $this->connection->prepare("UPDATE sesi_login
      SET waktu_dicabut = UTC_TIMESTAMP(), alasan_pencabutan = 'LOGOUT', muatan_sesi = NULL
      WHERE hash_id_sesi = ? AND jenis_kanal_sesi = ?");
    $statement->execute([hash('sha256', $id), $this->channel]);
    return true;
  }

  public function gc(int $maxLifetime): int|false
  {
    // Retention and deletion are handled by the scheduled application purge.
    return 0;
  }

  private function findValid(string $id): array|false
  {
    if (!preg_match('/^[A-Za-z0-9,-]{22,128}$/D', $id))
    {
      return false;
    }
    $statement = $this->connection->prepare("SELECT s.* FROM sesi_login s
      LEFT JOIN akun_pengguna a ON a.id = s.akun_pengguna_id
      WHERE s.hash_id_sesi = ? AND s.jenis_kanal_sesi = ? AND s.waktu_dicabut IS NULL
        AND s.waktu_kedaluwarsa > UTC_TIMESTAMP()
        AND (s.akun_pengguna_id IS NULL OR (a.status_akun = 'AKTIF'
          AND ((s.jenis_kanal_sesi = 'PELANGGAN' AND a.peran = 'CUSTOMER')
            OR (s.jenis_kanal_sesi = 'STAF' AND a.peran IN ('ADMIN', 'SUPERADMIN')))))");
    $statement->execute([hash('sha256', $id), $this->channel]);
    return $statement->fetch(PDO::FETCH_ASSOC);
  }

  private function acquireLock(string $id): void
  {
    $name = 'rg_session_' . substr(hash('sha256', $this->channel . $id), 0, 48);
    if ($this->lockName === $name)
    {
      return;
    }
    $this->close();
    $statement = $this->connection->prepare('SELECT GET_LOCK(?, 5)');
    $statement->execute([$name]);
    if ((int) $statement->fetchColumn() !== 1)
    {
      throw new HttpException(503, 'SESSION_BUSY', 'Sesi sedang digunakan. Coba lagi sebentar.', [], ['Retry-After' => '1']);
    }
    $this->lockName = $name;
  }

  private function ipPrefix(): string
  {
    $packed = inet_pton($this->ip);
    $prefix = strlen($packed) === 4 ? substr($packed, 0, 3) . "\0" : substr($packed, 0, 8) . str_repeat("\0", 8);
    return inet_ntop($prefix);
  }

  private function validPayload(mixed $value, int $depth = 0): bool
  {
    if ($depth > 16)
    {
      return false;
    }
    if (!is_array($value))
    {
      return is_scalar($value) || $value === null;
    }
    foreach ($value as $item)
    {
      if (!$this->validPayload($item, $depth + 1))
      {
        return false;
      }
    }
    return true;
  }
}
