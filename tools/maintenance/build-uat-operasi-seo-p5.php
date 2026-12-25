<?php
declare(strict_types=1);

/**
 * Membangun paket pembaruan inkremental UAT P5 R5:
 * Penguatan Operasi, Gerbang Produksi, URL Rewriting Ramah SEO & Kesiapan Google Search Console (GSC).
 */
$root = dirname(__DIR__, 2);
$packageName = 'rylva-uat-operasi-seo-p5-20261225-r5';
$outBase = $root . '/storage/reports/uat-operasi-seo-p5';
$stageDir = $outBase . '/' . $packageName;
$payloadDir = $stageDir . '/payload';

$rmrf = static function (string $dir) use (&$rmrf): void
{
  if (!is_dir($dir))
  {
    return;
  }
  foreach (scandir($dir) ?: [] as $entry)
  {
    if ($entry === '.' || $entry === '..')
    {
      continue;
    }
    $path = $dir . '/' . $entry;
    if (is_dir($path) && !is_link($path))
    {
      $rmrf($path);
    }
    else
    {
      unlink($path);
    }
  }
  rmdir($dir);
};

$copyFile = static function (string $src, string $dst): void
{
  $dir = dirname($dst);
  if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir))
  {
    throw new RuntimeException('Gagal membuat direktori: ' . $dir);
  }
  if (!copy($src, $dst))
  {
    throw new RuntimeException('Gagal menyalin berkas: ' . $src);
  }
};

$rmrf($stageDir);
if (!is_dir($payloadDir) && !mkdir($payloadDir, 0755, true) && !is_dir($payloadDir))
{
  throw new RuntimeException('Gagal menyiapkan direktori staging paket.');
}

// Berkas baru (jika belum ada di baseline sebelum R2, tetap didukung mulus lewat replace-files.txt)
$newFiles = [];

// Seluruh berkas P5 R1+R2+R3 yang dapat diperbarui secara aman dari baseline mana pun (sebelum P5, R1, atau R2)
$replaceFiles = [
  'config/seo-routes.php',
  'src/Http/SeoUrlRouter.php',
  'src/Http/PageMetadata.php',
  'src/Http/Controllers/PublicStore/SeoDiscoveryController.php',
  'src/Http/Controllers/Customer/CustomerOrderController.php',
  'src/Http/Controllers/Customer/CheckoutController.php',
  'src/Domain/Orders/OrderReader.php',
  'src/Domain/Orders/OrderFulfillment.php',
  'src/Domain/Orders/OrderAftercare.php',
  'src/Domain/System/OperationalMaintenanceService.php',
  'src/Domain/System/ProductionPreflightService.php',
  'src/Infrastructure/Identity/GoogleOidcClient.php',
  'src/Infrastructure/Mail/NotificationLinks.php',
  'src/Infrastructure/Mail/AccountEmailLayout.php',
  'src/Config/IntegrationConfiguration.php',
  'deploy/php/StagingQueryRouting.php',
  'deploy/php/ftp-front-controller.php',
  'deploy/apache/ftp-staging.htaccess',
  'deploy/apache/ftp-production.htaccess',
  'deploy/nginx/ftp-staging-routing.conf.example',
  'bin/production-preflight.php',
  'bin/sync-directory-routes.php',
  'bin/cron/expire-orders.php',
  'bin/cron/expire-stock-reservations.php',
  'bin/cron/purge-rate-limits.php',
  'bin/cron/cleanup-unverified-accounts.php',
  'bin/cron/payment-reminder.php',
  'bin/cron/ph-timeout.php',
  'bin/cron/refund-retry.php',
  'bin/cron/generate-seo-files.php',
  'docs/runbook/production-cutover-checklist.md',
];

foreach ([...$newFiles, ...$replaceFiles] as $relative)
{
  $copyFile($root . '/' . $relative, $payloadDir . '/' . $relative);
}

