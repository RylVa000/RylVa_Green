<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use PDO;
use PDOException;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Mail\GoogleAccountEmailTemplate;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\PasswordHasher;
use RylvaGreen\Infrastructure\Security\SecurityEventLogger;

final class GoogleIdentityService
{
  public function __construct(private readonly PDO $connection, private readonly AuthMailOutbox $outbox,
    private readonly string $secret, private readonly string $baseUrl, private readonly string $policyVersion)
  {
  }

  public function resolve(array $identity, bool $lock = false): array
  {
    if (($identity['emailVerified'] ?? null) !== true || !is_string($identity['subject'] ?? null)
      || !preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $identity['subject'])
      || !is_string($identity['email'] ?? null) || strlen($identity['email']) > 254
      || !filter_var($identity['email'], FILTER_VALIDATE_EMAIL))
    {
      throw new HttpException(422, 'GOOGLE_IDENTITY_INVALID', 'Identitas Google belum terverifikasi. Mulai kembali.');
    }
    $read = $this->connection->prepare("SELECT a.* FROM identitas_eksternal i
      JOIN akun_pengguna a ON a.id = i.akun_pengguna_id WHERE i.nama_penyedia = 'GOOGLE'
        AND BINARY i.subjek_penyedia_id = BINARY ? LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
    $read->execute([$identity['subject']]);
    $account = $read->fetch(PDO::FETCH_ASSOC);
    if ($account !== false)
    {
      $this->assertActiveCustomer($account);
      return ['state' => 'linked', 'account' => $account];
    }
    $read = $this->connection->prepare("SELECT a.*, i.id AS existingGoogleId FROM akun_pengguna a
      LEFT JOIN identitas_eksternal i ON i.akun_pengguna_id = a.id AND i.nama_penyedia = 'GOOGLE'
      WHERE a.email = ? LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
    $read->execute([$identity['email']]);
    $account = $read->fetch(PDO::FETCH_ASSOC);
    if ($account === false)
    {
      return ['state' => 'new'];
    }
    if ($account['peran'] === 'CUSTOMER' && in_array($account['status_akun'], ['DINONAKTIFKAN', 'DITANGGUHKAN'], true))
    {
      throw new HttpException(403, 'ACCOUNT_BLOCKED',
        'Akun Anda diblokir atau dinonaktifkan sementara. Hubungi RylVa Green untuk informasi lebih lanjut.');
    }
    if ($account['peran'] !== 'CUSTOMER' || !in_array($account['status_akun'], ['AKTIF', 'BELUM_TERVERIFIKASI'], true))
    {
      throw new HttpException(403, 'GOOGLE_ACCOUNT_UNAVAILABLE', 'Akun ini tidak dapat digunakan untuk masuk dengan Google.');
    }
    return ['state' => $account['existingGoogleId'] !== null ? 'conflict'
      : ($account['status_akun'] === 'BELUM_TERVERIFIKASI' ? 'pending' : 'link'), 'account' => $account];
  }

  public function create(array $identity, array $input, Request $request): array
  {
    if ($this->policyVersion === '' || ($input['consent'] ?? false) !== true
      || ($input['policyVersion'] ?? '') !== $this->policyVersion)
    {
      throw new HttpException(422, 'POLICY_CONSENT_REQUIRED', 'Setujui syarat dan kebijakan privasi yang berlaku.');
    }
    $name = AuthInput::name(['name' => $input['name'] ?? $identity['name']]);
    return $this->transaction(function (PDO $connection) use ($identity, $name, $request): array
    {
      if ($this->resolve($identity, true)['state'] !== 'new')
      {
        throw $this->conflict();
      }
      $insert = $connection->prepare("INSERT INTO akun_pengguna
        (peran, email, nama_lengkap, status_akun, versi_persetujuan_privasi, waktu_persetujuan_privasi)
        VALUES ('CUSTOMER', ?, ?, 'AKTIF', ?, UTC_TIMESTAMP())");
      $insert->execute([$identity['email'], $name, $this->policyVersion]);
      $account = ['id' => (int) $connection->lastInsertId(), 'email' => $identity['email'],
        'nama_lengkap' => $name, 'peran' => 'CUSTOMER', 'status_akun' => 'AKTIF', 'nomor_telepon' => null];
      $this->insertIdentity($identity, (int) $account['id']);
      (new SecurityEventLogger($connection))->record('GOOGLE_ACCOUNT_CREATED', $request, (int) $account['id'], [], 'INFO');
      return $account;
    });
  }

  public function requestCode(array $identity): array
  {
    return $this->transaction(function (PDO $connection) use ($identity): array
    {
      $account = $this->linkableAccount($identity);
      $last = $connection->prepare("SELECT dibuat_pada FROM kode_verifikasi WHERE akun_pengguna_id = ?
        AND tujuan_verifikasi = 'TAUTAN_AKUN_GOOGLE' ORDER BY id DESC LIMIT 1 FOR UPDATE");
      $last->execute([$account['id']]);
      $created = $last->fetchColumn();
      if ($created !== false && strtotime($created . ' UTC') > time() - 60)
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Tunggu sebelum meminta kode baru.', [],
          ['Retry-After' => (string) max(1, strtotime($created . ' UTC') + 60 - time())]);
      }
      $limiter = new MySqlRateLimiter($connection, $this->secret);
      foreach (['account:' . $account['id'] => 5, 'ip:' . ClientIpResolver::resolve() => 10] as $subject => $limit)
      {
        $budget = $limiter->consume('RL-04', $subject, $limit, 3600);
        if (!$budget['allowed'])
        {
          throw new HttpException(429, 'RATE_LIMITED', 'Batas permintaan kode tercapai. Coba lagi nanti.', [],
            ['Retry-After' => (string) $budget['retryAfter']]);
        }
      }
      $cancel = $connection->prepare("UPDATE kode_verifikasi SET waktu_dibatalkan = UTC_TIMESTAMP()
        WHERE akun_pengguna_id = ? AND tujuan_verifikasi = 'TAUTAN_AKUN_GOOGLE'
          AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL");
      $cancel->execute([$account['id']]);
      $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
      $expiresAt = min(time() + 600, $identity['expiresAt'] ?? time() + 600);
      $insert = $connection->prepare("INSERT INTO kode_verifikasi
        (akun_pengguna_id, tujuan_verifikasi, email_tujuan, hash_kode_atau_token, waktu_kedaluwarsa, alamat_ip_peminta)
        VALUES (?, 'TAUTAN_AKUN_GOOGLE', ?, ?, ?, ?)");
      $insert->execute([$account['id'], $account['email'], $this->codeHash($identity, $code),
        gmdate('Y-m-d H:i:s', $expiresAt), ClientIpResolver::resolve()]);
      $challengeId = (int) $connection->lastInsertId();
      $mail = GoogleAccountEmailTemplate::linkCode($account['nama_lengkap'], $code, $this->baseUrl);
      $messageId = $this->outbox->enqueue($account, 'N_01', 'Kode penautan Google RylVa Green', $mail['text'],
        'google-link-code-' . $challengeId, $challengeId, $expiresAt,
        htmlBody: $mail['html'], deliverySubject: $mail['subject']);
      return ['challengeId' => $challengeId, 'messageId' => $messageId,
        'expiresAt' => $expiresAt * 1000, 'resendAt' => (time() + 60) * 1000];
    });
  }

  public function link(array $identity, array $input, ?int $challengeId, Request $request): array
  {
    $method = $input['method'] ?? 'password';
    if (!in_array($method, ['password', 'code'], true))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Pilih cara pembuktian yang tersedia.');
    }
    $proof = AuthInput::text($input, $method === 'password' ? 'password' : 'code', $method === 'password' ? 128 : 6, false);
    $result = $this->transaction(function (PDO $connection) use ($identity, $method, $proof, $challengeId, $request): array
    {
      $account = $this->linkableAccount($identity);
      if ($method === 'password')
      {
        if (!is_string($account['hash_kata_sandi']) || !(new PasswordHasher())->verify($proof, $account['hash_kata_sandi']))
        {
          $start = $account['waktu_gagal_login_pertama'] === null ? 0 : strtotime($account['waktu_gagal_login_pertama'] . ' UTC');
          $attempts = $start <= time() - 900 ? 1 : (int) $account['jumlah_gagal_login_berturut'] + 1;
          $update = $connection->prepare('UPDATE akun_pengguna SET jumlah_gagal_login_berturut = ?,
            waktu_gagal_login_pertama = ?, waktu_terkunci_hingga = ? WHERE id = ?');
          $update->execute([$attempts, gmdate('Y-m-d H:i:s', $attempts === 1 ? time() : $start),
            $attempts >= 5 ? gmdate('Y-m-d H:i:s', time() + 900) : null, $account['id']]);
          return ['error' => 'INVALID_CREDENTIALS'];
        }
      }
      else
      {
        $read = $connection->prepare("SELECT * FROM kode_verifikasi WHERE id = ? AND akun_pengguna_id = ?
          AND tujuan_verifikasi = 'TAUTAN_AKUN_GOOGLE' FOR UPDATE");
        $read->execute([$challengeId, $account['id']]);
        $challenge = $read->fetch(PDO::FETCH_ASSOC);
        if (!$challenge || $challenge['email_tujuan'] !== $account['email'] || $challenge['waktu_digunakan'] !== null
          || $challenge['waktu_dibatalkan'] !== null || strtotime($challenge['waktu_kedaluwarsa'] . ' UTC') <= time())
        {
          return ['error' => 'CODE_EXPIRED'];
        }
        if (!preg_match('/^[0-9]{6}$/D', $proof) || !hash_equals($challenge['hash_kode_atau_token'], $this->codeHash($identity, $proof)))
        {
          $attempts = (int) $challenge['jumlah_percobaan_salah'] + 1;
          $update = $connection->prepare('UPDATE kode_verifikasi SET jumlah_percobaan_salah = ?,
            waktu_dibatalkan = CASE WHEN ? >= batas_maksimum_percobaan THEN UTC_TIMESTAMP() ELSE NULL END WHERE id = ?');
          $update->execute([$attempts, $attempts, $challengeId]);
          return ['error' => $attempts >= 5 ? 'CODE_LOCKED' : 'INVALID_CODE'];
        }
        $consume = $connection->prepare('UPDATE kode_verifikasi SET waktu_digunakan = UTC_TIMESTAMP() WHERE id = ?');
        $consume->execute([$challengeId]);
      }
      $identityId = $this->insertIdentity($identity, (int) $account['id']);
      $reset = $connection->prepare('UPDATE akun_pengguna SET jumlah_gagal_login_berturut = 0,
        waktu_gagal_login_pertama = NULL, waktu_terkunci_hingga = NULL WHERE id = ?');
      $reset->execute([$account['id']]);
      $cancel = $connection->prepare("UPDATE kode_verifikasi SET waktu_dibatalkan = UTC_TIMESTAMP()
        WHERE akun_pengguna_id = ? AND tujuan_verifikasi = 'TAUTAN_AKUN_GOOGLE'
          AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL");
      $cancel->execute([$account['id']]);
      $mail = GoogleAccountEmailTemplate::linked($account['nama_lengkap'], $this->baseUrl);
      $messageId = $this->outbox->enqueue($account, 'N_17', $mail['subject'], $mail['text'],
        'google-linked-' . $identityId, htmlBody: $mail['html']);
      (new SecurityEventLogger($connection))->record('GOOGLE_IDENTITY_LINKED', $request, (int) $account['id'], [], 'INFO');
      return ['account' => $account, 'messageId' => $messageId];
    });
    if (isset($result['error']))
    {
      throw new HttpException(422, $result['error'], match ($result['error'])
      {
        'INVALID_CREDENTIALS' => 'Kata sandi akun RylVa belum sesuai.',
        'INVALID_CODE' => 'Kode belum sesuai. Periksa email dan coba lagi.',
        'CODE_LOCKED' => 'Batas kesalahan tercapai. Minta kode baru.',
        default => 'Kode sudah kedaluwarsa atau tidak dapat digunakan. Minta kode baru.',
      });
    }
    return $result;
  }

  private function linkableAccount(array $identity): array
  {
    $resolved = $this->resolve($identity, true);
    if ($resolved['state'] !== 'link')
    {
      throw $this->conflict();
    }
    $this->assertActiveCustomer($resolved['account']);
    return $resolved['account'];
  }

  private function assertActiveCustomer(array $account): void
  {
    if ($account['peran'] === 'CUSTOMER' && in_array($account['status_akun'], ['DINONAKTIFKAN', 'DITANGGUHKAN'], true))
    {
      throw new HttpException(403, 'ACCOUNT_BLOCKED',
        'Akun Anda diblokir atau dinonaktifkan sementara. Hubungi RylVa Green untuk informasi lebih lanjut.');
    }
    if ($account['peran'] !== 'CUSTOMER' || $account['status_akun'] !== 'AKTIF')
    {
      throw new HttpException(403, 'GOOGLE_ACCOUNT_UNAVAILABLE', 'Akun ini tidak dapat digunakan untuk masuk dengan Google.');
    }
    if ($account['waktu_terkunci_hingga'] !== null && strtotime($account['waktu_terkunci_hingga'] . ' UTC') > time())
    {
      throw new HttpException(429, 'RATE_LIMITED', 'Tunggu sebelum mencoba kembali.', [],
        ['Retry-After' => (string) max(1, strtotime($account['waktu_terkunci_hingga'] . ' UTC') - time())]);
    }
  }

  private function insertIdentity(array $identity, int $accountId): int
  {
    $insert = $this->connection->prepare("INSERT INTO identitas_eksternal
      (akun_pengguna_id, nama_penyedia, subjek_penyedia_id, email_penyedia, status_email_terverifikasi)
      VALUES (?, 'GOOGLE', ?, ?, 1)");
    $insert->execute([$accountId, $identity['subject'], $identity['email']]);
    return (int) $this->connection->lastInsertId();
  }

  private function codeHash(array $identity, string $code): string
  {
    if (!is_string($identity['flowId'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $identity['flowId']))
    {
      throw new HttpException(422, 'GOOGLE_CONTEXT_EXPIRED', 'Mulai kembali masuk dengan Google.');
    }
    return hash_hmac('sha256', 'google-link:' . $identity['flowId'] . ':' . $identity['subject'] . ':' . $code, $this->secret);
  }

  private function transaction(callable $operation): array
  {
    try
    {
      return (new TransactionManager($this->connection))->run($operation);
    }
    catch (PDOException $error)
    {
      if (($error->errorInfo[1] ?? null) === 1062)
      {
        throw $this->conflict();
      }
      throw $error;
    }
  }

  private function conflict(): HttpException
  {
    return new HttpException(409, 'GOOGLE_IDENTITY_CONFLICT', 'Akun berubah atau identitas sudah ditautkan. Mulai kembali masuk dengan Google.');
  }
}
