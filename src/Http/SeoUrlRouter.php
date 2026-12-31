<?php
declare(strict_types=1);

namespace RylvaGreen\Http;

use InvalidArgumentException;
use RylvaGreen\Config\AppConfig;

/**
 * Router dua arah antara alamat ramah SEO dan jalur logis aplikasi (/pages/...html)
 * dengan dukungan 4 mode:
 * - pretty    : /akun, /katalog, /produk/{slug} (Apache .htaccess atau Nginx try_files)
 * - directory : /akun/, /katalog/, /produk/?product={slug} (berjalan langsung di Nginx try_files $uri $uri/ =404 tanpa akses root)
 * - pathinfo  : /index.php/akun, /index.php/katalog
 * - query     : /index.php?route=/pages/...html (cadangan penuh)
 */
final class SeoUrlRouter
{
  public const MODE_PRETTY = 'pretty';
  public const MODE_DIRECTORY = 'directory';
  public const MODE_PATHINFO = 'pathinfo';
  public const MODE_QUERY = 'query';

  private const ALL_MODES = [self::MODE_PRETTY, self::MODE_DIRECTORY, self::MODE_PATHINFO, self::MODE_QUERY];
  private const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/iD';

  private static ?array $config = null;
  private static ?array $logicalToClean = null;
  private static ?array $legacyAliases = null;

  public static function config(): array
  {
    if (self::$config === null)
    {
      self::$config = require dirname(__DIR__, 2) . '/config/seo-routes.php';
      self::$logicalToClean = array_flip(self::$config['pages']);
    }
    return self::$config;
  }

  public static function legacyAliases(): array
  {
    if (self::$legacyAliases === null)
    {
      $raw = json_decode(
        (string) file_get_contents(dirname(__DIR__, 2) . '/config/preview-pages.json'),
        true,
        64,
        JSON_THROW_ON_ERROR
      );
      $map = [];
      foreach ($raw as $alias => $destination)
      {
        $map['/' . ltrim((string) $alias, '/')] = '/' . ltrim((string) $destination, '/');
      }
      self::$legacyAliases = $map;
    }
    return self::$legacyAliases;
  }

  public static function configuredMode(?string $override = null): string
  {
    if ($override !== null && in_array($override, self::ALL_MODES, true))
    {
      return $override;
    }
    $envValue = AppConfig::get('URL_REWRITE_MODE');
    if (!is_string($envValue) || trim($envValue) === '')
    {
      $raw = getenv('URL_REWRITE_MODE');
      $envValue = is_string($raw) ? $raw : 'auto';
    }
    $normalized = strtolower(trim($envValue));
    if (in_array($normalized, self::ALL_MODES, true))
    {
      return $normalized;
    }
    if (getenv('RYLVA_AUTH_QUERY_MODE') === 'true')
    {
      return self::MODE_QUERY;
    }
    return self::MODE_PRETTY;
  }

  public static function isSafeSlug(string $value): bool
  {
    return $value !== '' && strlen($value) <= 120 && preg_match(self::SLUG_PATTERN, $value) === 1;
  }

  public static function validateRoutePath(string $route): void
  {
    if (!preg_match('~^/(?!/)[A-Za-z0-9/_.-]*$~D', $route)
      || preg_match('~(?:^|/)\.\.?(?:/|$)~', $route))
    {
      throw new HttpException(400, 'INVALID_ROUTE', 'Alamat halaman tidak valid. Kembali ke Beranda dan coba lagi.');
    }
  }

  public static function isBypassedEndpoint(string $path): bool
  {
    return str_starts_with($path, '/api/')
      || $path === '/api_shipping.php'
      || str_starts_with($path, '/auth/')
      || str_starts_with($path, '/staff/')
      || str_starts_with($path, '/super/')
      || $path === '/me'
      || str_starts_with($path, '/me/')
      || str_starts_with($path, '/webhooks/')
      || $path === '/catalog/image'
      || $path === '/health'
      || str_starts_with($path, '/assets/')
      || $path === '/robots.txt'
      || $path === '/sitemap.xml';
  }

