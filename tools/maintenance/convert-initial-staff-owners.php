<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Accounts\Services\InitialStaffOwners;
use RylvaGreen\Domain\Accounts\Services\StaffEnrollmentService;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Mail\SmtpConfiguration;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\PwnedPasswordChecker;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;

// Operator-only UAT exception. This file can live outside the immutable release.
if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}

final class InitialOwnerConversionRefused extends RuntimeException
{
}

final class InitialStaffOwnerConversion
{
  public function __construct(
    private readonly PDO $connection,
    private readonly StaffEnrollmentService $enrollment,
    private readonly array $owners,
    private readonly array $anchor
  )
  {
  }

  public function check(): array
  {
    $this->connection->exec('SET TRANSACTION READ ONLY');
    return (new TransactionManager($this->connection))->run(
      fn (): array => $this->inspect(false)['plan']
    );
  }

  public function apply(): array
  {
    $database = (string) $this->connection->query('SELECT DATABASE()')->fetchColumn();
    $lockName = 'rylva-initial-staff-' . substr(hash('sha256', $database), 0, 40);
    $lock = $this->connection->prepare('SELECT GET_LOCK(?, 5)');
    $lock->execute([$lockName]);
    $acquired = (int) $lock->fetchColumn() === 1;
    $lock->closeCursor();
    if (!$acquired)
    {
      throw new InitialOwnerConversionRefused('INITIAL_STAFF_SETUP_BUSY');
    }
    try
    {
      return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $record): array
      {
        $inspection = $this->inspect(true);
        if (!$inspection['plan']['conversionAvailable'])
        {
          return ['applied' => false] + $inspection['plan'];
        }
        $revokedSessions = 0;
        $requestId = 'cli-owner-conversion-' . bin2hex(random_bytes(12));
        foreach ($inspection['accounts'] as $account)
        {
          $update = $connection->prepare("UPDATE akun_pengguna SET peran = 'SUPERADMIN',
            status_akun = 'BELUM_TERVERIFIKASI', hash_kata_sandi = NULL,
            status_mfa_aktif = 0, rahasia_mfa_terenkripsi = NULL,
            hash_kode_cadangan_mfa = NULL, counter_mfa_terakhir = NULL,
            jumlah_gagal_login_berturut = 0, waktu_gagal_login_pertama = NULL,
            waktu_terkunci_hingga = NULL, versi_profil = versi_profil + 1
            WHERE id = ? AND peran = 'CUSTOMER' AND status_akun = 'AKTIF'");
          $update->execute([$account['id']]);
          if ($update->rowCount() !== 1)
          {
            throw new InitialOwnerConversionRefused('OWNER_CHANGED_DURING_CONVERSION');
          }
          $sessions = $connection->prepare("UPDATE sesi_login SET
            waktu_dicabut = COALESCE(waktu_dicabut, UTC_TIMESTAMP()),
            alasan_pencabutan = 'KONVERSI_SUPERADMIN_AWAL', muatan_sesi = NULL
            WHERE akun_pengguna_id = ?");
          $sessions->execute([$account['id']]);
          $revokedSessions += $sessions->rowCount();
          $cancel = $connection->prepare('UPDATE kode_verifikasi SET waktu_dibatalkan = UTC_TIMESTAMP()
            WHERE akun_pengguna_id = ? AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL');
          $cancel->execute([$account['id']]);
          $account['peran'] = 'SUPERADMIN';
          $account['status_akun'] = 'BELUM_TERVERIFIKASI';
          $this->enrollment->reissueInvitation($account);
          $record([
            'actorType' => 'SISTEM', 'actorId' => null, 'role' => 'SYSTEM',
            'action' => 'STAFF_INITIAL_OWNER_CONVERTED',
            'objectType' => 'akun_pengguna', 'objectId' => (int) $account['id'],
            'before' => ['role' => 'CUSTOMER', 'status' => 'AKTIF'],
            'after' => ['role' => 'SUPERADMIN', 'status' => 'BELUM_TERVERIFIKASI',
              'activationRequired' => true, 'mfaRequired' => true],
            'reason' => 'Konversi awal dua pemegang SuperAdmin pada UAT atas permintaan pemilik.',
            'result' => 'BERHASIL', 'requestId' => $requestId,
          ]);
        }
        return [
          'applied' => true, 'convertedAccounts' => 2, 'queuedInvitations' => 2,
          'auditEntriesWritten' => 2, 'revokedSessionRows' => $revokedSessions,
          'accountIdsPreserved' => true, 'activeAccountsCreated' => 0,
          'requiresActivationAndMfa' => true, 'auditRequestId' => $requestId, 'mailSent' => false,
        ];
      });
    }
    finally
    {
      try
      {
        $release = $this->connection->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
        $release->closeCursor();
      }
      catch (Throwable)
      {
        // A release failure must not misreport an already committed conversion as unapplied.
        error_log('INITIAL_OWNER_SETUP_LOCK_RELEASE_FAILED');
      }
    }
  }

  private function inspect(bool $lock): array
  {
    $suffix = $lock ? ' FOR UPDATE' : '';
    $existing = $this->connection->query("SELECT id FROM akun_pengguna WHERE peran = 'SUPERADMIN'" . $suffix)
      ->fetchAll(PDO::FETCH_COLUMN);
    $read = $this->connection->prepare('SELECT id, email, nama_lengkap, peran, status_akun,
      waktu_permintaan_penghapusan FROM akun_pengguna WHERE email IN (?, ?) ORDER BY id' . $suffix);
    $read->execute(array_column($this->owners, 'email'));
    $accounts = $read->fetchAll(PDO::FETCH_ASSOC);
    $byEmail = [];
    foreach ($accounts as $account)
    {
      $byEmail[strtolower($account['email'])] = $account;
    }
    $blockers = $existing === [] ? [] : ['SUPERADMIN_ALREADY_EXISTS'];
    $publicOwners = [];
    foreach ($this->owners as $index => $owner)
    {
      $account = $byEmail[$owner['email']] ?? null;
      $eligible = $account !== null && $account['peran'] === 'CUSTOMER' && $account['status_akun'] === 'AKTIF';
      if (!$eligible)
      {
        $blockers[] = 'OWNER_' . ($index + 1) . '_NOT_ACTIVE_CUSTOMER';
      }
      $hasOrders = false;
      $pendingDeletion = false;
      if ($account !== null)
      {
        $orders = $this->connection->prepare('SELECT id FROM pesanan WHERE akun_pengguna_id = ? LIMIT 1' . $suffix);
        $orders->execute([$account['id']]);
        $hasOrders = $orders->fetchColumn() !== false;
        $pendingDeletion = $account['waktu_permintaan_penghapusan'] !== null;
        if ($hasOrders || $pendingDeletion)
        {
          $blockers[] = 'OWNER_' . ($index + 1) . '_HAS_CUSTOMER_COMMITMENTS';
        }
      }
      $publicOwners[] = [
        'ownerNumber' => $index + 1, 'existingRole' => $account['peran'] ?? null,
        'existingStatus' => $account['status_akun'] ?? null,
        'hasOrders' => $hasOrders, 'pendingDeletion' => $pendingDeletion,
      ];
    }
    if (count($accounts) !== 2 || count(array_unique(array_column($accounts, 'id'))) !== 2)
    {
      $blockers[] = 'TWO_EXISTING_DISTINCT_ACCOUNTS_REQUIRED';
    }
    $audit = (new AuditChainVerifier($this->connection))->verify($this->anchor);
    if (!$audit['valid'])
    {
      $blockers[] = 'AUDIT_' . $audit['reason'];
    }
    return ['plan' => [
      'conversionAvailable' => $blockers === [], 'ownerCount' => 2,
      'existingSuperAdmins' => count($existing), 'owners' => $publicOwners,
      'auditValid' => $audit['valid'], 'anchor' => 'used', 'blockers' => $blockers,
      'databaseChanges' => 0, 'mailSent' => false,
    ], 'accounts' => $accounts];
  }
}

function initialOwnerConversionRoot(array $arguments): array
{
  if (count($arguments) !== 2 || !str_starts_with($arguments[0], '--root=')
    || !in_array($arguments[1], ['--check', '--apply'], true))
  {
    throw new InitialOwnerConversionRefused('USE_ROOT_AND_CHECK_OR_APPLY');
  }
  $root = realpath(substr($arguments[0], 7));
  if ($root === false || !is_file($root . '/vendor/autoload.php') || !is_file($root . '/config/.env'))
  {
    throw new InitialOwnerConversionRefused('RELEASE_ROOT_UNAVAILABLE');
  }
  require $root . '/vendor/autoload.php';
  AppConfig::boot($root . '/config/.env');
  date_default_timezone_set('UTC');
  $host = AppConfig::get('DB_HOST', '');
  $database = AppConfig::get('DB_NAME', '');
  $environment = AppConfig::get('APP_ENV', '');
  if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true))
  {
    throw new InitialOwnerConversionRefused('LOCAL_UAT_DATABASE_REQUIRED');
  }
  if ($environment === 'testing')
  {
    if (!in_array((int) AppConfig::get('DB_PORT', '0'), [13367, 13368], true)
      || !preg_match('/^rylva_green_schema_(mysql|mariadb)_[a-f0-9]{8}_test$/D', $database))
    {
      throw new InitialOwnerConversionRefused('ISOLATED_TEST_DATABASE_REQUIRED');
    }
  }
  elseif ($environment === 'staging' && $database === 'berryl_rylva_green'
    && rtrim(AppConfig::get('APP_BASE_URL', ''), '/') === 'https://rylvagreen.biz.id')
  {
    $releaseId = basename($root);
    $gatewayPath = dirname($root, 3) . '/rylvagreen.biz.id/index.php';
    $gateway = is_file($gatewayPath) ? file_get_contents($gatewayPath) : '';
    preg_match_all('~/releases/([0-9]{8}_[0-9]{6}_[a-f0-9]{8})~', $gateway, $matches);
    if (basename(dirname($root)) !== 'releases' || basename(dirname($root, 2)) !== '_rylva_green_private'
      || array_values(array_unique($matches[1])) !== [$releaseId])
    {
      throw new InitialOwnerConversionRefused('ACTIVE_HOSTING_RELEASE_REQUIRED');
    }
  }
  else
  {
    throw new InitialOwnerConversionRefused('INITIAL_CONVERSION_IS_UAT_ONLY');
  }
  if (!AppConfig::boolean('BACKEND_ENABLED') || !method_exists(StaffEnrollmentService::class, 'reissueInvitation'))
  {
    throw new InitialOwnerConversionRefused('ACCOUNT_RUNTIME_UNAVAILABLE');
  }
  if (SmtpConfiguration::transport() === null)
  {
    throw new InitialOwnerConversionRefused('MAIL_CONFIGURATION_UNAVAILABLE');
  }
  if (strlen(AppConfig::get('SESSION_SECRET', '') ?? '') < 32)
  {
    throw new InitialOwnerConversionRefused('SESSION_SIGNING_CONFIGURATION_UNAVAILABLE');
  }
  return [$root, $arguments[1]];
}

