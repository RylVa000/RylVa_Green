<?php
declare(strict_types=1);

/**
 * Membangun paket pembaruan inkremental UAT:
 * Buket Kustom Interaktif (Konva.js 2D Composer), Paket Multi-Jumlah, Stok Bahan Real-Time,
 * Mode Tamu + Pemulihan Draft Login, Penghapusan Resep Nonaktif, dan Lembar Produksi Lengkap.
 */
$root = dirname(__DIR__, 2);
$packageName = 'rylva-uat-buket-konva-20261225-r6';
$outBase = $root . '/storage/reports/uat-buket-konva';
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

$replaceFiles = [
  'src/Domain/BouquetCustomization/Services/BouquetRecipes.php',
  'src/Domain/BouquetCustomization/Services/BouquetOrders.php',
  'src/Domain/BouquetCustomization/Services/BouquetProduction.php',
  'src/Http/Controllers/Customer/CartController.php',
  'src/Domain/Catalog/CartService.php',
  'src/Http/Controllers/PublicStore/SeoDiscoveryController.php',
  'deploy/php/StagingQueryRouting.php',
];

foreach ($replaceFiles as $relative)
{
  $copyFile($root . '/' . $relative, $payloadDir . '/' . $relative);
}

$staticWebAssets = [
  'assets/js/vendor/konva.min.js' => 'public/assets/js/vendor/konva.min.js',
  'assets/css/storefront/bouquet-customizer.v20261225-buket-konva-r6.css' => 'public/assets/css/storefront/bouquet-customizer.css',
  'assets/css/staff/production/bouquet-production.v20261225-buket-konva-r4.css' => 'public/assets/css/staff/production/bouquet-production.css',
  'assets/images/bouquet/paper-wrap.svg' => 'public/assets/images/bouquet/paper-wrap.svg',
  'assets/images/bouquet/card.svg' => 'public/assets/images/bouquet/card.svg',
  'assets/images/bouquet/addon.svg' => 'public/assets/images/bouquet/addon.svg',
  'assets/images/bouquet/real/sunflower.webp' => 'public/assets/images/bouquet/real/sunflower.webp',
  'assets/images/bouquet/real/tulip.webp' => 'public/assets/images/bouquet/real/tulip.webp',
  'assets/images/bouquet/real/peony.webp' => 'public/assets/images/bouquet/real/peony.webp',
  'assets/images/bouquet/real/hydrangea.webp' => 'public/assets/images/bouquet/real/hydrangea.webp',
  'assets/images/bouquet/real/lily.webp' => 'public/assets/images/bouquet/real/lily.webp',
  'assets/images/bouquet/real/orchid.webp' => 'public/assets/images/bouquet/real/orchid.webp',
  'assets/images/bouquet/real/gerbera.webp' => 'public/assets/images/bouquet/real/gerbera.webp',
  'assets/images/bouquet/real/carnation.webp' => 'public/assets/images/bouquet/real/carnation.webp',
  'assets/images/bouquet/real/chrysanthemum.webp' => 'public/assets/images/bouquet/real/chrysanthemum.webp',
  'assets/images/bouquet/real/lavender.webp' => 'public/assets/images/bouquet/real/lavender.webp',
  'assets/images/bouquet/real/anemone.webp' => 'public/assets/images/bouquet/real/anemone.webp',
  'assets/images/bouquet/real/chamomile.webp' => 'public/assets/images/bouquet/real/chamomile.webp',
  'assets/images/bouquet/real/eucalyptus.webp' => 'public/assets/images/bouquet/real/eucalyptus.webp',
  'assets/images/bouquet/real/babybreath.webp' => 'public/assets/images/bouquet/real/babybreath.webp',
  'assets/images/bouquet/real/fern.webp' => 'public/assets/images/bouquet/real/fern.webp',
  'assets/images/bouquet/real/foliage-tropical.webp' => 'public/assets/images/bouquet/real/foliage-tropical.webp',
  'assets/images/bouquet/real/foliage-ruscus.webp' => 'public/assets/images/bouquet/real/foliage-ruscus.webp',
  'assets/images/bouquet/real/addon-doll.webp' => 'public/assets/images/bouquet/real/addon-doll.webp',
  'assets/images/bouquet/real/addon-chocolate.webp' => 'public/assets/images/bouquet/real/addon-chocolate.webp',
  'assets/images/bouquet/real/addon-butterfly.webp' => 'public/assets/images/bouquet/real/addon-butterfly.webp',
  'assets/images/bouquet/real/wrap-cone.webp' => 'public/assets/images/bouquet/real/wrap-cone.webp',
  'assets/images/bouquet/real/provenance.json' => 'public/assets/images/bouquet/real/provenance.json',
];
foreach ($staticWebAssets as $webRel => $srcRel)
{
  $copyFile($root . '/' . $srcRel, $payloadDir . '/web/' . $webRel);
}

