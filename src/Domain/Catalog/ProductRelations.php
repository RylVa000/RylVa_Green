<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use PDO;

final class ProductRelations
{
  public function __construct(private readonly PDO $connection, private readonly ProductRepository $repository)
  {
  }

  public function validate(array $input, ?array $existing): array
  {
    $taxonomy = new TaxonomyRepository($this->connection);
    foreach ($input['categoryIds'] as $id)
    {
      $category = $taxonomy->row('categories', $id, true);
      if ($category['status_aktif'] !== 'AKTIF' && ($input['active'] || !in_array($id, $existing['categoryIds'] ?? [], true)))
      {
        TaxonomyInput::fail('Kategori nonaktif tidak dapat dipilih untuk produk aktif atau pemakaian baru.');
      }
      if ($input['active'])
      {
        $seen = [];
        while ($category['kategori_induk_id'] !== null)
        {
          $parentId = (int) $category['kategori_induk_id'];
          if (isset($seen[$parentId]))
          {
            TaxonomyInput::fail('Hierarki kategori tidak valid.');
          }
          $seen[$parentId] = true;
          $category = $taxonomy->row('categories', $parentId, true);
          if ($category['status_aktif'] !== 'AKTIF')
          {
            TaxonomyInput::fail('Kategori produk aktif memerlukan induk aktif.');
          }
        }
      }
    }
    $input['attributes'] = $this->attributes($input['attributes'], false, $input['active'], $existing['attributes'] ?? []);
    $combinations = [];
    $attributeSet = null;
    foreach ($input['variants'] as &$variant)
    {
      $old = array_values(array_filter($existing['variants'] ?? [], static fn (array $item): bool => (int) $item['id'] === $variant['id']));
      $variant['attributes'] = $this->attributes($variant['attributes'], true, $input['active'] && $variant['active'], $old[0]['attributes'] ?? []);
      $combination = [];
      foreach ($variant['attributes'] as $attribute)
      {
        $combination[$attribute['attributeId']] = $attribute['optionIds'][0];
      }
      ksort($combination, SORT_NUMERIC);
      $keys = array_keys($combination);
      if ($attributeSet !== null && $attributeSet !== $keys)
      {
        TaxonomyInput::fail('Semua varian harus memakai kelompok atribut pembeda yang sama.');
      }
      $attributeSet = $keys;
      $signature = json_encode($combination, JSON_THROW_ON_ERROR);
      if (isset($combinations[$signature]))
      {
        TaxonomyInput::fail('Kombinasi atribut varian harus unik, termasuk varian nonaktif.');
      }
      $combinations[$signature] = true;
    }
    return $input;
  }

  public function write(int $productId, array $input): void
  {
    $this->connection->prepare('DELETE FROM relasi_produk_kategori WHERE produk_id = ?')->execute([$productId]);
    foreach ($input['categoryIds'] as $id)
    {
      $this->connection->prepare('INSERT INTO relasi_produk_kategori (produk_id, kategori_produk_id, status_kategori_utama) VALUES (?, ?, ?)')
        ->execute([$productId, $id, (int) ($id === $input['primaryCategory'])]);
    }
    $this->writeAttributes($productId, $input['attributes']);
  }

