<?php
declare(strict_types=1);

use RylvaGreen\Infrastructure\Database\AuditPrivilegePlan;

// A technical handoff for the administrator, separate from the owner's private ZIP.
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$outputRoot = $root . '/storage/reports/staging/manual';
$application = json_decode(file_get_contents($outputRoot . '/package.json'), true, 32, JSON_THROW_ON_ERROR);
if (($application['deploymentProfile'] ?? 'isolated-audit') !== 'isolated-audit')
{
  throw new RuntimeException('The shared-account UAT package does not require the separate-account administrator kit.');
}
$verification = json_decode(file_get_contents($outputRoot . '/tests.json'), true, 32, JSON_THROW_ON_ERROR);
$deployment = json_decode(file_get_contents($root . '/config/deployment.local.json'), true, 32, JSON_THROW_ON_ERROR);
$releaseId = $application['releaseId'];
if (!preg_match('/^[0-9]{8}_[0-9]{6}_[a-f0-9]{8}$/D', $releaseId)
  || !$application['passed'] || !$verification['passed'] || $verification['releaseId'] !== $releaseId
  || $verification['archiveSha256'] !== $application['sha256']
  || !hash_equals($application['sha256'], hash_file('sha256', $application['archive'])))
{
  throw new RuntimeException('A verified manual package is required before preparing the administrator kit.');
}
$archivePath = $outputRoot . '/rylva-hosting-admin-' . $releaseId . '.zip';
if (file_exists($archivePath))
{
  throw new RuntimeException('The administrator archive already exists; do not replace an issued handoff.');
}
$files = [];
foreach (['README.id.md', 'chat-admin.txt', 'nginx-routing.conf.example', 'php-hardening.ini.example', 'cron.example'] as $name)
{
  $files[$name] = file_get_contents($root . '/deploy/hosting-admin/' . $name);
}
foreach (['0002_security_runtime.sql', '0003_customer_deletion_request.sql',
  '0004_stock_balance_guards.sql', '0005_audit_hash_v2.sql'] as $name)
{
  $files['sql/' . $name] = file_get_contents($root . '/database/migrations/' . $name);
}
foreach (['audit-hardening-preflight.sql', 'stock-guards-preflight.sql'] as $name)
{
  $files['sql/' . $name] = file_get_contents($root . '/docs/runbook/' . $name);
}
$files['docs/audit-hardening-and-cutover.md'] = file_get_contents($root . '/docs/runbook/audit-hardening-and-cutover.md');
$files['docs/ADR-006-versioned-audit-and-definer-gateway.md'] = file_get_contents($root . '/docs/adr/ADR-006-versioned-audit-and-definer-gateway.md');
$files['docs/composer.json'] = file_get_contents($root . '/composer.json');
$files['README.id.md'] = str_replace(['__RELEASE_ID__', '__OWNER_ARCHIVE__', '__OWNER_SHA256__'],
  [$releaseId, basename($application['archive']), $application['sha256']], $files['README.id.md']);
// Rebase repository-relative documentation links for the standalone kit.
$files['docs/audit-hardening-and-cutover.md'] = str_replace('../adr/ADR-006-', 'ADR-006-', $files['docs/audit-hardening-and-cutover.md']);
$files['docs/ADR-006-versioned-audit-and-definer-gateway.md'] = str_replace('../runbook/audit-hardening-and-cutover.md',
  'audit-hardening-and-cutover.md', $files['docs/ADR-006-versioned-audit-and-definer-gateway.md']);
$prefix = explode('_', $deployment['database']['name'])[0];
if (!preg_match('/^[a-z][a-z0-9]{0,11}$/D', $prefix))
{
  throw new RuntimeException('Review the account prefix before generating proposed administrator identities.');
}
$accounts = [];
foreach (['runtime', 'writer', 'owner', 'verifier'] as $role)
{
  $accounts[$role] = ['user' => $prefix . '_rv_' . $role, 'host' => 'localhost'];
}
$proposed = ['database' => $deployment['database']['name'], 'accounts' => $accounts];
$files['audit-privileges.proposed.json'] = json_encode($proposed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$statements = AuditPrivilegePlan::build($proposed['database'], $accounts,
  file_get_contents($root . '/database/schema/rylva-staging-structure.sql'),
  file_get_contents($root . '/database/migrations/0005_audit_hash_v2.sql'));
$files['privilege-plan-example.sql.txt'] = "-- REVIEW EXAMPLE ONLY. Confirm actual account names/hosts and regenerate before execution.\n"
  . "-- Runtime/verifier must be fresh accounts; this example contains no passwords.\nDELIMITER $$\n"
  . implode("$$\n\n", $statements) . "$$\nDELIMITER ;\n";

$secrets = [];
$collectSecrets = static function (array $values) use (&$collectSecrets, &$secrets): void
{
  foreach ($values as $key => $value)
  {
    if (is_array($value))
    {
      $collectSecrets($value);
    }
    elseif (is_string($value) && strlen($value) >= 8
      && preg_match('/password|secret|appKey|serverKey|privateKey/i', (string) $key))
    {
      $secrets[] = $value;
    }
  }
};
foreach (['deployment', 'backend', 'integrations', 'staging-review'] as $name)
{
  $path = $root . '/config/' . $name . '.local.json';
  if (is_file($path))
  {
    $collectSecrets(json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($path)), true, 32, JSON_THROW_ON_ERROR));
  }
}
$hashes = [];
foreach ($files as $name => $content)
{
  foreach (array_unique($secrets) as $secret)
  {
    if (str_contains($content, $secret))
    {
      throw new RuntimeException('A private value was detected in the administrator kit.');
    }
  }
  $hashes[$name] = hash('sha256', $content);
}
$manifest = ['releaseId' => $releaseId, 'domain' => $deployment['domain'],
  'ownerArchiveSha256' => $application['sha256'], 'files' => $hashes,
  'containsPrivateEnvironment' => false, 'privateValueScanPassed' => true,
  'applicationInstallChecks' => $verification['count'], 'deployed' => false];
$files['manifest.json'] = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$checksums = '';
foreach ($hashes as $name => $hash)
{
  $checksums .= $hash . '  ' . $name . "\n";
}
$files['SHA256SUMS'] = $checksums;
$archive = new PharData($archivePath, 0, null, Phar::ZIP);
foreach ($files as $name => $content)
{
  $archive->addFromString($name, $content);
}
if (extension_loaded('zlib'))
{
  $archive->compressFiles(Phar::GZ);
}
unset($archive);
$readBack = new PharData($archivePath);
foreach ($files as $name => $content)
{
  if (!hash_equals(hash('sha256', $content), hash('sha256', $readBack[$name]->getContent())))
  {
    throw new RuntimeException('The administrator ZIP failed read-back verification.');
  }
}
$hash = hash_file('sha256', $archivePath);
file_put_contents($archivePath . '.sha256', $hash . '  ' . basename($archivePath) . "\n");
file_put_contents($outputRoot . '/chat-admin-' . $releaseId . '.txt', $files['chat-admin.txt']);
$report = ['passed' => true, 'archive' => str_replace('\\', '/', $archivePath), 'releaseId' => $releaseId,
  'sha256' => $hash, 'sizeBytes' => filesize($archivePath), 'files' => count($files),
  'containsPrivateEnvironment' => false, 'privateValueScanPassed' => true,
  'deployed' => false, 'messagesSent' => 0, 'remoteOperations' => 0];
file_put_contents($outputRoot . '/admin-kit.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
