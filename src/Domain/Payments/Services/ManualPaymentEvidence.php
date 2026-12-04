<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Payments\Services;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Orders\OrderAftercare;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Security\PasswordHasher;

final class ManualPaymentEvidence
{
  private const REQUESTS = " FROM persetujuan_operasi_sensitif
    WHERE jenis_operasi = 'REKONSILIASI_TANPA_API' AND jenis_objek_target = 'percobaan_pembayaran'";

  public function __construct(private readonly PDO $db, private readonly CatalogMediaStorage $storage)
  {
  }

  public function pending(int $attempt, int $actor): ?array
  {
    $row = $this->read('SELECT id, pengaju_akun_id, alasan_tertulis_pengajuan, usulan_perubahan_json' . self::REQUESTS
      . " AND id_objek_target = ? AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'
        AND dibuat_pada > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) ORDER BY id DESC LIMIT 1", [$attempt]);
    if ($row === null)
    {
      return null;
    }
    $details = json_decode($row['usulan_perubahan_json'], true, 16, JSON_THROW_ON_ERROR);
    return ['id' => (string) $row['id'], 'reason' => $row['alasan_tertulis_pengajuan'], 'amount' => $details['amount'],
      'canDecide' => (int) $row['pengaju_akun_id'] !== $actor];
  }

