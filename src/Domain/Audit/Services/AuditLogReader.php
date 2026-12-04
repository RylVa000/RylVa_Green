<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Audit\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Http\HttpException;

/** Read-only views; every list/detail access leaves a separate audit entry. */
final class AuditLogReader
{
  private const PAGE_SIZE = 20;
  private const RESULTS = ['BERHASIL', 'GAGAL', 'DITOLAK'];
  private const PRIVATE_KEYS = '/password|sandi|secret|rahasia|token|hash|otp|cookie|authorization|cadangan|api_key/i';

  public function __construct(private readonly PDO $connection)
  {
  }

  public function list(array $actor, array $query): array
  {
    $this->requireStaff($actor);
    $page = $this->integer($query, 'page', 1, 10000);
    $requestedSnapshot = $this->integer($query, 'snapshotId', 0, PHP_INT_MAX);
    $search = $this->text($query, 'search', 100);
    $result = $this->text($query, 'result', 20);
    if ($result !== '' && !in_array($result, self::RESULTS, true))
    {
      throw $this->invalid('result');
    }
    $from = $this->date($query, 'from');
    $to = $this->date($query, 'to');
    if ($from !== null && $to !== null && $from > $to)
    {
      throw $this->invalid('from');
    }
    $lastId = (int) $this->connection->query('SELECT COALESCE(MAX(id), 0) FROM vw_log_audit')->fetchColumn();
    $snapshotId = $requestedSnapshot === 0 ? $lastId : min($requestedSnapshot, $lastId);
    $this->recordAccess($actor, 'AUDIT_LIST_VIEWED', (string) $actor['id']);

    $where = ['l.id <= ?'];
    $values = [$snapshotId];
    if ($actor['peran'] === 'ADMIN')
    {
      $where[] = 'l.pelaku_akun_id = ?';
      $values[] = $actor['id'];
    }
    if ($search !== '')
    {
      $where[] = "(l.kode_tindakan LIKE ? ESCAPE '=' OR l.jenis_objek LIKE ? ESCAPE '=' OR l.id_objek LIKE ? ESCAPE '=')";
      $needle = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], $search) . '%';
      array_push($values, $needle, $needle, $needle);
    }
    if ($result !== '')
    {
      $where[] = 'l.hasil_tindakan = ?';
      $values[] = $result;
    }
    if ($from !== null)
    {
      $where[] = 'l.waktu_kejadian >= ?';
      $values[] = $from->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
    if ($to !== null)
    {
      $where[] = 'l.waktu_kejadian < ?';
      $values[] = $to->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
    $filter = implode(' AND ', $where);
    $count = $this->connection->prepare('SELECT COUNT(*) FROM vw_log_audit l WHERE ' . $filter);
    $count->execute($values);
    $total = (int) $count->fetchColumn();
    $pageCount = max(1, (int) ceil($total / self::PAGE_SIZE));
    $page = min($page, $pageCount);
    $read = $this->connection->prepare('SELECT l.id, l.waktu_kejadian, l.pelaku_akun_id, l.peran_pelaku,
      l.jenis_pelaku, l.kode_tindakan, l.jenis_objek, l.id_objek, l.hasil_tindakan, a.nama_lengkap
      FROM vw_log_audit l LEFT JOIN akun_pengguna a ON a.id = l.pelaku_akun_id WHERE ' . $filter
      . ' ORDER BY l.id DESC LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . (($page - 1) * self::PAGE_SIZE));
    $read->execute($values);
    return ['entries' => array_map($this->summary(...), $read->fetchAll(PDO::FETCH_ASSOC)),
      'page' => $page, 'pageCount' => $pageCount, 'total' => $total,
      'snapshotId' => $snapshotId, 'scope' => $actor['peran'] === 'SUPERADMIN' ? 'all' : 'self'];
  }

  public function detail(array $actor, array $query): array
  {
    $this->requireStaff($actor);
    $id = $this->integer($query, 'id', 0, PHP_INT_MAX);
    if ($id < 1)
    {
      throw $this->invalid('id');
    }
    $values = [$id];
    $filter = '';
    if ($actor['peran'] === 'ADMIN')
    {
      $filter = ' AND l.pelaku_akun_id = ?';
      $values[] = $actor['id'];
    }
    $read = $this->connection->prepare('SELECT l.*, a.nama_lengkap FROM vw_log_audit l
      LEFT JOIN akun_pengguna a ON a.id = l.pelaku_akun_id WHERE l.id = ?' . $filter);
    $read->execute($values);
    $row = $read->fetch(PDO::FETCH_ASSOC);
    if (!$row)
    {
      $this->recordAccess($actor, 'AUDIT_ENTRY_ACCESS_DENIED', (string) $id, 'DITOLAK');
      throw new HttpException(404, 'AUDIT_ENTRY_NOT_FOUND', 'Catatan tidak ditemukan atau tidak tersedia untuk akun Anda.');
    }
    $this->recordAccess($actor, 'AUDIT_ENTRY_VIEWED', (string) $id);
    return [...$this->summary($row), 'before' => $this->snapshot($row['nilai_sebelum_json']),
      'after' => $this->snapshot($row['nilai_sesudah_json']), 'reason' => $row['alasan_tindakan'],
      'ip' => $row['alamat_ip_pelaku'], 'requestId' => $row['id_permintaan']];
  }

  private function recordAccess(array $actor, string $action, string $objectId, string $result = 'BERHASIL'): void
  {
    // Access is fail-closed: if this audit write fails, the caller receives no rows.
    (new AuditLogService($this->connection))->recordStandalone([
      'actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => $action,
      'objectType' => 'log_audit', 'objectId' => $objectId, 'result' => $result,
    ]);
  }

  private function summary(array $row): array
  {
    return ['id' => (string) $row['id'], 'at' => str_replace(' ', 'T', $row['waktu_kejadian']) . 'Z',
      'actorId' => $row['pelaku_akun_id'] === null ? null : (string) $row['pelaku_akun_id'],
      'actorName' => $row['nama_lengkap'] ?? $row['jenis_pelaku'], 'role' => $row['peran_pelaku'],
      'source' => $row['jenis_pelaku'], 'action' => $row['kode_tindakan'],
      'objectType' => $row['jenis_objek'], 'objectId' => $row['id_objek'], 'result' => $row['hasil_tindakan']];
  }

  private function snapshot(?string $json): mixed
  {
    $value = $json === null ? null : json_decode($json, true, 64, JSON_THROW_ON_ERROR);
    return $this->redact($value);
  }

  private function redact(mixed $value): mixed
  {
    if (!is_array($value))
    {
      return $value;
    }
    foreach ($value as $key => $item)
    {
      $value[$key] = is_string($key) && preg_match(self::PRIVATE_KEYS, $key) === 1
        ? '[disembunyikan]' : $this->redact($item);
    }
    return $value;
  }

  private function requireStaff(array $actor): void
  {
    if (!isset($actor['id']) || !in_array($actor['peran'] ?? '', ['ADMIN', 'SUPERADMIN'], true))
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Akses audit hanya tersedia untuk staf yang sudah melewati MFA.');
    }
  }

  private function integer(array $query, string $key, int $default, int $maximum): int
  {
    if (!array_key_exists($key, $query))
    {
      return $default;
    }
    $value = $query[$key];
    if (!is_scalar($value) || preg_match('/^(0|[1-9][0-9]{0,17})$/D', (string) $value) !== 1
      || (int) $value > $maximum || ($key === 'page' && (int) $value < 1))
    {
      throw $this->invalid($key);
    }
    return (int) $value;
  }

  private function text(array $query, string $key, int $maximum): string
  {
    $value = $query[$key] ?? '';
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $maximum
      || preg_match('/[\x00-\x1f\x7f]/', $value))
    {
      throw $this->invalid($key);
    }
    return trim($value);
  }

  private function date(array $query, string $key): ?DateTimeImmutable
  {
    $value = $this->text($query, $key, 10);
    if ($value === '')
    {
      return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Jakarta'));
    if ($date === false || $date->format('Y-m-d') !== $value)
    {
      throw $this->invalid($key);
    }
    return $date;
  }

  private function invalid(string $field): HttpException
  {
    return new HttpException(422, 'VALIDATION_FAILED', 'Periksa filter, tanggal, dan nomor halaman audit.', ['field' => $field]);
  }
}
