<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Audit\Services;

use LogicException;
use PDO;
use RylvaGreen\Domain\Notifications\NotificationEvents;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use Throwable;

/**
 * Satu-satunya penulis log_audit (BR-12, SEC-14, Bagian 13.3).
 *
 * Rantai hash dihitung oleh trigger trg_log_audit_sebelum_insert dari baris terakhir.
 * Trigger tidak dapat melihat baris transaksi lain yang belum commit, sehingga dua penulis
 * serentak dapat mencabangkan rantai. Layanan ini menyerialkan penulis dengan kunci
 * GET_LOCK yang diambil SEBELUM transaksi dimulai dan dilepas SESUDAH commit/rollback.
 * Entri audit pada run() ikut atomik dengan perubahan bisnis yang sama.
 */
final class AuditLogService
{
  public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

  private const ENTRY_KEYS = ['actorType', 'actorId', 'role', 'action', 'objectType', 'objectId',
    'before', 'after', 'reason', 'result', 'requestId', 'ip'];
  private const ACTOR_TYPES = ['PENGGUNA', 'SISTEM', 'GATEWAY_PEMBAYARAN', 'KURIR'];
  private const RESULTS = ['BERHASIL', 'GAGAL', 'DITOLAK'];
  private const ROLES = ['CUSTOMER', 'ADMIN', 'SUPERADMIN', 'SYSTEM', 'GATEWAY', 'ANONIM'];
  private const MAX_SNAPSHOT_BYTES = 16384;
  private const FORBIDDEN_KEY_PATTERN = '/(password|sandi|secret|rahasia|token|hash|cadangan|otp|api_key|authorization|cookie)/i';

  private bool $locked = false;
  private ?string $lockName = null;

  public function __construct(private readonly PDO $connection, private readonly int $lockTimeoutSeconds = 10)
  {
  }

  /**
   * Menjalankan operasi bisnis dan entri audit dalam satu transaksi berantai.
   * Operasi menerima koneksi dan fungsi pencatat: fn (array $entry): array{id:int, hash:string}.
   * Jika operasi melempar, perubahan bisnis dan entri audit di dalamnya ikut dibatalkan.
   */
  public function run(callable $operation): mixed
  {
    if ($this->locked || $this->connection->inTransaction())
    {
      throw new LogicException('AuditLogService::run harus dipanggil di luar transaksi dan tidak boleh bertingkat.');
    }
    $this->acquireLock();
    try
    {
      return (new TransactionManager($this->connection))->run(
        fn (PDO $connection): mixed => $operation($connection, fn (array $entry): array => $this->insert($entry))
      );
    }
    finally
    {
      $this->releaseLock();
    }
  }

  /**
   * Mencatat satu entri dalam transaksi singkat sendiri, mis. penolakan setelah rollback bisnis.
   */
  public function recordStandalone(array $entry): array
  {
    return $this->run(static fn (PDO $connection, callable $record): array => $record($entry));
  }

  /**
   * Untuk hasil GAGAL/DITOLAK yang tidak boleh menutupi kesalahan aslinya.
   * Kesalahan pemrograman tetap dilempar; kegagalan penyimpanan hanya dicatat generik.
   */
  public function recordBestEffort(array $entry): void
  {
    try
    {
      $this->recordStandalone($entry);
    }
    catch (LogicException $error)
    {
      throw $error;
    }
    catch (Throwable)
    {
      error_log('AUDIT_WRITE_FAILED');
    }
  }

