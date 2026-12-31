<?php
declare(strict_types=1);

namespace RylvaGreen\Http;

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\PublicCatalogRepository;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use Throwable;

final class PageMetadata
{
  private static ?array $data = null;

  private const STORE_EMAIL = 'rylvagreen@gmail.com';
  private const STORE_TELEPHONE = '+62-896-5611-0902';
  private const SQUARE_LOGO_PATH = '/assets/images/storefront/icon-512.png';

  private const DOMAIN_METADATA = [
    'TANAMAN_HIAS' => [
      'label' => 'Tanaman Hias',
      'title' => 'Tanaman Hias Bandung | RylVa Green',
      'description' => 'Beli tanaman hias indoor dan outdoor berkualitas di toko tanaman Bandung RylVa Green lengkap dengan panduan perawatan.',
    ],
    'FLORIST_DAN_BUKET' => [
      'label' => 'Buket Bunga & Florist',
      'title' => 'Buket Bunga & Florist Bandung | RylVa Green',
      'description' => 'Pesan buket bunga segar, rangkaian vas, dan buket kustom dari florist Bandung RylVa Green dengan pengiriman instan & same-day.',
    ],
    'POT_DAN_VAS' => [
      'label' => 'Pot & Vas',
      'title' => 'Pot & Vas | RylVa Green',
      'description' => 'Jelajahi pot terakota, keramik, dan vas estetik RylVa Green sesuai ukuran tanaman Anda.',
    ],
    'MEDIA_TANAM' => [
      'label' => 'Media Tanam',
      'title' => 'Media Tanam | RylVa Green',
      'description' => 'Temukan media tanam berkualitas seperti humus, sekam bakar, dan cocopeat di RylVa Green.',
    ],
    'TANAH_DAN_KOMPOS' => [
      'label' => 'Tanah & Kompos',
      'title' => 'Tanah & Kompos | RylVa Green',
      'description' => 'Pilihan tanah subur dan kompos organik RylVa Green untuk menjaga kesehatan akar tanaman Anda.',
    ],
    'PUPUK_DAN_PERAWATAN' => [
      'label' => 'Pupuk & Nutrisi',
      'title' => 'Pupuk & Nutrisi Tanaman | RylVa Green',
      'description' => 'Lengkapi kebutuhan nutrisi, pupuk organik, dan perawatan tanaman hias Anda di RylVa Green.',
    ],
    'ALAT_BERKEBUN' => [
      'label' => 'Alat Berkebun',
      'title' => 'Alat Berkebun | RylVa Green',
      'description' => 'Jelajahi alat berkebun praktis dan tahan lama untuk merawat tanaman rumah maupun taman Anda.',
    ],
    'BENIH_DAN_BIJI' => [
      'label' => 'Benih & Bibit',
      'title' => 'Benih & Bibit | RylVa Green',
      'description' => 'Temukan pilihan benih dan bibit tanaman unggul untuk memulai kebun Anda bersama RylVa Green.',
    ],
    'PERLENGKAPAN_DEKORASI' => [
      'label' => 'Aksesori & Dekorasi',
      'title' => 'Aksesori & Dekorasi Tanaman | RylVa Green',
      'description' => 'Jelajahi aksesori pelengkap dan dekorasi botani untuk mempercantik ruang hijau Anda.',
    ],
    'PAKET_BERKEBUN' => [
      'label' => 'Paket Berkebun',
      'title' => 'Paket Berkebun | RylVa Green',
      'description' => 'Paket starter kit dan perlengkapan berkebun lengkap dari RylVa Green untuk pemula maupun kolektor.',
    ],
  ];