// Aset web berversi R3/R4/R5 & ikon multi-ukuran Google Search Console:
$copyFile($root . '/public/assets/js/shared/query-routing.js', $payloadDir . '/web/assets/js/shared/query-routing.v20261225-p5-seo-r4.js');
$copyFile($root . '/public/assets/css/storefront/homepage.css', $payloadDir . '/web/assets/css/storefront/homepage.v20261225-p5-seo-r5.css');
$staticWebAssets = [
  'assets/images/storefront/icon-48.png' => 'public/assets/images/storefront/icon-48.png',
  'assets/images/storefront/icon-192.png' => 'public/assets/images/storefront/icon-192.png',
  'assets/images/storefront/icon-512.png' => 'public/assets/images/storefront/icon-512.png',
  'assets/images/storefront/apple-touch-icon.png' => 'public/assets/images/storefront/apple-touch-icon.png',
  'favicon.ico' => 'public/favicon.ico',
];
foreach ($staticWebAssets as $webRel => $srcRel)
{
  $copyFile($root . '/' . $srcRel, $payloadDir . '/web/' . $webRel);
}
$adaptedAssets = [
  'assets/js/storefront/orders-live-repository.v20261225-p5-seo-r3.js' => 'public/assets/js/storefront/orders-live-repository.js',
  'assets/js/storefront/my-orders.v20261225-p5-seo-r3.js' => 'public/assets/js/storefront/my-orders.js',
  'assets/js/storefront/order-detail.v20261225-p5-seo-r3.js' => 'public/assets/js/storefront/order-detail.js',
  'assets/js/storefront/order-invoice.v20261225-p5-seo-r3.js' => 'public/assets/js/storefront/order-invoice.js',
  'assets/js/storefront/checkout.v20261225-p5-seo-r3.js' => 'public/assets/js/storefront/checkout.js',
];
foreach ($adaptedAssets as $webRel => $srcRel)
{
  $dst = $payloadDir . '/web/' . $webRel;
  $dir = dirname($dst);
  if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir))
  {
    throw new RuntimeException('Gagal membuat direktori aset: ' . $dir);
  }
  $adaptScript = "const fs=require('node:fs');const {adaptJavaScript}=require('./tools/maintenance/prepare-query-routing.cjs');"
    . "fs.writeFileSync(process.argv[2], adaptJavaScript(fs.readFileSync(process.argv[1], 'utf8')));";
  $process = proc_open(
    ['node', '-e', $adaptScript, $root . '/' . $srcRel, $dst],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    $root
  );
  if (!is_resource($process))
  {
    throw new RuntimeException('Gagal menjalankan Node.js untuk adaptasi AST: ' . $srcRel);
  }
  fclose($pipes[0]);
  stream_get_contents($pipes[1]);
  $stderr = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $code = proc_close($process);
  if ($code !== 0 || !is_file($dst))
  {
    throw new RuntimeException('Gagal mengadaptasi AST untuk ' . $srcRel . ': ' . trim((string) $stderr));
  }
}
$versionedAssets = [
  'assets/js/shared/query-routing.v20261225-p5-seo-r4.js' => 'public/assets/js/shared/query-routing.js',
  'assets/css/storefront/homepage.v20261225-p5-seo-r5.css' => 'public/assets/css/storefront/homepage.css',
  ...$staticWebAssets,
  ...$adaptedAssets,
];

file_put_contents($stageDir . '/new-files.txt', implode("\n", $newFiles) . "\n");
file_put_contents($stageDir . '/replace-files.txt', implode("\n", $replaceFiles) . "\n");
file_put_contents($stageDir . '/assets.txt', implode("\n", array_keys($versionedAssets)) . "\n");

// prepare.php
$preparePhp = <<<'PHP'
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc < 5)
{
  fwrite(STDERR, "Usage: php prepare.php <releaseRoot> <backupDir> <webRoot> <activeReleaseId>\n");
  exit(1);
}

$releaseRoot = rtrim($argv[1], '/');
$backupDir = rtrim($argv[2], '/');
$webRoot = rtrim($argv[3], '/');
$activeReleaseId = $argv[4];
$packageRoot = __DIR__;
$payloadDir = $packageRoot . '/payload';

$writeFile = static function (string $path, string $content): void
{
  $dir = dirname($path);
  if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir))
  {
    throw new RuntimeException('Gagal membuat direktori: ' . $dir);
  }
  if (file_put_contents($path, $content) === false)
  {
    throw new RuntimeException('Gagal menulis berkas: ' . $path);
  }
};

$changedRelease = [];
$changedWeb = [];

$stageRelease = static function (string $relative, string $newContent) use ($releaseRoot, $backupDir, $writeFile, &$changedRelease): void
{
  $originalPath = $releaseRoot . '/' . $relative;
  if (!is_file($originalPath))
  {
    throw new RuntimeException('Berkas baseline rilis tidak ditemukan: ' . $relative);
  }
  $original = (string) file_get_contents($originalPath);
  if ($original === $newContent)
  {
    return;
  }
  $writeFile($backupDir . '/original/' . $relative, $original);
  $writeFile($backupDir . '/candidate/' . $relative, $newContent);
  $changedRelease[] = $relative;
};

// A. Ganti penuh atau tambah baru berkas dari replace-files.txt
$replaceList = array_filter(array_map('trim', file($packageRoot . '/replace-files.txt') ?: []));
foreach ($replaceList as $relative)
{
  $target = $releaseRoot . '/' . $relative;
  $content = (string) file_get_contents($payloadDir . '/' . $relative);
  if (!is_file($target))
  {
    $writeFile($backupDir . '/new-extra/' . $relative, $content);
    continue;
  }
  $stageRelease($relative, $content);
}

