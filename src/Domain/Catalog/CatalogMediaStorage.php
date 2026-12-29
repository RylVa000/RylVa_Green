<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use RylvaGreen\Http\HttpException;

final class CatalogMediaStorage
{
  public function __construct(private readonly string $directory, private readonly string $secret)
  {
  }

  public static function directory(string $root): string
  {
    // Manual releases share durable media outside both the release and public root.
    return basename(dirname($root)) === 'releases'
      ? dirname($root, 2) . '/shared/catalog-media' : $root . '/storage/catalog-media';
  }

  public static function orderEvidenceDirectory(string $root): string
  {
    return dirname(self::directory($root)) . '/order-evidence';
  }

  public static function complaintEvidenceDirectory(string $root): string
  {
    return dirname(self::directory($root)) . '/complaint-evidence';
  }

  public function upload(string $bytes, int $actorId): array
  {
    if (!CatalogImageProcessor::available())
    {
      throw new HttpException(503, 'IMAGE_PROCESSOR_UNAVAILABLE', 'Pemroses gambar GD/WebP belum tersedia di server. Unggahan belum disimpan.');
    }
    if (strlen($bytes) === 0 || strlen($bytes) > CatalogImageProcessor::MAX_BYTES)
    {
      TaxonomyInput::fail('Foto harus berukuran maksimal 5 MB.');
    }
    $size = @getimagesizefromstring($bytes);
    if (!$size || !in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
      || $size[0] < 1 || $size[1] < 1 || $size[0] > 4000 || $size[1] > 4000)
    {
      TaxonomyInput::fail('Gunakan foto JPEG, PNG atau WebP yang sah, maksimal 4000 × 4000 piksel.');
    }
    $limit = trim(ini_get('memory_limit'));
    if ($limit !== '-1')
    {
      $unit = strtolower(substr($limit, -1));
      $maximum = (int) $limit * match ($unit)
      {
        'g' => 1024 ** 3,
        'm' => 1024 ** 2,
        'k' => 1024,
        default => 1
      };
      if ($size[0] * $size[1] * 8 + 16 * 1024 * 1024 > $maximum - memory_get_usage(true))
      {
        throw new HttpException(413, 'IMAGE_TOO_LARGE', 'Resolusi foto terlalu besar untuk diproses. Gunakan foto dengan resolusi lebih kecil.');
      }
    }
    if ((!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory))
      || !is_writable($this->directory))
    {
      throw new HttpException(503, 'MEDIA_UNAVAILABLE', 'Penyimpanan foto belum tersedia.');
    }
    $key = bin2hex(random_bytes(24)) . '.webp';
    $path = $this->path($key);
    try
    {
      if (!CatalogImageProcessor::writeWebp($bytes, $path))
      {
        throw new HttpException(503, 'MEDIA_UNAVAILABLE', 'Foto belum dapat disimpan.');
      }
      $storedBytes = is_file($path) ? filesize($path) : false;
      if (!$storedBytes || (@getimagesize($path)['mime'] ?? '') !== 'image/webp')
      {
        throw new HttpException(503, 'MEDIA_UNAVAILABLE', 'Berkas foto belum tersimpan dengan benar.');
      }
      if ($storedBytes > CatalogImageProcessor::MAX_BYTES)
      {
        TaxonomyInput::fail('Hasil pemrosesan foto melebihi 5 MB. Gunakan resolusi lebih kecil.');
      }
    }
    catch (\Throwable $error)
    {
      if (is_file($path))
      {
        @unlink($path);
      }
      throw $error;
    }
    $expiry = time() + 86400;
    return ['key' => $key, 'proof' => $expiry . '.' . $this->signature($key, $actorId, $expiry),
      'width' => $size[0], 'height' => $size[1], 'bytes' => $storedBytes];
  }

  public function verify(string $key, ?string $proof, int $actorId, bool $existing = false): array
  {
    $path = $this->path($key);
    if (!$existing)
    {
      $parts = explode('.', $proof ?? '');
      if (count($parts) !== 2 || !ctype_digit($parts[0]) || (int) $parts[0] < time()
        || !hash_equals($this->signature($key, $actorId, (int) $parts[0]), $parts[1]))
      {
        TaxonomyInput::fail('Foto tidak berasal dari unggahan Anda yang masih berlaku. Unggah kembali foto tersebut.');
      }
    }
    $size = is_file($path) ? @getimagesize($path) : false;
    if (!$size || $size['mime'] !== 'image/webp')
    {
      TaxonomyInput::fail('Berkas foto tidak tersedia. Unggah kembali.');
    }
    return ['width' => $size[0], 'height' => $size[1], 'bytes' => filesize($path)];
  }

  public function bytes(string $key): string
  {
    $path = $this->path($key);
    if (!is_file($path))
    {
      throw new HttpException(404, 'IMAGE_NOT_FOUND', 'Foto tidak tersedia.');
    }
    return file_get_contents($path);
  }

  public function prune(\PDO $connection): array
  {
    $extra = [];
    try
    {
      $hasOffers = (bool) $connection->query(
        "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_kartu_beranda' LIMIT 1"
      )->fetchColumn();
      if ($hasOffers)
      {
        $extra[] = ['table' => 'promo_kartu_beranda', 'column' => 'kunci_gambar_kustom'];
      }
    }
    catch (\Throwable)
    {
      // Abaikan bila tabel promo belum dimigrasi.
    }
    return $this->pruneUnreferenced($connection, 'gambar_produk', $extra);
  }

  public function pruneComplaints(\PDO $connection): array
  {
    return $this->pruneUnreferenced($connection, 'foto_komplain');
  }

  private function pruneUnreferenced(\PDO $connection, string $table, array $extraTables = []): array
  {
    $checked = 0;
    $removed = 0;
    if (!is_dir($this->directory))
    {
      return ['checked' => 0, 'removed' => 0];
    }
    $read = $connection->prepare("SELECT id FROM $table WHERE kunci_penyimpanan_berkas = ? LIMIT 1");
    $extraReads = [];
    foreach ($extraTables as $ref)
    {
      $extraReads[] = $connection->prepare('SELECT id FROM ' . $ref['table'] . ' WHERE ' . $ref['column'] . ' = ? LIMIT 1');
    }
    foreach (new \DirectoryIterator($this->directory) as $file)
    {
      if ($removed >= 500)
      {
        break;
      }
      $key = $file->getFilename();
      if (!$file->isFile() || $file->isLink() || !preg_match('/^[a-f0-9]{48}\.webp$/D', $key))
      {
        continue;
      }
      $checked++;
      // Proofs expire after 24 hours. The extra day excludes in-flight uploads.
      if ($file->getMTime() >= time() - 2 * 86400)
      {
        continue;
      }
      $read->execute([$key]);
      $referenced = $read->fetchColumn() !== false;
      if (!$referenced)
      {
        foreach ($extraReads as $extraRead)
        {
          $extraRead->execute([$key]);
          if ($extraRead->fetchColumn() !== false)
          {
            $referenced = true;
            break;
          }
        }
      }
      if (!$referenced && unlink($this->path($key)))
      {
        $removed++;
      }
    }
    return ['checked' => $checked, 'removed' => $removed];
  }

  private function path(string $key): string
  {
    if (!preg_match('/^[a-f0-9]{48}\.webp$/D', $key))
    {
      TaxonomyInput::fail('Kunci foto tidak valid.');
    }
    return $this->directory . '/' . $key;
  }

  private function signature(string $key, int $actorId, int $expiry): string
  {
    return hash_hmac('sha256', $key . ':' . $actorId . ':' . $expiry, $this->secret);
  }
}
