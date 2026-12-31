<?php
declare(strict_types=1);

/**
 * Membangun paket rilis produksi mandiri & bersih (rylva-production-release-20261231-r1.zip):
 * - BEBAS berkas .env lokal, rahasia *.local.json, staging-access.php, sisa backup UAT, folder tests/ & tools/
 * - Memuat seluruh kode aplikasi produksi (src/, vendor/, bin/, config/ non-rahasia, database/, deploy/, public/pages/ teradaptasi)
 * - Memuat aset web produksi (web/assets/ dengan seluruh JS diadaptasi AST kecuali query-routing.js & vendor/konva.min.js)
 * - Menyertakan deploy-production.sh yang mendukung penggunaan ulang konfigurasi berjalan (--from-env=...)
 *   termasuk mode transisi Midtrans Sandbox (--allow-sandbox-payment) sambil mempertahankan seluruh kredensial aktif.
 */

$root = dirname(__DIR__, 2);
$packageName = 'rylva-production-release-20261231-r7';
$outBase = $root . '/storage/reports/production-release';
$stageDir = $outBase . '/' . $packageName;
$releaseDir = $stageDir . '/release';
$webDir = $stageDir . '/web';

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

$copyTree = static function (string $srcDir, string $dstDir, ?callable $filter = null) use ($copyFile): int
{
  if (!is_dir($srcDir))
  {
    throw new RuntimeException('Direktori sumber tidak ditemukan: ' . $srcDir);
  }
  $count = 0;
  $iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS)
  );
  foreach ($iterator as $info)
  {
    if (!$info->isFile())
    {
      continue;
    }
    $rel = ltrim(str_replace('\\', '/', substr($info->getPathname(), strlen($srcDir))), '/');
    if (str_contains($rel, '/.git/') || str_starts_with($rel, '.git/'))
    {
      continue;
    }
    if ($filter !== null && !$filter($rel))
    {
      continue;
    }
    $copyFile($info->getPathname(), $dstDir . '/' . $rel);
    $count++;
  }
  return $count;
};

$rmrf($stageDir);
if (!mkdir($releaseDir, 0755, true) || !mkdir($webDir, 0755, true))
{
  throw new RuntimeException('Gagal menyiapkan direktori staging rilis produksi.');
}

// 1. Salin composer metadata + src + vendor + bin + database + deploy
foreach (['composer.json', 'composer.lock'] as $metaFile)
{
  if (is_file($root . '/' . $metaFile))
  {
    $copyFile($root . '/' . $metaFile, $releaseDir . '/' . $metaFile);
  }
}

$copyTree($root . '/src', $releaseDir . '/src');
$copyTree($root . '/services', $releaseDir . '/services');
if (is_dir($root . '/templates'))
{
  $copyTree($root . '/templates', $releaseDir . '/templates');
}
$copyTree($root . '/vendor', $releaseDir . '/vendor');
$copyTree($root . '/bin', $releaseDir . '/bin');
$copyTree($root . '/database/migrations', $releaseDir . '/database/migrations');
if (is_dir($root . '/database/schema'))
{
  $copyTree($root . '/database/schema', $releaseDir . '/database/schema');
}
$copyTree(
  $root . '/deploy',
  $releaseDir . '/deploy',
  static fn (string $rel): bool => !str_ends_with($rel, '.local.json') && !str_contains($rel, '.env')
);

// 2. Salin config/ HANYA berkas non-rahasia berdasarkan allowlist ketat
$allowedConfigFiles = [
  '.env.example',
  '.env.staging.example',
  'app.php',
  'audit-privileges.example.json',
  'backend.example.json',
  'database.php',
  'deployment.example.json',
  'integrations.example.json',
  'integrations.php',
  'page-metadata.json',
  'parameters.php',
  'policy-release.php',
  'preview-pages.json',
  'routes.php',
  'security.php',
  'seo-routes.php',
  'shipping_config.php',
  'staff-bootstrap.example.json',
  'system-parameters.json',
];
foreach ($allowedConfigFiles as $cfg)
{
  if (is_file($root . '/config/' . $cfg))
  {
    $copyFile($root . '/config/' . $cfg, $releaseDir . '/config/' . $cfg);
  }
}

