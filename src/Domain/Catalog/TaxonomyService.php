<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use PDO;
use PDOException;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;

final class TaxonomyService
{
  private readonly TaxonomyRepository $repository;
  private readonly AuditLogService $audit;

  public function __construct(private readonly PDO $connection)
  {
    $this->repository = new TaxonomyRepository($connection);
    $this->audit = new AuditLogService($connection);
  }

  public function read(array $actor, string $sessionHash, array $query): array
  {
    $this->authorize($actor, $sessionHash);
    TaxonomyInput::fields($query, ['kind', 'id', 'q', 'status', 'page', 'sort', 'limit']);
    $kind = $query['kind'] ?? 'categories';
    if (!is_string($kind))
    {
      TaxonomyInput::fail('Jenis definisi tidak valid.');
    }
    // One consistent snapshot prevents a new revision being paired with old fields.
    $this->connection->beginTransaction();
    try
    {
      $result = isset($query['id'])
        ? ['item' => $this->repository->detail($kind, TaxonomyInput::id($query['id']))]
        : $this->repository->listing($query);
      $result['categories'] = $this->repository->categories();
      $result['domains'] = TaxonomyInput::DOMAINS;
      $result['types'] = TaxonomyInput::TYPES;
      $result['isPreview'] = false;
      $this->connection->commit();
      return $result;
    }
    catch (\Throwable $error)
    {
      $this->connection->rollBack();
      throw $error;
    }
  }

  public function mutate(array $actor, string $sessionHash, string $action, array $input): array
  {
    $kind = $input['kind'] ?? '';
    $objectType = is_string($kind) && isset(TaxonomyRepository::TABLES[$kind])
      ? TaxonomyRepository::TABLES[$kind] : 'kategori_produk';
    $id = 'new';
    try
    {
      $this->authorize($actor, $sessionHash);
      if (!in_array($action, ['save', 'delete', 'option-save', 'option-delete'], true) || !is_string($kind))
      {
        TaxonomyInput::fail('Tindakan tidak valid.');
      }
      $this->repository->table($kind);
      $isOption = str_starts_with($action, 'option-');
      if ($isOption && $kind !== 'attributes')
      {
        TaxonomyInput::fail('Pilihan hanya tersedia pada atribut.');
      }
      $allowed = ['kind', 'id', 'expectedVersion', 'reason'];
      if ($isOption)
      {
        $allowed[] = 'optionId';
      }
      if (str_ends_with($action, 'save'))
      {
        $allowed = [...$allowed, 'name', 'code', 'position', 'active'];
        if (!$isOption)
        {
          $allowed = [...$allowed, ...($kind === 'categories'
            ? ['slug', 'parent', 'domain', 'description'] : ['type', 'unit', 'variant', 'filterable'])];
        }
      }
      TaxonomyInput::fields($input, $allowed);
      $reason = TaxonomyInput::text($input, 'reason', 5, 500);
      $id = isset($input['id']) ? TaxonomyInput::id($input['id']) : null;
      if (($action !== 'save' && $id === null) || ($id !== null && !is_string($input['expectedVersion'] ?? null)))
      {
        TaxonomyInput::fail('Muat ulang definisi sebelum mengubahnya.');
      }
      $values = str_ends_with($action, 'save') ? TaxonomyInput::definition($kind, $input, $isOption) : [];
      $resultId = $this->audit->run(function (PDO $connection, callable $record) use
        ($actor, $sessionHash, $action, $kind, $id, $isOption, $input, $values, $reason, $objectType): int
      {
        // Audit lock is acquired before the transaction; all taxonomy writers share it.
        $this->authorize($actor, $sessionHash, true);
        $before = $id === null ? null : $this->repository->row($kind, $id, true);
        if ($before !== null && !hash_equals($this->repository->version($kind, $before), $input['expectedVersion']))
        {
          throw new HttpException(409, 'TAXONOMY_CONFLICT', 'Definisi sudah berubah. Draf tetap ada; periksa data terbaru sebelum menyimpan lagi.');
        }
        $auditBefore = $before;
        if ($isOption)
        {
          $auditBefore = ['definition' => $before, 'options' => array_values(array_filter(
            $this->repository->options($id), static fn (array $option): bool =>
              (string) $option['id'] === (string) ($input['optionId'] ?? '')
          ))];
        }
        $targetId = $isOption ? $this->saveOption($id, $action, $input, $values, $before)
          : $this->saveDefinition($kind, $id, $action, $values, $before);
        $record(['actorId' => (int) $actor['id'], 'role' => $actor['peran'],
          'action' => 'TAXONOMY_' . strtoupper(str_replace('-', '_', $action)),
          'objectType' => $objectType, 'objectId' => (string) ($isOption ? $id : $targetId),
          'before' => $auditBefore, 'after' => ['action' => $action, 'definition' => $values,
            'optionId' => $isOption ? $targetId : null], 'reason' => $reason]);
        return $isOption ? $id : $targetId;
      });
      return ['id' => (string) $resultId, 'kind' => $kind, 'deleted' => $action === 'delete', 'isPreview' => false];
    }
    catch (HttpException $error)
    {
      $this->audit->recordBestEffort(['actorId' => (int) $actor['id'], 'role' => $actor['peran'],
        'action' => 'TAXONOMY_CHANGE_DENIED', 'objectType' => $objectType,
        'objectId' => is_int($id) ? (string) $id : 'new', 'result' => 'DITOLAK']);
      throw $error;
    }
    catch (PDOException $error)
    {
      if ($error->getCode() === '23000')
      {
        $this->audit->recordBestEffort(['actorId' => (int) $actor['id'], 'role' => $actor['peran'],
          'action' => 'TAXONOMY_CHANGE_DENIED', 'objectType' => $objectType,
          'objectId' => is_int($id) ? (string) $id : 'new', 'result' => 'DITOLAK']);
        $message = ($error->errorInfo[1] ?? 0) === 1062
          ? ($kind === 'categories' ? 'Kode unik atau slug sudah digunakan. Isi nilai lain.' : 'Kode unik sudah digunakan. Isi kode lain.')
          : 'Definisi masih memiliki keterkaitan. Periksa data terbaru.';
        throw new HttpException(409, 'TAXONOMY_IN_USE', $message);
      }
      throw $error;
    }
  }