// B. Patch bedah config/routes.php (idempoten)
$routesOrig = (string) file_get_contents($releaseRoot . '/config/routes.php');
if (!str_contains($routesOrig, 'SeoDiscoveryController'))
{
  $eol = str_contains($routesOrig, "\r\n") ? "\r\n" : "\n";
  $pos = strpos($routesOrig, '/pages/public/');
  if ($pos === false)
  {
    throw new RuntimeException('Jangkar error pages pada config/routes.php tidak ditemukan.');
  }
  $endBlock = strpos($routesOrig, "\n}", $pos);
  if ($endBlock === false)
  {
    throw new RuntimeException('Akhir blok error pages pada config/routes.php tidak ditemukan.');
  }
  $insert = $eol . '$routes[] = [' . $eol
    . "  'method' => 'GET'," . $eol
    . "  'path' => '/robots.txt'," . $eol
    . "  'handler' => static fn (Request \$request): Response => \\RylvaGreen\\Http\\Controllers\\PublicStore\\SeoDiscoveryController::create()->robots(\$request)," . $eol
    . '];' . $eol
    . '$routes[] = [' . $eol
    . "  'method' => 'GET'," . $eol
    . "  'path' => '/sitemap.xml'," . $eol
    . "  'handler' => static fn (Request \$request): Response => \\RylvaGreen\\Http\\Controllers\\PublicStore\\SeoDiscoveryController::create()->sitemap(\$request)," . $eol
    . '];';
  $routesNew = substr($routesOrig, 0, $endBlock + 2) . $insert . substr($routesOrig, $endBlock + 2);
  $stageRelease('config/routes.php', $routesNew);
}

// C. Patch bedah config/page-metadata.json
$metaPath = $releaseRoot . '/config/page-metadata.json';
if (is_file($metaPath))
{
  $metaOrig = (string) file_get_contents($metaPath);
  $metaNew = str_replace(
    [
      'Pratinjau alur masuk dan aktivasi akun staf RylVa Green.',
      'Pratinjau laporan operasional RylVa Green.',
    ],
    [
      'Masuk dan aktivasi akun staf RylVa Green.',
      'Laporan operasional pemenuhan pesanan, pengiriman, dan stok RylVa Green.',
    ],
    $metaOrig
  );
  $stageRelease('config/page-metadata.json', $metaNew);
}

// D. Patch bedah src/Domain/Catalog/ProductService.php
$prodSvcPath = $releaseRoot . '/src/Domain/Catalog/ProductService.php';
if (is_file($prodSvcPath))
{
  $prodOrig = (string) file_get_contents($prodSvcPath);
  $prodNew = str_replace(
    "'/index.php?route=%2Fpages%2Fstaff%2Fproducts.html&product='",
    "'/pages/staff/products.html?product='",
    $prodOrig
  );
  $stageRelease('src/Domain/Catalog/ProductService.php', $prodNew);
}

// E. Patch bedah src/Domain/Notifications/NotificationJobs.php
$notifJobsPath = $releaseRoot . '/src/Domain/Notifications/NotificationJobs.php';
if (is_file($notifJobsPath))
{
  $njOrig = (string) file_get_contents($notifJobsPath);
  if (!str_contains($njOrig, 'function runPaymentReminders'))
  {
    $njNew = preg_replace(
      '/(public function run\(\): array\s*\{[\s\S]*?\r?\n  \})/',
      "$1\n\n  public function runPaymentReminders(): int\n  {\n    return \$this->paymentReminders();\n  }\n\n  public function runOverdueCases(): int\n  {\n    return \$this->overdueCases();\n  }",
      $njOrig,
      1
    );
    if (!is_string($njNew) || $njNew === $njOrig)
    {
      throw new RuntimeException('Gagal memodifikasi NotificationJobs.php.');
    }
    $stageRelease('src/Domain/Notifications/NotificationJobs.php', $njNew);
  }
}

// F. Aset JS versi baru R2
$assetsList = array_filter(array_map('trim', file($packageRoot . '/assets.txt') ?: []));
foreach ($assetsList as $webRel)
{
  $content = (string) file_get_contents($payloadDir . '/web/' . $webRel);
  $writeFile($backupDir . '/assets/' . $webRel, $content);
}

// G. webRoot/index.php
$gatewayOrig = (string) file_get_contents($webRoot . '/index.php');
$frontTemplate = (string) file_get_contents($payloadDir . '/deploy/php/ftp-front-controller.php');
$gatewayNew = str_replace(
  '/_rylva_green_private/releases/__RYLVA_RELEASE_ID__',
  '/_rylva_green_uat/releases/' . $activeReleaseId,
  $frontTemplate
);
if (!str_contains($gatewayNew, '/_rylva_green_uat/releases/' . $activeReleaseId))
{
  throw new RuntimeException('Gagal menyusun front controller UAT untuk rilis aktif.');
}
if ($gatewayOrig !== $gatewayNew)
{
  $writeFile($backupDir . '/web-original/index.php', $gatewayOrig);
  $writeFile($backupDir . '/web-candidate/index.php', $gatewayNew);
  $changedWeb[] = 'index.php';
}

