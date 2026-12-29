<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\PublicStore;

use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\PublicCatalogRepository;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Http\SeoUrlRouter;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use Throwable;

/**
 * Menyajikan robots.txt dan sitemap.xml dinamis berbasis alamat ramah SEO.
 * Pada lingkungan non-produksi, robots.txt otomatis menutup seluruh perayapan.
 */
final class SeoDiscoveryController
{
  public const GENERATED_SITEMAP_MARKER = '<!-- rylva-generated-sitemap -->';

  public function __construct(private readonly ?PDO $connection = null)
  {
  }

  public static function create(): self
  {
    try
    {
      $connection = AppConfig::boolean('BACKEND_ENABLED') ? DatabaseConnection::get() : null;
    }
    catch (Throwable)
    {
      $connection = null;
    }
    return new self($connection);
  }

  public function robots(Request $request): Response
  {
    $isProduction = strtolower((string) AppConfig::get('APP_ENV', 'development')) === 'production';
    if (!$isProduction)
    {
      $body = "User-agent: *\nDisallow: /\n";
      return new Response($body, 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        'Cache-Control' => 'no-store',
      ]);
    }

    $origin = $this->canonicalOrigin();
    $lines = [
      'User-agent: *',
      'Allow: /',
      'Allow: /api/catalog',
      'Allow: /api/home-offers',
      'Allow: /api/bouquet',
      'Allow: /catalog/image',
      'Allow: /index.php?route=%2Fapi%2Fcatalog',
      'Allow: /index.php?route=/api/catalog',
      'Allow: /index.php?route=%2Fapi%2Fhome-offers',
      'Allow: /index.php?route=/api/home-offers',
      'Allow: /index.php?route=%2Fapi%2Fbouquet',
      'Allow: /index.php?route=/api/bouquet',
      'Allow: /index.php?route=%2Fcatalog%2Fimage',
      'Allow: /index.php?route=/catalog/image',
      'Disallow: /staf',
      'Disallow: /staf/',
      'Disallow: /staff/',
      'Disallow: /super/',
      'Disallow: /akun',
      'Disallow: /keranjang',
      'Disallow: /wishlist',
      'Disallow: /checkout',
      'Disallow: /pembayaran',
      'Disallow: /pesanan-saya',
      'Disallow: /pesanan',
      'Disallow: /invoice',
      'Disallow: /masuk',
      'Disallow: /daftar',
      'Disallow: /verifikasi-email',
      'Disallow: /lupa-sandi',
      'Disallow: /reset-sandi',
      'Disallow: /api/',
      'Disallow: /auth/',
      'Disallow: /me',
      'Disallow: /webhooks/',
      'Disallow: /pages/',
      'Disallow: /index.php',
      '',
      'Sitemap: ' . $origin . '/sitemap.xml',
      '',
    ];

