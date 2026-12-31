<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;

/**
 * Alat CLI backup, verifikasi checksum, dan restore database + media privat RylVa Green.
 * Bekerja langsung via PDO + PHP tanpa bergantung pada biner mysqldump eksternal.
 *
 * Penggunaan:
 *   php bin/backup-and-restore.php --backup --out=<folder> [--env=<path>] [--include-media]
 *   php bin/backup-and-restore.php --verify=<folderBackup>
 *   php bin/backup-and-restore.php --restore=<folderBackup> --confirm-restore [--env=<path>] [--target-db=<namaDb>] [--restore-media]
 */
if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$STMT_MARKER = "\n-- RYLVA_BACKUP_STMT_END\n";

$action = null;
$outDir = null;
$backupDir = null;
$envFile = getenv('RYLVA_ENV_FILE') ?: ($root . '/config/.env');
$includeMedia = false;
$confirmRestore = false;
$restoreMedia = false;
$targetDb = null;

foreach (array_slice($argv, 1) as $arg)
{
  if ($arg === '--backup')
  {
    $action = 'backup';
  }
  elseif (str_starts_with($arg, '--out='))
  {
    $outDir = substr($arg, 6);
  }
  elseif (str_starts_with($arg, '--verify='))
  {
    $action = 'verify';
    $backupDir = substr($arg, 9);
  }
  elseif (str_starts_with($arg, '--restore='))
  {
    $action = 'restore';
    $backupDir = substr($arg, 10);
  }
  elseif (str_starts_with($arg, '--env='))
  {
    $envFile = substr($arg, 6);
  }
  elseif (str_starts_with($arg, '--target-db='))
  {
    $targetDb = substr($arg, 12);
  }
  elseif ($arg === '--include-media')
  {
    $includeMedia = true;
  }
  elseif ($arg === '--confirm-restore')
  {
    $confirmRestore = true;
  }
  elseif ($arg === '--restore-media')
  {
    $restoreMedia = true;
  }
}

$quoteIdent = static fn (string $name): string => '`' . str_replace('`', '``', $name) . '`';

$verifyManifest = static function (string $dir): array
{
  $manifestPath = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'manifest.json';
  if (!is_file($manifestPath))
  {
    throw new RuntimeException('Berkas manifest.json tidak ditemukan pada direktori backup.');
  }
  $manifest = json_decode((string) file_get_contents($manifestPath), true, 64, JSON_THROW_ON_ERROR);
  if (!is_array($manifest) || !isset($manifest['files']) || !is_array($manifest['files']))
  {
    throw new RuntimeException('Struktur manifest.json tidak valid.');
  }
  foreach ($manifest['files'] as $rel => $expectedSha)
  {
    if (!is_string($rel) || str_contains($rel, '..') || str_starts_with($rel, '/') || str_contains($rel, '\\'))
    {
      throw new RuntimeException('Nama berkas backup tidak aman: ' . (string) $rel);
    }
    $full = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $rel;
    if (!is_file($full))
    {
      throw new RuntimeException('Berkas backup hilang: ' . $rel);
    }
    $actualSha = hash_file('sha256', $full);
    if (!is_string($expectedSha) || !hash_equals($expectedSha, $actualSha))
    {
      throw new RuntimeException('Checksum SHA-256 tidak cocok untuk berkas: ' . $rel);
    }
  }
  return $manifest;
};