  /**
   * Memetakan permintaan masuk (pretty, directory /akun/, PATH_INFO, atau legacy ?route=...)
   * ke Request logis internal, disertai tujuan pengalihan kanonis 301 bila relevan.
   *
   * @return array{request: Request, redirect: ?string, mode: string}
   */
  public static function resolveIncoming(Request $request, ?string $mode = null): array
  {
    $activeMode = self::configuredMode($mode);
    $rawPath = $request->path;
    $query = $request->query;
    $cameViaQueryRoute = false;
    $cameViaPathInfo = false;
    $hadTrailingSlash = false;

    if ($rawPath === '/index.php' && array_key_exists('route', $query))
    {
      $route = $query['route'];
      if (!is_string($route))
      {
        throw new HttpException(400, 'INVALID_ROUTE', 'Alamat halaman tidak valid. Kembali ke Beranda dan coba lagi.');
      }
      self::validateRoutePath($route);
      $rawPath = $route;
      unset($query['route']);
      $cameViaQueryRoute = true;
    }
    elseif ($rawPath === '/index.php')
    {
      $rawPath = '/';
      $cameViaQueryRoute = true;
    }
    elseif (str_starts_with($rawPath, '/index.php/'))
    {
      $stripped = substr($rawPath, strlen('/index.php'));
      self::validateRoutePath($stripped);
      $rawPath = $stripped;
      $cameViaPathInfo = true;
    }
    elseif (preg_match('~^(.+)/index\.php$~', $rawPath, $dirIndexMatch) === 1)
    {
      // Permintaan eksplisit ke /akun/index.php dinormalisasi ke /akun
      self::validateRoutePath($dirIndexMatch[1]);
      $rawPath = $dirIndexMatch[1];
      $cameViaQueryRoute = true;
    }
    else
    {
      self::validateRoutePath($rawPath);
    }

    if ($rawPath !== '/' && str_ends_with($rawPath, '/'))
    {
      $rawPath = rtrim($rawPath, '/');
      $hadTrailingSlash = true;
    }

    if (self::isBypassedEndpoint($rawPath))
    {
      return [
        'request' => new Request($request->method, $rawPath, $query, $request->headers, $request->body),
        'redirect' => null,
        'mode' => $activeMode,
      ];
    }

    $config = self::config();
    $logicalPath = $rawPath;
    $matchedKnownPage = false;
    $needsCanonicalRedirect = ($activeMode === self::MODE_DIRECTORY)
      ? (!$hadTrailingSlash && $rawPath !== '/')
      : $hadTrailingSlash;

    // 1. Cek alias pendek (mis. /bantuan -> /faq, /login -> /masuk)
    if (isset($config['aliases'][$rawPath]))
    {
      $cleanTarget = $config['aliases'][$rawPath];
      if (isset($config['pages'][$cleanTarget]))
      {
        $logicalPath = $config['pages'][$cleanTarget];
        $matchedKnownPage = true;
        $needsCanonicalRedirect = true;
      }
    }
    // 2. Cek rute statis bersih (mis. / -> /pages/public/home.html, /akun -> /pages/customer/account.html)
    elseif (isset($config['pages'][$rawPath]))
    {
      $logicalPath = $config['pages'][$rawPath];
      $matchedKnownPage = true;
    }
    // 3. Cek rute dinamis ber-slug (mis. /produk/{slug}, /kategori/{slug}, /panduan-perawatan/{slug})
    else
    {
      foreach ($config['dynamic'] as $rule)
      {
        if (str_starts_with($rawPath, $rule['prefix']))
        {
          $slug = substr($rawPath, strlen($rule['prefix']));
          if ($slug !== '' && !str_contains($slug, '/') && !in_array($slug, $rule['reserved'], true)
            && self::isSafeSlug($slug))
          {
            $logicalPath = $rule['logical'];
            $query[$rule['param']] = $slug;
            $matchedKnownPage = true;
            break;
          }
        }
      }
    }

    // 4. Cek jalur logis langsung (/pages/...html) atau alias pratinjau lama (/account.html, /catalog.html)
    if (!$matchedKnownPage)
    {
      $legacy = self::legacyAliases();
      if (isset($legacy[$rawPath]))
      {
        $logicalPath = $legacy[$rawPath];
        $matchedKnownPage = isset(self::$logicalToClean[$logicalPath]);
        $needsCanonicalRedirect = true;
      }
      elseif (isset(self::$logicalToClean[$rawPath]))
      {
        $logicalPath = $rawPath;
        $matchedKnownPage = true;
        $needsCanonicalRedirect = true;
      }
    }

    if (array_key_exists('returnTo', $query) && self::sanitizeLocalReturnTo($query['returnTo']) === null)
    {
      unset($query['returnTo']);
    }

    $resolvedRequest = new Request($request->method, $logicalPath, $query, $request->headers, $request->body);

    $redirect = null;
    if ($matchedKnownPage && in_array($request->method, ['GET', 'HEAD'], true)
      && $activeMode !== self::MODE_QUERY)
    {
      $logicalWithQuery = $logicalPath . ($query !== []
        ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986)
        : '');
      $canonicalTarget = self::publicUrl($logicalWithQuery, $activeMode);
      $incomingTarget = self::buildIncomingTarget($request->path, $request->query);
      if ($needsCanonicalRedirect || $cameViaQueryRoute
        || (in_array($activeMode, [self::MODE_PRETTY, self::MODE_DIRECTORY], true) && $cameViaPathInfo)
        || ($activeMode === self::MODE_PATHINFO && !$cameViaPathInfo && $canonicalTarget !== '/')
        || $canonicalTarget !== $incomingTarget)
      {
        if ($canonicalTarget !== $incomingTarget)
        {
          $redirect = $canonicalTarget;
        }
      }
    }

