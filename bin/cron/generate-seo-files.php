<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Http\Controllers\PublicStore\SeoDiscoveryController;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\SeoUrlRouter;

/**
 * Cron/CLI generator berkas SEO fisik (robots.txt & sitemap.xml) ke web root.
 *
 * Berguna agar Google Search Console dapat langsung membaca /robots.txt dan /sitemap.xml
 * pada hosting Nginx dengan try_files $uri $uri/ =404 tanpa menunggu perubahan vhost admin.
 *
 * Penggunaan:
 *   php bin/cron/generate-seo-files.php --web-root=/home/berryl/public_html/rylvagreen.biz.id
 *   php bin/cron/generate-seo-files.php --web-root=/path/to/web --dry-run
 *   php bin/cron/generate-seo-files.php --web-root=/path/to/web --force-sitemap
 */
if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$webRootArg = $root . '/public';
$envArg = $root . '/config/.env';
$dryRun = false;
$forceSitemap = false;

foreach (array_slice($argv, 1) as $arg)
{
  if (str_starts_with($arg, '--web-root='))
  {
    $webRootArg = substr($arg, strlen('--web-root='));
  }
  elseif (str_starts_with($arg, '--env='))
  {
    $envArg = substr($arg, strlen('--env='));
  }
  elseif ($arg === '--dry-run')
  {
    $dryRun = true;
  }
  elseif ($arg === '--force-sitemap')
  {
    $forceSitemap = true;
  }
}

if ($envArg !== '' && is_file($envArg) && is_readable($envArg))
{
  AppConfig::boot($envArg, preferFileForShipping: true);
}

$webRoot = realpath($webRootArg);
if ($webRoot === false || !is_dir($webRoot))
{
  fwrite(STDERR, "Direktori web root tidak ditemukan: {$webRootArg}\n");
  exit(1);
}

$atomicWrite = static function (string $target, string $content): bool
{
  if (is_file($target) && (string) file_get_contents($target) === $content)
  {
    return false;
  }
  $tmp = $target . '.tmp.' . bin2hex(random_bytes(4));
  if (file_put_contents($tmp, $content, LOCK_EX) === false || !chmod($tmp, 0644))
  {
    @unlink($tmp);
    throw new RuntimeException('Gagal menulis berkas sementara SEO: ' . basename($target));
  }
  if (!@rename($tmp, $target))
  {
    if (PHP_OS_FAMILY === 'Windows' && is_file($target) && @unlink($target) && @rename($tmp, $target))
    {
      return true;
    }
    @unlink($tmp);
    throw new RuntimeException('Gagal menulis berkas SEO secara atomik: ' . basename($target));
  }
  return true;
};

$env = strtolower((string) AppConfig::get('APP_ENV', 'development'));
$isProduction = $env === 'production';
$mode = SeoUrlRouter::configuredMode();
$controller = SeoDiscoveryController::create();

$robotsResponse = $controller->robots(new Request('GET', '/robots.txt'));
$sitemapData = $controller->buildSitemapData($mode);

$robotsPath = $webRoot . DIRECTORY_SEPARATOR . 'robots.txt';
$sitemapPath = $webRoot . DIRECTORY_SEPARATOR . 'sitemap.xml';

$robotsWritten = false;
$sitemapWritten = false;
$sitemapRemoved = false;

if (!$dryRun)
{
  $robotsWritten = $atomicWrite($robotsPath, $robotsResponse->body);

  if ($isProduction || $forceSitemap)
  {
    $sitemapWritten = $atomicWrite($sitemapPath, $sitemapData['xml']);
  }
  elseif (is_file($sitemapPath))
  {
    $existingSitemap = (string) file_get_contents($sitemapPath);
    if (str_contains($existingSitemap, SeoDiscoveryController::GENERATED_SITEMAP_MARKER))
    {
      unlink($sitemapPath);
      $sitemapRemoved = true;
    }
  }
}

echo json_encode([
  'environment' => $env,
  'mode' => $mode,
  'dryRun' => $dryRun,
  'robotsUpdated' => $robotsWritten,
  'sitemapPublished' => $isProduction || $forceSitemap,
  'sitemapUpdated' => $sitemapWritten,
  'sitemapRemoved' => $sitemapRemoved,
  'urlCount' => $sitemapData['urlCount'],
  'imageCount' => $sitemapData['imageCount'],
], JSON_THROW_ON_ERROR) . PHP_EOL;
