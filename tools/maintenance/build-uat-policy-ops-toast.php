<?php
declare(strict_types=1);

/**
 * Membangun paket pembaruan inkremental UAT (2026-12-31):
 * 1) Animasi notifikasi mengambang (.home-toast) terbalik kiri -> kanan (garis tipis kiri -> penuh hijau RylVa Green #375534)
 * 2) Penyelarasan halaman publik (Kebijakan Privasi, Syarat & Ketentuan, FAQ Buket Kustom) + PolicyRelease v2026-12-31
 *    beserta pembaruan aman & atomik POLICY_VERSION=2026-12-31 di config/.env tanpa menyentuh rahasia lain
 * 3) Pembersihan 12 skrip stub cron usang di bin/cron/ + penambahan alat CLI bin/backup-and-restore.php
 * 4) Peningkatan ProductionPreflightService & bin/production-preflight.php (cek security.policy_release & --allow-sandbox-payment)
 * 5) Pembaruan deploy/hosting-admin/cron.example dan docs/runbook/production-cutover-checklist.md
 */

$root = dirname(__DIR__, 2);
$packageName = 'rylva-uat-policy-ops-toast-20261231-r7';
$assetTag = 'v20261231-policy-ops-r1';
$cartAssetTag = 'v20261231-cart-stock-r6';
$checkoutAssetTag = 'v20261231-stock-ux-r5';
$batchAssetTag = 'v20261231-batch-expiry-r7';
$outBase = $root . '/storage/reports/uat-policy-ops-toast';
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

// 1. Berkas PHP, konfigurasi, CLI, dan dokumentasi operasional
$directReplaceFiles = [
  'config/policy-release.php',
  'config/page-metadata.json',
  'src/Http/PageMetadata.php',
  'src/Infrastructure/Security/PolicyRelease.php',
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
  'bin/production-preflight.php',
  'bin/backup-and-restore.php',
  'deploy/php/StagingQueryRouting.php',
  'deploy/hosting-admin/cron.example',
  'docs/runbook/production-cutover-checklist.md',
];

foreach ($directReplaceFiles as $relative)
{
  $copyFile($root . '/' . $relative, $payloadDir . '/' . $relative);
}

// 2. Halaman publik HTML yang diadaptasi melalui adaptHtml() agar seragam dengan format rilis UAT
$adaptedHtmlFiles = [
  'public/pages/public/privacy-policy.html' => '/pages/public/privacy-policy.html',
  'public/pages/public/terms-conditions.html' => '/pages/public/terms-conditions.html',
  'public/pages/public/faq.html' => '/pages/public/faq.html',
];

foreach ($adaptedHtmlFiles as $relative => $logicalPath)
{
  $dst = $payloadDir . '/' . $relative;
  $dir = dirname($dst);
  if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir))
  {
    throw new RuntimeException('Gagal membuat direktori HTML: ' . $dir);
  }
  $adaptScript = "const fs=require('node:fs');const {adaptHtml}=require('./tools/maintenance/prepare-query-routing.cjs');"
    . "fs.writeFileSync(process.argv[2], adaptHtml(fs.readFileSync(process.argv[1], 'utf8'), process.argv[3], 'https://rylvagreen.biz.id'));";
  $process = proc_open(
    ['node', '-e', $adaptScript, $root . '/' . $relative, $dst, $logicalPath],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    $root
  );
  if (!is_resource($process))
  {
    throw new RuntimeException('Gagal menjalankan Node.js untuk adaptHtml: ' . $relative);
  }
  fclose($pipes[0]);
  stream_get_contents($pipes[1]);
  $stderr = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $code = proc_close($process);
  if ($code !== 0 || !is_file($dst))
  {
    throw new RuntimeException('Gagal adaptHtml untuk ' . $relative . ': ' . trim((string) $stderr));
  }
}

// Verifikasi langsung saat build bahwa sidik jari PolicyRelease cocok dengan HTML hasil adaptHtml()!
require_once $root . '/vendor/autoload.php';
$payloadPolicyVersion = \RylvaGreen\Infrastructure\Security\PolicyRelease::activeVersion($payloadDir, '2026-12-31');
if ($payloadPolicyVersion !== '2026-12-31')
{
  throw new RuntimeException('Sidik jari PolicyRelease payload HTML hasil adaptasi tidak cocok untuk versi 2026-12-31.');
}

