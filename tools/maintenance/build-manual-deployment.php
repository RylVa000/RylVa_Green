<?php
declare(strict_types=1);

// Packages the verified transfer plan locally. No hosting connection or SQL execution occurs.
$projectRoot = dirname(__DIR__, 2);
require $projectRoot . '/vendor/autoload.php';
$profiles = ['--profile=isolated-audit' => 'isolated-audit',
  '--profile=shared-account-uat' => 'shared-account-uat'];
$profileArgument = $argv[1] ?? '--profile=isolated-audit';
if (count($argv) > 2 || !isset($profiles[$profileArgument]))
{
  throw new InvalidArgumentException('Choose --profile=isolated-audit or --profile=shared-account-uat.');
}
$profile = $profiles[$profileArgument];
$reportRoot = $projectRoot . '/storage/reports/staging';
$plan = json_decode(file_get_contents($reportRoot . '/ftp-plan.json'), true, 64, JSON_THROW_ON_ERROR);
$source = json_decode(file_get_contents($reportRoot . '/package.json'), true, 32, JSON_THROW_ON_ERROR);
$releaseId = $plan['releaseId'];
if (!preg_match('/^[0-9]{8}_[0-9]{6}_[a-f0-9]{8}$/D', $releaseId)
  || $source['releaseId'] !== $releaseId || $source['sha256'] !== $plan['sourceArchiveSha256']
  || !hash_equals($source['sha256'], hash_file('sha256', $source['archive']))
  || $plan['publicFtpRoot'] !== '/rylvagreen.biz.id'
  || $plan['privateFtpRoot'] !== '/_rylva_green_private/releases/' . $releaseId)
{
  throw new RuntimeException('The verified source package and authorized transfer plan must match.');
}
$releaseRoot = $plan['localRoot'] . '/private';
RylvaGreen\Config\AppConfig::boot($releaseRoot . '/config/.env');
if ($profile === 'shared-account-uat' && RylvaGreen\Config\AppConfig::get('APP_ENV') !== 'staging')
{
  throw new RuntimeException('The shared-account package is restricted to protected staging.');
}
$backendEnabled = RylvaGreen\Config\AppConfig::boolean('BACKEND_ENABLED');
$policyVersion = RylvaGreen\Infrastructure\Security\PolicyRelease::activeVersion($releaseRoot,
  RylvaGreen\Config\AppConfig::get('POLICY_VERSION', ''));
if ($backendEnabled && ($policyVersion === '' || RylvaGreen\Infrastructure\Mail\SmtpConfiguration::transport() === null))
{
  throw new RuntimeException('Backend policy or mail configuration is not ready for packaging.');
}
$privateSettings = json_decode(file_get_contents($projectRoot . '/config/backend.local.json'), true, 32, JSON_THROW_ON_ERROR);
$deployment = json_decode(file_get_contents($projectRoot . '/config/deployment.local.json'), true, 32, JSON_THROW_ON_ERROR);
$review = json_decode(file_get_contents($projectRoot . '/config/staging-review.local.json'), true, 32, JSON_THROW_ON_ERROR);
$integrationPath = $projectRoot . '/config/integrations.local.json';
$integrationSource = is_file($integrationPath) ? file_get_contents($integrationPath) : '{}';
$integrations = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $integrationSource), true, 32, JSON_THROW_ON_ERROR);
$secrets = array_filter([$privateSettings['appKey'], $privateSettings['sessionSecret'],
  $privateSettings['smtp']['password'], $privateSettings['captcha']['secretKey'],
  $deployment['database']['password'], $deployment['ftp']['password'], $review['password']],
  static fn (string $value): bool => strlen($value) >= 8);
$secrets = array_merge($secrets, RylvaGreen\Config\IntegrationConfiguration::privateSecrets($integrations));
$outputRoot = $reportRoot . '/manual';
if (!is_dir($outputRoot))
{
  mkdir($outputRoot, 0700, true);
}
$archiveName = 'rylva-manual-deploy-' . $releaseId . '.zip';
$archivePath = $outputRoot . '/' . $archiveName;
if (file_exists($archivePath))
{
  throw new RuntimeException('The manual archive already exists. Build a new release instead of replacing it.');
}
$prefix = 'rylva-deploy-' . $releaseId . '/';
$generatedRoot = $projectRoot . '/storage/cache/manual-package-' . $releaseId;
if (!is_dir($generatedRoot))
{
  mkdir($generatedRoot, 0700, true);
}
$manifest = ['releaseId' => $releaseId, 'domain' => 'rylvagreen.biz.id', 'backendEnabled' => $backendEnabled,
  'policyVersion' => $policyVersion, 'sourceArchiveSha256' => $source['sha256'],
  'deploymentProfile' => $profile, 'productionAuditIsolation' => false, 'files' => []];
