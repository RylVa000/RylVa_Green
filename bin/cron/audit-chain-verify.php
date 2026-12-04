<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\Request;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\SecurityEventLogger;

/**
 * Pemeriksaan terjadwal rantai hash log_audit (Bagian 13.3).
 * Jangkar hasil lulus terakhir disimpan di storage/audit/chain-anchor.json (privat, bukan aset publik)
 * agar pemotongan ekor atau penulisan ulang yang tidak memutus tautan tetap terdeteksi.
 * Keluaran tidak memuat isi entri. Kode keluar: 0 lulus, 2 rantai tidak sesuai, 1 layanan tidak tersedia.
 */
if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
try
{
  AppConfig::boot(getenv('RYLVA_ENV_FILE') ?: $root . '/config/.env');
  date_default_timezone_set('UTC');
  $connection = DatabaseConnection::get();
  $directory = AppConfig::get('AUDIT_ANCHOR_DIRECTORY') ?: $root . '/storage/audit';
  $anchorPath = $directory . '/chain-anchor.json';
  if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory))
  {
    throw new RuntimeException('Audit anchor directory is unavailable.');
  }
  $resolved = realpath($directory);
  $storage = realpath($root . '/storage');
  $normalize = static fn (string $path): string => strtolower(str_replace('\\', '/', $path));
  if ($resolved === false || $storage === false
    || !str_starts_with($normalize($resolved), $normalize($storage) . '/'))
  {
    throw new RuntimeException('Use a private audit anchor directory inside storage.');
  }
  $jobLock = fopen($directory . '/verify.lock', 'c');
  if ($jobLock === false || !flock($jobLock, LOCK_EX | LOCK_NB))
  {
    throw new RuntimeException('Another audit verifier owns this anchor.');
  }
  $initialize = in_array('--initialize-anchor', $argv, true);
  $hasAnchor = is_file($anchorPath);
  if ($initialize && $hasAnchor)
  {
    throw new RuntimeException('An existing anchor cannot be initialized again.');
  }
  if (!$initialize && !$hasAnchor)
  {
    throw new RuntimeException('A missing anchor requires explicit initialization after investigation.');
  }
  $anchor = null;
  $anchorStatus = 'absent';
  if (is_file($anchorPath))
  {
    $stored = json_decode((string) file_get_contents($anchorPath), true);
    if (is_array($stored) && is_int($stored['id'] ?? null) && $stored['id'] >= 0
      && is_string($stored['hash'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $stored['hash']) === 1
      && ($stored['id'] > 0 || $stored['hash'] === AuditLogService::GENESIS_HASH))
    {
      $anchor = ['id' => $stored['id'], 'hash' => $stored['hash']];
      $anchorStatus = 'used';
    }
    else
    {
      throw new RuntimeException('The existing audit anchor is unreadable; do not replace it.');
    }
  }
  $result = (new AuditChainVerifier($connection))->verify($anchor);
  if (!$result['valid'])
  {
    try
    {
      (new SecurityEventLogger($connection))->record('AUDIT_CHAIN_BROKEN', new Request('CLI', '/cli/audit-chain-verify'),
        null, ['code' => (string) $result['reason']], 'CRITICAL');
    }
    catch (Throwable)
    {
      // A read-only verifier deliberately cannot insert a security event.
      error_log('AUDIT_CHAIN_BROKEN: ' . $result['reason']);
    }
    echo json_encode(['valid' => false, 'reason' => $result['reason'], 'brokenAtId' => $result['brokenAtId'],
      'checked' => $result['checked'], 'anchor' => $anchorStatus], JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(2);
  }
  $temporary = $anchorPath . '.' . bin2hex(random_bytes(4)) . '.tmp';
  $written = file_put_contents($temporary, json_encode(['id' => $result['lastId'] ?? 0,
    'hash' => $result['lastHash'] ?? AuditLogService::GENESIS_HASH,
    'verifiedAt' => gmdate('c')], JSON_THROW_ON_ERROR), LOCK_EX);
  if ($written === false || !chmod($temporary, 0600) || !rename($temporary, $anchorPath))
  {
    @unlink($temporary);
    throw new RuntimeException('Audit anchor could not be saved.');
  }
  echo json_encode(['valid' => true, 'checked' => $result['checked'], 'lastId' => $result['lastId'],
    'anchor' => $anchorStatus], JSON_THROW_ON_ERROR) . PHP_EOL;
}
catch (Throwable)
{
  // Pesan database/berkas dapat memuat jalur atau kredensial; keluaran cron dijaga non-sensitif.
  fwrite(STDERR, "Audit chain verification unavailable. Check private configuration, database and storage permissions.\n");
  exit(1);
}