// 3. Salin public/index.php & public/api_shipping.php (bila ada) ke release/public/
foreach (['public/index.php', 'public/api_shipping.php'] as $pubPhp)
{
  if (is_file($root . '/' . $pubPhp))
  {
    $copyFile($root . '/' . $pubPhp, $releaseDir . '/' . $pubPhp);
  }
}

// 4. Siapkan kerangka folder storage kosong (akan disymlink ke shared/storage saat deploy)
foreach (['storage/logs', 'storage/uploads', 'storage/audit'] as $stDir)
{
  if (!mkdir($releaseDir . '/' . $stDir, 0755, true) && !is_dir($releaseDir . '/' . $stDir))
  {
    throw new RuntimeException('Gagal membuat kerangka storage: ' . $stDir);
  }
  file_put_contents($releaseDir . '/' . $stDir . '/.gitkeep', "");
}

// 5. Salin aset web publik (non-JS verbatim, lalu adaptasi AST seluruh JS non-vendor dalam 1 batch Node.js!)
if (is_file($root . '/public/favicon.ico'))
{
  $copyFile($root . '/public/favicon.ico', $webDir . '/favicon.ico');
}

$jsToAdapt = [];
$assetsIterator = new RecursiveIteratorIterator(
  new RecursiveDirectoryIterator($root . '/public/assets', FilesystemIterator::SKIP_DOTS)
);
foreach ($assetsIterator as $info)
{
  if (!$info->isFile())
  {
    continue;
  }
  $rel = ltrim(str_replace('\\', '/', substr($info->getPathname(), strlen($root . '/public/assets'))), '/');
  $dst = $webDir . '/assets/' . $rel;
  $isAdaptableJs = str_ends_with($rel, '.js')
    && $rel !== 'js/shared/query-routing.js'
    && !str_starts_with($rel, 'js/vendor/');
  if ($isAdaptableJs)
  {
    $jsToAdapt[] = [
      'src' => $info->getPathname(),
      'dst' => $dst,
    ];
  }
  else
  {
    $copyFile($info->getPathname(), $dst);
  }
}

// Kumpulkan seluruh HTML public/pages/**/*.html untuk adaptHtml() dalam batch Node.js yang sama
$htmlToAdapt = [];
$pagesIterator = new RecursiveIteratorIterator(
  new RecursiveDirectoryIterator($root . '/public/pages', FilesystemIterator::SKIP_DOTS)
);
foreach ($pagesIterator as $info)
{
  if (!$info->isFile() || !str_ends_with($info->getFilename(), '.html'))
  {
    continue;
  }
  $rel = ltrim(str_replace('\\', '/', substr($info->getPathname(), strlen($root . '/public/pages'))), '/');
  $htmlToAdapt[] = [
    'src' => $info->getPathname(),
    'dst' => $releaseDir . '/public/pages/' . $rel,
    'logicalPath' => '/pages/' . $rel,
  ];
}

