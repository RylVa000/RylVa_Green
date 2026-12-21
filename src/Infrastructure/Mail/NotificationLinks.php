<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Mail;

final class NotificationLinks
{
  public static function internal(?string $target): ?string
  {
    if ($target === null || preg_match('~^/pages/(?:customer|staff|superadmin|public)/[a-z0-9-]+\.html(?:\?[a-zA-Z0-9_=&%.-]+)?$~D', $target) !== 1)
    {
      return null;
    }
    return $target;
  }

  public static function url(string $baseUrl, ?string $target): ?string
  {
    $target = self::internal($target);
    if ($target === null)
    {
      return null;
    }
    $parts = explode('?', $target, 2);
    parse_str($parts[1] ?? '', $query);
    return rtrim($baseUrl, '/') . '/index.php?' . http_build_query(['route' => $parts[0]] + $query, '', '&', PHP_QUERY_RFC3986);
  }
}
