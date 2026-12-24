<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use PDO;
use PDOException;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Mail\PasswordEmailTemplate;
use RylvaGreen\Infrastructure\Security\PasswordHasher;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;

final class CustomerAuthService
{
  public function __construct(private readonly PDO $connection, private readonly PasswordHasher $hasher,
    private readonly PasswordPolicy $policy, private readonly EmailChallengeService $challenges,
    private readonly AuthMailOutbox $outbox, private readonly string $policyVersion,
    private readonly string $baseUrl)
  {
  }

  public function register(array $input): ?int
  {
    if ($this->policyVersion === '' || strlen($this->policyVersion) > 32)
    {
      throw new HttpException(503, 'POLICY_NOT_PUBLISHED', 'Registrasi belum tersedia sampai kebijakan penggunaan diterbitkan.');
    }
    if (($input['consent'] ?? false) !== true)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Persetujuan diperlukan untuk registrasi.', ['field' => 'consent']);
    }
    if (($input['policyVersion'] ?? '') !== $this->policyVersion)
    {
      throw new HttpException(409, 'POLICY_CHANGED', 'Ketentuan telah diperbarui. Muat formulir terbaru dan berikan persetujuan ulang.',
        ['field' => 'consent']);
    }
    $email = AuthInput::email($input);
    $name = AuthInput::name($input);
    $phone = AuthInput::phone($input);
    $password = AuthInput::password($input);
    $this->policy->validate($password);
    $hash = $this->hasher->hash($password);
    return (new TransactionManager($this->connection))->run(function (PDO $connection) use ($email, $name, $phone, $hash): ?int
    {
      $existing = $connection->prepare('SELECT id FROM akun_pengguna WHERE email = ? FOR UPDATE');
      $existing->execute([$email]);
      if ($existing->fetchColumn() !== false)
      {
        return null;
      }
      $insert = $connection->prepare("INSERT INTO akun_pengguna (peran, email, hash_kata_sandi, nama_lengkap,
        nomor_telepon, versi_persetujuan_privasi, waktu_persetujuan_privasi)
        VALUES ('CUSTOMER', ?, ?, ?, ?, ?, UTC_TIMESTAMP())");
      try
      {
        $insert->execute([$email, $hash, $name, $phone, $this->policyVersion]);
      }
      catch (PDOException $error)
      {
        if (($error->errorInfo[1] ?? null) === 1062)
        {
          return null;
        }
        throw $error;
      }
      $account = ['id' => (int) $connection->lastInsertId(), 'email' => $email];
      return $this->challenges->issue($account, 'verify');
    });
  }

  public function login(string $email, string $password, string $channel): array
  {
    $result = (new TransactionManager($this->connection))->run(function (PDO $connection) use ($email, $password, $channel): array
    {
      $roles = $channel === 'STAF' ? "('ADMIN', 'SUPERADMIN')" : "('CUSTOMER')";
      $read = $connection->prepare('SELECT * FROM akun_pengguna WHERE email = ? AND peran IN ' . $roles . ' LIMIT 1 FOR UPDATE');
      $read->execute([$email]);
      $account = $read->fetch(PDO::FETCH_ASSOC);
      if ($account && $account['waktu_terkunci_hingga'] !== null
        && strtotime($account['waktu_terkunci_hingga'] . ' UTC') > time())
      {
        return ['locked' => strtotime($account['waktu_terkunci_hingga'] . ' UTC') - time()];
      }
      $validPassword = false;
      if ($account && is_string($account['hash_kata_sandi']))
      {
        $validPassword = $this->hasher->verify($password, $account['hash_kata_sandi']);
      }
      else
      {
        $this->hasher->verifyDummyPassword($password);
      }
      $staffConfigured = $channel !== 'STAF' || ($account && (int) $account['status_mfa_aktif'] === 1
        && !empty($account['rahasia_mfa_terenkripsi']));
      if ($channel === 'PELANGGAN' && $account && $validPassword
        && in_array($account['status_akun'], ['DINONAKTIFKAN', 'DITANGGUHKAN'], true))
      {
        return ['blocked' => true];
      }
      if (!$account || !$validPassword || $account['status_akun'] !== 'AKTIF' || !$staffConfigured)
      {
        if ($account)
        {
          $start = $account['waktu_gagal_login_pertama'] === null ? 0 : strtotime($account['waktu_gagal_login_pertama'] . ' UTC');
          $attempts = $start <= time() - 900 ? 1 : (int) $account['jumlah_gagal_login_berturut'] + 1;
          $update = $connection->prepare('UPDATE akun_pengguna SET jumlah_gagal_login_berturut = ?,
            waktu_gagal_login_pertama = ?, waktu_terkunci_hingga = ? WHERE id = ?');
          $update->execute([$attempts, gmdate('Y-m-d H:i:s', $attempts === 1 ? time() : $start),
            $attempts >= 5 ? gmdate('Y-m-d H:i:s', time() + ($channel === 'STAF' ? 1800 : 900)) : null, $account['id']]);
        }
        return ['invalid' => true];
      }
      $reset = $connection->prepare('UPDATE akun_pengguna SET jumlah_gagal_login_berturut = 0,
        waktu_gagal_login_pertama = NULL, waktu_terkunci_hingga = NULL,
        waktu_login_terakhir = UTC_TIMESTAMP(), waktu_aktivitas_terakhir = UTC_TIMESTAMP() WHERE id = ?');
      $reset->execute([$account['id']]);
      return ['account' => $account];
    });
    if (isset($result['locked']))
    {
      throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak percobaan. Tunggu sebelum mencoba kembali.',
        [], ['Retry-After' => (string) max(1, $result['locked'])]);
    }
    if (isset($result['blocked']))
    {
      throw new HttpException(403, 'ACCOUNT_BLOCKED',
        'Akun Anda diblokir atau dinonaktifkan sementara. Hubungi RylVa Green untuk informasi lebih lanjut.');
    }
    if (isset($result['invalid']))
    {
      throw new HttpException(401, 'INVALID_CREDENTIALS', 'Email atau kata sandi salah.');
    }
    return $result['account'];
  }

  public function requestChallenge(string $email, string $purpose): ?int
  {
    return (new TransactionManager($this->connection))->run(function (PDO $connection) use ($email, $purpose): ?int
    {
      $status = $purpose === 'reset' ? 'AKTIF' : 'BELUM_TERVERIFIKASI';
      $read = $connection->prepare("SELECT id, email, nama_lengkap, status_akun FROM akun_pengguna WHERE email = ?
        AND peran = 'CUSTOMER' FOR UPDATE");
      $read->execute([$email]);
      $account = $read->fetch(PDO::FETCH_ASSOC);
      if ($account === false && $purpose === 'reset')
      {
        throw new HttpException(422, 'EMAIL_NOT_REGISTERED', 'Email ini belum terdaftar sebagai akun pelanggan.',
          ['field' => 'email']);
      }
      if ($account !== false && $account['status_akun'] === $status)
      {
        return $this->challenges->issue($account, $purpose);
      }
      return null;
    });
  }

  public function resetPassword(array $input): int
  {
    $token = AuthInput::text($input, 'token', 64, false);
    $password = AuthInput::password($input);
    $this->policy->validate($password);
    $hash = $this->hasher->hash($password);
    return (new TransactionManager($this->connection))->run(function (PDO $connection) use ($token, $hash): int
    {
      $account = $this->challenges->resetAccount($token);
      if ($account === false)
      {
        throw new HttpException(422, 'INVALID_RESET', 'Tautan pemulihan tidak valid atau sudah kedaluwarsa. Minta tautan baru.');
      }
      $update = $connection->prepare('UPDATE akun_pengguna SET hash_kata_sandi = ?,
        jumlah_gagal_login_berturut = 0, waktu_gagal_login_pertama = NULL, waktu_terkunci_hingga = NULL WHERE id = ?');
      $update->execute([$hash, $account['id']]);
      $cancel = $connection->prepare("UPDATE kode_verifikasi SET waktu_digunakan = UTC_TIMESTAMP()
        WHERE akun_pengguna_id = ? AND tujuan_verifikasi = 'PEMULIHAN_KATA_SANDI'
          AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL");
      $cancel->execute([$account['id']]);
      $revoke = $connection->prepare("UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP(),
        alasan_pencabutan = 'GANTI_SANDI', muatan_sesi = NULL WHERE akun_pengguna_id = ? AND waktu_dicabut IS NULL");
      $revoke->execute([$account['id']]);
      $email = PasswordEmailTemplate::changed($account['nama_lengkap'] ?? '', $this->baseUrl);
      return $this->outbox->enqueue($account, 'N_17', $email['subject'], $email['text'],
        'auth-password-reset-' . $account['challengeId'], htmlBody: $email['html']);
    });
  }
}