  public function writeAttributes(int $id, array $attributes, bool $variant = false): void
  {
    $table = $variant ? 'nilai_atribut_varian' : 'nilai_atribut_produk';
    $owner = $variant ? 'varian_produk_id' : 'produk_id';
    $this->connection->prepare('DELETE FROM ' . $table . ' WHERE ' . $owner . ' = ?')->execute([$id]);
    foreach ($attributes as $attribute)
    {
      foreach (($attribute['optionIds'] ?: [null]) as $optionId)
      {
        $columns = [$owner => $id, 'atribut_produk_id' => $attribute['attributeId'], 'pilihan_atribut_produk_id' => $optionId];
        if (!$variant)
        {
          $columns += ['nilai_teks' => $attribute['text'] ?? null, 'nilai_angka' => $attribute['number'] ?? null,
            'nilai_boolean' => isset($attribute['boolean']) ? (int) $attribute['boolean'] : null];
        }
        $this->connection->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($columns)) . ') VALUES ('
          . implode(', ', array_fill(0, count($columns), '?')) . ')')->execute(array_values($columns));
      }
    }
  }

  private function attributes(array $entries, bool $variant, bool $active, array $previous): array
  {
    $result = [];
    foreach ($entries as $entry)
    {
      TaxonomyInput::fields($entry, ['attributeId', 'optionIds', 'text', 'number', 'boolean']);
      $id = TaxonomyInput::id($entry['attributeId'] ?? null);
      if (isset($result[$id]))
      {
        TaxonomyInput::fail('Atribut yang sama tidak boleh diulang.');
      }
      $row = (new TaxonomyRepository($this->connection))->row('attributes', $id, true);
      $previousEntry = array_values(array_filter($previous, static fn (array $item): bool => (int) $item['attributeId'] === $id));
      if ($row['status_aktif'] !== 'AKTIF' && ($active || $previousEntry === []))
      {
        TaxonomyInput::fail('Produk/varian aktif memerlukan atribut aktif.');
      }
      if ($variant && (!(bool) $row['dapat_menjadi_pembeda_varian'] || $row['tipe_data_atribut'] !== 'PILIHAN_TUNGGAL'))
      {
        TaxonomyInput::fail('Atribut varian harus diizinkan sebagai pembeda Pilihan tunggal.');
      }
      $normalized = ['attributeId' => $id, 'optionIds' => []];
      $type = $row['tipe_data_atribut'];
      if (in_array($type, TaxonomyInput::CHOICES, true))
      {
        $normalized['optionIds'] = ProductInput::ids($entry['optionIds'] ?? null, 1, $type === 'PILIHAN_TUNGGAL' ? 1 : 100);
        if (array_intersect(['text', 'number', 'boolean'], array_keys($entry)) !== [])
        {
          TaxonomyInput::fail('Atribut pilihan hanya menerima ID pilihan yang sah.');
        }
        foreach ($normalized['optionIds'] as $optionId)
        {
          $options = $this->repository->rows('SELECT * FROM pilihan_atribut_produk WHERE id = ? AND atribut_produk_id = ? FOR UPDATE', [$optionId, $id]);
          if ($options === [] || ($options[0]['status_aktif'] !== 'AKTIF'
            && ($active || !in_array($optionId, array_map('intval', $previousEntry[0]['optionIds'] ?? []), true))))
          {
            TaxonomyInput::fail('Pilihan harus berasal dari atribut yang sesuai dan aktif untuk pemakaian aktif.');
          }
        }
      }
      else
      {
        $key = $type === 'TEKS_PENDEK' ? 'text' : ($type === 'BOOLEAN' ? 'boolean' : 'number');
        if (array_diff(array_keys($entry), ['attributeId', 'optionIds', $key]) !== [] || ($entry['optionIds'] ?? []) !== [])
        {
          TaxonomyInput::fail('Nilai atribut harus sesuai tipe datanya.');
        }
        if ($key === 'text')
        {
          $normalized['text'] = TaxonomyInput::text($entry, 'text', 1, 255);
        }
        elseif ($key === 'boolean')
        {
          if (!is_bool($entry['boolean'] ?? null))
          {
            TaxonomyInput::fail('Atribut Ya/Tidak harus berupa boolean.');
          }
          $normalized['boolean'] = $entry['boolean'];
        }
        else
        {
          $number = $entry['number'] ?? null;
          if ((!is_string($number) && !is_int($number))
            || !preg_match($type === 'ANGKA_BULAT' ? '/^-?[0-9]{1,10}$/D' : '/^-?[0-9]{1,10}(?:\.[0-9]{1,2})?$/D', (string) $number))
          {
            TaxonomyInput::fail('Nilai angka atribut tidak sesuai rentang atau presisinya.');
          }
          $normalized['number'] = (string) $number;
        }
      }
      $result[$id] = $normalized;
    }
    ksort($result, SORT_NUMERIC);
    return array_values($result);
  }
}
