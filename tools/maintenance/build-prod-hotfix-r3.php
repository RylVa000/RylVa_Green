<?php
declare(strict_types=1);

/**
 * Membangun paket hot-patch inkremental ringan (~30 KB) untuk rilis produksi aktif di _rylva_green_private:
 * 1) Memasang folder services/ (ShippingRateService, ShipmentTrackingService, BiteshipTrackingService, ShippingHttp)
 *    agar Cek Ongkir & pelacakan kurir langsung aktif di produksi.
 * 2) Memperbarui CheckoutController, BiteshipSandboxBooking, ProductionPreflightService, backup-and-restore.php,
 *    dan StagingQueryRouting agar tombol Beli Sekarang, Checkout, Midtrans Sandbox Webhook, dan Biteship berjalan
 *    dalam mode transisi Midtrans Sandbox (PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION=true).
 * 3) Memasang CSS hover panel Keranjang/Wishlist/Akun ringkas (homepage-header.v20261231-prod-fix-r3.css) khusus mode live.
 */

$root = dirname(__DIR__, 2);
$packageName = 'rylva-prod-hotfix-20261231-r7';
$cartAssetTag = 'v20261231-cart-stock-r6';
$checkoutAssetTag = 'v20261231-stock-ux-r5';
$batchAssetTag = 'v20261231-batch-expiry-r7';
$outBase = $root . '/storage/reports/production-release';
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
    if ($entry === '.' || $entry === '..') continue;
    $path = $dir . '/' . $entry;
    if (is_dir($path) && !is_link($path)) $rmrf($path);
    else unlink($path);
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
if (!mkdir($payloadDir, 0755, true))
{
  throw new RuntimeException('Gagal menyiapkan direktori staging hotfix produksi.');
}

$replaceFiles = [
  'services/BiteshipTrackingService.php',
  'services/ShipmentTrackingService.php',
  'services/ShippingHttp.php',
  'services/ShippingRateService.php',
  'config/page-metadata.json',
  'src/Http/PageMetadata.php',
  'src/Domain/Catalog/PublicCatalogRepository.php',
  'src/Domain/Catalog/StaffCatalogProjection.php',
  'src/Domain/Catalog/ProductRepository.php',
  'src/Domain/Catalog/CartService.php',
  'src/Domain/Stock/Services/FefoBatchAllocatorService.php',
  'src/Domain/Stock/Services/StockLedgerService.php',
  'src/Domain/Orders/CheckoutService.php',
  'src/Domain/Payments/Services/PaymentConfirmationAlgorithm.php',
  'src/Http/Controllers/Customer/CheckoutController.php',
  'src/Domain/Orders/BiteshipSandboxBooking.php',
  'src/Domain/System/ProductionPreflightService.php',
  'bin/backup-and-restore.php',
  'deploy/php/StagingQueryRouting.php',
];

foreach ($replaceFiles as $rel)
{
  $copyFile($root . '/' . $rel, $payloadDir . '/' . $rel);
}

$webAssets = [
  'assets/css/storefront/homepage-header.' . $cartAssetTag . '.css' => 'public/assets/css/storefront/homepage-header.css',
  'assets/css/storefront/homepage-header.css' => 'public/assets/css/storefront/homepage-header.css',
  'assets/css/storefront/cart.' . $cartAssetTag . '.css' => 'public/assets/css/storefront/cart.css',
  'assets/css/storefront/cart.css' => 'public/assets/css/storefront/cart.css',
  'assets/css/storefront/checkout.' . $checkoutAssetTag . '.css' => 'public/assets/css/storefront/checkout.css',
  'assets/css/storefront/checkout.css' => 'public/assets/css/storefront/checkout.css',
  'assets/css/staff/catalog/products-backend.' . $batchAssetTag . '.css' => 'public/assets/css/staff/catalog/products-backend.css',
  'assets/css/staff/catalog/products-backend.css' => 'public/assets/css/staff/catalog/products-backend.css',
];

