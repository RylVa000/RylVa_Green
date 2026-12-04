<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Settings;

use LogicException;
use RylvaGreen\Http\HttpException;

final class SystemParameterCatalog
{
  private array $definitions = [];
  private array $groups;

  public function __construct()
  {
    $root = dirname(__DIR__, 3);
    $catalog = json_decode(file_get_contents($root . '/config/system-parameters.json'), true, 64, JSON_THROW_ON_ERROR);
    $keys = require $root . '/config/parameters.php';
    $this->groups = $catalog['groups'];
    foreach ($catalog['parameters'] as $definition)
    {
      if (($keys[$definition['code']] ?? null) !== $definition['key'])
      {
        throw new LogicException('The parameter catalog does not match its stable keys.');
      }
      $this->definitions[$definition['code']] = $definition;
    }
    if (count($this->definitions) !== 46)
    {
      throw new LogicException('The parameter register must contain all 46 definitions.');
    }
  }

  public function groups(): array
  {
    return $this->groups;
  }

  public function definitions(): array
  {
    return $this->definitions;
  }

  public function definition(string $code): array
  {
    return $this->definitions[$code] ?? throw new HttpException(422, 'PARAMETER_UNKNOWN', 'Parameter tidak dikenal.');
  }

  public function baseline(string $code): array
  {
    $values = [];
    foreach ($this->definition($code)['fields'] as $field)
    {
      $values[$field['key']] = $field['value'];
    }
    return $values;
  }

  public function validate(string $code, mixed $values): array
  {
    $definition = $this->definition($code);
    if (!is_array($values) || array_is_list($values))
    {
      throw $this->invalid($code, 'Nilai parameter harus berupa objek dengan bidang yang lengkap.');
    }
    $expected = array_column($definition['fields'], 'key');
    $actual = array_keys($values);
    sort($expected);
    sort($actual);
    if ($expected !== $actual)
    {
      throw $this->invalid($code, 'Bidang parameter tidak sesuai dengan definisi server.');
    }
    $normalized = [];
    foreach ($definition['fields'] as $field)
    {
      $value = $values[$field['key']];
      $valid = match ($field['type'])
      {
        'boolean' => is_bool($value),
        'time' => is_string($value) && preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $value) === 1,
        'number' => (is_int($value) || is_float($value)) && is_finite((float) $value)
          && $value >= $field['min'] && $value <= $field['max']
          && abs($value / $field['step'] - round($value / $field['step'])) < 0.000001,
        default => false,
      };
      if (!$valid)
      {
        throw $this->invalid($code, 'Periksa jenis, rentang dan kelipatan nilai ' . $field['label'] . '.');
      }
      $normalized[$field['key']] = $field['type'] === 'number' && $field['step'] >= 1 ? (int) $value : $value;
    }
    return $normalized;
  }

  public function validateCombined(array $values): void
  {
    $require = function (bool $valid, string $code, string $message): void
    {
      if (!$valid)
      {
        throw $this->invalid($code, $message);
      }
    };
    $require($values['P-02']['minutes'] <= $values['P-01']['minutes'], 'P-02', 'Toleransi tidak boleh melebihi batas pembayaran.');
    $require($values['P-05']['perProduct'] <= $values['P-05']['perOrder'], 'P-05', 'Batas produk tidak boleh melebihi total pesanan.');
    $require($values['P-06']['durableDays'] <= $values['P-07']['days'], 'P-06', 'Lead time melebihi batas pemesanan di muka.');
    $slots = array_values($values['P-08']);
    foreach ($slots as $index => $slot)
    {
      if ($index > 0)
      {
        $require($index % 2 === 1 ? $slot > $slots[$index - 1] : $slot >= $slots[$index - 1],
          'P-08', 'Slot harus berurutan dan tidak tumpang tindih.');
      }
    }
    $hours = $values['P-09'];
    $require($hours['open'] < $hours['close'] && $slots[0] >= $hours['open'] && $slots[5] <= $hours['close'],
      'P-09', 'Seluruh slot harus berada dalam jam operasional pada hari yang sama.');
    $require($values['P-14']['sameDay'] && $values['P-16']['autoRefund'], 'P-14', 'Ketentuan penanganan wajib tetap berlaku.');
    $require($values['P-27']['complaintMin'] <= $values['P-27']['complaintMax']
      && $values['P-27']['complaintMax'] <= $values['P-42']['complaintFiles'], 'P-27', 'Batas foto bertentangan dengan batas unggahan.');
    $require($values['P-03']['attempts'] <= $values['P-41']['paymentHour'], 'P-03', 'Percobaan pembayaran melebihi batas per jam.');
    foreach ($values['P-40'] as $method => $minutes)
    {
      $require($method === 'cod' ? $minutes === 0 : $minutes <= $values['P-01']['minutes'],
        'P-40', 'Jendela metode online tidak boleh melebihi batas pembayaran; COD dikomit saat pesanan dibuat.');
    }
  }

  private function invalid(string $code, string $message): HttpException
  {
    return new HttpException(422, 'PARAMETER_INVALID', $code . ': ' . $message, ['field' => $code]);
  }
}