$adaptedAssets = [
  'assets/js/shared/backend-client.v20261225-buket-konva.js' => 'public/assets/js/shared/backend-client.js',
  'assets/js/storefront/bouquet-konva-stage.v20261225-buket-konva-r5.js' => 'public/assets/js/storefront/bouquet-konva-stage.js',
  'assets/js/storefront/bouquet-customizer.v20261225-buket-konva-r6.js' => 'public/assets/js/storefront/bouquet-customizer.js',
  'assets/js/staff/production/bouquet-production.v20261225-buket-konva-r4.js' => 'public/assets/js/staff/production/bouquet-production.js',
  'assets/js/staff/production/bouquet-editor.v20261225-buket-konva-r3.js' => 'public/assets/js/staff/production/bouquet-editor.js',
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

if (PHP_SAPI !== 'cli' || $argc < 4)
{
  fwrite(STDERR, "Usage: php prepare.php <releaseRoot> <backupDir> <webRoot>\n");
  exit(1);
}

$releaseRoot = rtrim($argv[1], '/');
$backupDir = rtrim($argv[2], '/');
$webRoot = rtrim($argv[3], '/');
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

// A. Ganti penuh atau tambah baru berkas PHP dari replace-files.txt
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

// B. Patch bedah config/routes.php: tambahkan POST /api/staff/bouquets/delete secara idempoten
$routesPath = $releaseRoot . '/config/routes.php';
$routesOrig = (string) file_get_contents($routesPath);
if (!str_contains($routesOrig, "'/api/staff/bouquets/delete'"))
{
  $routesNew = preg_replace(
    "~(\['POST',\s*'/api/staff/bouquets/save',\s*'save'\],?)~",
    "$1 ['POST', '/api/staff/bouquets/delete', 'delete'],",
    $routesOrig,
    1
  );
  if (!is_string($routesNew) || $routesNew === $routesOrig)
  {
    throw new RuntimeException('Jangkar rute /api/staff/bouquets/save pada config/routes.php tidak ditemukan.');
  }
  $routesNew = str_replace(',,', ',', $routesNew);
  $stageRelease('config/routes.php', $routesNew);
}

// C. Patch bedah config/page-metadata.json: indeks halaman Buket Kustom untuk SEO & GSC
$metaPath = $releaseRoot . '/config/page-metadata.json';
if (is_file($metaPath))
{
  $metaOrig = (string) file_get_contents($metaPath);
  $meta = json_decode($metaOrig, true, 64, JSON_THROW_ON_ERROR);
  $key = '/pages/customer/bouquet-customizer.html';
  $desiredDesc = 'Racik buket bunga kustom Anda sendiri di RylVa Green dengan pilihan bunga segar, kain pembungkus, pita, kartu ucapan, dan pelengkap.';
  $current = $meta['pages'][$key] ?? null;
  if (!is_array($current) || ($current['indexable'] ?? false) !== true || ($current['description'] ?? '') !== $desiredDesc)
  {
    $meta['pages'][$key] = [
      'title' => 'Buket Kustom | RylVa Green',
      'description' => $desiredDesc,
      'indexable' => true,
    ];
    $eol = str_contains($metaOrig, "\r\n") ? "\r\n" : "\n";
    $encoded = json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    if ($eol === "\r\n")
    {
      $encoded = str_replace("\n", "\r\n", $encoded);
    }
    $stageRelease('config/page-metadata.json', $encoded);
  }
}

// D. Patch bedah public/pages/customer/bouquet-customizer.html: sisipkan skrip Konva.js & kanvas buket
$customizerHtmlPath = $releaseRoot . '/public/pages/customer/bouquet-customizer.html';
$customizerOrig = (string) file_get_contents($customizerHtmlPath);
$customizerNew = $customizerOrig;
$eol = str_contains($customizerOrig, "\r\n") ? "\r\n" : "\n";
$injectLines = [];
if (!str_contains($customizerNew, 'assets/js/vendor/konva.min.js'))
{
  $injectLines[] = '  <script src="../../assets/js/vendor/konva.min.js" defer></script>';
}
if (!str_contains($customizerNew, 'bouquet-konva-stage'))
{
  $injectLines[] = '  <script src="../../assets/js/storefront/bouquet-konva-stage.js" defer></script>';
}
if ($injectLines !== [])
{
  $pattern = '~^([ \t]*<script\b[^>]*bouquet-customizer[^"\']*\.js(?:\?[^"\']*)?["\'][^>]*></script>)~mi';
  $replaced = preg_replace(
    $pattern,
    implode($eol, $injectLines) . $eol . '$1',
    $customizerNew,
    1
  );
  if (!is_string($replaced) || $replaced === $customizerNew)
  {
    throw new RuntimeException('Jangkar skrip bouquet-customizer.js pada public/pages/customer/bouquet-customizer.html tidak ditemukan.');
  }
  $customizerNew = $replaced;
}
if ($customizerNew !== $customizerOrig)
{
  $stageRelease('public/pages/customer/bouquet-customizer.html', $customizerNew);
}

// E. Siapkan seluruh aset web berversi + vendor Konva.js
$assetsList = array_filter(array_map('trim', file($packageRoot . '/assets.txt') ?: []));
foreach ($assetsList as $webRel)
{
  $content = (string) file_get_contents($payloadDir . '/web/' . $webRel);
  $writeFile($backupDir . '/assets/' . $webRel, $content);
}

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

// 1. Verifikasi katalog tipe visual & metode baru backend buket
if (!defined(\RylvaGreen\Domain\BouquetCustomization\Services\BouquetRecipes::class . '::VISUAL_TYPES')
  || count(\RylvaGreen\Domain\BouquetCustomization\Services\BouquetRecipes::VISUAL_TYPES) < 39)
{
  throw new RuntimeException('Katalog VISUAL_TYPES pada BouquetRecipes tidak lengkap.');
}
if (!method_exists(\RylvaGreen\Domain\BouquetCustomization\Services\BouquetRecipes::class, 'delete'))
{
  throw new RuntimeException('Metode delete() pada BouquetRecipes tidak ditemukan.');
}

// 2. Verifikasi rute hapus resep buket terdaftar di config/routes.php
$routesSource = (string) file_get_contents($releaseRoot . '/config/routes.php');
if (!str_contains($routesSource, "'/api/staff/bouquets/delete'"))
{
  throw new RuntimeException('Rute POST /api/staff/bouquets/delete belum terdaftar di config/routes.php.');
}

// 3. Verifikasi seluruh aset web (Konva.js + berkas berversi buket-konva) terpasang
$expectedAssets = [
  '/assets/js/vendor/konva.min.js',
  '/assets/js/shared/backend-client.v20261225-buket-konva.js',
  '/assets/js/storefront/bouquet-konva-stage.v20261225-buket-konva-r5.js',
  '/assets/js/storefront/bouquet-customizer.v20261225-buket-konva-r6.js',
  '/assets/js/staff/production/bouquet-production.v20261225-buket-konva-r4.js',
  '/assets/js/staff/production/bouquet-editor.v20261225-buket-konva-r3.js',
  '/assets/css/storefront/bouquet-customizer.v20261225-buket-konva-r6.css',
  '/assets/css/staff/production/bouquet-production.v20261225-buket-konva-r4.css',
  '/assets/images/bouquet/paper-wrap.svg',
  '/assets/images/bouquet/card.svg',
  '/assets/images/bouquet/addon.svg',
  '/assets/images/bouquet/real/sunflower.webp',
  '/assets/images/bouquet/real/tulip.webp',
  '/assets/images/bouquet/real/peony.webp',
  '/assets/images/bouquet/real/hydrangea.webp',
  '/assets/images/bouquet/real/lily.webp',
  '/assets/images/bouquet/real/orchid.webp',
  '/assets/images/bouquet/real/gerbera.webp',
  '/assets/images/bouquet/real/carnation.webp',
  '/assets/images/bouquet/real/chrysanthemum.webp',
  '/assets/images/bouquet/real/lavender.webp',
  '/assets/images/bouquet/real/anemone.webp',
  '/assets/images/bouquet/real/chamomile.webp',
  '/assets/images/bouquet/real/eucalyptus.webp',
  '/assets/images/bouquet/real/babybreath.webp',
  '/assets/images/bouquet/real/fern.webp',
  '/assets/images/bouquet/real/foliage-tropical.webp',
  '/assets/images/bouquet/real/foliage-ruscus.webp',
  '/assets/images/bouquet/real/addon-doll.webp',
  '/assets/images/bouquet/real/addon-chocolate.webp',
  '/assets/images/bouquet/real/addon-butterfly.webp',
  '/assets/images/bouquet/real/wrap-cone.webp',
];
foreach ($expectedAssets as $assetPath)
{
  if (!is_file($webRoot . $assetPath) || filesize($webRoot . $assetPath) === 0)
  {
    throw new RuntimeException('Aset Buket Konva belum terpasang di web root: ' . $assetPath);
  }
}

// 4. Verifikasi SSR HTML halaman pelanggan & staf menulis ulang aset versi buket-konva + perbaikan tautan Buket Kustom
$customizerHtml = (string) file_get_contents($releaseRoot . '/public/pages/customer/bouquet-customizer.html');
if (!str_contains($customizerHtml, 'konva.min.js') || !str_contains($customizerHtml, 'bouquet-konva-stage'))
{
  throw new RuntimeException('Skrip konva.min.js atau bouquet-konva-stage.js belum terpasang di bouquet-customizer.html.');
}
$customizerRes = \StagingQueryRouting::response(
  new \RylvaGreen\Http\Response($customizerHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/customer/bouquet-customizer.html'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
  $webRoot
);
foreach ([
  '/assets/js/vendor/konva.min.js',
  '/assets/js/shared/backend-client.v20261225-buket-konva.js',
  '/assets/js/storefront/bouquet-konva-stage.v20261225-buket-konva-r5.js',
  '/assets/js/storefront/bouquet-customizer.v20261225-buket-konva-r6.js',
  '/assets/css/storefront/bouquet-customizer.v20261225-buket-konva-r6.css',
  'href="/buket-kustom/"',
] as $needle)
{
  if (!str_contains($customizerRes->body, $needle))
  {
    throw new RuntimeException('SSR bouquet-customizer.html tidak memuat referensi wajib: ' . $needle);
  }
}
if (str_contains($customizerRes->body, '>Buket Costum<'))
{
  throw new RuntimeException('Typo footer Buket Costum masih muncul pada SSR HTML.');
}

$staffHtml = (string) file_get_contents($releaseRoot . '/public/pages/staff/bouquet-production.html');
$staffRes = \StagingQueryRouting::response(
  new \RylvaGreen\Http\Response($staffHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/staff/bouquet-production.html'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
  $webRoot
);
foreach ([
  '/assets/js/staff/production/bouquet-production.v20261225-buket-konva-r4.js',
  '/assets/js/staff/production/bouquet-editor.v20261225-buket-konva-r3.js',
  '/assets/css/staff/production/bouquet-production.v20261225-buket-konva-r4.css',
] as $needle)
{
  if (!str_contains($staffRes->body, $needle))
  {
    throw new RuntimeException('SSR bouquet-production.html tidak memuat aset berversi: ' . $needle);
  }
}

// 5. Verifikasi SEO metadata & sitemap Buket Kustom
$meta = json_decode((string) file_get_contents($releaseRoot . '/config/page-metadata.json'), true, 64, JSON_THROW_ON_ERROR);
if (($meta['pages']['/pages/customer/bouquet-customizer.html']['indexable'] ?? false) !== true)
{
  throw new RuntimeException('Metadata indexable Buket Kustom belum aktif.');
}
$seoCtrl = new \RylvaGreen\Http\Controllers\PublicStore\SeoDiscoveryController(null);
$sitemap = $seoCtrl->buildSitemapData(\RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY);
if (!str_contains($sitemap['xml'], '/buket-kustom/'))
{
  throw new RuntimeException('Sitemap belum menyertakan halaman /buket-kustom/.');
}

// 6. Uji koneksi DB & pembacaan konfigurasi buket publik bila .env tersedia
if (is_file($releaseRoot . '/config/.env'))
{
  try
  {
    $db = \RylvaGreen\Infrastructure\Database\DatabaseConnection::get();
    $db->query('SELECT 1')->fetchColumn();
    $configs = (new \RylvaGreen\Domain\BouquetCustomization\Services\BouquetOrders($db))->configurations();
    echo 'BUKET_KONVA_DB=OK (recipes=' . count($configs) . ')' . PHP_EOL;
  }
  catch (Throwable $error)
  {
    echo 'BUKET_KONVA_DB=SKIPPED_' . get_class($error) . PHP_EOL;
  }
}
else
{
  echo 'BUKET_KONVA_DB=SKIPPED_NO_ENV' . PHP_EOL;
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
  temporary="$(mktemp -- "$target.bkonva.XXXXXXXX")"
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
releaseRoot="$accountRoot$reference"
[[ -d "$releaseRoot" && "$(realpath -- "$releaseRoot")" == "$releaseRoot" ]] || fail 'Rilis aktif tidak ditemukan.'
(cd -- "$packageRoot" && sha256sum --check --quiet --strict SHA256SUMS)

lock="$privateRoot/install.lock"
mkdir -- "$lock" || fail 'Pembaruan UAT sedang berlangsung.'
backup="$(mktemp -d -- "$privateRoot/backup-buket-konva.XXXXXXXX")"
installed=()
created=()
assetsInstalled=()

restore()
{
  local status=$? index relative
  trap - EXIT INT TERM
  if (( status != 0 )); then
    for ((index=${#assetsInstalled[@]}-1; index>=0; index--)); do
      relative="${assetsInstalled[$index]}"
      rm -f -- "$webRoot/$relative" || status=3
    done
    for ((index=${#installed[@]}-1; index>=0; index--)); do
      relative="${installed[$index]}"
      publish "$backup/original/$relative" "$releaseRoot/$relative" 600 || status=3
    done
    for relative in "${created[@]}"; do
      rm -f -- "$releaseRoot/$relative" || status=3
    done
    printf 'Pemasangan belum selesai. Cadangan: %s\n' "$backup" >&2
  fi
  rmdir -- "$lock" || true
  exit "$status"
}
trap restore EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

mapfile -t assets < "$packageRoot/assets.txt"
"$phpBin" "$packageRoot/prepare.php" "$releaseRoot" "$backup" "$webRoot" > "$backup/changed.txt"
mapfile -t pending < "$backup/changed.txt"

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
for relative in "${assets[@]}"; do
  [[ -z "$relative" ]] && continue
  [[ "$relative" =~ ^assets/(js|css|images)/[A-Za-z0-9_./-]+$ ]] || fail "Jalur aset tidak valid: $relative"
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

# 1. Terbitkan aset web berversi + vendor Konva.js (pastikan izin direktori 755 agar terbaca Nginx)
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

# 2. Terbitkan berkas rilis baru (jika ada yang belum ada pada baseline)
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

# 4. Verifikasi pasca-pasang
"$phpBin" "$packageRoot/verify.php" "$releaseRoot" "$webRoot"

if (( ${#installed[@]} == 0 && ${#created[@]} == 0 && ${#assetsInstalled[@]} == 0 )); then
  printf 'UPDATE_UAT=SUDAH_TERPASANG\n'
else
  printf 'UPDATE_UAT=OK\nRilis aktif: %s\nCadangan: %s\n' "${releaseRoot##*/}" "$backup"
fi

printf 'BUKET_KONVA_UAT=OK\n'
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
