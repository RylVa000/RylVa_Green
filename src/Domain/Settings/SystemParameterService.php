<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Settings;

use PDO;
use RylvaGreen\Domain\Accounts\Services\AuthInput;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Security\PasswordHasher;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\TotpMfaService;

final class SystemParameterService
{
  private readonly SystemParameterCatalog $catalog;
  private readonly SystemParameterStore $store;
  private readonly AuditLogService $audit;

  public function __construct(private readonly PDO $connection, private readonly array $settings)
  {
    $this->catalog = new SystemParameterCatalog();
    $this->store = new SystemParameterStore($connection, $this->catalog);
    $this->audit = new AuditLogService($connection);
  }

  public function list(): array
  {
    return ['groups' => $this->catalog->groups(), 'parameters' => array_values($this->store->snapshot()), 'isPreview' => false];
  }

  public function save(array $actor, array $input): array
  {
    try
    {
      return $this->audit->run(function (PDO $connection, callable $record) use ($actor, $input): array
      {
        $account = $this->lockActor($actor);
        $changes = $input['changes'] ?? null;
        if (!is_array($changes) || !array_is_list($changes) || count($changes) < 1 || count($changes) > 28)
        {
          throw new HttpException(422, 'PARAMETER_INVALID', 'Pilih 1–28 parameter operasional untuk ditinjau.');
        }
        $reason = AuthInput::text($input, 'reason', 500);
        $reference = AuthInput::text($input, 'reference', 150);
        if (mb_strlen($reason) < 5 || mb_strlen($reference) < 3)
        {
          throw new HttpException(422, 'PARAMETER_REASON_REQUIRED', 'Isi alasan 5–500 karakter dan referensi CR/ADR minimal 3 karakter.');
        }
        $snapshot = $this->store->snapshot(true);
        $values = array_column($snapshot, 'values', 'code');
        $before = [];
        $after = [];
        $seen = [];
        $sensitive = false;
        foreach ($changes as $change)
        {
          $code = is_array($change) && is_string($change['code'] ?? null) ? $change['code'] : '';
          $definition = $this->catalog->definition($code);
          if (isset($seen[$code]))
          {
            throw new HttpException(422, 'PARAMETER_INVALID', 'Satu parameter hanya boleh muncul sekali dalam satu perubahan.');
          }
          $seen[$code] = true;
          if ($snapshot[$code]['readonly'])
          {
            throw new HttpException(403, 'PARAMETER_READ_ONLY', $code . ' dikelola melalui peninjauan teknis dan tidak dapat diubah dari panel.');
          }
          if (!is_int($change['expectedVersion'] ?? null) || $change['expectedVersion'] !== $snapshot[$code]['version'])
          {
            throw new HttpException(409, 'PARAMETER_CONFLICT', $code . ' sudah berubah. Muat nilai terbaru dan tinjau draf sebelum menyimpan.');
          }
          $proposed = $this->catalog->validate($code, $change['values'] ?? null);
          if ($proposed === $snapshot[$code]['values'])
          {
            throw new HttpException(422, 'PARAMETER_UNCHANGED', $code . ' sama dengan nilai aktif. Tidak ada perubahan yang disimpan.');
          }
          $before[] = $this->auditValue($code, $snapshot[$code]['values'], $snapshot[$code]['version']);
          $after[] = $this->auditValue($code, $proposed, $snapshot[$code]['version'] + 1);
          $values[$code] = $proposed;
          $sensitive = $sensitive || $definition['sensitive'];
        }
        $this->catalog->validateCombined($values);
        $this->reauthenticate($account, $input, $sensitive);
        foreach ($after as $change)
        {
          $this->store->write($snapshot[$change['code']], $values[$change['code']], $change['version'], (int) $account['id'], $reason);
        }
        $entry = $record(['actorId' => (int) $account['id'], 'role' => 'SUPERADMIN', 'action' => 'SYSTEM_PARAMETERS_UPDATED',
          'objectType' => 'pengaturan_sistem', 'objectId' => 'batch', 'before' => ['changes' => $before],
          'after' => ['changes' => $after, 'reference' => $reference], 'reason' => $reason, 'result' => 'BERHASIL']);
        return [...$this->list(), 'outcome' => 'parametersUpdated', 'updatedCount' => count($after), 'auditId' => $entry['id']];
      });
    }
    catch (HttpException $error)
    {
      if ($error->errorCode !== 'AUDIT_BUSY' && isset($actor['id'], $actor['peran']))
      {
        $this->audit->recordBestEffort(['actorId' => (int) $actor['id'], 'role' => $actor['peran'],
          'action' => 'SYSTEM_PARAMETERS_UPDATED', 'objectType' => 'pengaturan_sistem', 'objectId' => 'batch',
          'after' => ['errorCode' => $error->errorCode], 'result' => 'DITOLAK']);
      }
      throw $error;
    }
  }

