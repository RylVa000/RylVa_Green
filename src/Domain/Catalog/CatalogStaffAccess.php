<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use PDO;
use RylvaGreen\Http\HttpException;

final class CatalogStaffAccess
{
  public function __construct(private readonly PDO $connection)
  {
  }

  public function require(array $actor, string $sessionHash, bool $lock = false): void
  {
    $read = $this->connection->prepare("SELECT peran FROM akun_pengguna WHERE id = ? AND status_akun = 'AKTIF'
      AND peran IN ('ADMIN', 'SUPERADMIN') AND status_mfa_aktif = 1" . ($lock ? ' FOR UPDATE' : ''));
    $read->execute([$actor['id']]);
    if ($read->fetchColumn() !== $actor['peran'])
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Pengelolaan produk memerlukan staf aktif dengan MFA.');
    }
    $read = $this->connection->prepare("SELECT id FROM sesi_login WHERE akun_pengguna_id = ? AND hash_id_sesi = ?
      AND jenis_kanal_sesi = 'STAF' AND status_mfa_terverifikasi = 1 AND waktu_dicabut IS NULL
      AND waktu_kedaluwarsa > UTC_TIMESTAMP()" . ($lock ? ' FOR UPDATE' : ''));
    $read->execute([$actor['id'], $sessionHash]);
    if (!$read->fetchColumn())
    {
      throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Sesi staf sudah berakhir. Masuk kembali.');
    }
  }
}
