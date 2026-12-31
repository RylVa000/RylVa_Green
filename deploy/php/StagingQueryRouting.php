<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Http\PageMetadata;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Http\SeoUrlRouter;

final class StagingQueryRouting
{
  public const CLIENT_SCRIPT_VERSIONED = '/assets/js/shared/query-routing.v20261231-sec-qa-r3.js';
  public const CLIENT_SCRIPT_DEFAULT = '/assets/js/shared/query-routing.js';

  private const VERSIONED_STOREFRONT_SCRIPTS = [
    'shared/backend-client' => '/assets/js/shared/backend-client.v20261225-buket-konva.js',
    'storefront/orders-live-repository' => '/assets/js/storefront/orders-live-repository.v20261225-p5-seo-r3.js',
    'storefront/my-orders' => '/assets/js/storefront/my-orders.v20261225-p5-seo-r3.js',
    'storefront/order-detail' => '/assets/js/storefront/order-detail.v20261225-p5-seo-r3.js',
    'storefront/order-invoice' => '/assets/js/storefront/order-invoice.v20261225-p5-seo-r3.js',
    'storefront/cart' => '/assets/js/storefront/cart.v20261231-cart-stock-r6.js',
    'storefront/checkout' => '/assets/js/storefront/checkout.v20261231-stock-ux-r5.js',
    'storefront/bouquet-konva-stage' => '/assets/js/storefront/bouquet-konva-stage.v20261225-buket-konva-r5.js',
    'storefront/bouquet-customizer' => '/assets/js/storefront/bouquet-customizer.v20261231-sec-qa-r3.js',
    'storefront/homepage' => '/assets/js/storefront/homepage.v20261231-sec-qa-r3.js',
    'storefront/homepage-header' => '/assets/js/storefront/homepage-header.v20261231-cart-stock-r6.js',
    'storefront/information-pages' => '/assets/js/storefront/information-pages.v20261231-promo-editorial-r1.js',
    'storefront/care-guides' => '/assets/js/storefront/care-guides.v20261231-promo-editorial-r1.js',
    'storefront/care-guide-detail' => '/assets/js/storefront/care-guide-detail.v20261231-promo-editorial-r1.js',
    'storefront/public-catalog-adapter' => '/assets/js/storefront/public-catalog-adapter.v20261229-katalog-promo-r3.js',
    'storefront/catalog-publishing-adapter' => '/assets/js/storefront/catalog-publishing-adapter.v20261231-sec-qa-r3.js',
    'storefront/public-catalog' => '/assets/js/storefront/public-catalog.v20261231-sec-qa-r3.js',
    'storefront/storefront-product-card' => '/assets/js/storefront/storefront-product-card.v20261229-katalog-promo-r3.js',
    'storefront/storefront-shell' => '/assets/js/storefront/storefront-shell.v20261231-sec-qa-r3.js',
    'storefront/product-detail' => '/assets/js/storefront/product-detail.v20261231-batch-expiry-r7.js',
    'storefront/wishlist' => '/assets/js/storefront/wishlist.v20261231-sec-qa-r3.js',
    'staff/catalog/products-entry' => '/assets/js/staff/catalog/products-entry.v20261231-batch-expiry-r7.js',
    'staff/production/bouquet-production' => '/assets/js/staff/production/bouquet-production.v20261225-buket-konva-r4.js',
    'staff/production/bouquet-editor' => '/assets/js/staff/production/bouquet-editor.v20261225-buket-konva-r3.js',
  ];

  private const VERSIONED_STOREFRONT_STYLES = [
    'storefront/homepage' => '/assets/css/storefront/homepage.v20261231-policy-ops-r1.css',
    'storefront/homepage-header' => '/assets/css/storefront/homepage-header.v20261231-cart-stock-r6.css',
    'storefront/cart' => '/assets/css/storefront/cart.v20261231-cart-stock-r6.css',
    'storefront/checkout' => '/assets/css/storefront/checkout.v20261231-stock-ux-r5.css',
    'storefront/public-catalog' => '/assets/css/storefront/public-catalog.v20261229-katalog-promo-r3.css',
    'storefront/storefront-shell' => '/assets/css/storefront/storefront-shell.v20261229-katalog-promo-r3.css',
    'storefront/product-detail' => '/assets/css/storefront/product-detail.v20261229-katalog-promo-r3.css',
    'staff/catalog/products-backend' => '/assets/css/staff/catalog/products-backend.v20261231-batch-expiry-r7.css',
    'storefront/bouquet-customizer' => '/assets/css/storefront/bouquet-customizer.v20261225-buket-konva-r6.css',
    'staff/production/bouquet-production' => '/assets/css/staff/production/bouquet-production.v20261225-buket-konva-r4.css',
  ];