  private function insert(array $entry): array
  {
    if (!$this->locked)
    {
      throw new LogicException('Entri audit hanya boleh ditulis ketika kunci rantai dipegang.');
    }
    $unknown = array_diff(array_keys($entry), self::ENTRY_KEYS);
    if ($unknown !== [])
    {
      throw new LogicException('Bidang entri audit tidak dikenal: ' . implode(', ', $unknown));
    }
    $actorType = $entry['actorType'] ?? 'PENGGUNA';
    $actorId = $entry['actorId'] ?? null;
    $role = $entry['role'] ?? '';
    $this->validateActor($actorType, $actorId, $role);
    $action = $entry['action'] ?? '';
    if (!is_string($action) || preg_match('/^[A-Z][A-Z0-9_]{2,99}$/D', $action) !== 1)
    {
      throw new LogicException('Kode tindakan audit harus UPPER_SNAKE_CASE.');
    }
    $objectType = $entry['objectType'] ?? '';
    if (!is_string($objectType) || preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $objectType) !== 1)
    {
      throw new LogicException('Jenis objek audit harus berupa nama entitas snake_case.');
    }
    $objectId = (string) ($entry['objectId'] ?? '');
    if (preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $objectId) !== 1)
    {
      throw new LogicException('ID objek audit tidak valid.');
    }
    $result = $entry['result'] ?? 'BERHASIL';
    if (!in_array($result, self::RESULTS, true))
    {
      throw new LogicException('Hasil tindakan audit tidak dikenal.');
    }
    $statement = $this->connection->prepare('CALL audit_append(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $statement->execute([$actorType, $actorId, $role, $action, $objectType, $objectId,
      $this->snapshot($entry['before'] ?? null), $this->snapshot($entry['after'] ?? null),
      $this->reason($entry['reason'] ?? null), $result, $this->ip($entry['ip'] ?? null),
      $this->requestId($entry['requestId'] ?? null)]);
    // Drain CALL's trailing result before another statement (PDO native prepares).
    $statement->closeCursor();
    $id = (int) $this->connection->query('SELECT LAST_INSERT_ID()')->fetchColumn();
    $read = $this->connection->prepare('SELECT hash_entri FROM vw_log_audit WHERE id = ?');
    $read->execute([$id]);
    $hash = $read->fetchColumn();
    if (!is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1 || $hash === self::GENESIS_HASH)
    {
      throw new LogicException('Trigger rantai hash log_audit tidak aktif.');
    }
    (new NotificationEvents($this->connection))->audit($entry, $id);
    return ['id' => $id, 'hash' => $hash];
  }

  private function validateActor(mixed $actorType, mixed $actorId, mixed $role): void
  {
    if (!in_array($actorType, self::ACTOR_TYPES, true) || !in_array($role, self::ROLES, true))
    {
      throw new LogicException('Pelaku atau peran audit tidak dikenal.');
    }
    if ($actorType === 'PENGGUNA')
    {
      if (($actorId === null) !== ($role === 'ANONIM') || ($actorId !== null && !is_int($actorId)))
      {
        throw new LogicException('Pelaku pengguna wajib memiliki ID akun; hanya peran ANONIM tanpa ID.');
      }
      if ($role === 'SYSTEM' || $role === 'GATEWAY')
      {
        throw new LogicException('Peran sistem tidak boleh dipakai oleh pelaku pengguna.');
      }
      return;
    }
    if ($actorId !== null || $role !== ($actorType === 'SISTEM' ? 'SYSTEM' : 'GATEWAY'))
    {
      throw new LogicException('Pelaku sistem/gateway tidak memiliki ID akun dan memakai peran SYSTEM/GATEWAY.');
    }
  }

  private function snapshot(mixed $value): ?string
  {
    if ($value === null)
    {
      return null;
    }
    if (!is_array($value))
    {
      throw new LogicException('Snapshot audit harus berupa array atau null.');
    }
    $this->rejectSensitiveKeys($value);
    $json = json_encode($value === [] ? new \stdClass() : $value,
      JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (strlen($json) > self::MAX_SNAPSHOT_BYTES)
    {
      throw new LogicException('Snapshot audit melebihi batas ukuran.');
    }
    return $json;
  }

  private function rejectSensitiveKeys(array $value): void
  {
    foreach ($value as $key => $item)
    {
      if (is_string($key) && preg_match(self::FORBIDDEN_KEY_PATTERN, $key) === 1)
      {
        throw new LogicException('Snapshot audit tidak boleh memuat kunci rahasia: ' . $key);
      }
      if (is_array($item))
      {
        $this->rejectSensitiveKeys($item);
      }
    }
  }

  private function reason(mixed $reason): ?string
  {
    if ($reason === null)
    {
      return null;
    }
    $reason = is_string($reason) ? trim($reason) : '';
    if ($reason === '' || mb_strlen($reason) > 500 || !mb_check_encoding($reason, 'UTF-8')
      || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $reason) === 1)
    {
      throw new LogicException('Alasan audit harus berupa teks 1–500 karakter tanpa karakter kontrol.');
    }
    return $reason;
  }

  private function ip(mixed $ip): string
  {
    $candidate = is_string($ip) ? $ip : ClientIpResolver::resolve();
    return filter_var($candidate, FILTER_VALIDATE_IP) === false ? '0.0.0.0' : $candidate;
  }

  private function requestId(mixed $requestId): ?string
  {
    // ID dapat berasal dari header klien; nilai di luar bentuk aman dibuang, bukan disimpan.
    return is_string($requestId) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $requestId) === 1 ? $requestId : null;
  }

  private function acquireLock(): void
  {
    $this->lockName ??= 'rylva-audit-' . substr(hash('sha256',
      (string) $this->connection->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
    $statement = $this->connection->prepare('SELECT GET_LOCK(?, ?)');
    $statement->execute([$this->lockName, max(0, $this->lockTimeoutSeconds)]);
    $acquired = (int) $statement->fetchColumn() === 1;
    $statement->closeCursor();
    if (!$acquired)
    {
      throw new HttpException(503, 'AUDIT_BUSY', 'Pencatatan audit sedang sibuk. Coba lagi sebentar.');
    }
    $this->locked = true;
  }

  private function releaseLock(): void
  {
    $this->locked = false;
    try
    {
      $statement = $this->connection->prepare('SELECT RELEASE_LOCK(?)');
      $statement->execute([$this->lockName]);
      $statement->closeCursor();
    }
    catch (Throwable)
    {
      // Kunci dilepas otomatis saat koneksi ditutup; jangan menutupi kesalahan operasi.
    }
  }
}
