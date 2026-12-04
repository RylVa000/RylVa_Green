<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use RylvaGreen\Http\HttpException;

final class TaxonomyInput
{
  public const DOMAINS = ['FLORIST_DAN_BUKET', 'POT_DAN_VAS', 'MEDIA_TANAM', 'TANAH_DAN_KOMPOS',
    'PUPUK_DAN_PERAWATAN', 'ALAT_BERKEBUN', 'BENIH_DAN_BIJI', 'TANAMAN_HIAS', 'PERLENGKAPAN_DEKORASI', 'PAKET_BERKEBUN'];
  public const TYPES = ['PILIHAN_TUNGGAL', 'PILIHAN_GANDA', 'ANGKA_DESIMAL', 'ANGKA_BULAT', 'TEKS_PENDEK', 'BOOLEAN'];
  public const CHOICES = ['PILIHAN_TUNGGAL', 'PILIHAN_GANDA'];

  public static function fail(string $message): never
  {
    throw new HttpException(422, 'VALIDATION_FAILED', $message);
  }

  public static function id(mixed $value): int
  {
    if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,14}$/D', (string) $value))
    {
      self::fail('ID definisi tidak valid.');
    }
    return (int) $value;
  }

  public static function text(array $input, string $key, int $min, int $max): string
  {
    $value = $input[$key] ?? '';
    if (!is_string($value) || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
      || mb_strlen(trim($value)) < $min || mb_strlen(trim($value)) > $max)
    {
      self::fail('Isian ' . $key . ' harus ' . $min . '–' . $max . ' karakter.');
    }
    return trim($value);
  }

  public static function fields(array $input, array $allowed): void
  {
    if (array_diff(array_keys($input), $allowed) !== [])
    {
      self::fail('Formulir mengandung bidang yang tidak dapat diubah.');
    }
  }

  public static function definition(string $kind, array $input, bool $option = false): array
  {
    $name = self::text($input, 'name', 2, 100);
    $code = self::text($input, 'code', 1, 50);
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $code))
    {
      self::fail('Kode hanya boleh berisi huruf, angka, tanda hubung dan garis bawah.');
    }
    if (!is_bool($input['active'] ?? null) || !is_int($input['position'] ?? null)
      || $input['position'] < 0 || $input['position'] > 9999)
    {
      self::fail('Status dan urutan 0–9999 harus diisi dengan benar.');
    }
    $values = ['name' => $name, 'code' => $code, 'position' => $input['position'], 'active' => $input['active']];
    if ($option)
    {
      return $values;
    }
    if ($kind === 'categories')
    {
      $slug = self::text($input, 'slug', 1, 120);
      if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)
        || !in_array($input['domain'] ?? null, self::DOMAINS, true))
      {
        self::fail('Slug atau kelompok kategori tidak valid.');
      }
      return [...$values, 'slug' => $slug, 'domain' => $input['domain'],
        'parent' => ($input['parent'] ?? '') === '' ? null : self::id($input['parent']),
        'description' => self::text($input, 'description', 0, 2000)];
    }
    if (!in_array($input['type'] ?? null, self::TYPES, true) || !is_bool($input['variant'] ?? null)
      || !is_bool($input['filterable'] ?? null))
    {
      self::fail('Tipe dan fungsi atribut tidak valid.');
    }
    if ($input['variant'] && $input['type'] !== 'PILIHAN_TUNGGAL')
    {
      self::fail('Pembeda varian memerlukan tipe Pilihan tunggal sesuai skema varian.');
    }
    return [...$values, 'type' => $input['type'], 'variant' => $input['variant'],
      'filterable' => $input['filterable'], 'unit' => self::text($input, 'unit', 0, 30)];
  }
}
