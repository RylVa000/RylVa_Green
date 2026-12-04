<?php
declare(strict_types=1);

// Records the owner's approval of the current documents. Does not deploy or enable the backend.
use RylvaGreen\Infrastructure\Security\PolicyRelease;

if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$approvedAt = $argv[1] ?? '';
$date = DateTimeImmutable::createFromFormat('!Y-m-d', $approvedAt);
if (!$date || $date->format('Y-m-d') !== $approvedAt)
{
  throw new InvalidArgumentException('Pass the owner-approved date as YYYY-MM-DD.');
}
$privacy = file_get_contents($root . '/' . PolicyRelease::DOCUMENTS['privacy']);
if (!preg_match('/<meta name="policy-version" content="(\d{4}-\d{2}-\d{2})">/', $privacy, $version))
{
  throw new RuntimeException('The current privacy document must declare its dated consent version.');
}
$release = ['version' => $version[1], 'approvedAt' => $approvedAt, 'fingerprints' => []];
foreach (PolicyRelease::DOCUMENTS as $name => $path)
{
  $release['fingerprints'][$name] = PolicyRelease::fingerprint(file_get_contents($root . '/' . $path));
}
$manifestPath = $root . '/config/policy-release.php';
if (is_file($manifestPath))
{
  $previous = require $manifestPath;
  if ($previous['version'] === $release['version'] && $previous['fingerprints'] !== $release['fingerprints'])
  {
    throw new RuntimeException('The policy content changed. A new owner-approved version is required.');
  }
}
$source = "<?php\ndeclare(strict_types=1);\n\nreturn " . var_export($release, true) . ";\n";
$source = preg_replace('/[ \t]+$/m', '', $source);
file_put_contents($manifestPath, $source);
$privatePath = $root . '/config/backend.local.json';
$settings = json_decode(file_get_contents($privatePath), true, 32, JSON_THROW_ON_ERROR);
$settings['policyVersion'] = $release['version'];
file_put_contents($privatePath, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo json_encode(['version' => $release['version'], 'documents' => array_keys(PolicyRelease::DOCUMENTS),
  'backendEnabled' => (bool) ($settings['enabled'] ?? false), 'deployed' => false], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
