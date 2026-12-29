<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use PDO;

final class ProductCare
{
  public const ICONS = [
    'PENYIRAMAN' => 'water',
    'CAHAYA_MATAHARI' => 'sun',
    'KELEMBAPAN' => 'water',
    'MEDIA_DAN_PUPUK' => 'beginner',
    'RAMAH_HEWAN' => 'pets',
    'PERINGATAN_TOKSIK' => 'pets',
    'COCOK_PEMULA' => 'beginner',
    'TIPS_KESEGARAN_BUKET' => 'water',
    'INFO_UMUM' => 'beginner',
  ];

  public function __construct(private readonly PDO $connection)
  {
  }

  public static function normalize(mixed $input): array
  {
    $sections = [];
    foreach (ProductInput::list($input, 0, 12) as $index => $section)
    {
      TaxonomyInput::fields($section, ['title', 'text', 'icon', 'open']);
      $icon = $section['icon'] ?? null;
      $open = $section['open'] ?? ($index === 0);
      if (!is_string($icon) || !isset(self::ICONS[$icon]) || !is_bool($open))
      {
        TaxonomyInput::fail('Ikon atau keadaan buka panduan perawatan tidak valid.');
      }
      $sections[] = [
        'title' => TaxonomyInput::text($section, 'title', 1, 120),
        'text' => TaxonomyInput::text($section, 'text', 1, 10000),
        'icon' => $icon,
        'open' => $open,
      ];
    }
    return $sections;
  }

  public function read(int $id): array
  {
    $statement = $this->connection->prepare("SELECT judul_poin AS title, isi_penjelasan AS text,
      kode_ikon AS icon, terbuka_default AS openDefault FROM poin_informasi_produk
      WHERE produk_id = ? AND status_aktif = 'AKTIF' ORDER BY urutan_tampil, id");
    $statement->execute([$id]);
    return array_map(static fn (array $section): array => [
      'title' => $section['title'],
      'text' => $section['text'],
      'icon' => $section['icon'],
      'open' => (bool) $section['openDefault'],
    ], $statement->fetchAll(PDO::FETCH_ASSOC));
  }

  public function replace(int $id, array $sections): void
  {
    if ($sections === $this->read($id))
    {
      return;
    }
    $this->connection->prepare("DELETE FROM poin_informasi_produk WHERE produk_id = ? AND status_aktif = 'AKTIF'")
      ->execute([$id]);
    $insert = $this->connection->prepare('INSERT INTO poin_informasi_produk
      (produk_id, judul_poin, isi_penjelasan, kode_ikon, terbuka_default, urutan_tampil) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($sections as $index => $section)
    {
      $insert->execute([$id, $section['title'], $section['text'], $section['icon'], (int) $section['open'], $index + 1]);
    }
  }

  public static function isPhotoCreditTitle(string $title): bool
  {
    return preg_match('/^(?:kredit|sumber)\s+foto\b/i', trim($title)) === 1;
  }

  public function storefront(int $id, ?string $legacy): array
  {
    $sections = array_values(array_filter(
      $this->read($id),
      static fn (array $section): bool => !self::isPhotoCreditTitle((string) ($section['title'] ?? ''))
    ));
    if ($sections === [] && $legacy !== null && trim($legacy) !== '')
    {
      return [['title' => 'Perawatan dan penggunaan', 'text' => $legacy, 'icon' => 'sun', 'open' => true]];
    }
    return array_map(static fn (array $section): array => [
      ...$section, 'icon' => self::ICONS[$section['icon']] ?? 'beginner',
    ], $sections);
  }
}