  public static function describe(Request $request, int $status = 200): array
  {
    self::$data ??= json_decode(file_get_contents(dirname(__DIR__, 2)
      . '/config/page-metadata.json'), true, 32, JSON_THROW_ON_ERROR);
    $data = self::$data;
    $path = $request->path;
    $errorPaths = [403 => 'error-403', 404 => 'error-404', 500 => 'error-500', 503 => 'maintenance'];
    if ($status === 400)
    {
      $page = [
        'title' => '400 — Permintaan tidak valid | RylVa Green',
        'description' => 'Alamat atau parameter permintaan tidak valid. Kembali ke Beranda atau Katalog untuk melanjutkan.',
        'indexable' => false,
      ];
      $path = '/pages/public/error-404.html';
    }
    else
    {
      if (isset($errorPaths[$status]))
      {
        $path = '/pages/public/' . $errorPaths[$status] . '.html';
      }
      $page = $data['pages'][$path] ?? [
        'title' => 'Halaman tidak ditemukan | RylVa Green',
        'description' => 'Temukan kembali halaman yang Anda perlukan melalui Beranda RylVa Green.',
        'indexable' => false,
      ];
    }

    $canonicalParams = [];
    $type = 'website';
    $notFound = false;
    $structuredProduct = null;
    $breadcrumbItem = null;
    $articleItem = null;
    $variant = $data['variants'][$path] ?? null;

    $origin = self::canonicalOrigin($data['origin']);
    $imageUrl = $origin . $data['image'];
    $imageAlt = (string) $data['imageAlt'];
    $imageType = 'image/png';
    $imageDimensions = ['width' => '1200', 'height' => '630'];

    $previewMode = is_string($request->query['preview'] ?? null) ? $request->query['preview'] : '';
    $isStaffPreview = in_array($previewMode, ['staff-draft', 'staff-catalog', 'staff-published'], true);

    if (AppConfig::boolean('BACKEND_ENABLED')
      && in_array($path, ['/pages/public/product-detail.html', '/pages/public/category.html'], true))
    {
      if ($path === '/pages/public/category.html'
        && !isset($request->query['category'])
        && array_key_exists('domain', $request->query))
      {
        $variant = null;
        $rawDomain = is_string($request->query['domain']) ? strtoupper(trim($request->query['domain'])) : '';
        $domainMeta = self::DOMAIN_METADATA[$rawDomain] ?? null;
        if ($domainMeta !== null)
        {
          $page['title'] = $domainMeta['title'];
          $page['description'] = $domainMeta['description'];
          $page['indexable'] = true;
          $canonicalParams['domain'] = $rawDomain;
          $breadcrumbItem = ['name' => $domainMeta['label'], 'type' => 'domain'];
        }
        else
        {
          $page['title'] = 'Kategori tidak tersedia | RylVa Green';
          $page['description'] = 'Jelajahi koleksi RylVa Green untuk memilih kategori yang tersedia.';
          $page['indexable'] = false;
          $notFound = true;
        }
      }
      else
      {
        $parameter = $path === '/pages/public/product-detail.html' ? 'product' : 'category';
        $id = $request->query[$parameter] ?? null;
        if ($isStaffPreview)
        {
          $variant = null;
          $page['indexable'] = false;
        }
        elseif ($parameter === 'product' || $id !== null)
        {
          $variant = null;
          $page['indexable'] = false;
          $page['title'] = ($parameter === 'product' ? 'Produk' : 'Kategori') . ' tidak tersedia | RylVa Green';
          $page['description'] = 'Jelajahi koleksi RylVa Green untuk memilih produk yang tersedia.';
          if (!is_string($id) || trim($id) === '')
          {
            $notFound = true;
          }
          else
          {
            try
            {
              $repository = new PublicCatalogRepository(DatabaseConnection::get());
              $result = $parameter === 'product'
                ? $repository->read([], $id)
                : $repository->read(['category' => $id, 'limit' => 1]);
              if ($parameter === 'product')
              {
                $item = $result['product'];
              }
              else
              {
                $matches = array_values(array_filter(
                  $result['metadata']['categories'],
                  static fn (array $category): bool => $category['slug'] === $id
                ));
                $item = $matches[0] ?? null;
              }
              if (!is_array($item))
              {
                $notFound = true;
              }
              else
              {
                $page['title'] = $item['name'] . ' | RylVa Green';
                $page['description'] = self::excerpt(
                  trim((string) ($item['description'] ?? '')) ?: 'Jelajahi ' . $item['name'] . ' di RylVa Green.',
                  160
                );
                $page['indexable'] = true;
                $canonicalParams[$parameter] = $id;
                $type = $parameter === 'product' ? 'product' : 'website';
                $breadcrumbItem = ['name' => (string) $item['name'], 'type' => $parameter];
                if ($parameter === 'product')
                {
                  $structuredProduct = self::extractProductSchemaData($item, $origin, (string) $data['siteName']);
                  if ($structuredProduct['images'] !== [])
                  {
                    $imageUrl = $structuredProduct['images'][0];
                    $imageAlt = $structuredProduct['primaryImageAlt'] !== ''
                      ? $structuredProduct['primaryImageAlt']
                      : ($structuredProduct['name'] . ' — ' . $data['siteName']);
                    $imageType = self::guessImageMimeType($imageUrl);
                    $imageDimensions = null;
                  }
                }
              }
            }
            catch (HttpException $error)
            {
              if ($error->status === 404)
              {
                $notFound = true;
              }
            }
            catch (Throwable)
            {
              // Do not publish fixture metadata or return false 404 when live database is temporarily unavailable.
            }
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
        $canonicalParams[$parameter] = $id;
        $type = $variant['type'] ?? 'website';
        $headline = trim(explode('|', (string) $item['title'])[0]);
        $breadcrumbItem = ['name' => $headline, 'type' => $parameter];
        if ($path === '/pages/public/care-guide-detail.html')
        {
          $articleItem = [
            'headline' => $headline,
            'description' => (string) $item['description'],
          ];
        }
      }
      elseif ($id !== null || !($variant['directory'] ?? false))
      {
        $page['title'] = $variant['missingTitle'] . ' | RylVa Green';
        $page['description'] = 'Pilih kembali melalui ' . $variant['directoryName'] . ' RylVa Green.';
        $page['indexable'] = false;
        $notFound = true;
      }
    }

    $logicalForCanonical = $path . ($canonicalParams !== []
      ? '?' . http_build_query($canonicalParams, '', '&', PHP_QUERY_RFC3986)
      : '');
    $canonicalUrl = SeoUrlRouter::canonicalAbsoluteUrl($origin, $logicalForCanonical);

    $result = [
      ...$page,
      'path' => $path,
      'type' => $type,
      'notFound' => $notFound,
      'siteName' => $data['siteName'],
      'locale' => 'id_ID',
      'origin' => $origin,
      'url' => $canonicalUrl,
      'image' => $imageUrl,
      'imageAlt' => $imageAlt,
      'imageType' => $imageType,
      'imageDimensions' => $imageDimensions,
      'productMeta' => $structuredProduct,
      'structuredData' => self::buildStructuredData(
        $path,
        $origin,
        $canonicalUrl,
        $page,
        $data,
        $structuredProduct,
        $breadcrumbItem,
        $articleItem
      ),
    ];
    return $result;
  }

  public static function apply(Response $response, Request $request): Response
  {
    if (!str_starts_with($response->headers['Content-Type'] ?? '', 'text/html'))
    {
      return $response;
    }
    $page = self::describe($request, $response->status);
    $status = $response->status;
    if ($status === 200 && ($page['notFound'] ?? false) === true)
    {
      $status = 404;
    }

    $schemas = $page['structuredData'] ?? [];
    if ($page['path'] === '/pages/public/faq.html' && ($page['indexable'] ?? false))
    {
      $faqSchema = self::extractFaqSchema($response->body);
      if ($faqSchema !== null)
      {
        $schemas[] = $faqSchema;
      }
    }

    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $tag = static fn (string $attribute, string $key, string $value): string =>
      '  <meta ' . $attribute . '="' . $key . '" content="' . $escape($value) . '">';
    $tags = [
      '  <title>' . $escape($page['title']) . '</title>',
      $tag('name', 'description', $page['description']),
      $tag('name', 'robots', $page['indexable'] ? 'index, follow, max-image-preview:large' : 'noindex, nofollow, noarchive'),
      '  <link rel="canonical" href="' . $escape($page['url']) . '">',
    ];

    if ($page['indexable'])
    {
      $tags[] = '  <link rel="alternate" hreflang="id-ID" href="' . $escape($page['url']) . '">';
      $tags[] = '  <link rel="alternate" hreflang="x-default" href="' . $escape($page['url']) . '">';
      $verification = trim((string) AppConfig::get('GOOGLE_SITE_VERIFICATION', ''));
      if ($verification !== '' && preg_match('/^[A-Za-z0-9._-]{10,128}$/D', $verification) === 1)
      {
        $tags[] = $tag('name', 'google-site-verification', $verification);
      }
    }

    // Ikon multi-ukuran (SVG, ICO, PNG 48/192 sesuai panduan Google Search, dan Apple Touch Icon)
    $tags[] = '  <link rel="icon" href="/favicon.ico" sizes="any">';
    $tags[] = '  <link rel="icon" href="/assets/images/storefront/favicon.svg" type="image/svg+xml">';
    $tags[] = '  <link rel="icon" href="/assets/images/storefront/icon-48.png" type="image/png" sizes="48x48">';
    $tags[] = '  <link rel="icon" href="/assets/images/storefront/icon-192.png" type="image/png" sizes="192x192">';
    $tags[] = '  <link rel="apple-touch-icon" href="/assets/images/storefront/apple-touch-icon.png" sizes="180x180">';

    foreach (['title', 'description', 'type', 'url', 'image'] as $key)
    {
      $tags[] = $tag('property', 'og:' . $key, $page[$key]);
    }
    $ogExtras = [
      'site_name' => $page['siteName'],
      'locale' => $page['locale'],
      'image:secure_url' => $page['image'],
    ];
    if (is_string($page['imageType'] ?? null) && $page['imageType'] !== '')
    {
      $ogExtras['image:type'] = $page['imageType'];
    }
    if (is_array($page['imageDimensions'] ?? null))
    {
      $ogExtras['image:width'] = (string) $page['imageDimensions']['width'];
      $ogExtras['image:height'] = (string) $page['imageDimensions']['height'];
    }
    $ogExtras['image:alt'] = $page['imageAlt'];
    foreach ($ogExtras as $key => $value)
    {
      $tags[] = $tag('property', 'og:' . $key, $value);
    }

    $productMeta = $page['productMeta'] ?? null;
    if (is_array($productMeta) && ($productMeta['minPrice'] ?? null) !== null && (int) $productMeta['minPrice'] > 0)
    {
      $tags[] = $tag('property', 'product:price:amount', (string) $productMeta['minPrice']);
      $tags[] = $tag('property', 'product:price:currency', 'IDR');
      $tags[] = $tag('property', 'product:availability', $productMeta['inStock'] ? 'in stock' : 'out of stock');
      if (is_string($productMeta['brand'] ?? null) && $productMeta['brand'] !== '')
      {
        $tags[] = $tag('property', 'product:brand', $productMeta['brand']);
      }
    }

    $tags[] = $tag('name', 'twitter:card', 'summary_large_image');
    foreach (['title', 'description', 'image'] as $key)
    {
      $tags[] = $tag('name', 'twitter:' . $key, $page[$key]);
    }
    $tags[] = $tag('name', 'twitter:image:alt', $page['imageAlt']);

    foreach ($schemas as $schema)
    {
      $json = json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
      if (is_string($json))
      {
        $tags[] = '  <script type="application/ld+json" data-rylva-seo="1">' . $json . '</script>';
      }
    }

    $body = preg_replace_callback('~(<head\b[^>]*>)(.*?)(</head>)~is', static function (array $matches) use ($tags): string
    {
      $lineEnding = str_contains($matches[2], "\r\n") ? "\r\n" : "\n";
      $head = preg_replace('~<title\b[^>]*>.*?</title>\s*~is', '', $matches[2]);
      $head = preg_replace('~<script\b[^>]*\bdata-rylva-seo=["\x27]1["\x27][^>]*>.*?</script>\s*~is', '', $head);
      $head = preg_replace_callback('~<meta\b[^>]*>\s*~i', static function (array $tag): string
      {
        return preg_match('~\b(?:name|property)\s*=\s*["\x27](?:description|robots|google-site-verification|og:[^"\x27]+|twitter:[^"\x27]+|product:[^"\x27]+)["\x27]~i', $tag[0])
          ? '' : $tag[0];
      }, $head);
      $head = preg_replace_callback('~<link\b[^>]*>\s*~i', static function (array $tag): string
      {
        if (preg_match('~\brel\s*=\s*["\x27](?:canonical|icon|shortcut icon|apple-touch-icon)["\x27]~i', $tag[0]) === 1)
        {
          return '';
        }
        if (preg_match('~\brel\s*=\s*["\x27]alternate["\x27]~i', $tag[0]) === 1
          && preg_match('~\bhreflang\s*=~i', $tag[0]) === 1)
        {
          return '';
        }
        return $tag[0];
      }, $head);
      preg_match('~\n([ \t]+)<~', $matches[2], $indentMatch);
      $indent = $indentMatch[1] ?? '  ';
      $indentedTags = array_map(static fn (string $tag): string => $indent . ltrim($tag), $tags);
      return $matches[1] . rtrim($head) . $lineEnding . implode($lineEnding, $indentedTags) . $lineEnding . $matches[3];
    }, $response->body, 1);
    return new Response($body ?? $response->body, $status, $response->headers);
  }

  private static function canonicalOrigin(string $fallbackOrigin): string
  {
    if (strtolower((string) AppConfig::get('APP_ENV', 'development')) === 'production')
    {
      $configured = trim((string) AppConfig::get('APP_BASE_URL', ''));
      $parts = parse_url($configured);
      if (is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !empty($parts['host']))
      {
        return 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
      }
    }
    return rtrim($fallbackOrigin, '/');
  }

  private static function excerpt(string $text, int $limit): string
  {
    $clean = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));
    if (mb_strlen($clean) <= $limit)
    {
      return $clean;
    }
    $slice = rtrim(mb_substr($clean, 0, $limit - 1));
    $lastSpace = mb_strrpos($slice, ' ');
    if ($lastSpace !== false && $lastSpace >= (int) ($limit * 0.6))
    {
      $slice = mb_substr($slice, 0, $lastSpace);
    }
    return rtrim($slice, '.,;:- ') . '…';
  }