foreach ($webAssets as $webRel => $srcRel)
{
  $copyFile($root . '/' . $srcRel, $payloadDir . '/web/' . $webRel);
}

// Adaptasi AST untuk JS berversi baru (checkout, cart, homepage-header, product-detail, staff/catalog + salinan kanonis)
$adaptedJsAssets = [
  'assets/js/storefront/checkout.' . $checkoutAssetTag . '.js' => 'public/assets/js/storefront/checkout.js',
  'assets/js/storefront/checkout.js' => 'public/assets/js/storefront/checkout.js',
  'assets/js/storefront/cart.' . $cartAssetTag . '.js' => 'public/assets/js/storefront/cart.js',
  'assets/js/storefront/cart.js' => 'public/assets/js/storefront/cart.js',
  'assets/js/storefront/homepage-header.' . $cartAssetTag . '.js' => 'public/assets/js/storefront/homepage-header.js',
  'assets/js/storefront/homepage-header.js' => 'public/assets/js/storefront/homepage-header.js',
  'assets/js/storefront/product-detail.' . $batchAssetTag . '.js' => 'public/assets/js/storefront/product-detail.js',
  'assets/js/storefront/product-detail.js' => 'public/assets/js/storefront/product-detail.js',
];
foreach (['products-entry', 'products-catalog-view', 'products-live-editor', 'products-editor', 'products-offers-workspace', 'products-backend'] as $staffMod)
{
  $adaptedJsAssets['assets/js/staff/catalog/' . $staffMod . '.' . $batchAssetTag . '.js'] = 'public/assets/js/staff/catalog/' . $staffMod . '.js';
  $adaptedJsAssets['assets/js/staff/catalog/' . $staffMod . '.js'] = 'public/assets/js/staff/catalog/' . $staffMod . '.js';
}
foreach ($adaptedJsAssets as $webRel => $srcRel)
{
  $dst = $payloadDir . '/web/' . $webRel;
  $dir = dirname($dst);
  if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir))
  {
    throw new RuntimeException('Gagal membuat direktori aset JS: ' . $dir);
  }
  $adaptScript = "const fs=require('node:fs');const {adaptJavaScript}=require('./tools/maintenance/prepare-query-routing.cjs');"
    . "fs.writeFileSync(process.argv[2], adaptJavaScript(fs.readFileSync(process.argv[1], 'utf8')));";
  $proc = proc_open(['node', '-e', $adaptScript, $root . '/' . $srcRel, $dst], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
  if (!is_resource($proc))
  {
    throw new RuntimeException('Gagal menjalankan Node.js untuk adaptasi AST: ' . $srcRel);
  }
  fclose($pipes[0]);
  stream_get_contents($pipes[1]);
  $stderr = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  if (proc_close($proc) !== 0 || !is_file($dst))
  {
    throw new RuntimeException('Gagal adaptasi AST ' . $srcRel . ': ' . trim((string) $stderr));
  }
}

file_put_contents($stageDir . '/replace-files.txt', implode("\n", $replaceFiles) . "\n");
file_put_contents($stageDir . '/assets.txt', implode("\n", [...array_keys($webAssets), ...array_keys($adaptedJsAssets)]) . "\n");

// prepare.php
$preparePhp = <<<'PHP'
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc < 5)
{
  fwrite(STDERR, "Usage: php prepare.php <releaseRoot> <backupDir> <webRoot> <sharedEnv>\n");
  exit(1);
}

$releaseRoot = rtrim($argv[1], '/');
$backupDir = rtrim($argv[2], '/');
$webRoot = rtrim($argv[3], '/');
$sharedEnv = $argv[4];
$packageRoot = __DIR__;
$payloadDir = $packageRoot . '/payload';

$writeFile = static function (string $path, string $content, int $mode = 0600): void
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
  @chmod($path, $mode);
};