  private const PUBLIC_PAGE_LINKS = [
    'Beranda' => ['logical' => '/pages/public/home.html', 'replaceAttr' => true],
    'Semua Produk' => ['logical' => '/pages/public/catalog.html', 'replaceAttr' => true],
    'Buket Kustom' => ['logical' => '/pages/customer/bouquet-customizer.html', 'replaceAttr' => true],
    'Buket Costum' => ['logical' => '/pages/customer/bouquet-customizer.html', 'replaceAttr' => true],
    'Koleksi Baru' => ['logical' => '/pages/public/new-collection.html', 'replaceAttr' => true],
    'Promo Spesial' => ['logical' => '/pages/public/special-offers.html', 'replaceAttr' => true],
    'Mitra Florist' => ['logical' => '/pages/public/florist-partners.html', 'replaceAttr' => true],
    'Pusat Bantuan' => ['logical' => '/pages/public/faq.html', 'replaceAttr' => false],
    'FAQ' => ['logical' => '/pages/public/faq.html', 'replaceAttr' => false],
    'Hubungi Kami' => ['logical' => '/pages/public/contact.html', 'replaceAttr' => false],
    'Kontak' => ['logical' => '/pages/public/contact.html', 'replaceAttr' => false],
    'Informasi Pengiriman' => ['logical' => '/pages/public/shipping-information.html', 'replaceAttr' => false],
    'Pembatalan & Refund' => ['logical' => '/pages/public/cancellation-refund.html', 'replaceAttr' => false],
    'Syarat & Ketentuan' => ['logical' => '/pages/public/terms-conditions.html', 'replaceAttr' => false],
    'Kebijakan Privasi' => ['logical' => '/pages/public/privacy-policy.html', 'replaceAttr' => false],
    'Cara Memesan' => ['logical' => '/pages/public/how-to-order.html', 'replaceAttr' => false],
    'Tentang Kami' => ['logical' => '/pages/public/about.html', 'replaceAttr' => false],
    'Panduan Perawatan' => ['logical' => '/pages/public/care-guides.html', 'replaceAttr' => false],
  ];

  private const PUBLIC_CATEGORY_LINKS = [
    'Tanaman Hias' => ['id' => 'plants', 'live' => '/pages/public/category.html?domain=TANAMAN_HIAS', 'preview' => '/pages/public/category.html?category=plants'],
    'Buket Bunga' => ['id' => 'bouquet', 'live' => '/pages/public/category.html?domain=FLORIST_DAN_BUKET', 'preview' => '/pages/public/category.html?category=bouquet'],
    'Terrarium & Moss' => ['id' => 'terrarium', 'live' => '/pages/public/catalog.html?q=terrarium', 'preview' => '/pages/public/category.html?category=terrarium'],
    'Media Tanam' => ['id' => 'media', 'live' => '/pages/public/category.html?domain=MEDIA_TANAM', 'preview' => '/pages/public/category.html?category=media'],
    'Pot & Vas' => ['id' => 'pots', 'live' => '/pages/public/category.html?domain=POT_DAN_VAS', 'preview' => '/pages/public/category.html?category=pots'],
    'Alat Berkebun' => ['id' => 'tools', 'live' => '/pages/public/category.html?domain=ALAT_BERKEBUN', 'preview' => '/pages/public/category.html?category=tools'],
    'Perlengkapan Berkebun' => ['id' => 'tools', 'live' => '/pages/public/category.html?domain=ALAT_BERKEBUN', 'preview' => '/pages/public/category.html?category=tools'],
    'Pupuk & Nutrisi' => ['id' => 'nutrients', 'live' => '/pages/public/category.html?domain=PUPUK_DAN_PERAWATAN', 'preview' => '/pages/public/category.html?category=media'],
    'Benih & Bibit' => ['id' => 'seeds', 'live' => '/pages/public/category.html?domain=BENIH_DAN_BIJI', 'preview' => '/pages/public/category.html?category=seeds'],
    'Aksesori Berkebun' => ['id' => 'accessories', 'live' => '/pages/public/category.html?domain=PERLENGKAPAN_DEKORASI', 'preview' => '/pages/public/category.html?category=accessories'],
  ];

