<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use PDO;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\TotpMfaService;

final class StaffMfaService
{
  public function __construct(private readonly PDO $connection, private readonly SecretBoxCrypto $crypto,
    private readonly ?string $sessionSecret = null)
  {
  }

  public static function createBackupCodes(): array
  {
    $codes = [];
    $hashes = [];
    for ($index = 0; $index < 10; $index++)
    {
      $value = strtoupper(bin2hex(random_bytes(10)));
      $codes[] = implode('-', str_split($value, 4));
      $hashes[] = hash('sha256', $value);
    }
    return ['codes' => $codes, 'hashes' => $hashes];
  }

  public function verifyBackup(int $accountId, string $code, ?string $credentialProof = null): array
  {
    $normalized = strtoupper(str_replace('-', '', trim($code)));
    if (!preg_match('/^[A-F0-9]{20}$/D', $normalized))
    {
      throw new HttpException(401, 'MFA_INVALID', 'Kode cadangan tidak valid atau sudah digunakan.');
    }
    $account = (new TransactionManager($this->connection))->run(function (PDO $connection) use ($accountId, $normalized, $credentialProof): array|false
    {
      $read = $connection->prepare("SELECT * FROM akun_pengguna WHERE id = ?
        AND peran = 'SUPERADMIN' AND status_akun = 'AKTIF' AND status_mfa_aktif = 1 FOR UPDATE");
      $read->execute([$accountId]);
      $account = $read->fetch(PDO::FETCH_ASSOC);
      if (!$account || empty($account['rahasia_mfa_terenkripsi'])
        || ($account['waktu_terkunci_hingga'] !== null && strtotime($account['waktu_terkunci_hingga'] . ' UTC') > time()))
      {
        return false;
      }
      $this->assertCredentialProof($account, $credentialProof);
      $hashes = json_decode($account['hash_kode_cadangan_mfa'] ?? '[]', true, 16, JSON_THROW_ON_ERROR);
      foreach ($hashes as $index => $hash)
      {
        if (is_string($hash) && hash_equals($hash, hash('sha256', $normalized)))
        {
          unset($hashes[$index]);
          $update = $connection->prepare('UPDATE akun_pengguna SET hash_kode_cadangan_mfa = ? WHERE id = ?');
          $update->execute([json_encode(array_values($hashes), JSON_THROW_ON_ERROR), $accountId]);
          return $account;
        }
      }
      return false;
    });
    if ($account === false)
    {
      throw new HttpException(401, 'MFA_INVALID', 'Kode cadangan tidak valid atau sudah digunakan.');
    }
    return $account;
  }

  public function verify(int $accountId, string $code, ?string $credentialProof = null): array
  {
    $account = (new TransactionManager($this->connection))->run(function (PDO $connection) use ($accountId, $code, $credentialProof): array|false
    {
      $read = $connection->prepare("SELECT * FROM akun_pengguna WHERE id = ?
        AND peran IN ('ADMIN', 'SUPERADMIN') AND status_akun = 'AKTIF' FOR UPDATE");
      $read->execute([$accountId]);
      $account = $read->fetch(PDO::FETCH_ASSOC);
      if (!$account || (int) $account['status_mfa_aktif'] !== 1 || empty($account['rahasia_mfa_terenkripsi'])
        || ($account['waktu_terkunci_hingga'] !== null && strtotime($account['waktu_terkunci_hingga'] . ' UTC') > time()))
      {
        return false;
      }
      $this->assertCredentialProof($account, $credentialProof);
      $secret = $this->crypto->decrypt($account['rahasia_mfa_terenkripsi']);
      $counter = (new TotpMfaService())->matchCounter($secret, $code, time(),
        $account['counter_mfa_terakhir'] === null ? null : (int) $account['counter_mfa_terakhir']);
      if ($counter === null)
      {
        return false;
      }
      $update = $connection->prepare('UPDATE akun_pengguna SET counter_mfa_terakhir = ? WHERE id = ?');
      $update->execute([$counter, $accountId]);
      return $account;
    });
    if ($account === false)
    {
      throw new HttpException(401, 'MFA_INVALID', 'Kode autentikator tidak valid atau sudah dipakai.');
    }
    return $account;
  }

  private function assertCredentialProof(array $account, ?string $credentialProof): void
  {
    if ($this->sessionSecret === null)
    {
      return;
    }
    $expected = hash_hmac('sha256', 'staff-pending-password:' . ($account['hash_kata_sandi'] ?? ''), $this->sessionSecret);
    if ($credentialProof === null || !hash_equals($expected, $credentialProof))
    {
      throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Keamanan akun sudah berubah. Mulai kembali proses masuk staf.');
    }
  }
}
