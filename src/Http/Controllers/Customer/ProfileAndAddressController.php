<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Customer;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Accounts\Services\AuthInput;
use RylvaGreen\Domain\Accounts\Services\CustomerAddressService;
use RylvaGreen\Domain\Accounts\Services\CustomerEmailChangeService;
use RylvaGreen\Domain\Accounts\Services\CustomerAuthService;
use RylvaGreen\Domain\Accounts\Services\CustomerDeletionService;
use RylvaGreen\Domain\Accounts\Services\EmailChallengeService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Mail\AuthMailDispatcher;
use RylvaGreen\Infrastructure\Mail\MailTransportInterface;
use RylvaGreen\Infrastructure\Mail\SmtpConfiguration;
use RylvaGreen\Infrastructure\Mail\PasswordEmailTemplate;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\PasswordHasher;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\PwnedPasswordChecker;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\SecurityEventLogger;
use RylvaGreen\Infrastructure\Security\SessionService;

final class ProfileAndAddressController
{
  private readonly PasswordPolicy $passwordPolicy;
  private readonly MySqlRateLimiter $limiter;
  private readonly AuthMailOutbox $outbox;

  public function __construct(private readonly PDO $connection, private readonly array $settings,
    callable $breachChecker, private readonly ?MailTransportInterface $mailTransport)
  {
    $this->passwordPolicy = new PasswordPolicy($breachChecker);
    $this->limiter = new MySqlRateLimiter($connection, $settings['sessionSecret']);
    $this->outbox = new AuthMailOutbox($connection, new SecretBoxCrypto($settings['appKey']));
  }

  public static function create(): self
  {
    try
    {
      $settings = require dirname(__DIR__, 4) . '/config/security.php';
      $settings['baseUrl'] = AppConfig::get('APP_BASE_URL');
      return new self(DatabaseConnection::get(), $settings, new PwnedPasswordChecker(),
        SmtpConfiguration::transport());
    }
    catch (\Throwable)
    {
      throw new HttpException(503, 'ACCOUNT_UNAVAILABLE', 'Layanan akun belum tersedia. Coba lagi nanti.');
    }
  }

  public function handle(Request $request, string $action): Response
  {
    $session = new SessionService($this->connection, 'PELANGGAN');
    try
    {
      $messageId = null;
      $global = $this->limiter->consume('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60);
      if (!$global['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan. Coba lagi sebentar.',
          [], ['Retry-After' => (string) $global['retryAfter']]);
      }
      $session->start();
      $account = $session->account();
      if ($request->method !== 'GET' && $request->method !== 'HEAD')
      {
        CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
        if (strlen($request->body) > 8192)
        {
          throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Isian terlalu panjang. Periksa kembali formulir Anda.');
        }
        $input = $request->jsonObject();
        if ($action === 'deletion')
        {
          if (!$this->limiter->consume('RL-03', 'customer-deletion:' . $account['id'], 5, 3600)['allowed'])
          {
            throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak pengajuan. Tunggu sebelum mencoba kembali.');
          }
          (new CustomerDeletionService($this->connection))->request((int) $account['id'], $input);
        }
        elseif ($action === 'profile')
        {
          $this->saveProfile((int) $account['id'], $input, $request);
        }
        elseif (in_array($action, ['address', 'primary', 'removeAddress'], true))
        {
          (new CustomerAddressService($this->connection))->mutate((int) $account['id'], $action, $input,
            static function (PDO $connection) use ($request, $account): void
            {
              (new SecurityEventLogger($connection))->record('BUKU_ALAMAT_DIPERBARUI', $request, (int) $account['id'], [], 'INFO');
            });
        }
        elseif ($action === 'revokeSession')
        {
          $this->revokeSession((int) $account['id'], $input, $request);
        }
        elseif (in_array($action, ['email', 'verifyEmail', 'resend'], true))
        {
          if ($this->mailTransport === null)
          {
            throw new HttpException(503, 'EMAIL_UNAVAILABLE', 'Layanan perubahan email belum tersedia. Coba lagi nanti.');
          }
          $changes = $this->emailChanges();
          $messageId = $action === 'verifyEmail' ? $changes->verify((int) $account['id'], $input)
            : $changes->request((int) $account['id'], $input, $action === 'resend');
          (new SecurityEventLogger($this->connection))->record($action === 'verifyEmail' ? 'EMAIL_DIPERBARUI' : 'PERUBAHAN_EMAIL_DIMINTA',
            $request, (int) $account['id'], [], 'INFO');
        }
        elseif ($action === 'password')
        {
          $messageId = $this->changePassword($account, $input, $request);
        }
        else
        {
          throw new HttpException(403, 'ACCESS_DENIED', 'Tindakan akun belum tersedia.');
        }
      }
      $session->close();
      if ($action !== 'resend')
      {
        (new AuthMailDispatcher($this->outbox, $this->mailTransport, parse_url($this->settings['baseUrl'], PHP_URL_HOST)))
          ->dispatch($messageId);
      }
      return Response::json(['account' => $this->snapshot((int) $account['id']), 'isPreview' => false]);
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'ACCOUNT_UNAVAILABLE', 'Informasi akun belum dapat diproses. Periksa hasil terbaru sebelum mencoba kembali.');
    }
    finally
    {
      $session->close();
    }
  }