$replaceFiles = [...$directReplaceFiles, ...array_keys($adaptedHtmlFiles)];

// 3. Aset CSS & JS berversi baru untuk animasi .home-toast, hover ringkas, keranjang, checkout, & admin batch kedaluwarsa
$webAssets = [
  'assets/css/storefront/homepage.' . $assetTag . '.css' => 'public/assets/css/storefront/homepage.css',
  'assets/css/storefront/homepage-header.' . $cartAssetTag . '.css' => 'public/assets/css/storefront/homepage-header.css',
  'assets/css/storefront/cart.' . $cartAssetTag . '.css' => 'public/assets/css/storefront/cart.css',
  'assets/css/storefront/checkout.' . $checkoutAssetTag . '.css' => 'public/assets/css/storefront/checkout.css',
  'assets/css/staff/catalog/products-backend.' . $batchAssetTag . '.css' => 'public/assets/css/staff/catalog/products-backend.css',
];

foreach ($webAssets as $webRel => $srcRel)
{
  $copyFile($root . '/' . $srcRel, $payloadDir . '/web/' . $webRel);
}

$adaptedUatJs = [
  'assets/js/storefront/checkout.' . $checkoutAssetTag . '.js' => 'public/assets/js/storefront/checkout.js',
  'assets/js/storefront/cart.' . $cartAssetTag . '.js' => 'public/assets/js/storefront/cart.js',
  'assets/js/storefront/homepage-header.' . $cartAssetTag . '.js' => 'public/assets/js/storefront/homepage-header.js',
  'assets/js/storefront/product-detail.' . $batchAssetTag . '.js' => 'public/assets/js/storefront/product-detail.js',
];
foreach (['products-entry', 'products-catalog-view', 'products-live-editor', 'products-editor', 'products-offers-workspace', 'products-backend'] as $staffMod)
{
  $adaptedUatJs['assets/js/staff/catalog/' . $staffMod . '.' . $batchAssetTag . '.js'] = 'public/assets/js/staff/catalog/' . $staffMod . '.js';
}
$adaptJsCmd = "const fs=require('node:fs');const {adaptJavaScript}=require('./tools/maintenance/prepare-query-routing.cjs');"
  . "fs.writeFileSync(process.argv[2], adaptJavaScript(fs.readFileSync(process.argv[1], 'utf8')));";
foreach ($adaptedUatJs as $webRel => $srcRel)
{
  $dst = $payloadDir . '/web/' . $webRel;
  $dir = dirname($dst);
  if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir))
  {
    throw new RuntimeException('Gagal membuat direktori JS UAT: ' . $dir);
  }
  $jsProc = proc_open(['node', '-e', $adaptJsCmd, $root . '/' . $srcRel, $dst], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $jsPipes, $root);
  if (!is_resource($jsProc))
  {
    throw new RuntimeException('Gagal menjalankan Node.js untuk adaptJavaScript: ' . $srcRel);
  }
  fclose($jsPipes[0]);
  stream_get_contents($jsPipes[1]);
  $jsErr = stream_get_contents($jsPipes[2]);
  fclose($jsPipes[1]);
  fclose($jsPipes[2]);
  if (proc_close($jsProc) !== 0 || !is_file($dst))
  {
    throw new RuntimeException('Gagal adaptJavaScript ' . $srcRel . ': ' . trim((string) $jsErr));
  }
  $webAssets[$webRel] = $srcRel;
}

// 4. Daftar 12 berkas stub cron usang (6 baris kosong) yang dibersihkan secara aman bila ada di UAT
$removeStubFiles = [
  'bin/cron/CronJobRunner.php',
  'bin/cron/anonymize-inactive-accounts.php',
  'bin/cron/cart-retention.php',
  'bin/cron/daily-reconciliation.php',
  'bin/cron/delete-refund-bank-info.php',
  'bin/cron/log-retention.php',
  'bin/cron/poll-courier-status.php',
  'bin/cron/poll-pending-payments.php',
  'bin/cron/restore-test-reminder.php',
  'bin/cron/security-monitor.php',
  'bin/cron/stock-consistency-check.php',
  'bin/cron/stock-reservation-reconciliation.php',
];