  private static function guessImageMimeType(string $url): ?string
  {
    $decoded = rawurldecode($url);
    $path = strtolower((string) parse_url($decoded, PHP_URL_PATH));
    $query = strtolower((string) parse_url($decoded, PHP_URL_QUERY));
    $candidate = $query !== '' ? $query : $path;
    return match (true)
    {
      str_contains($candidate, '.webp') => 'image/webp',
      str_contains($candidate, '.jpg'), str_contains($candidate, '.jpeg') => 'image/jpeg',
      str_contains($candidate, '.png') => 'image/png',
      str_contains($candidate, '.gif') => 'image/gif',
      default => null,
    };
  }

  private static function extractProductSchemaData(array $item, string $origin, string $siteName): array
  {
    $images = [];
    $primaryImageAlt = '';
    if (!($item['photoMissing'] ?? false))
    {
      $gallery = is_array($item['gallery'] ?? null) ? $item['gallery'] : [];
      if ($gallery === [] && is_string($item['image'] ?? null))
      {
        $gallery = [['src' => $item['image'], 'alt' => '']];
      }
      foreach ($gallery as $photo)
      {
        $src = is_string($photo['src'] ?? null) ? trim($photo['src']) : '';
        if ($src === '' || str_ends_with($src, 'logo-staff.svg'))
        {
          continue;
        }
        $resolved = str_starts_with($src, 'https://')
          ? $src
          : (str_starts_with($src, '/') ? SeoUrlRouter::canonicalAbsoluteUrl($origin, $src) : '');
        if ($resolved !== '' && !in_array($resolved, $images, true))
        {
          if ($images === [])
          {
            $primaryImageAlt = trim((string) ($photo['alt'] ?? ''));
          }
          $images[] = $resolved;
          if (count($images) >= 5)
          {
            break;
          }
        }
      }
    }

    $variants = [];
    foreach (is_array($item['variants'] ?? null) ? $item['variants'] : [] as $variant)
    {
      if (!is_array($variant))
      {
        continue;
      }
      $vPrice = isset($variant['price']) && is_numeric($variant['price']) ? (int) $variant['price'] : 0;
      if ($vPrice <= 0)
      {
        continue;
      }
      $vStock = isset($variant['stock']) && is_numeric($variant['stock']) ? (int) $variant['stock'] : 0;
      $variants[] = [
        'name' => trim((string) ($variant['name'] ?? '')),
        'sku' => trim((string) ($variant['sku'] ?? '')),
        'price' => $vPrice,
        'inStock' => $vStock > 0 || ($item['customBouquet'] ?? false) && ($item['customizationAvailable'] ?? false),
      ];
    }

    $fallbackPrice = null;
    if (isset($item['price']) && is_numeric($item['price']) && (int) $item['price'] > 0)
    {
      $fallbackPrice = (int) $item['price'];
    }
    elseif (isset($item['priceRupiah']) && is_numeric($item['priceRupiah']) && (int) $item['priceRupiah'] > 0)
    {
      $fallbackPrice = (int) $item['priceRupiah'];
    }
    elseif (isset($item['minPrice']) && is_numeric($item['minPrice']) && (int) $item['minPrice'] > 0)
    {
      $fallbackPrice = (int) $item['minPrice'];
    }

    $prices = array_column($variants, 'price');
    $minPrice = $prices !== [] ? min($prices) : $fallbackPrice;
    $maxPrice = $prices !== [] ? max($prices) : $fallbackPrice;

    $anyVariantInStock = array_reduce(
      $variants,
      static fn (bool $carry, array $variant): bool => $carry || $variant['inStock'],
      false
    );
    $inStock = $anyVariantInStock
      || ($item['inStock'] ?? null) === true
      || ((int) ($item['availableStock'] ?? 0) > 0)
      || (($item['stockStatus'] ?? '') === 'TERSEDIA')
      || (($item['customBouquet'] ?? false) && ($item['customizationAvailable'] ?? false));

    $brand = trim((string) ($item['brand'] ?? ''));

    return [
      'name' => trim((string) ($item['name'] ?? '')),
      'sku' => is_string($item['sku'] ?? null) ? trim($item['sku']) : null,
      'brand' => $brand !== '' ? $brand : $siteName,
      'category' => trim((string) ($item['category'] ?? '')),
      'price' => $fallbackPrice,
      'minPrice' => $minPrice,
      'maxPrice' => $maxPrice,
      'inStock' => $inStock,
      'images' => $images,
      'primaryImageAlt' => $primaryImageAlt,
      'variants' => $variants,
    ];
  }

