<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Mail;

use RylvaGreen\Http\SeoUrlRouter;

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

  public static function url(string $baseUrl, ?string $target, ?string $mode = null): ?string
  {
    $target = self::internal($target);
    if ($target === null)
    {
      return null;
    }
    return SeoUrlRouter::absoluteUrl($baseUrl, $target, $mode);
  }
}
