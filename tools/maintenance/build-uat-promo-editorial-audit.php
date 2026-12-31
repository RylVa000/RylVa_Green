<?php
declare(strict_types=1);

/**
 * Membangun paket pembaruan inkremental UAT di atas baseline R3:
 * - Kartu Promo Beranda Editorial (Opsi A — Bingkai Kotak Membulat, 1/2/3 kartu + tablet + mobile)
 * - Tampilan otomatis harga nyata (termasuk harga coret) & periode terbatas WIB pada mode 1 & 2 kartu
 * - Penyelarasan pratinjau langsung Admin (/staf/produk) & tambahan foto bawaan buket/terrarium
 * - Perbaikan Audit Langkah 1:
 *   1) HTTP security headers pada Response.php (X-Frame-Options, Referrer-Policy, Permissions-Policy, HSTS HTTPS)
 *   2) Perbaikan keranjang live & tautan navigasi pada seluruh 11 halaman informasi publik (information-pages.js)
 *   3) Perbaikan pesan hapus keranjang live pada homepage-header.js
 *   4) Penghapusan tautan slug contoh 404 pada Panduan Perawatan live (care-guides.js & care-guide-detail.js)
 *   5) SSR live about.html -> rute /kategori/?domain=... & normalisasi aria-label Keranjang bebas "contoh"
 *   6) Guard PHP_SAPI CLI eksplisit pada bin/cron/poll-sandbox-payments.php
 */

$root = dirname(__DIR__, 2);
$packageName = 'rylva-uat-promo-editorial-audit-20261231-r2';
$assetTag = 'v20261231-promo-editorial-r1';
$outBase = $root . '/storage/reports/uat-promo-editorial-audit';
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

// Berkas PHP rilis yang diperbarui secara inkremental
$replaceFiles = [
  'src/Http/Response.php',
  'src/Domain/Catalog/HomepageOfferService.php',
  'deploy/php/StagingQueryRouting.php',
  'bin/cron/poll-sandbox-payments.php',
];

foreach ($replaceFiles as $relative)
{
  $copyFile($root . '/' . $relative, $payloadDir . '/' . $relative);
}

// Aset CSS berversi
$staticWebAssets = [
  'assets/css/storefront/homepage.' . $assetTag . '.css' => 'public/assets/css/storefront/homepage.css',
  'assets/css/staff/catalog/products-backend.' . $assetTag . '.css' => 'public/assets/css/staff/catalog/products-backend.css',
];

foreach ($staticWebAssets as $webRel => $srcRel)
{
  $copyFile($root . '/' . $srcRel, $payloadDir . '/web/' . $webRel);
}

