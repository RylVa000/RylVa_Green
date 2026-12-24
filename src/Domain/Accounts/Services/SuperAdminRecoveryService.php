<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Mail\AccountEmailLayout;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Security\PasswordHasher;

/**
 * Pemilik membuktikan kata sandi melalui sesi pending MFA dan kode email.
 * SuperAdmin aktif lain menyetujui setelah MFA dan konfirmasi sandinya sendiri.
 * Dengan dua pemegang akun, pengaju dan penyetuju tetap dua orang berbeda.
 */
final class SuperAdminRecoveryService
{
  public const PROOF_PASSWORD_AND_EMAIL = 'PASSWORD_AND_EMAIL';
  public const PROOF_EMAIL_LOST_CREDENTIALS = 'EMAIL_ONLY_LOST_CREDENTIALS';

  private readonly AuditLogService $audit;

  public function __construct(
    private readonly PDO $connection,
    private readonly StaffEnrollmentService $enrollment,
    private readonly AuthMailOutbox $outbox,
    private readonly string $secret,
    private readonly string $baseUrl
  )
  {
    $this->audit = new AuditLogService($connection);
  }

  public function issue(int $accountId, string $credentialProof): array
  {
    return $this->audit->run(function (PDO $connection, callable $record) use ($accountId, $credentialProof): array
    {
      $account = $this->target($accountId);
      if (!hash_equals($this->passwordProof($account['hash_kata_sandi']), $credentialProof))
      {
        throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Keamanan akun telah berubah. Masuk kembali sebelum meminta pemulihan.');
      }
      $this->requireBackupOwner($accountId);
      $code = (string) random_int(100000, 999999);
      $expiresAt = time() + 300;
      $subject = 'Konfirmasi permintaan pemulihan MFA SuperAdmin';
      $text = "Kode konfirmasi Anda: " . $code . ". Berlaku 5 menit. Kode ini hanya mengajukan pemulihan; persetujuan SuperAdmin lain tetap diperlukan.";
      $html = AccountEmailLayout::render('Pemulihan MFA SuperAdmin', $subject,
        '<p>' . AccountEmailLayout::greeting($account['nama_lengkap']) . '</p><p>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p>',
        'Jika Anda tidak meminta pemulihan, jangan berikan kode ini dan hubungi SuperAdmin lain.', $this->baseUrl);
      $messageId = $this->outbox->enqueue($account, 'N_17', $subject, $text,
        'superadmin-recovery-' . bin2hex(random_bytes(16)), expiresAt: $expiresAt, htmlBody: $html);
      $record($this->entry($accountId, 'SUPERADMIN_RECOVERY_PROOF_QUEUED', ['proof' => 'EMAIL']));
      return ['messageId' => $messageId, 'proof' => [
        'accountId' => $accountId, 'digest' => $this->digest($accountId . ':' . $code),
        'expiresAt' => $expiresAt, 'attempts' => 0, 'revision' => $this->revision($account),
        'identityProof' => self::PROOF_PASSWORD_AND_EMAIL,
      ]];
    });
  }

