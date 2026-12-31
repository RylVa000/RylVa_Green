<?php
declare(strict_types=1);

namespace RylvaGreen\Http;

use RylvaGreen\Config\AppConfig;

final class ErrorResponder
{
  public function __construct(private readonly string $projectRoot)
  {
  }

  public function respond(int $status, string $code, string $message, string $requestId, bool $json, array $details = []): Response
  {
    $pages = [
      400 => 'error-404.html',
      403 => 'error-403.html',
      404 => 'error-404.html',
      500 => 'error-500.html',
      503 => 'maintenance.html',
    ];
    if (!$json && isset($pages[$status]))
    {
      $file = $this->projectRoot . '/public/pages/public/' . $pages[$status];
      $html = is_file($file) ? @file_get_contents($file) : false;
      if ($html !== false)
      {
        if (AppConfig::boolean('BACKEND_ENABLED') && preg_match('/<html\b[^>]*\bdata-backend-enabled=/i', $html) !== 1)
        {
          $html = preg_replace('/<html\b/i', '<html data-backend-enabled="true"', $html, 1) ?? $html;
        }
        if ($status === 400)
        {
          $html = str_replace(
            ['data-public-error="404"', '<h1>Halaman tidak ditemukan</h1>', '<p class="public-error-code">Kode 404</p>'],
            ['data-public-error="400"', '<h1>Permintaan tidak valid</h1>', '<p class="public-error-code">Kode 400</p>'],
            $html
          );
        }
        // Errors may be served at a deeply nested missing URL. Keep existing asset/link resolution intact.
        $html = preg_replace('/<head>/i', "<head>\n    <base href=\"/pages/public/\">", $html, 1) ?? $html;
        return new Response($html, $status, [
          'Content-Type' => 'text/html; charset=utf-8',
          'Cache-Control' => 'no-store',
        ]);
      }
    }
    return Response::json(['error' => [...$details, 'code' => $code, 'message' => $message, 'requestId' => $requestId]], $status);
  }
}