    return [
      'request' => $resolvedRequest,
      'redirect' => $redirect,
      'mode' => $activeMode,
    ];
  }

  /**
   * Mengonversi jalur logis (/pages/...html?...) atau alamat bersih menjadi jalur kanonis bersih (/akun, /produk/{slug}).
   */
  public static function canonicalPath(string $logicalUrl, bool $promoteDynamicSlugs = true): string
  {
    $parts = parse_url($logicalUrl);
    if ($parts === false || !str_starts_with($logicalUrl, '/') || str_starts_with($logicalUrl, '//'))
    {
      throw new InvalidArgumentException('URL router accepts local URLs only.');
    }

    $path = $parts['path'] ?? '/';
    $query = [];
    parse_str($parts['query'] ?? '', $query);

    if ($path === '/index.php' && isset($query['route']) && is_string($query['route']))
    {
      $path = $query['route'];
      unset($query['route']);
    }
    elseif (str_starts_with($path, '/index.php/'))
    {
      $path = substr($path, strlen('/index.php'));
    }

    if ($path !== '/' && str_ends_with($path, '/'))
    {
      $path = rtrim($path, '/');
    }

    $config = self::config();
    $legacy = self::legacyAliases();
    if (isset($legacy[$path]))
    {
      $path = $legacy[$path];
    }
    if (isset($config['aliases'][$path]) && isset($config['pages'][$config['aliases'][$path]]))
    {
      $path = $config['pages'][$config['aliases'][$path]];
    }

    $cleanPath = self::$logicalToClean[$path] ?? $path;

    if ($promoteDynamicSlugs)
    {
      foreach ($config['dynamic'] as $rule)
      {
        if ($path === $rule['logical'])
        {
          $skip = false;
          foreach ($rule['skipIfParams'] as $skipParam)
          {
            if (isset($query[$skipParam]) && $query[$skipParam] !== '')
            {
              $skip = true;
              break;
            }
          }
          $slug = $query[$rule['param']] ?? null;
          if (!$skip && is_string($slug) && self::isSafeSlug($slug)
            && !in_array($slug, $rule['reserved'], true))
          {
            $cleanPath = $rule['prefix'] . rawurlencode($slug);
            unset($query[$rule['param']]);
          }
          break;
        }
      }
    }

    if (array_key_exists('returnTo', $query) && self::sanitizeLocalReturnTo($query['returnTo']) === null)
    {
      unset($query['returnTo']);
    }

    $queryString = $query !== [] ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '';
    $fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#' . $parts['fragment'] : '';
    return $cleanPath . $queryString . $fragment;
  }

  /**
   * Menghasilkan URL publik sesuai mode aktif (pretty, directory, pathinfo, atau query).
   */
  public static function publicUrl(string $logicalUrl, ?string $mode = null): string
  {
    $parts = parse_url($logicalUrl);
    if ($parts === false || !str_starts_with($logicalUrl, '/') || str_starts_with($logicalUrl, '//'))
    {
      throw new InvalidArgumentException('URL router accepts local URLs only.');
    }

    $activeMode = self::configuredMode($mode);
    $path = $parts['path'] ?? '/';
    if (str_starts_with($path, '/assets/'))
    {
      return $logicalUrl;
    }

    $query = [];
    parse_str($parts['query'] ?? '', $query);
    $extractedPath = $path;
    if ($extractedPath === '/index.php' && isset($query['route']) && is_string($query['route']))
    {
      $extractedPath = $query['route'];
      unset($query['route']);
    }
    elseif (str_starts_with($extractedPath, '/index.php/'))
    {
      $extractedPath = substr($extractedPath, strlen('/index.php'));
    }
    $fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#' . $parts['fragment'] : '';

    if ($activeMode === self::MODE_QUERY)
    {
      unset($query['route']);
      if (array_key_exists('returnTo', $query) && self::sanitizeLocalReturnTo($query['returnTo']) === null)
      {
        unset($query['returnTo']);
      }
      $logical = self::toLogical($extractedPath, $query);
      return '/index.php?' . http_build_query(['route' => $logical['path'], ...$logical['query']], '', '&', PHP_QUERY_RFC3986)
        . $fragment;
    }

    if ($activeMode === self::MODE_DIRECTORY)
    {
      // API, autentikasi XHR, webhook, dan endpoint dinamis tetap lewat /index.php?route= agar POST/PATCH/GET selalu jalan di Nginx =404.
      $logical = self::toLogical($extractedPath, $query);
      $logicalPath = $logical['path'];
      $logicalQuery = $logical['query'];
      if (self::isBypassedEndpoint($logicalPath) || !isset(self::$logicalToClean[$logicalPath]))
      {
        if (in_array($logicalPath, ['/robots.txt', '/sitemap.xml'], true))
        {
          return $logicalPath;
        }
        unset($logicalQuery['route']);
        return '/index.php?' . http_build_query(['route' => $logicalPath, ...$logicalQuery], '', '&', PHP_QUERY_RFC3986)
          . $fragment;
      }

      // Halaman dikenal memakai direktori bersih berakhiran slash (/akun/, /katalog/, /produk/?product=..., /staf/pesanan/).
      $cleanDir = self::$logicalToClean[$logicalPath];
      if ($cleanDir !== '/')
      {
        $cleanDir = rtrim($cleanDir, '/') . '/';
      }
      if (array_key_exists('returnTo', $logicalQuery))
      {
        $safeReturnTo = self::rewriteReturnTo($logicalQuery['returnTo'], self::MODE_DIRECTORY);
        if ($safeReturnTo === null)
        {
          unset($logicalQuery['returnTo']);
        }
        else
        {
          $logicalQuery['returnTo'] = $safeReturnTo;
        }
      }
      $queryString = $logicalQuery !== [] ? '?' . http_build_query($logicalQuery, '', '&', PHP_QUERY_RFC3986) : '';
      return $cleanDir . $queryString . $fragment;
    }

    $clean = self::canonicalPath($logicalUrl, true);
    if ($activeMode === self::MODE_PRETTY)
    {
      return self::rewriteReturnToInUrl($clean, self::MODE_PRETTY);
    }

    // Mode pathinfo: /index.php/katalog, sementara beranda tetap /
    if ($clean === '/' || str_starts_with($clean, '/?') || str_starts_with($clean, '/#'))
    {
      return $clean;
    }
    return '/index.php' . $clean;
  }

  public static function absoluteUrl(string $baseUrl, string $logicalUrl, ?string $mode = null): string
  {
    return rtrim($baseUrl, '/') . self::publicUrl($logicalUrl, $mode);
  }

  public static function canonicalAbsoluteUrl(string $origin, string $logicalUrl, ?string $mode = null): string
  {
    $activeMode = $mode ?? self::configuredMode();
    if ($activeMode === self::MODE_DIRECTORY)
    {
      return rtrim($origin, '/') . self::publicUrl($logicalUrl, self::MODE_DIRECTORY);
    }
    return rtrim($origin, '/') . self::canonicalPath($logicalUrl, true);
  }

  /**
   * Mengonversi atribut href pada HTML halaman menjadi URL aktif tanpa menyentuh tautan eksternal/aset/anchor.
   */
  public static function rewriteHtmlHref(string $logicalPagePath, string $rawHref, ?string $mode = null): ?string
  {
    $decoded = html_entity_decode($rawHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $trimmed = trim($decoded);
    if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, '//'))
    {
      return null;
    }
    if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $trimmed) === 1)
    {
      return null;
    }

    $resolved = self::resolveRelativePath($logicalPagePath, $trimmed);
    if ($resolved === null || str_starts_with($resolved, '/assets/'))
    {
      return null;
    }

    $parts = parse_url($resolved);
    if ($parts === false)
    {
      return null;
    }
    $targetPath = $parts['path'] ?? '/';
    $normalizedTarget = $targetPath !== '/' ? rtrim($targetPath, '/') : '/';
    $isRouteTarget = $targetPath === '/'
      || $targetPath === '/index.php'
      || str_starts_with($targetPath, '/index.php/')
      || str_ends_with($targetPath, '.html')
      || isset(self::config()['pages'][$normalizedTarget])
      || isset(self::config()['aliases'][$normalizedTarget])
      || self::matchesDynamicPrefix($normalizedTarget);
    if (!$isRouteTarget)
    {
      return null;
    }
    return self::publicUrl($resolved, $mode);
  }

  public static function toLogical(string $path, array $query = []): array
  {
    $config = self::config();
    $clean = $path !== '/' ? rtrim($path, '/') : '/';
    if (isset($config['aliases'][$clean]))
    {
      $clean = $config['aliases'][$clean];
    }
    if (isset($config['pages'][$clean]))
    {
      return ['path' => $config['pages'][$clean], 'query' => $query];
    }
    foreach ($config['dynamic'] as $rule)
    {
      if (str_starts_with($clean, $rule['prefix']))
      {
        $slug = substr($clean, strlen($rule['prefix']));
        if ($slug !== '' && !str_contains($slug, '/') && !in_array($slug, $rule['reserved'], true)
          && self::isSafeSlug($slug))
        {
          $query[$rule['param']] = $slug;
          return ['path' => $rule['logical'], 'query' => $query];
        }
      }
    }
    $legacy = self::legacyAliases();
    if (isset($legacy[$clean]))
    {
      return ['path' => $legacy[$clean], 'query' => $query];
    }
    return ['path' => $clean, 'query' => $query];
  }

  private static function sanitizeLocalReturnTo(mixed $rawReturnTo): ?string
  {
    if (!is_string($rawReturnTo))
    {
      return null;
    }
    $trimmed = trim($rawReturnTo);
    if ($trimmed === '' || strlen($trimmed) > 2048 || !str_starts_with($trimmed, '/')
      || str_starts_with($trimmed, '//') || preg_match('//u', $trimmed) !== 1
      || preg_match('/[\x00-\x1F\x7F\\\\]/', $trimmed) === 1)
    {
      return null;
    }
    $parts = parse_url($trimmed);
    if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host'])
      || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']))
    {
      return null;
    }
    return $trimmed;
  }

  private static function rewriteReturnTo(mixed $rawReturnTo, string $mode): ?string
  {
    $safe = self::sanitizeLocalReturnTo($rawReturnTo);
    if ($safe === null)
    {
      return null;
    }
    try
    {
      return self::publicUrl($safe, $mode);
    }
    catch (InvalidArgumentException)
    {
      return null;
    }
  }

  private static function rewriteReturnToInUrl(string $url, string $mode): string
  {
    $parts = parse_url($url);
    if ($parts === false || empty($parts['query']))
    {
      return $url;
    }
    $query = [];
    parse_str($parts['query'], $query);
    if (!array_key_exists('returnTo', $query))
    {
      return $url;
    }
    $rewritten = self::rewriteReturnTo($query['returnTo'], $mode);
    if ($rewritten === null)
    {
      unset($query['returnTo']);
    }
    else
    {
      $query['returnTo'] = $rewritten;
    }
    $fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#' . $parts['fragment'] : '';
    $queryString = $query !== [] ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '';
    return ($parts['path'] ?? '/') . $queryString . $fragment;
  }

  private static function matchesDynamicPrefix(string $path): bool
  {
    foreach (self::config()['dynamic'] as $rule)
    {
      if (str_starts_with($path, $rule['prefix']))
      {
        return true;
      }
    }
    return false;
  }

  private static function buildIncomingTarget(string $path, array $query): string
  {
    return $path . ($query !== [] ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
  }

  private static function resolveRelativePath(string $basePath, string $href): ?string
  {
    if (str_starts_with($href, '/'))
    {
      return $href;
    }
    if (str_starts_with($href, '?'))
    {
      return $basePath . $href;
    }
    $parts = parse_url($href);
    if ($parts === false)
    {
      return null;
    }
    $baseDir = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
    $segments = explode('/', $baseDir . ($parts['path'] ?? ''));
    $normalized = [];
    foreach ($segments as $segment)
    {
      if ($segment === '' || $segment === '.')
      {
        continue;
      }
      if ($segment === '..')
      {
        array_pop($normalized);
        continue;
      }
      $normalized[] = $segment;
    }
    $result = '/' . implode('/', $normalized);
    if (isset($parts['query']) && $parts['query'] !== '')
    {
      $result .= '?' . $parts['query'];
    }
    if (isset($parts['fragment']) && $parts['fragment'] !== '')
    {
      $result .= '#' . $parts['fragment'];
    }
    return $result;
  }
}
