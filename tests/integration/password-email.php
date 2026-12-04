<?php
declare(strict_types=1);

use RylvaGreen\Infrastructure\Mail\PasswordEmailTemplate;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$checks = [];
$assert = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$baseUrl = 'https://shop.example.test';
$token = str_repeat('a', 64);
$recovery = PasswordEmailTemplate::recovery('Pelanggan <Contoh>', $token, $baseUrl);
$changed = PasswordEmailTemplate::changed('Pelanggan <Contoh>', $baseUrl);
foreach (['recovery' => $recovery, 'password-changed' => $changed] as $kind => $email)
{
  $document = new DOMDocument();
  @$document->loadHTML($email['html']);
  $links = $document->getElementsByTagName('a');
  $assert($links->length === 3, $kind . ': action, visible fallback and contact link are present');
  $url = $links->item(0)->getAttribute('href');
  $assert($url === $links->item(1)->getAttribute('href') && $links->item(1)->textContent === $url,
    $kind . ': the fallback can be copied and opens the same destination as the button');
  $assert(str_starts_with($url, $baseUrl . '/index.php?route='), $kind . ': actions use the supported hosting routing');
  $assert(str_contains($email['text'], $url), $kind . ': plain text includes the working action URL');
  $assert(str_contains($email['html'], 'Pelanggan &lt;Contoh&gt;') && !str_contains($email['html'], 'Pelanggan <Contoh>'),
    $kind . ': customer names are escaped');
  $assert(!preg_match('/<(script|iframe|form|img)\b/i', $email['html']), $kind . ': no client scripts or remote tracking assets are required');
  $assert($links->item(2)->getAttribute('href') === $baseUrl . '/index.php?route=%2Fpages%2Fpublic%2Fcontact.html',
    $kind . ': support uses the existing contact page');
}
$document = new DOMDocument();
@$document->loadHTML($recovery['html']);
$url = $document->getElementsByTagName('a')->item(0)->getAttribute('href');
$parts = parse_url($url);
parse_str($parts['query'], $query);
$assert($parts['fragment'] === 'token=' . $token && !isset($query['token'])
  && $query['route'] === '/pages/auth/reset-password.html', 'Recovery token stays in the fragment, outside the HTTP request target');
$assert(str_contains($recovery['html'], '15 menit') && str_contains($recovery['html'], 'sekali'), 'Recovery keeps its existing expiry and single-use guidance');
$assert(!str_contains($changed['html'], '#token=') && str_contains($changed['html'], 'forgot-password.html'),
  'A security notification links to recovery without issuing a new reset token');
foreach (['', str_repeat('a', 63), str_repeat('a', 65), str_repeat('g', 64)] as $invalid)
{
  $rejected = false;
  try
  {
    PasswordEmailTemplate::recovery('Contoh', $invalid, $baseUrl);
  }
  catch (InvalidArgumentException)
  {
    $rejected = true;
  }
  $assert($rejected, 'Invalid recovery token rejected: ' . count($checks));
}
$directory = $root . '/storage/reports/foundation/verification-email';
if (!is_dir($directory))
{
  mkdir($directory, 0700, true);
}
file_put_contents($directory . '/recovery.html', PasswordEmailTemplate::recovery('Pelanggan Contoh', $token, $baseUrl)['html']);
file_put_contents($directory . '/password-changed.html', PasswordEmailTemplate::changed('Pelanggan Contoh', $baseUrl)['html']);
file_put_contents($directory . '/long-recovery-name.html', PasswordEmailTemplate::recovery(str_repeat('NamaPanjang', 10), $token, $baseUrl)['html']);
$report = ['passed' => true, 'count' => count($checks), 'checks' => $checks, 'realEmailSent' => false];
file_put_contents($directory . '/password-tests.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks), 'realEmailSent' => false], JSON_THROW_ON_ERROR) . PHP_EOL;