$changedRelease = [];
foreach (array_filter(array_map('trim', file($packageRoot . '/replace-files.txt') ?: [])) as $rel)
{
  $origPath = $releaseRoot . '/' . $rel;
  $newContent = (string) file_get_contents($payloadDir . '/' . $rel);
  if (is_file($origPath))
  {
    $orig = (string) file_get_contents($origPath);
    if ($orig === $newContent)
    {
      continue;
    }
    $writeFile($backupDir . '/original/' . $rel, $orig);
    $writeFile($backupDir . '/candidate/' . $rel, $newContent);
    $changedRelease[] = 'REPLACE:' . $rel;
  }
  else
  {
    $writeFile($backupDir . '/candidate/' . $rel, $newContent);
    $changedRelease[] = 'CREATE:' . $rel;
  }
}

$changedEnv = 0;
if (is_file($sharedEnv))
{
  $origEnv = (string) file_get_contents($sharedEnv);
  if (preg_match('/^PAYMENT_MODE=sandbox\r?$/m', $origEnv) === 1
    && preg_match('/^PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION=true\r?$/m', $origEnv) !== 1)
  {
    $eol = str_contains($origEnv, "\r\n") ? "\r\n" : "\n";
    if (preg_match('/^PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION=[^\r\n]*/m', $origEnv) === 1)
    {
      $nextEnv = preg_replace('/^PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION=[^\r\n]*/m', 'PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION=true', $origEnv, 1) ?? $origEnv;
    }
    else
    {
      $suffix = ($origEnv !== '' && !str_ends_with($origEnv, "\n")) ? $eol : '';
      $nextEnv = $origEnv . $suffix . 'PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION=true' . $eol;
    }
    if ($nextEnv !== $origEnv)
    {
      $writeFile($backupDir . '/env-original/.env', $origEnv, 0600);
      $writeFile($backupDir . '/env-candidate/.env', $nextEnv, 0600);
      $changedEnv = 1;
    }
  }
}

$changedAssets = [];
foreach (array_filter(array_map('trim', file($packageRoot . '/assets.txt') ?: [])) as $webRel)
{
  $newContent = (string) file_get_contents($payloadDir . '/web/' . $webRel);
  $target = $webRoot . '/' . $webRel;
  if (is_file($target))
  {
    $orig = (string) file_get_contents($target);
    if ($orig === $newContent)
    {
      continue;
    }
    $writeFile($backupDir . '/web-original/' . $webRel, $orig, 0644);
    $writeFile($backupDir . '/web-candidate/' . $webRel, $newContent, 0644);
    $changedAssets[] = 'REPLACE:' . $webRel;
  }
  else
  {
    $writeFile($backupDir . '/web-candidate/' . $webRel, $newContent, 0644);
    $changedAssets[] = 'CREATE:' . $webRel;
  }
}

$writeFile($backupDir . '/changed-release.txt', implode("\n", $changedRelease) . ($changedRelease !== [] ? "\n" : ''));
$writeFile($backupDir . '/changed-assets.txt', implode("\n", $changedAssets) . ($changedAssets !== [] ? "\n" : ''));
$writeFile($backupDir . '/changed-env.txt', (string) $changedEnv . "\n");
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
require_once $releaseRoot . '/services/ShippingRateService.php';
require_once $releaseRoot . '/services/ShipmentTrackingService.php';
require_once $releaseRoot . '/services/BiteshipTrackingService.php';

if (is_file($releaseRoot . '/config/.env'))
{
  \RylvaGreen\Config\AppConfig::boot($releaseRoot . '/config/.env', preferFileForShipping: true);
}

if (!class_exists(\RylvaGreen\Shipping\ShippingRateService::class))
{
  throw new RuntimeException('ShippingRateService gagal dimuat.');
}
if (!class_exists(\RylvaGreen\Domain\Stock\Services\FefoBatchAllocatorService::class)
  || !method_exists(\RylvaGreen\Domain\Stock\Services\StockLedgerService::class, 'commitOrderReservation'))
{
  throw new RuntimeException('Alokasi batch FEFO belum terpasang lengkap.');
}