  private static function extractFaqSchema(string $html): ?array
  {
    if (!str_contains($html, 'info-itemfaq'))
    {
      return null;
    }
    $count = preg_match_all(
      '~<details\b[^>]*class=["\'][^"\']*\binfo-itemfaq\b[^"\']*["\'][^>]*>.*?<summary\b[^>]*>(.*?)</summary>.*?<div\b[^>]*class=["\'][^"\']*\binfo-isijawaban\b[^"\']*["\'][^>]*>(.*?)</div>\s*</details>~is',
      $html,
      $matches,
      PREG_SET_ORDER
    );
    if ($count === false || $count === 0)
    {
      return null;
    }
    $normalize = static function (string $fragment): string
    {
      $text = html_entity_decode(strip_tags($fragment), ENT_QUOTES | ENT_HTML5, 'UTF-8');
      return trim((string) preg_replace('/\s+/u', ' ', $text));
    };
    $entities = [];
    foreach ($matches as $match)
    {
      $question = $normalize($match[1]);
      $answer = $normalize($match[2]);
      if ($question === '' || $answer === '')
      {
        continue;
      }
      $entities[] = [
        '@type' => 'Question',
        'name' => $question,
        'acceptedAnswer' => [
          '@type' => 'Answer',
          'text' => $answer,
        ],
      ];
    }
    if ($entities === [])
    {
      return null;
    }
    return [
      '@context' => 'https://schema.org',
      '@type' => 'FAQPage',
      'mainEntity' => $entities,
    ];
  }