// Jalankan batch adaptJavaScript + adaptHtml dalam 1 eksekusi Node.js cepat
$batchManifest = $outBase . '/.batch-adapt-manifest.json';
file_put_contents($batchManifest, json_encode([
  'js' => $jsToAdapt,
  'html' => $htmlToAdapt,
  'origin' => 'https://rylvagreen.biz.id',
], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

$batchNode = <<<'JS'
const fs = require('node:fs');
const path = require('node:path');
const { adaptJavaScript, adaptHtml } = require('./tools/maintenance/prepare-query-routing.cjs');
const spec = JSON.parse(fs.readFileSync(process.argv[1], 'utf8'));
for (const item of spec.js)
{
  fs.mkdirSync(path.dirname(item.dst), { recursive: true });
  fs.writeFileSync(item.dst, adaptJavaScript(fs.readFileSync(item.src, 'utf8')));
}
for (const item of spec.html)
{
  fs.mkdirSync(path.dirname(item.dst), { recursive: true });
  fs.writeFileSync(item.dst, adaptHtml(fs.readFileSync(item.src, 'utf8'), item.logicalPath, spec.origin));
}
JS;

$process = proc_open(
  ['node', '-e', $batchNode, $batchManifest],
  [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
  $pipes,
  $root
);
if (!is_resource($process))
{
  @unlink($batchManifest);
  throw new RuntimeException('Gagal menjalankan batch Node.js untuk adaptasi rilis produksi.');
}
fclose($pipes[0]);
$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$code = proc_close($process);
@unlink($batchManifest);
if ($code !== 0)
{
  throw new RuntimeException('Batch adaptasi produksi gagal: ' . trim((string) $stderr));
}

// Salin pula versi CSS & JS cache-busting agar browser langsung memuat toast, hover ringkas, keranjang, checkout, & admin batch kedaluwarsa
$copyFile($root . '/public/assets/css/storefront/homepage.css', $webDir . '/assets/css/storefront/homepage.v20261231-policy-ops-r1.css');
$copyFile($root . '/public/assets/css/storefront/homepage-header.css', $webDir . '/assets/css/storefront/homepage-header.v20261231-cart-stock-r6.css');
$copyFile($webDir . '/assets/js/storefront/homepage-header.js', $webDir . '/assets/js/storefront/homepage-header.v20261231-cart-stock-r6.js');
$copyFile($root . '/public/assets/css/storefront/cart.css', $webDir . '/assets/css/storefront/cart.v20261231-cart-stock-r6.css');
$copyFile($webDir . '/assets/js/storefront/cart.js', $webDir . '/assets/js/storefront/cart.v20261231-cart-stock-r6.js');
$copyFile($root . '/public/assets/css/storefront/checkout.css', $webDir . '/assets/css/storefront/checkout.v20261231-stock-ux-r5.css');
$copyFile($webDir . '/assets/js/storefront/checkout.js', $webDir . '/assets/js/storefront/checkout.v20261231-stock-ux-r5.js');
$copyFile($webDir . '/assets/js/storefront/product-detail.js', $webDir . '/assets/js/storefront/product-detail.v20261231-batch-expiry-r7.js');
$copyFile($root . '/public/assets/css/staff/catalog/products-backend.css', $webDir . '/assets/css/staff/catalog/products-backend.v20261231-batch-expiry-r7.css');
foreach (['products-entry', 'products-catalog-view', 'products-live-editor', 'products-editor', 'products-offers-workspace', 'products-backend'] as $staffMod)
{
  $copyFile($webDir . '/assets/js/staff/catalog/' . $staffMod . '.js', $webDir . '/assets/js/staff/catalog/' . $staffMod . '.v20261231-batch-expiry-r7.js');
}

// 6. Pemeriksaan keamanan build: ZERO berkas rahasia lokal, services/ShippingRateService ada, & PolicyRelease 2026-12-31 valid!
if (!is_file($releaseDir . '/services/ShippingRateService.php'))
{
  throw new RuntimeException('Berkas layanan ongkir services/ShippingRateService.php tidak ditemukan pada staging produksi.');
}
foreach ([
  'config/.env',
  'config/.env.testing',
  'config/backend.local.json',
  'config/deployment.local.json',
  'config/integrations.local.json',
  'config/staff-bootstrap.local.json',
  'config/staging-review.local.json',
  'config/staging-access.php',
] as $forbidden)
{
  if (is_file($releaseDir . '/' . $forbidden))
  {
    throw new RuntimeException('KEBOCORAN RAHASIA TERDETEKSI pada staging produksi: ' . $forbidden);
  }
}

require_once $root . '/vendor/autoload.php';
$policyOk = \RylvaGreen\Infrastructure\Security\PolicyRelease::activeVersion($releaseDir, '2026-12-31');
if ($policyOk !== '2026-12-31')
{
  throw new RuntimeException('PolicyRelease pada release/ produksi tidak sinkron dengan 2026-12-31.');
}

// Tentukan ID rilis deterministik berformat standar [0-9]{8}_[0-9]{6}_[a-f0-9]{8}
$contentSeed = hash_file('sha256', $releaseDir . '/config/policy-release.php')
  . hash_file('sha256', $releaseDir . '/config/routes.php')
  . hash_file('sha256', $releaseDir . '/src/Domain/Catalog/PublicCatalogRepository.php')
  . hash_file('sha256', $releaseDir . '/src/Domain/Catalog/StaffCatalogProjection.php')
  . hash_file('sha256', $releaseDir . '/src/Http/PageMetadata.php')
  . hash_file('sha256', $releaseDir . '/src/Domain/Catalog/CartService.php')
  . hash_file('sha256', $releaseDir . '/src/Domain/Stock/Services/FefoBatchAllocatorService.php')
  . hash_file('sha256', $releaseDir . '/src/Http/Controllers/Customer/CheckoutController.php')
  . hash_file('sha256', $releaseDir . '/services/ShippingRateService.php')
  . hash_file('sha256', $webDir . '/assets/css/storefront/cart.css');
$releaseId = '20261231_233500_' . substr(hash('sha256', $contentSeed), 0, 8);
file_put_contents($stageDir . '/RELEASE_ID', $releaseId . "\n");

// 7. Helper PHP untuk menyesuaikan .env produksi secara aman saat --from-env diberikan (tanpa mencetak rahasia!)
$prepareProdEnvPhp = <<<'PHP'
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc < 4)
{
  fwrite(STDERR, "Usage: php prepare-prod-env.php <sourceEnv> <targetEnv> <domain>\n");
  exit(1);
}

$sourceEnv = $argv[1];
$targetEnv = $argv[2];
$domain = strtolower(trim($argv[3]));
if (!is_file($sourceEnv))
{
  throw new RuntimeException('Berkas sumber .env tidak ditemukan.');
}
if (preg_match('/^[a-z0-9.-]+$/D', $domain) !== 1 || !str_contains($domain, '.'))
{
  throw new RuntimeException('Format domain tidak valid: ' . $domain);
}

$raw = (string) file_get_contents($sourceEnv);
$eol = str_contains($raw, "\r\n") ? "\r\n" : "\n";

$upsert = static function (string $content, string $key, string $value) use ($eol): string
{
  $pattern = '/^' . preg_quote($key, '/') . '=[^\r\n]*/m';
  if (preg_match($pattern, $content) === 1)
  {
    return preg_replace($pattern, $key . '=' . $value, $content, 1) ?? $content;
  }
  $suffix = ($content !== '' && !str_ends_with($content, "\n")) ? $eol : '';
  return $content . $suffix . $key . '=' . $value . $eol;
};

// Pertahankan URL_REWRITE_MODE=pretty bila sudah diset; bila masih query atau belum ada, set ke directory (aman di Nginx default)
$updated = $raw;
$isPretty = preg_match('/^URL_REWRITE_MODE=pretty\r?$/m', $updated) === 1;
if (preg_match('/^URL_REWRITE_MODE=(pretty|directory)\r?$/m', $updated) !== 1)
{
  $updated = $upsert($updated, 'URL_REWRITE_MODE', 'directory');
}

// Hanya sesuaikan identitas domain/lingkungan produksi + keamanan wajib; pertahankan DB, SMTP, Midtrans (termasuk Sandbox), RajaOngkir, Biteship, Turnstile, Google Client, & kunci kriptografi!
$updated = $upsert($updated, 'APP_ENV', 'production');
$updated = $upsert($updated, 'APP_DEBUG', 'false');
$updated = $upsert($updated, 'BACKEND_ENABLED', 'true');
$updated = $upsert($updated, 'APP_BASE_URL', 'https://' . $domain);
$googleCallback = $isPretty
  ? 'https://' . $domain . '/auth/google/callback'
  : 'https://' . $domain . '/index.php?route=%2Fauth%2Fgoogle%2Fcallback';
$updated = $upsert($updated, 'GOOGLE_REDIRECT_URI', $googleCallback);
$updated = $upsert($updated, 'POLICY_VERSION', '2026-12-31');
$updated = $upsert($updated, 'RATE_LIMIT_ENABLED', 'true');
$allowSandboxArg = in_array('--allow-sandbox-payment', array_slice($argv, 4), true);
if ($allowSandboxArg && preg_match('/^PAYMENT_MODE=sandbox\r?$/m', $updated) === 1)
{
  $updated = $upsert($updated, 'PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION', 'true');
}

$dir = dirname($targetEnv);
if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir))
{
  throw new RuntimeException('Gagal membuat direktori shared/config.');
}
$tmp = $targetEnv . '.tmp.' . bin2hex(random_bytes(4));
if (file_put_contents($tmp, $updated, LOCK_EX) === false || !chmod($tmp, 0600) || !rename($tmp, $targetEnv))
{
  @unlink($tmp);
  throw new RuntimeException('Gagal menulis shared/config/.env.');
}
echo "PROD_ENV_PREPARED=OK\n";
PHP;
file_put_contents($stageDir . '/prepare-prod-env.php', str_replace("\r\n", "\n", $prepareProdEnvPhp));

