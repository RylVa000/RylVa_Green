<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use RylvaGreen\Infrastructure\Mail\VerificationEmailTemplate;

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
$code = '012345';
$email = VerificationEmailTemplate::create('Pelanggan <Contoh> & Keluarga', $code, 'https://shop.example.test');
$assert(str_starts_with($email['subject'], $code . ' - '), 'The complete code starts the delivered subject');
$assert(str_starts_with($email['text'], 'Kode verifikasi RylVa Green Anda: ' . $code),
  'Plain text exposes the intact code before introductory copy');
$assert(str_contains($email['html'], '>' . $code . '</p>'), 'HTML keeps leading zeros and a contiguous selectable code');
$assert(str_contains($email['html'], 'Kode verifikasi Anda: ' . $code), 'The inbox preheader includes the complete code');
$assert(str_contains($email['html'], 'Pelanggan &lt;Contoh&gt; &amp; Keluarga')
  && !str_contains($email['html'], 'Pelanggan <Contoh>'), 'Customer names are escaped in HTML');
$assert(str_contains($email['html'], '10 menit') && str_contains($email['html'], 'Jangan bagikan')
  && str_contains($email['html'], 'abaikan email ini'), 'Expiry, single use and unsolicited-email guidance accompany the code');
$document = new DOMDocument();
@$document->loadHTML($email['html']);
$links = $document->getElementsByTagName('a');
$assert($links->length === 1 && $links->item(0)->getAttribute('href')
  === 'https://shop.example.test/index.php?route=%2Fpages%2Fpublic%2Fcontact.html',
  'Help uses the existing query-routed contact page without a code in the URL');
$assert(!preg_match('/<(script|iframe|form|img)\b/i', $email['html']),
  'Email works without scripts, remote tracking images or unsupported forms');
$assert(str_contains(VerificationEmailTemplate::create('', $code, 'https://shop.example.test')['html'], 'Halo, Pelanggan RylVa Green.'),
  'A missing name has a readable greeting');
foreach (['12345', '1234567', "123456\n", '<code>', '１２３４５６'] as $invalidCode)
{
  $rejected = false;
  try
  {
    VerificationEmailTemplate::create('Contoh', $invalidCode, 'https://shop.example.test');
  }
  catch (InvalidArgumentException)
  {
    $rejected = true;
  }
  $assert($rejected, 'Malformed code rejected: ' . count($checks));
}
foreach (['javascript:alert(1)', 'https://user:pass@shop.example.test', 'https://shop.example.test?token=value'] as $invalidUrl)
{
  $rejected = false;
  try
  {
    VerificationEmailTemplate::create('Contoh', $code, $invalidUrl);
  }
  catch (InvalidArgumentException)
  {
    $rejected = true;
  }
  $assert($rejected, 'Unsafe configured link rejected: ' . count($checks));
}
// Build MIME entirely in memory. No SMTP connection or real message is sent.
$mailer = new PHPMailer(true);
$mailer->CharSet = 'UTF-8';
$mailer->setFrom('no-reply@shop.example.test', 'RylVa Green');
$mailer->addAddress('preview@example.test');
$mailer->Subject = $email['subject'];
$mailer->isHTML(true);
$mailer->Body = $email['html'];
$mailer->AltBody = $email['text'];
$mailer->preSend();
$mime = $mailer->getSentMIMEMessage();
$assert(str_contains($mime, 'multipart/alternative') && str_contains($mime, 'text/plain') && str_contains($mime, 'text/html'),
  'Delivery supports both branded HTML and a complete plain-text alternative');
$directory = $root . '/storage/reports/foundation/verification-email';
if (!is_dir($directory))
{
  mkdir($directory, 0700, true);
}
file_put_contents($directory . '/preview.html', VerificationEmailTemplate::create('Pelanggan Contoh', '123456', 'https://shop.example.test')['html']);
file_put_contents($directory . '/long-name.html', VerificationEmailTemplate::create(str_repeat('NamaPanjang', 10), '123456', 'https://shop.example.test')['html']);
$report = ['passed' => true, 'count' => count($checks), 'checks' => $checks, 'realEmailSent' => false];
file_put_contents($directory . '/tests.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks), 'realEmailSent' => false], JSON_THROW_ON_ERROR) . PHP_EOL;