  private static function floristSchema(string $origin, array $data): array
  {
    return [
      '@context' => 'https://schema.org',
      '@type' => 'Florist',
      'additionalType' => 'https://schema.org/GardenStore',
      '@id' => $origin . '/#florist',
      'name' => $data['siteName'],
      'alternateName' => ['RylVa Green Bandung', 'Toko Tanaman Bandung RylVa Green'],
      'description' => 'Toko tanaman hias, florist, buket bunga segar, buket kustom, pot, media tanam, dan perlengkapan berkebun di Bandung, Jawa Barat.',
      'keywords' => 'RylVa Green, toko tanaman bandung, toko tanaman hias bandung, florist bandung, buket bunga bandung, buket kustom bandung, perlengkapan berkebun bandung',
      'url' => $origin . '/',
      'image' => $origin . $data['image'],
      'logo' => $origin . self::SQUARE_LOGO_PATH,
      'telephone' => self::STORE_TELEPHONE,
      'email' => self::STORE_EMAIL,
      'priceRange' => 'Rp',
      'address' => [
        '@type' => 'PostalAddress',
        'addressLocality' => 'Bandung',
        'addressRegion' => 'Jawa Barat',
        'addressCountry' => 'ID',
      ],
      'areaServed' => [
        ['@type' => 'City', 'name' => 'Bandung'],
        ['@type' => 'AdministrativeArea', 'name' => 'Bandung Barat'],
        ['@type' => 'City', 'name' => 'Cimahi'],
        ['@type' => 'AdministrativeArea', 'name' => 'Jawa Barat'],
        ['@type' => 'Country', 'name' => 'Indonesia'],
      ],
      'openingHoursSpecification' => [
        [
          '@type' => 'OpeningHoursSpecification',
          'dayOfWeek' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'],
          'opens' => '08:00',
          'closes' => '17:00',
        ],
        [
          '@type' => 'OpeningHoursSpecification',
          'dayOfWeek' => ['Saturday'],
          'opens' => '09:00',
          'closes' => '15:00',
        ],
      ],
    ];
  }