// 8. Installer Bash produksi (deploy-production.sh)
$deploySh = <<<'BASH'
#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

fail()
{
  printf '%s\n' "$*" >&2
  exit 1
}

[[ "$#" -ge 1 ]] || fail 'Gunakan: bash deploy-production.sh <accountRoot> [--domain=rylvagreen.biz.id] [--web-dir=rylvagreen.biz.id] [--from-env=/path/.env] [--allow-sandbox-payment] [--skip-preflight]'

packageRoot="$(cd -- "$(dirname -- "$0")" && pwd -P)"
accountRoot="$(realpath -- "$1")"
shift

domain="rylvagreen.biz.id"
webDirName=""
fromEnv=""
copyStorageFrom=""
allowSandboxPayment=0
skipPreflight=0
phpBin="${PHP_BIN:-/usr/bin/php}"

while [[ "$#" -gt 0 ]]; do
  case "$1" in
    --domain=*) domain="${1#*=}" ;;
    --web-dir=*) webDirName="${1#*=}" ;;
    --from-env=*) fromEnv="${1#*=}" ;;
    --copy-storage-from=*) copyStorageFrom="${1#*=}" ;;
    --allow-sandbox-payment) allowSandboxPayment=1 ;;
    --skip-preflight) skipPreflight=1 ;;
    *) fail "Argumen tidak dikenal: $1" ;;
  esac
  shift