$checksums = [];
$sources = [];
$add = static function (string $path, string $content, ?string $sourcePath = null)
  use ($generatedRoot, $prefix, &$checksums, &$sources): void
{
  if ($sourcePath === null)
  {
    $sourcePath = $generatedRoot . '/' . $path;
    file_put_contents($sourcePath, $content);
  }
  $sources[$prefix . $path] = $sourcePath;
  $checksums[$path] = hash('sha256', $content);
};
foreach ($plan['files'] as $file)
{
  if (!hash_equals($file['sha256'], hash_file('sha256', $file['local'])))
  {
    throw new RuntimeException('A prepared file differs from its verified transfer checksum.');
  }
  $area = match ($file['area'])
  {
    'assets', 'gateway' => 'public',
    'private' => 'private',
    'guard' => 'guard',
    default => throw new RuntimeException('Unknown transfer area.'),
  };
  $remoteBase = $area === 'private' ? $plan['privateFtpRoot'] : $plan['publicFtpRoot'];
  if ($area === 'guard')
  {
    if ($file['remote'] !== '/_rylva_green_private/.htaccess')
    {
      throw new RuntimeException('Unexpected private guard destination.');
    }
    $relative = '.htaccess';
    $path = 'payload/private-deny.htaccess';
  }
  else
  {
    if (!str_starts_with($file['remote'], $remoteBase . '/'))
    {
      throw new RuntimeException('A transfer destination is outside the authorized release.');
    }
    $relative = substr($file['remote'], strlen($remoteBase) + 1);
    if (preg_match('~(?:^|/)\.\.(?:/|$)|[\r\n\\\\]~', $relative))
    {
      throw new RuntimeException('Unsafe manual package entry.');
    }
    $path = 'payload/' . $area . '/' . $relative;
  }
  $content = file_get_contents($file['local']);
  if ($area !== 'private')
  {
    foreach ($secrets as $secret)
    {
      if (str_contains($content, $secret))
      {
        throw new RuntimeException('A private credential was detected outside the private payload.');
      }
    }
  }
  $add($path, $content, $file['local']);
  $manifest['files'][] = ['path' => $path, 'area' => $area, 'relative' => $relative, 'sha256' => $file['sha256']];
}
$installer = file_get_contents($projectRoot . '/deploy/manual/install.php');
$add('install.php', $installer);
$manifest['installerSha256'] = hash('sha256', $installer);
if ($profile === 'shared-account-uat')
{
  $updateScript = str_replace(["\r\n", '__RELEASE_ID__'], ["\n", $releaseId],
    file_get_contents($projectRoot . '/deploy/manual/update-existing-uat.sh'));
  $add('update-existing-uat.sh', $updateScript);
  $manifest['updateScriptSha256'] = hash('sha256', $updateScript);
}
$readmePath = $projectRoot . ($profile === 'shared-account-uat'
  ? '/deploy/hosting-self-service/README.manual-uat.md' : '/deploy/manual/README.id.md');
$add('README.md', str_replace(['__RELEASE_ID__', '__ARCHIVE_NAME__', '__POLICY_VERSION__'],
  [$releaseId, $archiveName, $policyVersion], file_get_contents($readmePath)));
$add('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$checksumText = '';
foreach ($checksums as $path => $sha256)
{
  $checksumText .= $sha256 . '  ' . $path . "\n";
}
$checksumPath = $generatedRoot . '/SHA256SUMS';
file_put_contents($checksumPath, $checksumText);
$sources[$prefix . 'SHA256SUMS'] = $checksumPath;
$archive = new PharData($archivePath, 0, null, Phar::ZIP);
$archive->buildFromIterator(new ArrayIterator($sources));
if (extension_loaded('zlib'))
{
  $archive->compressFiles(Phar::GZ);
}
unset($archive);
$verify = new PharData($archivePath);
foreach ($checksums as $path => $sha256)
{
  if (!hash_equals($sha256, hash('sha256', $verify[$prefix . $path]->getContent())))
  {
    throw new RuntimeException('The manual ZIP failed read-back checksum verification.');
  }
}
$sha256 = hash_file('sha256', $archivePath);
file_put_contents($archivePath . '.sha256', $sha256 . '  ' . $archiveName . "\n");
$report = ['passed' => true, 'releaseId' => $releaseId, 'archive' => str_replace('\\', '/', $archivePath),
  'sha256' => $sha256, 'sizeBytes' => filesize($archivePath), 'payloadFiles' => count($manifest['files']),
  'archiveFiles' => count($checksums) + 1, 'containsPrivateEnvironment' => true,
  'containsFtpCredentials' => false, 'publicPayloadSecretCheck' => true,
  'backendEnabled' => $backendEnabled, 'policyVersion' => $policyVersion,
  'routingMode' => 'query', 'deploymentProfile' => $profile,
  'productionAuditIsolation' => false, 'deployed' => false, 'remoteOperations' => 0];
file_put_contents($outputRoot . '/package.json', json_encode($report,
  JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