  public function propose(int $actor, array $item, array $input, bool $gatewayAvailable): array
  {
    TaxonomyInput::fields($input, ['id', 'reference', 'reason', 'amount', 'evidence']);
    $reason = TaxonomyInput::text($input, 'reason', 5, 500);
    $reference = TaxonomyInput::text($input, 'reference', 1, 128);
    if ($reference !== $item['reference'] || ($input['amount'] ?? null) !== $item['expected'])
    {
      TaxonomyInput::fail('Bukti harus cocok dengan referensi dan nominal tagihan.');
    }
    return (new AuditLogService($this->db))->run(function (PDO $connection, callable $audit) use
      ($actor, $item, $input, $reference, $reason, $gatewayAvailable): array
    {
      $current = $this->read("SELECT o.versi_kunci_optimis AS version, p.status_percobaan, p.nama_penyedia_gateway,
        o.kode_perlu_penanganan FROM pesanan o JOIN percobaan_pembayaran_pesanan p ON p.pesanan_id = o.id
        WHERE p.id = ? FOR UPDATE", [(int) $item['id']]);
      if ($current === null || $current['nama_penyedia_gateway'] !== 'MIDTRANS_SANDBOX'
        || !in_array($current['status_percobaan'], ['PERLU_DITINJAU', 'MENUNGGU'], true)
        || $this->pending((int) $item['id'], $actor) !== null)
      {
        throw new HttpException(409, 'PAYMENT_REVIEW_CONFLICT', 'Sudah ada usulan aktif atau pembayaran berubah.');
      }
      if ($gatewayAvailable)
      {
        $last = $this->read("SELECT hasil_tindakan, nilai_sesudah_json
          FROM vw_log_audit WHERE jenis_objek = 'percobaan_pembayaran' AND id_objek = ?
            AND kode_tindakan = 'PAYMENT_REVIEW_CHECK' AND waktu_kejadian > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)
          ORDER BY id DESC LIMIT 1", [$item['id']]);
        $failure = json_decode($last['nilai_sesudah_json'] ?? '{}', true)['gatewayResult'] ?? null;
        if (($last['hasil_tindakan'] ?? null) !== 'GAGAL' || !in_array($failure, ['UNAVAILABLE', 'TIMEOUT', 'RATE_LIMITED'], true))
        {
          throw new HttpException(409, 'GATEWAY_CHECK_REQUIRED', 'Coba verifikasi ke gateway terlebih dahulu.');
        }
      }
      $file = OrderAftercare::photo($this->storage, $input, $actor, true);
      $payload = ['reference' => $reference, 'amount' => $item['expected'], 'version' => (int) $current['version'], 'photo' => $file];
      $connection->prepare("INSERT INTO persetujuan_operasi_sensitif
        (jenis_operasi, jenis_objek_target, id_objek_target, pengaju_akun_id, alasan_tertulis_pengajuan, usulan_perubahan_json)
        VALUES ('REKONSILIASI_TANPA_API', 'percobaan_pembayaran', ?, ?, ?, ?)")
        ->execute([$item['id'], $actor, $reason, json_encode($payload, JSON_THROW_ON_ERROR)]);
      $id = (int) $connection->lastInsertId();
      $audit($this->entry($actor, $id, 'PAYMENT_EVIDENCE_SUBMITTED', $reason));
      return ['id' => (string) $id, 'canDecide' => false];
    });
  }

  public function decide(int $actor, array $input): array
  {
    TaxonomyInput::fields($input, ['id', 'approve', 'reason', 'currentPassword']);
    $id = TaxonomyInput::id($input['id'] ?? null);
    $reason = TaxonomyInput::text($input, 'reason', 5, 500);
    $password = $input['currentPassword'] ?? null;
    if (!is_bool($input['approve'] ?? null) || !is_string($password) || $password === '' || strlen($password) > 512)
    {
      TaxonomyInput::fail('Pilih keputusan dan konfirmasi kata sandi SuperAdmin.');
    }
    return (new AuditLogService($this->db))->run(function (PDO $connection, callable $audit) use ($actor, $input, $id, $reason, $password): array
    {
      $account = $this->read("SELECT hash_kata_sandi FROM akun_pengguna WHERE id = ? AND peran = 'SUPERADMIN'
        AND status_akun = 'AKTIF' AND status_mfa_aktif = 1 FOR UPDATE", [$actor]);
      if (!(new PasswordHasher())->verify($password, $account['hash_kata_sandi'] ?? ''))
      {
        throw new HttpException(401, 'REAUTHENTICATION_REQUIRED', 'Kata sandi SuperAdmin tidak cocok.');
      }
      $request = $this->read('SELECT *' . self::REQUESTS . " AND id = ? AND status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'
        AND dibuat_pada > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) FOR UPDATE", [$id]);
      if ($request === null)
      {
        throw new HttpException(409, 'PAYMENT_REVIEW_STALE', 'Usulan sudah diputuskan atau kedaluwarsa.');
      }
      if ((int) $request['pengaju_akun_id'] === $actor)
      {
        throw new HttpException(403, 'SECOND_APPROVER_REQUIRED', 'Usulan wajib diputuskan SuperAdmin lain.');
      }
      if ($input['approve'])
      {
        $proof = json_decode($request['usulan_perubahan_json'], true, 16, JSON_THROW_ON_ERROR);
        $this->storage->verify($proof['photo'], null, $actor, true);
        (new PaymentConfirmationAlgorithm($connection, null))
          ->settleApprovedEvidence((int) $request['id_objek_target'], $actor, $proof, $reason);
      }
      $state = $input['approve'] ? 'DISETUJUI_DAN_DIEKSEKUSI' : 'DITOLAK';
      $connection->prepare('UPDATE persetujuan_operasi_sensitif SET status_persetujuan = ?, penyetuju_kedua_akun_id = ?,
        catatan_penyetuju_kedua = ?, waktu_diputuskan = UTC_TIMESTAMP(), waktu_dieksekusi = ? WHERE id = ?')
        ->execute([$state, $actor, $reason, $input['approve'] ? gmdate('Y-m-d H:i:s') : null, $id]);
      $audit($this->entry($actor, $id, $input['approve'] ? 'PAYMENT_EVIDENCE_APPROVED' : 'PAYMENT_EVIDENCE_REJECTED', $reason));
      return ['id' => (string) $id, 'status' => $state];
    });
  }

  public function image(int $id): string
  {
    $row = $this->read('SELECT usulan_perubahan_json' . self::REQUESTS . ' AND id = ?', [$id]);
    if ($row === null)
    {
      throw new HttpException(404, 'IMAGE_NOT_FOUND', 'Bukti pembayaran tidak ditemukan.');
    }
    $proof = json_decode($row['usulan_perubahan_json'], true, 16, JSON_THROW_ON_ERROR);
    return $this->storage->bytes($proof['photo']);
  }

  private function read(string $sql, array $values): ?array
  {
    $statement = $this->db->prepare($sql);
    $statement->execute($values);
    return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
  }

  private function entry(int $actor, int $id, string $action, string $reason): array
  {
    return ['actorId' => $actor, 'role' => 'SUPERADMIN', 'action' => $action,
      'objectType' => 'persetujuan_operasi_sensitif', 'objectId' => (string) $id, 'reason' => $reason];
  }
}
