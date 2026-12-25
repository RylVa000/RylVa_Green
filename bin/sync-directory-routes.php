<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Http\Controllers\PublicStore\SeoDiscoveryController;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\SeoUrlRouter;

/**
 * Mengelola direktori rute bersih (/akun/index.php, /katalog/index.php, /staf/pesanan/index.php, ...)
 * agar URL ramah SEO bekerja langsung di Nginx shared hosting dengan try_files $uri $uri/ =404
 * tanpa memerlukan akses root ke /etc/nginx.
 *
 * Penggunaan:
 *   php bin/sync-directory-routes.php --install <webRoot>
 *   php bin/sync-directory-routes.php --remove  <webRoot>
 */
if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}

if ($argc < 3 || !in_array($argv[1], ['--install', '--remove'], true))
{
  fwrite(STDERR, "Gunakan: php bin/sync-directory-routes.php --install|--remove <webRoot>\n");
  exit(1);
}

$action = $argv[1];
$webRoot = realpath($argv[2]);
if ($webRoot === false || !is_dir($webRoot) || !is_file($webRoot . '/index.php'))
{
  fwrite(STDERR, "Web root tidak valid atau tidak memuat index.php.\n");
  exit(1);
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
if (is_file($root . '/config/.env'))
{
  AppConfig::boot($root . '/config/.env', preferFileForShipping: true);
}

$marker = '// RYLVA_DIRECTORY_ROUTE_STUB';
$config = SeoUrlRouter::config();
$routes = array_keys($config['pages'] ?? []);

// Urutkan dari jalur terdalam terlebih dahulu saat --remove agar rmdir bersih
if ($action === '--remove')
{
  usort($routes, static fn (string $a, string $b): int => substr_count($b, '/') <=> substr_count($a, '/'));
}

$created = 0;
$unchanged = 0;
$removed = 0;

foreach ($routes as $cleanPath)
{
  if ($cleanPath === '/' || str_starts_with($cleanPath, '/assets'))
  {
    continue;
  }
  $trimmed = trim($cleanPath, '/');
  if ($trimmed === '' || preg_match('/^[a-z0-9\/-]+$/D', $trimmed) !== 1)
  {
    continue;
  }
  $dirPath = $webRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $trimmed);
  $indexFile = $dirPath . DIRECTORY_SEPARATOR . 'index.php';
  $depth = substr_count($trimmed, '/') + 1;

  if ($action === '--install')
  {
    $stub = "<?php\ndeclare(strict_types=1);\n{$marker}\n\$webAssets = dirname(__DIR__, {$depth});\nrequire \$webAssets . '/index.php';\n";
    if (!is_dir($dirPath) && !mkdir($dirPath, 0755, true) && !is_dir($dirPath))
    {
      throw new RuntimeException('Gagal membuat direktori rute: ' . $trimmed);
    }
    if (is_file($indexFile))
    {
      $existing = (string) file_get_contents($indexFile);
      if ($existing === $stub)
      {
        $unchanged++;
        continue;
      }
      if (!str_contains($existing, $marker))
      {
        throw new RuntimeException('Berkas non-stub sudah ada pada ' . $trimmed . '/index.php.');
      }
    }
    $tmp = $indexFile . '.tmp.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $stub, LOCK_EX) === false || !chmod($tmp, 0644) || !rename($tmp, $indexFile))
    {
      @unlink($tmp);
      throw new RuntimeException('Gagal menulis stub rute: ' . $trimmed . '/index.php');
    }
    $created++;
  }
  else
  {
    if (is_file($indexFile))
    {
      $existing = (string) file_get_contents($indexFile);
      if (str_contains($existing, $marker))
      {
        unlink($indexFile);
        $removed++;
      }
    }
    if (is_dir($dirPath))
    {
      $entries = array_diff(scandir($dirPath) ?: [], ['.', '..']);
      if ($entries === [])
      {
        @rmdir($dirPath);
      }
    }
  }
}

// Sinkronkan robots.txt (staging menutup perayapan, produksi membuka katalog) & sitemap.xml produksi di web root
$robotsSynced = false;
$sitemapSynced = false;
if ($action === '--install')
{
  $isProduction = strtolower((string) AppConfig::get('APP_ENV', 'development')) === 'production';
  $seoController = SeoDiscoveryController::create();
  $robotsFile = $webRoot . DIRECTORY_SEPARATOR . 'robots.txt';
  $robotsBody = $seoController->robots(new Request('GET', '/robots.txt'))->body;
  if (!is_file($robotsFile) || (string) file_get_contents($robotsFile) !== $robotsBody)
  {
    $tmp = $robotsFile . '.tmp.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $robotsBody, LOCK_EX) !== false && chmod($tmp, 0644) && rename($tmp, $robotsFile))
    {
      $robotsSynced = true;
    }
    else
    {
      @unlink($tmp);
    }
  }

  $sitemapFile = $webRoot . DIRECTORY_SEPARATOR . 'sitemap.xml';
  if ($isProduction)
  {
    $sitemapXml = $seoController->buildSitemapData(SeoUrlRouter::configuredMode())['xml'];
    if (!is_file($sitemapFile) || (string) file_get_contents($sitemapFile) !== $sitemapXml)
    {
      $tmp = $sitemapFile . '.tmp.' . bin2hex(random_bytes(4));
      if (file_put_contents($tmp, $sitemapXml, LOCK_EX) !== false && chmod($tmp, 0644) && rename($tmp, $sitemapFile))
      {
        $sitemapSynced = true;
      }
      else
      {
        @unlink($tmp);
      }
    }
  }
  elseif (is_file($sitemapFile)
    && str_contains((string) file_get_contents($sitemapFile), SeoDiscoveryController::GENERATED_SITEMAP_MARKER))
  {
    @unlink($sitemapFile);
  }
}

echo json_encode([
  'action' => $action === '--install' ? 'install' : 'remove',
  'created' => $created,
  'unchanged' => $unchanged,
  'removed' => $removed,
  'robotsSynced' => $robotsSynced,
  'sitemapSynced' => $sitemapSynced,
], JSON_THROW_ON_ERROR) . PHP_EOL;