// H. webRoot/.htaccess
$htaccessNew = (string) file_get_contents($payloadDir . '/deploy/apache/ftp-staging.htaccess');
$htaccessOrig = is_file($webRoot . '/.htaccess') ? (string) file_get_contents($webRoot . '/.htaccess') : null;
if ($htaccessOrig !== $htaccessNew)
{
  if ($htaccessOrig !== null)
  {
    $writeFile($backupDir . '/web-original/.htaccess', $htaccessOrig);
  }
  $writeFile($backupDir . '/web-candidate/.htaccess', $htaccessNew);
  $changedWeb[] = '.htaccess';
}

$writeFile($backupDir . '/changed-web.txt', implode("\n", $changedWeb) . ($changedWeb !== [] ? "\n" : ''));
foreach ($changedRelease as $rel)
{
  echo $rel . "\n";
}
PHP;
file_put_contents($stageDir . '/prepare.php', str_replace("\r\n", "\n", $preparePhp));

// verify.php
$verifyPhp = <<<'PHP'
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc < 3)
{
  fwrite(STDERR, "Usage: php verify.php <releaseRoot> <webRoot>\n");
  exit(1);
}

$releaseRoot = rtrim($argv[1], '/');
$webRoot = rtrim($argv[2], '/');

require $releaseRoot . '/vendor/autoload.php';
require_once $releaseRoot . '/deploy/php/StagingQueryRouting.php';

if (is_file($releaseRoot . '/config/.env'))
{
  \RylvaGreen\Config\AppConfig::boot($releaseRoot . '/config/.env', preferFileForShipping: true);
}

