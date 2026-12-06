<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use PDO;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;

final class CustomerAddressService
{
  private const FIELDS = [
    'label' => ['label_alamat', 50, 1],
    'recipient' => ['nama_penerima', 100, 2],
    'street' => ['alamat_lengkap', 255, 10],
    'village' => ['kelurahan', 100, 1],
    'district' => ['kecamatan', 100, 1],
    'city' => ['kota_kabupaten', 100, 1],
    'province' => ['provinsi', 100, 1],
    'postcode' => ['kode_pos', 5, 5],
    'note' => ['patokan_lokasi', 50, 0],
  ];

  public function __construct(private readonly PDO $connection)
  {
  }

  public function list(int $accountId): array
  {
    $read = $this->connection->prepare('SELECT * FROM alamat_pengguna
      WHERE akun_pengguna_id = ? AND status_aktif = 1 ORDER BY status_alamat_utama DESC, id');
    $read->execute([$accountId]);
    return array_map(static function (array $row): array
    {
      $address = ['id' => (string) $row['id'], 'recipientPhone' => $row['nomor_telepon_penerima'],
        'primary' => (bool) $row['status_alamat_utama'],
        'point' => $row['titik_lintang'] !== null && $row['titik_bujur'] !== null
          ? ['latitude' => (float) $row['titik_lintang'], 'longitude' => (float) $row['titik_bujur']] : null];
      foreach (self::FIELDS as $field => [$column])
      {
        $address[$field] = $row[$column] ?? '';
      }
      return $address;
    }, $read->fetchAll(PDO::FETCH_ASSOC));
  }

  public function mutate(int $accountId, string $action, array $input, ?callable $record = null): void
  {
    $values = $action === 'address' ? $this->validate($input) : [];
    $id = AuthInput::text($input, 'id', 20);
    if (($id !== '' && !ctype_digit($id)) || ($action !== 'address' && $id === ''))
    {
      throw new HttpException(404, 'ADDRESS_NOT_FOUND', 'Alamat tidak tersedia. Muat kembali buku alamat.');
    }
    (new TransactionManager($this->connection))->run(function (PDO $connection) use ($accountId, $action, $input, $values, $id, $record): void
    {
      $read = $connection->prepare("SELECT versi_profil FROM akun_pengguna WHERE id = ?
        AND peran = 'CUSTOMER' AND status_akun = 'AKTIF' FOR UPDATE");
      $read->execute([$accountId]);
      $version = $read->fetchColumn();
      if ($version === false || !is_int($input['expectedVersion'] ?? null) || (int) $version !== $input['expectedVersion'])
      {
        throw new HttpException(409, 'ACCOUNT_CONFLICT', 'Buku alamat sudah berubah. Muat data terbaru dan tinjau isian Anda.');
      }
      $addresses = $this->list($accountId);
      $current = null;
      foreach ($addresses as $address)
      {
        if ($address['id'] === $id)
        {
          $current = $address;
        }
      }
      if ($id !== '' && $current === null)
      {
        throw new HttpException(404, 'ADDRESS_NOT_FOUND', 'Alamat tidak tersedia. Muat kembali buku alamat.');
      }
      if ($action === 'address')
      {
        $limit = (new \RylvaGreen\Domain\Settings\SystemParameterStore($connection))->value('P-26')['addresses'];
        if ($id === '' && count($addresses) >= $limit)
        {
          throw new HttpException(422, 'ADDRESS_LIMIT', 'Batas ' . $limit . ' alamat aktif tercapai. Ubah atau hapus alamat yang tidak digunakan.');
        }
        $primary = ($input['primary'] ?? false) === true || count($addresses) === 0 || !empty($current['primary']);
        if ($primary)
        {
          $clear = $connection->prepare('UPDATE alamat_pengguna SET status_alamat_utama = 0 WHERE akun_pengguna_id = ?');
          $clear->execute([$accountId]);
        }
        $values['status_alamat_utama'] = (int) $primary;
        if ($id === '')
        {
          $columns = implode(', ', array_keys($values));
          $marks = implode(', ', array_fill(0, count($values) + 1, '?'));
          $save = $connection->prepare('INSERT INTO alamat_pengguna (akun_pengguna_id, ' . $columns . ') VALUES (' . $marks . ')');
          $save->execute([$accountId, ...array_values($values)]);
        }
        else
        {
          $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($values)));
          $save = $connection->prepare('UPDATE alamat_pengguna SET ' . $set . ' WHERE id = ? AND akun_pengguna_id = ?');
          $save->execute([...array_values($values), $id, $accountId]);
        }
      }
      elseif ($action === 'primary')
      {
        $update = $connection->prepare('UPDATE alamat_pengguna SET status_alamat_utama = (id = ?)
          WHERE akun_pengguna_id = ? AND status_aktif = 1');
        $update->execute([$id, $accountId]);
      }
      elseif ($action === 'removeAddress')
      {
        $remove = $connection->prepare('UPDATE alamat_pengguna SET status_aktif = 0, status_alamat_utama = 0 WHERE id = ? AND akun_pengguna_id = ?');
        $remove->execute([$id, $accountId]);
        if ($current['primary'])
        {
          $next = $connection->prepare('UPDATE alamat_pengguna SET status_alamat_utama = 1
            WHERE akun_pengguna_id = ? AND status_aktif = 1 ORDER BY id LIMIT 1');
          $next->execute([$accountId]);
        }
      }
      else
      {
        throw new HttpException(403, 'ACCESS_DENIED', 'Tindakan alamat tidak tersedia.');
      }
      $update = $connection->prepare('UPDATE akun_pengguna SET versi_profil = versi_profil + 1 WHERE id = ?');
      $update->execute([$accountId]);
      if ($record !== null)
      {
        $record($connection);
      }
    });
  }

  private function validate(array $input): array
  {
    // Autocomplete and the address textarea can both supply multiple street lines.
    if (is_string($input['street'] ?? null))
    {
      $input['street'] = preg_replace('/[ \t]*[\r\n\t]+[ \t]*/', ' ', $input['street']);
    }
    $values = [];
    foreach (self::FIELDS as $field => [$column, $maximum, $minimum])
    {
      $value = AuthInput::text($input, $field, $maximum);
      if (mb_strlen($value) < $minimum || ($field === 'postcode' && !preg_match('/^[0-9]{5}$/D', $value)))
      {
        throw new HttpException(422, 'VALIDATION_FAILED', 'Lengkapi bidang alamat sesuai format dan batas karakter.', ['field' => $field]);
      }
      $values[$column] = $value;
    }
    try
    {
      $values['nomor_telepon_penerima'] = AuthInput::phone(['phone' => AuthInput::text($input, 'recipientPhone', 20)]);
    }
    catch (HttpException $error)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', $error->getMessage(), ['field' => 'recipientPhone']);
    }
    $point = $input['point'] ?? null;
    if ($point !== null && (!is_array($point) || !is_numeric($point['latitude'] ?? null) || !is_numeric($point['longitude'] ?? null)
      || !is_finite((float) $point['latitude']) || !is_finite((float) $point['longitude'])
      || abs((float) $point['latitude']) > 90 || abs((float) $point['longitude']) > 180))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Titik lokasi tidak valid. Pilih lokasi lagi atau isi alamat manual.', ['field' => 'point']);
    }
    $values['titik_lintang'] = $point === null ? null : (float) $point['latitude'];
    $values['titik_bujur'] = $point === null ? null : (float) $point['longitude'];
    return $values;
  }
}
