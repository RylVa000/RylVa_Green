<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Config\EnvironmentFile;
use RylvaGreen\Config\IntegrationConfiguration;
use RylvaGreen\Http\Controllers\Customer\CheckoutController;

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
$rejects = static function (callable $operation, string $message) use ($check): void
{
  try
  {
    $operation();
  }
  catch (InvalidArgumentException $error)
  {
    $check(!str_contains($error->getMessage(), 'PRIVATE-SENTINEL'), $message);
    return;
  }
  throw new RuntimeException($message);
};
$baseUrl = 'https://store.example.test';
$settings = [
  'google' => ['enabled' => false, 'clientId' => 'synthetic-client',
    'clientSecret' => 'PRIVATE-SENTINEL-google',
    'redirectUri' => $baseUrl . '/index.php?route=%2Fauth%2Fgoogle%2Fcallback'],
  'payment' => ['enabled' => false, 'provider' => 'midtrans', 'mode' => 'sandbox',
    'merchantId' => 'synthetic-merchant', 'clientKey' => 'synthetic-public-key',
    'serverKey' => 'PRIVATE-SENTINEL-server', 'signatureSecretKey' => 'PRIVATE-SENTINEL-signature'],
  'courier' => ['enabled' => false, 'provider' => 'unconfigured', 'mode' => 'mock',
    'allowBillableRequests' => false],
];
$empty = IntegrationConfiguration::normalize([], $baseUrl);
$check(!$empty['google']['enabled'] && !$empty['payment']['enabled'] && !$empty['courier']['enabled'],
  'Missing configuration disables every external integration');
$check($empty['payment']['mode'] === 'sandbox' && $empty['courier']['mode'] === 'mock',
  'Defaults preserve sandbox payment and offline courier development');
$environment = IntegrationConfiguration::environment($settings, $baseUrl);
$check($environment['PAYMENT_ENABLED'] === 'false' && $environment['GOOGLE_ENABLED'] === 'false',
  'Populated credentials never enable an integration implicitly');
$check($environment['PAYMENT_SERVER_KEY'] !== $environment['PAYMENT_WEBHOOK_SECRET']
  && $environment['PAYMENT_WEBHOOK_SECRET'] === $settings['payment']['signatureSecretKey'],
  'The API key and webhook signature secret retain separate values');
$check($environment['COURIER_ALLOW_BILLABLE_REQUESTS'] === 'false', 'The private environment cannot opt in to courier fees');
$changed = $settings;
$changed['payment']['mode'] = 'production';
$rejects(static fn () => IntegrationConfiguration::environment($changed, $baseUrl), 'Production payment is refused before packaging');
$changed = $settings;
$changed['payment']['provider'] = 'unknown';
$rejects(static fn () => IntegrationConfiguration::environment($changed, $baseUrl), 'Unimplemented providers cannot be selected silently');
foreach (['enabled', 'allowBillableRequests'] as $flag)
{
  $changed = $settings;
  $changed['courier'][$flag] = true;
  $rejects(static fn () => IntegrationConfiguration::environment($changed, $baseUrl), 'Courier ' . $flag . ' cannot authorize network activity');
}
$changed = $settings;
$changed['payment']['enabled'] = 'false';
$rejects(static fn () => IntegrationConfiguration::environment($changed, $baseUrl), 'String flags are rejected instead of becoming truthy');
$changed = $settings;
$changed['google']['enabled'] = true;
$changed['google']['clientSecret'] = '';
$rejects(static fn () => IntegrationConfiguration::environment($changed, $baseUrl), 'Enabled Google configuration requires its server secret');
$changed = $settings;
$changed['payment']['enabled'] = true;
$changed['payment']['signatureSecretKey'] = '';
$rejects(static fn () => IntegrationConfiguration::environment($changed, $baseUrl), 'Enabled Midtrans requires a dedicated signature secret');
foreach (['https://other.example.test/index.php?route=%2Fauth%2Fgoogle%2Fcallback',
  'https://owner@store.example.test/index.php?route=%2Fauth%2Fgoogle%2Fcallback',
  $settings['google']['redirectUri'] . '&redirect=https://other.example.test',
  $settings['google']['redirectUri'] . '#fragment'] as $callback)
{
  $changed = $settings;
  $changed['google']['redirectUri'] = $callback;
  $rejects(static fn () => IntegrationConfiguration::environment($changed, $baseUrl), 'Callback variant is refused: ' . count($checks));
}
$changed = $settings;
$changed['payment']['serverKey'] = "PRIVATE-SENTINEL\nPAYMENT_ENABLED=true";
$rejects(static fn () => IntegrationConfiguration::environment($changed, $baseUrl), 'Secret values cannot inject environment assignments');
foreach ([['INVALID-KEY' => 'value'], ['APP_KEY' => "PRIVATE-SENTINEL\0"], ['APP_KEY' => "PRIVATE-SENTINEL\r\n"]] as $invalid)
{
  $rejects(static fn () => EnvironmentFile::encode($invalid), 'Invalid environment bytes or keys are rejected without secret output');
}
$secrets = IntegrationConfiguration::privateSecrets($settings);
$check(count($secrets) === 3 && !in_array($settings['payment']['clientKey'], $secrets, true),
  'Public payload scans include private Google, API and signature credentials');
