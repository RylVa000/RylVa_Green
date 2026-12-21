<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\BouquetCustomization\Services;

use PDO;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Catalog\PublicCatalogRepository;
use RylvaGreen\Domain\Stock\Services\MaterialInventoryRepository as Materials;
use RylvaGreen\Http\HttpException;

final class BouquetRecipes
{
  private readonly Materials $repository;

  public function __construct(private readonly PDO $connection)
  {
    $this->repository = new Materials($connection);
  }

  public function products(): array
  {
    return $this->repository->rows("SELECT CAST(id AS CHAR) AS id, sku, nama_produk AS name, status_produk AS status
      FROM produk WHERE jenis_produk = 'BUKET_KUSTOM' AND memiliki_varian = 0 ORDER BY nama_produk, id");
  }

  public function all(bool $public = false): array
  {
    $rows = $this->repository->rows("SELECT r.*, p.versi, p.konfigurasi_json, b.sku, b.status_produk, b.kategori_utama_id
      FROM resep_buket r JOIN profil_resep_buket p ON p.resep_buket_id = r.id
      JOIN produk b ON b.id = r.produk_id
      WHERE b.jenis_produk = 'BUKET_KUSTOM' AND b.memiliki_varian = 0"
      . ($public ? " AND r.status_aktif = 'AKTIF' AND " . PublicCatalogRepository::visibleSql('b') : '') . ' ORDER BY r.id');
    if ($public)
    {
      $rows = array_filter($rows, fn (array $row): bool =>
        PublicCatalogRepository::categoryVisible($this->connection, (int) $row['kategori_utama_id']));
    }
    return array_values(array_map(fn (array $row): array => $this->project($row), $rows));
  }

  public function find(int $id, bool $public = false): array
  {
    $row = $this->repository->rows("SELECT r.*, p.versi, p.konfigurasi_json, b.status_produk, b.sku,
      b.berat_gram, b.jenis_penanganan, b.slug_produk, b.kategori_utama_id
      FROM resep_buket r JOIN profil_resep_buket p ON p.resep_buket_id = r.id
      JOIN produk b ON b.id = r.produk_id
      WHERE r.id = ? AND b.jenis_produk = 'BUKET_KUSTOM' AND b.memiliki_varian = 0"
      . ($public ? " AND r.status_aktif = 'AKTIF' AND " . PublicCatalogRepository::visibleSql('b') : ''), [$id])[0] ?? null;
    if (!$row || ($public && !PublicCatalogRepository::categoryVisible($this->connection, (int) $row['kategori_utama_id'])))
    {
      throw new HttpException(409, 'BOUQUET_UNAVAILABLE', 'Konfigurasi buket tidak tersedia.');
    }
    return [...$this->project($row), 'weight' => (int) $row['berat_gram'],
      'handling' => $row['jenis_penanganan'] === 'MUDAH_LAYU' ? 'perishable' : 'durable', 'slug' => $row['slug_produk'], 'sku' => $row['sku']];
  }

  private function project(array $row): array
  {
    $data = json_decode($row['konfigurasi_json'], true, 64, JSON_THROW_ON_ERROR);
    return [...$data, 'id' => (string) $row['id'], 'productId' => (string) $row['produk_id'],
      'productCode' => $row['kode_resep'], 'name' => $row['nama_resep'], 'version' => (int) $row['versi'],
      'active' => $row['status_aktif'] === 'AKTIF'];
  }

  public function save(array $actor, array $input, callable $audit): array
  {
    $id = isset($input['id']) ? TaxonomyInput::id($input['id']) : null;
    $existing = $id === null ? null : $this->find($id);
    if (($existing['version'] ?? 0) !== ($input['version'] ?? null))
    {
      throw new HttpException(409, 'BOUQUET_CONFLICT', 'Konfigurasi sudah berubah. Muat ulang sebelum menyimpan.');
    }
    $productId = TaxonomyInput::id($input['productId'] ?? null);
    $product = $this->repository->rows("SELECT * FROM produk WHERE id = ? AND jenis_produk = 'BUKET_KUSTOM'
      AND memiliki_varian = 0 FOR UPDATE", [$productId])[0] ?? null;
    if (!$product || ($existing && $existing['productId'] !== (string) $productId))
    {
      TaxonomyInput::fail('Pilih produk Buket Kustom tanpa varian yang sesuai. Produk resep tersimpan tidak dapat diganti.');
    }
    $name = TaxonomyInput::text($input, 'name', 2, 150);
    $code = strtoupper(TaxonomyInput::text($input, 'productCode', 2, 40));
    $variant = TaxonomyInput::text($input, 'variant', 2, 100);
    $reason = TaxonomyInput::text($input, 'changeReason', 5, 500);
    if (!preg_match('/^[A-Z0-9][A-Z0-9_-]+$/D', $code) || !is_bool($input['active'] ?? null))
    {
      TaxonomyInput::fail('Kode atau status konfigurasi tidak valid.');
    }
    if ($this->repository->rows('SELECT id FROM resep_buket WHERE kode_resep = ? AND id <> ?', [$code, $id ?? 0]))
    {
      throw new HttpException(409, 'BOUQUET_CODE_DUPLICATE', 'Kode konfigurasi sudah digunakan.');
    }
    $price = $this->price($input['price'] ?? null);
    $materials = [];
    $base = $this->ingredients($input['base'] ?? null, $materials);
    $groups = [];
    $optionGroups = [];
    $groupIds = [];
    foreach ($this->list($input['groups'] ?? null, 1, 20) as $group)
    {
      $groupId = $this->key($group['id'] ?? null);
      if (isset($groupIds[$groupId]))
      {
        TaxonomyInput::fail('Kelompok pilihan berulang.');
      }
      $groupIds[$groupId] = true;
      $options = [];
      $names = [];
      foreach ($this->list($group['options'] ?? null, 1, 50) as $option)
      {
        $optionId = $this->key($option['id'] ?? null);
        $optionName = TaxonomyInput::text($option, 'name', 1, 100);
        if (isset($optionGroups[$optionId]) || isset($names[mb_strtolower($optionName)]) || !is_bool($option['active'] ?? null))
        {
          TaxonomyInput::fail('Identitas, nama, atau status opsi tidak valid.');
        }
        $optionGroups[$optionId] = $groupId;
        $names[mb_strtolower($optionName)] = true;
        $ingredients = $this->ingredients($option['ingredients'] ?? null, $materials);
        if ($option['active'] && !$ingredients)
        {
          TaxonomyInput::fail('Opsi aktif harus memiliki kebutuhan bahan.');
        }
        $options[] = ['id' => $optionId, 'name' => $optionName, 'price' => $this->price($option['price'] ?? null),
          'active' => $option['active'], 'incompatible' => TaxonomyInput::text($option, 'incompatible', 0, 60), 'ingredients' => $ingredients];
      }
      $min = $group['minimum'] ?? null;
      $max = $group['maximum'] ?? null;
      if (!is_int($min) || !is_int($max) || $min < 0 || $max < 1 || $min > $max
        || $max > count(array_filter($options, fn (array $option): bool => $option['active'])))
      {
        TaxonomyInput::fail('Batas pilihan harus sesuai opsi aktif.');
      }
      $groups[] = ['id' => $groupId, 'name' => TaxonomyInput::text($group, 'name', 1, 100),
        'minimum' => $min, 'maximum' => $max, 'options' => $options];
    }
    foreach ($groups as $group)
    {
      foreach ($group['options'] as $option)
      {
        $other = $option['incompatible'];
        if ($other !== '' && (!isset($optionGroups[$other]) || $optionGroups[$other] === $group['id']))
        {
          TaxonomyInput::fail('Ketidakcocokan harus menunjuk opsi dari kelompok berbeda.');
        }
      }
    }
    $version = ($existing['version'] ?? 0) + 1;
    $history = array_slice($existing['history'] ?? [], -39);
    $history[] = ['actor' => $actor['nama_lengkap'] ?? $actor['peran'], 'at' => gmdate('c'), 'reason' => $reason, 'version' => $version];
    $data = ['variant' => $variant, 'price' => $price, 'base' => $base, 'groups' => $groups, 'history' => $history];
    $status = $input['active'] ? 'AKTIF' : 'NONAKTIF';
    if ($id === null)
    {
      $this->connection->prepare('INSERT INTO resep_buket (produk_id, kode_resep, nama_resep, status_aktif) VALUES (?, ?, ?, ?)')
        ->execute([$productId, $code, $name, $status]);
      $id = (int) $this->connection->lastInsertId();
    }
    else
    {
      $this->connection->prepare('UPDATE resep_buket SET kode_resep = ?, nama_resep = ?, status_aktif = ? WHERE id = ?')
        ->execute([$code, $name, $status, $id]);
    }
    $this->connection->prepare('INSERT INTO profil_resep_buket (resep_buket_id, versi, konfigurasi_json) VALUES (?, ?, ?)
      ON DUPLICATE KEY UPDATE versi = VALUES(versi), konfigurasi_json = VALUES(konfigurasi_json)')
      ->execute([$id, $version, json_encode($data, JSON_THROW_ON_ERROR)]);
    $this->connection->prepare('DELETE FROM bahan_konfigurasi_buket WHERE resep_buket_id = ?')->execute([$id]);
    $this->connection->prepare('DELETE FROM detail_resep_buket WHERE resep_buket_id = ?')->execute([$id]);
    foreach ($materials as $materialId => $material)
    {
      $this->connection->prepare('INSERT INTO bahan_konfigurasi_buket VALUES (?, ?)')->execute([$id, $materialId]);
    }
    foreach ($base as $ingredient)
    {
      $this->connection->prepare('INSERT INTO detail_resep_buket (resep_buket_id, bahan_produksi_id, kuantitas_bahan) VALUES (?, ?, ?)')
        ->execute([$id, $ingredient['materialId'], Materials::decimal($ingredient['units'])]);
    }
    $audit(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'objectType' => 'resep_buket', 'objectId' => (string) $id,
      'action' => $existing ? 'BOUQUET_RECIPE_UPDATED' : 'BOUQUET_RECIPE_CREATED', 'reason' => $reason,
      'before' => $existing ? ['version' => $existing['version']] : null, 'after' => ['version' => $version, 'name' => $name, 'active' => $input['active']]]);
    return ['id' => (string) $id];
  }

  private function ingredients(mixed $input, array &$materials): array
  {
    $result = [];
    foreach ($this->list($input, 0, 100) as $ingredient)
    {
      $id = TaxonomyInput::id($ingredient['materialId'] ?? null);
      $units = $ingredient['units'] ?? null;
      if (isset($result[$id]) || !is_int($units) || $units < 1 || $units > 1000000)
      {
        TaxonomyInput::fail('Kebutuhan bahan harus positif dan tidak berulang.');
      }
      $material = $materials[$id] ??= $this->repository->material($id, true);
      if ($material['status_aktif'] !== 'AKTIF')
      {
        TaxonomyInput::fail('Resep harus menggunakan bahan aktif.');
      }
      $result[$id] = ['materialId' => (string) $id, 'units' => $units];
    }
    return array_values($result);
  }

  private function list(mixed $input, int $min, int $max): array
  {
    if (!is_array($input) || !array_is_list($input) || count($input) < $min || count($input) > $max
      || array_filter($input, fn ($item): bool => !is_array($item)))
    {
      TaxonomyInput::fail('Daftar konfigurasi tidak valid.');
    }
    return $input;
  }

  private function price(mixed $price): int
  {
    if (!is_int($price) || $price < 0 || $price > 100000000)
    {
      TaxonomyInput::fail('Harga harus berupa rupiah bulat yang valid.');
    }
    return $price;
  }

  private function key(mixed $id): string
  {
    if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,60}$/D', $id))
    {
      TaxonomyInput::fail('Identitas pilihan tidak valid.');
    }
    return $id;
  }
}
