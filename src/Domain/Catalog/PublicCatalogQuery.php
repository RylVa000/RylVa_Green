<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

final class PublicCatalogQuery
{
  public static function normalize(array $query): array
  {
    TaxonomyInput::fields($query, ['q', 'category', 'domain', 'ids', 'minPrice', 'maxPrice', 'discount', 'available', 'sort', 'page', 'limit', 'collection', 'attributes']);
    $result = ['q' => TaxonomyInput::text($query + ['q' => ''], 'q', 0, 100),
      'sort' => $query['sort'] ?? (($query['collection'] ?? 'all') === 'new' ? 'newest' : 'featured'),
      'collection' => $query['collection'] ?? 'all'];
    if (!in_array($result['sort'], ['featured', 'newest', 'price_asc', 'price_desc', 'name'], true)
      || !in_array($result['collection'], ['all', 'new', 'offers'], true))
    {
      TaxonomyInput::fail('Urutan atau koleksi tidak valid.');
    }
    foreach (['page' => [1, 100000, 1], 'limit' => [1, 24, 6], 'discount' => [0, 100, 0], 'available' => [0, 1, 0]] as $field => [$min, $max, $default])
    {
      $value = $query[$field] ?? $default;
      if ((!is_int($value) && !is_string($value)) || !preg_match('/^\d+$/D', (string) $value)
        || (float) $value < $min || (float) $value > $max)
      {
        TaxonomyInput::fail('Filter ' . $field . ' tidak valid.');
      }
      $result[$field] = (int) $value;
    }
    foreach (['minPrice', 'maxPrice'] as $field)
    {
      $value = $query[$field] ?? '';
      if ((!is_string($value) && !is_int($value)) || ($value !== ''
        && (!preg_match('/^\d{1,13}$/D', (string) $value) || (float) $value > 1000000000000)))
      {
        TaxonomyInput::fail('Harga harus berupa bilangan bulat rupiah.');
      }
      $result[$field] = $value === '' ? null : (int) $value;
    }
    if ($result['minPrice'] !== null && $result['maxPrice'] !== null && $result['minPrice'] > $result['maxPrice'])
    {
      TaxonomyInput::fail('Harga minimum tidak boleh melebihi harga maksimum.');
    }
    $result['domain'] = $query['domain'] ?? '';
    if (!is_string($result['domain']) || ($result['domain'] !== ''
      && !in_array($result['domain'], TaxonomyInput::DOMAINS, true)))
    {
      TaxonomyInput::fail('Kelompok kategori tidak valid.');
    }
    $result['productIds'] = null;
    if (array_key_exists('ids', $query))
    {
      if (!is_string($query['ids']) || strlen($query['ids']) > 2000)
      {
        TaxonomyInput::fail('Daftar produk tersimpan tidak valid.');
      }
      $ids = $query['ids'] === '' ? [] : explode(',', $query['ids']);
      if (count($ids) > 100)
      {
        TaxonomyInput::fail('Maksimal 100 produk tersimpan per permintaan.');
      }
      foreach ($ids as $id)
      {
        if (!preg_match('/^[1-9][0-9]{0,18}$/D', $id))
        {
          TaxonomyInput::fail('Identitas produk tersimpan tidak valid.');
        }
      }
      $result['productIds'] = array_values(array_unique($ids));
    }
    $categories = $query['category'] ?? [];
    $categories = is_string($categories) ? ($categories === '' ? [] : explode(',', $categories)) : $categories;
    if (!is_array($categories) || !array_is_list($categories) || count($categories) > 30)
    {
      TaxonomyInput::fail('Pilihan kategori tidak valid.');
    }
    foreach ($categories as $slug)
    {
      if (!is_string($slug) || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) || strlen($slug) > 120)
      {
        TaxonomyInput::fail('Kategori tidak valid.');
      }
    }
    $result['categories'] = array_values(array_unique($categories));
    $result['attributes'] = $query['attributes'] ?? [];
    if (!is_array($result['attributes']) || count($result['attributes']) > 15)
    {
      TaxonomyInput::fail('Maksimal 15 filter atribut.');
    }
    foreach ($result['attributes'] as $id => $value)
    {
      if (!ctype_digit((string) $id) || (int) $id < 1 || !is_string($value) || mb_strlen($value) > 255 || $value === '')
      {
        TaxonomyInput::fail('Filter atribut tidak valid.');
      }
    }
    return $result;
  }
}