  public function history(): array
  {
    $read = $this->connection->query("SELECT l.id, l.waktu_kejadian, l.kode_tindakan, l.nilai_sebelum_json,
      l.nilai_sesudah_json, l.alasan_tindakan, l.hasil_tindakan, a.nama_lengkap
      FROM vw_log_audit l LEFT JOIN akun_pengguna a ON a.id = l.pelaku_akun_id
      WHERE l.jenis_objek = 'pengaturan_sistem'
        AND l.kode_tindakan IN ('SYSTEM_PARAMETERS_UPDATED', 'SYSTEM_PARAMETERS_INITIALIZED')
      ORDER BY l.id DESC LIMIT 100");
    $entries = [];
    foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $row)
    {
      $entries[] = ['id' => (int) $row['id'], 'at' => str_replace(' ', 'T', $row['waktu_kejadian']) . 'Z',
        'actor' => $row['nama_lengkap'] ?? 'Sistem', 'action' => $row['kode_tindakan'],
        'before' => $row['nilai_sebelum_json'] === null ? null : json_decode($row['nilai_sebelum_json'], true, 32, JSON_THROW_ON_ERROR),
        'after' => $row['nilai_sesudah_json'] === null ? null : json_decode($row['nilai_sesudah_json'], true, 32, JSON_THROW_ON_ERROR),
        'reason' => $row['alasan_tindakan'], 'result' => $row['hasil_tindakan']];
    }
    return ['entries' => $entries, 'limit' => 100, 'isPreview' => false];
  }

  public function initialize(): array
  {
    return $this->audit->run(function (PDO $connection, callable $record): array
    {
      $snapshot = $this->store->snapshot(true);
      $codes = [];
      foreach ($snapshot as $code => $parameter)
      {
        if (!$parameter['persisted'])
        {
          $this->store->write($parameter, $parameter['values'], 1, null, 'Inisialisasi baseline Register Parameter v2.6');
          $codes[] = $code;
        }
      }
      if ($codes !== [])
      {
        $record(['actorType' => 'SISTEM', 'role' => 'SYSTEM', 'action' => 'SYSTEM_PARAMETERS_INITIALIZED',
          'objectType' => 'pengaturan_sistem', 'objectId' => 'registry', 'after' => ['initializedCodes' => $codes], 'result' => 'BERHASIL']);
      }
      return ['initializedCount' => count($codes), 'existingValuesPreserved' => true];
    });
  }

  private function lockActor(array $actor): array
  {
    $read = $this->connection->prepare("SELECT id, hash_kata_sandi, rahasia_mfa_terenkripsi, counter_mfa_terakhir
      FROM akun_pengguna WHERE id = ? AND peran = 'SUPERADMIN' AND status_akun = 'AKTIF' AND status_mfa_aktif = 1 FOR UPDATE");
    $read->execute([$actor['id'] ?? 0]);
    $account = $read->fetch(PDO::FETCH_ASSOC);
    if (($actor['peran'] ?? '') !== 'SUPERADMIN' || $account === false)
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Hanya SuperAdmin aktif dengan MFA yang dapat mengubah pengaturan.');
    }
    return $account;
  }

  private function reauthenticate(array $account, array $input, bool $sensitive): void
  {
    $password = AuthInput::text($input, 'currentPassword', 128, false);
    if (!is_string($account['hash_kata_sandi']) || !(new PasswordHasher())->verify($password, $account['hash_kata_sandi']))
    {
      throw new HttpException(401, 'REAUTHENTICATION_REQUIRED', 'Konfirmasi kata sandi SuperAdmin Anda.');
    }
    if (!$sensitive)
    {
      return;
    }
    if (($input['reviewed'] ?? false) !== true)
    {
      throw new HttpException(422, 'PARAMETER_REVIEW_REQUIRED', 'Konfirmasikan bahwa dampak perubahan telah ditinjau.');
    }
    $code = AuthInput::text($input, 'mfaCode', 6);
    $crypto = new SecretBoxCrypto($this->settings['appKey'], $this->settings['previousAppKey'] ?? null);
    $secret = $crypto->decrypt($account['rahasia_mfa_terenkripsi']);
    $counter = (new TotpMfaService())->matchCounter($secret, $code, time(),
      $account['counter_mfa_terakhir'] === null ? null : (int) $account['counter_mfa_terakhir']);
    if ($counter === null)
    {
      throw new HttpException(422, 'PARAMETER_MFA_REQUIRED', 'Gunakan kode autentikator baru yang belum dipakai.');
    }
    $update = $this->connection->prepare('UPDATE akun_pengguna SET counter_mfa_terakhir = ? WHERE id = ?');
    $update->execute([$counter, $account['id']]);
  }

  private function auditValue(string $code, array $values, int $version): array
  {
    $fields = [];
    foreach ($values as $name => $value)
    {
      $fields[] = ['name' => $name, 'value' => $value];
    }
    return ['code' => $code, 'version' => $version, 'fields' => $fields];
  }
}
