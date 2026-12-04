<?php
declare(strict_types=1);

use Firebase\JWT\JWT;
use RylvaGreen\Infrastructure\Identity\GoogleOidcClient;
use RylvaGreen\Infrastructure\Integration\IntegrationFailure;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$checks = [];
$check = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$rejects = static function (callable $operation, string $code, string $message) use ($check): void
{
  try
  {
    $operation();
  }
  catch (IntegrationFailure $error)
  {
    $check($error->errorCode === $code, $message);
    return;
  }
  throw new RuntimeException($message);
};
$directory = $root . '/storage/cache/google-oidc-' . bin2hex(random_bytes(8));
mkdir($directory, 0700, true);
file_put_contents($directory . '/openssl.cnf', "[req]\ndistinguished_name = req_distinguished_name\n[req_distinguished_name]\n");
$key = openssl_pkey_new(['config' => $directory . '/openssl.cnf',
  'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
if ($key === false)
{
  throw new RuntimeException('An isolated RSA fixture could not be generated.');
}
openssl_pkey_export($key, $privateKey, null, ['config' => $directory . '/openssl.cnf']);
$details = openssl_pkey_get_details($key);
$encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
$jwk = ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => 'fixture-key',
  'n' => $encode($details['rsa']['n']), 'e' => $encode($details['rsa']['e'])];
$settings = ['enabled' => true, 'clientId' => 'synthetic.apps.googleusercontent.com',
  'clientSecret' => 'PRIVATE-SENTINEL-GOOGLE', 'redirectUri' => 'https://store.example.test/index.php?route=%2Fauth%2Fgoogle%2Fcallback'];
$rejects(static fn () => new GoogleOidcClient([...$settings, 'enabled' => false], $directory . '/disabled.json'),
  'UNAVAILABLE', 'Disabled Google settings cannot begin authentication');
$calls = [];
$token = '';
$providerMode = 'normal';
$keys = ['keys' => [$jwk]];
$transport = static function (string $method, string $url, ?array $fields) use (&$calls, &$token, &$keys, &$providerMode): array
{
  $calls[] = ['method' => $method, 'url' => $url, 'fields' => $fields];
  if ($providerMode === 'failure')
  {
    return ['status' => 503, 'body' => ['private_provider_detail' => 'PRIVATE-SENTINEL']];
  }
  return ['status' => 200, 'body' => $method === 'GET' ? $keys : ['id_token' => $token,
    'access_token' => 'PRIVATE-SENTINEL-ACCESS-TOKEN'], 'cacheControl' => 'public, max-age=3600'];
};
$client = new GoogleOidcClient($settings, $directory . '/keys.json', $transport);
$session = [];
$url = $client->begin($session, '/pages/customer/checkout.html?cart=retained');
parse_str(parse_url($url, PHP_URL_QUERY), $parameters);
$check(parse_url($url, PHP_URL_HOST) === 'accounts.google.com' && $parameters['scope'] === 'openid email profile',
  'Authorization uses the fixed Google endpoint and only identity scopes');
$check($parameters['response_type'] === 'code' && $parameters['code_challenge_method'] === 'S256'
  && $parameters['code_challenge'] === $encode(hash('sha256', $session['googleAuthorization']['verifier'], true)),
  'Authorization code flow binds a server-held PKCE verifier with S256');
$check(!str_contains($url, $settings['clientSecret']) && !str_contains($url, $session['googleAuthorization']['verifier']),
  'Authorization URLs never contain the client secret or PKCE verifier');
$check(strlen($parameters['state']) === 64 && strlen($parameters['nonce']) === 64
  && $parameters['state'] !== $parameters['nonce'], 'State and nonce use independent random values');
$validClaims = static fn (string $nonce): array => ['iss' => 'https://accounts.google.com', 'sub' => '123456789012345',
  'aud' => $settings['clientId'], 'azp' => $settings['clientId'], 'iat' => time() - 1, 'exp' => time() + 600,
  'nonce' => $nonce, 'email' => 'New@auth.example.test', 'email_verified' => true, 'name' => 'Local Google User'];
$token = JWT::encode($validClaims($parameters['nonce']), $privateKey, 'RS256', 'fixture-key');
$result = $client->finish($session, ['state' => $parameters['state'], 'code' => 'synthetic-code', 'iss' => 'https://accounts.google.com']);
$check($result['identity']['subject'] === '123456789012345' && $result['identity']['email'] === 'new@auth.example.test',
  'A verified signed identity returns normalized email and the stable Google subject');
$check($result['returnTo'] === '/pages/customer/checkout.html?cart=retained' && !isset($session['googleAuthorization']),
  'The original local context is restored and the authorization state is consumed');
$check($calls[0]['fields']['client_secret'] === $settings['clientSecret']
  && $calls[0]['fields']['grant_type'] === 'authorization_code'
  && isset($calls[0]['fields']['code_verifier']), 'Only the server-side token exchange receives credentials and verifier');
$cache = file_get_contents($directory . '/keys.json');
$check(!str_contains($cache, $token) && !str_contains($cache, 'PRIVATE-SENTINEL'),
  'The cache contains only public signing keys and their expiry');
$rejects(static function () use ($client, &$session, $parameters): void
{
  $client->finish($session, ['state' => $parameters['state'], 'code' => 'synthetic-code']);
}, 'INVALID_STATE', 'A consumed authorization response cannot be replayed');
$run = static function (array $changes = [], array $callback = [], string $algorithm = 'RS256', string $kid = 'fixture-key')
  use ($client, $validClaims, $privateKey, &$token): array
{
  $state = [];
  $url = $client->begin($state, '/pages/customer/account.html');
  parse_str(parse_url($url, PHP_URL_QUERY), $query);
  $token = JWT::encode([...$validClaims($query['nonce']), ...$changes],
    $algorithm === 'RS256' ? $privateKey : str_repeat('synthetic-secret-', 4), $algorithm, $kid);
  return $client->finish($state, [...['state' => $query['state'], 'code' => 'synthetic-code'], ...$callback]);
};
foreach ([['aud' => 'other-client'], ['azp' => 'other-client'], ['iss' => 'https://attacker.example.test'],
  ['exp' => time() - 1], ['exp' => null], ['iat' => time() + 3600], ['nonce' => 'wrong-nonce'],
  ['sub' => ''], ['email' => 'invalid-address']] as $index => $changes)
{
  $rejects(static fn () => $run($changes), 'INVALID_TOKEN', 'Invalid signed claim is refused: ' . $index);
}
$rejects(static fn () => $run(['email_verified' => false]), 'EMAIL_UNVERIFIED', 'Unverified Google email is refused');
$rejects(static fn () => $run(['email_verified' => 'true']), 'EMAIL_UNVERIFIED', 'A string cannot impersonate the verified-email boolean');
$rejects(static fn () => $run([], [], 'HS256'), 'INVALID_TOKEN', 'An HMAC token cannot replace the Google RSA signature');
$rejects(static fn () => $run([], ['iss' => 'https://attacker.example.test']), 'INVALID_TOKEN', 'A mixed-up callback issuer is refused before exchanging credentials');
$rejects(static fn () => $run([], ['state' => str_repeat('f', 64)]), 'INVALID_STATE', 'A different browser state cannot complete authorization');
$before = count(array_filter($calls, static fn (array $call): bool => $call['method'] === 'GET'));
$run();
$check(count(array_filter($calls, static fn (array $call): bool => $call['method'] === 'GET')) === $before,
  'Valid cached public keys avoid another provider key request');
$keys = ['keys' => [[...$jwk, 'kid' => 'rotated-key']]];
$result = $run([], [], 'RS256', 'rotated-key');
$check($result['identity']['emailVerified'], 'An unknown signing kid refreshes keys from the fixed Google endpoint');
$rejects(static fn () => $run([], [], 'RS256', 'missing-key'), 'INVALID_TOKEN', 'Unknown keys remain rejected after a refresh');
$state = [];
$client->begin($state, '/pages/customer/account.html');
$cancelState = $state['googleAuthorization']['state'];
$before = count($calls);
$rejects(static function () use ($client, &$state, $cancelState): void
{
  $client->finish($state, ['state' => $cancelState, 'error' => 'access_denied']);
}, 'CANCELLED', 'User cancellation is distinct from an authentication success');
$check(count($calls) === $before && !isset($state['googleAuthorization']), 'Cancellation consumes state without a token request');
$providerMode = 'failure';
$rejects(static fn () => $run(), 'PROVIDER_FAILURE', 'Provider errors remain generic and cannot be treated as identity proof');
foreach (['https://attacker.example.test', '//attacker.example.test', '/pages/customer/account.html#secret',
  '/pages/auth/staff-login.html', "/pages/customer/account.html\r\nLocation:other"] as $unsafe)
{
  $check(GoogleOidcClient::destination($unsafe) === '/pages/customer/account.html', 'Unsafe return destination falls back locally: ' . count($checks));
}
$report = ['passed' => true, 'count' => count($checks), 'checks' => $checks,
  'networkRequestsMade' => 0, 'realGoogleAccountsUsed' => false, 'privateOwnerConfigurationRead' => false];
file_put_contents($root . '/storage/reports/google-oidc-contract.json',
  json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks), 'networkRequestsMade' => 0], JSON_THROW_ON_ERROR) . PHP_EOL;
