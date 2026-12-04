<?php
declare(strict_types=1);

use RylvaGreen\Infrastructure\Database\UatMigrationPlan;

// Offline preparation only: no environment, password, database or hosting connection is loaded.
if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$options = getopt('', ['database:', 'output:']);
$databaseName = $options['database'] ?? '';
$relativeOutput = $options['output'] ?? '';
if (!str_starts_with($relativeOutput, 'storage/reports/')
  || strpbrk($relativeOutput, "\\\0\r\n:") !== false
  || preg_match('~(?:^|/)\.\.?(/|$)|//~', $relativeOutput))
{
  throw new InvalidArgumentException('Choose a new relative folder inside storage/reports.');
}
$directory = $root . '/' . rtrim($relativeOutput, '/');
$parent = realpath(dirname($directory));
$reportsRoot = realpath($root . '/storage/reports');
$normalizePath = static fn (string $path): string => strtolower(str_replace('\\', '/', $path));
if ($parent === false || $reportsRoot === false
  || !str_starts_with($normalizePath($parent) . '/', $normalizePath($reportsRoot) . '/')
  || file_exists($directory) || is_link($directory))
{
  throw new RuntimeException('The parent must exist inside reports and the output folder must be new.');
}
$scripts = UatMigrationPlan::scripts($root, $databaseName);
mkdir($directory, 0700);
$files = [];
foreach ($scripts as $filename => $content)
{
  $files['migrasi-' . $filename] = $content;
}
$files['preflight-setelah-migrasi.sql'] = str_replace(
  ['`berryl_rylva_green`', "'berryl_rylva_green'"],
  ['`' . $databaseName . '`', "'" . $databaseName . "'"],
  file_get_contents($root . '/deploy/hosting-self-service/preflight-hosting-uat.sql')
);
$files['README.txt'] = "Profil shared-account-uat; persiapan lokal, bukan eksekusi hosting.\n"
  . 'Target database: ' . $databaseName . ".\n"
  . "Prasyarat: backup telah diekspor, maintenance HTTP 503, tidak ada penulis/worker aktif.\n"
  . "Inventaris pemilik: 0002 sudah ada; 0003-0005 belum ada; enam temuan stok 0; audit kosong.\n"
  . "Buka phpMyAdmin tab SQL. Tempel satu berkas migrasi utuh pada satu waktu.\n"
  . "Urutan: migrasi-0003, kemudian migrasi-0004, kemudian migrasi-0005.\n"
  . "Jangan ulang 0002, jangan impor skema awal, jangan gabungkan langkah saat ada error.\n"
  . "0005 memakai DELIMITER; salin seluruh berkas. Akun sendiri menjadi DEFINER bawaan.\n"
  . "Jika error, berhenti dan kirim error pertama; jangan ulang seluruh migrasi.\n"
  . "DDL parsial tetap mungkin, walaupun data tidak otomatis dihapus.\n"
  . "Sesudah ketiganya sukses, jalankan preflight-setelah-migrasi.sql.\n"
  . "Harapan: 0002-0005 PRESENT dan enam jumlahMasalah 0. Audit tetap 0 sebelum UAT.\n"
  . "Pertahankan HTTP 503. Installer/aktivasi/jangkar/cron ditangani setelah hasil diperiksa.\n"
  . "ZIP aplikasi lama tidak ditimpa; paket SQL ini tidak memuat .env atau password.\n";
$hashes = [];
foreach ($files as $filename => $content)
{
  if (file_put_contents($directory . '/' . $filename, $content) !== strlen($content))
  {
    throw new RuntimeException('A prepared file could not be written.');
  }
  $hashes[$filename] = hash('sha256', $content);
}
$manifest = ['profile' => 'shared-account-uat', 'database' => $databaseName,
  'runOrder' => array_keys($scripts), 'files' => $hashes, 'containsCredentials' => false,
  'productionAuditIsolation' => false, 'databaseOperations' => 0, 'remoteOperations' => 0];
$files['manifest.json'] = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
file_put_contents($directory . '/manifest.json', $files['manifest.json']);
$archivePath = $directory . '.zip';
if (file_exists($archivePath))
{
  throw new RuntimeException('Do not overwrite an issued archive.');
}
$archive = new PharData($archivePath, 0, null, Phar::ZIP);
foreach ($files as $filename => $content)
{
  $archive->addFromString($filename, $content);
}
$archive->compressFiles(Phar::GZ);
unset($archive);
$verify = new PharData($archivePath);
foreach ($files as $filename => $content)
{
  if (hash('sha256', $verify[$filename]->getContent()) !== hash('sha256', $content)
    || hash_file('sha256', $directory . '/' . $filename) !== hash('sha256', $content))
  {
    throw new RuntimeException('The prepared migration failed read-back verification.');
  }
}
$report = ['passed' => true, ...$manifest, 'directory' => str_replace('\\', '/', $directory),
  'archive' => str_replace('\\', '/', $archivePath), 'sha256' => hash_file('sha256', $archivePath)];
file_put_contents($archivePath . '.sha256', $report['sha256'] . '  ' . basename($archivePath) . "\n");
file_put_contents($root . '/storage/reports/staging/manual/uat-migrations.json',
  json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