file_put_contents($stageDir . '/replace-files.txt', implode("\n", $replaceFiles) . "\n");
file_put_contents($stageDir . '/assets.txt', implode("\n", array_keys($webAssets)) . "\n");
file_put_contents($stageDir . '/remove-stubs.txt', implode("\n", $removeStubFiles) . "\n");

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
$packageRoot = __DIR__;
$payloadDir = $packageRoot . '/payload';

// Pastikan prasyarat baseline (Security QA R3 / P5 SEO) sudah terpasang
$requiredBaseline = [
  'src/Http/SeoUrlRouter.php',
  'src/Http/ErrorResponder.php',
  'src/Domain/System/ProductionPreflightService.php',
  'deploy/php/StagingQueryRouting.php',
  'config/policy-release.php',
];
foreach ($requiredBaseline as $req)
{
  if (!is_file($releaseRoot . '/' . $req))
  {
    throw new RuntimeException('Prasyarat baseline UAT tidak ditemukan: ' . $req . '.');
  }
}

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
$changedRemove = [];

// 1. Siapkan berkas rilis yang diganti atau dibuat
$replaceList = array_filter(array_map('trim', file($packageRoot . '/replace-files.txt') ?: []));
foreach ($replaceList as $relative)
{
  $originalPath = $releaseRoot . '/' . $relative;
  $newContent = (string) file_get_contents($payloadDir . '/' . $relative);
  if (is_file($originalPath))
  {
    $original = (string) file_get_contents($originalPath);
    if ($original === $newContent)
    {
      continue;
    }
    $writeFile($backupDir . '/original/' . $relative, $original);
    $writeFile($backupDir . '/candidate/' . $relative, $newContent);
    $changedRelease[] = 'REPLACE:' . $relative;
  }
  else
  {
    $writeFile($backupDir . '/candidate/' . $relative, $newContent);
    $changedRelease[] = 'CREATE:' . $relative;
  }
}

// 2. Sinkronkan HANYA baris POLICY_VERSION=2026-12-31 pada config/.env tanpa menyentuh konfigurasi/rahasia lain
$envPath = $releaseRoot . '/config/.env';
if (is_file($envPath))
{
  $origEnv = (string) file_get_contents($envPath);
  if (preg_match('/^POLICY_VERSION=2026-12-31\r?$/m', $origEnv) !== 1)
  {
    $eol = str_contains($origEnv, "\r\n") ? "\r\n" : "\n";
    if (preg_match('/^POLICY_VERSION=.*$/m', $origEnv) === 1)
    {
      $newEnv = preg_replace('/^POLICY_VERSION=[^\r\n]*/m', 'POLICY_VERSION=2026-12-31', $origEnv, 1) ?? $origEnv;
    }
    else
    {
      $suffix = ($origEnv !== '' && !str_ends_with($origEnv, "\n")) ? $eol : '';
      $newEnv = $origEnv . $suffix . 'POLICY_VERSION=2026-12-31' . $eol;
    }
    if ($newEnv !== $origEnv)
    {
      $writeFile($backupDir . '/original/config/.env', $origEnv, 0600);
      $writeFile($backupDir . '/candidate/config/.env', $newEnv, 0600);
      $changedRelease[] = 'REPLACE:config/.env';
    }
  }
}

// 3. Jadwalkan pembersihan 12 berkas stub cron usang HANYA jika benar-benar stub kecil berisi exit(0)
$stubList = array_filter(array_map('trim', file($packageRoot . '/remove-stubs.txt') ?: []));
foreach ($stubList as $relative)
{
  $target = $releaseRoot . '/' . $relative;
  if (!is_file($target) || is_link($target))
  {
    continue;
  }
  $size = filesize($target);
  $raw = (string) file_get_contents($target);
  if ($size !== false && $size <= 400 && str_contains($raw, 'exit(0);'))
  {
    $writeFile($backupDir . '/removed-original/' . $relative, $raw);
    $changedRemove[] = $relative;
  }
}

// 4. Siapkan aset CSS berversi
$assetsList = array_filter(array_map('trim', file($packageRoot . '/assets.txt') ?: []));
foreach ($assetsList as $webRel)
{
  $content = (string) file_get_contents($payloadDir . '/web/' . $webRel);
  $writeFile($backupDir . '/assets/' . $webRel, $content, 0644);
}

