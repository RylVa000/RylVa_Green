<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Security;

use PDO;
use RylvaGreen\Http\HttpException;

final class RememberedCustomerSession
{
  private const COOKIE = '__Host-rg_remember';
  private const LIFETIME = 14 * 86400;

  public function __construct(private readonly PDO $connection)
  {
  }

  public function remember(): void
  {
    $this->forget();
    $token = bin2hex(random_bytes(32));
    $expires = time() + self::LIFETIME;
    $insert = $this->connection->prepare("INSERT INTO perangkat_pelanggan_diingat
      (sesi_login_id, hash_token, waktu_kedaluwarsa)
      SELECT s.id, ?, ? FROM sesi_login s
      JOIN akun_pengguna a ON a.id = s.akun_pengguna_id
      WHERE s.hash_id_sesi = ? AND s.jenis_kanal_sesi = 'PELANGGAN'
        AND s.waktu_dicabut IS NULL AND s.waktu_kedaluwarsa > UTC_TIMESTAMP()
        AND a.peran = 'CUSTOMER' AND a.status_akun = 'AKTIF'");
    $insert->execute([hash('sha256', $token), gmdate('Y-m-d H:i:s', $expires), hash('sha256', session_id())]);
    if ($insert->rowCount() === 1)
    {
      $this->cookie($token, $expires);
    }
  }

  public function forget(): void
  {
    $hash = $this->cookieHash();
    if ($hash !== null)
    {
      $delete = $this->connection->prepare('DELETE FROM perangkat_pelanggan_diingat WHERE hash_token = ?');
      $delete->execute([$hash]);
    }
    if (isset($_COOKIE[self::COOKIE]))
    {
      $this->cookie('', 1);
    }
  }

  public function restore(MySqlSessionHandler $handler): void
  {
    $hash = $this->cookieHash();
    if ($hash === null)
    {
      return;
    }
    $lookup = $this->connection->prepare('SELECT s.akun_pengguna_id FROM perangkat_pelanggan_diingat p
      JOIN sesi_login s ON s.id = p.sesi_login_id WHERE p.hash_token = ?');
    $lookup->execute([$hash]);
    $accountId = $lookup->fetchColumn();
    if (!$accountId)
    {
      return;
    }

    $this->connection->beginTransaction();
    try
    {
      $account = $this->connection->prepare("SELECT id FROM akun_pengguna
        WHERE id = ? AND peran = 'CUSTOMER' AND status_akun = 'AKTIF' FOR UPDATE");
      $account->execute([$accountId]);
      $read = $this->connection->prepare("SELECT p.id, p.sesi_login_id, p.waktu_kedaluwarsa
        FROM perangkat_pelanggan_diingat p JOIN sesi_login s ON s.id = p.sesi_login_id
        WHERE p.hash_token = ? AND s.akun_pengguna_id = ? AND s.jenis_kanal_sesi = 'PELANGGAN'
          AND p.waktu_kedaluwarsa > UTC_TIMESTAMP() AND s.waktu_kedaluwarsa > UTC_TIMESTAMP()
          AND s.waktu_dicabut IS NULL FOR UPDATE");
      $read->execute([$hash, $accountId]);
      $device = $read->fetch(PDO::FETCH_ASSOC);
      if (!$account->fetchColumn() || !$device)
      {
        $this->connection->commit();
        return;
      }

      if (!session_regenerate_id(true))
      {
        throw new HttpException(503, 'SESSION_UNAVAILABLE', 'Sesi belum dapat diperbarui. Silakan coba lagi.');
      }
      $_SESSION = [
        'accountId' => (int) $accountId,
        'role' => 'CUSTOMER',
        'issuedAt' => time(),
        'mfaVerified' => false,
        'csrfToken' => bin2hex(random_bytes(32)),
      ];
      $handler->write(session_id(), serialize($_SESSION));
      $find = $this->connection->prepare('SELECT id FROM sesi_login WHERE hash_id_sesi = ?');
      $find->execute([hash('sha256', session_id())]);
      $newSessionId = $find->fetchColumn();
      if (!$newSessionId)
      {
        throw new HttpException(503, 'SESSION_UNAVAILABLE', 'Sesi belum dapat disimpan. Silakan coba lagi.');
      }
      $revoke = $this->connection->prepare("UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP(),
        alasan_pencabutan = 'PERANGKAT_DIINGAT_DIPULIHKAN', muatan_sesi = NULL WHERE id = ?");
      $revoke->execute([$device['sesi_login_id']]);
      $token = bin2hex(random_bytes(32));
      $rotate = $this->connection->prepare('UPDATE perangkat_pelanggan_diingat
        SET sesi_login_id = ?, hash_token = ? WHERE id = ?');
      $rotate->execute([$newSessionId, hash('sha256', $token), $device['id']]);
      $this->connection->commit();
      $this->cookie($token, strtotime($device['waktu_kedaluwarsa'] . ' UTC'));
    }
    catch (\Throwable $error)
    {
      if ($this->connection->inTransaction())
      {
        $this->connection->rollBack();
      }
      $_SESSION = [];
      throw $error;
    }
  }

  private function cookieHash(): ?string
  {
    $token = $_COOKIE[self::COOKIE] ?? null;
    return is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)
      ? hash('sha256', $token) : null;
  }

  private function cookie(string $value, int $expires): void
  {
    setcookie(self::COOKIE, $value, [
      'expires' => $expires,
      'path' => '/',
      'secure' => true,
      'httponly' => true,
      'samesite' => 'Lax',
    ]);
    // A controller may reopen the session within the same request.
    if ($value === '')
    {
      unset($_COOKIE[self::COOKIE]);
    }
    else
    {
      $_COOKIE[self::COOKIE] = $value;
    }
  }
}
