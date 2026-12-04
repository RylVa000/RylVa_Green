<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use RylvaGreen\Http\HttpException;

final class CatalogImageProcessor
{
  public const MAX_BYTES = 5 * 1024 * 1024;
  public const INVALID_IMAGE = 2;

  public static function available(): bool
  {
    return self::hasGd() || self::runCli('--check', 2) === 0;
  }

  public static function hasGd(): bool
  {
    return function_exists('imagecreatefromstring') && function_exists('imagewebp')
      && function_exists('imagetypes') && defined('IMG_WEBP')
      && (imagetypes() & IMG_WEBP) !== 0;
  }

  public static function encodeWithGd(string $bytes, ?string $output = null): bool
  {
    $image = @imagecreatefromstring($bytes);
    if ($image === false)
    {
      TaxonomyInput::fail('Isi foto tidak dapat dibaca.');
    }
    return @imagewebp($image, $output, 88);
  }

  public static function writeWebp(string $bytes, string $path): bool
  {
    if (self::hasGd())
    {
      return self::encodeWithGd($bytes, $path);
    }

    $input = @tmpfile();
    if ($input === false)
    {
      return false;
    }
    try
    {
      if (fwrite($input, $bytes) !== strlen($bytes) || !rewind($input))
      {
        return false;
      }
      $status = self::runCli('--convert', 10, $input, $path);
    }
    finally
    {
      fclose($input);
    }

    if ($status === self::INVALID_IMAGE)
    {
      TaxonomyInput::fail('Isi foto tidak dapat dibaca.');
    }
    if ($status === null)
    {
      throw new HttpException(503, 'IMAGE_PROCESSOR_UNAVAILABLE',
        'Pemroses foto server tidak merespons. Coba unggah kembali.');
    }
    return $status === 0;
  }

  private static function runCli(string $mode, int $timeout, mixed $input = null, ?string $output = null): ?int
  {
    if (!function_exists('proc_open') || !function_exists('proc_get_status')
      || !function_exists('proc_terminate') || !function_exists('proc_close'))
    {
      return null;
    }

    $binary = PHP_OS_FAMILY === 'Windows' ? dirname(PHP_BINARY) . '/php.exe' : '/usr/bin/php8.5';
    $script = dirname(__DIR__, 3) . '/bin/catalog-image-process.php';
    $command = [
      $binary,
      '-d', 'memory_limit=192M',
      '-d', 'display_errors=0',
      '-d', 'log_errors=0',
      $script,
      $mode
    ];
    $descriptors = [
      $input ?? ['pipe', 'r'],
      $output === null ? ['pipe', 'w'] : ['file', $output, 'wb'],
      ['pipe', 'w']
    ];

    // File descriptors carry photo bytes. The child receives no request arguments or process environment.
    $process = @proc_open($command, $descriptors, $pipes, null, [], ['bypass_shell' => true]);
    if (!is_resource($process))
    {
      return null;
    }
    foreach ($pipes as $pipe)
    {
      fclose($pipe);
    }

    try
    {
      $deadline = hrtime(true) + $timeout * 1_000_000_000;
      do
      {
        $status = proc_get_status($process);
        if (!$status['running'])
        {
          return $status['exitcode'] >= 0 ? $status['exitcode'] : null;
        }
        usleep(10_000);
      }
      while (hrtime(true) < $deadline);

      proc_terminate($process, 9);
      return null;
    }
    finally
    {
      proc_close($process);
    }
  }
}
