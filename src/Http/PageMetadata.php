<?php
declare(strict_types=1);

namespace RylvaGreen\Http;

final class PageMetadata
{
  private static ?array $data = null;

  public static function describe(Request $request, int $status = 200): array
  {
    self::$data ??= json_decode(file_get_contents(dirname(__DIR__, 2)
      . '/config/page-metadata.json'), true, 32, JSON_THROW_ON_ERROR);
    $data = self::$data;
    $path = $request->path;
    $errorPaths = [403 => 'error-403', 404 => 'error-404', 500 => 'error-500', 503 => 'maintenance'];
    if (isset($errorPaths[$status]))
    {
      $path = '/pages/public/' . $errorPaths[$status] . '.html';
    }
    $page = $data['pages'][$path] ?? [
      'title' => 'Halaman tidak ditemukan | RylVa Green',
      'description' => 'Temukan kembali halaman yang Anda perlukan melalui Beranda RylVa Green.',
      'indexable' => false,
    ];
    $query = ['route' => $path];
    $type = 'website';
    $variant = $data['variants'][$path] ?? null;
    if (\RylvaGreen\Config\AppConfig::boolean('BACKEND_ENABLED')
      && in_array($path, ['/pages/public/product-detail.html', '/pages/public/category.html'], true))
    {
      $parameter = $path === '/pages/public/product-detail.html' ? 'product' : 'category';
      $id = $request->query[$parameter] ?? null;
      if ($parameter === 'product' || $id !== null)
      {
        $variant = null;
        $page['indexable'] = false;
        $page['title'] = ($parameter === 'product' ? 'Produk' : 'Kategori') . ' tidak tersedia | RylVa Green';
        $page['description'] = 'Jelajahi koleksi RylVa Green untuk memilih produk yang tersedia.';
        if (is_string($id) && $id !== '')
        {
          try
          {
            $repository = new \RylvaGreen\Domain\Catalog\PublicCatalogRepository(
              \RylvaGreen\Infrastructure\Database\DatabaseConnection::get());
            $result = $parameter === 'product' ? $repository->read([], $id)
              : $repository->read(['category' => $id, 'limit' => 1]);
            $item = $parameter === 'product' ? $result['product']
              : array_values(array_filter($result['metadata']['categories'], static fn (array $category): bool => $category['slug'] === $id))[0];
            $page['title'] = $item['name'] . ' | RylVa Green';
            $page['description'] = mb_substr(trim($item['description'] ?? '') ?: 'Jelajahi ' . $item['name'] . ' di RylVa Green.', 0, 160);
            $page['indexable'] = true;
            $query[$parameter] = $id;
            $type = $parameter === 'product' ? 'product' : 'website';
          }
          catch (\Throwable)
          {
            // Do not publish fixture metadata or private failure details when live data is unavailable.
          }
        }
      }
    }
    if ($variant !== null)
    {
      $parameter = $variant['parameter'];
      $id = $request->query[$parameter] ?? ($variant['default'] ?? null);
      $item = is_string($id) ? ($variant['items'][$id] ?? null) : null;
      if ($item !== null)
      {
        $page['title'] = $item['title'];
        $page['description'] = $item['description'];
        $query[$parameter] = $id;
        $type = $variant['type'] ?? 'website';
      }
      elseif ($id !== null || !($variant['directory'] ?? false))
      {
        $page['title'] = $variant['missingTitle'] . ' | RylVa Green';
        $page['description'] = 'Pilih kembali melalui ' . $variant['directoryName'] . ' RylVa Green.';
        $page['indexable'] = false;
      }
    }
    return [...$page, 'type' => $type, 'siteName' => $data['siteName'], 'locale' => 'id_ID',
      'url' => $data['origin'] . '/index.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
      'image' => $data['origin'] . $data['image'], 'imageAlt' => $data['imageAlt']];
  }

  public static function apply(Response $response, Request $request): Response
  {
    if (!str_starts_with($response->headers['Content-Type'] ?? '', 'text/html'))
    {
      return $response;
    }
    $page = self::describe($request, $response->status);
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $tag = static fn (string $attribute, string $key, string $value): string =>
      '  <meta ' . $attribute . '="' . $key . '" content="' . $escape($value) . '">';
    $tags = [
      '  <title>' . $escape($page['title']) . '</title>',
      $tag('name', 'description', $page['description']),
      $tag('name', 'robots', $page['indexable'] ? 'index, follow, max-image-preview:large' : 'noindex, nofollow, noarchive'),
      '  <link rel="canonical" href="' . $escape($page['url']) . '">',
    ];
    foreach (['title', 'description', 'type', 'url', 'image'] as $key)
    {
      $tags[] = $tag('property', 'og:' . $key, $page[$key]);
    }
    foreach (['site_name' => $page['siteName'], 'locale' => $page['locale'],
      'image:secure_url' => $page['image'], 'image:type' => 'image/png',
      'image:width' => '1200', 'image:height' => '630', 'image:alt' => $page['imageAlt']] as $key => $value)
    {
      $tags[] = $tag('property', 'og:' . $key, $value);
    }
    $tags[] = $tag('name', 'twitter:card', 'summary_large_image');
    foreach (['title', 'description', 'image'] as $key)
    {
      $tags[] = $tag('name', 'twitter:' . $key, $page[$key]);
    }
    $tags[] = $tag('name', 'twitter:image:alt', $page['imageAlt']);
    $body = preg_replace_callback('~(<head\b[^>]*>)(.*?)(</head>)~is', static function (array $matches) use ($tags): string
    {
      $lineEnding = str_contains($matches[2], "\r\n") ? "\r\n" : "\n";
      $head = preg_replace('~<title\b[^>]*>.*?</title>\s*~is', '', $matches[2]);
      $head = preg_replace_callback('~<meta\b[^>]*>\s*~i', static function (array $tag): string
      {
        return preg_match('~\b(?:name|property)\s*=\s*["\x27](?:description|robots|og:[^"\x27]+|twitter:[^"\x27]+)["\x27]~i', $tag[0])
          ? '' : $tag[0];
      }, $head);
      $head = preg_replace_callback('~<link\b[^>]*>\s*~i', static function (array $tag): string
      {
        return preg_match('~\brel\s*=\s*["\x27]canonical["\x27]~i', $tag[0]) ? '' : $tag[0];
      }, $head);
      preg_match('~\n([ \t]+)<~', $matches[2], $indentMatch);
      $indent = $indentMatch[1] ?? '  ';
      $indentedTags = array_map(static fn (string $tag): string => $indent . ltrim($tag), $tags);
      return $matches[1] . rtrim($head) . $lineEnding . implode($lineEnding, $indentedTags) . $lineEnding . $matches[3];
    }, $response->body, 1);
    return new Response($body ?? $response->body, $response->status, $response->headers);
  }
}
