<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Settings;

use PDO;
use RylvaGreen\Http\HttpException;

final class SystemParameterStore
{
  public function __construct(private readonly PDO $connection, private readonly SystemParameterCatalog $catalog = new SystemParameterCatalog())
  {
  }

  public function snapshot(bool $lock = false): array
  {
    $rows = $this->connection->query('SELECT * FROM pengaturan_sistem ORDER BY kunci_parameter' . ($lock ? ' FOR UPDATE' : ''))
      ->fetchAll(PDO::FETCH_ASSOC);
    $stored = [];
    foreach ($rows as $row)
    {
      if (!isset($this->catalog->definitions()[$row['kode_register_parameter']]))
      {
        throw new HttpException(503, 'PARAMETER_CONFIGURATION_INVALID', 'Ada register parameter yang belum dikenali. Periksa konfigurasi sebelum melanjutkan.');
      }
      $stored[$row['kode_register_parameter']] = $row;
    }
    $parameters = [];
    foreach ($this->catalog->definitions() as $code => $definition)
    {
      $row = $stored[$code] ?? null;
      $data = $row === null ? null : $this->decode($definition, $row);
      $parameters[$code] = [...$definition, 'values' => $data['values'] ?? $this->catalog->baseline($code),
        'version' => $data['version'] ?? 0, 'persisted' => $row !== null,
        'updatedAt' => $row === null ? null : str_replace(' ', 'T', $row['diperbarui_pada']) . 'Z',
        'readonly' => $definition['readonly'] || ($row !== null && !(bool) $row['dapat_diubah_saat_runtime'])];
    }
    try
    {
      $this->catalog->validateCombined(array_column($parameters, 'values', 'code'));
    }
    catch (HttpException)
    {
      throw new HttpException(503, 'PARAMETER_CONFIGURATION_INVALID', 'Nilai aktif antarparameter tidak konsisten. Periksa konfigurasi sebelum melanjutkan.');
    }
    return $parameters;
  }

  public function value(string $code): array
  {
    $definition = $this->catalog->definition($code);
    $read = $this->connection->prepare('SELECT * FROM pengaturan_sistem WHERE kode_register_parameter = ? OR kunci_parameter = ?');
    $read->execute([$code, $definition['key']]);
    $rows = $read->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) > 1)
    {
      throw new HttpException(503, 'PARAMETER_CONFIGURATION_INVALID', 'Identitas parameter tidak konsisten. Periksa konfigurasi sebelum melanjutkan.');
    }
    return $rows === [] ? $this->catalog->baseline($code) : $this->decode($definition, $rows[0])['values'];
  }

  public function write(array $definition, array $values, int $version, ?int $actorId, string $reason): void
  {
    $encoded = json_encode(['version' => $version, 'values' => $values], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $save = $this->connection->prepare('INSERT INTO pengaturan_sistem
      (kunci_parameter, kode_register_parameter, nama_parameter, nilai_parameter_json, deskripsi_aturan,
       dapat_diubah_saat_runtime, diperbarui_oleh_superadmin_id, alasan_perubahan_terakhir)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?)
      ON DUPLICATE KEY UPDATE nilai_parameter_json = VALUES(nilai_parameter_json),
        diperbarui_oleh_superadmin_id = VALUES(diperbarui_oleh_superadmin_id),
        alasan_perubahan_terakhir = VALUES(alasan_perubahan_terakhir), diperbarui_pada = UTC_TIMESTAMP()');
    $save->execute([$definition['key'], $definition['code'], $definition['name'], $encoded,
      mb_substr($definition['description'], 0, 500), (int) !$definition['readonly'], $actorId, $reason]);
  }

  private function decode(array $definition, array $row): array
  {
    try
    {
      if ($row['kunci_parameter'] !== $definition['key'] || $row['kode_register_parameter'] !== $definition['code'])
      {
        throw new \RuntimeException('Parameter key mismatch.');
      }
      $data = json_decode($row['nilai_parameter_json'], true, 32, JSON_THROW_ON_ERROR);
      $version = is_array($data) && array_key_exists('version', $data) ? $data['version'] : 0;
      if (!is_int($version) || $version < 0 || $version >= PHP_INT_MAX)
      {
        throw new \RuntimeException('Invalid parameter version.');
      }
      $values = $this->catalog->validate($definition['code'], $version === 0 ? $data : ($data['values'] ?? null));
      if ($definition['readonly'] && $values !== $this->catalog->baseline($definition['code']))
      {
        throw new \RuntimeException('Technical policy differs from its deployed definition.');
      }
      return ['version' => $version, 'values' => $values];
    }
    catch (\Throwable)
    {
      throw new HttpException(503, 'PARAMETER_CONFIGURATION_INVALID',
        'Konfigurasi ' . $definition['code'] . ' perlu diperiksa sebelum layanan dapat dilanjutkan.');
    }
  }
}