$writeFile($backupDir . '/changed-release.txt', implode("\n", $changedRelease) . ($changedRelease !== [] ? "\n" : ''));
$writeFile($backupDir . '/changed-remove.txt', implode("\n", $changedRemove) . ($changedRemove !== [] ? "\n" : ''));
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
$tag = 'v20261231-policy-ops-r1';

require $releaseRoot . '/vendor/autoload.php';
require_once $releaseRoot . '/deploy/php/StagingQueryRouting.php';

if (is_file($releaseRoot . '/config/.env'))
{
  \RylvaGreen\Config\AppConfig::boot($releaseRoot . '/config/.env', preferFileForShipping: true);
}

// 1. Verifikasi PolicyRelease v2026-12-31 sinkron antara config/.env, config/policy-release.php, & halaman hukum HTML
$configuredPolicy = \RylvaGreen\Config\AppConfig::get('POLICY_VERSION', '');
$activePolicy = \RylvaGreen\Infrastructure\Security\PolicyRelease::activeVersion($releaseRoot, $configuredPolicy);
if ($activePolicy !== '2026-12-31')
{
  throw new RuntimeException('PolicyRelease aktif tidak sinkron dengan 2026-12-31 (configured=' . $configuredPolicy . ').');
}

// 2. Verifikasi pembaruan isi halaman publik (Privasi & FAQ Buket Kustom)
$privacyHtml = (string) file_get_contents($releaseRoot . '/public/pages/public/privacy-policy.html');
if (!str_contains($privacyHtml, 'rylvagreen.biz.id')
  || str_contains($privacyHtml, 'www.rylva.green')
  || str_contains($privacyHtml, 'SMS/WhatsApp'))
{
  throw new RuntimeException('Isi Kebijakan Privasi belum selaras dengan domain dan metode verifikasi aktual.');
}
$faqHtml = (string) file_get_contents($releaseRoot . '/public/pages/public/faq.html');
if (!str_contains($faqHtml, 'Buket Kustom') || !str_contains($faqHtml, 'bouquet-customizer'))
{
  throw new RuntimeException('FAQ #faq-7 belum memuat penjelasan fitur Buket Kustom aktif.');
}

// 3. Verifikasi aset CSS toast kiri-ke-kanan terpasang & dimuat SSR
$cssPath = "/assets/css/storefront/homepage.{$tag}.css";
if (!is_file($webRoot . $cssPath) || filesize($webRoot . $cssPath) === 0)
{
  throw new RuntimeException('Aset CSS toast kiri-ke-kanan belum terpasang: ' . $cssPath);
}
$cssBody = (string) file_get_contents($webRoot . $cssPath);
if (!str_contains($cssBody, 'rylvaToastFillLeftToRight') || !str_contains($cssBody, 'rylvaToastAccentLeft'))
{
  throw new RuntimeException('Aset CSS tidak memuat keyframe rylvaToastFillLeftToRight / rylvaToastAccentLeft.');
}
foreach (['/pages/public/home.html', '/pages/public/catalog.html'] as $logical)
{
  $html = (string) file_get_contents($releaseRoot . '/public' . $logical);
  $ssr = \StagingQueryRouting::response(
    new \RylvaGreen\Http\Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']),
    new \RylvaGreen\Http\Request('GET', $logical),
    \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
    $webRoot
  );
  if (!str_contains($ssr->body, $cssPath))
  {
    throw new RuntimeException('SSR ' . $logical . ' tidak memuat ' . $cssPath);
  }
}

// 4. Verifikasi alat operasional baru & pembersihan stub cron
foreach (['bin/backup-and-restore.php', 'bin/production-preflight.php'] as $cliRel)
{
  if (!is_file($releaseRoot . '/' . $cliRel))
  {
    throw new RuntimeException('Berkas CLI operasional tidak ditemukan: ' . $cliRel);
  }
}
$preflightSrc = (string) file_get_contents($releaseRoot . '/src/Domain/System/ProductionPreflightService.php');
if (!str_contains($preflightSrc, 'security.policy_release') || !str_contains($preflightSrc, 'allowSandboxPayment'))
{
  throw new RuntimeException('ProductionPreflightService belum memuat cek security.policy_release & allowSandboxPayment.');
}