try
{
  [$root, $mode] = initialOwnerConversionRoot(array_slice($argv, 1));
  $ownerPath = $root . '/config/staff-bootstrap.local.json';
  if (!is_file($ownerPath) || !is_readable($ownerPath))
  {
    throw new InitialOwnerConversionRefused('PRIVATE_OWNER_CONFIGURATION_REQUIRED');
  }
  $source = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($ownerPath));
  $input = json_decode($source, true, 8, JSON_THROW_ON_ERROR);
  $owners = InitialStaffOwners::validate($input['owners'] ?? []);
  $storage = realpath($root . '/storage');
  $anchorDirectory = realpath(AppConfig::get('AUDIT_ANCHOR_DIRECTORY') ?: $root . '/storage/audit');
  if ($storage === false || $anchorDirectory === false
    || !str_starts_with($anchorDirectory, $storage . DIRECTORY_SEPARATOR)
    || !is_file($anchorDirectory . '/chain-anchor.json'))
  {
    throw new InitialOwnerConversionRefused('EXISTING_AUDIT_ANCHOR_REQUIRED');
  }
  $anchor = json_decode(file_get_contents($anchorDirectory . '/chain-anchor.json'), true, 8, JSON_THROW_ON_ERROR);
  if (!is_array($anchor) || !is_int($anchor['id'] ?? null) || $anchor['id'] < 0
    || !is_string($anchor['hash'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $anchor['hash'])
    || ($anchor['id'] === 0 && $anchor['hash'] !== AuditLogService::GENESIS_HASH))
  {
    throw new InitialOwnerConversionRefused('EXISTING_AUDIT_ANCHOR_INVALID');
  }
  $connection = DatabaseConnection::get();
  $crypto = new SecretBoxCrypto(AppConfig::get('APP_KEY', ''), AppConfig::get('APP_KEY_PREVIOUS'));
  $enrollment = new StaffEnrollmentService($connection, $crypto, new PasswordPolicy(new PwnedPasswordChecker()),
    new AuthMailOutbox($connection, $crypto), AppConfig::get('SESSION_SECRET', ''), AppConfig::get('APP_BASE_URL', ''));
  $conversion = new InitialStaffOwnerConversion($connection, $enrollment, $owners, $anchor);
  $result = $mode === '--check' ? $conversion->check() : $conversion->apply();
  echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
  exit(($mode === '--check' ? $result['conversionAvailable'] : $result['applied']) ? 0 : 2);
}
catch (InitialOwnerConversionRefused $error)
{
  echo json_encode(['error' => $error->getMessage(), 'outcome' => 'refused'], JSON_THROW_ON_ERROR) . PHP_EOL;
  exit(1);
}
catch (Throwable)
{
  // Never print PDO/SMTP exceptions. Inspect actual account state before retrying an uncertain operation.
  echo json_encode(['error' => 'INITIAL_OWNER_CONVERSION_UNAVAILABLE', 'outcome' => 'unconfirmed',
    'nextStep' => 'Run --check and inspect account state before repeating --apply.'], JSON_THROW_ON_ERROR) . PHP_EOL;
  exit(1);
}