  private static function buildStructuredData(
    string $path,
    string $origin,
    string $canonicalUrl,
    array $page,
    array $data,
    ?array $structuredProduct,
    ?array $breadcrumbItem,
    ?array $articleItem
  ): array
  {
    if (!($page['indexable'] ?? false))
    {
      return [];
    }

    $schemas = [];
    if ($path === '/pages/public/home.html')
    {
      $schemas[] = [
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        '@id' => $origin . '/#organization',
        'name' => $data['siteName'],
        'alternateName' => 'RylVa Green Bandung',
        'description' => 'Toko tanaman hias, florist, buket bunga segar, buket kustom, dan perlengkapan berkebun di Bandung, Indonesia.',
        'url' => $origin . '/',
        'logo' => [
          '@type' => 'ImageObject',
          'url' => $origin . self::SQUARE_LOGO_PATH,
          'width' => 512,
          'height' => 512,
        ],
        'email' => self::STORE_EMAIL,
        'telephone' => self::STORE_TELEPHONE,
        'address' => [
          '@type' => 'PostalAddress',
          'addressLocality' => 'Bandung',
          'addressRegion' => 'Jawa Barat',
          'addressCountry' => 'ID',
        ],
        'contactPoint' => [
          '@type' => 'ContactPoint',
          'telephone' => self::STORE_TELEPHONE,
          'email' => self::STORE_EMAIL,
          'contactType' => 'customer service',
          'areaServed' => 'ID',
          'availableLanguage' => ['Indonesian'],
        ],
      ];
      $schemas[] = [
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        '@id' => $origin . '/#website',
        'name' => $data['siteName'],
        'url' => $origin . '/',
        'inLanguage' => 'id-ID',
        'potentialAction' => [
          '@type' => 'SearchAction',
          'target' => SeoUrlRouter::canonicalAbsoluteUrl($origin, '/pages/public/catalog.html') . '?q={search_term_string}',
          'query-input' => 'required name=search_term_string',
        ],
      ];
      $schemas[] = self::floristSchema($origin, $data);
      return $schemas;
    }

    // Breadcrumb untuk halaman publik selain beranda
    $crumbs = [
      ['@type' => 'ListItem', 'position' => 1, 'name' => 'Beranda', 'item' => $origin . '/'],
    ];
    if ($path === '/pages/public/product-detail.html' && $breadcrumbItem !== null)
    {
      $crumbs[] = ['@type' => 'ListItem', 'position' => 2, 'name' => 'Katalog', 'item' => SeoUrlRouter::canonicalAbsoluteUrl($origin, '/pages/public/catalog.html')];
      $crumbs[] = ['@type' => 'ListItem', 'position' => 3, 'name' => $breadcrumbItem['name'], 'item' => $canonicalUrl];
    }
    elseif ($path === '/pages/public/category.html' && $breadcrumbItem !== null)
    {
      $crumbs[] = ['@type' => 'ListItem', 'position' => 2, 'name' => 'Kategori', 'item' => SeoUrlRouter::canonicalAbsoluteUrl($origin, '/pages/public/category.html')];
      $crumbs[] = ['@type' => 'ListItem', 'position' => 3, 'name' => $breadcrumbItem['name'], 'item' => $canonicalUrl];
    }
    elseif ($path === '/pages/public/care-guide-detail.html' && $breadcrumbItem !== null)
    {
      $crumbs[] = ['@type' => 'ListItem', 'position' => 2, 'name' => 'Panduan Perawatan', 'item' => SeoUrlRouter::canonicalAbsoluteUrl($origin, '/pages/public/care-guides.html')];
      $crumbs[] = ['@type' => 'ListItem', 'position' => 3, 'name' => $breadcrumbItem['name'], 'item' => $canonicalUrl];
    }
    else
    {
      $crumbs[] = [
        '@type' => 'ListItem',
        'position' => 2,
        'name' => trim(explode('|', (string) $page['title'])[0]),
        'item' => $canonicalUrl,
      ];
    }
    $schemas[] = [
      '@context' => 'https://schema.org',
      '@type' => 'BreadcrumbList',
      'itemListElement' => $crumbs,
    ];

    if ($path === '/pages/public/contact.html')
    {
      $schemas[] = self::floristSchema($origin, $data);
    }

    if ($articleItem !== null)
    {
      $schemas[] = [
        '@context' => 'https://schema.org',
        '@type' => 'Article',
        'headline' => $articleItem['headline'],
        'description' => $articleItem['description'],
        'inLanguage' => 'id-ID',
        'url' => $canonicalUrl,
        'mainEntityOfPage' => [
          '@type' => 'WebPage',
          '@id' => $canonicalUrl,
        ],
        'image' => [$origin . $data['image']],
        'author' => [
          '@type' => 'Organization',
          'name' => $data['siteName'],
          'url' => $origin . '/',
        ],
        'publisher' => [
          '@type' => 'Organization',
          'name' => $data['siteName'],
          'logo' => [
            '@type' => 'ImageObject',
            'url' => $origin . self::SQUARE_LOGO_PATH,
            'width' => 512,
            'height' => 512,
          ],
        ],
      ];
    }

    if ($structuredProduct !== null && $structuredProduct['name'] !== '')
    {
      $productImages = $structuredProduct['images'] !== []
        ? $structuredProduct['images']
        : [$origin . $data['image']];
      $productSchema = [
        '@context' => 'https://schema.org',
        '@type' => 'Product',
        'name' => $structuredProduct['name'],
        'description' => $page['description'],
        'image' => $productImages,
        'brand' => ['@type' => 'Brand', 'name' => $structuredProduct['brand']],
        'url' => $canonicalUrl,
      ];
      if ($structuredProduct['sku'] !== null && $structuredProduct['sku'] !== '')
      {
        $productSchema['sku'] = $structuredProduct['sku'];
      }
      if ($structuredProduct['category'] !== '')
      {
        $productSchema['category'] = $structuredProduct['category'];
      }

      $returnPolicy = [
        '@type' => 'MerchantReturnPolicy',
        'applicableCountry' => 'ID',
        'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
        'merchantReturnDays' => 1,
        'returnMethod' => 'https://schema.org/ReturnByMail',
        'returnFees' => 'https://schema.org/FreeReturn',
      ];
      $shippingDetails = [
        '@type' => 'OfferShippingDetails',
        'shippingDestination' => [
          '@type' => 'DefinedRegion',
          'addressCountry' => 'ID',
        ],
        'deliveryTime' => [
          '@type' => 'ShippingDeliveryTime',
          'handlingTime' => [
            '@type' => 'QuantitativeValue',
            'minValue' => 0,
            'maxValue' => 2,
            'unitCode' => 'DAY',
          ],
          'transitTime' => [
            '@type' => 'QuantitativeValue',
            'minValue' => 0,
            'maxValue' => 4,
            'unitCode' => 'DAY',
          ],
        ],
      ];
      $seller = ['@type' => 'Organization', 'name' => $data['siteName']];

      $variants = $structuredProduct['variants'];
      $minPrice = $structuredProduct['minPrice'];
      $maxPrice = $structuredProduct['maxPrice'];

      if (count($variants) > 1 && $minPrice !== null && $maxPrice !== null && $minPrice < $maxPrice)
      {
        $variantOffers = [];
        foreach (array_slice($variants, 0, 20) as $variant)
        {
          $offer = [
            '@type' => 'Offer',
            'url' => $canonicalUrl,
            'priceCurrency' => 'IDR',
            'price' => (string) $variant['price'],
            'itemCondition' => 'https://schema.org/NewCondition',
            'availability' => $variant['inStock']
              ? 'https://schema.org/InStock'
              : 'https://schema.org/OutOfStock',
            'seller' => $seller,
            'hasMerchantReturnPolicy' => $returnPolicy,
            'shippingDetails' => $shippingDetails,
          ];
          if ($variant['sku'] !== '')
          {
            $offer['sku'] = $variant['sku'];
          }
          if ($variant['name'] !== '')
          {
            $offer['name'] = $variant['name'];
          }
          $variantOffers[] = $offer;
        }
        $productSchema['offers'] = [
          '@type' => 'AggregateOffer',
          'url' => $canonicalUrl,
          'priceCurrency' => 'IDR',
          'lowPrice' => (string) $minPrice,
          'highPrice' => (string) $maxPrice,
          'offerCount' => count($variants),
          'availability' => $structuredProduct['inStock']
            ? 'https://schema.org/InStock'
            : 'https://schema.org/OutOfStock',
          'offers' => $variantOffers,
        ];
      }
      elseif ($minPrice !== null && $minPrice > 0)
      {
        $productSchema['offers'] = [
          '@type' => 'Offer',
          'url' => $canonicalUrl,
          'priceCurrency' => 'IDR',
          'price' => (string) $minPrice,
          'itemCondition' => 'https://schema.org/NewCondition',
          'availability' => $structuredProduct['inStock']
            ? 'https://schema.org/InStock'
            : 'https://schema.org/OutOfStock',
          'seller' => $seller,
          'hasMerchantReturnPolicy' => $returnPolicy,
          'shippingDetails' => $shippingDetails,
        ];
      }
      $schemas[] = $productSchema;
    }

    return $schemas;
  }
}
