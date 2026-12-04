<?php
declare(strict_types=1);

use RylvaGreen\Infrastructure\Security\PolicyRelease;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$checks = [];
$assert = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$release = require $root . '/config/policy-release.php';
$assert(PolicyRelease::activeVersion($root, $release['version']) === $release['version'],
  'The configured version matches the owner-approved privacy and terms documents');
$assert(PolicyRelease::activeVersion($root, '') === '', 'Missing configuration cannot activate registration consent');
$assert(PolicyRelease::activeVersion($root, 'outdated-release') === '', 'A configured stale version is rejected');
$original = '<html><head>Layout A</head><main><p>Isi &amp; persetujuan</p></main></html>';
$layoutOnly = "<html><head>Layout B</head><main>\n<p class=\"new-style\">Isi &amp; persetujuan</p>\n</main></html>";
$assert(PolicyRelease::fingerprint($original) === PolicyRelease::fingerprint($layoutOnly),
  'Layout, attributes and whitespace do not create a false policy content change');
$assert(PolicyRelease::fingerprint($original) !== PolicyRelease::fingerprint(str_replace('persetujuan', 'ketentuan baru', $original)),
  'A policy text change creates a different document fingerprint');
try
{
  PolicyRelease::fingerprint('<html><p>No policy content</p></html>');
  throw new RuntimeException('The missing policy body was accepted.');
}
catch (RuntimeException $error)
{
  $assert($error->getMessage() !== 'The missing policy body was accepted.', 'Missing main content cannot be released as a policy');
}
$directory = $root . '/storage/cache/policy-release-' . bin2hex(random_bytes(6));
foreach (['config', 'public/pages/public'] as $path)
{
  mkdir($directory . '/' . $path, 0700, true);
}
try
{
  copy($root . '/config/policy-release.php', $directory . '/config/policy-release.php');
  foreach (PolicyRelease::DOCUMENTS as $path)
  {
    copy($root . '/' . $path, $directory . '/' . $path);
  }
  $path = $directory . '/' . PolicyRelease::DOCUMENTS['privacy'];
  file_put_contents($path, str_replace('</main>', '<p>Changed policy content</p></main>', file_get_contents($path)));
  $assert(PolicyRelease::activeVersion($directory, $release['version']) === '',
    'Unapproved policy content disables registration even when the configured version is unchanged');
  $source = file_get_contents($root . '/' . PolicyRelease::DOCUMENTS['privacy']);
  file_put_contents($path, str_replace('content="' . $release['version'] . '"', 'content="outdated-metadata"', $source));
  $assert(PolicyRelease::activeVersion($directory, $release['version']) === '',
    'Published document metadata must match the consent version recorded by the server');
}
finally
{
  foreach (PolicyRelease::DOCUMENTS as $path)
  {
    unlink($directory . '/' . $path);
  }
  unlink($directory . '/config/policy-release.php');
  foreach (['public/pages/public', 'public/pages', 'public', 'config', ''] as $path)
  {
    rmdir($directory . ($path === '' ? '' : '/' . $path));
  }
}
$report = ['passed' => true, 'count' => count($checks), 'checks' => $checks];
file_put_contents($root . '/storage/reports/foundation/policy-release.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