// Aset JS berversi (diadaptasi AST via prepare-query-routing.cjs agar kompatibel mode directory/pretty/query)
$adaptedAssets = [
  'assets/js/storefront/homepage.' . $assetTag . '.js' => 'public/assets/js/storefront/homepage.js',
  'assets/js/storefront/homepage-header.' . $assetTag . '.js' => 'public/assets/js/storefront/homepage-header.js',
  'assets/js/storefront/information-pages.' . $assetTag . '.js' => 'public/assets/js/storefront/information-pages.js',
  'assets/js/storefront/care-guides.' . $assetTag . '.js' => 'public/assets/js/storefront/care-guides.js',
  'assets/js/storefront/care-guide-detail.' . $assetTag . '.js' => 'public/assets/js/storefront/care-guide-detail.js',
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

// Pastikan prasyarat baseline R3 (promo kartu beranda + SEO) sudah terpasang
$requiredBaseline = [
  'src/Domain/Catalog/HomepageOfferService.php',
  'src/Http/Controllers/PublicStore/HomepageOfferController.php',
  'src/Http/SeoUrlRouter.php',
  'deploy/php/StagingQueryRouting.php',
];
foreach ($requiredBaseline as $req)
{
  if (!is_file($releaseRoot . '/' . $req))
  {
    throw new RuntimeException('Prasyarat baseline R3 tidak ditemukan: ' . $req . '. Pasang paket rylva-uat-katalog-promo-seo-20261229-r3 terlebih dahulu.');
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

$replaceList = array_filter(array_map('trim', file($packageRoot . '/replace-files.txt') ?: []));
foreach ($replaceList as $relative)
{
  $originalPath = $releaseRoot . '/' . $relative;
  if (!is_file($originalPath))
  {
    throw new RuntimeException('Berkas baseline rilis tidak ditemukan: ' . $relative);
  }
  $original = (string) file_get_contents($originalPath);
  $newContent = (string) file_get_contents($payloadDir . '/' . $relative);
  if ($original === $newContent)
  {
    continue;
  }
  $writeFile($backupDir . '/original/' . $relative, $original);
  $writeFile($backupDir . '/candidate/' . $relative, $newContent);
  $changedRelease[] = $relative;
}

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
$tag = 'v20261231-promo-editorial-r1';

require $releaseRoot . '/vendor/autoload.php';
require_once $releaseRoot . '/deploy/php/StagingQueryRouting.php';

if (is_file($releaseRoot . '/config/.env'))
{
  \RylvaGreen\Config\AppConfig::boot($releaseRoot . '/config/.env', preferFileForShipping: true);
}

// 1. Verifikasi HTTP security headers pada src/Http/Response.php
$responseSource = (string) file_get_contents($releaseRoot . '/src/Http/Response.php');
foreach (['X-Frame-Options', 'Referrer-Policy', 'Permissions-Policy', 'Strict-Transport-Security'] as $hdr)
{
  if (!str_contains($responseSource, $hdr))
  {
    throw new RuntimeException('Header keamanan belum tersedia pada Response.php: ' . $hdr);
  }
}

// 2. Verifikasi builtin image editorial tambahan di HomepageOfferService
if (!isset(\RylvaGreen\Domain\Catalog\HomepageOfferService::BUILTIN_IMAGES['category-bouquet.webp'])
  || !isset(\RylvaGreen\Domain\Catalog\HomepageOfferService::BUILTIN_IMAGES['category-terrarium.webp']))
{
  throw new RuntimeException('Foto bawaan editorial buket/terrarium belum terdaftar di HomepageOfferService.');
}

// 3. Verifikasi guard CLI pada poll-sandbox-payments.php
$pollSandbox = (string) file_get_contents($releaseRoot . '/bin/cron/poll-sandbox-payments.php');
if (!str_contains($pollSandbox, 'PHP_SAPI'))
{
  throw new RuntimeException('Guard PHP_SAPI CLI belum terpasang pada bin/cron/poll-sandbox-payments.php.');
}

// 4. Verifikasi seluruh 13 aset berversi telah terpasang di webRoot
$expectedAssets = [
  "/assets/css/storefront/homepage.{$tag}.css",
  "/assets/css/staff/catalog/products-backend.{$tag}.css",
  "/assets/js/storefront/homepage.{$tag}.js",
  "/assets/js/storefront/homepage-header.{$tag}.js",
  "/assets/js/storefront/information-pages.{$tag}.js",
  "/assets/js/storefront/care-guides.{$tag}.js",
  "/assets/js/storefront/care-guide-detail.{$tag}.js",
  "/assets/js/staff/catalog/products-entry.{$tag}.js",
  "/assets/js/staff/catalog/products-catalog-view.{$tag}.js",
  "/assets/js/staff/catalog/products-live-editor.{$tag}.js",
  "/assets/js/staff/catalog/products-editor.{$tag}.js",
  "/assets/js/staff/catalog/products-offers-workspace.{$tag}.js",
  "/assets/js/staff/catalog/products-backend.{$tag}.js",
];
foreach ($expectedAssets as $assetPath)
{
  if (!is_file($webRoot . $assetPath) || filesize($webRoot . $assetPath) === 0)
  {
    throw new RuntimeException('Aset web belum terpasang: ' . $assetPath);
  }
}

// 5. Verifikasi SSR Beranda, Tentang Kami, Panduan Perawatan, dan Admin Produk
$renderSsr = static function (string $logical) use ($releaseRoot, $webRoot): string
{
  $html = (string) file_get_contents($releaseRoot . '/public' . $logical);
  $res = \StagingQueryRouting::response(
    new \RylvaGreen\Http\Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']),
    new \RylvaGreen\Http\Request('GET', $logical),
    \RylvaGreen\Http\SeoUrlRouter::MODE_DIRECTORY,
    $webRoot
  );
  return $res->body;
};

$homeBody = $renderSsr('/pages/public/home.html');
foreach ([
  "/assets/css/storefront/homepage.{$tag}.css",
  "/assets/js/storefront/homepage.{$tag}.js",
  "/assets/js/storefront/homepage-header.{$tag}.js",
] as $needle)
{
  if (!str_contains($homeBody, $needle))
  {
    throw new RuntimeException('SSR Beranda tidak memuat aset berversi baru: ' . $needle);
  }
}

$aboutBody = $renderSsr('/pages/public/about.html');
foreach ([
  "/assets/js/storefront/information-pages.{$tag}.js",
  "/assets/js/storefront/homepage-header.{$tag}.js",
  '/kategori/?domain=TANAMAN_HIAS',
  '/kategori/?domain=ALAT_BERKEBUN',
  'aria-label="Keranjang"',
] as $needle)
{
  if (!str_contains($aboutBody, $needle))
  {
    throw new RuntimeException('SSR Tentang Kami tidak memuat perbaikan audit wajib: ' . $needle);
  }
}
if (str_contains($aboutBody, '2 produk contoh') || str_contains($aboutBody, 'category=plants'))
{
  throw new RuntimeException('SSR Tentang Kami masih menyisakan label atau tautan contoh.');
}

$careBody = $renderSsr('/pages/public/care-guides.html');
if (!str_contains($careBody, "/assets/js/storefront/care-guides.{$tag}.js") || str_contains($careBody, '2 produk contoh'))
{
  throw new RuntimeException('SSR Panduan Perawatan tidak memuat aset berversi atau masih mengandung label contoh.');
}

$careDetailBody = $renderSsr('/pages/public/care-guide-detail.html');
if (!str_contains($careDetailBody, "/assets/js/storefront/care-guide-detail.{$tag}.js"))
{
  throw new RuntimeException('SSR Detail Panduan Perawatan tidak memuat aset berversi.');
}

$adminProdBody = $renderSsr('/pages/staff/products.html');
foreach ([
  "/assets/js/staff/catalog/products-entry.{$tag}.js",
  "/assets/css/staff/catalog/products-backend.{$tag}.css",
] as $needle)
{
  if (!str_contains($adminProdBody, $needle))
  {
    throw new RuntimeException('SSR Admin Produk tidak memuat aset berversi: ' . $needle);
  }
}

echo "VERIFY_EDITORIAL_AUDIT=OK\n";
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
  temporary="$(mktemp -- "$target.promoed.XXXXXXXX")"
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
backup="$(mktemp -d -- "$privateRoot/backup-promo-editorial-audit.XXXXXXXX")"
installed=()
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

# 2. Terbitkan berkas rilis yang dimodifikasi
for relative in "${pending[@]}"; do
  [[ -z "$relative" ]] && continue
  target="$releaseRoot/$relative"
  cmp -s -- "$backup/original/$relative" "$target" || fail "Berkas aktif berubah: $relative"
  publish "$backup/candidate/$relative" "$target" 600
  installed+=("$relative")
done

# 3. Verifikasi pasca-pasang
"$phpBin" "$packageRoot/verify.php" "$releaseRoot" "$webRoot"

if (( ${#installed[@]} == 0 && ${#assetsInstalled[@]} == 0 )); then
  printf 'UPDATE_UAT=SUDAH_TERPASANG\n'
else
  printf 'UPDATE_UAT=OK\nRilis aktif: %s\nCadangan: %s\n' "${releaseRoot##*/}" "$backup"
fi

printf 'PROMO_EDITORIAL_AUDIT_UAT=OK\n'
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
