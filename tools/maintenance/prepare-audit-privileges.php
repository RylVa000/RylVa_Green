<?php
declare(strict_types=1);

use RylvaGreen\Infrastructure\Database\AuditPrivilegePlan;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

try
{
  $options = getopt('', ['config:', 'output:']);
  if (!isset($options['config'], $options['output']))
  {
    throw new InvalidArgumentException('Use --config=private.json --output=storage/reports/audit-privileges.sql.');
  }
  $root = dirname(__DIR__, 2);
  $configuration = json_decode(file_get_contents($options['config']), true, 16, JSON_THROW_ON_ERROR);
  $directory = realpath(dirname($options['output']));
  $reportRoot = realpath($root . '/storage/reports');
  $normalized = static fn (string $path): string => strtolower(str_replace('\\', '/', $path));
  if ($directory === false || $reportRoot === false
    || ($normalized($directory) !== $normalized($reportRoot)
      && !str_starts_with($normalized($directory), $normalized($reportRoot) . '/')))
  {
    throw new InvalidArgumentException('Write generated SQL only inside storage/reports.');
  }
  $output = $directory . '/' . basename($options['output']);
  if (file_exists($output))
  {
    throw new RuntimeException('The output already exists; preserve and review it before creating another plan.');
  }
  $statements = AuditPrivilegePlan::build($configuration['database'], $configuration['accounts'],
    file_get_contents($root . '/database/schema/rylva-staging-structure.sql'),
    file_get_contents($root . '/database/migrations/0005_audit_hash_v2.sql'));
  $sql = "-- Generated offline. Execute only after 0005, in maintenance, with a reviewed administrative account.\n"
    . "-- Runtime and verifier must already exist as NEW accounts with no roles or broad grants.\n"
    . "-- Owner/writer are NEW locked definers; no passwords are stored in this file.\n"
    . "-- DDL is nontransactional: stop on the first error and keep the application closed.\nDELIMITER $$\n"
    . implode("$$\n\n", $statements) . "$$\nDELIMITER ;\n";
  if (file_put_contents($output, $sql, LOCK_EX) === false)
  {
    throw new RuntimeException('The SQL plan could not be written.');
  }
  chmod($output, 0600);
  echo json_encode(['prepared' => true, 'databaseConnected' => false, 'output' => $output,
    'statements' => count($statements)], JSON_THROW_ON_ERROR) . PHP_EOL;
}
catch (Throwable)
{
  fwrite(STDERR, "Audit privilege preparation failed. Check arguments, identifiers and private output location.\n");
  exit(1);
}
