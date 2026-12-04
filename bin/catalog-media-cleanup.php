<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;

if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
try
{
  AppConfig::boot(getenv('RYLVA_ENV_FILE') ?: $root . '/config/.env');
  $media = new CatalogMediaStorage(CatalogMediaStorage::directory($root), AppConfig::get('SESSION_SECRET'));
  echo json_encode($media->prune(DatabaseConnection::get()), JSON_THROW_ON_ERROR) . PHP_EOL;
}
catch (Throwable)
{
  fwrite(STDERR, "Pembersihan foto katalog gagal. Tidak ada rincian rahasia yang ditampilkan.\n");
  exit(1);
}