foreach ([
  'bin/cron/CronJobRunner.php',
  'bin/cron/anonymize-inactive-accounts.php',
  'bin/cron/cart-retention.php',
  'bin/cron/daily-reconciliation.php',
  'bin/cron/delete-refund-bank-info.php',
  'bin/cron/log-retention.php',
  'bin/cron/poll-courier-status.php',
  'bin/cron/poll-pending-payments.php',
  'bin/cron/restore-test-reminder.php',
  'bin/cron/security-monitor.php',
  'bin/cron/stock-consistency-check.php',
  'bin/cron/stock-reservation-reconciliation.php',
] as $stubRel)
{
  if (is_file($releaseRoot . '/' . $stubRel))
  {
    throw new RuntimeException('Stub cron usang masih tersisa: ' . $stubRel);
  }
}

echo "VERIFY_POLICY_OPS_TOAST=OK\n";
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
  temporary="$(mktemp -- "$target.policyops.XXXXXXXX")"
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
backup="$(mktemp -d -- "$privateRoot/backup-policy-ops-toast.XXXXXXXX")"
installed=()
created=()
removed=()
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
    for ((index=${#removed[@]}-1; index>=0; index--)); do
      relative="${removed[$index]}"
      publish "$backup/removed-original/$relative" "$releaseRoot/$relative" 600 || status=3
    done
    for ((index=${#created[@]}-1; index>=0; index--)); do
      relative="${created[$index]}"
      rm -f -- "$releaseRoot/$relative" || status=3
    done
    for ((index=${#installed[@]}-1; index>=0; index--)); do
      relative="${installed[$index]}"
      publish "$backup/original/$relative" "$releaseRoot/$relative" 600 || status=3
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
"$phpBin" "$packageRoot/prepare.php" "$releaseRoot" "$backup" "$webRoot" "$activeReleaseId"
mapfile -t pendingRelease < "$backup/changed-release.txt"
mapfile -t pendingRemove < "$backup/changed-remove.txt"

for entry in "${pendingRelease[@]}"; do
  [[ -z "$entry" ]] && continue
  relative="${entry#*:}"
  if [[ "$relative" == *.php ]]; then
    "$phpBin" -l "$backup/candidate/$relative" >/dev/null
  fi
done

for relative in "${assets[@]}"; do
  [[ -z "$relative" ]] && continue
  [[ "$relative" =~ ^assets/(js|css)/[A-Za-z0-9_./-]+$ ]] || fail "Jalur aset tidak valid: $relative"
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

# 1. Terbitkan aset CSS berversi baru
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

# 2. Terbitkan berkas rilis yang dimodifikasi atau dibuat (termasuk sinkronisasi POLICY_VERSION di config/.env)
for entry in "${pendingRelease[@]}"; do
  [[ -z "$entry" ]] && continue
  kind="${entry%%:*}"
  relative="${entry#*:}"
  target="$releaseRoot/$relative"
  targetDir="$(dirname -- "$target")"
  if [[ ! -d "$targetDir" ]]; then
    install -d -m 700 -- "$targetDir"
  fi
  if [[ "$kind" == "REPLACE" ]]; then
    cmp -s -- "$backup/original/$relative" "$target" || fail "Berkas aktif berubah: $relative"
    publish "$backup/candidate/$relative" "$target" 600
    installed+=("$relative")
  else
    publish "$backup/candidate/$relative" "$target" 600
    created+=("$relative")
  fi
done

# 3. Bersihkan 12 berkas stub cron usang yang telah dicadangkan
for relative in "${pendingRemove[@]}"; do
  [[ -z "$relative" ]] && continue
  target="$releaseRoot/$relative"
  if [[ -f "$target" ]]; then
    cmp -s -- "$backup/removed-original/$relative" "$target" || fail "Berkas stub berubah: $relative"
    rm -f -- "$target"
    removed+=("$relative")
  fi
done

# 4. Verifikasi pasca-pasang
"$phpBin" "$packageRoot/verify.php" "$releaseRoot" "$webRoot"

if (( ${#installed[@]} == 0 && ${#created[@]} == 0 && ${#removed[@]} == 0 && ${#assetsInstalled[@]} == 0 )); then
  printf 'UPDATE_UAT=SUDAH_TERPASANG\n'
else
  printf 'UPDATE_UAT=OK\nRilis aktif: %s\nCadangan: %s\n' "${releaseRoot##*/}" "$backup"
fi

printf 'POLICY_OPS_TOAST_UAT=OK\n'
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
