<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Security;

use RuntimeException;

final class PolicyRelease
{
  public const DOCUMENTS = [
    'privacy' => 'public/pages/public/privacy-policy.html',
    'terms' => 'public/pages/public/terms-conditions.html',
  ];

  public static function fingerprint(string $html): string
  {
    if (!preg_match('~<main\b[^>]*>([\s\S]*?)</main>~i', $html, $main))
    {
      throw new RuntimeException('The published policy document has no main content.');
    }
    $text = html_entity_decode(strip_tags($main[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    if ($text === '')
    {
      throw new RuntimeException('The published policy document is empty.');
    }
    return hash('sha256', $text);
  }

  public static function activeVersion(string $root, string $configuredVersion): string
  {
    $manifest = $root . '/config/policy-release.php';
    if ($configuredVersion === '' || !is_file($manifest))
    {
      return '';
    }
    try
    {
      $release = require $manifest;
      if (($release['version'] ?? '') !== $configuredVersion || strlen($configuredVersion) > 32)
      {
        return '';
      }
      foreach (self::DOCUMENTS as $name => $path)
      {
        $file = $root . '/' . $path;
        $html = is_file($file) ? @file_get_contents($file) : false;
        $expected = $release['fingerprints'][$name] ?? '';
        if ($html === false || !preg_match('/<meta name="policy-version" content="([^"]+)">/', $html, $metadata)
          || $metadata[1] !== $configuredVersion || !is_string($expected) || !hash_equals($expected, self::fingerprint($html)))
        {
          return '';
        }
      }
      return $configuredVersion;
    }
    catch (\Throwable)
    {
      return '';
    }
  }
}
