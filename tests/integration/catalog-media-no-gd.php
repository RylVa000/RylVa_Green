<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
if (function_exists('imagecreatefromstring') || function_exists('proc_open'))
{
  throw new RuntimeException('Run this check with -n -d disable_functions=proc_open.');
}
$media = new RylvaGreen\Domain\Catalog\CatalogMediaStorage(sys_get_temp_dir() . '/catalog-not-written', 'fixture-only');
try
{
  $media->upload('untrusted', 1);
}
catch (RylvaGreen\Http\HttpException $error)
{
  if ($error->errorCode === 'IMAGE_PROCESSOR_UNAVAILABLE')
  {
    echo json_encode(['passed' => true, 'code' => $error->errorCode], JSON_THROW_ON_ERROR);
    exit;
  }
  throw $error;
}
throw new RuntimeException('Missing image processing must fail closed.');
