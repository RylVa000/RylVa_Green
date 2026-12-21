<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;

if (PHP_SAPI !== 'cli' || !in_array($argc, [5, 6], true))
{
  exit(2);
}
[$script, $root, $privateRoot, $latitude, $longitude] = $argv;
try
{
  require $root . '/vendor/autoload.php';
  $env = realpath($root . '/config/.env');
  if ($env === false || !str_starts_with(str_replace('\\', '/', $env), rtrim(str_replace('\\', '/', $privateRoot), '/') . '/'))
  {
    throw new RuntimeException('Lokasi konfigurasi UAT tidak sesuai.');
  }
  AppConfig::boot($env);
  if (AppConfig::get('APP_ENV') !== 'staging'
    || rtrim(AppConfig::get('APP_BASE_URL', ''), '/') !== 'https://uat.rylvagreen.biz.id')
  {
    throw new RuntimeException('Konfigurasi khusus UAT.');
  }
  if (!preg_match('/^-?\d{1,3}(?:\.\d{1,8})?$/D', $latitude)
    || !preg_match('/^-?\d{1,3}(?:\.\d{1,8})?$/D', $longitude)
    || abs((float) $latitude) > 90 || abs((float) $longitude) > 180
    || ((float) $latitude === 0.0 && (float) $longitude === 0.0))
  {
    throw new RuntimeException('Koordinat tidak valid.');
  }
  $before = file_get_contents($env);
  $after = $before;
  $values = ['BITESHIP_ORIGIN_LATITUDE' => $latitude, 'BITESHIP_ORIGIN_LONGITUDE' => $longitude];
  if ($argc === 6)
  {
    if (!preg_match('/^[0-9]{5}$/D', $argv[5]))
    {
      throw new RuntimeException('Kode pos asal tidak valid.');
    }
    $values['BITESHIP_ORIGIN_POSTAL_CODE'] = $argv[5];
  }
  foreach ($values as $key => $value)
  {
    $after = preg_replace('/^' . $key . '\s*=.*(?:\r?\n|$)/m', '', $after);
    $after = rtrim($after) . "\n" . $key . '=' . $value . "\n";
  }
  if ($before !== $after)
  {
    umask(0077);
    $backup = tempnam($privateRoot, 'backup-origin-biteship.');
    $temporary = tempnam(dirname($env), '.env-biteship.');
    if ($backup === false || $temporary === false
      || file_put_contents($backup, $before, LOCK_EX) !== strlen($before)
      || file_put_contents($temporary, $after, LOCK_EX) !== strlen($after)
      || file_get_contents($env) !== $before || !chmod($temporary, 0600) || !rename($temporary, $env))
    {
      throw new RuntimeException('Pengaturan koordinat belum dapat disimpan.');
    }
    echo "Cadangan konfigurasi: " . $backup . "\n";
  }
  echo "BITESHIP_ORIGIN_UAT=OK\n";
}
catch (Throwable)
{
  fwrite(STDERR, "Koordinat belum tersimpan. Periksa format koordinat dan akses berkas konfigurasi UAT.\n");
  exit(1);
}
