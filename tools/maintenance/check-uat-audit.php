<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;

if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}
ini_set('zend.exception_ignore_args', '1');
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
try
{
  if (count($argv) > 2 || (isset($argv[1]) && !str_starts_with($argv[1], '--anchor=')))
  {
    throw new InvalidArgumentException('Use --anchor=/private/path/anchor.json or no argument.');
  }
  AppConfig::boot(getenv('RYLVA_ENV_FILE') ?: $root . '/config/.env');
  if (AppConfig::get('APP_ENV') === 'production')
  {
    throw new RuntimeException('The shared-account UAT checker is not a production privilege gate.');
  }
  date_default_timezone_set('UTC');
  $anchor = null;
  if (isset($argv[1]))
  {
    $anchorPath = substr($argv[1], strlen('--anchor='));
    if ($anchorPath === '' || !is_file($anchorPath) || !is_readable($anchorPath))
    {
      throw new RuntimeException('The explicit trusted anchor is unavailable.');
    }
    $anchor = json_decode(file_get_contents($anchorPath), true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($anchor))
    {
      throw new RuntimeException('The trusted anchor is invalid.');
    }
  }
  $connection = DatabaseConnection::get();
  $connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
  $connection->exec('SET TRANSACTION READ ONLY');
  $connection->beginTransaction();
  try
  {
    $result = (new AuditChainVerifier($connection))->verify($anchor);
  }
  finally
  {
    $connection->rollBack();
  }
  echo json_encode(['profile' => 'shared-account-uat', 'readOnly' => true,
    'valid' => $result['valid'], 'checked' => $result['checked'], 'lastId' => $result['lastId'],
    'reason' => $result['reason'], 'brokenAtId' => $result['brokenAtId'],
    'anchor' => $anchor === null ? 'absent' : 'used', 'productionAuditIsolation' => false],
    JSON_THROW_ON_ERROR) . PHP_EOL;
  exit($result['valid'] ? 0 : 2);
}
catch (Throwable)
{
  fwrite(STDERR, "UAT audit check unavailable. Check the private environment, explicit anchor and database.\n");
  exit(1);
}