if (!\RylvaGreen\Http\Controllers\Customer\CheckoutController::available())
{
  throw new RuntimeException('CheckoutController::available() masih false (env='
    . \RylvaGreen\Config\AppConfig::get('APP_ENV', '')
    . ', payMode=' . \RylvaGreen\Config\AppConfig::get('PAYMENT_MODE', '')
    . ', allowSb=' . (\RylvaGreen\Config\AppConfig::boolean('PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION') ? '1' : '0')
    . ', interim=' . (\RylvaGreen\Http\Controllers\Customer\CheckoutController::productionSandboxInterimAvailable() ? '1' : '0') . ').');
}
if (\RylvaGreen\Http\Controllers\Customer\CheckoutController::paymentGateway() === null)
{
  throw new RuntimeException('CheckoutController::paymentGateway() masih null setelah hotfix.');
}

$cssRel = '/assets/css/storefront/homepage-header.v20261231-cart-stock-r6.css';
$headerJsRel = '/assets/js/storefront/homepage-header.v20261231-cart-stock-r6.js';
if (!is_file($webRoot . $cssRel) || !str_contains((string) file_get_contents($webRoot . $cssRel), 'width: min(390px, calc(100vw - 24px))')
  || !is_file($webRoot . $headerJsRel) || !str_contains((string) file_get_contents($webRoot . $headerJsRel), 'is-stock-shortage'))
{
  throw new RuntimeException('Aset header hover ringkas & penandaan stok kurang belum terpasang di webRoot.');
}