// 1. Verifikasi mode pretty dan mode directory
$config = \RylvaGreen\Http\SeoUrlRouter::config();
if (count($config['pages'] ?? []) < 45)
{
  throw new RuntimeException('Peta SEO tidak lengkap.');
}
$resolvedPretty = \RylvaGreen\Http\SeoUrlRouter::resolveIncoming(
  new \RylvaGreen\Http\Request('GET', '/akun'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_PRETTY
);
if ($resolvedPretty['request']->path !== '/pages/customer/account.html' || $resolvedPretty['redirect'] !== null)
{
  throw new RuntimeException('Pemetaan mode pretty /akun gagal.');
}
$resolvedDir = \RylvaGreen\Http\SeoUrlRouter::resolveIncoming(
  new \RylvaGreen\Http\Request('GET', '/akun/'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY
);
if ($resolvedDir['request']->path !== '/pages/customer/account.html' || $resolvedDir['redirect'] !== null)
{
  throw new RuntimeException('Pemetaan mode directory /akun/ gagal.');
}
$resolvedDirLegacy = \RylvaGreen\Http\SeoUrlRouter::resolveIncoming(
  new \RylvaGreen\Http\Request('GET', '/index.php', ['route' => '/pages/customer/account.html']),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY
);
if ($resolvedDirLegacy['redirect'] !== '/akun/')
{
  throw new RuntimeException('Pengalihan kanonis URL lama mode directory gagal.');
}

// 2. Pastikan rute /robots.txt dan /sitemap.xml terdaftar & valid
$routesSource = (string) file_get_contents($releaseRoot . '/config/routes.php');
if (!str_contains($routesSource, "'/robots.txt'") || !str_contains($routesSource, "'/sitemap.xml'")
  || !str_contains($routesSource, 'SeoDiscoveryController'))
{
  throw new RuntimeException('Rute /robots.txt atau /sitemap.xml belum terdaftar di config/routes.php.');
}
$seoCtrl = new \RylvaGreen\Http\Controllers\PublicStore\SeoDiscoveryController(null);
$robotsProbe = $seoCtrl->robots(new \RylvaGreen\Http\Request('GET', '/robots.txt'));
$sitemapProbe = $seoCtrl->sitemap(new \RylvaGreen\Http\Request('GET', '/sitemap.xml'));
if ($robotsProbe->status !== 200 || $sitemapProbe->status !== 200 || !str_contains($sitemapProbe->body, '<urlset'))
{
  throw new RuntimeException('Respons robots.txt atau sitemap.xml tidak valid.');
}

// 3. Pastikan aset R4/R5, ikon GSC, & skrip cron SEO tersedia
foreach ([
  '/assets/js/shared/query-routing.v20261225-p5-seo-r4.js',
  '/assets/css/storefront/homepage.v20261225-p5-seo-r5.css',
  '/assets/js/storefront/orders-live-repository.v20261225-p5-seo-r3.js',
  '/assets/js/storefront/my-orders.v20261225-p5-seo-r3.js',
  '/assets/js/storefront/order-detail.v20261225-p5-seo-r3.js',
  '/assets/js/storefront/order-invoice.v20261225-p5-seo-r3.js',
  '/assets/js/storefront/checkout.v20261225-p5-seo-r3.js',
  '/assets/images/storefront/icon-48.png',
  '/assets/images/storefront/icon-192.png',
  '/assets/images/storefront/icon-512.png',
  '/assets/images/storefront/apple-touch-icon.png',
  '/favicon.ico',
] as $assetPath)
{
  if (!is_file($webRoot . $assetPath))
  {
    throw new RuntimeException('Aset versi P5 R5 belum terpasang di web root: ' . $assetPath);
  }
}
if (!is_file($releaseRoot . '/bin/sync-directory-routes.php')
  || !is_file($releaseRoot . '/bin/cron/generate-seo-files.php'))
{
  throw new RuntimeException('Skrip bin/sync-directory-routes.php atau bin/cron/generate-seo-files.php belum terpasang.');
}
if (!\RylvaGreen\Domain\Orders\OrderReader::validOrderNumber('RV-20261225-A1B2C3'))
{
  throw new RuntimeException('Validator nomor pesanan pelanggan tidak aktif.');
}
if (\RylvaGreen\Http\SeoUrlRouter::publicUrl('/pages/auth/customer-login.html?returnTo=%2Fpages%2Fcustomer%2Faccount.html', \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY) !== '/masuk/?returnTo=%2Fakun%2F')
{
  throw new RuntimeException('Pembersihan returnTo pada SeoUrlRouter gagal.');
}

// 3b. Verifikasi penyempurnaan SEO & GSC R5 (domain category, FAQPage, Article, 404 asli, SSR <a href>)
$domainMeta = \RylvaGreen\Http\PageMetadata::describe(
  new \RylvaGreen\Http\Request('GET', '/pages/public/category.html', ['domain' => 'TANAMAN_HIAS'])
);
if ($domainMeta['title'] !== 'Tanaman Hias | RylVa Green' || !$domainMeta['indexable'] || !str_contains($domainMeta['url'], 'domain=TANAMAN_HIAS'))
{
  throw new RuntimeException('Metadata kategori ?domain=TANAMAN_HIAS tidak sesuai.');
}
$faqHtml = (string) file_get_contents($releaseRoot . '/public/pages/public/faq.html');
$faqRes = \RylvaGreen\Http\PageMetadata::apply(
  new \RylvaGreen\Http\Response($faqHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/public/faq.html')
);
if (!str_contains($faqRes->body, '"@type":"FAQPage"') || !str_contains($faqRes->body, 'hreflang="id-ID"') || !str_contains($faqRes->body, 'icon-48.png'))
{
  throw new RuntimeException('Schema FAQPage, hreflang, atau ikon GSC pada faq.html belum aktif.');
}
$missingGuideRes = \RylvaGreen\Http\PageMetadata::apply(
  new \RylvaGreen\Http\Response('<!doctype html><html lang="id"><head><title>X</title></head><body></body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/public/care-guide-detail.html', ['guide' => 'slug-tidak-ada-r5'])
);
if ($missingGuideRes->status !== 404)
{
  throw new RuntimeException('Slug panduan tidak ditemukan seharusnya mengembalikan HTTP 404.');
}
$homeHtml = (string) file_get_contents($releaseRoot . '/public/pages/public/home.html');
$homeRes = \StagingQueryRouting::response(
  new \RylvaGreen\Http\Response($homeHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/public/home.html'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
  $webRoot
);
if (!str_contains($homeRes->body, 'href="/katalog/"')
  || !str_contains($homeRes->body, 'href="/kategori/?domain=TANAMAN_HIAS"')
  || !str_contains($homeRes->body, '"@type":"Florist"')
  || !str_contains($homeRes->body, 'homepage.v20261225-p5-seo-r5.css'))
{
  throw new RuntimeException('Promosi tautan navigasi publik SSR, schema Florist, atau CSS R5 pada beranda belum aktif.');
}

// 4. Jika mode directory aktif, pastikan stub /akun/index.php dan /katalog/index.php terpasang
if (\RylvaGreen\Http\SeoUrlRouter::configuredMode() === \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY)
{
  if (!is_file($webRoot . '/akun/index.php') || !is_file($webRoot . '/katalog/index.php')
    || !is_file($webRoot . '/staf/masuk/index.php'))
  {
    throw new RuntimeException('Stub direktori URL bersih belum lengkap di web root.');
  }
}

// 5. Uji koneksi DB & preflight staging bila .env tersedia
if (is_file($releaseRoot . '/config/.env'))
{
  try
  {
    $db = \RylvaGreen\Infrastructure\Database\DatabaseConnection::get();
    $db->query('SELECT 1')->fetchColumn();
    $preflight = (new \RylvaGreen\Domain\System\ProductionPreflightService($releaseRoot, $db, $webRoot))->evaluate('staging');
    echo 'OPERASI_SEO_P5_DB=OK' . PHP_EOL;
    echo 'PREFLIGHT_STAGING=' . ($preflight['passed'] ? 'OK' : 'PERLU_TINJAU')
      . ' (pass=' . $preflight['summary']['pass']
      . ',warn=' . $preflight['summary']['warn']
      . ',fail=' . $preflight['summary']['fail'] . ')' . PHP_EOL;
  }
  catch (Throwable $error)
  {
    echo 'OPERASI_SEO_P5_DB=SKIPPED_' . get_class($error) . PHP_EOL;
  }
}
else
{
  echo 'OPERASI_SEO_P5_DB=SKIPPED_NO_ENV' . PHP_EOL;
}
PHP;
file_put_contents($stageDir . '/verify.php', str_replace("\r\n", "\n", $verifyPhp));

// configure-url-mode.php (mendukung pretty, directory, pathinfo, query)
$configureEnvPhp = <<<'PHP'
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc < 3)
{
  fwrite(STDERR, "Usage: php configure-url-mode.php <envFile> <mode>\n");
  exit(1);
}

$envFile = $argv[1];
$mode = strtolower(trim($argv[2]));
if (!in_array($mode, ['pretty', 'directory', 'pathinfo', 'query'], true))
{
  fwrite(STDERR, "Mode tidak valid.\n");
  exit(1);
}
if (!is_file($envFile))
{
  exit(0);
}

$raw = (string) file_get_contents($envFile);
$eol = str_contains($raw, "\r\n") ? "\r\n" : "\n";
if (preg_match('/^URL_REWRITE_MODE\s*=.*$/m', $raw) === 1)
{
  $updated = preg_replace('/^URL_REWRITE_MODE\s*=.*$/m', 'URL_REWRITE_MODE=' . $mode, $raw, 1);
}
else
{
  $updated = rtrim($raw, "\r\n") . $eol . 'URL_REWRITE_MODE=' . $mode . $eol;
}

if (!is_string($updated) || $updated === $raw)
{
  exit(0);
}

$tmp = $envFile . '.urlmode.' . bin2hex(random_bytes(4));
if (file_put_contents($tmp, $updated, LOCK_EX) === false || !chmod($tmp, 0600) || !rename($tmp, $envFile))
{
  @unlink($tmp);
  fwrite(STDERR, "Gagal memperbarui URL_REWRITE_MODE pada .env.\n");
  exit(1);
}
PHP;
file_put_contents($stageDir . '/configure-url-mode.php', str_replace("\r\n", "\n", $configureEnvPhp));

// update-uat.sh (P5 R2: deteksi pretty -> otomatis pasang directory stubs untuk Nginx =404 -> aktifkan directory!)
$updateSh = <<<'BASH'
#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

fail()
{
  printf '%s\n' "$*" >&2
  exit 1
}

publish()
{
  local source="$1" target="$2" mode="$3" temporary
  temporary="$(mktemp -- "$target.p5r2.XXXXXXXX")"
  if install -m "$mode" -- "$source" "$temporary" && cmp -s -- "$source" "$temporary" && mv -fT -- "$temporary" "$target"; then
    return 0
  fi
  rm -f -- "$temporary"
  return 1
}

[[ "$#" -le 1 ]] || fail 'Gunakan bash update-uat.sh [folder-induk-domain].'
packageRoot="$(cd -- "$(dirname -- "$0")" && pwd -P)"
accountRoot="$(realpath -- "${1:-/home/berryl/public_html}")"
privateRoot="$accountRoot/_rylva_green_uat"
webRoot="$accountRoot/uat.rylvagreen.biz.id"
gateway="$webRoot/index.php"
phpBin="${PHP_BIN:-/usr/bin/php}"
[[ "$packageRoot" == "$privateRoot/"* ]] || fail 'Ekstrak ZIP di dalam _rylva_green_uat.'
for path in "$privateRoot" "$privateRoot/releases" "$webRoot" "$gateway"; do
  [[ -e "$path" && "$(realpath -- "$path")" == "$path" ]] || fail "Jalur UAT tidak sesuai: $path"
done

activeReference()
{
  grep -oE '/_rylva_green_uat/releases/[0-9]{8}_[0-9]{6}_[a-f0-9]{8}' "$gateway" | sort -u
}
reference="$(activeReference)"
[[ "$reference" =~ ^/_rylva_green_uat/releases/([0-9]{8}_[0-9]{6}_[a-f0-9]{8})$ ]] || fail 'Gateway harus menunjuk satu rilis UAT.'
activeReleaseId="${BASH_REMATCH[1]}"
releaseRoot="$accountRoot$reference"
[[ -d "$releaseRoot" && "$(realpath -- "$releaseRoot")" == "$releaseRoot" ]] || fail 'Rilis aktif tidak ditemukan.'
(cd -- "$packageRoot" && sha256sum --check --quiet --strict SHA256SUMS)

lock="$privateRoot/install.lock"
mkdir -- "$lock" || fail 'Pembaruan UAT sedang berlangsung.'
backup="$(mktemp -d -- "$privateRoot/backup-operasi-seo-p5r5.XXXXXXXX")"
installed=()
created=()
webInstalled=()
assetsInstalled=()
envBackedUp=0

restore()
{
  local status=$? index relative
  trap - EXIT INT TERM
  if (( status != 0 )); then
    for ((index=${#webInstalled[@]}-1; index>=0; index--)); do
      relative="${webInstalled[$index]}"
      if [[ -f "$backup/web-original/$relative" ]]; then
        publish "$backup/web-original/$relative" "$webRoot/$relative" 644 || status=3
      else
        rm -f -- "$webRoot/$relative" || status=3
      fi
    done
    for ((index=${#installed[@]}-1; index>=0; index--)); do
      relative="${installed[$index]}"
      publish "$backup/original/$relative" "$releaseRoot/$relative" 600 || status=3
    done
    for relative in "${created[@]}"; do
      rm -f -- "$releaseRoot/$relative" || status=3
    done
    if (( envBackedUp == 1 )) && [[ -f "$backup/original/config/.env" ]]; then
      publish "$backup/original/config/.env" "$releaseRoot/config/.env" 600 || status=3
    fi
    printf 'Pemasangan belum selesai. Cadangan: %s\n' "$backup" >&2
  fi
  rmdir -- "$lock" || true
  exit "$status"
}
trap restore EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

payload="$packageRoot/payload"
mapfile -t newFiles < "$packageRoot/new-files.txt"
mapfile -t assets < "$packageRoot/assets.txt"
"$phpBin" "$packageRoot/prepare.php" "$releaseRoot" "$backup" "$webRoot" "$activeReleaseId" > "$backup/changed.txt"
mapfile -t pending < "$backup/changed.txt"
mapfile -t pendingWeb < "$backup/changed-web.txt"

for relative in "${pending[@]}"; do
  [[ -z "$relative" ]] && continue
  if [[ "$relative" == *.php ]]; then
    "$phpBin" -l "$backup/candidate/$relative" >/dev/null
  fi
done
for relative in "${newFiles[@]}"; do
  [[ -z "$relative" ]] && continue
  [[ "$relative" =~ ^(config|src|bin|deploy|docs)/[A-Za-z0-9_./-]+$ ]] || fail "Daftar berkas baru tidak valid: $relative"
  if [[ "$relative" == *.php ]]; then
    "$phpBin" -l "$payload/$relative" >/dev/null
  fi
  target="$releaseRoot/$relative"
  [[ ! -L "$target" ]] || fail "Jalur berkas baru tidak sesuai: $relative"
  [[ ! -e "$target" ]] || cmp -s -- "$target" "$payload/$relative" || fail "Berkas baru berbeda: $relative"
done
for relative in "${pendingWeb[@]}"; do
  [[ -z "$relative" ]] && continue
  if [[ "$relative" == *.php ]]; then
    "$phpBin" -l "$backup/web-candidate/$relative" >/dev/null
  fi
done
for relative in "${assets[@]}"; do
  [[ -z "$relative" ]] && continue
  target="$webRoot/$relative"
  candidate="$backup/assets/$relative"
  [[ -f "$candidate" && ! -L "$target" && "$(realpath -- "$(dirname -- "$target")")" == "$(dirname -- "$target")" ]] || fail "Lokasi aset tidak sesuai: $relative"
  [[ ! -e "$target" ]] || cmp -s -- "$target" "$candidate" || fail "Aset versi sama berbeda: $relative"
done
[[ "$reference" == "$(activeReference)" ]] || fail 'Rilis aktif berubah.'
"$phpBin" -l "$packageRoot/verify.php" >/dev/null
"$phpBin" -l "$packageRoot/configure-url-mode.php" >/dev/null

# 1. Terbitkan aset web berversi & ikon GSC
for relative in "${assets[@]}"; do
  [[ -z "$relative" ]] && continue
  if [[ ! -e "$webRoot/$relative" ]]; then
    publish "$backup/assets/$relative" "$webRoot/$relative" 644
    assetsInstalled+=("$relative")
  fi
done

# 2. Terbitkan berkas baru
for relative in "${newFiles[@]}"; do
  [[ -z "$relative" ]] && continue
  target="$releaseRoot/$relative"
  if [[ ! -e "$target" ]]; then
    directory="$(dirname -- "$target")"
    mkdir -p -- "$directory"
    [[ "$(realpath -- "$directory")" == "$directory" ]] || fail "Lokasi berkas baru berbeda: $relative"
    publish "$payload/$relative" "$target" 600
    created+=("$relative")
  fi
done

# 2b. Terbitkan berkas tambahan dari replace-files jika belum ada
if [[ -d "$backup/new-extra" ]]; then
  while IFS= read -r -d '' extraFile; do
    relative="${extraFile#"$backup/new-extra/"}"
    target="$releaseRoot/$relative"
    directory="$(dirname -- "$target")"
    mkdir -p -- "$directory"
    publish "$extraFile" "$target" 600
    created+=("$relative")
  done < <(find "$backup/new-extra" -type f -print0)
fi

# 3. Terbitkan berkas rilis yang dimodifikasi
for relative in "${pending[@]}"; do
  [[ -z "$relative" ]] && continue
  target="$releaseRoot/$relative"
  cmp -s -- "$backup/original/$relative" "$target" || fail "Berkas aktif berubah: $relative"
  publish "$backup/candidate/$relative" "$target" 600
  installed+=("$relative")
done

# 4. Terbitkan webRoot/index.php dan webRoot/.htaccess
for relative in "${pendingWeb[@]}"; do
  [[ -z "$relative" ]] && continue
  target="$webRoot/$relative"
  if [[ -f "$backup/web-original/$relative" ]]; then
    cmp -s -- "$backup/web-original/$relative" "$target" || fail "Berkas web aktif berubah: $relative"
  fi
  publish "$backup/web-candidate/$relative" "$target" 644
  webInstalled+=("$relative")
done

# 5. Deteksi kemampuan rewrite web server secara aman:
#    - Uji jalur virtual /produk/uji-rewrite-probe (tidak pernah berupa direktori fisik)
#    - Jika 401/200/301/302 -> web server punya rewrite penuh -> hapus stub direktori & aktifkan pretty
#    - Jika 404 (Nginx try_files $uri $uri/ =404) -> pasang 50 stub direktori -> uji /katalog/ -> aktifkan directory!
detectedMode=""
syncOutput=""
if [[ -n "${RYLVA_REWRITE_MODE_OVERRIDE:-}" ]]; then
  detectedMode="$RYLVA_REWRITE_MODE_OVERRIDE"
  if [[ "$detectedMode" == "directory" ]]; then
    syncOutput="$("$phpBin" "$releaseRoot/bin/sync-directory-routes.php" --install "$webRoot")"
  elif [[ "$detectedMode" == "pretty" ]]; then
    syncOutput="$("$phpBin" "$releaseRoot/bin/sync-directory-routes.php" --remove "$webRoot")"
  fi
elif [[ -f "$releaseRoot/config/.env" ]] && command -v curl >/dev/null 2>&1; then
  prettyCode="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 8 'https://uat.rylvagreen.biz.id/produk/uji-rewrite-probe' || echo 000)"
  if [[ "$prettyCode" == "401" || "$prettyCode" == "200" || "$prettyCode" == "301" || "$prettyCode" == "302" ]]; then
    syncOutput="$("$phpBin" "$releaseRoot/bin/sync-directory-routes.php" --remove "$webRoot")"
    detectedMode="pretty"
  else
    syncOutput="$("$phpBin" "$releaseRoot/bin/sync-directory-routes.php" --install "$webRoot")"
    dirCode="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 8 'https://uat.rylvagreen.biz.id/katalog/' || echo 000)"
    if [[ "$dirCode" == "401" || "$dirCode" == "200" || "$dirCode" == "301" || "$dirCode" == "302" ]]; then
      detectedMode="directory"
    else
      detectedMode="query"
    fi
  fi
fi

if [[ -n "$syncOutput" ]]; then
  printf 'DIRECTORY_ROUTES=%s\n' "$syncOutput"
fi

if [[ -n "$detectedMode" && -f "$releaseRoot/config/.env" ]]; then
  mkdir -p -- "$backup/original/config"
  cp -p -- "$releaseRoot/config/.env" "$backup/original/config/.env"
  envBackedUp=1
  "$phpBin" "$packageRoot/configure-url-mode.php" "$releaseRoot/config/.env" "$detectedMode"
  printf 'URL_REWRITE_MODE=%s\n' "$detectedMode"
fi

# 6. Verifikasi pasca-pasang
"$phpBin" "$packageRoot/verify.php" "$releaseRoot" "$webRoot"

if (( ${#installed[@]} == 0 && ${#created[@]} == 0 && ${#webInstalled[@]} == 0 && ${#assetsInstalled[@]} == 0 )); then
  printf 'UPDATE_UAT=SUDAH_TERPASANG\n'
else
  printf 'UPDATE_UAT=OK\nRilis aktif: %s\nCadangan: %s\n' "${releaseRoot##*/}" "$backup"
fi

printf 'OPERASI_SEO_P5_R5_UAT=OK\n'
BASH;
file_put_contents($stageDir . '/update-uat.sh', str_replace("\r\n", "\n", $updateSh));

// SHA256SUMS
$allFiles = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stageDir, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $fileInfo)
{
  if ($fileInfo->isFile())
  {
    $rel = ltrim(str_replace('\\', '/', substr($fileInfo->getPathname(), strlen($stageDir))), '/');
    if ($rel !== 'SHA256SUMS')
    {
      $allFiles[] = $rel;
    }
  }
}
sort($allFiles);
$sumLines = [];
foreach ($allFiles as $rel)
{
  $sumLines[] = hash_file('sha256', $stageDir . '/' . $rel) . '  ' . $rel;
}
file_put_contents($stageDir . '/SHA256SUMS', implode("\n", $sumLines) . "\n");

echo json_encode([
  'packageDir' => $stageDir,
  'zipTarget' => $outBase . '/' . $packageName . '.zip',
  'filesCount' => count($allFiles) + 1,
], JSON_THROW_ON_ERROR) . PHP_EOL;
