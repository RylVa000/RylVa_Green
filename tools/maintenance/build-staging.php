<?php
declare(strict_types=1);

// Review artifact only. No upload, database import or remote deployment is performed here.
$projectRoot = dirname(__DIR__, 2);
$metadataProcess = proc_open(['node', $projectRoot . '/tools/maintenance/prepare-page-metadata.cjs'],
  [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $metadataPipes, $projectRoot);
if (!is_resource($metadataProcess))
{
  throw new RuntimeException('The page metadata generator could not be started.');
}
fclose($metadataPipes[0]);
stream_get_contents($metadataPipes[1]);
$metadataError = stream_get_contents($metadataPipes[2]);
fclose($metadataPipes[1]);
fclose($metadataPipes[2]);
if (proc_close($metadataProcess) !== 0)
{
  throw new RuntimeException('Page metadata preparation failed: ' . $metadataError);
}
$reportDirectory = $projectRoot . '/storage/reports/staging';
if (!is_dir($reportDirectory))
{
  mkdir($reportDirectory, 0700, true);
}
$releaseId = gmdate('Ymd_His') . '_' . bin2hex(random_bytes(4));
$archivePath = $reportDirectory . '/rylva-staging-' . $releaseId . '.zip';
$files = [
  'composer.json', 'composer.lock',
  'bin/cron/notification-retry.php', 'bin/cron/audit-chain-verify.php', 'bin/cron/poll-sandbox-payments.php',
  'bin/staff-bootstrap.php',
  'bin/system-parameters.php',
  'bin/catalog-media-cleanup.php', 'bin/catalog-image-process.php',
  'database/schema/rylva-staging-structure.sql',
  'database/migrations/0002_security_runtime.sql',
  'database/migrations/0003_customer_deletion_request.sql',
  'database/migrations/0004_stock_balance_guards.sql',
  'database/migrations/0005_audit_hash_v2.sql',
  'database/migrations/0010_customer_remember_device.sql',
  'database/migrations/0011_biteship_instant_rates.sql',
  'database/migrations/0012_delivery_slot_daily_capacity.sql',
  'database/migrations/0013_customer_operational_notes.sql',
  'database/migrations/0014_homepage_offers.sql',
  'database/migrations/0015_homepage_offers_custom_color.sql',
  'database/shipping_setup.sql',
  'config/audit-privileges.example.json',
  'tools/maintenance/prepare-audit-privileges.php',
  'tools/maintenance/check-audit-privileges.php',
  'tools/maintenance/check-uat-audit.php',
  'tools/maintenance/prepare-uat-migrations.php',
  'docs/runbook/audit-hardening-and-cutover.md',
  'docs/runbook/audit-hardening-preflight.sql',
  'docs/runbook/stock-guards-preflight.sql',
  'docs/adr/ADR-006-versioned-audit-and-definer-gateway.md',
  'docs/adr/ADR-007-shared-account-hosting-uat.md',
  'docs/design/assets/auth-garden-hd-prompts-2026-11-27.txt',
];
foreach (['public', 'src', 'services', 'config', 'vendor', 'deploy'] as $directory)
{
  if (!is_dir($projectRoot . '/' . $directory))
  {
    throw new RuntimeException('A required release directory is missing: ' . $directory);
  }
  $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
    $projectRoot . '/' . $directory, FilesystemIterator::SKIP_DOTS
  ));
  foreach ($iterator as $file)
  {
    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($projectRoot) + 1));
    if ($file->isLink())
    {
      throw new RuntimeException('Release packaging does not follow symlinks.');
    }
    if (!$file->isFile() || preg_match('~(^|/)(node_modules|\.hallmark|\.git|\.impeccable|\.taste-skill)(/|$)~', $relative))
    {
      continue;
    }
    if (str_starts_with($relative, 'config/')
      && $file->getExtension() !== 'php'
      && !in_array($relative, ['config/preview-pages.json', 'config/page-metadata.json', 'config/system-parameters.json'], true))
    {
      continue;
    }
    if (preg_match('~(^|/)\.[^/]+~', $relative) && $relative !== 'public/.htaccess')
    {
      continue;
    }
    $files[] = $relative;
  }
}
sort($files);
$hashes = [];
$sources = [];
$archive = new PharData($archivePath, 0, null, Phar::ZIP);
foreach ($files as $relative)
{
  $sources[$relative] = $projectRoot . '/' . $relative;
  $hashes[$relative] = hash_file('sha256', $projectRoot . '/' . $relative);
}
$archive->buildFromIterator(new ArrayIterator($sources));
$manifest = [
  'releaseId' => $releaseId, 'source' => 'working_tree', 'builtAtUtc' => gmdate(DATE_ATOM),
  'purpose' => 'Protected staging review; account services depend on private backend configuration. Other business modules remain previews.',
  'files' => $hashes,
];
$archive->addFromString('release-manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
if (extension_loaded('zlib'))
{
  $archive->compressFiles(Phar::GZ);
}
unset($archive);
$verify = new PharData($archivePath);
if (!isset($verify['public/.htaccess'], $verify['public/index.php'], $verify['vendor/autoload.php'],
  $verify['config/system-parameters.json'], $verify['bin/system-parameters.php']))
{
  throw new RuntimeException('The release archive is missing a required runtime file.');
}
foreach ($hashes as $relative => $expectedHash)
{
  $content = $verify[$relative]->getContent();
  if (hash('sha256', $content) !== $expectedHash)
  {
    throw new RuntimeException('Release integrity verification failed: ' . $relative);
  }
}
$report = [
  'passed' => true, 'archive' => str_replace('\\', '/', $archivePath), 'releaseId' => $releaseId,
  'fileCount' => count($files), 'sha256' => hash_file('sha256', $archivePath),
  'containsPrivateEnvironment' => false, 'containsWorkbench' => false, 'deployed' => false,
];
file_put_contents($reportDirectory . '/package.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