  private function emailChanges(): CustomerEmailChangeService
  {
    return new CustomerEmailChangeService($this->connection, $this->outbox,
      $this->settings['sessionSecret'], $this->settings['baseUrl']);
  }

  private function saveProfile(int $accountId, array $input, Request $request): void
  {
    $version = $this->version($input);
    $name = AuthInput::name($input);
    $phone = AuthInput::text($input, 'phone', 24) === '' ? null : AuthInput::phone($input);
    (new TransactionManager($this->connection))->run(function (PDO $connection) use ($accountId, $version, $name, $phone, $request): void
    {
      $update = $connection->prepare('UPDATE akun_pengguna SET nama_lengkap = ?, nomor_telepon = ?,
        versi_profil = versi_profil + 1 WHERE id = ? AND peran = \'CUSTOMER\' AND status_akun = \'AKTIF\' AND versi_profil = ?');
      $update->execute([$name, $phone, $accountId, $version]);
      if ($update->rowCount() !== 1)
      {
        throw new HttpException(409, 'ACCOUNT_CONFLICT', 'Profil sudah berubah. Muat data terbaru dan tinjau isian Anda.');
      }
      (new SecurityEventLogger($connection))->record('PROFIL_DIPERBARUI', $request, $accountId, [], 'INFO');
    });
  }