$connectDb = static function (string $envPath, ?string $overrideDb = null): array
{
  if (is_file($envPath))
  {
    AppConfig::boot($envPath);
  }
  date_default_timezone_set('UTC');

  if ($overrideDb !== null && $overrideDb !== '')
  {
    if (preg_match('/^[A-Za-z0-9_]{1,64}$/D', $overrideDb) !== 1)
    {
      throw new InvalidArgumentException('Nama database target tidak valid.');
    }
    $host = AppConfig::get('DB_HOST', '127.0.0.1');
    $port = AppConfig::get('DB_PORT', '3306');
    $charset = AppConfig::get('DB_CHARSET', 'utf8mb4');
    $user = AppConfig::get('DB_USER', '');
    $pass = AppConfig::get('DB_PASSWORD', AppConfig::get('DB_PASS', ''));
    $pdo = new PDO(
      sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $host, $port, $overrideDb, $charset),
      $user,
      $pass,
      [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
      ]
    );
    $pdo->exec("SET time_zone = '+00:00'");
    return [$pdo, $overrideDb];
  }

  $pdo = DatabaseConnection::get();
  $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
  return [$pdo, $dbName];
};

$collectMediaFiles = static function (string $baseDir, string $prefix) use (&$collectMediaFiles): array
{
  if (!is_dir($baseDir))
  {
    return [];
  }
  $items = [];
  $iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS)
  );
  foreach ($iterator as $info)
  {
    if ($info->isFile())
    {
      $rel = ltrim(str_replace('\\', '/', substr($info->getPathname(), strlen($baseDir))), '/');
      if (str_contains($rel, '..'))
      {
        continue;
      }
      $items[$prefix . '/' . $rel] = $info->getPathname();
    }
  }
  ksort($items);
  return $items;
};

