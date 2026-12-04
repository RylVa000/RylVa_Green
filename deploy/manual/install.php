<?php
declare(strict_types=1);

// Run from the owner's Web Terminal after extracting the package outside the domain folder.
if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}
ini_set('zend.exception_ignore_args', '1');
umask(0077);

function safePath(string $base, string $relative): string
{
  if ($relative === '' || str_starts_with($relative, '/') || strpbrk($relative, "\\\r\n\0:") !== false)
  {
    throw new RuntimeException('Jalur paket tidak valid.');
  }
  $path = rtrim($base, '/\\');
  foreach (explode('/', $relative) as $part)
  {
    if ($part === '' || $part === '.' || $part === '..')
    {
      throw new RuntimeException('Jalur paket tidak valid.');
    }
    $path .= '/' . $part;
    if (is_link($path))
    {
      throw new RuntimeException('Symlink ditemukan pada jalur pemasangan. Tidak ada symlink yang ditimpa.');
    }
  }
  return $path;
}

function ensureDirectory(string $path, int $mode): void
{
  if (!is_dir($path) && !mkdir($path, $mode, true) && !is_dir($path))
  {
    throw new RuntimeException('Folder pemasangan tidak dapat dibuat.');
  }
}

function atomicCopy(string $source, string $destination, string $suffix, int $mode): void
{
  $temporary = $destination . '.rylva-' . $suffix;
  $output = @fopen($temporary, 'xb');
  if ($output === false)
  {
    throw new RuntimeException('Berkas sementara sudah ada atau folder tidak dapat ditulis.');
  }
  try
  {
    $input = fopen($source, 'rb');
    try
    {
      if (stream_copy_to_stream($input, $output) === false)
      {
        throw new RuntimeException('Penyalinan berkas tidak selesai.');
      }
    }
    finally
    {
      fclose($input);
      fclose($output);
    }
    if (!hash_equals(hash_file('sha256', $source), hash_file('sha256', $temporary)))
    {
      throw new RuntimeException('Checksum salinan berkas tidak cocok.');
    }
    chmod($temporary, $mode);
    if (!rename($temporary, $destination))
    {
      throw new RuntimeException('Penggantian berkas tidak selesai.');
    }
  }
  finally
  {
    if (is_file($temporary))
    {
      unlink($temporary);
    }
  }
}

function rollbackPublic(array $manifest, string $accountRoot, string $backupRoot): void
{
  $state = json_decode(file_get_contents($backupRoot . '/state.json'), true, 64, JSON_THROW_ON_ERROR);
  if (($state['releaseId'] ?? '') !== $manifest['releaseId'] || ($state['accountRoot'] ?? '') !== $accountRoot)
  {
    throw new RuntimeException('Backup berasal dari rilis atau folder yang berbeda.');
  }
  $allowed = [];
  foreach ($manifest['files'] as $file)
  {
    if ($file['area'] === 'public')
    {
      $allowed[$file['relative']] = $file['sha256'];
    }
  }
  $publicRoot = safePath($accountRoot, $manifest['domain']);
  foreach ($state['files'] as $relative => $old)
  {
    if (!isset($allowed[$relative]) || $allowed[$relative] !== $old['newSha256'])
    {
      throw new RuntimeException('Daftar backup tidak cocok dengan paket.');
    }
    $destination = safePath($publicRoot, $relative);
    $currentHash = is_file($destination) ? hash_file('sha256', $destination) : null;
    if ($currentHash !== null && $currentHash !== $old['newSha256'] && $currentHash !== ($old['sha256'] ?? null))
    {
      throw new RuntimeException('Berkas publik sudah diubah setelah pemasangan. Tinjau backup sebelum rollback.');
    }
    if ($old['existed'] && !hash_equals($old['sha256'], hash_file('sha256', safePath($backupRoot, 'files/' . $relative))))
    {
      throw new RuntimeException('Checksum backup tidak cocok.');
    }
  }
  foreach ($state['files'] as $relative => $old)
  {
    $destination = safePath($publicRoot, $relative);
    if ($old['existed'])
    {
      atomicCopy(safePath($backupRoot, 'files/' . $relative), $destination,
        'rollback-' . $manifest['releaseId'], $old['mode']);
    }
    elseif (is_file($destination) && !unlink($destination))
    {
      throw new RuntimeException('Berkas baru tidak dapat dipulihkan ke kondisi sebelumnya.');
    }
  }
  echo "Rollback publik selesai. Rilis privat dan backup tetap disimpan.\n";
}