done

[[ -n "$webDirName" ]] || webDirName="$domain"
privateRoot="$accountRoot/_rylva_green_private"
sharedRoot="$privateRoot/shared"
webRoot="$accountRoot/$webDirName"
releaseId="$(tr -d '\r\n' < "$packageRoot/RELEASE_ID")"
[[ "$releaseId" =~ ^[0-9]{8}_[0-9]{6}_[a-f0-9]{8}$ ]] || fail 'RELEASE_ID tidak valid.'
releaseRoot="$privateRoot/releases/$releaseId"

ensure_dir()
{
  local mode="$1"
  shift
  local dir
  for dir in "$@"; do
    mkdir -p -- "$dir"
    chmod "$mode" -- "$dir" 2>/dev/null || true
  done
}

printf 'Memverifikasi integritas SHA256SUMS paket produksi...\n'
(cd -- "$packageRoot" && sha256sum --check --quiet --strict SHA256SUMS)

ensure_dir 700 "$privateRoot" "$privateRoot/releases" "$sharedRoot" "$sharedRoot/config" "$sharedRoot/storage" "$sharedRoot/storage/logs" "$sharedRoot/storage/uploads" "$sharedRoot/storage/audit"
ensure_dir 755 "$webRoot"

lock="$privateRoot/deploy.lock"
mkdir -- "$lock" || fail 'Deploy produksi lain sedang berjalan.'