$homeHtml = (string) file_get_contents($releaseRoot . '/public/pages/public/home.html');
$ssr = \StagingQueryRouting::response(
  new \RylvaGreen\Http\Response($homeHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/public/home.html'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
  $webRoot
);
if (!str_contains($ssr->body, $cssRel) || !str_contains($ssr->body, $headerJsRel))
{
  throw new RuntimeException('SSR beranda belum memuat aset homepage-header v20261231-cart-stock-r6.');
}

$cartCssRel = '/assets/css/storefront/cart.v20261231-cart-stock-r6.css';
$cartJsRel = '/assets/js/storefront/cart.v20261231-cart-stock-r6.js';
if (!is_file($webRoot . $cartCssRel) || !str_contains((string) file_get_contents($webRoot . $cartCssRel), 'is-stock-shortage')
  || !is_file($webRoot . $cartJsRel) || !str_contains((string) file_get_contents($webRoot . $cartJsRel), 'cart-shortage-badge'))
{
  throw new RuntimeException('Aset Keranjang penandaan abu-abu stok kurang belum terpasang di webRoot.');
}
$cartHtml = (string) file_get_contents($releaseRoot . '/public/pages/customer/cart.html');
$cartSsr = \StagingQueryRouting::response(
  new \RylvaGreen\Http\Response($cartHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/customer/cart.html'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
  $webRoot
);
if (!str_contains($cartSsr->body, $cartCssRel) || !str_contains($cartSsr->body, $cartJsRel))
{
  throw new RuntimeException('SSR keranjang belum memuat aset cart v20261231-cart-stock-r6.');
}

$checkoutCssRel = '/assets/css/storefront/checkout.v20261231-stock-ux-r5.css';
$checkoutJsRel = '/assets/js/storefront/checkout.v20261231-stock-ux-r5.js';
if (!is_file($webRoot . $checkoutCssRel) || !str_contains((string) file_get_contents($webRoot . $checkoutCssRel), 'is-stock-shortage')
  || !is_file($webRoot . $checkoutJsRel) || !str_contains((string) file_get_contents($webRoot . $checkoutJsRel), 'unavailableItems'))
{
  throw new RuntimeException('Aset Checkout penandaan abu-abu stok kurang belum terpasang di webRoot.');
}

$staffEntryRel = '/assets/js/staff/catalog/products-entry.v20261231-batch-expiry-r7.js';
$staffViewRel = '/assets/js/staff/catalog/products-catalog-view.v20261231-batch-expiry-r7.js';
$staffCssRel = '/assets/css/staff/catalog/products-backend.v20261231-batch-expiry-r7.css';
$detailJsRel = '/assets/js/storefront/product-detail.v20261231-batch-expiry-r7.js';
if (!is_file($webRoot . $staffEntryRel) || !is_file($webRoot . $staffViewRel)
  || !str_contains((string) file_get_contents($webRoot . $staffViewRel), 'expiredBatchQty')
  || !is_file($webRoot . $staffCssRel) || !is_file($webRoot . $detailJsRel))
{
  throw new RuntimeException('Aset admin batch kedaluwarsa & detail produk v20261231-batch-expiry-r7 belum lengkap di webRoot.');
}
if (!str_contains($ssr->body, 'Bandung'))
{
  throw new RuntimeException('Metadata SEO lokal Bandung belum tampil pada SSR beranda.');
}

echo "VERIFY_PROD_HOTFIX_R7=OK\n";
PHP;
file_put_contents($stageDir . '/verify.php', str_replace("\r\n", "\n", $verifyPhp));

// apply-prod-hotfix.sh
$applySh = <<<'BASH'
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
  temporary="$(mktemp -- "$target.prodhf.XXXXXXXX")"
  if cp -f -- "$source" "$temporary" && chmod "$mode" "$temporary" 2>/dev/null || true; then
    if cmp -s -- "$source" "$temporary" && mv -fT -- "$temporary" "$target"; then
      return 0
    fi
  fi
  rm -f -- "$temporary"
  return 1
}

[[ "$#" -le 2 ]] || fail 'Gunakan: bash apply-prod-hotfix.sh [folder-induk-domain] [nama-folder-web]'
packageRoot="$(cd -- "$(dirname -- "$0")" && pwd -P)"
accountRoot="$(realpath -- "${1:-/home/berryl/public_html}")"
webDirName="${2:-rylvagreen.biz.id}"
privateRoot="$accountRoot/_rylva_green_private"
webRoot="$accountRoot/$webDirName"
gateway="$webRoot/index.php"
phpBin="${PHP_BIN:-/usr/bin/php}"
skipPreflight="${SKIP_PREFLIGHT:-0}"

[[ -f "$gateway" ]] || fail "Gateway produksi tidak ditemukan: $gateway"
reference="$(grep -oE '/_rylva_green_private/releases/[0-9]{8}_[0-9]{6}_[a-f0-9]{8}' "$gateway" | sort -u)"
[[ "$reference" =~ ^/_rylva_green_private/releases/([0-9]{8}_[0-9]{6}_[a-f0-9]{8})$ ]] || fail 'Gateway tidak menunjuk satu rilis produksi.'
releaseRoot="$accountRoot$reference"
[[ -d "$releaseRoot" ]] || fail "Direktori rilis aktif tidak ditemukan: $releaseRoot"
sharedEnv="$privateRoot/shared/config/.env"
[[ -f "$sharedEnv" ]] || sharedEnv="$releaseRoot/config/.env"

(cd -- "$packageRoot" && sha256sum --check --quiet --strict SHA256SUMS)

lock="$privateRoot/hotfix.lock"
mkdir -- "$lock" || fail 'Hotfix produksi lain sedang berjalan.'
backup="$(mktemp -d -- "$privateRoot/backup-prod-hotfix-r3.XXXXXXXX")"
installed=()
created=()
webInstalled=()
webCreated=()
envChanged=0

restore()
{
  local status=$? idx rel
  trap - EXIT INT TERM
  if (( status != 0 )); then
    if (( envChanged == 1 )) && [[ -f "$backup/env-original/.env" ]]; then
      publish "$backup/env-original/.env" "$sharedEnv" 600 || status=3
    fi
    for ((idx=${#webCreated[@]}-1; idx>=0; idx--)); do
      rm -f -- "$webRoot/${webCreated[$idx]}" || status=3
    done
    for ((idx=${#webInstalled[@]}-1; idx>=0; idx--)); do
      rel="${webInstalled[$idx]}"
      publish "$backup/web-original/$rel" "$webRoot/$rel" 644 || status=3
    done
    for ((idx=${#created[@]}-1; idx>=0; idx--)); do
      rm -f -- "$releaseRoot/${created[$idx]}" || status=3
    done
    for ((idx=${#installed[@]}-1; idx>=0; idx--)); do
      rel="${installed[$idx]}"
      publish "$backup/original/$rel" "$releaseRoot/$rel" 600 || status=3
    done
    printf 'Hotfix gagal (kode %d). Seluruh berkas telah dipulihkan. Cadangan: %s\n' "$status" "$backup" >&2
  fi
  rmdir -- "$lock" || true
  exit "$status"
}
trap restore EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

"$phpBin" "$packageRoot/prepare.php" "$releaseRoot" "$backup" "$webRoot" "$sharedEnv"
mapfile -t pendingRelease < "$backup/changed-release.txt"
mapfile -t pendingAssets < "$backup/changed-assets.txt"
needEnv="$(tr -d '\r\n' < "$backup/changed-env.txt")"

for entry in "${pendingRelease[@]}"; do
  [[ -z "$entry" ]] && continue
  rel="${entry#*:}"
  if [[ "$rel" == *.php ]]; then
    "$phpBin" -l "$backup/candidate/$rel" >/dev/null
  fi
done

for entry in "${pendingAssets[@]}"; do
  [[ -z "$entry" ]] && continue
  kind="${entry%%:*}"
  rel="${entry#*:}"
  target="$webRoot/$rel"
  mkdir -p -- "$(dirname -- "$target")"
  publish "$backup/web-candidate/$rel" "$target" 644
  if [[ "$kind" == "REPLACE" ]]; then webInstalled+=("$rel"); else webCreated+=("$rel"); fi
done

for entry in "${pendingRelease[@]}"; do
  [[ -z "$entry" ]] && continue
  kind="${entry%%:*}"
  rel="${entry#*:}"
  target="$releaseRoot/$rel"
  mkdir -p -- "$(dirname -- "$target")"
  publish "$backup/candidate/$rel" "$target" 600
  if [[ "$kind" == "REPLACE" ]]; then installed+=("$rel"); else created+=("$rel"); fi
done

if [[ "$needEnv" == "1" ]]; then
  publish "$backup/env-candidate/.env" "$sharedEnv" 600
  if [[ "$releaseRoot/config/.env" != "$sharedEnv" && ! -L "$releaseRoot/config/.env" ]]; then
    publish "$backup/env-candidate/.env" "$releaseRoot/config/.env" 600
  fi
  envChanged=1
fi

"$phpBin" "$packageRoot/verify.php" "$releaseRoot" "$webRoot"

if [[ "$skipPreflight" != "1" ]]; then
  "$phpBin" "$releaseRoot/bin/production-preflight.php" --mode=production --web-root="$webRoot"
fi

if (( ${#installed[@]} == 0 && ${#created[@]} == 0 && ${#webInstalled[@]} == 0 && ${#webCreated[@]} == 0 && envChanged == 0 )); then
  printf 'HOTFIX_PROD=SUDAH_TERPASANG\n'
else
  printf 'HOTFIX_PROD=OK\nRilis aktif: %s\nCadangan: %s\n' "${releaseRoot##*/}" "$backup"
fi
BASH;
file_put_contents($stageDir . '/apply-prod-hotfix.sh', str_replace("\r\n", "\n", $applySh));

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

// ZIP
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
