<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Infrastructure\Mail\MailTransportInterface;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

function authFixture(): array
{
  $file = str_replace('\\', '/', getenv('RYLVA_AUTH_FIXTURE_FILE') ?: '');
  $prefix = str_replace('\\', '/', dirname(__DIR__, 2)) . '/storage/cache/auth-';
  if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true) || !str_starts_with($file, $prefix)
    || !preg_match('~/auth-[a-f0-9]{16}/settings\.json$~D', $file))
  {
    throw new RuntimeException('A private local authentication fixture is required.');
  }
  $fixture = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
  if (!preg_match('/^rylva_green_schema_(mysql|mariadb)_[a-f0-9]{8}_test$/D', $fixture['database'])
    || $fixture['connection']['host'] !== '127.0.0.1'
    || !in_array((int) $fixture['connection']['port'], [13367, 13368], true))
  {
    throw new RuntimeException('A production database cannot be used by this fixture.');
  }
  AppConfig::boot($fixture['directory'] . '/.env');
  date_default_timezone_set('UTC');
  return $fixture;
}

function authFixtureConnection(array $fixture): PDO
{
  $client = $fixture['connection'];
  $connection = new PDO('mysql:host=127.0.0.1;port=' . (int) $client['port']
    . ';dbname=' . $fixture['database'] . ';charset=utf8mb4', $client['user'], $client['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
  $connection->exec("SET time_zone = '+00:00'");
  return $connection;
}

final class AuthFixtureMailTransport implements MailTransportInterface
{
  public function __construct(private readonly string $directory)
  {
  }

  public function send(string $recipient, string $subject, string $body, string $messageId, ?string $htmlBody = null): void
  {
    $delayFile = $this->directory . '/mail-delay-ms';
    if (is_file($delayFile))
    {
      $delayMs = (int) file_get_contents($delayFile);
      if ($delayMs < 0 || $delayMs > 2500)
      {
        throw new RuntimeException('The isolated mail delay is outside the fixture limit.');
      }
      usleep($delayMs * 1000);
    }
    if (is_file($this->directory . '/defer-next-mail'))
    {
      unlink($this->directory . '/defer-next-mail');
      throw new RuntimeException('Isolated test delivery interruption.');
    }
    file_put_contents($this->directory . '/mail.jsonl', json_encode([
      'recipient' => $recipient, 'subject' => $subject, 'body' => $body, 'htmlBody' => $htmlBody, 'messageId' => $messageId,
    ], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
  }
}
