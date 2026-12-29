<?php
declare(strict_types=1);

/**
 * Membangun paket pembaruan inkremental gabungan UAT:
 * - P5 R5: SEO, URL Rewriting, robots.txt/sitemap.xml generator, multi-size favicon/GSC icons, Production Preflight
 * - Produk Edisi Terbatas (periode_mulai_tayang, periode_akhir_tayang, label_promosi + BR-36) & Paket/Kit
 * - Kartu Promo Beranda Dinamis (migrasi 0014_homepage_offers.sql, 6 tema warna terkurasi, live preview Admin)
 * - Perapian Beranda & Footer (hapus underline Koleksi Kategori RylVa, klik foto kategori/produk, Kontak RylVa teks biasa)
 * - Importer CLI opsional & idempoten katalog Buket Kustom lengkap (bin/import-bouquet-catalog-preset.php)
 */

$root = dirname(__DIR__, 2);
$packageName = 'rylva-uat-katalog-promo-seo-20261229-r3';
$outBase = $root . '/storage/reports/uat-katalog-promo-seo';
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

// Seluruh berkas rilis (gabungan P5 R5 + Produk Terbatas + Kartu Promo Beranda + Warna Kustom + Revisi R2)
$replaceFiles = [
  'database/migrations/0014_homepage_offers.sql',
  'database/migrations/0015_homepage_offers_custom_color.sql',
  'config/seo-routes.php',
  'src/Http/SeoUrlRouter.php',
  'src/Http/PageMetadata.php',
  'src/Http/Controllers/PublicStore/SeoDiscoveryController.php',
  'src/Http/Controllers/PublicStore/HomepageOfferController.php',
  'src/Http/Controllers/Staff/ProductAdminController.php',
  'src/Http/Controllers/Customer/CustomerOrderController.php',
  'src/Http/Controllers/Customer/CheckoutController.php',
  'src/Domain/Catalog/ProductInput.php',
  'src/Domain/Catalog/ProductRepository.php',
  'src/Domain/Catalog/ProductService.php',
  'src/Domain/Catalog/ProductCare.php',
  'src/Domain/Catalog/StaffCatalogProjection.php',
  'src/Domain/Catalog/PublicCatalogRepository.php',
  'src/Domain/Catalog/CatalogMediaStorage.php',
  'src/Domain/Catalog/HomepageOfferService.php',
  'src/Domain/BouquetCustomization/Services/BouquetRecipes.php',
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
  'bin/import-bouquet-catalog-preset.php',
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

foreach ($replaceFiles as $relative)
{
  $copyFile($root . '/' . $relative, $payloadDir . '/' . $relative);
}

$assetTag = 'v20261229-katalog-promo-r3';

// Aset web statis (CSS berversi + gambar kategori Alat Berkebun + ikon GSC multi-ukuran + query-routing P5 R4)
$staticWebAssets = [
  'assets/js/shared/query-routing.v20261225-p5-seo-r4.js' => 'public/assets/js/shared/query-routing.js',
  'assets/css/storefront/homepage.' . $assetTag . '.css' => 'public/assets/css/storefront/homepage.css',
  'assets/css/storefront/public-catalog.' . $assetTag . '.css' => 'public/assets/css/storefront/public-catalog.css',
  'assets/css/storefront/storefront-shell.' . $assetTag . '.css' => 'public/assets/css/storefront/storefront-shell.css',
  'assets/css/storefront/product-detail.' . $assetTag . '.css' => 'public/assets/css/storefront/product-detail.css',
  'assets/css/staff/catalog/products-backend.' . $assetTag . '.css' => 'public/assets/css/staff/catalog/products-backend.css',
  'assets/images/homepage/category-tools.webp' => 'public/assets/images/homepage/category-tools.webp',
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

// Skrip JS storefront & staf yang perlu diadaptasi AST melalui prepare-query-routing.cjs
$adaptedAssets = [
  'assets/js/storefront/orders-live-repository.v20261225-p5-seo-r3.js' => 'public/assets/js/storefront/orders-live-repository.js',
  'assets/js/storefront/my-orders.v20261225-p5-seo-r3.js' => 'public/assets/js/storefront/my-orders.js',
  'assets/js/storefront/order-detail.v20261225-p5-seo-r3.js' => 'public/assets/js/storefront/order-detail.js',
  'assets/js/storefront/order-invoice.v20261225-p5-seo-r3.js' => 'public/assets/js/storefront/order-invoice.js',
  'assets/js/storefront/checkout.v20261225-p5-seo-r3.js' => 'public/assets/js/storefront/checkout.js',
  'assets/js/storefront/bouquet-customizer.' . $assetTag . '.js' => 'public/assets/js/storefront/bouquet-customizer.js',
  'assets/js/storefront/homepage.' . $assetTag . '.js' => 'public/assets/js/storefront/homepage.js',
  'assets/js/storefront/public-catalog-adapter.' . $assetTag . '.js' => 'public/assets/js/storefront/public-catalog-adapter.js',
  'assets/js/storefront/public-catalog.' . $assetTag . '.js' => 'public/assets/js/storefront/public-catalog.js',
  'assets/js/storefront/storefront-product-card.' . $assetTag . '.js' => 'public/assets/js/storefront/storefront-product-card.js',
  'assets/js/storefront/storefront-shell.' . $assetTag . '.js' => 'public/assets/js/storefront/storefront-shell.js',
  'assets/js/storefront/product-detail.' . $assetTag . '.js' => 'public/assets/js/storefront/product-detail.js',
  'assets/js/staff/catalog/products-entry.' . $assetTag . '.js' => 'public/assets/js/staff/catalog/products-entry.js',
  'assets/js/staff/catalog/products-catalog-view.' . $assetTag . '.js' => 'public/assets/js/staff/catalog/products-catalog-view.js',
  'assets/js/staff/catalog/products-live-editor.' . $assetTag . '.js' => 'public/assets/js/staff/catalog/products-live-editor.js',
  'assets/js/staff/catalog/products-editor.' . $assetTag . '.js' => 'public/assets/js/staff/catalog/products-editor.js',
  'assets/js/staff/catalog/products-offers-workspace.' . $assetTag . '.js' => 'public/assets/js/staff/catalog/products-offers-workspace.js',
  'assets/js/staff/catalog/products-backend.' . $assetTag . '.js' => 'public/assets/js/staff/catalog/products-backend.js',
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

$allAssets = array_keys([...$staticWebAssets, ...$adaptedAssets]);

file_put_contents($stageDir . '/replace-files.txt', implode("\n", $replaceFiles) . "\n");
file_put_contents($stageDir . '/assets.txt', implode("\n", $allAssets) . "\n");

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

$stageWeb = static function (string $relative, string $newContent) use ($webRoot, $backupDir, $writeFile, &$changedWeb): void
{
  $originalPath = $webRoot . '/' . $relative;
  $original = is_file($originalPath) ? (string) file_get_contents($originalPath) : null;
  if ($original === $newContent)
  {
    return;
  }
  if ($original !== null)
  {
    $writeFile($backupDir . '/web-original/' . $relative, $original);
  }
  $writeFile($backupDir . '/web-candidate/' . $relative, $newContent);
  $changedWeb[] = $relative;
};

// A. Ganti atau tambah berkas rilis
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

// B. Patch bedah config/routes.php secara idempoten (robots.txt, sitemap.xml, dan /api/home-offers)
$routesPath = $releaseRoot . '/config/routes.php';
$routesOrig = (string) file_get_contents($routesPath);
$routesNew = $routesOrig;
$eol = str_contains($routesOrig, "\r\n") ? "\r\n" : "\n";

if (!str_contains($routesNew, "'/robots.txt'"))
{
  $seoBlock = implode($eol, [
    "\$routes[] = [",
    "  'method' => 'GET',",
    "  'path' => '/robots.txt',",
    "  'handler' => static fn (Request \$request): Response => \\RylvaGreen\\Http\\Controllers\\PublicStore\\SeoDiscoveryController::create()->robots(\$request),",
    "];",
    "\$routes[] = [",
    "  'method' => 'GET',",
    "  'path' => '/sitemap.xml',",
    "  'handler' => static fn (Request \$request): Response => \\RylvaGreen\\Http\\Controllers\\PublicStore\\SeoDiscoveryController::create()->sitemap(\$request),",
    "];",
  ]);
  $replaced = preg_replace(
    "~(if\s*\(\s*in_array\s*\(\s*AppConfig::get\('APP_ENV'\))~",
    $seoBlock . $eol . '$1',
    $routesNew,
    1
  );
  if (!is_string($replaced) || $replaced === $routesNew)
  {
    throw new RuntimeException('Jangkar APP_ENV pada config/routes.php tidak ditemukan.');
  }
  $routesNew = $replaced;
}

if (!str_contains($routesNew, "'/api/home-offers'"))
{
  $offerBlock = implode($eol, [
    "  foreach ([",
    "    ['GET', '/api/home-offers', 'public'],",
    "    ['GET', '/api/staff/home-offers', 'staff-read'],",
    "    ['POST', '/api/staff/home-offers/save', 'staff-save'],",
    "    ['POST', '/api/staff/home-offers/delete', 'staff-delete'],",
    "  ] as [\$method, \$path, \$action])",
    "  {",
    "    \$routes[] = ['method' => \$method, 'path' => \$path,",
    "      'handler' => static fn (Request \$request): Response =>",
    "        \\RylvaGreen\\Http\\Controllers\\PublicStore\\HomepageOfferController::create()->handle(\$request, \$action)];",
    "  }",
  ]);
  $replaced = preg_replace(
    "~([^\r\n]*'/api/catalog/product'[^\r\n]*\r?\n[^\r\n]*ProductDetailController\(\)\];)~",
    '$1' . $eol . $offerBlock,
    $routesNew,
    1
  );
  if (!is_string($replaced) || $replaced === $routesNew)
  {
    throw new RuntimeException('Jangkar /api/catalog/product pada config/routes.php tidak ditemukan.');
  }
  $routesNew = $replaced;
}

if ($routesNew !== $routesOrig)
{
  $stageRelease('config/routes.php', $routesNew);
}

// C. Patch bedah src/Domain/Notifications/NotificationJobs.php secara idempoten (dukungan cron P5)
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

// D. Perbarui webRoot/index.php (front controller UAT mendukung pretty, directory, pathinfo, query)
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
if ($gatewayNew !== $gatewayOrig)
{
  $stageWeb('index.php', $gatewayNew);
}

// E. Pastikan .htaccess staging mendukung rewrite bila dijalankan di Apache
$htaccessTemplate = (string) file_get_contents($payloadDir . '/deploy/apache/ftp-staging.htaccess');
$htaccessPath = $webRoot . '/.htaccess';
$htaccessOrig = is_file($htaccessPath) ? (string) file_get_contents($htaccessPath) : '';
if ($htaccessOrig !== '' && !str_contains($htaccessOrig, 'RylVa Green SEO URL Rewriting'))
{
  $stageWeb('.htaccess', rtrim($htaccessOrig) . "\n\n" . $htaccessTemplate);
}

// F. Pastikan robots.txt staging aman (Disallow: /)
$robotsPath = $webRoot . '/robots.txt';
if (!is_file($robotsPath))
{
  $stageWeb('robots.txt', "User-agent: *\nDisallow: /\n");
}

// G. Siapkan seluruh aset web berversi & ikon GSC
$assetsList = array_filter(array_map('trim', file($packageRoot . '/assets.txt') ?: []));
foreach ($assetsList as $webRel)
{
  $content = (string) file_get_contents($payloadDir . '/web/' . $webRel);
  $writeFile($backupDir . '/assets/' . $webRel, $content);
}

file_put_contents($backupDir . '/changed-web.txt', implode("\n", $changedWeb) . ($changedWeb !== [] ? "\n" : ''));
foreach ($changedRelease as $rel)
{
  echo $rel . "\n";
}
PHP;
file_put_contents($stageDir . '/prepare.php', str_replace("\r\n", "\n", $preparePhp));

// apply-migration.php
$applyMigrationPhp = <<<'PHP'
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc < 2)
{
  fwrite(STDERR, "Usage: php apply-migration.php <releaseRoot>\n");
  exit(1);
}

$releaseRoot = rtrim($argv[1], '/');
$envPath = $releaseRoot . '/config/.env';
if (!is_file($envPath))
{
  echo "MIGRATION_0014=SKIPPED_NO_ENV\n";
  exit(0);
}

require $releaseRoot . '/vendor/autoload.php';
\RylvaGreen\Config\AppConfig::boot($envPath);
$db = \RylvaGreen\Infrastructure\Database\DatabaseConnection::get();

$exists = (bool) $db->query(
  "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_kartu_beranda' LIMIT 1"
)->fetchColumn();

if ($exists)
{
  echo "MIGRATION_0014=ALREADY_APPLIED\n";
}
else
{
  $sqlPath = $releaseRoot . '/database/migrations/0014_homepage_offers.sql';
  if (!is_file($sqlPath))
  {
    throw new RuntimeException('Berkas migrasi 0014_homepage_offers.sql tidak ditemukan.');
  }
  $db->exec((string) file_get_contents($sqlPath));
  $verified = (bool) $db->query(
    "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_kartu_beranda' LIMIT 1"
  )->fetchColumn();
  if (!$verified)
  {
    throw new RuntimeException('Tabel promo_kartu_beranda gagal dibuat.');
  }
  echo "MIGRATION_0014=APPLIED\n";
}

$customColExists = (bool) $db->query(
  "SELECT 1 FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_kartu_beranda' AND COLUMN_NAME = 'warna_latar_hex' LIMIT 1"
)->fetchColumn();

if ($customColExists)
{
  echo "MIGRATION_0015=ALREADY_APPLIED\n";
}
else
{
  $sqlPath15 = $releaseRoot . '/database/migrations/0015_homepage_offers_custom_color.sql';
  if (!is_file($sqlPath15))
  {
    throw new RuntimeException('Berkas migrasi 0015_homepage_offers_custom_color.sql tidak ditemukan.');
  }
  $db->exec((string) file_get_contents($sqlPath15));
  $verified15 = (bool) $db->query(
    "SELECT 1 FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_kartu_beranda' AND COLUMN_NAME = 'warna_latar_hex' LIMIT 1"
  )->fetchColumn();
  if (!$verified15)
  {
    throw new RuntimeException('Kolom warna kustom pada promo_kartu_beranda gagal ditambahkan.');
  }
  echo "MIGRATION_0015=APPLIED\n";
}
PHP;
file_put_contents($stageDir . '/apply-migration.php', str_replace("\r\n", "\n", $applyMigrationPhp));

// configure-url-mode.php
$configureUrlModePhp = <<<'PHP'
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc < 3)
{
  fwrite(STDERR, "Usage: php configure-url-mode.php <envPath> <mode>\n");
  exit(1);
}

$envPath = $argv[1];
$mode = strtolower(trim($argv[2]));
if (!in_array($mode, ['pretty', 'directory', 'pathinfo', 'query'], true))
{
  fwrite(STDERR, "Mode URL tidak valid: $mode\n");
  exit(1);
}

$content = (string) file_get_contents($envPath);
$eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
if (preg_match('/^URL_REWRITE_MODE=/m', $content) === 1)
{
  $updated = preg_replace('/^URL_REWRITE_MODE=.*$/m', 'URL_REWRITE_MODE=' . $mode, $content, 1);
}
else
{
  $updated = rtrim($content, "\r\n") . $eol . 'URL_REWRITE_MODE=' . $mode . $eol;
}

if (!is_string($updated))
{
  throw new RuntimeException('Gagal memperbarui URL_REWRITE_MODE pada .env.');
}
if ($updated !== $content)
{
  $tmp = $envPath . '.urlmode.' . bin2hex(random_bytes(4));
  if (file_put_contents($tmp, $updated) === false)
  {
    throw new RuntimeException('Gagal menulis berkas sementara .env.');
  }
  chmod($tmp, 0600);
  if (!rename($tmp, $envPath))
  {
    @unlink($tmp);
    throw new RuntimeException('Gagal mengganti berkas .env.');
  }
}
PHP;
file_put_contents($stageDir . '/configure-url-mode.php', str_replace("\r\n", "\n", $configureUrlModePhp));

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

// 1. Verifikasi kelas & bidang baru Produk Terbatas + Kartu Promo Beranda
$fields = \RylvaGreen\Domain\Catalog\ProductInput::FIELDS;
foreach (['publishStart', 'publishEnd', 'promoLabel'] as $key)
{
  if (!isset($fields[$key]))
  {
    throw new RuntimeException('Bidang produk terbatas belum terdaftar: ' . $key);
  }
}
if (!class_exists(\RylvaGreen\Domain\Catalog\HomepageOfferService::class)
  || !class_exists(\RylvaGreen\Http\Controllers\PublicStore\HomepageOfferController::class)
  || !isset(\RylvaGreen\Domain\Catalog\HomepageOfferService::THEMES['custom']))
{
  throw new RuntimeException('Layanan atau tema warna kustom Kartu Promo Beranda belum tersedia.');
}
if (!\RylvaGreen\Domain\Catalog\ProductCare::isPhotoCreditTitle('Kredit foto')
  || \RylvaGreen\Domain\Catalog\ProductCare::isPhotoCreditTitle('Air & lokasi'))
{
  throw new RuntimeException('Filter penghapus Kredit foto pada ProductCare belum aktif.');
}

// 2. Verifikasi rute baru di config/routes.php
$routesSource = (string) file_get_contents($releaseRoot . '/config/routes.php');
foreach (["'/robots.txt'", "'/sitemap.xml'", "'/api/home-offers'", "'/api/staff/home-offers'", "'/api/staff/home-offers/save'", "'/api/staff/home-offers/delete'"] as $needle)
{
  if (!str_contains($routesSource, $needle))
  {
    throw new RuntimeException('Rute wajib belum terdaftar pada config/routes.php: ' . $needle);
  }
}

// 2b. Verifikasi gateway webRoot/index.php tetap menunjuk ke /_rylva_green_uat/releases/
$gatewayCheck = (string) file_get_contents($webRoot . '/index.php');
if (!str_contains($gatewayCheck, '/_rylva_green_uat/releases/') || str_contains($gatewayCheck, '/_rylva_green_private/'))
{
  throw new RuntimeException('Gateway webRoot/index.php tidak menunjuk ke rilis UAT yang benar.');
}

// 3. Verifikasi seluruh aset berversi, gambar kategori Alat Berkebun, dan ikon GSC
$tag = 'v20261229-katalog-promo-r3';
$expectedAssets = [
  '/assets/js/shared/query-routing.v20261225-p5-seo-r4.js',
  "/assets/css/storefront/homepage.{$tag}.css",
  "/assets/css/storefront/public-catalog.{$tag}.css",
  "/assets/css/storefront/storefront-shell.{$tag}.css",
  "/assets/css/storefront/product-detail.{$tag}.css",
  "/assets/css/staff/catalog/products-backend.{$tag}.css",
  "/assets/js/storefront/bouquet-customizer.{$tag}.js",
  "/assets/js/storefront/homepage.{$tag}.js",
  "/assets/js/storefront/public-catalog-adapter.{$tag}.js",
  "/assets/js/storefront/public-catalog.{$tag}.js",
  "/assets/js/storefront/storefront-product-card.{$tag}.js",
  "/assets/js/storefront/storefront-shell.{$tag}.js",
  "/assets/js/storefront/product-detail.{$tag}.js",
  "/assets/js/staff/catalog/products-entry.{$tag}.js",
  "/assets/js/staff/catalog/products-catalog-view.{$tag}.js",
  "/assets/js/staff/catalog/products-live-editor.{$tag}.js",
  "/assets/js/staff/catalog/products-editor.{$tag}.js",
  "/assets/js/staff/catalog/products-offers-workspace.{$tag}.js",
  "/assets/js/staff/catalog/products-backend.{$tag}.js",
  '/assets/images/homepage/category-tools.webp',
  '/assets/images/storefront/icon-48.png',
  '/assets/images/storefront/icon-192.png',
  '/assets/images/storefront/icon-512.png',
  '/assets/images/storefront/apple-touch-icon.png',
  '/favicon.ico',
];
foreach ($expectedAssets as $assetPath)
{
  if (!is_file($webRoot . $assetPath) || filesize($webRoot . $assetPath) === 0)
  {
    throw new RuntimeException('Aset web belum terpasang: ' . $assetPath);
  }
}

// 4. Verifikasi SSR HTML Beranda: CSS/JS berversi terpasang, Tanaman Hias & Alat Berkebun, footer Kontak RylVa plain text
$homeHtml = (string) file_get_contents($releaseRoot . '/public/pages/public/home.html');
$homeRes = \StagingQueryRouting::response(
  new \RylvaGreen\Http\Response($homeHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/public/home.html'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
  $webRoot
);
foreach ([
  "/assets/css/storefront/homepage.{$tag}.css",
  "/assets/css/storefront/public-catalog.{$tag}.css",
  "/assets/css/storefront/storefront-shell.{$tag}.css",
  "/assets/js/storefront/homepage.{$tag}.js",
  "/assets/js/storefront/public-catalog-adapter.{$tag}.js",
  "/assets/js/storefront/storefront-product-card.{$tag}.js",
  "/assets/js/storefront/storefront-shell.{$tag}.js",
  'data-home-collection="plants"',
  'data-home-collection="tools"',
  'Tanaman Hias',
  'Alat Berkebun',
  'category-tools.webp',
  '<div class="storefront-social-item">',
] as $needle)
{
  if (!str_contains($homeRes->body, $needle))
  {
    throw new RuntimeException('SSR Beranda tidak memuat keluaran wajib: ' . $needle);
  }
}
if (str_contains($homeRes->body, 'data-storefront-page="Facebook RylVa_Green"'))
{
  throw new RuntimeException('Kontak RylVa footer masih berupa tombol pada SSR live.');
}

// 4b. Verifikasi SSR Katalog memuat public-catalog.js & CSS berversi R2
$catalogHtml = (string) file_get_contents($releaseRoot . '/public/pages/public/catalog.html');
$catalogRes = \StagingQueryRouting::response(
  new \RylvaGreen\Http\Response($catalogHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/public/catalog.html'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
  $webRoot
);
foreach ([
  "/assets/js/storefront/public-catalog.{$tag}.js",
  "/assets/css/storefront/public-catalog.{$tag}.css",
] as $needle)
{
  if (!str_contains($catalogRes->body, $needle))
  {
    throw new RuntimeException('SSR Katalog belum memuat aset berversi R2: ' . $needle);
  }
}

// 5. Verifikasi SSR Admin Produk memuat products-entry & products-backend versi baru
$prodAdminHtml = (string) file_get_contents($releaseRoot . '/public/pages/staff/products.html');
$prodAdminRes = \StagingQueryRouting::response(
  new \RylvaGreen\Http\Response($prodAdminHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/staff/products.html'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
  $webRoot
);
foreach ([
  "/assets/js/staff/catalog/products-entry.{$tag}.js",
  "/assets/css/staff/catalog/products-backend.{$tag}.css",
] as $needle)
{
  if (!str_contains($prodAdminRes->body, $needle))
  {
    throw new RuntimeException('SSR Admin Produk belum memuat aset berversi: ' . $needle);
  }
}

// 6. Verifikasi DB & tabel promo_kartu_beranda bila .env tersedia
if (is_file($releaseRoot . '/config/.env'))
{
  $db = \RylvaGreen\Infrastructure\Database\DatabaseConnection::get();
  $exists = (bool) $db->query(
    "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_kartu_beranda' LIMIT 1"
  )->fetchColumn();
  if (!$exists)
  {
    throw new RuntimeException('Tabel promo_kartu_beranda tidak ditemukan di basis data.');
  }
  $customCol = (bool) $db->query(
    "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_kartu_beranda' AND COLUMN_NAME = 'warna_latar_hex' LIMIT 1"
  )->fetchColumn();
  if (!$customCol)
  {
    throw new RuntimeException('Kolom warna kustom (migrasi 0015) belum tersedia di promo_kartu_beranda.');
  }
  $media = new \RylvaGreen\Domain\Catalog\CatalogMediaStorage(
    \RylvaGreen\Domain\Catalog\CatalogMediaStorage::directory($releaseRoot),
    (string) \RylvaGreen\Config\AppConfig::get('SESSION_SECRET', 'verify')
  );
  $offers = (new \RylvaGreen\Domain\Catalog\HomepageOfferService($db, $media))->publicList();
  echo 'KATALOG_PROMO_DB=OK (active_offers=' . $offers['count'] . ')' . PHP_EOL;
}
else
{
  echo 'KATALOG_PROMO_DB=SKIPPED_NO_ENV' . PHP_EOL;
}
PHP;
file_put_contents($stageDir . '/verify.php', str_replace("\r\n", "\n", $verifyPhp));

// update-uat.sh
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
  temporary="$(mktemp -- "$target.kpromo.XXXXXXXX")"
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
for path in "$privateRoot" "$privateRoot/releases" "$webRoot" "$webRoot/assets" "$gateway"; do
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
backup="$(mktemp -d -- "$privateRoot/backup-katalog-promo-seo.XXXXXXXX")"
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
    for ((index=${#assetsInstalled[@]}-1; index>=0; index--)); do
      relative="${assetsInstalled[$index]}"
      rm -f -- "$webRoot/$relative" || status=3
    done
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
if [[ -d "$backup/new-extra" ]]; then
  while IFS= read -r -d '' extraFile; do
    if [[ "$extraFile" == *.php ]]; then
      "$phpBin" -l "$extraFile" >/dev/null
    fi
  done < <(find "$backup/new-extra" -type f -print0)
fi
for relative in "${pendingWeb[@]}"; do
  [[ -z "$relative" ]] && continue
  if [[ "$relative" == *.php ]]; then
    "$phpBin" -l "$backup/web-candidate/$relative" >/dev/null
  fi
done
for relative in "${assets[@]}"; do
  [[ -z "$relative" ]] && continue
  [[ "$relative" =~ ^(favicon\.ico|assets/(js|css|images)/[A-Za-z0-9_./-]+)$ ]] || fail "Jalur aset tidak valid: $relative"
  target="$webRoot/$relative"
  candidate="$backup/assets/$relative"
  [[ -f "$candidate" && ! -L "$target" ]] || fail "Kandidat aset tidak valid: $relative"
  if [[ -d "$(dirname -- "$target")" ]]; then
    [[ "$(realpath -- "$(dirname -- "$target")")" == "$(dirname -- "$target")" ]] || fail "Lokasi direktori aset tidak sesuai: $relative"
  fi
  [[ ! -e "$target" ]] || cmp -s -- "$target" "$candidate" || fail "Aset versi sama berbeda: $relative"
done
[[ "$reference" == "$(activeReference)" ]] || fail 'Rilis aktif berubah.'
"$phpBin" -l "$packageRoot/verify.php" >/dev/null
"$phpBin" -l "$packageRoot/apply-migration.php" >/dev/null
"$phpBin" -l "$packageRoot/configure-url-mode.php" >/dev/null

# 1. Terbitkan aset web berversi & ikon GSC
for relative in "${assets[@]}"; do
  [[ -z "$relative" ]] && continue
  target="$webRoot/$relative"
  if [[ ! -e "$target" ]]; then
    targetDir="$(dirname -- "$target")"
    if [[ ! -d "$targetDir" ]]; then
      install -d -m 755 -- "$targetDir"
    fi
    [[ "$(realpath -- "$targetDir")" == "$targetDir" ]] || fail "Lokasi aset berbeda setelah dibuat: $relative"
    publish "$backup/assets/$relative" "$target" 644
    assetsInstalled+=("$relative")
  fi
done

# 2. Terbitkan berkas rilis baru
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

# 4. Terbitkan berkas webRoot (index.php, .htaccess, robots.txt)
for relative in "${pendingWeb[@]}"; do
  [[ -z "$relative" ]] && continue
  target="$webRoot/$relative"
  if [[ -f "$backup/web-original/$relative" ]]; then
    cmp -s -- "$backup/web-original/$relative" "$target" || fail "Berkas web aktif berubah: $relative"
  fi
  publish "$backup/web-candidate/$relative" "$target" 644
  webInstalled+=("$relative")
done

# 5. Terapkan migrasi 0014_homepage_offers.sql secara idempoten
"$phpBin" "$packageRoot/apply-migration.php" "$releaseRoot"

# 6. Deteksi & sinkronisasi mode URL ramah SEO (pretty atau directory untuk Nginx)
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

# 7. Verifikasi pasca-pasang
"$phpBin" "$packageRoot/verify.php" "$releaseRoot" "$webRoot"

if (( ${#installed[@]} == 0 && ${#created[@]} == 0 && ${#webInstalled[@]} == 0 && ${#assetsInstalled[@]} == 0 )); then
  printf 'UPDATE_UAT=SUDAH_TERPASANG\n'
else
  printf 'UPDATE_UAT=OK\nRilis aktif: %s\nCadangan: %s\n' "${releaseRoot##*/}" "$backup"
fi

printf 'KATALOG_PROMO_SEO_UAT=OK\n'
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

// Kemas ZIP lengkap
$zipPath = $outBase . '/' . $packageName . '.zip';
if (is_file($zipPath))
{
  unlink($zipPath);
}
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true)
{
  throw new RuntimeException('Gagal membuka ZipArchive: ' . $zipPath);
}
foreach ([...$allFiles, 'SHA256SUMS'] as $rel)
{
  $zip->addFile($stageDir . '/' . $rel, $packageName . '/' . $rel);
}
$zip->close();

echo json_encode([
  'packageDir' => $stageDir,
  'zipPath' => $zipPath,
  'zipBytes' => filesize($zipPath),
  'zipSha256' => hash_file('sha256', $zipPath),
  'filesCount' => count($allFiles) + 1,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