    return new Response(implode("\n", $lines), 200, [
      'Content-Type' => 'text/plain; charset=utf-8',
      'Cache-Control' => 'public, max-age=3600',
    ]);
  }

  public function sitemap(Request $request): Response
  {
    $built = $this->buildSitemapData();
    $isProduction = strtolower((string) AppConfig::get('APP_ENV', 'development')) === 'production';
    return new Response($built['xml'], 200, [
      'Content-Type' => 'application/xml; charset=utf-8',
      'Cache-Control' => $isProduction ? 'public, max-age=1800' : 'no-store',
    ]);
  }

  /**
   * Membangun XML sitemap lengkap (halaman statis, panduan, domain kategori, kategori, dan produk + gambar utama).
   *
   * @return array{xml: string, urlCount: int, imageCount: int}
   */
  public function buildSitemapData(?string $mode = null): array
  {
    $origin = $this->canonicalOrigin();
    $activeMode = $mode ?? SeoUrlRouter::configuredMode();
    $metadata = json_decode(
      (string) file_get_contents(dirname(__DIR__, 4) . '/config/page-metadata.json'),
      true,
      64,
      JSON_THROW_ON_ERROR
    );

    $entries = [];
    $add = static function (
      string $url,
      ?string $lastmod = null,
      string $changefreq = 'weekly',
      string $priority = '0.7',
      array $images = []
    ) use (&$entries): void
    {
      if (!isset($entries[$url]))
      {
        $entries[$url] = [
          'loc' => $url,
          'lastmod' => $lastmod,
          'changefreq' => $changefreq,
          'priority' => $priority,
          'images' => $images,
        ];
      }
    };

    // 1. Halaman publik statis yang dapat diindeks
    $dynamicOnly = ['/pages/public/product-detail.html', '/pages/public/care-guide-detail.html'];
    foreach ($metadata['pages'] ?? [] as $logicalPath => $pageMeta)
    {
      if (!($pageMeta['indexable'] ?? false) || in_array($logicalPath, $dynamicOnly, true))
      {
        continue;
      }
      $priority = match ($logicalPath)
      {
        '/pages/public/home.html' => '1.0',
        '/pages/public/catalog.html', '/pages/public/category.html' => '0.9',
        '/pages/public/new-collection.html', '/pages/public/special-offers.html', '/pages/public/care-guides.html', '/pages/customer/bouquet-customizer.html' => '0.8',
        default => '0.6',
      };
      $changefreq = in_array($logicalPath, [
        '/pages/public/home.html',
        '/pages/public/catalog.html',
        '/pages/public/new-collection.html',
        '/pages/public/special-offers.html',
      ], true)
        ? 'daily'
        : 'monthly';
      $add(SeoUrlRouter::canonicalAbsoluteUrl($origin, $logicalPath, $activeMode), null, $changefreq, $priority);
    }

    // 2. Artikel panduan perawatan
    foreach (array_keys($metadata['variants']['/pages/public/care-guide-detail.html']['items'] ?? []) as $guideSlug)
    {
      if (SeoUrlRouter::isSafeSlug((string) $guideSlug))
      {
        $add(
          SeoUrlRouter::canonicalAbsoluteUrl(
            $origin,
            '/pages/public/care-guide-detail.html?guide=' . rawurlencode((string) $guideSlug),
            $activeMode
          ),
          null,
          'monthly',
          '0.7'
        );
      }
    }

    // 3. Domain kategori, kategori aktif, dan produk aktif (termasuk gambar utama) dari basis data langsung
    if ($this->connection !== null)
    {
      try
      {
        $categories = $this->connection->query(
          "SELECT id, slug_kategori, kelompok_domain, diperbarui_pada
           FROM kategori_produk
           WHERE status_aktif = 'AKTIF' AND slug_kategori <> ''
           ORDER BY urutan_tampil, id"
        )->fetchAll(PDO::FETCH_ASSOC);

        $activeDomains = [];
        foreach ($categories as $category)
        {
          $slug = (string) ($category['slug_kategori'] ?? '');
          if (!SeoUrlRouter::isSafeSlug($slug) || !PublicCatalogRepository::categoryVisible($this->connection, (int) $category['id']))
          {
            continue;
          }
          $lastmod = $this->formatDate($category['diperbarui_pada'] ?? null);
          $domain = strtoupper(trim((string) ($category['kelompok_domain'] ?? '')));
          if ($domain !== '' && in_array($domain, TaxonomyInput::DOMAINS, true))
          {
            if (!isset($activeDomains[$domain]) || ($lastmod !== null && ($activeDomains[$domain] === null || $lastmod > $activeDomains[$domain])))
            {
              $activeDomains[$domain] = $lastmod;
            }
          }
          $add(
            SeoUrlRouter::canonicalAbsoluteUrl(
              $origin,
              '/pages/public/category.html?category=' . rawurlencode($slug),
              $activeMode
            ),
            $lastmod,
            'weekly',
            '0.8'
          );
        }

        foreach ($activeDomains as $domain => $domainLastmod)
        {
          $add(
            SeoUrlRouter::canonicalAbsoluteUrl(
              $origin,
              '/pages/public/category.html?domain=' . rawurlencode($domain),
              $activeMode
            ),
            $domainLastmod,
            'weekly',
            '0.85'
          );
        }

        $products = $this->connection->query(
          'SELECT p.id, p.nama_produk, p.slug_produk, p.kategori_utama_id, p.diperbarui_pada,
             (SELECT g.kunci_penyimpanan_berkas
              FROM gambar_produk g
              WHERE g.produk_id = p.id
              ORDER BY g.status_gambar_utama DESC, g.urutan_tampil, g.id
              LIMIT 1) AS primary_image_key
           FROM produk p
           WHERE ' . PublicCatalogRepository::visibleSql('p') . "
             AND p.slug_produk <> ''
           ORDER BY p.diperbarui_pada DESC, p.id DESC
           LIMIT 5000"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($products as $product)
        {
          $slug = (string) ($product['slug_produk'] ?? '');
          $categoryId = (int) ($product['kategori_utama_id'] ?? 0);
          if (!SeoUrlRouter::isSafeSlug($slug)
            || ($categoryId > 0 && !PublicCatalogRepository::categoryVisible($this->connection, $categoryId)))
          {
            continue;
          }
          $lastmod = $this->formatDate($product['diperbarui_pada'] ?? null);
          $images = [];
          $imageKey = trim((string) ($product['primary_image_key'] ?? ''));
          if ($imageKey !== '')
          {
            $images[] = [
              'loc' => SeoUrlRouter::canonicalAbsoluteUrl(
                $origin,
                '/catalog/image?key=' . rawurlencode($imageKey),
                $activeMode
              ),
              'title' => trim((string) ($product['nama_produk'] ?? '')),
            ];
          }
          $add(
            SeoUrlRouter::canonicalAbsoluteUrl(
              $origin,
              '/pages/public/product-detail.html?product=' . rawurlencode($slug),
              $activeMode
            ),
            $lastmod,
            'weekly',
            '0.8',
            $images
          );
        }
      }
      catch (Throwable)
      {
        // Tetap sajikan halaman statis publik meskipun pembacaan katalog DB sedang tidak tersedia.
      }
    }

    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $imageCount = 0;
    $xml = [
      '<?xml version="1.0" encoding="UTF-8"?>',
      self::GENERATED_SITEMAP_MARKER,
      '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">',
    ];
    foreach ($entries as $entry)
    {
      $xml[] = '  <url>';
      $xml[] = '    <loc>' . $escape($entry['loc']) . '</loc>';
      if ($entry['lastmod'] !== null)
      {
        $xml[] = '    <lastmod>' . $escape($entry['lastmod']) . '</lastmod>';
      }
      $xml[] = '    <changefreq>' . $escape($entry['changefreq']) . '</changefreq>';
      $xml[] = '    <priority>' . $escape($entry['priority']) . '</priority>';
      foreach ($entry['images'] as $image)
      {
        $imageCount++;
        $xml[] = '    <image:image>';
        $xml[] = '      <image:loc>' . $escape($image['loc']) . '</image:loc>';
        if ($image['title'] !== '')
        {
          $xml[] = '      <image:title>' . $escape($image['title']) . '</image:title>';
        }
        $xml[] = '    </image:image>';
      }
      $xml[] = '  </url>';
    }
    $xml[] = '</urlset>';

    return [
      'xml' => implode("\n", $xml) . "\n",
      'urlCount' => count($entries),
      'imageCount' => $imageCount,
    ];
  }

  private function canonicalOrigin(): string
  {
    $isProduction = strtolower((string) AppConfig::get('APP_ENV', 'development')) === 'production';
    $configured = trim((string) AppConfig::get('APP_BASE_URL', ''));
    if ($isProduction && $configured !== '')
    {
      $parts = parse_url($configured);
      if (is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !empty($parts['host']))
      {
        return 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
      }
    }
    $metadata = json_decode(
      (string) file_get_contents(dirname(__DIR__, 4) . '/config/page-metadata.json'),
      true,
      64,
      JSON_THROW_ON_ERROR
    );
    return rtrim((string) ($metadata['origin'] ?? 'https://rylvagreen.biz.id'), '/');
  }

  private function formatDate(mixed $value): ?string
  {
    if (!is_string($value) || trim($value) === '')
    {
      return null;
    }
    $timestamp = strtotime($value . ' UTC');
    return $timestamp === false ? null : gmdate('Y-m-d', $timestamp);
  }
}
