<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Mail\PasswordEmailTemplate;
use RylvaGreen\Infrastructure\Security\PasswordHasher;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;

final class StaffProfileService
{
  private readonly AuditLogService $audit;
  private readonly PasswordHasher $hasher;
  private readonly PasswordPolicy $passwordPolicy;
  private readonly AuthMailOutbox $outbox;

  public function __construct(private readonly PDO $connection, private readonly array $settings,
    callable $breachChecker, private readonly bool $mailAvailable = true)
  {
    $this->audit = new AuditLogService($connection);
    $this->hasher = new PasswordHasher();
    $this->passwordPolicy = new PasswordPolicy($breachChecker);
    $this->outbox = new AuthMailOutbox($connection, new SecretBoxCrypto($settings['appKey']));
  }

  public function snapshot(array $actor, string $sessionHash): array
  {
    $account = $this->account($actor);
    $sessions = $this->connection->prepare("SELECT id, hash_id_sesi, info_agen_pengguna, prefiks_ip_terakhir,
      waktu_terlihat_terakhir FROM sesi_login WHERE akun_pengguna_id = ? AND jenis_kanal_sesi = 'STAF'
      AND status_mfa_terverifikasi = 1 AND waktu_dicabut IS NULL AND waktu_kedaluwarsa > UTC_TIMESTAMP()
      ORDER BY waktu_terlihat_terakhir DESC, id DESC");
    $sessions->execute([$account['id']]);
    $devices = [];
    $currentFound = false;
    foreach ($sessions->fetchAll(PDO::FETCH_ASSOC) as $row)
    {
      $current = hash_equals($sessionHash, $row['hash_id_sesi']);
      $currentFound = $currentFound || $current;
      $devices[] = ['id' => (string) $row['id'], 'device' => $row['info_agen_pengguna'] ?: 'Perangkat tidak diketahui',
        'ip' => $row['prefiks_ip_terakhir'] . (str_contains($row['prefiks_ip_terakhir'], ':') ? '/64' : '/24'),
        'current' => $current, 'lastActiveAt' => str_replace(' ', 'T', $row['waktu_terlihat_terakhir']) . 'Z'];
    }
    if (!$currentFound)
    {
      throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Sesi staf sudah berakhir. Masuk kembali untuk melanjutkan.');
    }
    $history = $this->connection->prepare("SELECT id, waktu_kejadian, kode_tindakan, hasil_tindakan
      FROM vw_log_audit WHERE pelaku_akun_id = ? AND kode_tindakan IN
      ('STAFF_LOGIN_SUCCEEDED', 'STAFF_BACKUP_LOGIN_SUCCEEDED', 'STAFF_MFA_FAILED', 'STAFF_LOGOUT',
       'STAFF_PROFILE_UPDATED', 'STAFF_PASSWORD_CHANGED', 'STAFF_SESSION_REVOKED')
      ORDER BY id DESC LIMIT 30");
    $history->execute([$account['id']]);
    return ['id' => (string) $account['id'], 'name' => $account['nama_lengkap'], 'email' => $account['email'],
      'phone' => $account['nomor_telepon'] ?? '', 'role' => $account['peran'], 'version' => (int) $account['versi_profil'],
      'mfaActive' => true, 'sessions' => $devices, 'activity' => array_map(static fn (array $row): array => [
        'id' => (string) $row['id'], 'action' => $row['kode_tindakan'], 'result' => $row['hasil_tindakan'],
        'at' => str_replace(' ', 'T', $row['waktu_kejadian']) . 'Z',
      ], $history->fetchAll(PDO::FETCH_ASSOC)), 'capabilities' => ['password' => $this->mailAvailable], 'isPreview' => false];
  }

  public function mutate(array $actor, string $sessionHash, string $action, array $input): array
  {
    $actions = ['profile' => 'STAFF_PROFILE_UPDATED', 'password' => 'STAFF_PASSWORD_CHANGED', 'revokeSession' => 'STAFF_SESSION_REVOKED'];
    $auditAction = $actions[$action] ?? throw new HttpException(403, 'ACCESS_DENIED', 'Tindakan akun tidak tersedia.');
    try
    {
      $fields = match ($action)
      {
        'profile' => ['name', 'phone', 'expectedVersion'],
        'password' => ['currentPassword', 'newPassword', 'confirmPassword', 'expectedVersion'],
        'revokeSession' => ['id', 'currentPassword', 'expectedVersion'],
      };
      if (array_diff(array_keys($input), $fields) !== [])
      {
        throw new HttpException(422, 'VALIDATION_FAILED', 'Isian tidak sesuai dengan tindakan akun yang dipilih.');
      }
      $verified = $this->account($actor);
      $newHash = null;
      if ($action !== 'profile')
      {
        $this->reauthenticate($verified, $input);
      }
      if ($action === 'password')
      {
        if (!$this->mailAvailable)
        {
          throw new HttpException(503, 'EMAIL_UNAVAILABLE', 'Pemberitahuan keamanan belum tersedia. Coba lagi nanti.');
        }
        $password = AuthInput::password(['password' => $input['newPassword'] ?? '',
          'confirmPassword' => $input['confirmPassword'] ?? '']);
        $this->passwordPolicy->validate($password, $verified['peran']);
        if ($this->hasher->verify($password, $verified['hash_kata_sandi']))
        {
          throw new HttpException(422, 'PASSWORD_REUSED', 'Gunakan kata sandi yang berbeda dari kata sandi saat ini.');
        }
        // Network breach checks and password hashing finish before database locks are acquired.
        $newHash = $this->hasher->hash($password);
      }
      $result = $this->audit->run(function (PDO $connection, callable $record) use
        ($actor, $sessionHash, $action, $input, $verified, $newHash, $auditAction): array
      {
        $account = $this->account($actor, true);
        $this->requireCurrentSession((int) $account['id'], $sessionHash);
        $version = $input['expectedVersion'] ?? null;
        if (!is_int($version) || $version < 1)
        {
          throw new HttpException(422, 'VALIDATION_FAILED', 'Muat profil terbaru sebelum menyimpan perubahan.');
        }
        if ((int) $account['versi_profil'] !== $version || !hash_equals($verified['hash_kata_sandi'], $account['hash_kata_sandi']))
        {
          throw new HttpException(409, 'ACCOUNT_CONFLICT', 'Akun sudah berubah. Muat data terbaru dan tinjau isian Anda.');
        }
        $before = null;
        $after = [];
        if ($action === 'profile')
        {
          $name = AuthInput::name($input);
          $phone = AuthInput::text($input, 'phone', 24) === '' ? null : AuthInput::phone($input);
          if ($name === $account['nama_lengkap'] && $phone === $account['nomor_telepon'])
          {
            throw new HttpException(422, 'ACCOUNT_UNCHANGED', 'Profil sama dengan informasi yang tersimpan.');
          }
          $update = $connection->prepare('UPDATE akun_pengguna SET nama_lengkap = ?, nomor_telepon = ? WHERE id = ?');
          $update->execute([$name, $phone, $account['id']]);
          $before = ['name' => $account['nama_lengkap'], 'phone' => $account['nomor_telepon']];
          $after = ['name' => $name, 'phone' => $phone];
        }
        elseif ($action === 'password')
        {
          $update = $connection->prepare('UPDATE akun_pengguna SET hash_kata_sandi = ? WHERE id = ?');
          $update->execute([$newHash, $account['id']]);
          $revoke = $connection->prepare("UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP(), muatan_sesi = NULL,
            alasan_pencabutan = 'GANTI_SANDI' WHERE akun_pengguna_id = ? AND hash_id_sesi <> ? AND waktu_dicabut IS NULL");
          $revoke->execute([$account['id'], $sessionHash]);
          $after = ['credentialChanged' => true, 'sessionsRevoked' => $revoke->rowCount()];
          $email = PasswordEmailTemplate::staffChanged($account['nama_lengkap'], $this->settings['baseUrl']);
          $this->outbox->enqueue($account, 'N_17', $email['subject'], $email['text'],
            'staff-change-password-' . $account['id'] . '-' . ($version + 1), htmlBody: $email['html']);
        }
        else
        {
          $id = AuthInput::text($input, 'id', 20);
          if (!ctype_digit($id))
          {
            throw new HttpException(404, 'SESSION_NOT_FOUND', 'Sesi perangkat tidak tersedia.');
          }
          $revoke = $connection->prepare("UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP(), muatan_sesi = NULL,
            alasan_pencabutan = 'DICABUT_PEMILIK' WHERE id = ? AND akun_pengguna_id = ? AND jenis_kanal_sesi = 'STAF'
            AND hash_id_sesi <> ? AND status_mfa_terverifikasi = 1
            AND waktu_dicabut IS NULL AND waktu_kedaluwarsa > UTC_TIMESTAMP()");
          $revoke->execute([$id, $account['id'], $sessionHash]);
          if ($revoke->rowCount() !== 1)
          {
            throw new HttpException(404, 'SESSION_NOT_FOUND', 'Sesi perangkat tidak tersedia. Gunakan Keluar untuk sesi ini.');
          }
          $after = ['sessionId' => $id, 'sessionsRevoked' => 1];
        }
        $update = $connection->prepare('UPDATE akun_pengguna SET versi_profil = versi_profil + 1 WHERE id = ?');
        $update->execute([$account['id']]);
        $record(['actorId' => (int) $account['id'], 'role' => $account['peran'], 'action' => $auditAction,
          'objectType' => 'akun_pengguna', 'objectId' => $account['id'], 'before' => $before,
          'after' => [...$after, 'version' => $version + 1], 'result' => 'BERHASIL']);
        return $after;
      });
    }
    catch (HttpException $error)
    {
      if ($error->errorCode !== 'AUDIT_BUSY' && isset($actor['id']) && in_array($actor['peran'] ?? '', ['ADMIN', 'SUPERADMIN'], true))
      {
        $this->audit->recordBestEffort(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => $auditAction,
          'objectType' => 'akun_pengguna', 'objectId' => $actor['id'], 'after' => ['errorCode' => $error->errorCode], 'result' => 'DITOLAK']);
      }
      throw $error;
    }
    return ['account' => $this->snapshot($actor, $sessionHash), 'outcome' => $action . 'Updated',
      'notificationQueued' => $action === 'password', ...$result, 'isPreview' => false];
  }

  private function account(array $actor, bool $lock = false): array
  {
    $read = $this->connection->prepare("SELECT id, nama_lengkap, email, nomor_telepon, peran, versi_profil, hash_kata_sandi
      FROM akun_pengguna WHERE id = ? AND peran IN ('ADMIN', 'SUPERADMIN') AND status_akun = 'AKTIF'
      AND status_mfa_aktif = 1" . ($lock ? ' FOR UPDATE' : ''));
    $read->execute([$actor['id'] ?? 0]);
    $account = $read->fetch(PDO::FETCH_ASSOC);
    if (!$account || !in_array($actor['peran'] ?? '', ['ADMIN', 'SUPERADMIN'], true)
      || $actor['peran'] !== $account['peran'] || !is_string($account['hash_kata_sandi']))
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Gunakan akun staf aktif yang telah melewati MFA.');
    }
    return $account;
  }

  private function requireCurrentSession(int $accountId, string $sessionHash): void
  {
    $read = $this->connection->prepare("SELECT id FROM sesi_login WHERE akun_pengguna_id = ? AND hash_id_sesi = ?
      AND jenis_kanal_sesi = 'STAF' AND status_mfa_terverifikasi = 1 AND waktu_dicabut IS NULL
      AND waktu_kedaluwarsa > UTC_TIMESTAMP() FOR UPDATE");
    $read->execute([$accountId, $sessionHash]);
    if ($read->fetchColumn() === false)
    {
      throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Sesi staf sudah berakhir. Masuk kembali untuk melanjutkan.');
    }
  }

  private function reauthenticate(array $account, array $input): void
  {
    if (!$this->hasher->verify(AuthInput::text($input, 'currentPassword', 128, false), $account['hash_kata_sandi']))
    {
      throw new HttpException(422, 'WRONG_PASSWORD', 'Kata sandi saat ini tidak cocok.', ['field' => 'currentPassword']);
    }
  }
}
