<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\MySqlSessionHandler;
use RylvaGreen\Infrastructure\Security\PasswordHasher;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\TotpMfaService;

$checks = [];
$assert = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$hasher = new PasswordHasher();
$password = str_repeat('長', 30) . 'SafePhrase';
$hash = $hasher->hash($password);
$assert($hasher->verify($password, $hash), 'Unicode passwords beyond 72 bytes retain their complete value');
$assert(!$hasher->verify($password . 'x', $hash), 'Password suffix changes are rejected');
$assert(!$hasher->verify('test', '$2y$12$invalid'), 'Placeholder password hashes cannot authenticate');
$fallback = new PasswordHasher(false);
$fallbackHash = $fallback->hash($password);
$assert(str_starts_with($fallbackHash, 'rg-bcrypt-sha384:'), 'The explicit bcrypt fallback stores its prehash format marker');
$assert($fallback->verify($password, $fallbackHash), 'The bcrypt fallback supports complete long Unicode passwords');
$assert(!$fallback->verify($password . 'x', $fallbackHash), 'The bcrypt fallback rejects suffix changes beyond the 72-byte boundary');

$session = [];
$token = CsrfTokenManager::issue($session);
$assert(strlen($token) === 64 && CsrfTokenManager::issue($session) === $token, 'A session retains a cryptographically random CSRF token');
CsrfTokenManager::validate(new Request('POST', '/auth/login', [], [
  'origin' => 'https://example.test', 'x-csrf-token' => $token,
]), $session, 'https://example.test');
$assert(true, 'CSRF accepts the exact session token from the same origin');
foreach ([['https://evil.test', $token], ['https://example.test:444', $token],
  ['https://example.test', bin2hex(random_bytes(32))], ['', $token]] as [$origin, $candidate])
{
  try
  {
    CsrfTokenManager::validate(new Request('POST', '/auth/login', [], [
      'origin' => $origin, 'x-csrf-token' => $candidate,
    ]), $session, 'https://example.test');
    throw new RuntimeException('CSRF should have failed.');
  }
  catch (HttpException $error)
  {
    $assert($error->status === 403, 'CSRF rejects foreign origin, foreign port, foreign token or missing origin');
  }
}
$key = bin2hex(random_bytes(32));
$oldKey = bin2hex(random_bytes(32));
$crypto = new SecretBoxCrypto($key, $oldKey);
$encrypted = $crypto->encrypt('MFA test payload');
$assert($crypto->decrypt($encrypted) === 'MFA test payload', 'Authenticated encryption round-trips the secret');
$assert($crypto->encrypt('MFA test payload') !== $encrypted, 'Encryption uses a different random nonce each time');
$assert($crypto->decrypt((new SecretBoxCrypto($oldKey))->encrypt('old key')) === 'old key', 'The previous key supports controlled rotation');
try
{
  $crypto->decrypt(substr($encrypted, 0, -2) . 'XX');
  throw new RuntimeException('Tampering should have failed.');
}
catch (RuntimeException $error)
{
  $assert($error->getMessage() !== 'Tampering should have failed.', 'Tampered ciphertext is rejected');
}
$totp = new TotpMfaService();
$secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
foreach ([59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924',
  2000000000 => '69279037', 20000000000 => '65353130'] as $timestamp => $expected)
{
  $assert($totp->code($secret, $timestamp, 8) === $expected, 'TOTP matches an RFC 6238 SHA-1 reference vector');
}
$counter = $totp->matchCounter($secret, '287082', 59);
$assert($counter === 1 && $totp->matchCounter($secret, '287082', 59, $counter) === null, 'TOTP rejects an already consumed time counter');
$assert($totp->matchCounter($secret, '287082', 120) === null, 'TOTP rejects codes outside the permitted clock window');
$assert(strlen($totp->generateSecret()) === 32, 'MFA secrets contain 160 bits of randomness');

$connection = DatabaseConnection::get();
$connection->exec('CREATE TEMPORARY TABLE m1_rate_fixture LIKE batas_laju_permintaan');
$connection->exec('ALTER TABLE m1_rate_fixture RENAME TO batas_laju_permintaan');
$limiter = new MySqlRateLimiter($connection, random_bytes(32));
for ($attempt = 1; $attempt <= 6; $attempt++)
{
  $result = $limiter->consume('RL-01', 'account:fixture@example.test', 5, 900, 1000);
  $assert($result['hits'] === $attempt && $result['allowed'] === ($attempt <= 5), 'The atomic rate counter enforces its configured attempt boundary');
}
$assert($limiter->consume('RL-01', 'ip:127.0.0.1', 5, 900, 1000)['hits'] === 1, 'Account and IP counters are independent');
$assert($limiter->consume('RL-01', 'account:fixture@example.test', 5, 900, 1800)['hits'] === 1, 'The next rate-limit window starts a fresh counter');
$hourly = $limiter->consume('RL-03', 'ip:127.0.0.1', 5, 3600, 1000);
$daily = $limiter->consume('RL-03', 'ip:127.0.0.1', 20, 86400, 1000);
$assert($hourly['hits'] === 1 && $daily['hits'] === 1, 'Hourly and daily budgets keep independent counters for the same rule and subject');

$connection->exec('CREATE TEMPORARY TABLE m1_session_fixture LIKE sesi_login');
$connection->exec('ALTER TABLE m1_session_fixture RENAME TO sesi_login');
$connection->exec('ALTER TABLE sesi_login ADD COLUMN muatan_sesi MEDIUMBLOB NULL');
$_SESSION = ['csrfToken' => bin2hex(random_bytes(32)), 'issuedAt' => time()];
$id = bin2hex(random_bytes(32));
$handler = new MySqlSessionHandler($connection, 'PELANGGAN', '127.0.0.1', 'security test fixture');
$handler->write($id, serialize($_SESSION));
$handler->close();
$assert($handler->validateId($id), 'A valid server-side anonymous session can be resumed');
$assert($handler->read($id) === serialize($_SESSION), 'Session payloads are stored server-side');
$handler->close();
$assert(!(new MySqlSessionHandler($connection, 'STAF', '127.0.0.1', 'fixture'))->validateId($id), 'A customer session cannot be used on the staff channel');
$row = $connection->query('SELECT hash_id_sesi, waktu_kedaluwarsa FROM sesi_login')->fetch(PDO::FETCH_ASSOC);
$assert($row['hash_id_sesi'] === hash('sha256', $id), 'The database stores a hash instead of the raw session cookie');
$connection->exec("UPDATE sesi_login SET muatan_sesi = 'O:8:\"stdClass\":0:{}'");
$assert($handler->read($id) === '', 'Serialized objects cannot enter the native PHP session decoder');
$handler->close();
$connection->exec('UPDATE sesi_login SET waktu_kedaluwarsa = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)');
$assert(!$handler->validateId($id), 'Expired sessions cannot be resumed');
$handler->destroy($id);
$assert(!$handler->validateId($id), 'Logout revokes the session immediately');
$handler->close();
$assert(!$handler->validateId(str_repeat('a', 64)), 'Unissued session IDs fail strict-mode validation');
$report = ['passed' => true, 'count' => count($checks), 'checks' => $checks];
file_put_contents(dirname(__DIR__, 2) . '/storage/reports/foundation/security-tests.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
