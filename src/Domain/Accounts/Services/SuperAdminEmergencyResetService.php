<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;

/**
 * Pemulihan darurat kredensial SuperAdmin khusus CLI server privat.
 *
 * Dipakai ketika SuperAdmin lupa kata sandi atau kehilangan kata sandi sekaligus
 * autentikator dan kode cadangan (termasuk jika kedua SuperAdmin kehilangan akses).
 * Tidak pernah membuat sandi statis, tidak pernah menonaktifkan kewajiban MFA,
 * mencabut seluruh sesi aktif, mengirim tautan aktivasi 24 jam hanya ke email terdaftar,
 * dan mencatat entri audit berantai.
 */
final class SuperAdminEmergencyResetService
{
  public function __construct(
    private readonly PDO $connection,
    private readonly StaffEnrollmentService $enrollment,
    private readonly AuditLogService $audit
  )
  {
  }

  public function inspect(string $email): array
  {
    $this->requireCli();
    $normalized = AuthInput::email(['email' => $email]);
    $read = $this->connection->prepare(
      'SELECT id, peran, status_akun, status_mfa_aktif FROM akun_pengguna WHERE email = ? LIMIT 1'
    );
    $read->execute([$normalized]);
    $account = $read->fetch(PDO::FETCH_ASSOC);
    if ($account === false || $account['peran'] !== 'SUPERADMIN')
    {
      return [
        'found' => false,
        'eligible' => false,
        'role' => $account === false ? null : 'NON_SUPERADMIN',
        'status' => null,
        'mfaActive' => false,
        'activeSessions' => 0,
        'pendingRecoveries' => 0,
      ];
    }

    $accountId = (int) $account['id'];
    $sessions = $this->connection->prepare(
      'SELECT COUNT(*) FROM sesi_login WHERE akun_pengguna_id = ? AND waktu_dicabut IS NULL'
    );
    $sessions->execute([$accountId]);
    $pending = $this->connection->prepare(
      "SELECT COUNT(*) FROM persetujuan_operasi_sensitif
       WHERE jenis_operasi = 'RESET_MFA_SUPERADMIN'
         AND jenis_objek_target = 'akun_pengguna'
         AND id_objek_target = ?
         AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'"
    );
    $pending->execute([$accountId]);

    $eligible = in_array($account['status_akun'], ['AKTIF', 'BELUM_TERVERIFIKASI'], true);
    return [
      'found' => true,
      'eligible' => $eligible,
      'role' => 'SUPERADMIN',
      'status' => (string) $account['status_akun'],
      'mfaActive' => (bool) $account['status_mfa_aktif'],
      'activeSessions' => (int) $sessions->fetchColumn(),
      'pendingRecoveries' => (int) $pending->fetchColumn(),
    ];
  }