  /**
   * Menerbitkan kode konfirmasi 6 digit untuk SuperAdmin yang lupa kata sandi
   * atau kehilangan kata sandi sekaligus autentikator, agar dapat mengajukan banding
   * ke SuperAdmin kedua. Mengembalikan null bila akun tidak memenuhi syarat
   * (anti-enumerasi email).
   */
  public function issueLostCredentials(string $email): ?array
  {
    $normalized = AuthInput::email(['email' => $email]);
    return $this->audit->run(function (PDO $connection, callable $record) use ($normalized): ?array
    {
      $read = $connection->prepare("SELECT * FROM akun_pengguna
        WHERE email = ? AND peran = 'SUPERADMIN' AND status_akun = 'AKTIF'
          AND status_mfa_aktif = 1 LIMIT 1 FOR UPDATE");
      $read->execute([$normalized]);
      $account = $read->fetch(PDO::FETCH_ASSOC);
      if (!$account || !$account['hash_kata_sandi'] || !$account['rahasia_mfa_terenkripsi'])
      {
        return null;
      }
      $accountId = (int) $account['id'];
      $backupCheck = $connection->prepare("SELECT COUNT(*) FROM akun_pengguna WHERE id <> ?
        AND peran = 'SUPERADMIN' AND status_akun = 'AKTIF' AND status_mfa_aktif = 1
        AND hash_kata_sandi IS NOT NULL AND rahasia_mfa_terenkripsi IS NOT NULL");
      $backupCheck->execute([$accountId]);
      if ((int) $backupCheck->fetchColumn() < 1)
      {
        return null;
      }
      $code = (string) random_int(100000, 999999);
      $expiresAt = time() + 300;
      $subject = 'Konfirmasi banding pemulihan akses SuperAdmin';
      $text = 'Kode konfirmasi Anda: ' . $code . '. Berlaku 5 menit. '
        . 'Kode ini digunakan untuk mengajukan banding pemulihan akses (hilang kata sandi atau autentikator) '
        . 'ke SuperAdmin lain. Kode ini belum mereset akun sampai SuperAdmin kedua memverifikasi identitas Anda dan menyetujuinya.';
      $html = AccountEmailLayout::render(
        'Banding pemulihan akses SuperAdmin',
        $subject,
        '<p>' . AccountEmailLayout::greeting($account['nama_lengkap']) . '</p><p>'
          . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p>',
        'Jika Anda tidak mengajukan pemulihan akses, abaikan email ini, jangan bagikan kode, dan segera hubungi SuperAdmin lain.',
        $this->baseUrl
      );
      $messageId = $this->outbox->enqueue(
        $account,
        'N_17',
        $subject,
        $text,
        'superadmin-lost-access-' . bin2hex(random_bytes(16)),
        expiresAt: $expiresAt,
        htmlBody: $html
      );
      $record($this->entry($accountId, 'SUPERADMIN_RECOVERY_PROOF_QUEUED', [
        'proof' => self::PROOF_EMAIL_LOST_CREDENTIALS,
      ]));
      return [
        'messageId' => $messageId,
        'proof' => [
          'accountId' => $accountId,
          'digest' => $this->digest('lost:' . $accountId . ':' . $code),
          'expiresAt' => $expiresAt,
          'attempts' => 0,
          'revision' => $this->revision($account),
          'identityProof' => self::PROOF_EMAIL_LOST_CREDENTIALS,
        ],
      ];
    });
  }

  public function requestLostCredentials(array $proof, string $code, string $reason): int
  {
    $accountId = (int) ($proof['accountId'] ?? 0);
    if (($proof['identityProof'] ?? '') !== self::PROOF_EMAIL_LOST_CREDENTIALS
      || $accountId < 1
      || ($proof['expiresAt'] ?? 0) <= time()
      || ($proof['attempts'] ?? 5) > 5
      || !preg_match('/^[0-9]{6}$/D', $code)
      || !hash_equals((string) ($proof['digest'] ?? ''), $this->digest('lost:' . $accountId . ':' . $code)))
    {
      throw new HttpException(
        422,
        'RECOVERY_PROOF_INVALID',
        'Kode tidak sesuai atau kedaluwarsa. Periksa kode dari email; setelah lima kesalahan, minta kode baru.'
      );
    }
    $cleanReason = self::reason($reason);
    return $this->audit->run(function (PDO $connection, callable $record) use ($accountId, $proof, $cleanReason): int
    {
      $account = $this->target($accountId);
      $this->requireBackupOwner($accountId);
      if (!hash_equals((string) ($proof['revision'] ?? ''), $this->revision($account)))
      {
        throw new HttpException(409, 'RECOVERY_STALE', 'Keamanan akun telah berubah. Minta kode baru untuk mengajukan banding.');
      }
      $expire = $connection->prepare("UPDATE persetujuan_operasi_sensitif SET status_persetujuan = 'KEDALUWARSA'
        WHERE jenis_operasi = 'RESET_MFA_SUPERADMIN' AND id_objek_target = ?
          AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'
          AND (dibuat_pada <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)
            OR JSON_UNQUOTE(JSON_EXTRACT(usulan_perubahan_json, '$.revision')) <> ?)");
      $expire->execute([$accountId, $this->revision($account)]);
      $existing = $connection->prepare("SELECT id FROM persetujuan_operasi_sensitif
        WHERE jenis_operasi = 'RESET_MFA_SUPERADMIN' AND id_objek_target = ?
          AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'
          AND dibuat_pada > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) LIMIT 1 FOR UPDATE");
      $existing->execute([$accountId]);
      $id = $existing->fetchColumn();
      if ($id !== false)
      {
        return (int) $id;
      }
      $insert = $connection->prepare("INSERT INTO persetujuan_operasi_sensitif
        (jenis_operasi, jenis_objek_target, id_objek_target, pengaju_akun_id,
         alasan_tertulis_pengajuan, usulan_perubahan_json)
        VALUES ('RESET_MFA_SUPERADMIN', 'akun_pengguna', ?, ?, ?, ?)");
      $insert->execute([$accountId, $accountId, $cleanReason, json_encode([
        'identityProof' => self::PROOF_EMAIL_LOST_CREDENTIALS,
        'revision' => $this->revision($account),
      ], JSON_THROW_ON_ERROR)]);
      $requestId = (int) $connection->lastInsertId();
      $record($this->entry($accountId, 'SUPERADMIN_RECOVERY_REQUESTED', [
        'requestId' => $requestId,
        'identityProof' => self::PROOF_EMAIL_LOST_CREDENTIALS,
      ]));
      return $requestId;
    });
  }

  public function request(array $proof, string $code, string $reason): int
  {
    if (($proof['expiresAt'] ?? 0) <= time() || ($proof['attempts'] ?? 5) > 5
      || !preg_match('/^[0-9]{6}$/D', $code)
      || !hash_equals((string) ($proof['digest'] ?? ''), $this->digest(($proof['accountId'] ?? 0) . ':' . $code)))
    {
      throw new HttpException(422, 'RECOVERY_PROOF_INVALID', 'Kode tidak sesuai atau kedaluwarsa. Periksa kode; setelah lima kesalahan, masuk dan minta kode baru.');
    }
    $reason = self::reason($reason);
    $accountId = (int) $proof['accountId'];
    return $this->audit->run(function (PDO $connection, callable $record) use ($accountId, $proof, $reason): int
    {
      $account = $this->target($accountId);
      $this->requireBackupOwner($accountId);
      if (!hash_equals($proof['revision'], $this->revision($account)))
      {
        throw new HttpException(409, 'RECOVERY_STALE', 'Keamanan akun telah berubah. Masuk kembali untuk mengajukan pemulihan.');
      }
      $expire = $connection->prepare("UPDATE persetujuan_operasi_sensitif SET status_persetujuan = 'KEDALUWARSA'
        WHERE jenis_operasi = 'RESET_MFA_SUPERADMIN' AND id_objek_target = ?
          AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'
          AND (dibuat_pada <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)
            OR JSON_UNQUOTE(JSON_EXTRACT(usulan_perubahan_json, '$.revision')) <> ?)");
      $expire->execute([$accountId, $this->revision($account)]);
      $existing = $connection->prepare("SELECT id FROM persetujuan_operasi_sensitif
        WHERE jenis_operasi = 'RESET_MFA_SUPERADMIN' AND id_objek_target = ?
          AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'
          AND dibuat_pada > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) LIMIT 1 FOR UPDATE");
      $existing->execute([$accountId]);
      $id = $existing->fetchColumn();
      if ($id !== false)
      {
        return (int) $id;
      }
      $insert = $connection->prepare("INSERT INTO persetujuan_operasi_sensitif
        (jenis_operasi, jenis_objek_target, id_objek_target, pengaju_akun_id,
         alasan_tertulis_pengajuan, usulan_perubahan_json)
        VALUES ('RESET_MFA_SUPERADMIN', 'akun_pengguna', ?, ?, ?, ?)");
      $insert->execute([$accountId, $accountId, $reason, json_encode([
        'identityProof' => 'PASSWORD_AND_EMAIL', 'revision' => $this->revision($account),
      ], JSON_THROW_ON_ERROR)]);
      $requestId = (int) $connection->lastInsertId();
      $record($this->entry($accountId, 'SUPERADMIN_RECOVERY_REQUESTED', ['requestId' => $requestId]));
      return $requestId;
    });
  }

  public function pending(): array
  {
    $rows = $this->connection->query("SELECT p.id, p.id_objek_target AS accountId,
        p.alasan_tertulis_pengajuan AS reason, p.dibuat_pada AS createdAt, a.nama_lengkap AS name,
        JSON_UNQUOTE(JSON_EXTRACT(p.usulan_perubahan_json, '$.identityProof')) AS identityProof
      FROM persetujuan_operasi_sensitif p JOIN akun_pengguna a ON a.id = p.id_objek_target
      WHERE p.jenis_operasi = 'RESET_MFA_SUPERADMIN' AND p.jenis_objek_target = 'akun_pengguna'
        AND p.status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'
        AND p.dibuat_pada > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)
      ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static fn (array $row): array => [
      ...$row, 'id' => (int) $row['id'], 'accountId' => (int) $row['accountId'],
      'identityProof' => (string) ($row['identityProof'] ?? self::PROOF_PASSWORD_AND_EMAIL),
      'createdAt' => str_replace(' ', 'T', $row['createdAt']) . 'Z',
    ], $rows);
  }

  public function decide(array $actor, array $input, bool $approve): array
  {
    try
    {
      return $this->decideVerified($actor, $input, $approve);
    }
    catch (HttpException $error)
    {
      if ($error->errorCode !== 'AUDIT_BUSY' && isset($actor['id']) && in_array($actor['peran'] ?? '', ['ADMIN', 'SUPERADMIN'], true))
      {
        $this->audit->recordBestEffort(['actorId' => (int) $actor['id'], 'role' => $actor['peran'],
          'action' => 'SUPERADMIN_RECOVERY_DECISION_DENIED', 'objectType' => 'akun_pengguna',
          'objectId' => (int) $actor['id'], 'after' => ['code' => $error->errorCode], 'result' => 'DITOLAK']);
      }
      throw $error;
    }
  }

  private function decideVerified(array $actor, array $input, bool $approve): array
  {
    if (($actor['peran'] ?? '') !== 'SUPERADMIN')
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Hanya SuperAdmin yang dapat memutuskan pemulihan.');
    }
    $requestId = filter_var($input['requestId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($requestId === false)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Permintaan tidak valid.');
    }
    $reason = self::reason(AuthInput::text($input, 'reason', 500));
    $password = AuthInput::text($input, 'currentPassword', 128, false);
    if ($approve && ($input['identityVerified'] ?? false) !== true)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Konfirmasikan bahwa identitas pemilik akun telah diperiksa.');
    }
    return $this->audit->run(function (PDO $connection, callable $record) use ($actor, $requestId, $reason, $password, $approve): array
    {
      $approver = $this->target((int) $actor['id']);
      if (!(new PasswordHasher())->verify($password, $approver['hash_kata_sandi']))
      {
        throw new HttpException(401, 'REAUTHENTICATION_REQUIRED', 'Konfirmasikan kata sandi SuperAdmin Anda.');
      }
      $read = $connection->prepare("SELECT * FROM persetujuan_operasi_sensitif
        WHERE id = ? AND jenis_operasi = 'RESET_MFA_SUPERADMIN' AND jenis_objek_target = 'akun_pengguna'
          AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'
          AND dibuat_pada > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) FOR UPDATE");
      $read->execute([$requestId]);
      $request = $read->fetch(PDO::FETCH_ASSOC);
      if (!$request)
      {
        throw new HttpException(409, 'RECOVERY_UNAVAILABLE', 'Permintaan telah diputuskan atau kedaluwarsa. Muat ulang daftar.');
      }
      $accountId = (int) $request['id_objek_target'];
      if ((int) $actor['id'] === $accountId || (int) $actor['id'] === (int) $request['pengaju_akun_id'])
      {
        throw new HttpException(403, 'SECOND_APPROVER_REQUIRED', 'Pemulihan wajib diputuskan oleh SuperAdmin lain.');
      }
      $account = $this->target($accountId);
      $proposal = json_decode($request['usulan_perubahan_json'], true, 16, JSON_THROW_ON_ERROR);
      $proofMode = (string) ($proposal['identityProof'] ?? '');
      if ((int) $request['pengaju_akun_id'] !== $accountId
        || !in_array($proofMode, [self::PROOF_PASSWORD_AND_EMAIL, self::PROOF_EMAIL_LOST_CREDENTIALS], true)
        || !hash_equals($this->revision($account), (string) ($proposal['revision'] ?? '')))
      {
        throw new HttpException(409, 'RECOVERY_STALE', 'Keamanan akun telah berubah. Pemilik perlu mengajukan permintaan baru.');
      }
      $messageId = null;
      if ($approve)
      {
        $clear = $connection->prepare("UPDATE akun_pengguna SET hash_kata_sandi = NULL,
          rahasia_mfa_terenkripsi = NULL, status_mfa_aktif = 0, hash_kode_cadangan_mfa = NULL,
          counter_mfa_terakhir = NULL, status_akun = 'BELUM_TERVERIFIKASI',
          jumlah_gagal_login_berturut = 0, waktu_terkunci_hingga = NULL WHERE id = ?");
        $clear->execute([$accountId]);
        $sessions = $connection->prepare("UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP(),
          alasan_pencabutan = 'RESET_MFA', muatan_sesi = NULL WHERE akun_pengguna_id = ? AND waktu_dicabut IS NULL");
        $sessions->execute([$accountId]);
        $cancel = $connection->prepare('UPDATE kode_verifikasi SET waktu_dibatalkan = UTC_TIMESTAMP()
          WHERE akun_pengguna_id = ? AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL');
        $cancel->execute([$accountId]);
        $messageId = $this->enrollment->reissueInvitation($account, true);
      }
      $update = $connection->prepare('UPDATE persetujuan_operasi_sensitif SET status_persetujuan = ?,
        penyetuju_kedua_akun_id = ?, catatan_penyetuju_kedua = ?, waktu_diputuskan = UTC_TIMESTAMP(),
        waktu_dieksekusi = ? WHERE id = ?');
      $update->execute([$approve ? 'DISETUJUI_DAN_DIEKSEKUSI' : 'DITOLAK', $actor['id'], $reason,
        $approve ? gmdate('Y-m-d H:i:s') : null, $requestId]);
      $record($this->entry((int) $actor['id'], $approve ? 'SUPERADMIN_RECOVERY_APPROVED' : 'SUPERADMIN_RECOVERY_REJECTED',
        ['requestId' => $requestId, 'accountId' => $accountId, 'identityProof' => $proofMode]));
      return ['requestId' => $requestId, 'messageId' => $messageId];
    });
  }

  private function target(int $id): array
  {
    $read = $this->connection->prepare("SELECT * FROM akun_pengguna WHERE id = ? AND peran = 'SUPERADMIN'
      AND status_akun = 'AKTIF' AND status_mfa_aktif = 1 FOR UPDATE");
    $read->execute([$id]);
    $account = $read->fetch(PDO::FETCH_ASSOC);
    if (!$account || !$account['hash_kata_sandi'] || !$account['rahasia_mfa_terenkripsi'])
    {
      throw new HttpException(409, 'RECOVERY_UNAVAILABLE', 'Pemulihan memerlukan akun SuperAdmin aktif yang telah mendaftarkan MFA.');
    }
    return $account;
  }

  private function requireBackupOwner(int $id): void
  {
    $read = $this->connection->prepare("SELECT COUNT(*) FROM akun_pengguna WHERE id <> ?
      AND peran = 'SUPERADMIN' AND status_akun = 'AKTIF' AND status_mfa_aktif = 1
      AND hash_kata_sandi IS NOT NULL AND rahasia_mfa_terenkripsi IS NOT NULL");
    $read->execute([$id]);
    if ((int) $read->fetchColumn() < 1)
    {
      throw new HttpException(409, 'SECOND_APPROVER_REQUIRED', 'Diperlukan akun SuperAdmin lain yang aktif untuk menyetujui pemulihan.');
    }
  }

  private function revision(array $account): string
  {
    return $this->digest($account['id'] . ':' . $account['hash_kata_sandi'] . ':' . bin2hex($account['rahasia_mfa_terenkripsi']));
  }

  public function passwordProof(string $passwordHash): string
  {
    return hash_hmac('sha256', 'staff-pending-password:' . $passwordHash, $this->secret);
  }

  private function digest(string $value): string
  {
    return hash_hmac('sha256', 'superadmin-recovery:' . $value, $this->secret);
  }

  private function entry(int $actorId, string $action, array $after): array
  {
    return ['actorId' => $actorId, 'role' => 'SUPERADMIN', 'action' => $action,
      'objectType' => 'akun_pengguna', 'objectId' => $after['accountId'] ?? $actorId,
      'after' => $after, 'result' => 'BERHASIL'];
  }

  private static function reason(string $value): string
  {
    if (mb_strlen($value) < 10 || mb_strlen($value) > 500)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Alasan harus berisi 10–500 karakter.', ['field' => 'reason']);
    }
    return $value;
  }
}
