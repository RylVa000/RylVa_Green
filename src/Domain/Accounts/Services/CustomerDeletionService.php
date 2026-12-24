<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Security\PasswordHasher;

final class CustomerDeletionService
{
  public function __construct(private readonly PDO $connection)
  {
  }

  public function available(): bool
  {
    return (int) $this->connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'akun_pengguna'
        AND COLUMN_NAME = 'waktu_permintaan_penghapusan'")->fetchColumn() === 1;
  }

  public function summary(int $accountId): array
  {
    if (!$this->available())
    {
      return ['available' => false, 'deletion' => null, 'hasActiveTransactions' => null];
    }
    $read = $this->connection->prepare('SELECT waktu_permintaan_penghapusan FROM akun_pengguna WHERE id = ?');
    $read->execute([$accountId]);
    $requestedAt = $read->fetchColumn();
    return ['available' => true, 'deletion' => $requestedAt ? [
      'requestedAt' => str_replace(' ', 'T', $requestedAt) . 'Z',
    ] : null, 'hasActiveTransactions' => $this->hasActiveTransactions($accountId)];
  }

  public function request(int $accountId, array $input): void
  {
    $this->requireAvailable();
    (new AuditLogService($this->connection))->run(function (PDO $connection, callable $record) use ($accountId, $input): void
    {
      $account = $this->customer($accountId);
      if ($account['status_akun'] !== 'AKTIF')
      {
        throw new HttpException(403, 'ACCESS_DENIED', 'Akun tidak dapat mengajukan permintaan ini.');
      }
      if ((string) ($input['expectedVersion'] ?? '') !== (string) $account['versi_profil'])
      {
        throw new HttpException(409, 'ACCOUNT_CONFLICT', 'Informasi akun telah berubah. Muat ulang sebelum mengajukan.');
      }
      if ($account['hash_kata_sandi'] !== null
        && !(new PasswordHasher())->verify(AuthInput::text($input, 'currentPassword', 128, false), $account['hash_kata_sandi']))
      {
        throw new HttpException(422, 'WRONG_PASSWORD', 'Kata sandi saat ini belum sesuai.', ['field' => 'currentPassword']);
      }
      if ($account['waktu_permintaan_penghapusan'] !== null)
      {
        return;
      }
      $update = $connection->prepare('UPDATE akun_pengguna SET waktu_permintaan_penghapusan = UTC_TIMESTAMP(),
        versi_profil = versi_profil + 1 WHERE id = ?');
      $update->execute([$accountId]);
      $record(['actorId' => $accountId, 'role' => 'CUSTOMER', 'action' => 'CUSTOMER_DELETION_REQUESTED',
        'objectType' => 'akun_pengguna', 'objectId' => $accountId, 'after' => ['requested' => true], 'result' => 'BERHASIL']);
    });
  }

  public function pending(): array
  {
    if (!$this->available())
    {
      return [];
    }
    $rows = $this->connection->query("SELECT id, nama_lengkap AS name, waktu_permintaan_penghapusan AS requestedAt
      FROM akun_pengguna WHERE peran = 'CUSTOMER' AND status_akun <> 'DIANONIMKAN'
        AND waktu_permintaan_penghapusan IS NOT NULL ORDER BY waktu_permintaan_penghapusan, id")->fetchAll(PDO::FETCH_ASSOC);
    return array_map(fn (array $row): array => [
      'id' => (int) $row['id'], 'name' => $row['name'],
      'requestedAt' => str_replace(' ', 'T', $row['requestedAt']) . 'Z',
      'hasActiveTransactions' => $this->hasActiveTransactions((int) $row['id']),
    ], $rows);
  }

  public function anonymizeBlockers(int $accountId, ?array $account = null): array
  {
    $blockers = [];
    if ($account === null)
    {
      $read = $this->connection->prepare("SELECT status_akun, waktu_permintaan_penghapusan
        FROM akun_pengguna WHERE id = ? AND peran = 'CUSTOMER'");
      $read->execute([$accountId]);
      $account = $read->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($account === null)
    {
      return ['Akun pelanggan tidak ditemukan.'];
    }
    if (($account['status_akun'] ?? '') === 'DIANONIMKAN')
    {
      return ['Akun sudah dianonimkan.'];
    }
    if (!$this->available())
    {
      $blockers[] = 'Layanan penghapusan akun menunggu pembaruan database.';
    }
    elseif (($account['waktu_permintaan_penghapusan'] ?? null) === null)
    {
      $blockers[] = 'Belum ada permintaan penghapusan akun yang tercatat dari pelanggan.';
    }
    if ($this->hasActiveOrders($accountId))
    {
      $blockers[] = 'Masih ada pesanan aktif yang belum selesai atau dibatalkan.';
    }
    if ($this->hasUnresolvedPaymentsOrRefunds($accountId))
    {
      $blockers[] = 'Masih ada pembayaran dalam tinjauan, sengketa, atau refund yang berjalan.';
    }
    if ($this->hasOpenComplaints($accountId))
    {
      $blockers[] = 'Masih ada komplain pesanan yang belum selesai.';
    }
    if ($this->hasOpenFollowupNotes($accountId))
    {
      $blockers[] = 'Masih ada catatan tindak lanjut yang masih terbuka.';
    }
    return $blockers;
  }

  public function anonymize(array $actor, array $input): array
  {
    $this->requireAvailable();
    if (($actor['peran'] ?? '') !== 'SUPERADMIN')
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Hanya SuperAdmin yang dapat menganonimkan akun pelanggan.');
    }
    $accountId = filter_var($input['accountId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $reason = AuthInput::text($input, 'reason', 500);
    if ($accountId === false || mb_strlen($reason) < 10 || ($input['confirmed'] ?? false) !== true)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Periksa akun, alasan 10–500 karakter, dan konfirmasi anonimisasi.');
    }
    $expectedVersion = array_key_exists('expectedVersion', $input) ? (string) $input['expectedVersion'] : null;
    return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $record) use ($actor, $input, $accountId, $reason, $expectedVersion): array
    {
      $verify = $connection->prepare("SELECT hash_kata_sandi FROM akun_pengguna WHERE id = ?
        AND peran = 'SUPERADMIN' AND status_akun = 'AKTIF' AND status_mfa_aktif = 1 FOR UPDATE");
      $verify->execute([$actor['id']]);
      $hash = $verify->fetchColumn();
      if (!is_string($hash) || !(new PasswordHasher())->verify(AuthInput::text($input, 'currentPassword', 128, false), $hash))
      {
        throw new HttpException(401, 'REAUTHENTICATION_REQUIRED', 'Konfirmasikan kata sandi SuperAdmin Anda.');
      }
      $account = $this->customer($accountId);
      if ($account['status_akun'] === 'DIANONIMKAN')
      {
        return ['accountId' => $accountId, 'alreadyAnonymized' => true];
      }
      if ($expectedVersion !== null && $expectedVersion !== '' && $expectedVersion !== (string) $account['versi_profil'])
      {
        throw new HttpException(409, 'ACCOUNT_CONFLICT', 'Data pelanggan telah berubah. Muat ulang sebelum melanjutkan.');
      }
      if ($account['waktu_permintaan_penghapusan'] === null)
      {
        throw new HttpException(409, 'DELETION_NOT_REQUESTED', 'Pelanggan belum mengajukan penghapusan akun.');
      }
      // Layanan checkout/refund berikutnya wajib mengunci baris akun yang sama sebelum menambah transaksi.
      if ($this->hasActiveTransactions($accountId))
      {
        throw new HttpException(409, 'ACTIVE_TRANSACTIONS', 'Pesanan, refund, atau komplain masih berjalan. Selesaikan sebelum anonimisasi.');
      }
      if ($this->hasOpenFollowupNotes($accountId))
      {
        throw new HttpException(409, 'OPEN_FOLLOWUP_NOTES', 'Masih ada catatan tindak lanjut terbuka. Selesaikan sebelum anonimisasi.');
      }
      $deliveries = $connection->prepare("SELECT status_pengiriman_pesan FROM antrean_keluar
        WHERE akun_penerima_id = ? FOR UPDATE");
      $deliveries->execute([$accountId]);
      if (in_array('SEDANG_DIKIRIM', $deliveries->fetchAll(PDO::FETCH_COLUMN), true))
      {
        throw new HttpException(409, 'DELIVERY_IN_PROGRESS', 'Pengiriman pemberitahuan akun sedang berjalan. Periksa ulang setelah pengiriman selesai.');
      }
      $email = 'anon-' . $accountId . '-' . bin2hex(random_bytes(8)) . '@anonymized.invalid';
      $update = $connection->prepare("UPDATE akun_pengguna SET nama_lengkap = 'Pelanggan Dianonimkan', email = ?,
        nomor_telepon = NULL, hash_kata_sandi = NULL, rahasia_mfa_terenkripsi = NULL, status_mfa_aktif = 0,
        hash_kode_cadangan_mfa = NULL, counter_mfa_terakhir = NULL, status_akun = 'DIANONIMKAN',
        waktu_dianonimkan = UTC_TIMESTAMP(), alasan_penonaktifan = NULL, dinonaktifkan_oleh_akun_id = NULL,
        versi_profil = versi_profil + 1 WHERE id = ?");
      $update->execute([$email, $accountId]);
      $addresses = $connection->prepare("UPDATE alamat_pengguna SET label_alamat = 'Dianonimkan',
        nama_penerima = 'Dianonimkan', nomor_telepon_penerima = '', alamat_lengkap = 'Dianonimkan',
        kelurahan = '', kecamatan = '', kota_kabupaten = '', provinsi = '', kode_pos = '00000',
        patokan_lokasi = NULL, titik_lintang = NULL, titik_bujur = NULL, status_alamat_utama = 0, status_aktif = 0
        WHERE akun_pengguna_id = ?");
      $addresses->execute([$accountId]);
      foreach (['identitas_eksternal', 'daftar_keinginan', 'keranjang'] as $table)
      {
        $remove = $connection->prepare('DELETE FROM ' . $table . ' WHERE akun_pengguna_id = ?');
        $remove->execute([$accountId]);
      }
      if ($this->tableExists('perangkat_pelanggan_diingat'))
      {
        $devices = $connection->prepare('DELETE p FROM perangkat_pelanggan_diingat p
          JOIN sesi_login s ON s.id = p.sesi_login_id WHERE s.akun_pengguna_id = ?');
        $devices->execute([$accountId]);
      }
      $sessions = $connection->prepare("UPDATE sesi_login SET waktu_dicabut = COALESCE(waktu_dicabut, UTC_TIMESTAMP()),
        alasan_pencabutan = 'AKUN_DIANONIMKAN', muatan_sesi = NULL WHERE akun_pengguna_id = ?");
      $sessions->execute([$accountId]);
      $codes = $connection->prepare('UPDATE kode_verifikasi SET waktu_dibatalkan = COALESCE(waktu_dibatalkan, UTC_TIMESTAMP()),
        email_tujuan = ? WHERE akun_pengguna_id = ?');
      $codes->execute([$email, $accountId]);
      $mail = $connection->prepare("UPDATE antrean_keluar SET alamat_tujuan = ?, subjek_pesan = 'Data akun dianonimkan',
        muatan_data_json = JSON_OBJECT('purpose', 'auth', 'anonymized', true),
        status_pengiriman_pesan = CASE WHEN status_pengiriman_pesan = 'TERKIRIM' THEN 'TERKIRIM' ELSE 'GAGAL_PERMANEN' END
        WHERE akun_penerima_id = ?");
      $mail->execute([$email, $accountId]);
      if ($this->tableExists('catatan_pelanggan'))
      {
        $notes = $connection->prepare("UPDATE catatan_pelanggan SET isi_catatan = 'Catatan dianonimkan.',
          hasil_tindak_lanjut = CASE WHEN hasil_tindak_lanjut IS NOT NULL THEN 'Hasil tindak lanjut dianonimkan.' ELSE NULL END,
          status_dianonimkan = 1 WHERE akun_pelanggan_id = ?");
        $notes->execute([$accountId]);
      }
      $record(['actorId' => (int) $actor['id'], 'role' => 'SUPERADMIN', 'action' => 'CUSTOMER_ANONYMIZED',
        'objectType' => 'akun_pengguna', 'objectId' => $accountId,
        'before' => ['status' => $account['status_akun']], 'after' => ['status' => 'DIANONIMKAN'],
        'reason' => $reason, 'result' => 'BERHASIL']);
      return ['accountId' => $accountId, 'alreadyAnonymized' => false];
    });
  }

  private function hasActiveTransactions(int $accountId): bool
  {
    return $this->hasActiveOrders($accountId)
      || $this->hasUnresolvedPaymentsOrRefunds($accountId)
      || $this->hasOpenComplaints($accountId);
  }

  private function hasActiveOrders(int $accountId): bool
  {
    $read = $this->connection->prepare("SELECT COUNT(*) FROM pesanan
      WHERE akun_pengguna_id = ? AND status_pesanan NOT IN ('SELESAI', 'DIBATALKAN')");
    $read->execute([$accountId]);
    return (int) $read->fetchColumn() > 0;
  }

  private function hasUnresolvedPaymentsOrRefunds(int $accountId): bool
  {
    $read = $this->connection->prepare("SELECT COUNT(*) FROM pesanan p WHERE p.akun_pengguna_id = ? AND (
      p.status_pembayaran IN ('PERLU_DITINJAU', 'REFUND_DIPROSES', 'SENGKETA')
      OR EXISTS (SELECT 1 FROM pengembalian_dana r WHERE r.pesanan_id = p.id AND r.status_refund NOT IN ('BERHASIL', 'DITOLAK'))
    )");
    $read->execute([$accountId]);
    return (int) $read->fetchColumn() > 0;
  }

  private function hasOpenComplaints(int $accountId): bool
  {
    $read = $this->connection->prepare("SELECT COUNT(*) FROM pesanan p WHERE p.akun_pengguna_id = ? AND EXISTS (
      SELECT 1 FROM komplain k WHERE k.pesanan_id = p.id AND k.status_komplain NOT IN ('SELESAI', 'DITOLAK')
    )");
    $read->execute([$accountId]);
    return (int) $read->fetchColumn() > 0;
  }

  private function hasOpenFollowupNotes(int $accountId): bool
  {
    if (!$this->tableExists('catatan_pelanggan'))
    {
      return false;
    }
    $read = $this->connection->prepare('SELECT COUNT(*) FROM catatan_pelanggan
      WHERE akun_pelanggan_id = ? AND perlu_tindak_lanjut = 1 AND sudah_ditindaklanjuti = 0 AND status_dianonimkan = 0');
    $read->execute([$accountId]);
    return (int) $read->fetchColumn() > 0;
  }

  private function tableExists(string $tableName): bool
  {
    $read = $this->connection->prepare('SELECT COUNT(*) FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $read->execute([$tableName]);
    return (int) $read->fetchColumn() === 1;
  }

  private function customer(int $id): array
  {
    $read = $this->connection->prepare("SELECT * FROM akun_pengguna WHERE id = ? AND peran = 'CUSTOMER' FOR UPDATE");
    $read->execute([$id]);
    $account = $read->fetch(PDO::FETCH_ASSOC);
    if (!$account)
    {
      throw new HttpException(404, 'CUSTOMER_NOT_FOUND', 'Akun pelanggan tidak ditemukan.');
    }
    return $account;
  }

  private function requireAvailable(): void
  {
    if (!$this->available())
    {
      throw new HttpException(503, 'DELETION_UNAVAILABLE', 'Pengajuan penghapusan akun belum tersedia. Coba lagi setelah pembaruan layanan.');
    }
  }
}