  private function revokeSession(int $accountId, array $input, Request $request): void
  {
    $id = AuthInput::text($input, 'id', 20);
    if (!ctype_digit($id))
    {
      throw new HttpException(404, 'SESSION_NOT_FOUND', 'Sesi perangkat tidak tersedia. Perbarui daftar sesi.');
    }
    (new TransactionManager($this->connection))->run(function (PDO $connection) use ($id, $accountId, $request): void
    {
      $statement = $connection->prepare("UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP(),
        alasan_pencabutan = 'DICABUT_PEMILIK', muatan_sesi = NULL WHERE id = ? AND akun_pengguna_id = ?
        AND jenis_kanal_sesi = 'PELANGGAN' AND hash_id_sesi <> ? AND waktu_dicabut IS NULL");
      $statement->execute([$id, $accountId, hash('sha256', session_id())]);
      if ($statement->rowCount() !== 1)
      {
        throw new HttpException(404, 'SESSION_NOT_FOUND', 'Sesi perangkat tidak tersedia. Perbarui daftar sesi.');
      }
      (new SecurityEventLogger($connection))->record('SESI_DICABUT_PEMILIK', $request, $accountId, [], 'INFO');
    });
  }

  private function changePassword(array $account, array $input, Request $request): int
  {
    if ($this->mailTransport === null)
    {
      throw new HttpException(503, 'EMAIL_UNAVAILABLE', 'Perubahan kata sandi belum tersedia. Silakan coba lagi nanti.');
    }
    $accountId = (int) $account['id'];
    $version = $this->version($input);
    $emailSubject = 'email:' . $account['email'];
    $ipSubject = 'ip:' . ClientIpResolver::resolve();
    $accountBudget = $this->limiter->inspect('RL-01', $emailSubject, 900);
    $ipBudget = $this->limiter->inspect('RL-01', $ipSubject, 900);
    if ($accountBudget['hits'] >= 5 || $ipBudget['hits'] >= $this->settings['loginIpFailureLimit'])
    {
      throw new HttpException(429, 'RATE_LIMITED', 'Tunggu sebelum mencoba kata sandi lagi.',
        [], ['Retry-After' => (string) max($accountBudget['retryAfter'], $ipBudget['retryAfter'])]);
    }
    $hasher = new PasswordHasher();
    $challenges = new EmailChallengeService($this->connection, $this->outbox,
      $this->settings['sessionSecret'], $this->settings['baseUrl']);
    $accounts = new CustomerAuthService($this->connection, $hasher, $this->passwordPolicy, $challenges, $this->outbox,
      $this->settings['policyVersion'] ?? '', $this->settings['baseUrl']);
    try
    {
      $verified = $accounts->login($account['email'], AuthInput::text($input, 'currentPassword', 128, false), 'PELANGGAN');
    }
    catch (HttpException $error)
    {
      if ($error->errorCode !== 'INVALID_CREDENTIALS')
      {
        throw $error;
      }
      $this->limiter->consume('RL-01', $emailSubject, 5, 900);
      $this->limiter->consume('RL-01', $ipSubject, $this->settings['loginIpFailureLimit'], 900);
      throw new HttpException(422, 'WRONG_PASSWORD', 'Kata sandi saat ini tidak cocok.', ['field' => 'currentPassword']);
    }
    $newPassword = AuthInput::text($input, 'newPassword', 128, false);
    AuthInput::password(['password' => $newPassword, 'confirmPassword' => $input['confirmPassword'] ?? '']);
    $this->passwordPolicy->validate($newPassword);
    if ($hasher->verify($newPassword, $verified['hash_kata_sandi']))
    {
      throw new HttpException(422, 'PASSWORD_REUSED', 'Gunakan kata sandi yang berbeda dari kata sandi saat ini.', ['field' => 'newPassword']);
    }
    $hash = $hasher->hash($newPassword);
    $messageId = (new TransactionManager($this->connection))->run(function (PDO $connection) use ($accountId, $version, $verified, $hash, $request): int
    {
      $read = $connection->prepare("SELECT hash_kata_sandi, versi_profil FROM akun_pengguna
        WHERE id = ? AND status_akun = 'AKTIF' AND peran = 'CUSTOMER' FOR UPDATE");
      $read->execute([$accountId]);
      $latest = $read->fetch(PDO::FETCH_ASSOC);
      if (!$latest || (int) $latest['versi_profil'] !== $version
        || !hash_equals($latest['hash_kata_sandi'], $verified['hash_kata_sandi']))
      {
        throw new HttpException(409, 'ACCOUNT_CONFLICT', 'Keamanan akun sudah berubah. Muat data terbaru dan coba kembali.');
      }
      $update = $connection->prepare('UPDATE akun_pengguna SET hash_kata_sandi = ?, versi_profil = versi_profil + 1 WHERE id = ?');
      $update->execute([$hash, $accountId]);
      $revoke = $connection->prepare("UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP(), muatan_sesi = NULL,
        alasan_pencabutan = 'GANTI_SANDI' WHERE akun_pengguna_id = ? AND hash_id_sesi <> ? AND waktu_dicabut IS NULL");
      $revoke->execute([$accountId, hash('sha256', session_id())]);
      $email = PasswordEmailTemplate::changed($verified['nama_lengkap'] ?? '', $this->settings['baseUrl']);
      $messageId = $this->outbox->enqueue($verified, 'N_17', $email['subject'], $email['text'],
        'auth-change-password-' . $accountId . '-' . ($version + 1), htmlBody: $email['html']);
      (new SecurityEventLogger($connection))->record('KATA_SANDI_DIUBAH', $request, $accountId, [], 'INFO');
      return $messageId;
    });
    $this->limiter->reset('RL-01', $emailSubject, 900);
    return $messageId;
  }

  private function version(array $input): int
  {
    if (!is_int($input['expectedVersion'] ?? null) || $input['expectedVersion'] < 1)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Muat profil terbaru sebelum menyimpan perubahan.');
    }
    return $input['expectedVersion'];
  }

  private function snapshot(int $accountId): array
  {
    $read = $this->connection->prepare('SELECT id, nama_lengkap, email, nomor_telepon, versi_profil, hash_kata_sandi
      FROM akun_pengguna WHERE id = ?');
    $read->execute([$accountId]);
    $account = $read->fetch(PDO::FETCH_ASSOC);
    if (!$account)
    {
      throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Masuk kembali untuk melanjutkan.');
    }
    $identity = $this->connection->prepare('SELECT COUNT(*) FROM identitas_eksternal WHERE akun_pengguna_id = ?');
    $identity->execute([$accountId]);
    $sessions = $this->connection->prepare("SELECT id, hash_id_sesi, prefiks_ip_terakhir, info_agen_pengguna,
      waktu_terlihat_terakhir FROM sesi_login WHERE akun_pengguna_id = ? AND jenis_kanal_sesi = 'PELANGGAN'
      AND waktu_dicabut IS NULL AND waktu_kedaluwarsa > UTC_TIMESTAMP() ORDER BY waktu_terlihat_terakhir DESC, id DESC");
    $sessions->execute([$accountId]);
    $sessionList = array_map(static fn (array $row): array => [
      'id' => (string) $row['id'], 'device' => $row['info_agen_pengguna'] ?: 'Perangkat tidak diketahui',
      'type' => preg_match('/Android|iPhone|Mobile/i', $row['info_agen_pengguna'] ?? '') ? 'phone' : 'desktop',
      'ip' => $row['prefiks_ip_terakhir'] . (str_contains($row['prefiks_ip_terakhir'], ':') ? '/64' : '/24'),
      'current' => hash_equals($row['hash_id_sesi'], hash('sha256', session_id())),
      'lastActiveAt' => gmdate(DATE_ATOM, strtotime($row['waktu_terlihat_terakhir'] . ' UTC')),
    ], $sessions->fetchAll(PDO::FETCH_ASSOC));
    $privacy = (new CustomerDeletionService($this->connection))->summary($accountId);
    return [
      'id' => (string) $account['id'], 'version' => (int) $account['versi_profil'],
      'name' => $account['nama_lengkap'], 'email' => $account['email'], 'phone' => $account['nomor_telepon'] ?? '',
      'emailVerified' => true, 'hasPassword' => !empty($account['hash_kata_sandi']),
      'googleLinked' => (int) $identity->fetchColumn() > 0, 'active' => true,
      'addresses' => (new CustomerAddressService($this->connection))->list($accountId),
      'addressesAvailable' => true, 'pendingEmail' => $this->emailChanges()->pending($accountId), 'deletion' => $privacy['deletion'],
      'hasActiveTransactions' => $privacy['hasActiveTransactions'], 'sessionsAvailable' => true, 'sessions' => $sessionList,
      'serverNow' => time() * 1000, 'limits' => ['addresses' =>
        (new \RylvaGreen\Domain\Settings\SystemParameterStore($this->connection))->value('P-26')['addresses'], 'addressNote' => 50],
      'capabilities' => ['profile' => true, 'address' => true,
        'email' => !empty($account['hash_kata_sandi']) && $this->mailTransport !== null,
        'password' => !empty($account['hash_kata_sandi']) && $this->mailTransport !== null,
        'deletion' => $privacy['available'], 'revokeSession' => true],
    ];
  }
}