  private const HOME_COLLECTION_LINKS = [
    'all' => ['category' => null, 'live' => '/pages/public/catalog.html', 'preview' => '/pages/public/catalog.html'],
    'plants' => ['category' => 'plants', 'live' => '/pages/public/category.html?domain=TANAMAN_HIAS', 'preview' => '/pages/public/category.html?category=plants'],
    'tools' => ['category' => 'tools', 'live' => '/pages/public/category.html?domain=ALAT_BERKEBUN', 'preview' => '/pages/public/category.html?category=tools'],
    'indoor' => ['category' => 'plants', 'live' => '/pages/public/category.html?domain=TANAMAN_HIAS', 'preview' => '/pages/public/category.html?category=plants'],
    'outdoor' => ['category' => 'outdoor', 'live' => '/pages/public/category.html?domain=TANAMAN_HIAS', 'preview' => '/pages/public/category.html?category=plants'],
    'bouquet' => ['category' => 'bouquet', 'live' => '/pages/public/category.html?domain=FLORIST_DAN_BUKET', 'preview' => '/pages/public/category.html?category=bouquet'],
    'terrarium' => ['category' => 'terrarium', 'live' => '/pages/public/catalog.html?q=terrarium', 'preview' => '/pages/public/category.html?category=terrarium'],
    'pots' => ['category' => 'pots', 'live' => '/pages/public/category.html?domain=POT_DAN_VAS', 'preview' => '/pages/public/category.html?category=pots'],
    'nutrients' => ['category' => 'nutrients', 'live' => '/pages/public/category.html?domain=PUPUK_DAN_PERAWATAN', 'preview' => '/pages/public/category.html?category=media'],
    'media' => ['category' => 'media', 'live' => '/pages/public/category.html?domain=MEDIA_TANAM', 'preview' => '/pages/public/category.html?category=media'],
    'seeds' => ['category' => 'seeds', 'live' => '/pages/public/category.html?domain=BENIH_DAN_BIJI', 'preview' => '/pages/public/category.html?category=seeds'],
  ];

  public static function mode(?string $override = null): string
  {
    return SeoUrlRouter::configuredMode($override);
  }

  /**
   * @return array{request: Request, redirect: ?string, mode: string}
   */
  public static function resolve(Request $request, ?string $mode = null): array
  {
    return SeoUrlRouter::resolveIncoming($request, $mode);
  }

  public static function request(Request $request, ?string $mode = null): Request
  {
    return SeoUrlRouter::resolveIncoming($request, $mode)['request'];
  }

  public static function href(string $logicalUrl, ?string $mode = null): string
  {
    return SeoUrlRouter::publicUrl($logicalUrl, $mode);
  }

