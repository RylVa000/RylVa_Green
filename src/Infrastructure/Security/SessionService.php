<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Security;

use PDO;
use RylvaGreen\Http\HttpException;

final class SessionService
{
  private MySqlSessionHandler $handler;

  public function __construct(private readonly PDO $connection, private readonly string $channel)
  {
    $this->handler = new MySqlSessionHandler($connection, $channel, ClientIpResolver::resolve(), $_SERVER['HTTP_USER_AGENT'] ?? '');
  }

  public function start(): void
  {
    if (session_status() === PHP_SESSION_ACTIVE)
    {
      return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_probability', '0');
    ini_set('session.lazy_write', '0');
    ini_set('session.serialize_handler', 'php_serialize');
    session_name($this->channel === 'STAF' ? '__Host-rg_staff' : '__Host-rg_sid');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => true,
      'httponly' => true, 'samesite' => $this->channel === 'STAF' ? 'Strict' : 'Lax']);
    session_set_save_handler($this->handler, true);
    if (!session_start())
    {
      throw new HttpException(503, 'SESSION_UNAVAILABLE', 'Sesi belum dapat dimuat. Silakan coba lagi.');
    }
    if ($this->channel === 'PELANGGAN' && !isset($_SESSION['accountId']))
    {
      (new RememberedCustomerSession($this->connection))->restore($this->handler);
    }
    $_SESSION['issuedAt'] ??= time();
    CsrfTokenManager::issue($_SESSION);
  }

  public function authenticate(array $account, bool $mfaVerified = false, bool $remember = false): void
  {
    $this->start();
    if (($this->channel === 'PELANGGAN' && $account['peran'] !== 'CUSTOMER')
      || ($this->channel === 'STAF' && (!in_array($account['peran'], ['ADMIN', 'SUPERADMIN'], true) || !$mfaVerified)))
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Akses tidak diizinkan.');
    }
    if (!session_regenerate_id(true))
    {
      throw new HttpException(503, 'SESSION_UNAVAILABLE', 'Sesi belum dapat diperbarui. Silakan coba lagi.');
    }
    $_SESSION = ['accountId' => (int) $account['id'], 'role' => $account['peran'], 'issuedAt' => time(),
      'mfaVerified' => $mfaVerified, 'csrfToken' => bin2hex(random_bytes(32))];
    $this->close();
    $this->enforceConcurrentLimit($account);
    if ($this->channel === 'PELANGGAN')
    {
      $device = new RememberedCustomerSession($this->connection);
      if ($remember)
      {
        $device->remember();
      }
      else
      {
        $device->forget();
      }
    }
  }

  public function account(bool $requireMfa = true): array
  {
    $this->start();
    $accountId = $_SESSION['accountId'] ?? null;
    if (!is_int($accountId))
    {
      throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Masuk kembali untuk melanjutkan.');
    }
    $statement = $this->connection->prepare('SELECT id, peran, email, nama_lengkap, nomor_telepon, status_akun,
      status_mfa_aktif FROM akun_pengguna WHERE id = ?');
    $statement->execute([$accountId]);
    $account = $statement->fetch(PDO::FETCH_ASSOC);
    $allowed = $account !== false && $account['status_akun'] === 'AKTIF'
      && ($this->channel === 'PELANGGAN' ? $account['peran'] === 'CUSTOMER'
        : in_array($account['peran'], ['ADMIN', 'SUPERADMIN'], true));
    if (!$allowed || ($this->channel === 'STAF' && $requireMfa
      && (empty($_SESSION['mfaVerified']) || (int) $account['status_mfa_aktif'] !== 1)))
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Akses tidak diizinkan. Masuk kembali dengan akun yang sesuai.');
    }
    return $account;
  }

  public function logout(): void
  {
    $this->start();
    $_SESSION = [];
    session_destroy();
    if ($this->channel === 'PELANGGAN')
    {
      (new RememberedCustomerSession($this->connection))->forget();
    }
    setcookie(session_name(), '', ['expires' => 1, 'path' => '/', 'secure' => true, 'httponly' => true,
      'samesite' => $this->channel === 'STAF' ? 'Strict' : 'Lax']);
  }

  public function close(): void
  {
    if (session_status() === PHP_SESSION_ACTIVE)
    {
      try
      {
        if (!session_write_close())
        {
          throw new HttpException(503, 'SESSION_UNAVAILABLE', 'Sesi belum dapat disimpan. Silakan coba lagi.');
        }
      }
      catch (\PDOException)
      {
        throw new HttpException(503, 'SESSION_UNAVAILABLE', 'Sesi belum dapat disimpan. Silakan coba lagi.');
      }
    }
  }

  private function enforceConcurrentLimit(array $authenticated): void
  {
    $accountId = (int) $authenticated['id'];
    $this->connection->beginTransaction();
    try
    {
      $lock = $this->connection->prepare('SELECT id, peran, status_akun, status_mfa_aktif, hash_kata_sandi
        FROM akun_pengguna WHERE id = ? FOR UPDATE');
      $lock->execute([$accountId]);
      $latest = $lock->fetch(PDO::FETCH_ASSOC);
      if ($this->channel === 'STAF' && (!$latest || $latest['peran'] !== $authenticated['peran']
        || $latest['status_akun'] !== 'AKTIF' || !(bool) $latest['status_mfa_aktif']
        || !is_string($latest['hash_kata_sandi']) || !is_string($authenticated['hash_kata_sandi'] ?? null)
        || !hash_equals($latest['hash_kata_sandi'], $authenticated['hash_kata_sandi'])))
      {
        // Registration and password changes serialize on the account row. A change that
        // committed after MFA verification must also invalidate this late session.
        $cancel = $this->connection->prepare("UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP(),
          alasan_pencabutan = 'KEAMANAN_AKUN_BERUBAH', muatan_sesi = NULL WHERE hash_id_sesi = ? AND jenis_kanal_sesi = 'STAF'");
        $cancel->execute([hash('sha256', session_id())]);
        $this->connection->commit();
        throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Keamanan akun sudah berubah. Mulai kembali proses masuk staf.');
      }
      $read = $this->connection->prepare('SELECT id FROM sesi_login WHERE akun_pengguna_id = ?
        AND jenis_kanal_sesi = ? AND waktu_dicabut IS NULL AND waktu_kedaluwarsa > UTC_TIMESTAMP()
        ORDER BY waktu_dibuat DESC, id DESC FOR UPDATE');
      $read->execute([$accountId, $this->channel]);
      $limit = $this->channel === 'PELANGGAN' ? 5 : 2;
      $revoke = $this->connection->prepare("UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP(),
        alasan_pencabutan = 'BATAS_SESI_P44', muatan_sesi = NULL WHERE id = ?");
      foreach (array_slice($read->fetchAll(PDO::FETCH_COLUMN), $limit) as $id)
      {
        $revoke->execute([$id]);
      }
      $this->connection->commit();
    }
    catch (\Throwable $error)
    {
      if ($this->connection->inTransaction())
      {
        $this->connection->rollBack();
      }
      throw $error;
    }
  }
}
