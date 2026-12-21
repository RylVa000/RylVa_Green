<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\Controllers\Customer\CheckoutController;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;

if (PHP_SAPI !== 'cli' || $argc !== 4)
{
  exit(2);
}
[$script, $root, $privateRoot, $address] = $argv;
$connection = null;
try
{
  require $root . '/vendor/autoload.php';
  $env = realpath($root . '/config/.env');
  if ($env === false || !str_starts_with(str_replace('\\', '/', $env), rtrim(str_replace('\\', '/', $privateRoot), '/') . '/'))
  {
    throw new RuntimeException('Lokasi konfigurasi UAT tidak sesuai.');
  }
  AppConfig::boot($env);
  if (rtrim(AppConfig::get('APP_BASE_URL', ''), '/') !== 'https://uat.rylvagreen.biz.id'
    || !CheckoutController::stagingSandboxAvailable())
  {
    throw new RuntimeException('Pengaturan hanya tersedia di UAT Sandbox.');
  }
  $address = trim($address);
  if (!preg_match('//u', $address) || preg_match('/[\x00-\x1f\x7f]/', $address)
    || mb_strlen($address) < 10 || mb_strlen($address) > 255)
  {
    throw new RuntimeException('Alamat gudang tidak valid.');
  }
  $id = filter_var(AppConfig::get('SHIPPING_ORIGIN_LOCATION_ID', ''), FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]);
  if ($id === false)
  {
    throw new RuntimeException('Lokasi gudang belum dikonfigurasi.');
  }
  $connection = DatabaseConnection::get();
  $backup = (new AuditLogService($connection))->run(static function (PDO $db, callable $audit) use ($id, $address, $privateRoot): ?string
  {
    $read = $db->prepare("SELECT id, alamat_lokasi FROM lokasi_stok
      WHERE id = ? AND status_aktif = 'AKTIF' FOR UPDATE");
    $read->execute([$id]);
    $row = $read->fetch(PDO::FETCH_ASSOC);
    if (!$row)
    {
      throw new RuntimeException('Lokasi gudang aktif tidak ditemukan.');
    }
    if ($row['alamat_lokasi'] === $address)
    {
      return null;
    }
    umask(0077);
    $backup = tempnam($privateRoot, 'backup-alamat-biteship.');
    $contents = json_encode($row, JSON_THROW_ON_ERROR);
    if ($backup === false || file_put_contents($backup, $contents, LOCK_EX) !== strlen($contents))
    {
      throw new RuntimeException('Cadangan alamat belum dapat dibuat.');
    }
    $write = $db->prepare('UPDATE lokasi_stok SET alamat_lokasi = ? WHERE id = ?');
    $write->execute([$address, $id]);
    $audit(['actorType' => 'SISTEM', 'role' => 'SYSTEM', 'action' => 'SHIPPING_ORIGIN_CONFIGURED',
      'objectType' => 'lokasi_stok', 'objectId' => (string) $id, 'before' => ['address' => $row['alamat_lokasi']],
      'after' => ['address' => $address], 'reason' => 'Penyelarasan alamat referensi Gudang Pusat untuk UAT.']);
    return $backup;
  });
  if ($backup !== null)
  {
    echo "Cadangan alamat: " . $backup . "\n";
  }
  echo "BITESHIP_WAREHOUSE_ADDRESS_UAT=OK\n";
}
catch (Throwable)
{
  if ($connection?->inTransaction())
  {
    $connection->rollBack();
  }
  fwrite(STDERR, "Alamat gudang belum tersimpan. Periksa lokasi stok aktif dan izin database UAT.\n");
  exit(1);
}
