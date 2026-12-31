<?php
declare(strict_types=1);

/**
 * Membangun paket pembaruan inkremental UAT penguatan keamanan QA 14/14 + halaman status kustom (400/403/404/500/503):
 * 1) Header Clickjacking modern `Content-Security-Policy: frame-ancestors 'self'` (src/Http/Response.php)
 * 2) Validasi fuzzing null byte, UTF-8 rusak, dan kedalaman struktur pada query & JSON (src/Http/Request.php)
 * 3) Sanitasi ketat anti-Open-Redirect `returnTo` di server (src/Http/SeoUrlRouter.php) & klien (query-routing.js, catalog-publishing-adapter.js)
 * 4) Halaman status kustom 400/403/404/500/503 dengan `data-backend-enabled="true"` dan negosiasi HTML/JSON yang tepat (ErrorResponder.php, ftp-front-controller.php, public/index.php)
 * 5) Contoh konfigurasi Nginx dengan `server_tokens off;` dan `error_page 403/404/500/502/503/504`
 */

$root = dirname(__DIR__, 2);
$packageName = 'rylva-uat-security-qa-20261231-r3';
$assetTag = 'v20261231-sec-qa-r3';
$outBase = $root . '/storage/reports/uat-security-qa';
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

// Berkas rilis yang diperbarui secara inkremental
$replaceFiles = [
  'src/Http/Response.php',
  'src/Http/Request.php',
  'src/Http/SeoUrlRouter.php',
  'src/Http/ErrorResponder.php',
  'src/Http/PageMetadata.php',
  'deploy/php/StagingQueryRouting.php',
  'deploy/php/ftp-front-controller.php',
  'public/index.php',
  'deploy/hosting-admin/nginx-routing.conf.example',
  'deploy/hosting-teacher/nginx-rewrite.conf.example',
];

foreach ($replaceFiles as $relative)
{
  $copyFile($root . '/' . $relative, $payloadDir . '/' . $relative);
}

// Aset non-adaptasi (CSS berversi + query-routing.js sendiri yang merupakan modul router)
$verbatimWebAssets = [
  'assets/css/storefront/homepage.' . $assetTag . '.css' => 'public/assets/css/storefront/homepage.css',
  'assets/js/shared/query-routing.' . $assetTag . '.js' => 'public/assets/js/shared/query-routing.js',
];

foreach ($verbatimWebAssets as $webRel => $srcRel)
{
  $copyFile($root . '/' . $srcRel, $payloadDir . '/web/' . $webRel);
}

