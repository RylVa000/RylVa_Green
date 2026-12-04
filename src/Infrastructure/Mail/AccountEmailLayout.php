<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Mail;

use InvalidArgumentException;

final class AccountEmailLayout
{
  // Shared values follow the established RylVa brand; email clients require inline styles.
  public const THEME = [
    'header' => '#4D725C',
    'primary' => '#375534',
    'ink' => '#0F2A1D',
    'muted' => '#516452',
    'canvas' => '#FBF7F4',
    'paper' => '#FFFFFF',
    'soft' => '#F8F9FA',
    'border' => '#AEC3B0',
    'font' => "'Poppins', Arial, sans-serif",
  ];

  public static function escape(string $value): string
  {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  public static function greeting(string $name): string
  {
    $name = trim($name) !== '' ? trim($name) : 'Pelanggan RylVa Green';
    return 'Halo, ' . self::escape($name) . '.';
  }

  public static function pageUrl(string $baseUrl, string $route): string
  {
    $parts = parse_url($baseUrl);
    if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)
      || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
      || isset($parts['query']) || isset($parts['fragment']) || preg_match('/[\r\n]/', $baseUrl)
      || !preg_match('~^/pages/(?:public|auth)/[a-z-]+\.html$~D', $route))
    {
      throw new InvalidArgumentException('Account email links require a configured application URL and known page.');
    }
    return rtrim($baseUrl, '/') . '/index.php?' . http_build_query(['route' => $route], '', '&', PHP_QUERY_RFC3986);
  }

  public static function action(string $label, string $url): string
  {
    $theme = self::THEME;
    $safeLabel = self::escape($label);
    $safeUrl = self::escape($url);
    return <<<HTML
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:28px 0;">
                <tr>
                  <td align="center">
                    <a href="{$safeUrl}" style="display:inline-block;padding:16px 28px;border-radius:32px;background:{$theme['primary']};color:{$theme['paper']};font-size:16px;font-weight:700;text-decoration:none;line-height:1.5;">
                      {$safeLabel}
                    </a>
                  </td>
                </tr>
              </table>
              <p style="margin:0 0 8px;color:{$theme['muted']};font-size:13px;line-height:1.7;">
                Jika tombol tidak terbuka, salin tautan ini ke browser Anda:
              </p>
              <p style="margin:0;font-size:12px;line-height:1.7;word-break:break-all;overflow-wrap:anywhere;">
                <a href="{$safeUrl}" style="color:{$theme['primary']};text-decoration:underline;">{$safeUrl}</a>
              </p>
HTML;
  }

  public static function render(string $title, string $preheader, string $bodyHtml, string $footerNotice, string $baseUrl): string
  {
    $theme = self::THEME;
    $safeTitle = self::escape($title);
    $safePreheader = self::escape($preheader);
    $safeNotice = self::escape($footerNotice);
    $helpUrl = self::escape(self::pageUrl($baseUrl, '/pages/public/contact.html'));
    return <<<HTML
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$safeTitle}</title>
</head>
<body style="margin:0;padding:0;background:{$theme['canvas']};color:{$theme['ink']};font-family:{$theme['font']};">
  <div style="display:none;max-height:0;overflow:hidden;mso-hide:all;">{$safePreheader}</div>
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:{$theme['canvas']};">
    <tr>
      <td align="center" style="padding:32px 16px;">
        <!--[if mso]><table role="presentation" width="600"><tr><td><![endif]-->
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
          style="max-width:600px;background:{$theme['paper']};border:1px solid {$theme['border']};border-radius:16px;">
          <tr>
            <td align="center" style="padding:24px;background:{$theme['header']};color:{$theme['paper']};font-size:22px;font-weight:700;">
              RylVa Green
            </td>
          </tr>
          <tr>
            <td style="padding:32px 24px 28px;">
              <h1 style="margin:0 0 28px;color:{$theme['primary']};font-size:28px;line-height:1.35;text-align:center;">{$safeTitle}</h1>
{$bodyHtml}
            </td>
          </tr>
          <tr>
            <td style="padding:24px;border-top:1px solid {$theme['border']};color:{$theme['muted']};font-size:13px;line-height:1.7;text-align:center;">
              <p style="margin:0 0 16px;">{$safeNotice}</p>
              <p style="margin:0 0 16px;">
                Butuh bantuan? <a href="{$helpUrl}" style="color:{$theme['primary']};text-decoration:underline;">Hubungi RylVa Green</a>.
              </p>
              <p style="margin:0;">Email transaksi otomatis dari RylVa Green.</p>
            </td>
          </tr>
        </table>
        <!--[if mso]></td></tr></table><![endif]-->
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
  }
}
