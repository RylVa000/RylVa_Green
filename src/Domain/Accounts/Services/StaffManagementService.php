<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Security\PasswordHasher;

/**
 * Pengelolaan akun Admin oleh SuperAdmin (Bagian 13.2, N-17).
 *
 * Setiap perintah mengonfirmasi ulang kata sandi SuperAdmin, mengunci baris target, dan menulis
 * perubahan bersama entri audit dalam satu transaksi. Penolakan dicatat sebagai DITOLAK.
 * Akun SuperAdmin tidak dapat menjadi target di sini; reset MFA SuperAdmin memerlukan persetujuan kedua.
 */
final class StaffManagementService
{
  private readonly AuditLogService $audit;

  public function __construct(private readonly PDO $connection, private readonly StaffEnrollmentService $enrollment)
  {
    $this->audit = new AuditLogService($connection);
  }

  public function list(array $actor): array
  {
    $this->requireSuperAdmin($actor);
    $rows = $this->connection->query("SELECT a.id, a.nama_lengkap, a.email, a.peran, a.status_akun, a.status_mfa_aktif,
        a.waktu_login_terakhir, a.alasan_penonaktifan,
        (SELECT MAX(c.waktu_kedaluwarsa) FROM kode_verifikasi c WHERE c.akun_pengguna_id = a.id
          AND c.tujuan_verifikasi = 'AKTIVASI_AKUN_ADMIN' AND c.waktu_digunakan IS NULL
          AND c.waktu_dibatalkan IS NULL AND c.waktu_kedaluwarsa > UTC_TIMESTAMP()) AS undangan_berlaku_hingga
      FROM akun_pengguna a WHERE a.peran IN ('ADMIN', 'SUPERADMIN') AND a.status_akun <> 'DIANONIMKAN'
      ORDER BY FIELD(a.peran, 'SUPERADMIN', 'ADMIN'), a.nama_lengkap, a.id")->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static fn (array $row): array => [
      'id' => (int) $row['id'], 'name' => $row['nama_lengkap'], 'email' => $row['email'], 'role' => $row['peran'],
      'status' => $row['status_akun'], 'mfaActive' => (bool) $row['status_mfa_aktif'],
      'lastLoginAt' => self::utc($row['waktu_login_terakhir']), 'deactivationReason' => $row['alasan_penonaktifan'],
      'invitationExpiresAt' => self::utc($row['undangan_berlaku_hingga']),
    ], $rows);
  }

  public function resendInvitation(array $actor, array $input): array
  {
    return $this->execute($actor, $input, 'STAFF_INVITATION_REISSUED', false,
      function (PDO $connection, array $target): array
      {
        $this->requireStatus($target, 'BELUM_TERVERIFIKASI', 'STAFF_NOT_PENDING', 'Hanya Admin yang belum aktivasi yang dapat diundang ulang.');
        return ['before' => ['status' => 'BELUM_TERVERIFIKASI'],
          'after' => ['status' => 'BELUM_TERVERIFIKASI', 'invitation' => 'ACTIVE'],
          'result' => ['messageId' => $this->enrollment->reissueInvitation($target)]];
      });
  }

  public function revokeInvitation(array $actor, array $input): array
  {
    return $this->execute($actor, $input, 'STAFF_INVITATION_REVOKED', true,
      function (PDO $connection, array $target): array
      {
        $this->requireStatus($target, 'BELUM_TERVERIFIKASI', 'STAFF_NOT_PENDING', 'Hanya Admin yang belum aktivasi yang undangannya dapat dibatalkan.');
        if ($this->cancelCodes($connection, (int) $target['id'], true) === 0)
        {
          throw new HttpException(409, 'INVITATION_NOT_ACTIVE', 'Tidak ada undangan aktif untuk dibatalkan.');
        }
        return ['before' => ['invitation' => 'ACTIVE'], 'after' => ['invitation' => 'REVOKED'], 'result' => []];
      });
  }

  public function deactivate(array $actor, array $input): array
  {
    return $this->execute($actor, $input, 'STAFF_ACCOUNT_DEACTIVATED', true,
      function (PDO $connection, array $target, int $actorId, ?string $reason): array
      {
        $this->requireStatus($target, 'AKTIF', 'STAFF_NOT_ACTIVE', 'Hanya akun Admin aktif yang dapat dinonaktifkan.');
        $update = $connection->prepare("UPDATE akun_pengguna SET status_akun = 'DINONAKTIFKAN',
          alasan_penonaktifan = ?, dinonaktifkan_oleh_akun_id = ? WHERE id = ?");
        $update->execute([$reason, $actorId, $target['id']]);
        $this->cancelCodes($connection, (int) $target['id'], false);
        $revoked = $this->revokeSessions($connection, (int) $target['id'], 'AKUN_NONAKTIF');
        $released = $this->releaseAssignments($connection, (int) $target['id']);
        return ['before' => ['status' => 'AKTIF'], 'after' => ['status' => 'DINONAKTIFKAN',
          'sessionsRevoked' => $revoked, 'assignmentsReleased' => $released],
          'result' => ['sessionsRevoked' => $revoked, 'assignmentsReleased' => $released]];
      });
  }

  public function reactivate(array $actor, array $input): array
  {
    return $this->execute($actor, $input, 'STAFF_ACCOUNT_REACTIVATED', true,
      function (PDO $connection, array $target): array
      {
        $this->requireStatus($target, 'DINONAKTIFKAN', 'STAFF_NOT_DEACTIVATED', 'Hanya akun Admin nonaktif yang dapat diaktifkan kembali.');
        if (!is_string($target['hash_kata_sandi']) || !$target['status_mfa_aktif'])
        {
          throw new HttpException(409, 'STAFF_NOT_RECOVERABLE', 'Akun belum pernah menyelesaikan aktivasi. Kirim undangan baru.');
        }
        $update = $connection->prepare("UPDATE akun_pengguna SET status_akun = 'AKTIF', alasan_penonaktifan = NULL,
          dinonaktifkan_oleh_akun_id = NULL, jumlah_gagal_login_berturut = 0, waktu_terkunci_hingga = NULL WHERE id = ?");
        $update->execute([$target['id']]);
        return ['before' => ['status' => 'DINONAKTIFKAN'], 'after' => ['status' => 'AKTIF'], 'result' => []];
      });
  }

  /**
   * Reset MFA Admin (N-17): SuperAdmin menyatakan identitas telah diverifikasi dan alasan wajib dicatat.
   * Kata sandi dan MFA lama dihapus; Admin mendaftar ulang lewat tautan aktivasi baru berlaku 24 jam.
   */
  public function resetAdminMfa(array $actor, array $input): array
  {
    if (($input['identityVerified'] ?? false) !== true)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Konfirmasikan bahwa identitas Admin telah diverifikasi.', ['field' => 'identityVerified']);
    }
    return $this->execute($actor, $input, 'STAFF_MFA_RESET', true,
      function (PDO $connection, array $target): array
      {
        $this->requireStatus($target, 'AKTIF', 'STAFF_NOT_ACTIVE', 'Hanya akun Admin aktif yang MFA-nya dapat direset.');
        $update = $connection->prepare("UPDATE akun_pengguna SET hash_kata_sandi = NULL, rahasia_mfa_terenkripsi = NULL,
          status_mfa_aktif = 0, hash_kode_cadangan_mfa = NULL, counter_mfa_terakhir = NULL,
          status_akun = 'BELUM_TERVERIFIKASI', jumlah_gagal_login_berturut = 0, waktu_terkunci_hingga = NULL WHERE id = ?");
        $update->execute([$target['id']]);
        $this->cancelCodes($connection, (int) $target['id'], false);
        $revoked = $this->revokeSessions($connection, (int) $target['id'], 'RESET_MFA');
        $messageId = $this->enrollment->reissueInvitation($target, true);
        return ['before' => ['status' => 'AKTIF', 'mfaActive' => true],
          'after' => ['status' => 'BELUM_TERVERIFIKASI', 'mfaActive' => false, 'sessionsRevoked' => $revoked, 'invitation' => 'ACTIVE'],
          'result' => ['messageId' => $messageId, 'sessionsRevoked' => $revoked]];
      });
  }

  private function execute(array $actor, array $input, string $action, bool $reasonRequired, callable $operation): array
  {
    $this->requireSuperAdmin($actor);
    $actorId = (int) $actor['id'];
    $accountId = self::accountId($input);
    $password = AuthInput::text($input, 'currentPassword', 128, false);
    $reason = $reasonRequired ? self::reason($input) : null;
    try
    {
      return $this->audit->run(function (PDO $connection, callable $record) use ($actorId, $accountId, $password, $reason, $action, $operation): array
      {
        $this->reauthenticate($connection, $actorId, $password);
        $target = $this->lockTarget($connection, $accountId);
        $outcome = $operation($connection, $target, $actorId, $reason);
        $record(['actorId' => $actorId, 'role' => 'SUPERADMIN', 'action' => $action, 'objectType' => 'akun_pengguna',
          'objectId' => $accountId, 'before' => $outcome['before'], 'after' => $outcome['after'],
          'reason' => $reason, 'result' => 'BERHASIL']);
        return ['accountId' => $accountId, ...$outcome['result']];
      });
    }
    catch (HttpException $error)
    {
      if ($error->errorCode !== 'AUDIT_BUSY')
      {
        $this->audit->recordBestEffort(['actorId' => $actorId, 'role' => 'SUPERADMIN', 'action' => $action,
          'objectType' => 'akun_pengguna', 'objectId' => $accountId, 'after' => ['code' => $error->errorCode],
          'result' => 'DITOLAK']);
      }
      throw $error;
    }
  }

  private function reauthenticate(PDO $connection, int $actorId, string $password): void
  {
    $verify = $connection->prepare("SELECT hash_kata_sandi FROM akun_pengguna WHERE id = ?
      AND peran = 'SUPERADMIN' AND status_akun = 'AKTIF' AND status_mfa_aktif = 1 FOR UPDATE");
    $verify->execute([$actorId]);
    $hash = $verify->fetchColumn();
    if (!is_string($hash) || !(new PasswordHasher())->verify($password, $hash))
    {
      throw new HttpException(401, 'REAUTHENTICATION_REQUIRED', 'Konfirmasi kata sandi SuperAdmin Anda.');
    }
  }

  private function lockTarget(PDO $connection, int $accountId): array
  {
    $read = $connection->prepare('SELECT id, peran, email, nama_lengkap, status_akun, status_mfa_aktif, hash_kata_sandi
      FROM akun_pengguna WHERE id = ? FOR UPDATE');
    $read->execute([$accountId]);
    $target = $read->fetch(PDO::FETCH_ASSOC);
    if ($target === false || $target['peran'] === 'CUSTOMER')
    {
      throw new HttpException(404, 'STAFF_NOT_FOUND', 'Akun staf tidak ditemukan.');
    }
    if ($target['peran'] !== 'ADMIN')
    {
      throw new HttpException(409, 'STAFF_TARGET_NOT_ALLOWED', 'Akun SuperAdmin tidak dapat dikelola melalui fitur ini.');
    }
    return $target;
  }

  private function requireStatus(array $target, string $status, string $code, string $message): void
  {
    if ($target['status_akun'] !== $status)
    {
      throw new HttpException(409, $code, $message);
    }
  }

  private function cancelCodes(PDO $connection, int $accountId, bool $activationOnly): int
  {
    $cancel = $connection->prepare('UPDATE kode_verifikasi SET waktu_dibatalkan = UTC_TIMESTAMP()
      WHERE akun_pengguna_id = ? AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL'
      . ($activationOnly ? " AND tujuan_verifikasi = 'AKTIVASI_AKUN_ADMIN'" : ''));
    $cancel->execute([$accountId]);
    return $cancel->rowCount();
  }

  private function revokeSessions(PDO $connection, int $accountId, string $reason): int
  {
    $revoke = $connection->prepare('UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP(), alasan_pencabutan = ?, muatan_sesi = NULL
      WHERE akun_pengguna_id = ? AND waktu_dicabut IS NULL');
    $revoke->execute([$reason, $accountId]);
    return $revoke->rowCount();
  }

  private function releaseAssignments(PDO $connection, int $accountId): int
  {
    $orders = $connection->prepare("UPDATE pesanan SET pemilik_penanganan_akun_id = NULL,
      versi_kunci_optimis = versi_kunci_optimis + 1 WHERE pemilik_penanganan_akun_id = ?
        AND status_pesanan NOT IN ('SELESAI', 'DIBATALKAN')");
    $orders->execute([$accountId]);
    $production = $connection->prepare("UPDATE produksi_buket_pesanan SET perangkai_akun_id = NULL
      WHERE perangkai_akun_id = ? AND status_produksi_buket NOT IN ('SELESAI_DIRANGKAI', 'DIBATALKAN')");
    $production->execute([$accountId]);
    return $orders->rowCount() + $production->rowCount();
  }

  private function requireSuperAdmin(array $actor): void
  {
    if (($actor['peran'] ?? null) !== 'SUPERADMIN' || !isset($actor['id']))
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Hanya SuperAdmin yang dapat mengelola akun staf.');
    }
  }

  private static function accountId(array $input): int
  {
    $value = $input['accountId'] ?? null;
    $id = is_int($value) ? (string) $value : $value;
    if (!is_string($id) || preg_match('/^[1-9][0-9]{0,17}$/D', $id) !== 1)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Akun staf tidak valid.', ['field' => 'accountId']);
    }
    return (int) $id;
  }

  private static function reason(array $input): string
  {
    $reason = AuthInput::text($input, 'reason', 500);
    if (mb_strlen($reason) < 10)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Alasan harus berisi 10–500 karakter.', ['field' => 'reason']);
    }
    return $reason;
  }

  private static function utc(?string $value): ?string
  {
    return $value === null ? null : str_replace(' ', 'T', $value) . 'Z';
  }
}
