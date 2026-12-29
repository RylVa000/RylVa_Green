<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

final class ProductInput
{
  public const TYPES = ['PRODUK_STANDAR', 'BUKET_KUSTOM', 'TANAMAN_HIAS', 'PERLENGKAPAN_BERKEBUN', 'BENIH_DAN_PUPUK', 'PAKET_BERKEBUN'];
  public const UNITS = ['PCS', 'POT', 'BATANG', 'BUKET', 'GRAM', 'KILOGRAM', 'MILILITER', 'LITER', 'PAK', 'SET'];
  public const FIELDS = ['sku' => 'sku', 'name' => 'nama_produk', 'slug' => 'slug_produk', 'type' => 'jenis_produk',
    'handling' => 'jenis_penanganan', 'stockPolicy' => 'kebijakan_stok_paket', 'brand' => 'merek', 'material' => 'bahan_utama',
    'unit' => 'satuan_jual', 'completeness' => 'catatan_kelengkapan_jual', 'description' => 'deskripsi_produk',
    'care' => 'panduan_perawatan_dan_penggunaan', 'warning' => 'peringatan_penanganan_produk', 'species' => 'nama_spesies_tanaman',
    'price' => 'harga_dasar_rupiah', 'salePrice' => 'harga_diskon_rupiah', 'saleStart' => 'waktu_mulai_diskon',
    'saleEnd' => 'waktu_selesai_diskon', 'weight' => 'berat_gram', 'length' => 'panjang_milimeter',
    'width' => 'lebar_milimeter', 'height' => 'tinggi_milimeter', 'lowStock' => 'ambang_stok_rendah',
    'hasVariants' => 'memiliki_varian', 'batchRequired' => 'wajib_pencatatan_batch', 'active' => 'status_produk',
    'publishStart' => 'periode_mulai_tayang', 'publishEnd' => 'periode_akhir_tayang', 'promoLabel' => 'label_promosi'];
  public const VARIANT_FIELDS = ['sku' => 'sku_varian', 'name' => 'nama_varian', 'unit' => 'satuan_jual_varian',
    'price' => 'harga_rupiah', 'salePrice' => 'harga_diskon_rupiah', 'saleStart' => 'waktu_mulai_diskon',
    'saleEnd' => 'waktu_selesai_diskon', 'weight' => 'berat_gram', 'length' => 'panjang_milimeter',
    'width' => 'lebar_milimeter', 'height' => 'tinggi_milimeter', 'lowStock' => 'ambang_stok_rendah',
    'active' => 'status_varian'];