  private function authorize(array $actor, string $sessionHash, bool $lock = false): void
  {
    $read = $this->connection->prepare("SELECT peran FROM akun_pengguna WHERE id = ?
      AND peran IN ('ADMIN', 'SUPERADMIN') AND status_akun = 'AKTIF' AND status_mfa_aktif = 1" . ($lock ? ' FOR UPDATE' : ''));
    $read->execute([$actor['id']]);
    if ($read->fetchColumn() !== $actor['peran'])
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Pengelolaan katalog memerlukan akun staf aktif dengan MFA.');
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

  private function saveDefinition(string $kind, ?int $id, string $action, array $values, ?array $before): int
  {
    $table = $this->repository->table($kind);
    $usage = $id === null ? ['total' => 0, 'active' => 0] : $this->repository->usage($kind, $id);
    if ($action === 'delete')
    {
      $children = $kind === 'categories' ? $this->count('SELECT COUNT(*) FROM kategori_produk WHERE kategori_induk_id = ?', [$id]) : 0;
      if ($usage['total'] > 0 || $children > 0)
      {
        $this->inUse('Definisi masih dipakai produk atau kategori anak. Nonaktifkan setelah pemakaiannya ditinjau.');
      }
      $this->execute('DELETE FROM ' . $table . ' WHERE id = ?', [$id]);
      return $id;
    }
    $name = $kind === 'categories' ? 'nama_kategori' : 'nama_atribut';
    $code = $kind === 'categories' ? 'kode_kategori' : 'kode_atribut';
    $this->unique($table, $name, $values['name'], $id);
    $this->unique($table, $code, $values['code'], $id);
    if ($usage['total'] > 0 && $before[$code] !== $values['code'])
    {
      $this->inUse('Kode definisi yang sudah dipakai tidak dapat diubah.');
    }
    if (!$values['active'] && $usage['active'] > 0)
    {
      $this->inUse('Definisi masih dipakai produk aktif.');
    }
    $columns = [$name => $values['name'], $code => $values['code'], 'urutan_tampil' => $values['position'],
      'status_aktif' => $values['active'] ? 'AKTIF' : 'NONAKTIF'];
    if ($kind === 'categories')
    {
      if ($usage['total'] > 0 && $before['slug_kategori'] !== $values['slug'])
      {
        $this->inUse('Slug kategori yang sudah dipakai harus dipertahankan agar tautan tetap berlaku.');
      }
      $this->unique($table, 'slug_kategori', $values['slug'], $id);
      $this->checkParent($id, $values['parent'], $values['active']);
      if (!$values['active'] && $id !== null && $this->count("SELECT COUNT(*) FROM kategori_produk
        WHERE kategori_induk_id = ? AND status_aktif = 'AKTIF'", [$id]) > 0)
      {
        $this->inUse('Kategori masih memiliki anak aktif.');
      }
      $columns += ['slug_kategori' => $values['slug'], 'kategori_induk_id' => $values['parent'],
        'kelompok_domain' => $values['domain'], 'deskripsi_kategori' => $values['description']];
    }
    else
    {
      $options = $id === null ? [] : $this->repository->options($id);
      if ($before !== null && (($usage['total'] > 0 && ($before['nama_atribut'] !== $values['name']
        || (bool) $before['dapat_menjadi_pembeda_varian'] !== $values['variant']
        || ($before['satuan_atribut'] ?? '') !== $values['unit']))
        || (($usage['total'] > 0 || $options !== []) && $before['tipe_data_atribut'] !== $values['type'])))
      {
        $this->inUse('Identitas, tipe, satuan dan fungsi atribut terpakai harus dipertahankan.');
      }
      if ($values['active'] && in_array($values['type'], TaxonomyInput::CHOICES, true)
        && !array_filter($options, static fn (array $option): bool => $option['status_aktif'] === 'AKTIF'))
      {
        TaxonomyInput::fail('Simpan atribut pilihan sebagai nonaktif, tambahkan pilihan aktif, lalu aktifkan atribut.');
      }
      $columns += ['tipe_data_atribut' => $values['type'], 'satuan_atribut' => $values['unit'] ?: null,
        'dapat_menjadi_pembeda_varian' => (int) $values['variant'], 'dapat_difilter_di_katalog' => (int) $values['filterable']];
    }
    return $this->persist($table, $id, $columns);
  }

  private function saveOption(int $attributeId, string $action, array $input, array $values, array $attribute): int
  {
    if (!in_array($attribute['tipe_data_atribut'], TaxonomyInput::CHOICES, true))
    {
      TaxonomyInput::fail('Atribut ini tidak memakai pilihan terkontrol.');
    }
    $options = $this->repository->options($attributeId);
    $optionId = isset($input['optionId']) ? TaxonomyInput::id($input['optionId']) : null;
    $existing = null;
    foreach ($options as $option)
    {
      if ((int) $option['id'] === $optionId)
      {
        $existing = $option;
      }
    }
    if (($optionId !== null && $existing === null) || ($action === 'option-delete' && $optionId === null))
    {
      throw new HttpException(404, 'TAXONOMY_NOT_FOUND', 'Pilihan tidak ditemukan pada atribut ini.');
    }
    if ($action === 'option-save' && $optionId === null && count($options) >= 100)
    {
      TaxonomyInput::fail('Maksimal 100 pilihan per atribut.');
    }
    $usage = $optionId === null ? 0 : $this->repository->usage('attributes', $attributeId, $optionId)['total'];
    if ($usage > 0 && ($action === 'option-delete' || !$values['active']
      || $values['name'] !== $existing['nilai_tampil_pilihan'] || $values['code'] !== $existing['kode_pilihan']))
    {
      $this->inUse('Pilihan terpakai tidak dapat dihapus, diganti identitasnya atau dinonaktifkan.');
    }
    if (($action === 'option-delete' || !$values['active']) && $existing !== null
      && $existing['status_aktif'] === 'AKTIF' && $attribute['status_aktif'] === 'AKTIF'
      && count(array_filter($options, static fn (array $option): bool => $option['status_aktif'] === 'AKTIF')) === 1)
    {
      $this->inUse('Pilihan aktif terakhir tidak dapat dihapus atau dinonaktifkan saat atribut aktif.');
    }
    if ($action === 'option-delete')
    {
      $this->execute('DELETE FROM pilihan_atribut_produk WHERE id = ? AND atribut_produk_id = ?', [$optionId, $attributeId]);
      return $optionId;
    }
    foreach (['kode_pilihan' => $values['code'], 'nilai_tampil_pilihan' => $values['name']] as $column => $value)
    {
      if ($this->count('SELECT COUNT(*) FROM pilihan_atribut_produk WHERE atribut_produk_id = ? AND '
        . $column . ' = ? AND id <> ?', [$attributeId, $value, $optionId ?? 0]) > 0)
      {
        throw new HttpException(409, 'TAXONOMY_DUPLICATE', 'Kode atau nama pilihan sudah digunakan dalam atribut ini.');
      }
    }
    return $this->persist('pilihan_atribut_produk', $optionId, ['atribut_produk_id' => $attributeId,
      'kode_pilihan' => $values['code'], 'nilai_tampil_pilihan' => $values['name'],
      'urutan_tampil' => $values['position'], 'status_aktif' => $values['active'] ? 'AKTIF' : 'NONAKTIF']);
  }

  private function checkParent(?int $id, ?int $parentId, bool $active): void
  {
    $visited = [];
    while ($parentId !== null)
    {
      if ($parentId === $id || isset($visited[$parentId]))
      {
        TaxonomyInput::fail('Induk kategori tidak boleh membentuk siklus.');
      }
      $visited[$parentId] = true;
      $parent = $this->repository->row('categories', $parentId, true);
      if ($active && $parent['status_aktif'] !== 'AKTIF')
      {
        $this->inUse('Kategori aktif memerlukan seluruh induknya aktif.');
      }
      $parentId = $parent['kategori_induk_id'] === null ? null : (int) $parent['kategori_induk_id'];
    }
  }

  private function unique(string $table, string $column, string $value, ?int $id): void
  {
    if ($this->count('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $column . ' = ? AND id <> ?', [$value, $id ?? 0]) > 0)
    {
      throw new HttpException(409, 'TAXONOMY_DUPLICATE', 'Nama, kode atau slug sudah digunakan, termasuk oleh definisi nonaktif.');
    }
  }

  private function persist(string $table, ?int $id, array $columns): int
  {
    if ($id === null)
    {
      $this->execute('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($columns)) . ') VALUES ('
        . implode(', ', array_fill(0, count($columns), '?')) . ')', array_values($columns));
      return (int) $this->connection->lastInsertId();
    }
    $this->execute('UPDATE ' . $table . ' SET ' . implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($columns)))
      . ' WHERE id = ?', [...array_values($columns), $id]);
    return $id;
  }

  private function execute(string $sql, array $values): void
  {
    $this->connection->prepare($sql)->execute($values);
  }

  private function count(string $sql, array $values): int
  {
    $read = $this->connection->prepare($sql);
    $read->execute($values);
    return (int) $read->fetchColumn();
  }

  private function inUse(string $message): never
  {
    throw new HttpException(409, 'TAXONOMY_IN_USE', $message);
  }
}
