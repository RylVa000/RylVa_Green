<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Mail\AccountEmailLayout;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\PasswordHasher;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\SecurityEventLogger;
use RylvaGreen\Infrastructure\Security\TotpMfaService;
use RylvaGreen\Http\Request;

final class StaffEnrollmentService
{
  public function __construct(
    private readonly PDO $connection,
    private readonly SecretBoxCrypto $crypto,
    private readonly PasswordPolicy $policy,
    private readonly AuthMailOutbox $outbox,
    private readonly string $secret,
    private readonly string $baseUrl
  )
  {
  }

  public function invite(array $actor, array $input): int
  {
    if ($actor['peran'] !== 'SUPERADMIN')
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Hanya SuperAdmin yang dapat mengundang Admin.');
    }
    $email = AuthInput::email($input);
    $name = AuthInput::name($input);
    $password = AuthInput::text($input, 'currentPassword', 128, false);
    return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $record) use ($actor, $email, $name, $password): int
    {
      $verify = $connection->prepare("SELECT hash_kata_sandi FROM akun_pengguna WHERE id = ?
        AND peran = 'SUPERADMIN' AND status_akun = 'AKTIF' AND status_mfa_aktif = 1 FOR UPDATE");
      $verify->execute([$actor['id']]);
      $hash = $verify->fetchColumn();
      if (!is_string($hash) || !(new PasswordHasher())->verify($password, $hash))
      {
        throw new HttpException(401, 'REAUTHENTICATION_REQUIRED', 'Konfirmasi kata sandi SuperAdmin Anda.');
      }
      $read = $connection->prepare('SELECT * FROM akun_pengguna WHERE email = ? FOR UPDATE');
      $read->execute([$email]);
      $account = $read->fetch(PDO::FETCH_ASSOC);
      if ($account && ($account['peran'] !== 'ADMIN' || $account['status_akun'] !== 'BELUM_TERVERIFIKASI'))
      {
        throw new HttpException(409, 'STAFF_EMAIL_UNAVAILABLE', 'Email tersebut tidak dapat digunakan untuk undangan Admin baru.');
      }
      $created = !$account;
      if (!$account)
      {
        $insert = $connection->prepare("INSERT INTO akun_pengguna (peran, email, nama_lengkap)
          VALUES ('ADMIN', ?, ?)");
        $insert->execute([$email, $name]);
        $account = ['id' => (int) $connection->lastInsertId(), 'email' => $email, 'nama_lengkap' => $name];
      }
      $messageId = $this->queueActivation([...$account, 'peran' => 'ADMIN']);
      $record(['actorId' => (int) $actor['id'], 'role' => 'SUPERADMIN',
        'action' => $created ? 'STAFF_INVITATION_CREATED' : 'STAFF_INVITATION_REISSUED',
        'objectType' => 'akun_pengguna', 'objectId' => (int) $account['id'],
        'before' => $created ? null : ['status' => 'BELUM_TERVERIFIKASI'],
        'after' => ['role' => 'ADMIN', 'status' => 'BELUM_TERVERIFIKASI', 'invitation' => 'ACTIVE'],
        'result' => 'BERHASIL']);
      return $messageId;
    });
  }

  public function bootstrap(array $owners, bool $resendPending = false): array
  {
    if (PHP_SAPI !== 'cli')
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Bootstrap staf hanya tersedia melalui CLI.');
    }
    $owners = InitialStaffOwners::validate($owners);
    $databaseName = (string) $this->connection->query('SELECT DATABASE()')->fetchColumn();
    $lockName = 'rylva-initial-staff-' . substr(hash('sha256', $databaseName), 0, 40);
    $lock = $this->connection->prepare('SELECT GET_LOCK(?, 5)');
    $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1)
    {
      throw new HttpException(409, 'BOOTSTRAP_BUSY', 'Bootstrap lain sedang berjalan. Coba lagi setelah selesai.');
    }
    try
    {
      return (new TransactionManager($this->connection))->run(function (PDO $connection) use ($owners, $resendPending): array
      {
        $existing = $connection->query("SELECT id, email, status_akun, status_mfa_aktif, hash_kata_sandi,
          rahasia_mfa_terenkripsi
          FROM akun_pengguna WHERE peran = 'SUPERADMIN' ORDER BY id FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC);
        if (!$resendPending && $existing !== [])
        {
          throw new HttpException(409, 'BOOTSTRAP_ALREADY_STARTED', 'Akun SuperAdmin sudah tersedia. Bootstrap awal tidak dapat diulang.');
        }
        $expectedEmails = array_column($owners, 'email');
        $existingEmails = array_column($existing, 'email');
        sort($expectedEmails);
        sort($existingEmails);
        if ($resendPending && (count($existing) !== 2 || $expectedEmails !== $existingEmails))
        {
          throw new HttpException(409, 'BOOTSTRAP_OWNER_MISMATCH', 'Kirim ulang hanya berlaku untuk kedua pemilik bootstrap semula.');
        }
        $pendingCount = 0;
        foreach ($existing as $account)
        {
          if ($account['status_akun'] === 'BELUM_TERVERIFIKASI' && !$account['status_mfa_aktif']
            && $account['hash_kata_sandi'] === null && $account['rahasia_mfa_terenkripsi'] === null)
          {
            $pendingCount++;
            continue;
          }
          if ($account['status_akun'] !== 'AKTIF' || !$account['status_mfa_aktif']
            || !is_string($account['hash_kata_sandi']) || !is_string($account['rahasia_mfa_terenkripsi']))
          {
            throw new HttpException(409, 'BOOTSTRAP_CLOSED', 'Bootstrap tidak dapat mengubah akun yang telah dinonaktifkan atau diubah.');
          }
        }
        if ($resendPending && $pendingCount === 0)
        {
          throw new HttpException(409, 'BOOTSTRAP_CLOSED', 'Kedua pemilik sudah aktif. Bootstrap tidak dapat mereset akun.');
        }
        $messageIds = [];
        foreach ($owners as $owner)
        {
          $read = $connection->prepare('SELECT * FROM akun_pengguna WHERE email = ? FOR UPDATE');
          $read->execute([$owner['email']]);
          $account = $read->fetch(PDO::FETCH_ASSOC);
          if ($resendPending && $account['status_akun'] === 'AKTIF')
          {
            continue;
          }
          if (!$resendPending)
          {
            if ($account !== false)
            {
              throw new HttpException(409, 'BOOTSTRAP_EMAIL_UNAVAILABLE', 'Email pemilik sudah digunakan. Tidak ada peran akun yang diubah.');
            }
            $insert = $connection->prepare("INSERT INTO akun_pengguna (peran, email, nama_lengkap)
              VALUES ('SUPERADMIN', ?, ?)");
            $insert->execute([$owner['email'], $owner['name']]);
            $account = ['id' => (int) $connection->lastInsertId(), 'email' => $owner['email'],
              'nama_lengkap' => $owner['name'], 'peran' => 'SUPERADMIN'];
          }
          $messageIds[] = $this->queueActivation($account);
          (new SecurityEventLogger($connection))->record('STAFF_BOOTSTRAP_INVITATION',
            new Request('CLI', '/cli/staff-bootstrap'), (int) $account['id'],
            ['channel' => 'staff', 'code' => $resendPending ? 'REISSUED' : 'CREATED'], 'INFO');
        }
        return ['queued' => count($messageIds), 'messageIds' => $messageIds, 'resendPending' => $resendPending];
      });
    }
    finally
    {
      $release = $this->connection->prepare('SELECT RELEASE_LOCK(?)');
      $release->execute([$lockName]);
    }
  }

  public function prepare(string $token, string $password): array
  {
    if (!preg_match('/^[a-f0-9]{64}$/D', $token))
    {
      throw $this->unavailable();
    }
    $digest = hash_hmac('sha256', $token, $this->secret);
    $challenge = $this->challenge($digest);
    $this->policy->validate($password, $challenge['peran']);
    $secret = (new TotpMfaService())->generateSecret();
    return [
      'public' => ['secret' => $secret, 'role' => $challenge['peran'], 'isPreview' => false],
      'pending' => [
        'challengeHash' => $digest,
        'accountId' => (int) $challenge['id'],
        'passwordHash' => (new PasswordHasher())->hash($password),
        'encryptedSecret' => $this->crypto->encrypt($secret),
        'expiresAt' => min(time() + 600, strtotime($challenge['waktu_kedaluwarsa'] . ' UTC')),
      ],
    ];
  }

  public function complete(array $pending, string $code): array
  {
    if ((int) ($pending['expiresAt'] ?? 0) <= time())
    {
      throw $this->unavailable();
    }
    $result = (new TransactionManager($this->connection))->run(function (PDO $connection) use ($pending, $code): array
    {
      $account = $this->challenge($pending['challengeHash'], true);
      if ((int) $account['id'] !== $pending['accountId'])
      {
        throw $this->unavailable();
      }
      $counter = (new TotpMfaService())->matchCounter($this->crypto->decrypt($pending['encryptedSecret']), $code, time());
      if ($counter === null)
      {
        $attempts = (int) $account['jumlah_percobaan_salah'] + 1;
        $update = $connection->prepare('UPDATE kode_verifikasi SET jumlah_percobaan_salah = ?,
          waktu_dibatalkan = CASE WHEN ? >= batas_maksimum_percobaan THEN UTC_TIMESTAMP() ELSE NULL END WHERE id = ?');
        $update->execute([$attempts, $attempts, $account['challengeId']]);
        return ['invalid' => true, 'locked' => $attempts >= (int) $account['batas_maksimum_percobaan']];
      }
      $backup = $account['peran'] === 'SUPERADMIN' ? StaffMfaService::createBackupCodes() : ['codes' => [], 'hashes' => []];
      $update = $connection->prepare("UPDATE akun_pengguna SET hash_kata_sandi = ?, rahasia_mfa_terenkripsi = ?,
        status_mfa_aktif = 1, hash_kode_cadangan_mfa = ?, counter_mfa_terakhir = ?, status_akun = 'AKTIF' WHERE id = ?");
      $update->execute([$pending['passwordHash'], $pending['encryptedSecret'],
        json_encode($backup['hashes'], JSON_THROW_ON_ERROR), $counter, $account['id']]);
      $consume = $connection->prepare('UPDATE kode_verifikasi SET waktu_digunakan = UTC_TIMESTAMP() WHERE id = ?');
      $consume->execute([$account['challengeId']]);
      return ['accountId' => (int) $account['id'], 'role' => $account['peran'], 'backupCodes' => $backup['codes']];
    });
    if (!empty($result['invalid']))
    {
      throw new HttpException(422, $result['locked'] ? 'CODE_LOCKED' : 'MFA_INVALID',
        $result['locked'] ? 'Batas kesalahan tercapai. Minta undangan baru kepada SuperAdmin.' : 'Kode autentikator belum sesuai. Periksa dan coba lagi.');
    }
    return $result;
  }

  /**
   * Dipakai StaffManagementService di dalam transaksi auditnya: membatalkan token aktif lalu
   * mengantrekan tautan aktivasi baru untuk akun Admin yang belum memiliki kredensial.
   */
  public function reissueInvitation(array $account, bool $securityChange = false): int
  {
    if ($securityChange)
    {
      $subject = 'Perubahan keamanan akun staf RylVa Green';
      $text = 'Kata sandi dan MFA akun staf Anda telah direset setelah pemeriksaan identitas. Sesi aktif dicabut. '
        . 'Periksa email aktivasi terpisah untuk menetapkan kata sandi dan MFA baru. Jika tidak mengenali perubahan, hubungi pemegang akun SuperAdmin lain.';
      $html = AccountEmailLayout::render('Keamanan akun staf', $subject,
        '<p>' . AccountEmailLayout::greeting($account['nama_lengkap']) . '</p><p>' . $text . '</p>',
        'Jangan membagikan kata sandi, kode MFA, atau kode cadangan.', $this->baseUrl);
      $this->outbox->enqueue($account, 'N_17', $subject, $text,
        'staff-security-reset-' . bin2hex(random_bytes(16)), htmlBody: $html);
    }
    return $this->queueActivation($account);
  }

  private function queueActivation(array $account): int
  {
    $cancel = $this->connection->prepare("UPDATE kode_verifikasi SET waktu_dibatalkan = UTC_TIMESTAMP()
      WHERE akun_pengguna_id = ? AND tujuan_verifikasi = 'AKTIVASI_AKUN_ADMIN'
        AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL");
    $cancel->execute([$account['id']]);
    $token = bin2hex(random_bytes(32));
    $expiresAt = time() + 86400;
    $insert = $this->connection->prepare("INSERT INTO kode_verifikasi
      (akun_pengguna_id, tujuan_verifikasi, email_tujuan, hash_kode_atau_token, waktu_kedaluwarsa, alamat_ip_peminta)
      VALUES (?, 'AKTIVASI_AKUN_ADMIN', ?, ?, ?, ?)");
    $insert->execute([$account['id'], $account['email'], hash_hmac('sha256', $token, $this->secret),
      gmdate('Y-m-d H:i:s', $expiresAt), ClientIpResolver::resolve()]);
    $challengeId = (int) $this->connection->lastInsertId();
    $url = AccountEmailLayout::pageUrl($this->baseUrl, '/pages/auth/staff-login.html') . '#activation=' . $token;
    $role = $account['peran'] === 'SUPERADMIN' ? 'SuperAdmin' : 'Admin';
    $body = '<p>' . AccountEmailLayout::greeting($account['nama_lengkap']) . '</p>'
      . '<p>Anda diundang sebagai ' . $role . ' RylVa Green. Tetapkan kata sandi dan daftarkan autentikator untuk mengaktifkan akun.</p>'
      . '<p>Tautan berlaku selama 24 jam dan hanya dapat digunakan sekali.</p>'
      . AccountEmailLayout::action('Aktifkan Akun Staf', $url);
    $html = AccountEmailLayout::render('Aktivasi akun staf', 'Undangan ' . $role . ' RylVa Green', $body,
      'Jika Anda tidak mengenali undangan ini, abaikan email dan hubungi pengelola toko.', $this->baseUrl);
    return $this->outbox->enqueue($account, 'N_01', 'Aktivasi akun staf RylVa Green',
      'Aktifkan akun ' . $role . " Anda dalam 24 jam dengan menetapkan kata sandi dan MFA.\n\n" . $url,
      'staff-activation-' . $challengeId, $challengeId, $expiresAt, htmlBody: $html);
  }

  private function challenge(string $hash, bool $lock = false): array
  {
    $read = $this->connection->prepare("SELECT a.*, c.id AS challengeId, c.waktu_kedaluwarsa,
      c.jumlah_percobaan_salah, c.batas_maksimum_percobaan FROM akun_pengguna a
      JOIN kode_verifikasi c ON c.akun_pengguna_id = a.id
      WHERE c.hash_kode_atau_token = ? AND c.tujuan_verifikasi = 'AKTIVASI_AKUN_ADMIN'
        AND c.waktu_digunakan IS NULL AND c.waktu_dibatalkan IS NULL AND c.waktu_kedaluwarsa > UTC_TIMESTAMP()
        AND c.jumlah_percobaan_salah < c.batas_maksimum_percobaan
        AND a.status_akun = 'BELUM_TERVERIFIKASI' AND a.peran IN ('ADMIN', 'SUPERADMIN')
      LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
    $read->execute([$hash]);
    $account = $read->fetch(PDO::FETCH_ASSOC);
    if ($account === false)
    {
      throw $this->unavailable();
    }
    return $account;
  }

  private function unavailable(): HttpException
  {
    return new HttpException(422, 'INVITATION_UNAVAILABLE', 'Undangan tidak valid, kedaluwarsa, atau sudah digunakan. Minta undangan baru kepada SuperAdmin.');
  }
}