$sensitiveText = ' literal "quotes", single \'quote\', backslash \\, # comment, ${NOT_INTERPOLATED} ';
$values = $environment + ['APP_ENV' => 'testing', 'APP_BASE_URL' => $baseUrl,
  'DB_HOST' => '127.0.0.1', 'DB_NAME' => 'rylva_config_test', 'DB_USER' => 'synthetic',
  'DB_PASSWORD' => $sensitiveText, 'APP_TIMEZONE' => 'UTC'];
$directory = $root . '/storage/cache/integration-config-' . bin2hex(random_bytes(8));
mkdir($directory, 0700, true);
$path = $directory . '/.env';
file_put_contents($path, EnvironmentFile::encode($values));
chmod($path, 0600);
foreach (array_keys($values) as $key)
{
  putenv($key);
}
AppConfig::boot($path);
$check(AppConfig::get('DB_PASSWORD') === $sensitiveText, 'Private environment preserves quotes, spaces, hashes and dollar signs without interpolation');
$runtime = require $root . '/config/integrations.php';
$check($runtime === IntegrationConfiguration::normalize($settings, $baseUrl),
  'Runtime settings round-trip from the same private environment used by deployment');
$check(IntegrationConfiguration::paymentFromEnvironment() === $runtime['payment']
  && IntegrationConfiguration::googleFromEnvironment() === $runtime['google'],
  'Independent runtime settings agree with the full private configuration');
putenv('APP_ENV=staging');
putenv('PAYMENT_ENABLED=true');
putenv('RYLVA_MIDTRANS_SANDBOX=true');
putenv('RYLVA_ORDER_UAT_HOST=store.example.test');
putenv('RYLVA_ORDER_UAT_DB_NAME=rylva_config_test');
putenv('COURIER_ENABLED=true');
putenv('GOOGLE_ENABLED=true');
putenv('GOOGLE_REDIRECT_URI=https://wrong.example.test/callback');
$check(CheckoutController::paymentGateway()?->mode() === 'sandbox',
  'Incorrect optional courier and Google settings do not take Sandbox payments offline');
$rejects(IntegrationConfiguration::googleFromEnvironment(...), 'An invalid Google callback stays blocked');
putenv('GOOGLE_REDIRECT_URI=' . $settings['google']['redirectUri']);
putenv('PAYMENT_WEBHOOK_SECRET=');
$check(IntegrationConfiguration::googleFromEnvironment()['enabled'],
  'Google remains available when Midtrans and the legacy courier settings are invalid');
$check(CheckoutController::paymentGateway() === null,
  'Midtrans keeps payments disabled when its own signature secret is missing');
$check(!str_contains(EnvironmentFile::encode(['APP_KEY' => 'value']), 'PRIVATE-SENTINEL'),
  'The environment encoder writes only the explicitly supplied fields');
$report = ['passed' => true, 'count' => count($checks), 'checks' => $checks,
  'networkRequestsMade' => 0, 'privateConfigurationRead' => false, 'deployed' => false];
file_put_contents($root . '/storage/reports/integration-configuration.json', json_encode($report,
  JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks), 'networkRequestsMade' => 0], JSON_THROW_ON_ERROR) . PHP_EOL;