try
{
  if ($action === 'verify')
  {
    if ($backupDir === null || $backupDir === '')
    {
      throw new InvalidArgumentException('Tentukan --verify=<folderBackup>.');
    }
    $manifest = $verifyManifest($backupDir);
    echo json_encode([
      'status' => 'OK',
      'action' => 'verify',
      'createdAtUtc' => $manifest['createdAtUtc'] ?? null,
      'database' => $manifest['database'] ?? null,
      'tablesCount' => count($manifest['tables'] ?? []),
      'totalRows' => array_sum($manifest['tables'] ?? []),
      'triggersCount' => (int) ($manifest['triggersCount'] ?? 0),
      'filesVerified' => array_keys($manifest['files'] ?? []),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(0);
  }

  if ($action === 'backup')
  {
    if ($outDir === null || trim($outDir) === '')
    {
      throw new InvalidArgumentException('Tentukan direktori tujuan melalui --out=<folder>.');
    }
    [$pdo, $dbName] = $connectDb($envFile, $targetDb);
    $stamp = gmdate('Ymd_His');
    $dest = rtrim($outDir, '/\\') . DIRECTORY_SEPARATOR . 'rylva-backup-' . $stamp;
    if (!is_dir($dest) && !mkdir($dest, 0700, true) && !is_dir($dest))
    {
      throw new RuntimeException('Gagal membuat direktori backup: ' . $dest);
    }

    $sqlPath = $dest . DIRECTORY_SEPARATOR . 'database.sql';
    $fh = fopen($sqlPath, 'wb');
    if ($fh === false)
    {
      throw new RuntimeException('Gagal membuka berkas SQL untuk penulisan.');
    }

    $writeStmt = static function ($handle, string $sql) use ($STMT_MARKER): void
    {
      fwrite($handle, rtrim($sql, "; \r\n\t") . $STMT_MARKER);
    };

    fwrite($fh, "-- RylVa Green Logical Backup (UTC: " . gmdate(DATE_ATOM) . ")\n");
    $writeStmt($fh, 'SET NAMES utf8mb4');
    $writeStmt($fh, "SET time_zone = '+00:00'");
    $writeStmt($fh, 'SET FOREIGN_KEY_CHECKS = 0');

    $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
    $tableNames = array_map(static fn (array $row): string => (string) $row[0], $tables);
    sort($tableNames);

    $rowCounts = [];
    foreach ($tableNames as $table)
    {
      $quoted = $quoteIdent($table);
      $createRow = $pdo->query('SHOW CREATE TABLE ' . $quoted)->fetch(PDO::FETCH_ASSOC);
      $createSql = $createRow['Create Table'] ?? null;
      if (!is_string($createSql) || $createSql === '')
      {
        throw new RuntimeException('Gagal membaca DDL untuk tabel: ' . $table);
      }
      $writeStmt($fh, 'DROP TABLE IF EXISTS ' . $quoted);
      $writeStmt($fh, $createSql);

      $stmt = $pdo->query('SELECT * FROM ' . $quoted);
      $count = 0;
      $columnsSql = null;
      $batch = [];
      $flushBatch = static function () use (&$batch, &$columnsSql, $quoted, $writeStmt, $fh): void
      {
        if ($batch === [] || $columnsSql === null)
        {
          return;
        }
        $writeStmt($fh, 'INSERT INTO ' . $quoted . ' (' . $columnsSql . ') VALUES ' . implode(', ', $batch));
        $batch = [];
      };

      while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false)
      {
        if ($columnsSql === null)
        {
          $columnsSql = implode(', ', array_map($quoteIdent, array_keys($row)));
        }
        $vals = [];
        foreach ($row as $value)
        {
          if ($value === null)
          {
            $vals[] = 'NULL';
          }
          elseif (is_int($value) || is_float($value))
          {
            $vals[] = (string) $value;
          }
          else
          {
            $vals[] = $pdo->quote((string) $value);
          }
        }
        $batch[] = '(' . implode(', ', $vals) . ')';
        $count++;
        if (count($batch) >= 100)
        {
          $flushBatch();
        }
      }
      $flushBatch();
      $rowCounts[$table] = $count;
    }

    // Ekspor seluruh trigger (termasuk proteksi append-only log_audit)
    $triggers = $pdo->query('SHOW TRIGGERS')->fetchAll(PDO::FETCH_ASSOC);
    $triggerCount = 0;
    foreach ($triggers as $trigger)
    {
      $triggerName = (string) ($trigger['Trigger'] ?? '');
      if ($triggerName === '')
      {
        continue;
      }
      $showTrig = $pdo->query('SHOW CREATE TRIGGER ' . $quoteIdent($triggerName))->fetch(PDO::FETCH_ASSOC);
      $trigSql = $showTrig['SQL Original Statement'] ?? null;
      if (is_string($trigSql) && $trigSql !== '')
      {
        // Hapus klausa DEFINER agar restore lintas akun database hosting tetap mulus
        $trigSql = preg_replace('/^CREATE\s+DEFINER=`[^`]+`@`[^`]+`\s+TRIGGER\s+/i', 'CREATE TRIGGER ', $trigSql) ?? $trigSql;
        $writeStmt($fh, 'DROP TRIGGER IF EXISTS ' . $quoteIdent($triggerName));
        $writeStmt($fh, $trigSql);
        $triggerCount++;
      }
    }

    $writeStmt($fh, 'SET FOREIGN_KEY_CHECKS = 1');
    fclose($fh);

    $filesSha = [
      'database.sql' => hash_file('sha256', $sqlPath),
    ];

    $mediaCount = 0;
    if ($includeMedia)
    {
      $catalogMediaDir = CatalogMediaStorage::directory($root);
      $orderEvidenceDir = CatalogMediaStorage::orderEvidenceDirectory($root);
      $complaintEvidenceDir = CatalogMediaStorage::complaintEvidenceDirectory($root);
      $auditDir = AppConfig::get('AUDIT_ANCHOR_DIRECTORY') ?: ($root . '/storage/audit');
      $allMedia = [
        ...$collectMediaFiles($catalogMediaDir, 'catalog-media'),
        ...$collectMediaFiles($orderEvidenceDir, 'order-evidence'),
        ...$collectMediaFiles($complaintEvidenceDir, 'complaint-evidence'),
        ...$collectMediaFiles($root . '/storage/uploads', 'uploads'),
        ...$collectMediaFiles($auditDir, 'audit'),
      ];
      $mediaCount = count($allMedia);

      if (class_exists(ZipArchive::class))
      {
        $mediaZipPath = $dest . DIRECTORY_SEPARATOR . 'media.zip';
        $zip = new ZipArchive();
        if ($zip->open($mediaZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true)
        {
          throw new RuntimeException('Gagal membuat arsip media.zip.');
        }
        foreach ($allMedia as $entryName => $sourcePath)
        {
          $zip->addFile($sourcePath, $entryName);
        }
        if ($mediaCount === 0)
        {
          $zip->addFromString('.empty', "empty\n");
        }
        $zip->close();
        $filesSha['media.zip'] = hash_file('sha256', $mediaZipPath);
      }
      else
      {
        $mediaMapPath = $dest . DIRECTORY_SEPARATOR . 'media-files.json';
        $encoded = [];
        foreach ($allMedia as $entryName => $sourcePath)
        {
          $raw = (string) file_get_contents($sourcePath);
          $encoded[$entryName] = [
            'sha256' => hash('sha256', $raw),
            'base64' => base64_encode($raw),
          ];
        }
        file_put_contents($mediaMapPath, json_encode($encoded, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $filesSha['media-files.json'] = hash_file('sha256', $mediaMapPath);
      }
    }

    $manifest = [
      'formatVersion' => 1,
      'createdAtUtc' => gmdate(DATE_ATOM),
      'database' => $dbName,
      'tables' => $rowCounts,
      'triggersCount' => $triggerCount,
      'mediaFilesCount' => $mediaCount,
      'files' => $filesSha,
    ];
    file_put_contents(
      $dest . DIRECTORY_SEPARATOR . 'manifest.json',
      json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
    );

    echo json_encode([
      'status' => 'OK',
      'action' => 'backup',
      'backupDir' => str_replace('\\', '/', $dest),
      'database' => $dbName,
      'tablesCount' => count($rowCounts),
      'totalRows' => array_sum($rowCounts),
      'triggersCount' => $triggerCount,
      'mediaFilesCount' => $mediaCount,
      'files' => $filesSha,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(0);
  }

  if ($action === 'restore')
  {
    if ($backupDir === null || $backupDir === '')
    {
      throw new InvalidArgumentException('Tentukan --restore=<folderBackup>.');
    }
    if (!$confirmRestore)
    {
      throw new InvalidArgumentException('Tambahkan --confirm-restore untuk mengeksekusi pemulihan database.');
    }
    $manifest = $verifyManifest($backupDir);
    [$pdo, $dbName] = $connectDb($envFile, $targetDb);

    $sqlPath = rtrim($backupDir, '/\\') . DIRECTORY_SEPARATOR . 'database.sql';
    $rawSql = (string) file_get_contents($sqlPath);
    $parts = explode($STMT_MARKER, $rawSql);

    $executed = 0;
    foreach ($parts as $part)
    {
      $stmtSql = trim((string) (preg_replace('/^(?:\s*--[^\n]*\r?\n)+/', '', $part) ?? $part));
      if ($stmtSql === '')
      {
        continue;
      }
      $pdo->exec($stmtSql);
      $executed++;
    }

    // Verifikasi jumlah baris pasca-restore terhadap manifest
    $mismatches = [];
    foreach ($manifest['tables'] as $table => $expectedCount)
    {
      $actualCount = (int) $pdo->query('SELECT COUNT(*) FROM ' . $quoteIdent((string) $table))->fetchColumn();
      if ($actualCount !== (int) $expectedCount)
      {
        $mismatches[$table] = ['expected' => (int) $expectedCount, 'actual' => $actualCount];
      }
    }
    if ($mismatches !== [])
    {
      throw new RuntimeException('Jumlah baris pasca-restore tidak cocok: ' . json_encode($mismatches));
    }

    $restoredMedia = 0;
    if ($restoreMedia)
    {
      $catalogMediaDir = CatalogMediaStorage::directory($root);
      $orderEvidenceDir = CatalogMediaStorage::orderEvidenceDirectory($root);
      $complaintEvidenceDir = CatalogMediaStorage::complaintEvidenceDirectory($root);
      $auditDir = AppConfig::get('AUDIT_ANCHOR_DIRECTORY') ?: ($root . '/storage/audit');
      $writeSafeMedia = static function (string $entryName, string $bytes) use (
        $root,
        $catalogMediaDir,
        $orderEvidenceDir,
        $complaintEvidenceDir,
        $auditDir
      ): bool
      {
        if ($entryName === '.empty' || str_contains($entryName, '..') || str_starts_with($entryName, '/') || str_contains($entryName, '\\'))
        {
          return false;
        }
        $prefixMap = [
          'catalog-media/' => rtrim($catalogMediaDir, '/\\') . '/',
          'order-evidence/' => rtrim($orderEvidenceDir, '/\\') . '/',
          'complaint-evidence/' => rtrim($complaintEvidenceDir, '/\\') . '/',
          'uploads/' => $root . '/storage/uploads/',
          'audit/' => rtrim($auditDir, '/\\') . '/',
        ];
        $target = null;
        foreach ($prefixMap as $prefix => $baseDir)
        {
          if (str_starts_with($entryName, $prefix))
          {
            $target = $baseDir . substr($entryName, strlen($prefix));
            break;
          }
        }
        if ($target === null)
        {
          return false;
        }
        $dir = dirname($target);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir))
        {
          throw new RuntimeException('Gagal membuat direktori media: ' . $dir);
        }
        if (file_put_contents($target, $bytes) === false)
        {
          throw new RuntimeException('Gagal menulis berkas media: ' . $target);
        }
        return true;
      };

      $mediaZipPath = rtrim($backupDir, '/\\') . DIRECTORY_SEPARATOR . 'media.zip';
      $mediaJsonPath = rtrim($backupDir, '/\\') . DIRECTORY_SEPARATOR . 'media-files.json';
      if (is_file($mediaZipPath) && class_exists(ZipArchive::class))
      {
        $zip = new ZipArchive();
        if ($zip->open($mediaZipPath) !== true)
        {
          throw new RuntimeException('Gagal membuka media.zip.');
        }
        for ($i = 0; $i < $zip->numFiles; $i++)
        {
          $name = (string) $zip->getNameIndex($i);
          $bytes = $zip->getFromIndex($i);
          if (is_string($bytes) && $writeSafeMedia($name, $bytes))
          {
            $restoredMedia++;
          }
        }
        $zip->close();
      }
      elseif (is_file($mediaJsonPath))
      {
        $items = json_decode((string) file_get_contents($mediaJsonPath), true, 32, JSON_THROW_ON_ERROR);
        foreach ($items as $name => $entry)
        {
          $raw = base64_decode((string) ($entry['base64'] ?? ''), true);
          if (!is_string($raw) || !hash_equals((string) ($entry['sha256'] ?? ''), hash('sha256', $raw)))
          {
            throw new RuntimeException('Checksum berkas media tidak cocok: ' . (string) $name);
          }
          if ($writeSafeMedia((string) $name, $raw))
          {
            $restoredMedia++;
          }
        }
      }
    }

    echo json_encode([
      'status' => 'OK',
      'action' => 'restore',
      'database' => $dbName,
      'statementsExecuted' => $executed,
      'tablesVerified' => count($manifest['tables']),
      'totalRowsVerified' => array_sum($manifest['tables']),
      'triggersRestored' => (int) ($manifest['triggersCount'] ?? 0),
      'mediaFilesRestored' => $restoredMedia,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(0);
  }

  fwrite(STDERR, "Gunakan --backup --out=<dir>, --verify=<dir>, atau --restore=<dir> --confirm-restore.\n");
  exit(1);
}
catch (Throwable $error)
{
  fwrite(STDERR, 'BACKUP_RESTORE_ERROR: ' . $error->getMessage() . PHP_EOL);
  exit(2);
}