$backupRoot = null;
$publicStarted = false;
$lock = null;
try
{
  if (PHP_VERSION_ID < 80200)
  {
    throw new RuntimeException('Gunakan PHP CLI 8.2 atau lebih baru dari panel hosting.');
  }
  $rollback = ($argv[1] ?? '') === '--rollback';
  $deferActivation = ($argv[1] ?? '') === '--defer-activation';
  $hasMode = $rollback || $deferActivation;
  $target = $argv[$hasMode ? 2 : 1] ?? '';
  if ($target === '' || count($argv) !== ($hasMode ? 3 : 2) || ($accountRoot = realpath($target)) === false)
  {
    throw new RuntimeException('Pemakaian: php install.php [--rollback|--defer-activation] /folder/akun-yang-memuat-domain');
  }
  $packageRoot = realpath(__DIR__);
  $manifest = json_decode(file_get_contents(__DIR__ . '/manifest.json'), true, 64, JSON_THROW_ON_ERROR);
  if (($manifest['domain'] ?? '') !== 'rylvagreen.biz.id'
    || !preg_match('/^[0-9]{8}_[0-9]{6}_[a-f0-9]{8}$/D', $manifest['releaseId'] ?? '')
    || !hash_equals($manifest['installerSha256'] ?? '', hash_file('sha256', __FILE__)))
  {
    throw new RuntimeException('Identitas atau checksum installer paket tidak cocok.');
  }
  $publicRoot = safePath($accountRoot, $manifest['domain']);
  $normalizedPackage = str_replace('\\', '/', $packageRoot);
  $normalizedPublic = str_replace('\\', '/', $publicRoot);
  if (!is_dir($publicRoot) || $normalizedPackage === $normalizedPublic
    || str_starts_with($normalizedPackage . '/', $normalizedPublic . '/'))
  {
    throw new RuntimeException('Ekstrak paket di luar folder domain. Folder akun harus memuat rylvagreen.biz.id.');
  }
  $publicFiles = [];
  foreach ($manifest['files'] as $file)
  {
    $sourceFile = safePath($packageRoot, $file['path']);
    if (!in_array($file['area'], ['private', 'public', 'guard'], true)
      || $file['path'] !== ($file['area'] === 'guard' ? 'payload/private-deny.htaccess'
        : 'payload/' . $file['area'] . '/' . $file['relative'])
      || !is_file($sourceFile) || !hash_equals($file['sha256'], hash_file('sha256', $sourceFile)))
    {
      throw new RuntimeException('Checksum atau jalur payload tidak cocok. Ekstrak kembali ZIP yang utuh.');
    }
    if ($file['area'] === 'public')
    {
      $publicFiles[] = $file;
    }
  }
  if (!in_array('index.php', array_column($publicFiles, 'relative'), true))
  {
    throw new RuntimeException('Paket tidak memiliki entry point.');
  }
  $privateRoot = safePath($accountRoot, '_rylva_green_private');
  ensureDirectory($privateRoot, 0700);
  $lock = fopen(safePath($privateRoot, '.manual-deploy.lock'), 'c');
  if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB))
  {
    throw new RuntimeException('Pemasangan lain sedang berjalan. Tunggu hingga selesai.');
  }
  $backupRoot = safePath($privateRoot, 'manual-backups/' . $manifest['releaseId']);
  if ($rollback)
  {
    rollbackPublic($manifest, $accountRoot, $backupRoot);
    exit(0);
  }
  foreach (['pdo_mysql', 'mbstring', 'openssl', 'json'] as $extension)
  {
    if (!extension_loaded($extension))
    {
      throw new RuntimeException('Ekstensi PHP CLI belum tersedia: ' . $extension);
    }
  }
  $releaseRoot = safePath($privateRoot, 'releases/' . $manifest['releaseId']);
  if (file_exists($releaseRoot) || file_exists($backupRoot))
  {
    throw new RuntimeException('ID rilis sudah dipakai. Jangan menimpa rilis/backup yang ada.');
  }
  if (!is_file(safePath($publicRoot, 'index.php')))
  {
    throw new RuntimeException('Entry point situs lama tidak ditemukan; periksa folder tujuan.');
  }
  ensureDirectory($releaseRoot, 0700);
  foreach ($manifest['files'] as $file)
  {
    if ($file['area'] !== 'private')
    {
      continue;
    }
    $destination = safePath($releaseRoot, $file['relative']);
    ensureDirectory(dirname($destination), 0700);
    atomicCopy(safePath($packageRoot, $file['path']), $destination, $manifest['releaseId'], 0600);
  }
  require $releaseRoot . '/vendor/autoload.php';
  RylvaGreen\Config\AppConfig::boot($releaseRoot . '/config/.env');
  $version = RylvaGreen\Infrastructure\Security\PolicyRelease::activeVersion($releaseRoot,
    RylvaGreen\Config\AppConfig::get('POLICY_VERSION', ''));
  if ($manifest['backendEnabled'] && ($version !== $manifest['policyVersion'] || $version === ''))
  {
    throw new RuntimeException('Versi naskah kebijakan dan konfigurasi rilis tidak cocok.');
  }
  $guard = safePath($privateRoot, '.htaccess');
  if (!file_exists($guard))
  {
    atomicCopy($packageRoot . '/payload/private-deny.htaccess', $guard, $manifest['releaseId'], 0600);
  }
  ensureDirectory($backupRoot, 0700);
  $state = ['releaseId' => $manifest['releaseId'], 'accountRoot' => $accountRoot, 'files' => []];
  foreach ($publicFiles as $file)
  {
    $destination = safePath($publicRoot, $file['relative']);
    if (file_exists($destination) && !is_file($destination))
    {
      throw new RuntimeException('Tujuan berkas publik berupa folder. Tinjau sebelum memasang.');
    }
    $old = ['existed' => is_file($destination), 'newSha256' => $file['sha256']];
    if ($old['existed'])
    {
      $old['sha256'] = hash_file('sha256', $destination);
      $old['mode'] = fileperms($destination) & 0777;
      $backup = safePath($backupRoot, 'files/' . $file['relative']);
      ensureDirectory(dirname($backup), 0700);
      atomicCopy($destination, $backup, $manifest['releaseId'], 0600);
    }
    $state['files'][$file['relative']] = $old;
  }
  $stateJson = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  if (file_put_contents($backupRoot . '/state.json', $stateJson, LOCK_EX) !== strlen($stateJson))
  {
    throw new RuntimeException('Jurnal backup tidak tersimpan utuh. Berkas publik belum diganti.');
  }
  usort($publicFiles, static fn (array $left, array $right): int =>
    ($left['relative'] === 'index.php' ? 1 : 0) <=> ($right['relative'] === 'index.php' ? 1 : 0));
  $publicStarted = true;
  foreach ($publicFiles as $file)
  {
    if ($deferActivation && $file['relative'] === 'index.php')
    {
      continue;
    }
    $destination = safePath($publicRoot, $file['relative']);
    ensureDirectory(dirname($destination), 0755);
    atomicCopy(safePath($packageRoot, $file['path']), $destination, $manifest['releaseId'], 0644);
  }
  echo ($deferActivation ? 'Rilis disiapkan: ' : 'Rilis terpasang: ') . $manifest['releaseId'] . "\n";
  if ($deferActivation)
  {
    echo "GATEWAY_ACTIVATION=DEFERRED\n";
  }
  echo "Database tidak diubah. Lanjutkan pemeriksaan aplikasi melalui domain.\n";
  echo 'Backup: ' . $backupRoot . "\n";
}
catch (Throwable $error)
{
  fwrite(STDERR, 'Pemasangan dihentikan: ' . $error->getMessage() . "\n");
  if ($publicStarted)
  {
    try
    {
      rollbackPublic($manifest, $accountRoot, $backupRoot);
    }
    catch (Throwable $rollbackError)
    {
      fwrite(STDERR, 'Rollback memerlukan pemeriksaan: ' . $rollbackError->getMessage() . "\n");
    }
  }
  exit(1);
}
finally
{
  if (is_resource($lock))
  {
    flock($lock, LOCK_UN);
    fclose($lock);
  }
}
