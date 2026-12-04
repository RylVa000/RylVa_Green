<?php
declare(strict_types=1);

use Firebase\JWT\JWT;
use RylvaGreen\Infrastructure\Identity\GoogleOidcClient;

function googleFixtureProvider(array $fixture): GoogleOidcClient
{
  // authFixture() has already restricted this process to the generated loopback test database.
  if (getenv('RYLVA_GOOGLE_FIXTURE') !== '1' || !in_array(PHP_SAPI, ['cli', 'cli-server'], true))
  {
    throw new RuntimeException('An isolated Google fixture is required.');
  }
  $material = json_decode(file_get_contents($fixture['directory'] . '/google-key.json'), true, 8, JSON_THROW_ON_ERROR);
  $settings = ['enabled' => true, 'clientId' => 'synthetic.apps.googleusercontent.com',
    'clientSecret' => 'synthetic-client-secret', 'redirectUri' => 'https://auth.example.test/index.php?route=%2Fauth%2Fgoogle%2Fcallback'];
  return new GoogleOidcClient($settings, $fixture['directory'] . '/google-public-keys.json',
    static function (string $method, string $url, ?array $fields) use ($material, $settings): array
    {
      if ($method === 'GET' && $url === 'https://www.googleapis.com/oauth2/v3/certs')
      {
        return ['status' => 200, 'body' => ['keys' => [$material['publicJwk']]], 'cacheControl' => 'max-age=3600'];
      }
      if ($method !== 'POST' || $url !== 'https://oauth2.googleapis.com/token')
      {
        throw new RuntimeException('A fixture cannot call a remote provider.');
      }
      $code = $fields['code'] ?? '';
      $identities = [
        'new' => ['google-new@auth.example.test', '100001'],
        'customer' => ['customer@auth.example.test', '100002'],
        'proof' => ['google-proof@auth.example.test', '100003'],
        'locked' => ['google-locked@auth.example.test', '100004'],
        'unverified' => ['unverified-google@auth.example.test', '100005'],
        'pending' => ['unverified@auth.example.test', '100006'],
        'staff' => ['admin@auth.example.test', '100007'],
        'suspended' => ['suspended@auth.example.test', '100008'],
        'browser-new' => ['google-browser-new@auth.example.test', '100009'],
        'browser-proof' => ['google-browser-proof@auth.example.test', '100010'],
        'browser-password' => ['google-browser-password@auth.example.test', '100011'],
        'new-email' => ['changed-google@auth.example.test', '100001'],
        'conflict-customer' => ['customer@auth.example.test', '200002'],
      ];
      if (!isset($identities[$code]))
      {
        return ['status' => 400, 'body' => ['error' => 'invalid_grant']];
      }
      [$email, $subject] = $identities[$code];
      $claims = ['iss' => 'https://accounts.google.com', 'aud' => $settings['clientId'],
        'sub' => $subject, 'nonce' => $_SESSION['googleFixtureNonce'], 'iat' => time() - 1, 'exp' => time() + 600,
        'email' => $email, 'email_verified' => $code !== 'unverified', 'name' => 'Local Google User'];
      return ['status' => 200, 'body' => ['id_token' => JWT::encode($claims, $material['privateKey'], 'RS256', 'fixture-google')]];
    });
}