  public static function product(array $input): array
  {
    TaxonomyInput::fields($input, [...array_keys(self::FIELDS), 'id', 'expectedVersion', 'reason', 'priceConfirmed',
      'categoryIds', 'primaryCategory', 'attributes', 'variants', 'images', 'careSections', 'skuVariant', 'skuName', 'skuSuffix',
      'preservePrimarySku']);
    $values = self::common($input, !isset($input['id']));
    $values['preservePrimarySku'] = array_key_exists('preservePrimarySku', $input) && self::boolean($input, 'preservePrimarySku');
    foreach (['hasVariants', 'batchRequired'] as $key)
    {
      $values[$key] = self::boolean($input, $key);
    }
    $values['skuVariant'] = $values['sku'] === '' && !$values['hasVariants']
      ? TaxonomyInput::text($input, 'skuVariant', 0, 100) : '';
    $values['skuName'] = TaxonomyInput::text($input, 'skuName', 0, 16);
    $values['skuSuffix'] = TaxonomyInput::text($input, 'skuSuffix', 0, 8);
    $values['slug'] = TaxonomyInput::text($input, 'slug', 1, 180);
    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $values['slug']))
    {
      TaxonomyInput::fail('Slug produk harus berupa huruf kecil, angka dan tanda hubung.');
    }
    $values['type'] = self::choice($input, 'type', self::TYPES);
    $values['handling'] = self::choice($input, 'handling', ['MUDAH_LAYU', 'TAHAN_LAMA']);
    $values['stockPolicy'] = self::choice($input, 'stockPolicy', ['BUKAN_PAKET', 'STOK_PAKET_MANDIRI', 'STOK_DARI_KOMPONEN']);
    if (($values['type'] === 'PAKET_BERKEBUN') === ($values['stockPolicy'] === 'BUKAN_PAKET'))
    {
      TaxonomyInput::fail('Kebijakan stok harus sesuai dengan jenis paket atau produk biasa.');
    }
    foreach (['brand' => 100, 'material' => 150, 'completeness' => 255, 'care' => 10000, 'warning' => 500, 'species' => 150] as $key => $max)
    {
      $values[$key] = TaxonomyInput::text($input, $key, 0, $max);
    }
    $values['promoLabel'] = ($input['promoLabel'] ?? null) === null ? '' : TaxonomyInput::text($input, 'promoLabel', 0, 50);
    foreach (['publishStart', 'publishEnd'] as $key)
    {
      $value = $input[$key] ?? null;
      if ($value === '')
      {
        $value = null;
      }
      if ($value !== null && (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value)
        || ($date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'))) === false
        || $date->format('Y-m-d\TH:i:s\Z') !== $value))
      {
        TaxonomyInput::fail('Periode tayang produk harus berupa waktu UTC yang sah.');
      }
      $values[$key] = $value;
    }
    if ($values['publishStart'] !== null && $values['publishEnd'] !== null && $values['publishStart'] >= $values['publishEnd'])
    {
      TaxonomyInput::fail('Waktu mulai tayang produk harus lebih awal dari waktu akhir tayang.');
    }
    $values['description'] = TaxonomyInput::text($input, 'description', 5, 20000);
    if (array_key_exists('careSections', $input))
    {
      $values['careSections'] = ProductCare::normalize($input['careSections']);
    }
    $values['categoryIds'] = self::ids($input['categoryIds'] ?? null, 1, 30);
    $values['primaryCategory'] = TaxonomyInput::id($input['primaryCategory'] ?? null);
    if (!in_array($values['primaryCategory'], $values['categoryIds'], true))
    {
      TaxonomyInput::fail('Kategori utama harus termasuk kategori yang dipilih.');
    }
    $values['attributes'] = self::list($input['attributes'] ?? [], 0, 50);
    $values['images'] = self::list($input['images'] ?? null, 1, 8);
    $values['variants'] = [];
    foreach (self::list($input['variants'] ?? [], 0, 100) as $variant)
    {
      TaxonomyInput::fields($variant, [...array_keys(self::VARIANT_FIELDS), 'id', 'attributes']);
      $values['variants'][] = [...self::common($variant, !isset($variant['id'])),
        'id' => isset($variant['id']) ? TaxonomyInput::id($variant['id']) : null,
        'attributes' => self::list($variant['attributes'] ?? [], 1, 15)];
    }
    if ($values['hasVariants'] !== ($values['variants'] !== []))
    {
      TaxonomyInput::fail('Produk bervarian memerlukan SKU varian; produk tanpa varian tidak boleh menyertakan varian.');
    }
    if ($values['active'] && $values['hasVariants'] && !array_filter($values['variants'], static fn (array $variant): bool => $variant['active']))
    {
      TaxonomyInput::fail('Produk aktif memerlukan setidaknya satu varian aktif.');
    }
    if ($values['type'] === 'BUKET_KUSTOM'
      && ($values['unit'] !== 'BUKET' || $values['hasVariants'] || $values['batchRequired']))
    {
      TaxonomyInput::fail('Buket Kustom memakai satu SKU bersatuan BUKET tanpa batch produk. Kelola pilihan dan stok melalui Buket & Produksi.');
    }
    if ($values['active'] && $values['stockPolicy'] === 'STOK_DARI_KOMPONEN')
    {
      TaxonomyInput::fail('Aktivasi paket berbasis komponen menunggu integrasi stok komponen.');
    }
    return $values;
  }

  public static function list(mixed $input, int $min, int $max): array
  {
    if (!is_array($input) || !array_is_list($input) || count($input) < $min || count($input) > $max)
    {
      TaxonomyInput::fail('Jumlah isian daftar harus ' . $min . '–' . $max . '.');
    }
    foreach ($input as $item)
    {
      if (!is_array($item))
      {
        TaxonomyInput::fail('Setiap isian harus berupa objek.');
      }
    }
    return $input;
  }

  public static function ids(mixed $input, int $min, int $max): array
  {
    if (!is_array($input) || !array_is_list($input) || count($input) < $min || count($input) > $max)
    {
      TaxonomyInput::fail('Jumlah pilihan tidak valid.');
    }
    $ids = array_map(TaxonomyInput::id(...), $input);
    if (count(array_unique($ids)) !== count($ids))
    {
      TaxonomyInput::fail('Pilihan yang sama tidak boleh diulang.');
    }
    return $ids;
  }

  private static function common(array $input, bool $allowAutomaticSku): array
  {
    $values = ['name' => TaxonomyInput::text($input, 'name', 2, 150),
      'sku' => TaxonomyInput::text($input, 'sku', $allowAutomaticSku ? 0 : 1, ProductSku::MAX_LENGTH),
      'unit' => self::choice($input, 'unit', self::UNITS), 'active' => self::boolean($input, 'active')];
    if ($values['sku'] !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $values['sku']))
    {
      TaxonomyInput::fail('SKU hanya boleh berisi huruf, angka, titik, garis bawah dan tanda hubung.');
    }
    foreach (['price' => [0, 1000000000000], 'weight' => [1, 1000000], 'length' => [1, 100000],
      'width' => [1, 100000], 'height' => [1, 100000], 'lowStock' => [0, 1000000]] as $key => [$min, $max])
    {
      if (!is_int($input[$key] ?? null) || $input[$key] < $min || $input[$key] > $max)
      {
        TaxonomyInput::fail('Isian ' . $key . ' harus bilangan bulat ' . $min . '–' . $max . '.');
      }
      $values[$key] = $input[$key];
    }
    $values['salePrice'] = $input['salePrice'] ?? null;
    foreach (['saleStart', 'saleEnd'] as $key)
    {
      $value = $input[$key] ?? null;
      if ($value !== null && (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value)
        || ($date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'))) === false
        || $date->format('Y-m-d\TH:i:s\Z') !== $value))
      {
        TaxonomyInput::fail('Periode diskon harus berupa waktu UTC yang sah.');
      }
      $values[$key] = $value;
    }
    if ($values['salePrice'] !== null)
    {
      if (!is_int($values['salePrice']) || $values['salePrice'] < 0 || $values['salePrice'] >= $values['price']
        || !$values['saleStart'] || !$values['saleEnd'] || $values['saleStart'] >= $values['saleEnd'])
      {
        TaxonomyInput::fail('Harga diskon harus lebih kecil dari harga normal dan memiliki periode mulai–akhir yang benar.');
      }
    }
    elseif ($values['saleStart'] !== null || $values['saleEnd'] !== null)
    {
      TaxonomyInput::fail('Periode diskon memerlukan harga diskon.');
    }
    return $values;
  }

  private static function boolean(array $input, string $key): bool
  {
    if (!is_bool($input[$key] ?? null))
    {
      TaxonomyInput::fail('Penanda ' . $key . ' tidak valid.');
    }
    return $input[$key];
  }

  private static function choice(array $input, string $key, array $choices): string
  {
    if (!in_array($input[$key] ?? null, $choices, true))
    {
      TaxonomyInput::fail('Pilihan ' . $key . ' tidak valid.');
    }
    return $input[$key];
  }
}