// Aset JS berversi yang diadaptasi AST agar kompatibel dengan mode directory/pretty/query
$adaptedAssets = [
  'assets/js/storefront/storefront-shell.' . $assetTag . '.js' => 'public/assets/js/storefront/storefront-shell.js',
  'assets/js/storefront/catalog-publishing-adapter.' . $assetTag . '.js' => 'public/assets/js/storefront/catalog-publishing-adapter.js',
  'assets/js/storefront/public-catalog.' . $assetTag . '.js' => 'public/assets/js/storefront/public-catalog.js',
  'assets/js/storefront/product-detail.' . $assetTag . '.js' => 'public/assets/js/storefront/product-detail.js',
  'assets/js/storefront/wishlist.' . $assetTag . '.js' => 'public/assets/js/storefront/wishlist.js',
  'assets/js/storefront/homepage.' . $assetTag . '.js' => 'public/assets/js/storefront/homepage.js',
  'assets/js/storefront/bouquet-customizer.' . $assetTag . '.js' => 'public/assets/js/storefront/bouquet-customizer.js',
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

$allAssets = array_keys([...$verbatimWebAssets, ...$adaptedAssets]);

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
$activeReleaseId = trim($argv[4]);
$packageRoot = __DIR__;
$payloadDir = $packageRoot . '/payload';

// Pastikan prasyarat baseline (Promo Editorial & Audit R2 / SEO P5) sudah terpasang
$requiredBaseline = [
  'src/Http/SeoUrlRouter.php',
  'src/Http/ErrorResponder.php',
  'deploy/php/StagingQueryRouting.php',
  'deploy/php/ftp-front-controller.php',
];
foreach ($requiredBaseline as $req)
{
  if (!is_file($releaseRoot . '/' . $req))
  {
    throw new RuntimeException('Prasyarat baseline UAT tidak ditemukan: ' . $req . '.');
  }
}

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

// Perbarui webRoot/index.php agar mewarisi perbaikan negosiasi error JSON/HTML di ftp-front-controller.php
$gatewayOrig = (string) file_get_contents($webRoot . '/index.php');
$frontTemplate = (string) file_get_contents($payloadDir . '/deploy/php/ftp-front-controller.php');
$gatewayNew = str_replace(
  '/_rylva_green_private/releases/__RYLVA_RELEASE_ID__',
  '/_rylva_green_uat/releases/' . $activeReleaseId,
  $frontTemplate
);
if (!str_contains($gatewayNew, '/_rylva_green_uat/releases/' . $activeReleaseId))
{
  throw new RuntimeException('Gagal menyusun gateway webRoot/index.php untuk rilis aktif.');
}
if ($gatewayNew !== $gatewayOrig)
{
  $writeFile($backupDir . '/web-original/index.php', $gatewayOrig);
  $writeFile($backupDir . '/web-candidate/index.php', $gatewayNew);
  $changedWeb[] = 'index.php';
}

$assetsList = array_filter(array_map('trim', file($packageRoot . '/assets.txt') ?: []));
foreach ($assetsList as $webRel)
{
  $content = (string) file_get_contents($payloadDir . '/web/' . $webRel);
  $writeFile($backupDir . '/assets/' . $webRel, $content);
}

$writeFile($backupDir . '/changed-release.txt', implode("\n", $changedRelease) . ($changedRelease !== [] ? "\n" : ''));
$writeFile($backupDir . '/changed-web.txt', implode("\n", $changedWeb) . ($changedWeb !== [] ? "\n" : ''));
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
$tag = 'v20261231-sec-qa-r3';

require $releaseRoot . '/vendor/autoload.php';
require_once $releaseRoot . '/deploy/php/StagingQueryRouting.php';

if (is_file($releaseRoot . '/config/.env'))
{
  \RylvaGreen\Config\AppConfig::boot($releaseRoot . '/config/.env', preferFileForShipping: true);
}

// 1. Verifikasi header keamanan termasuk CSP frame-ancestors 'self' pada Response.php
$responseSource = (string) file_get_contents($releaseRoot . '/src/Http/Response.php');
foreach (['X-Frame-Options', "Content-Security-Policy", "frame-ancestors 'self'", 'Referrer-Policy', 'Permissions-Policy', 'Strict-Transport-Security'] as $hdr)
{
  if (!str_contains($responseSource, $hdr))
  {
    throw new RuntimeException('Header keamanan belum tersedia pada Response.php: ' . $hdr);
  }
}

// 2. Verifikasi validasi fuzzing query & JSON pada Request.php
$requestSource = (string) file_get_contents($releaseRoot . '/src/Http/Request.php');
if (!str_contains($requestSource, 'assertSafeQuery') || !str_contains($requestSource, 'assertSafeJsonValue'))
{
  throw new RuntimeException('Validasi fuzzing null byte / UTF-8 belum terpasang pada Request.php.');
}

// 3. Verifikasi anti-Open-Redirect pada SeoUrlRouter
foreach (['https://evil.test', '//evil.test', '/\\evil.test', 'javascript:alert(1)'] as $evil)
{
  $resolved = \RylvaGreen\Http\SeoUrlRouter::resolveIncoming(
    new \RylvaGreen\Http\Request('GET', '/pages/auth/customer-login.html', ['returnTo' => $evil]),
    \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY
  );
  if (isset($resolved['request']->query['returnTo']) || $resolved['redirect'] !== '/masuk/')
  {
    throw new RuntimeException('SeoUrlRouter gagal membuang returnTo eksternal: ' . $evil);
  }
}
$safeReturn = \RylvaGreen\Http\SeoUrlRouter::publicUrl(
  '/pages/auth/customer-login.html?returnTo=%2Fpages%2Fcustomer%2Faccount.html',
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY
);
if ($safeReturn !== '/masuk/?returnTo=%2Fakun%2F')
{
  throw new RuntimeException('SeoUrlRouter tidak mempertahankan returnTo lokal yang sah: ' . $safeReturn);
}

// 4. Verifikasi ErrorResponder untuk status 400/403/404/500/503 (HTML & JSON)
$responder = new \RylvaGreen\Http\ErrorResponder($releaseRoot);
foreach ([
  400 => 'Kode 400',
  403 => 'Kode 403',
  404 => 'Kode 404',
  500 => 'Kode 500',
  503 => 'Kode 503',
] as $status => $marker)
{
  $htmlRes = $responder->respond($status, 'HTTP_' . $status, 'Uji', 'verify01', false);
  if ($htmlRes->status !== $status || !str_contains($htmlRes->body, $marker))
  {
    throw new RuntimeException('ErrorResponder gagal merender HTML status kustom: ' . $status);
  }
  $jsonRes = $responder->respond($status, 'HTTP_' . $status, 'Uji', 'verify01', true);
  if ($jsonRes->status !== $status || !str_starts_with($jsonRes->headers['Content-Type'] ?? '', 'application/json'))
  {
    throw new RuntimeException('ErrorResponder gagal merender JSON status: ' . $status);
  }
}

// 4b. Verifikasi penuh StagingQueryRouting::resolve() + Kernel::handle() + PageMetadata (tanpa redirect ke Beranda)
if (is_file($releaseRoot . '/config/routes.php'))
{
  $routes = require $releaseRoot . '/config/routes.php';
  $kernel = new \RylvaGreen\Http\Kernel($routes, $responder);
  foreach ([
    ['/pages/public/error-403.html', 403, 'Kode 403', '403 — Akses tidak diizinkan'],
    ['/kt', 404, 'Kode 404', '404 — Halaman tidak ditemukan'],
    ['/pages/public/error-500.html', 500, 'Kode 500', '500 — Terjadi gangguan sementara'],
    ['/pages/public/maintenance.html', 503, 'Kode 503', '503 — Kami sedang merawat situs'],
  ] as [$logicalTarget, $expectedStatus, $expectedCode, $expectedTitle])
  {
    $incoming = new \RylvaGreen\Http\Request('GET', '/index.php', ['route' => $logicalTarget]);
    $resolved = \StagingQueryRouting::resolve($incoming, \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY);
    if ($resolved['redirect'] !== null)
    {
      throw new RuntimeException('Rute error ' . $expectedStatus . ' malah dialihkan ke ' . $resolved['redirect']);
    }
    $kernelRes = \StagingQueryRouting::response(
      $kernel->handle($resolved['request']),
      $resolved['request'],
      $resolved['mode'],
      $webRoot
    );
    if ($kernelRes->status !== $expectedStatus || isset($kernelRes->headers['Location']))
    {
      throw new RuntimeException('Kernel gagal melayani status ' . $expectedStatus . ' (dapat ' . $kernelRes->status
        . ', Location=' . ($kernelRes->headers['Location'] ?? '-') . ').');
    }
    if (!str_contains($kernelRes->body, $expectedCode) || !str_contains($kernelRes->body, $expectedTitle))
    {
      throw new RuntimeException('HTML status ' . $expectedStatus . ' tidak memuat kode/judul kustom yang benar.');
    }
  }
  $badReqMeta = \RylvaGreen\Http\PageMetadata::describe(new \RylvaGreen\Http\Request('GET', '/index.php'), 400);
  if (!str_contains((string) ($badReqMeta['title'] ?? ''), '400'))
  {
    throw new RuntimeException('PageMetadata belum memetakan judul khusus status 400.');
  }
}

// 5. Verifikasi gateway webRoot/index.php tetap menunjuk ke rilis UAT dan memuat perbaikan accept JSON
$gatewayBody = (string) file_get_contents($webRoot . '/index.php');
if (!str_contains($gatewayBody, '/_rylva_green_uat/releases/') || !str_contains($gatewayBody, 'route=%2Fapi%2F'))
{
  throw new RuntimeException('Gateway webRoot/index.php tidak valid pasca-pembaruan.');
}

// 6. Verifikasi aset CSS & JS berversi terpasang & dimuat oleh SSR
$expectedAssets = [
  "/assets/css/storefront/homepage.{$tag}.css",
  "/assets/js/shared/query-routing.{$tag}.js",
  "/assets/js/storefront/storefront-shell.{$tag}.js",
  "/assets/js/storefront/catalog-publishing-adapter.{$tag}.js",
  "/assets/js/storefront/public-catalog.{$tag}.js",
  "/assets/js/storefront/product-detail.{$tag}.js",
  "/assets/js/storefront/wishlist.{$tag}.js",
  "/assets/js/storefront/homepage.{$tag}.js",
  "/assets/js/storefront/bouquet-customizer.{$tag}.js",
];
foreach ($expectedAssets as $assetPath)
{
  if (!is_file($webRoot . $assetPath) || filesize($webRoot . $assetPath) === 0)
  {
    throw new RuntimeException('Aset web belum terpasang: ' . $assetPath);
  }
}

$loginHtml = (string) file_get_contents($releaseRoot . '/public/pages/auth/customer-login.html');
$ssrLogin = \StagingQueryRouting::response(
  new \RylvaGreen\Http\Response($loginHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/auth/customer-login.html'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
  $webRoot
);
if (!str_contains($ssrLogin->body, "/assets/js/shared/query-routing.{$tag}.js"))
{
  throw new RuntimeException('SSR halaman masuk tidak memuat query-routing versi terbaru.');
}

$detailHtml = (string) file_get_contents($releaseRoot . '/public/pages/public/product-detail.html');
$ssrDetail = \StagingQueryRouting::response(
  new \RylvaGreen\Http\Response($detailHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/public/product-detail.html'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
  $webRoot
);
if (!str_contains($ssrDetail->body, "/assets/js/storefront/catalog-publishing-adapter.{$tag}.js")
  || !str_contains($ssrDetail->body, "/assets/js/storefront/product-detail.{$tag}.js"))
{
  throw new RuntimeException('SSR detail produk tidak memuat skrip versi terbaru.');
}

$catalogHtml = (string) file_get_contents($releaseRoot . '/public/pages/public/catalog.html');
$ssrCatalog = \StagingQueryRouting::response(
  new \RylvaGreen\Http\Response($catalogHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/public/catalog.html'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
  $webRoot
);
if (!str_contains($ssrCatalog->body, "/assets/js/storefront/public-catalog.{$tag}.js")
  || !str_contains($ssrCatalog->body, "/assets/js/storefront/storefront-shell.{$tag}.js")
  || !str_contains($ssrCatalog->body, "/assets/css/storefront/homepage.{$tag}.css"))
{
  throw new RuntimeException('SSR katalog tidak memuat aset toast & katalog versi terbaru.');
}

$wishlistHtml = (string) file_get_contents($releaseRoot . '/public/pages/customer/wishlist.html');
$ssrWishlist = \StagingQueryRouting::response(
  new \RylvaGreen\Http\Response($wishlistHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new \RylvaGreen\Http\Request('GET', '/pages/customer/wishlist.html'),
  \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
  $webRoot
);
if (!str_contains($ssrWishlist->body, "/assets/js/storefront/wishlist.{$tag}.js"))
{
  throw new RuntimeException('SSR wishlist tidak memuat wishlist versi terbaru.');
}

$toastCss = (string) file_get_contents($webRoot . "/assets/css/storefront/homepage.{$tag}.css");
$toastJs = (string) file_get_contents($webRoot . "/assets/js/storefront/storefront-shell.{$tag}.js");
if (!str_contains($toastCss, 'rylvaToastSweepX') || !str_contains($toastCss, '.home-toast-fill')
  || !str_contains($toastJs, 'RylvaStorefrontToast') || !str_contains($toastJs, 'syncFillOverlay'))
{
  throw new RuntimeException('Aset animasi horizontal .home-toast belum terpasang lengkap pada paket r3.');
}

echo "VERIFY_SECURITY_QA_HARDENING=OK\n";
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
  temporary="$(mktemp -- "$target.secqa.XXXXXXXX")"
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
backup="$(mktemp -d -- "$privateRoot/backup-security-qa.XXXXXXXX")"
installed=()
created=()
webInstalled=()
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
    for ((index=${#webInstalled[@]}-1; index>=0; index--)); do
      relative="${webInstalled[$index]}"
      if [[ -f "$backup/web-original/$relative" ]]; then
        publish "$backup/web-original/$relative" "$webRoot/$relative" 644 || status=3
      else
        rm -f -- "$webRoot/$relative" || status=3
      fi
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
mapfile -t pendingWeb < "$backup/changed-web.txt"

for entry in "${pendingRelease[@]}"; do
  [[ -z "$entry" ]] && continue
  relative="${entry#*:}"
  if [[ "$relative" == *.php ]]; then
    "$phpBin" -l "$backup/candidate/$relative" >/dev/null
  fi
done

for relative in "${pendingWeb[@]}"; do
  [[ -z "$relative" ]] && continue
  if [[ "$relative" == *.php ]]; then
    "$phpBin" -l "$backup/web-candidate/$relative" >/dev/null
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

# 1. Terbitkan aset web berversi baru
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

# 2. Terbitkan berkas rilis yang dimodifikasi atau dibuat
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

# 3. Terbitkan gateway webRoot/index.php
for relative in "${pendingWeb[@]}"; do
  [[ -z "$relative" ]] && continue
  target="$webRoot/$relative"
  if [[ -f "$backup/web-original/$relative" ]]; then
    cmp -s -- "$backup/web-original/$relative" "$target" || fail "Berkas web aktif berubah: $relative"
  fi
  publish "$backup/web-candidate/$relative" "$target" 644
  webInstalled+=("$relative")
done

# 4. Verifikasi pasca-pasang
"$phpBin" "$packageRoot/verify.php" "$releaseRoot" "$webRoot"

if (( ${#installed[@]} == 0 && ${#created[@]} == 0 && ${#webInstalled[@]} == 0 && ${#assetsInstalled[@]} == 0 )); then
  printf 'UPDATE_UAT=SUDAH_TERPASANG\n'
else
  printf 'UPDATE_UAT=OK\nRilis aktif: %s\nCadangan: %s\n' "${releaseRoot##*/}" "$backup"
fi

printf 'SECURITY_QA_HARDENING_UAT=OK\n'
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
