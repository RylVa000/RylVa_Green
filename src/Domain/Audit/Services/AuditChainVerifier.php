<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Audit\Services;

use PDO;

/**
 * Memeriksa rantai hash log_audit dengan rumus yang sama persis dengan
 * trigger trg_log_audit_sebelum_insert.
 *
 * Pemeriksaan hanya membaca. Jangkar {id, hash} dari pemeriksaan sebelumnya, yang disimpan
 * di luar database, mendeteksi pemotongan ekor atau penulisan ulang yang tidak memutus tautan.
 */
final class AuditChainVerifier
{
  private const BATCH_SIZE = 1000;

  public function __construct(private readonly PDO $connection)
  {
  }

  /**
   * @param array{id:int, hash:string}|null $anchor hasil pemeriksaan lulus terakhir
   * @return array{valid:bool, checked:int, lastId:?int, lastHash:?string, brokenAtId:?int, reason:?string}
   */
  public function verify(?array $anchor = null): array
  {
    if ($anchor !== null && (!is_int($anchor['id'] ?? null) || $anchor['id'] < 0
      || !is_string($anchor['hash'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $anchor['hash']) !== 1
      || ($anchor['id'] === 0 && $anchor['hash'] !== AuditLogService::GENESIS_HASH)))
    {
      throw new \InvalidArgumentException('The audit anchor is invalid.');
    }
    // Legacy-only mode is needed for a read-only preflight before migration 0005.
    $columns = $this->connection->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('vw_log_audit', 'log_audit')
      AND COLUMN_NAME = 'versi_hash'")->fetchAll(PDO::FETCH_KEY_PAIR);
    $source = isset($columns['vw_log_audit']) ? 'vw_log_audit' : 'log_audit';
    $versioned = isset($columns[$source]);
    $previous = AuditLogService::GENESIS_HASH;
    $afterId = 0;
    if ($anchor !== null && $anchor['id'] > 0)
    {
      $read = $this->connection->prepare('SELECT hash_entri FROM ' . $source . ' WHERE id = ?');
      $read->execute([$anchor['id']]);
      $stored = $read->fetchColumn();
      if ($stored === false)
      {
        return $this->result(false, 0, $anchor['id'], $anchor['hash'], $anchor['id'], 'ANCHOR_MISSING');
      }
      if (!hash_equals($anchor['hash'], (string) $stored))
      {
        return $this->result(false, 0, $anchor['id'], $anchor['hash'], $anchor['id'], 'ANCHOR_HASH_MISMATCH');
      }
    }
    $checked = 0;
    // The anchor detects truncation; a full scan also detects edits before that anchor.
    $lastId = null;
    $lastVersion = 1;
    while (true)
    {
      $rows = $this->batch($afterId, $source, $versioned);
      foreach ($rows as $row)
      {
        $version = (int) $row['versi_hash'];
        if (!in_array($version, [1, 2], true) || $version < $lastVersion)
        {
          return $this->result(false, $checked, $lastId, $previous, (int) $row['id'], 'HASH_VERSION_INVALID');
        }
        if (!hash_equals($previous, (string) $row['hash_sebelumnya']))
        {
          return $this->result(false, $checked, $lastId, $previous, (int) $row['id'], 'CHAIN_LINK_BROKEN');
        }
        if (!hash_equals(self::entryHash($row, $previous), (string) $row['hash_entri']))
        {
          return $this->result(false, $checked, $lastId, $previous, (int) $row['id'], 'ENTRY_HASH_MISMATCH');
        }
        $previous = (string) $row['hash_entri'];
        $lastId = (int) $row['id'];
        $afterId = $lastId;
        $checked++;
        $lastVersion = $version;
      }
      if (count($rows) < self::BATCH_SIZE)
      {
        break;
      }
    }
    return $this->result(true, $checked, $lastId, $lastId === null ? null : $previous, null, null);
  }

  private function batch(int $afterId, string $source, bool $versioned): array
  {
    // CAST ... AS CHAR mengembalikan teks JSON sebagaimana trigger melihatnya pada MySQL maupun MariaDB.
    $statement = $this->connection->prepare("SELECT id,
        DATE_FORMAT(waktu_kejadian, '%Y-%m-%d %H:%i:%s') AS waktu,
        jenis_pelaku, pelaku_akun_id, peran_pelaku, kode_tindakan, jenis_objek, id_objek,
        CAST(nilai_sebelum_json AS CHAR) AS sebelum, CAST(nilai_sesudah_json AS CHAR) AS sesudah,
        alasan_tindakan, id_permintaan, hasil_tindakan, alamat_ip_pelaku, hash_sebelumnya, hash_entri, "
      . ($versioned ? 'versi_hash' : '1 AS versi_hash')
      . ' FROM ' . $source . ' WHERE id > ? ORDER BY id LIMIT ' . self::BATCH_SIZE);
    $statement->execute([$afterId]);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }

  private static function entryHash(array $row, string $previous): string
  {
    if ((int) $row['versi_hash'] === 2)
    {
      $fields = [$previous, $row['waktu'], $row['jenis_pelaku'], $row['pelaku_akun_id'],
        $row['peran_pelaku'], $row['kode_tindakan'], $row['jenis_objek'], $row['id_objek'],
        $row['sebelum'], $row['sesudah'], $row['alasan_tindakan'], $row['hasil_tindakan'],
        $row['alamat_ip_pelaku'], $row['id_permintaan']];
      $encoded = array_map(static fn (mixed $value): string => $value === null
        ? 'N' : 'S' . strtoupper(bin2hex((string) $value)), $fields);
      return hash('sha256', 'RV-AUDIT-V2|' . implode('|', $encoded));
    }
    return hash('sha256', implode('|', [
      $previous,
      $row['waktu'] ?? '',
      $row['jenis_pelaku'] ?? '',
      $row['pelaku_akun_id'] === null ? 'SISTEM' : (string) $row['pelaku_akun_id'],
      $row['peran_pelaku'] ?? '',
      $row['kode_tindakan'] ?? '',
      $row['jenis_objek'] ?? '',
      $row['id_objek'] ?? '',
      $row['sebelum'] ?? 'NULL',
      $row['sesudah'] ?? 'NULL',
      $row['hasil_tindakan'] ?? '',
      $row['alamat_ip_pelaku'] ?? '',
    ]));
  }

  private function result(bool $valid, int $checked, ?int $lastId, ?string $lastHash, ?int $brokenAtId, ?string $reason): array
  {
    return ['valid' => $valid, 'checked' => $checked, 'lastId' => $lastId, 'lastHash' => $lastHash,
      'brokenAtId' => $brokenAtId, 'reason' => $reason];
  }
}
