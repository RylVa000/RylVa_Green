<?php
declare(strict_types=1);

use RylvaGreen\Domain\Catalog\CatalogImageProcessor;
use RylvaGreen\Http\HttpException;

if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}

require dirname(__DIR__) . '/vendor/autoload.php';

if (!CatalogImageProcessor::hasGd())
{
  exit(1);
}

$mode = $argv[1] ?? '';
if ($mode === '--check')
{
  exit(0);
}
if ($mode !== '--convert')
{
  exit(1);
}

$bytes = stream_get_contents(STDIN, CatalogImageProcessor::MAX_BYTES + 1);
if ($bytes === false || $bytes === '' || strlen($bytes) > CatalogImageProcessor::MAX_BYTES)
{
  exit(CatalogImageProcessor::INVALID_IMAGE);
}

try
{
  exit(CatalogImageProcessor::encodeWithGd($bytes) ? 0 : 1);
}
catch (HttpException $error)
{
  exit($error->status === 422 ? CatalogImageProcessor::INVALID_IMAGE : 1);
}
