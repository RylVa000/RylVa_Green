<?php
declare(strict_types=1);

use RylvaGreen\Http\PageMetadata;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public/pages', FilesystemIterator::SKIP_DOTS));
$count = 0;
foreach ($iterator as $file)
{
  if (!$file->isFile() || $file->getExtension() !== 'html' || str_contains(str_replace('\\', '/', $file->getPathname()), '/.'))
  {
    continue;
  }
  $path = '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/public/')));
  $source = file_get_contents($file->getPathname());
  $response = PageMetadata::apply(new Response($source, 200, ['Content-Type' => 'text/html']), new Request('GET', $path));
  if ($response->body !== $source)
  {
    file_put_contents($file->getPathname(), $response->body);
  }
  $count++;
}
echo json_encode(['pages' => $count], JSON_THROW_ON_ERROR) . PHP_EOL;
