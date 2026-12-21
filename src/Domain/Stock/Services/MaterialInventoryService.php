<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Stock\Services;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Catalog\CatalogStaffAccess;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;

final class MaterialInventoryService
{
  private readonly MaterialInventoryRepository $repository;
  private readonly CatalogStaffAccess $access;

  public function __construct(private readonly PDO $connection)
  {
    $this->repository = new MaterialInventoryRepository($connection);
    $this->access = new CatalogStaffAccess($connection);
  }

  public function read(array $actor, string $sessionHash): array
  {
    $this->access->require($actor, $sessionHash);
    return (new TransactionManager($this->connection))->run(fn (): array => $this->repository->snapshot($actor));
  }

  public function mutate(array $actor, string $sessionHash, string $action, array $input): array
  {
    $this->access->require($actor, $sessionHash);
    return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use ($actor, $sessionHash, $action, $input): array
    {
      $this->access->require($actor, $sessionHash, true);
      if (in_array($action, ['movement', 'release', 'decision'], true))
      {
        $stock = new MaterialStockService($connection, $this->repository);
        return match ($action) { 'movement' => $stock->record($actor, $input, $audit),
          'release' => $stock->release($actor, $input, $audit), 'decision' => $stock->decide($actor, $input, $audit) };
      }
      if (!in_array($action, ['save', 'toggle', 'delete'], true))
      {
        TaxonomyInput::fail('Tindakan bahan tidak valid.');
      }
      $id = isset($input['id']) ? TaxonomyInput::id($input['id']) : null;
      $reason = TaxonomyInput::text($input, 'reason', 5, 500);
      $before = $id === null ? null : $this->repository->material($id, true);
      if ($before !== null && (!is_string($input['version'] ?? null) || !hash_equals($this->repository->version($before), $input['version'])))
      {
        throw new HttpException(409, 'MATERIAL_CONFLICT', 'Bahan sudah berubah. Muat ulang detail sebelum mengubah lagi.');
      }
      if ($action !== 'save')
      {
        TaxonomyInput::fields($input, ['id', 'version', 'reason']);
        if ($before === null)
        {
          TaxonomyInput::fail('Pilih bahan yang tersedia.');
        }
        if ($action === 'delete')
        {
          if ($actor['peran'] !== 'SUPERADMIN')
          {
            throw new HttpException(403, 'ACCESS_DENIED', 'Hapus permanen hanya tersedia untuk SuperAdmin.');
          }
          if ($this->repository->referenced($id) || MaterialInventoryRepository::minor($before['jumlah_stok_bahan']) !== 0)
          {
            throw new HttpException(409, 'MATERIAL_IN_USE', 'Bahan punya saldo atau referensi. Gunakan status nonaktif.');
          }
          $connection->prepare('DELETE FROM bahan_produksi WHERE id = ?')->execute([$id]);
          $audit($this->entry($actor, $id, 'MATERIAL_DELETED', $reason, $this->auditValues($before), null));
          return ['id' => (string) $id, 'deleted' => true];
        }
        $active = $before['status_aktif'] !== 'AKTIF';
        $this->validateActive($id, $active);
        $connection->prepare('UPDATE bahan_produksi SET status_aktif = ? WHERE id = ?')->execute([$active ? 'AKTIF' : 'NONAKTIF', $id]);
        $audit($this->entry($actor, $id, 'MATERIAL_STATUS_CHANGED', $reason, $this->auditValues($before), $this->auditValues($this->repository->material($id))));
        return ['id' => (string) $id];
      }

      $values = $this->definition($input);
      $automatic = $values['code'] === '';
      if ($automatic)
      {
        $values['code'] = $before['kode_bahan'] ?? ('TMP-' . bin2hex(random_bytes(12)));
      }
      if ($this->repository->rows('SELECT id FROM bahan_produksi WHERE kode_bahan = ? AND id <> ?', [$values['code'], $id ?? 0]))
      {
        throw new HttpException(409, 'MATERIAL_CODE_DUPLICATE', 'Kode bahan sudah digunakan.');
      }
      if ($before !== null)
      {
        $this->validateActive($id, $values['active']);
        $old = $this->repository->project($before);
        if ($old['referenced'] && ($old['unit'] !== $values['unit'] || $old['code'] !== $values['code']
          || $old['batchTracked'] !== $values['batchTracked'] || $old['packaging'] != $values['packaging']))
        {
          throw new HttpException(409, 'MATERIAL_IN_USE', 'Kode, satuan, batch, dan konversi bahan berreferensi harus dipertahankan.');
        }
      }
      $parameters = [$values['code'], $values['name'], MaterialInventoryRepository::GROUPS[$values['category']], MaterialInventoryRepository::UNITS[$values['unit']],
        $values['durability'], $values['shelfLife'], $values['cost'], $values['minimum'], $values['active'] ? 'AKTIF' : 'NONAKTIF'];
      if ($id === null)
      {
        $connection->prepare('INSERT INTO bahan_produksi (kode_bahan, nama_bahan, kelompok_bahan, satuan_bahan, jenis_ketahanan_bahan,
          masa_simpan_hari, biaya_pokok_satuan_rupiah, ambang_stok_rendah, status_aktif) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute($parameters);
        $id = (int) $connection->lastInsertId();
        if ($automatic)
        {
          $prefix = 'BHN' . str_pad((string) $id, 3, '0', STR_PAD_LEFT) . '-';
          $segment = strtoupper(trim(preg_replace('/[^a-z0-9]+/i', '-', $values['name']), '-'));
          $category = ['flowers' => 'BUNGA', 'filler' => 'FILLER', 'foliage' => 'DAUN', 'wrapping' => 'WRAP',
            'ribbon' => 'PITA', 'foam' => 'FOAM', 'cards' => 'KARTU', 'accessories' => 'AKSESORI'][$values['category']];
          $base = rtrim(substr($prefix . $category . '-' . ($segment ?: 'BAHAN'), 0, 45), '-');
          $code = $base;
          $suffix = 1;
          while ($this->repository->rows('SELECT id FROM bahan_produksi WHERE kode_bahan = ? AND id <> ?', [$code, $id]))
          {
            $code = $base . '-' . ++$suffix;
          }
          $connection->prepare('UPDATE bahan_produksi SET kode_bahan = ? WHERE id = ?')->execute([$code, $id]);
        }
      }
      else
      {
        $connection->prepare('UPDATE bahan_produksi SET kode_bahan = ?, nama_bahan = ?, kelompok_bahan = ?, satuan_bahan = ?, jenis_ketahanan_bahan = ?,
          masa_simpan_hari = ?, biaya_pokok_satuan_rupiah = ?, ambang_stok_rendah = ?, status_aktif = ? WHERE id = ?')->execute([...$parameters, $id]);
      }
      $connection->prepare('INSERT INTO profil_bahan_produksi (bahan_produksi_id, kelompok_ui, lacak_batch, kemasan_json, petunjuk_penyimpanan, catatan_bahan)
        VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE kelompok_ui = VALUES(kelompok_ui), lacak_batch = VALUES(lacak_batch),
        kemasan_json = VALUES(kemasan_json), petunjuk_penyimpanan = VALUES(petunjuk_penyimpanan), catatan_bahan = VALUES(catatan_bahan)')
        ->execute([$id, $values['category'], (int) $values['batchTracked'], json_encode($values['packaging'], JSON_THROW_ON_ERROR), $values['storage'], $values['notes']]);
      $audit($this->entry($actor, $id, $before === null ? 'MATERIAL_CREATED' : 'MATERIAL_UPDATED', $reason,
        $before === null ? null : $this->auditValues($before), $this->auditValues($this->repository->material($id))));
      return ['id' => (string) $id];
    });
  }

  private function definition(array $input): array
  {
    TaxonomyInput::fields($input, ['id', 'version', 'name', 'code', 'category', 'unit', 'minimum', 'cost', 'durability', 'shelfLife', 'active', 'batchTracked', 'packaging', 'storage', 'notes', 'reason']);
    $code = strtoupper(TaxonomyInput::text($input, 'code', 0, 50));
    $category = $input['category'] ?? '';
    $unit = $input['unit'] ?? '';
    $durability = $input['durability'] ?? '';
    if (($code !== '' && !preg_match('/^[A-Z0-9][A-Z0-9._-]+$/D', $code)) || !is_string($category) || !isset(MaterialInventoryRepository::GROUPS[$category])
      || !is_string($unit) || !isset(MaterialInventoryRepository::UNITS[$unit])
      || !in_array($durability, ['SEGAR_MUDAH_LAYU', 'KERING_AWET', 'BAHAN_PENDUKUNG_MATI'], true)
      || !is_bool($input['batchTracked'] ?? null) || !is_bool($input['active'] ?? null))
    {
      TaxonomyInput::fail('Kode, kelompok, satuan, ketahanan, atau status bahan tidak valid.');
    }
    $minimum = MaterialInventoryRepository::minor($input['minimum'] ?? null);
    $cost = $input['cost'] ?? null;
    $shelfLife = $input['shelfLife'] ?? null;
    $shelfLife = $shelfLife === '' ? null : $shelfLife;
    if ($minimum < 0 || !is_int($cost) || $cost < 0 || $cost > 9007199254740991
      || ($shelfLife !== null && (!is_int($shelfLife) || $shelfLife < 1 || $shelfLife > 36500)))
    {
      TaxonomyInput::fail('Harga modal, ambang stok, atau masa simpan tidak valid.');
    }
    $packaging = $input['packaging'] ?? [];
    if (!is_array($packaging) || !array_is_list($packaging) || count($packaging) > count(MaterialInventoryRepository::PACKAGING[$category]))
    {
      TaxonomyInput::fail('Daftar kemasan tidak valid.');
    }
    $packs = [];
    foreach ($packaging as $pack)
    {
      if (!is_array($pack))
      {
        TaxonomyInput::fail('Kemasan tidak valid.');
      }
      TaxonomyInput::fields($pack, ['name', 'factor']);
      $name = TaxonomyInput::text($pack, 'name', 1, 20);
      $factor = MaterialInventoryRepository::minor($pack['factor'] ?? null);
      if ($factor <= 0 || $name === $unit || isset($packs[$name]) || !in_array($name, MaterialInventoryRepository::PACKAGING[$category], true))
      {
        TaxonomyInput::fail('Konversi kemasan tidak sesuai atau berulang.');
      }
      $packs[$name] = ['name' => $name, 'factor' => $factor / 100];
    }
    return ['code' => $code, 'name' => TaxonomyInput::text($input, 'name', 2, 150), 'category' => $category, 'unit' => $unit, 'durability' => $durability,
      'minimum' => MaterialInventoryRepository::decimal($minimum), 'cost' => $cost, 'shelfLife' => $shelfLife, 'active' => $input['active'], 'batchTracked' => $input['batchTracked'],
      'packaging' => array_values($packs), 'storage' => TaxonomyInput::text($input, 'storage', 5, 2000), 'notes' => TaxonomyInput::text($input, 'notes', 0, 2000)];
  }

  private function validateActive(int $id, bool $active): void
  {
    if (!$active && $this->repository->rows('SELECT id FROM stok_bahan_produksi WHERE bahan_produksi_id = ? AND jumlah_stok_dialokasikan > 0', [$id]))
    {
      throw new HttpException(409, 'MATERIAL_ALLOCATED', 'Selesaikan atau lepaskan alokasi bahan sebelum menonaktifkan.');
    }
  }

  private function auditValues(array $row): array
  {
    return array_intersect_key($this->repository->project($row), array_flip(['name', 'code', 'category', 'unit', 'cost', 'minimum', 'durability',
      'shelfLife', 'active', 'batchTracked', 'packaging', 'storage', 'notes']));
  }

  private function entry(array $actor, int $id, string $action, string $reason, ?array $before, ?array $after): array
  {
    return ['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'objectType' => 'bahan_produksi', 'objectId' => (string) $id,
      'action' => $action, 'reason' => $reason, 'before' => $before, 'after' => $after];
  }
}