gatewayBackup=""
createdRelease=0
cleanup()
{
  local status=$?
  trap - EXIT INT TERM
  if (( status != 0 )); then
    if [[ -n "$gatewayBackup" && -f "$gatewayBackup" ]]; then
      cp -f -- "$gatewayBackup" "$webRoot/index.php" || true
      chmod 644 "$webRoot/index.php" || true
    fi
    printf 'Deploy produksi gagal (kode %d). Rilis sebelumnya tetap aman.\n' "$status" >&2
  fi
  rmdir -- "$lock" || true
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# 1. Siapkan shared/config/.env (pertahankan yang sudah ada atau kloning aman dari --from-env)
sharedEnv="$sharedRoot/config/.env"
if [[ -f "$sharedEnv" ]]; then
  printf 'Menggunakan berkas konfigurasi produksi yang sudah ada: %s\n' "$sharedEnv"
  # Pastikan POLICY_VERSION & flag transisi Midtrans Sandbox (bila diminta) sinkron tanpa mengubah rahasia lain
  cp -p -- "$sharedEnv" "$sharedEnv.bak.$(date -u +%Y%m%d_%H%M%S)"
  "$phpBin" -r '
    $f = $argv[1];
    $allowSb = ($argv[2] ?? "0") === "1";
    $raw = (string) file_get_contents($f);
    $eol = str_contains($raw, "\r\n") ? "\r\n" : "\n";
    $upsert = static function (string $c, string $k, string $v) use ($eol): string {
      $p = "/^" . preg_quote($k, "/") . "=[^\r\n]*/m";
      if (preg_match($p, $c) === 1) return preg_replace($p, $k . "=" . $v, $c, 1) ?? $c;
      return $c . ($c !== "" && !str_ends_with($c, "\n") ? $eol : "") . $k . "=" . $v . $eol;
    };
    $next = $upsert($raw, "POLICY_VERSION", "2026-12-31");
    if ($allowSb && preg_match("/^PAYMENT_MODE=sandbox\r?$/m", $next) === 1) {
      $next = $upsert($next, "PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION", "true");
    }
    if ($next !== $raw) { file_put_contents($f, $next, LOCK_EX); chmod($f, 0600); }
  ' "$sharedEnv" "$allowSandboxPayment"
elif [[ -n "$fromEnv" ]]; then
  [[ -f "$fromEnv" ]] || fail "Berkas --from-env tidak ditemukan: $fromEnv"
  envExtra=()
  if (( allowSandboxPayment == 1 )); then envExtra+=(--allow-sandbox-payment); fi
  "$phpBin" "$packageRoot/prepare-prod-env.php" "$fromEnv" "$sharedEnv" "$domain" "${envExtra[@]}"
else
  fail "Berkas $sharedEnv belum ada. Jalankan ulang dengan --from-env=/jalur/ke/.env atau salin terlebih dahulu dari release/config/.env.example."
fi

# 2. Pasang direktori rilis bersih (isolasi per rilis)
if [[ -d "$releaseRoot" ]]; then
  printf 'Direktori rilis %s sudah ada; memperbarui isi berkas kode...\n' "$releaseId"
fi
ensure_dir 700 "$releaseRoot"
cp -a -- "$packageRoot/release/." "$releaseRoot/"
createdRelease=1

# Tautkan shared .env dan shared storage ke dalam rilis aktif
rm -f -- "$releaseRoot/config/.env"
ln -s -- "$sharedEnv" "$releaseRoot/config/.env"
for sub in logs uploads audit; do
  rm -rf -- "$releaseRoot/storage/$sub"
  ln -s -- "$sharedRoot/storage/$sub" "$releaseRoot/storage/$sub"
done

# Salin non-destruktif media unggahan (foto produk, bukti pesanan/komplain) & jangkar audit
sourceStorage="$copyStorageFrom"
sourceShared=""
if [[ -z "$sourceStorage" && -n "$fromEnv" ]]; then
  candidateStorage="$(dirname -- "$(dirname -- "$fromEnv")")/storage"
  if [[ -d "$candidateStorage" ]]; then
    sourceStorage="$candidateStorage"
  fi
  candidateShared="$(dirname -- "$(dirname -- "$(dirname -- "$(dirname -- "$fromEnv")")")")/shared"
  if [[ -d "$candidateShared" ]]; then
    sourceShared="$candidateShared"
  fi
fi
if [[ -n "$sourceStorage" && -d "$sourceStorage" ]]; then
  for sub in uploads audit; do
    if [[ -d "$sourceStorage/$sub" ]] && [[ -n "$(ls -A "$sourceStorage/$sub" 2>/dev/null || true)" ]]; then
      cp -rn -- "$sourceStorage/$sub/." "$sharedRoot/storage/$sub/" 2>/dev/null || true
    fi
  done
  if [[ -z "$sourceShared" ]]; then
    candidateShared2="$(dirname -- "$(dirname -- "$(dirname -- "$sourceStorage")")")/shared"
    if [[ -d "$candidateShared2" ]]; then
      sourceShared="$candidateShared2"
    fi
  fi
  printf 'STORAGE_MEDIA_SYNCED=OK (%s)\n' "$sourceStorage"
fi
if [[ -n "$sourceShared" && -d "$sourceShared" ]]; then
  for mediaDir in catalog-media order-evidence complaint-evidence; do
    if [[ -d "$sourceShared/$mediaDir" ]] && [[ -n "$(ls -A "$sourceShared/$mediaDir" 2>/dev/null || true)" ]]; then
      ensure_dir 700 "$sharedRoot/$mediaDir"
      cp -rn -- "$sourceShared/$mediaDir/." "$sharedRoot/$mediaDir/" 2>/dev/null || true
    fi
  done
  printf 'SHARED_CATALOG_MEDIA_SYNCED=OK (%s)\n' "$sourceShared"
fi

# 3. Sinkronkan aset web publik (mempertahankan .well-known jika ada)
ensure_dir 755 "$webRoot/assets"
cp -a -- "$packageRoot/web/assets/." "$webRoot/assets/"
if [[ -f "$packageRoot/web/favicon.ico" ]]; then
  cp -f -- "$packageRoot/web/favicon.ico" "$webRoot/favicon.ico"
  chmod 644 -- "$webRoot/favicon.ico" 2>/dev/null || true
fi
find "$webRoot/assets" -type d -exec chmod 755 {} + 2>/dev/null || true
find "$webRoot/assets" -type f -exec chmod 644 {} + 2>/dev/null || true

# 4. Terbitkan gateway produksi webRoot/index.php secara atomik (dengan cadangan versi sebelumnya)
if [[ -f "$webRoot/index.php" ]]; then
  gatewayBackup="$privateRoot/index.php.bak.$(date -u +%Y%m%d_%H%M%S)"
  cp -p -- "$webRoot/index.php" "$gatewayBackup"
fi
gatewayTmp="$(mktemp -- "$webRoot/index.php.prod.XXXXXXXX")"
sed "s|__RYLVA_RELEASE_ID__|$releaseId|g" "$releaseRoot/deploy/php/ftp-production-front-controller.php" > "$gatewayTmp"
"$phpBin" -l "$gatewayTmp" >/dev/null
chmod 644 "$gatewayTmp"
mv -fT -- "$gatewayTmp" "$webRoot/index.php"

# 5. Sinkronkan rute direktori ramah SEO + robots.txt produksi + sitemap.xml
"$phpBin" "$releaseRoot/bin/sync-directory-routes.php" --install "$webRoot"

# 6. Verifikasi PolicyRelease v2026-12-31
"$phpBin" -r '
  require $argv[1] . "/vendor/autoload.php";
  RylvaGreen\Config\AppConfig::boot($argv[1] . "/config/.env");
  $v = RylvaGreen\Infrastructure\Security\PolicyRelease::activeVersion($argv[1], RylvaGreen\Config\AppConfig::get("POLICY_VERSION", ""));
  if ($v !== "2026-12-31") { fwrite(STDERR, "POLICY_RELEASE_MISMATCH\n"); exit(1); }
  echo "POLICY_RELEASE_VERIFIED=2026-12-31\n";
' "$releaseRoot"

# 7. Jalankan Production Preflight Gate (mendukung --allow-sandbox-payment selama dokumen Midtrans produksi menunggu verifikasi)
if (( skipPreflight == 0 )); then
  preflightArgs=(--mode=production "--web-root=$webRoot")
  if (( allowSandboxPayment == 1 )); then
    preflightArgs+=(--allow-sandbox-payment)
  fi
  "$phpBin" "$releaseRoot/bin/production-preflight.php" "${preflightArgs[@]}"
fi

printf 'DEPLOY_PRODUCTION=OK\n'
printf 'RELEASE_ID=%s\n' "$releaseId"
printf 'RELEASE_ROOT=%s\n' "$releaseRoot"
printf 'WEB_ROOT=%s\n' "$webRoot"
if [[ -n "$gatewayBackup" ]]; then
  printf 'GATEWAY_BACKUP=%s\n' "$gatewayBackup"
fi
BASH;
file_put_contents($stageDir . '/deploy-production.sh', str_replace("\r\n", "\n", $deploySh));

// 9. Hasilkan SHA256SUMS menyeluruh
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

// 10. Kemas ZIP lengkap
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
  'releaseId' => $releaseId,
  'zipPath' => $zipPath,
  'zipBytes' => filesize($zipPath),
  'zipSha256' => hash_file('sha256', $zipPath),
  'filesCount' => count($allFiles) + 1,
  'adaptedJsCount' => count($jsToAdapt),
  'adaptedHtmlCount' => count($htmlToAdapt),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