  public static function response(
    Response $response,
    Request $request,
    ?string $mode = null,
    ?string $webAssetsRoot = null
  ): Response
  {
    $activeMode = self::mode($mode);
    $response = PageMetadata::apply($response, $request);
    $headers = $response->headers;
    if (isset($headers['Location']) && str_starts_with($headers['Location'], '/') && !str_starts_with($headers['Location'], '//'))
    {
      $headers['Location'] = self::href($headers['Location'], $activeMode);
    }

    $body = $response->body;
    if (str_starts_with($headers['Content-Type'] ?? '', 'text/html'))
    {
      $logicalUrl = $request->path . ($request->query !== []
        ? '?' . http_build_query($request->query, '', '&', PHP_QUERY_RFC3986)
        : '');
      $publicCurrent = self::href($logicalUrl, $activeMode);
      $base = htmlspecialchars($publicCurrent, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $safeLogical = htmlspecialchars($request->path, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $safeMode = htmlspecialchars($activeMode, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

      // Normalisasi referensi aset relatif agar aman di semua kedalaman URL (mis. /produk/{slug}, /staf/pesanan).
      $body = preg_replace(
        '~\b(src|href)=(["\'])(?:\.\./)+assets/~i',
        '$1=$2/assets/',
        $body
      ) ?? $body;

      $backendLive = AppConfig::boolean('BACKEND_ENABLED')
        || preg_match('/<html\b[^>]*\bdata-backend-enabled=["\']true["\']/i', $body) === 1;

      // Pada mode live, selaraskan tautan kategori contoh di halaman Tentang Kami ke rute domain katalog aktif
      // (mendukung baik HTML mentah /pages/public/catalog.html?category=... maupun HTML rilis pre-adapted /index.php?route=...).
      if ($backendLive && $request->path === '/pages/public/about.html')
      {
        $aboutDomainMap = [
          'plants' => 'TANAMAN_HIAS',
          'bouquet' => 'FLORIST_DAN_BUKET',
          'pots' => 'POT_DAN_VAS',
          'media' => 'MEDIA_TANAM',
          'tools' => 'ALAT_BERKEBUN',
        ];
        $body = preg_replace_callback(
          '~(<a\b[^>]*?\bhref=)(["\'])([^"\'<>]+)\2~i',
          static function (array $matches) use ($aboutDomainMap): string
          {
            $decoded = html_entity_decode($matches[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match('~(?:catalog\.html|/katalog/?)(?:%2F|[?&]|[^"\'<>]*[?&])category=(plants|bouquet|pots|media|tools)(?:&|#|$)~i', $decoded, $catMatch) === 1)
            {
              $domain = $aboutDomainMap[strtolower($catMatch[1])] ?? null;
              if ($domain !== null)
              {
                return $matches[1] . $matches[2] . '/pages/public/category.html?domain=' . $domain . $matches[2];
              }
            }
            return $matches[0];
          },
          $body
        ) ?? $body;
      }

      // Pastikan seluruh tautan halaman di HTML hasil SSR sudah memakai alamat aktif (ramah SEO & non-JS).
      if ($activeMode !== SeoUrlRouter::MODE_QUERY)
      {
        $body = preg_replace_callback(
          '~(<(?:a|area)\b[^>]*?\bhref=)(["\'])([^"\'<>]+)\2~i',
          static function (array $matches) use ($request, $activeMode): string
          {
            $rewritten = SeoUrlRouter::rewriteHtmlHref($request->path, $matches[3], $activeMode);
            if ($rewritten === null)
            {
              return $matches[0];
            }
            $escaped = htmlspecialchars($rewritten, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return $matches[1] . $matches[2] . $escaped . $matches[2];
          },
          $body
        ) ?? $body;
      }

      // Konversi tombol navigasi halaman publik ke <a href> langsung di HTML SSR agar dapat dirayapi Googlebot.
      $body = self::promotePublicNavigationLinks($body, $request->path, $activeMode, $backendLive);

      $scriptPath = self::resolveClientScriptPath($webAssetsRoot);
      $safeScript = htmlspecialchars($scriptPath, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $routingScript = '<script src="' . $safeScript . '" data-logical-page="' . $safeLogical
        . '" data-url-mode="' . $safeMode . '"></script>';

      // Perbarui skrip & stylesheet storefront berversi bila tersedia pada web root.
      if ($webAssetsRoot !== null)
      {
        $assetsBase = rtrim($webAssetsRoot, '/\\');
        foreach (self::VERSIONED_STOREFRONT_SCRIPTS as $scriptBase => $versionedPath)
        {
          if (is_file($assetsBase . $versionedPath))
          {
            $quotedBase = preg_quote($scriptBase, '~');
            $safeTarget = htmlspecialchars($versionedPath, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $body = preg_replace(
              '~(<script\b[^>]*\bsrc=)(["\'])(?:/assets/js/|(?:(?:\.\./)+|\./)?assets/js/)' . $quotedBase . '(?:\.[^"\']*)?\.js(?:\?[^"\']*)?\2~i',
              '$1$2' . $safeTarget . '$2',
              $body
            ) ?? $body;
          }
        }
        foreach (self::VERSIONED_STOREFRONT_STYLES as $styleBase => $versionedPath)
        {
          if (is_file($assetsBase . $versionedPath))
          {
            $quotedBase = preg_quote($styleBase, '~');
            $safeTarget = htmlspecialchars($versionedPath, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $body = preg_replace(
              '~(<link\b[^>]*\bhref=)(["\'])(?:/assets/css/|(?:(?:\.\./)+|\./)?assets/css/)' . $quotedBase . '(?:\.[^"\']*)?\.css(?:\?[^"\']*)?\2~i',
              '$1$2' . $safeTarget . '$2',
              $body
            ) ?? $body;
          }
        }
      }

      $body = preg_replace('/<base\b[^>]*>\s*/i', '', $body) ?? $body;
      if (preg_match('~<script\b[^>]*\bsrc=["\'][^"\']*query-routing(?:\.[^"\']*)?\.js(?:\?[^"\']*)?["\'][^>]*></script>~i', $body) === 1)
      {
        $body = preg_replace(
          '~<script\b[^>]*\bsrc=["\'][^"\']*query-routing(?:\.[^"\']*)?\.js(?:\?[^"\']*)?["\'][^>]*></script>~i',
          $routingScript,
          $body,
          1
        ) ?? $body;
        $body = preg_replace('/<head\b[^>]*>/i', '$0' . "\n  " . '<base href="' . $base . '">', $body, 1) ?? $body;
      }
      else
      {
        $body = preg_replace(
          '/<head\b[^>]*>/i',
          '$0' . "\n  " . '<base href="' . $base . '">' . "\n  " . $routingScript,
          $body,
          1
        ) ?? $body;
      }

      if ($backendLive)
      {
        if (preg_match('/<html\b[^>]*\bdata-backend-enabled=/i', $body) !== 1)
        {
          $body = preg_replace('/<html\b/i', '<html data-backend-enabled="true"', $body, 1) ?? $body;
        }
        $body = preg_replace('~\baria-label=(["\'])Keranjang,\s*\d+\s+produk\s+contoh\1~i', 'aria-label=$1Keranjang$1', $body) ?? $body;
        $previewMode = $request->query['preview'] ?? '';
        if (!in_array($previewMode, ['staff-draft', 'staff-catalog'], true))
        {
          $body = preg_replace_callback(
            '~<(p|div)\b([^>]*\bid=["\']storefront-preview-note["\'][^>]*)>~i',
            static function (array $matches): string
            {
              if (preg_match('/\bhidden\b/i', $matches[2]) === 1)
              {
                return $matches[0];
              }
              return '<' . $matches[1] . $matches[2] . ' hidden>';
            },
            $body
          ) ?? $body;
        }
      }
    }
    return new Response($body, $response->status, $headers);
  }

  /**
   * Mengonversi tombol navigasi publik (<button data-storefront-page> dan kartu kategori beranda)
   * menjadi <a href="..."> pada HTML SSR agar dapat dirayapi Googlebot dengan tampilan visual identik.
   */
  private static function promotePublicNavigationLinks(
    string $html,
    string $currentLogicalPath,
    string $activeMode,
    bool $backendLive
  ): string
  {
    if (!str_contains($html, 'data-storefront-page=') && !str_contains($html, 'data-home-collection='))
    {
      return $html;
    }

    // 1. Konversi <button ... data-storefront-page="..."> untuk halaman & kategori publik yang dapat diindeks
    $html = preg_replace_callback(
      '~<button\b([^>]*\bdata-storefront-page=(["\'])([^"\']+)\2[^>]*)>(.*?)</button>~is',
      static function (array $matches) use ($currentLogicalPath, $activeMode, $backendLive): string
      {
        $rawAttrs = $matches[1];
        $rawLabel = $matches[3];
        $innerHtml = $matches[4];
        $label = html_entity_decode($rawLabel, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $targetLogical = null;
        $replacePageAttr = false;
        $categoryId = null;

        if (isset(self::PUBLIC_PAGE_LINKS[$label]))
        {
          $entry = self::PUBLIC_PAGE_LINKS[$label];
          $targetLogical = $entry['logical'];
          $replacePageAttr = $entry['replaceAttr'];
        }
        elseif (isset(self::PUBLIC_CATEGORY_LINKS[$label]))
        {
          $entry = self::PUBLIC_CATEGORY_LINKS[$label];
          $targetLogical = $backendLive ? $entry['live'] : $entry['preview'];
          $categoryId = $entry['id'];
        }
        else
        {
          return $matches[0];
        }

        $attrs = preg_replace('~\s*\btype=(["\'])button\1~i', '', $rawAttrs) ?? $rawAttrs;
        if ($categoryId !== null)
        {
          $attrs = preg_replace('~\s*\bdata-storefront-page=(["\'])[^"\']*\1~i', '', $attrs) ?? $attrs;
          $attrs .= ' data-storefront-category="' . htmlspecialchars($categoryId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        elseif ($replacePageAttr)
        {
          $attrs = preg_replace('~\s*\bdata-storefront-page=(["\'])[^"\']*\1~i', '', $attrs) ?? $attrs;
          $attrs .= ' data-storefront-destination="' . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }

        if (preg_match('~\bclass=(["\'])([^"\']*)\1~i', $attrs) === 1)
        {
          $attrs = preg_replace_callback(
            '~\bclass=(["\'])([^"\']*)\1~i',
            static function (array $classMatch): string
            {
              $classes = trim($classMatch[2]);
              if (!preg_match('/(?:^|\s)storefront-page-link(?:\s|$)/', $classes))
              {
                $classes = trim($classes . ' storefront-page-link');
              }
              return 'class=' . $classMatch[1] . $classes . $classMatch[1];
            },
            $attrs,
            1
          ) ?? $attrs;
        }
        else
        {
          $attrs = ' class="storefront-page-link"' . $attrs;
        }

        $publicHref = self::href($targetLogical, $activeMode);
        $safeHref = htmlspecialchars($publicHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $ariaCurrent = '';
        if ($categoryId === null && $targetLogical === $currentLogicalPath
          && preg_match('~\baria-current=~i', $attrs) !== 1)
        {
          $ariaCurrent = ' aria-current="page"';
        }

        if ($label === 'Buket Costum' && trim($innerHtml) === 'Buket Costum')
        {
          $innerHtml = 'Buket Kustom';
        }
        return '<a' . $attrs . ' href="' . $safeHref . '"' . $ariaCurrent . '>' . $innerHtml . '</a>';
      },
      $html
    ) ?? $html;

    // 2. Pastikan tautan Panduan Perawatan tersedia di footer SSR (selaras storefront-shell.js tanpa duplikasi)
    if (str_contains($html, 'aria-labelledby="footer-explore"')
      && !str_contains($html, 'data-storefront-page="Panduan Perawatan"'))
    {
      $careHref = htmlspecialchars(self::href('/pages/public/care-guides.html', $activeMode), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $careCurrent = $currentLogicalPath === '/pages/public/care-guides.html' ? ' aria-current="page"' : '';
      $careLink = "\n          " . '<a class="storefront-page-link" data-storefront-page="Panduan Perawatan" href="'
        . $careHref . '"' . $careCurrent . '>Panduan Perawatan</a>';
      $html = preg_replace(
        '~(<nav\b[^>]*aria-labelledby=["\']footer-explore["\'][^>]*>.*?<div\b[^>]*class=["\'][^"\']*\bstorefront-footer-links\b[^"\']*["\'][^>]*>.*?)(</div>\s*</nav>)~is',
        '$1' . $careLink . "\n        $2",
        $html,
        1
      ) ?? $html;
    }

    // 3. Pada beranda, konversi kartu kategori statis & tombol "Lihat Semua" (data-home-collection) ke <a href>
    if ($currentLogicalPath === '/pages/public/home.html' && str_contains($html, 'data-home-collection='))
    {
      $html = preg_replace_callback(
        '~<button\b([^>]*\bclass=(["\'])([^"\']*\b(?:home-category|home-text-button)\b[^"\']*)\2[^>]*\bdata-home-collection=(["\'])([^"\']+)\4[^>]*)>(.*?)</button>~is',
        static function (array $matches) use ($activeMode, $backendLive): string
        {
          $rawAttrs = $matches[1];
          $classAttr = $matches[3];
          $collectionKey = $matches[5];
          $innerHtml = $matches[6];
          $isCircleCard = preg_match('/(?:^|\s)home-category(?:\s|$)/', $classAttr) === 1;

          // Pada mode live, satukan Tanaman Indoor + Outdoor menjadi Tanaman Hias dan ubah lingkaran ke-2 menjadi Alat Berkebun
          if ($backendLive && $isCircleCard && $collectionKey === 'indoor')
          {
            $collectionKey = 'plants';
            $rawAttrs = preg_replace('~\bdata-home-collection=(["\'])indoor\1~i', 'data-home-collection="plants"', $rawAttrs) ?? $rawAttrs;
            $innerHtml = preg_replace(
              '~(<span\b[^>]*\bclass=["\'][^"\']*\bhome-category-title\b[^"\']*["\'][^>]*>).*?(</span>)~is',
              '$1Tanaman Hias$2',
              $innerHtml,
              1
            ) ?? $innerHtml;
            $innerHtml = preg_replace(
              '~(<span\b[^>]*\bclass=["\'][^"\']*\bhome-category-subtitle\b[^"\']*["\'][^>]*>).*?(</span>)~is',
              '$1Indoor &amp; outdoor$2',
              $innerHtml,
              1
            ) ?? $innerHtml;
          }
          elseif ($backendLive && $isCircleCard && $collectionKey === 'outdoor')
          {
            $collectionKey = 'tools';
            $rawAttrs = preg_replace('~\bdata-home-collection=(["\'])outdoor\1~i', 'data-home-collection="tools"', $rawAttrs) ?? $rawAttrs;
            $innerHtml = str_replace('category-outdoor.webp', 'category-tools.webp', $innerHtml);
            $innerHtml = preg_replace(
              '~(<span\b[^>]*\bclass=["\'][^"\']*\bhome-category-title\b[^"\']*["\'][^>]*>).*?(</span>)~is',
              '$1Alat Berkebun$2',
              $innerHtml,
              1
            ) ?? $innerHtml;
            $innerHtml = preg_replace(
              '~(<span\b[^>]*\bclass=["\'][^"\']*\bhome-category-subtitle\b[^"\']*["\'][^>]*>).*?(</span>)~is',
              '$1Sekop, gunting, semprotan$2',
              $innerHtml,
              1
            ) ?? $innerHtml;
          }

          $entry = self::HOME_COLLECTION_LINKS[$collectionKey] ?? null;
          if ($entry === null)
          {
            return $matches[0];
          }
          $attrs = preg_replace('~\s*\btype=(["\'])button\1~i', '', $rawAttrs) ?? $rawAttrs;
          if ($entry['category'] !== null && !str_contains($attrs, 'data-storefront-category='))
          {
            $attrs .= ' data-storefront-category="' . htmlspecialchars($entry['category'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
          }
          $targetLogical = $backendLive ? $entry['live'] : $entry['preview'];
          $safeHref = htmlspecialchars(self::href($targetLogical, $activeMode), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
          return '<a' . $attrs . ' href="' . $safeHref . '">' . $innerHtml . '</a>';
        },
        $html
      ) ?? $html;
    }

    // 4. Pada mode live, ubah tombol Kontak RylVa di footer menjadi teks biasa (bukan link/tombol)
    if ($backendLive && str_contains($html, 'storefront-social-links'))
    {
      $html = preg_replace_callback(
        '~<button\b[^>]*\bdata-storefront-page=(["\'])(?:Facebook|Instagram|TikTok|YouTube)\s+[^"\']+\1[^>]*>(.*?)</button>~is',
        static fn (array $matches): string => '<div class="storefront-social-item">' . $matches[2] . '</div>',
        $html
      ) ?? $html;
    }

    // 5. Pada beranda mode live, sembunyikan kartu promo prototipe statis hingga /api/home-offers dimuat
    if ($backendLive && $currentLogicalPath === '/pages/public/home.html')
    {
      $html = preg_replace_callback(
        '~<section\b([^>]*\bclass=["\'][^"\']*\bhome-offers\b[^"\']*["\'][^>]*)>~i',
        static function (array $matches): string
        {
          if (preg_match('/\bhidden\b/i', $matches[1]) === 1)
          {
            return $matches[0];
          }
          return '<section' . $matches[1] . ' hidden>';
        },
        $html,
        1
      ) ?? $html;
    }

    return $html;
  }

  private static function resolveClientScriptPath(?string $webAssetsRoot): string
  {
    if ($webAssetsRoot !== null && is_file(rtrim($webAssetsRoot, '/\\') . self::CLIENT_SCRIPT_VERSIONED))
    {
      return self::CLIENT_SCRIPT_VERSIONED;
    }
    return self::CLIENT_SCRIPT_DEFAULT;
  }
}
