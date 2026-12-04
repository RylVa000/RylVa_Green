<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

final class ProductSku
{
  public const MAX_LENGTH = 64;

  public static function prefix(int $productId, string $category, string $productName, string $shortName = ''): string
  {
    $number = 'P' . str_pad((string) $productId, 3, '0', STR_PAD_LEFT);
    $categoryCode = implode('', self::words($category));
    $nameCode = implode('', self::words($shortName));
    if ($nameCode === '')
    {
      $words = self::words($productName);
      $nameWords = array_filter($words, static fn (string $word): bool => (bool) preg_match('/^[A-Z][A-Z0-9]+$/D', $word));
      $nameCode = $nameWords !== [] ? end($nameWords) : ($words[0] ?? 'PRD');
    }

    return implode('-', [
      $number,
      $categoryCode === '' ? 'KAT' : substr($categoryCode, 0, 12),
      substr($nameCode, 0, 16)
    ]);
  }

  public static function base(string $prefix, string $variantName, string $suffix): string
  {
    // The combination editor writes labels such as "Ukuran: 50 ml, Warna: Putih".
    $variantValues = array_map(static function (string $part): string
    {
      $labelAndValue = explode(':', $part, 2);
      return $labelAndValue[1] ?? $labelAndValue[0];
    }, explode(',', $variantName));
    $variantCode = substr(implode('', self::words(implode(' ', $variantValues))), 0, 16);
    if ($variantCode === '' && $variantName !== '')
    {
      $variantCode = 'VAR';
    }
    $suffixCode = substr(implode('', self::words($suffix)), 0, 8);
    return implode('-', array_filter([$prefix, $variantCode, $suffixCode], static fn (string $part): bool => $part !== ''));
  }

  public static function candidate(string $base, int $attempt): string
  {
    $suffix = $attempt === 1 ? '' : '-' . $attempt;
    return rtrim(substr($base, 0, self::MAX_LENGTH - strlen($suffix)), '-') . $suffix;
  }

  private static function words(string $value): array
  {
    if (function_exists('iconv'))
    {
      $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT', $value);
      if ($ascii !== false)
      {
        $value = $ascii;
      }
    }
    return preg_split('/[^A-Z0-9]+/', strtoupper($value), -1, PREG_SPLIT_NO_EMPTY);
  }
}