  public function reset(string $email, string $reason, bool $confirmOwner): array
  {
    $this->requireCli();
    if (!$confirmOwner)
    {
      throw new HttpException(
        422,
        'CONFIRMATION_REQUIRED',
        'Sertakan --confirm-owner setelah memverifikasi kepemilikan akun SuperAdmin.'
      );
    }
    $normalized = AuthInput::email(['email' => $email]);
    $cleanReason = self::validateReason($reason);

    return $this->audit->run(function (PDO $connection, callable $record) use ($normalized, $cleanReason): array
    {
      $read = $connection->prepare('SELECT * FROM akun_pengguna WHERE email = ? FOR UPDATE');
      $read->execute([$normalized]);
      $account = $read->fetch(PDO::FETCH_ASSOC);
      if ($account === false)
      {
        throw new HttpException(404, 'SUPERADMIN_NOT_FOUND', 'Akun SuperAdmin tidak ditemukan.');
      }
      if ($account['peran'] !== 'SUPERADMIN')
      {
        throw new HttpException(
          409,
          'SUPERADMIN_ONLY',
          'Pemulihan darurat CLI hanya berlaku untuk akun SuperAdmin. Untuk Admin, gunakan menu Akun Staf.'
        );
      }
      if (!in_array($account['status_akun'], ['AKTIF', 'BELUM_TERVERIFIKASI'], true))
      {
        throw new HttpException(
          409,
          'ACCOUNT_INACTIVE',
          'Akun SuperAdmin berstatus nonaktif atau ditangguhkan sehingga tidak dapat direset melalui pemulihan darurat.'
        );
      }

      $accountId = (int) $account['id'];
      $before = [
        'status' => (string) $account['status_akun'],
        'mfaActive' => (bool) $account['status_mfa_aktif'],
      ];

      $clear = $connection->prepare(
        "UPDATE akun_pengguna
         SET hash_kata_sandi = NULL,
             rahasia_mfa_terenkripsi = NULL,
             status_mfa_aktif = 0,
             hash_kode_cadangan_mfa = NULL,
             counter_mfa_terakhir = NULL,
             status_akun = 'BELUM_TERVERIFIKASI',
             jumlah_gagal_login_berturut = 0,
             waktu_terkunci_hingga = NULL
         WHERE id = ?"
      );
      $clear->execute([$accountId]);

      $sessions = $connection->prepare(
        "UPDATE sesi_login
         SET waktu_dicabut = UTC_TIMESTAMP(),
             alasan_pencabutan = 'RESET_MFA',
             muatan_sesi = NULL
         WHERE akun_pengguna_id = ? AND waktu_dicabut IS NULL"
      );
      $sessions->execute([$accountId]);
      $sessionsRevoked = $sessions->rowCount();

      $cancelCodes = $connection->prepare(
        'UPDATE kode_verifikasi
         SET waktu_dibatalkan = UTC_TIMESTAMP()
         WHERE akun_pengguna_id = ? AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL'
      );
      $cancelCodes->execute([$accountId]);
      $codesCancelled = $cancelCodes->rowCount();

      $cancelPending = $connection->prepare(
        "UPDATE persetujuan_operasi_sensitif
         SET status_persetujuan = 'DITOLAK',
             catatan_penyetuju_kedua = 'Dibatalkan otomatis karena pemulihan darurat SuperAdmin melalui CLI server privat.',
             waktu_diputuskan = UTC_TIMESTAMP()
         WHERE jenis_operasi = 'RESET_MFA_SUPERADMIN'
           AND jenis_objek_target = 'akun_pengguna'
           AND id_objek_target = ?
           AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'"
      );
      $cancelPending->execute([$accountId]);
      $recoveriesClosed = $cancelPending->rowCount();

      $messageId = $this->enrollment->reissueInvitation($account, true);

      $after = [
        'status' => 'BELUM_TERVERIFIKASI',
        'mfaActive' => false,
        'sessionsRevoked' => $sessionsRevoked,
        'codesCancelled' => $codesCancelled,
        'recoveriesClosed' => $recoveriesClosed,
        'activationQueued' => true,
      ];

      $auditEntry = $record([
        'actorType' => 'SISTEM',
        'actorId' => null,
        'role' => 'SYSTEM',
        'action' => 'SUPERADMIN_EMERGENCY_CREDENTIAL_RESET',
        'objectType' => 'akun_pengguna',
        'objectId' => $accountId,
        'before' => $before,
        'after' => $after,
        'reason' => $cleanReason,
        'result' => 'BERHASIL',
        'ip' => '127.0.0.1',
      ]);

      return [
        'accountId' => $accountId,
        'status' => 'BELUM_TERVERIFIKASI',
        'mfaActive' => false,
        'sessionsRevoked' => $sessionsRevoked,
        'codesCancelled' => $codesCancelled,
        'recoveriesClosed' => $recoveriesClosed,
        'messageId' => $messageId,
        'auditId' => $auditEntry['id'],
      ];
    });
  }

  private function requireCli(): void
  {
    if (PHP_SAPI !== 'cli')
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Pemulihan darurat SuperAdmin hanya tersedia melalui CLI server.');
    }
  }

  private static function validateReason(string $reason): string
  {
    $clean = trim($reason);
    if (mb_strlen($clean) < 10 || mb_strlen($clean) > 500 || !mb_check_encoding($clean, 'UTF-8')
      || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $clean) === 1)
    {
      throw new HttpException(
        422,
        'VALIDATION_FAILED',
        'Alasan pemulihan darurat wajib 10-500 karakter tanpa karakter kontrol.'
      );
    }
    return $clean;
  }
}
