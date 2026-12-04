<?php
declare(strict_types=1);

use RylvaGreen\Http\PageMetadata;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;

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
$data = json_decode(file_get_contents($root . '/config/page-metadata.json'), true, 32, JSON_THROW_ON_ERROR);
foreach ($data['pages'] as $path => $page)
{
  $source = file_get_contents($root . '/public' . $path);
  $document = new DOMDocument();
  @$document->loadHTML($source);
  $query = new DOMXPath($document);
  $assert($query->query('//title')->length === 1, 'Unique title: ' . $path);
  foreach (['description', 'robots', 'twitter:card', 'twitter:title', 'twitter:description', 'twitter:image'] as $name)
  {
    $nodes = $query->query('//meta[@name="' . $name . '"]');
    $assert($nodes->length === 1 && trim($nodes->item(0)->getAttribute('content')) !== '', 'Unique ' . $name . ': ' . $path);
  }
  foreach (['og:title', 'og:description', 'og:type', 'og:url', 'og:image', 'og:locale', 'og:image:alt'] as $property)
  {
    $nodes = $query->query('//meta[@property="' . $property . '"]');
    $assert($nodes->length === 1 && trim($nodes->item(0)->getAttribute('content')) !== '', 'Unique ' . $property . ': ' . $path);
  }
  $canonical = $query->query('//link[@rel="canonical"]');
  $assert($canonical->length === 1 && str_starts_with($canonical->item(0)->getAttribute('href'), $data['origin'] . '/index.php?route='),
    'Absolute canonical uses the supported hosting route: ' . $path);
  $response = new Response($source, 200, ['Content-Type' => 'text/html']);
  $assert(PageMetadata::apply($response, new Request('GET', $path))->body === $source, 'Rendering is idempotent: ' . $path);
  if (!$page['indexable'])
  {
    $assert(str_contains($query->query('//meta[@name="robots"]')->item(0)->getAttribute('content'), 'noindex'),
      'Private/error page stays noindex: ' . $path);
  }
}
$request = new Request('GET', '/pages/public/category.html', ['category' => 'pots', 'q' => 'private search', 'utm_source' => 'campaign']);
$page = PageMetadata::describe($request);
$assert($page['title'] === 'Pot & Vas | RylVa Green', 'Category metadata follows the existing category registry');
$assert($page['url'] === $data['origin'] . '/index.php?route=%2Fpages%2Fpublic%2Fcategory.html&category=pots',
  'Canonical retains the content identity and drops filter, search and tracking data');
$product = PageMetadata::describe(new Request('GET', '/pages/public/product-detail.html', ['product' => 'peace-lily', 'qty' => '99']));
$assert($product['title'] === 'Peace Lily | RylVa Green' && !str_contains($product['url'], 'qty'), 'Product links preserve only their product identity');
$guide = PageMetadata::describe(new Request('GET', '/pages/public/care-guide-detail.html', ['guide' => 'peace-lily']));
$assert($guide['title'] === 'Perawatan Peace Lily | RylVa Green' && $guide['type'] === 'article', 'Guide links have article metadata before JavaScript runs');
$missing = PageMetadata::describe(new Request('GET', '/pages/public/product-detail.html', ['product' => '"><script>private</script>']));
$assert(!$missing['indexable'] && !str_contains(json_encode($missing), '<script>'), 'Unknown or malicious content identifiers are not reflected into metadata');
$private = PageMetadata::describe(new Request('GET', '/pages/auth/reset-password.html', ['token' => 'private-token', 'email' => 'private@example.test', 'returnTo' => '/me']));
$assert(!$private['indexable'] && !str_contains(json_encode($private), 'private-') && !str_contains($private['url'], 'returnTo'),
  'Account links exclude email, token and return destinations from their metadata');
$json = Response::json(['private' => 'kept']);
$assert(PageMetadata::apply($json, $request) === $json, 'API payloads are never rewritten as HTML');
$body = "<main>\n  <p>Isi kebijakan &amp; persetujuan tetap.</p>\n</main>";
$response = PageMetadata::apply(new Response('<html><head><meta charset="utf-8"></head><body>' . $body . '</body></html>',
  200, ['Content-Type' => 'text/html']), $request);
$assert(str_contains($response->body, $body), 'Metadata updates preserve the body byte for byte');
$size = getimagesize($root . '/public' . $data['image']);
$assert($size[0] === 1200 && $size[1] === 630 && $size['mime'] === 'image/png', 'The shared image matches its declared dimensions and MIME');
$error = PageMetadata::describe(new Request('GET', '/missing'), 404);
$assert(!$error['indexable'] && str_contains($error['title'], '404'), 'HTTP errors carry matching non-indexable metadata');
$report = ['passed' => true, 'pages' => count($data['pages']), 'count' => count($checks), 'checks' => $checks,
  'externalSocialCrawlerTested' => false, 'stagingAccessChanged' => false];
file_put_contents($root . '/storage/reports/foundation/page-metadata.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'pages' => $report['pages'], 'count' => $report['count']], JSON_THROW_ON_ERROR) . PHP_EOL;
