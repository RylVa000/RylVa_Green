<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Catalog\CatalogStaffAccess;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Notifications\BusinessNotifications;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;

final class DeliveryCalendar
{
  private readonly CatalogStaffAccess $access;
  private readonly DeliverySchedule $schedule;
  private readonly BusinessNotifications $notifications;

  public function __construct(private readonly PDO $connection)
  {
    $this->access = new CatalogStaffAccess($connection);
    $this->schedule = new DeliverySchedule($connection);
    $this->notifications = new BusinessNotifications($connection);
  }

  public function read(array $actor, string $hash, string $month, ?string $reference = null): array
  {
    $this->access->require($actor, $hash);
    $first = $month . '-01';
    if (!DeliverySchedule::validDate($first))
    {
      TaxonomyInput::fail('Bulan kalender tidak valid.');
    }
    $last = (new DateTimeImmutable($first))->modify('last day of this month')->format('Y-m-d');
    if ($reference !== null && (!preg_match('/^[A-Za-z0-9-]{1,20}$/D', $reference)))
    {
      TaxonomyInput::fail('Nomor pesanan tidak valid.');
    }
    return (new TransactionManager($this->connection))->run(function () use ($actor, $month, $first, $last, $reference): array
    {
      $dates = array_map(fn (array $row): array => $this->closure($row), $this->rows('SELECT t.*, a.nama_lengkap AS actor
        FROM tanggal_tutup t LEFT JOIN akun_pengguna a ON a.id = t.ditetapkan_oleh_akun_id
        WHERE t.tanggal_libur BETWEEN ? AND ? ORDER BY t.tanggal_libur', [$first, $last]));
      $slots = array_map(static fn (array $row): array => ['code' => $row['kode_slot'], 'label' => $row['nama_tampil_slot'],
        'start' => substr($row['jam_mulai_wib'], 0, 5), 'end' => substr($row['jam_selesai_wib'], 0, 5),
        'capacity' => (int) $row['kuota_maksimum_pesanan_harian'], 'leadHours' => (int) $row['lead_time_minimum_jam'],
        'active' => $row['status_aktif'] === 'AKTIF'], $this->rows('SELECT * FROM slot_pengiriman ORDER BY urutan_tampil, id'));
      return ['month' => $month, 'today' => DeliverySchedule::now()->format('Y-m-d'), 'dates' => $dates,
        'orders' => $this->orders($first, $last), 'slots' => $slots, 'schedule' => $this->schedule->state(),
        'capacityOverrides' => (object) $this->schedule->capacityOverrides($first, $last),
        'selectedOrder' => $reference === null ? null : ($this->orders($first, $last, $reference)[0] ?? null),
        'history' => $this->history($actor, $month), 'actor' => $actor['nama_lengkap'], 'role' => $actor['peran']];
    });
  }

  public function mutate(array $actor, string $hash, string $action, array $input): array
  {
    $this->access->require($actor, $hash);
    return (new AuditLogService($this->connection))->run(function (PDO $connection, callable $audit) use ($actor, $hash, $action, $input): array
    {
      $this->access->require($actor, $hash, true);
      if ($action === 'capacity')
      {
        return $this->capacity($actor, $input, $audit);
      }
      if ($action === 'reschedule')
      {
        return $this->reschedule($actor, $input, $audit);
      }
      if (!in_array($action, ['add', 'edit', 'reopen'], true))
      {
        TaxonomyInput::fail('Tindakan kalender tidak valid.');
      }
      TaxonomyInput::fields($input, ['date', 'reason', 'version', 'affected', 'acknowledged']);
      $date = TaxonomyInput::text($input, 'date', 10, 10);
      $reason = TaxonomyInput::text($input, 'reason', 3, 250);
      if (!DeliverySchedule::validDate($date) || $date < DeliverySchedule::now()->format('Y-m-d'))
      {
        TaxonomyInput::fail('Tanggal lampau hanya dapat dilihat. Pilih hari ini atau tanggal berikutnya.');
      }
      $row = $this->rows('SELECT * FROM tanggal_tutup WHERE tanggal_libur = ? FOR UPDATE', [$date])[0] ?? null;
      $before = $row ? $this->closure($row) : null;
      if (($action === 'add' && $row !== null) || ($action !== 'add' && (!$row || ($input['version'] ?? null) !== $before['version'])))
      {
        $this->conflict('Status tanggal berubah. Muat ulang kalender dan periksa kembali.');
      }
      $affected = array_values(array_filter($this->orders($date, $date), static fn (array $order): bool => $order['affected']));
      $references = array_column($affected, 'id');
      sort($references);
      if ($action !== 'reopen')
      {
        $confirmed = $input['affected'] ?? null;
        if (!is_array($confirmed) || !array_is_list($confirmed) || array_filter($confirmed, 'is_string') !== $confirmed)
        {
          TaxonomyInput::fail('Daftar pesanan terdampak tidak valid.');
        }
        sort($confirmed);
        if ($confirmed !== $references || ($affected && ($input['acknowledged'] ?? false) !== true))
        {
          $this->conflict('Daftar pesanan terdampak berubah atau belum dikonfirmasi. Periksa ulang sebelum menyimpan.');
        }
      }
      if ($action === 'add')
      {
        $this->write('INSERT INTO tanggal_tutup (tanggal_libur, keterangan_tutup, ditetapkan_oleh_akun_id) VALUES (?, ?, ?)',
          [$date, $reason, $actor['id']]);
      }
      elseif ($action === 'edit')
      {
        if ($row['keterangan_tutup'] === $reason)
        {
          return ['date' => $date];
        }
        $this->write('UPDATE tanggal_tutup SET keterangan_tutup = ?, ditetapkan_oleh_akun_id = ? WHERE tanggal_libur = ?',
          [$reason, $actor['id'], $date]);
      }
      else
      {
        $this->write('DELETE FROM tanggal_tutup WHERE tanggal_libur = ?', [$date]);
      }
      $event = $audit(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'CALENDAR_' . strtoupper($action),
        'objectType' => 'tanggal_tutup', 'objectId' => $date, 'before' => $before === null ? null : ['date' => $date, 'reason' => $before['reason']],
        'after' => ['date' => $date, 'reason' => $reason, 'closed' => $action !== 'reopen', 'affectedCount' => count($affected)], 'reason' => $reason]);
      if ($action !== 'edit' && $affected)
      {
        foreach ($affected as $order)
        {
          $title = $action === 'add' ? 'Jadwal pengiriman perlu ditinjau' : 'Tanggal pengiriman dibuka kembali';
          $label = self::scheduleLabel($date, null);
          $message = $action === 'add' ? "Toko tutup pada $label. Kami akan menindaklanjuti jadwal pengiriman Anda."
            : "Tanggal $label kembali tersedia. Lihat jadwal pesanan Anda di Detail Pesanan.";
          $this->notifications->order((int) $order['orderKey'], 'calendar:' . $event['id'] . ':' . $order['orderKey'], 'N_08', $title, $message);
        }
        $this->notifications->staff('calendar:' . $event['id'], 'N_18', $action === 'add' ? 'Pesanan terdampak tanggal tutup' : 'Tanggal operasional dibuka kembali',
          count($affected) . " pesanan terjadwal pada $date. Periksa Kalender Tutup.", '/pages/staff/closure-calendar.html?date=' . $date,
          BusinessNotifications::STAFF, false);
      }
      return ['date' => $date];
    });
  }

  private function capacity(array $actor, array $input, callable $audit): array
  {
    TaxonomyInput::fields($input, ['code', 'capacity', 'expectedCapacity', 'reason', 'date']);
    $code = TaxonomyInput::text($input, 'code', 4, 5);
    $reason = TaxonomyInput::text($input, 'reason', 3, 250);
    $date = TaxonomyInput::text($input, 'date', 0, 10);
    if ($date !== '' && (!DeliverySchedule::validDate($date) || $date < DeliverySchedule::now()->format('Y-m-d')))
    {
      TaxonomyInput::fail('Pilih tanggal kapasitas hari ini atau berikutnya.');
    }
    $capacity = $input['capacity'] ?? null;
    if (!array_key_exists('capacity', $input)
      || (($capacity !== null || $date === '') && (!is_int($capacity) || $capacity < 0 || $capacity > 10000)))
    {
      TaxonomyInput::fail('Kapasitas slot harus bilangan bulat 0–10.000.');
    }
    $row = $this->rows('SELECT * FROM slot_pengiriman WHERE kode_slot = ? FOR UPDATE', [$code])[0] ?? null;
    if (!$row)
    {
      $this->conflict('Kapasitas slot berubah. Muat ulang kalender.');
    }
    $default = (int) $row['kuota_maksimum_pesanan_harian'];
    $previous = $date === '' ? null : ($this->rows('SELECT kapasitas_pesanan FROM kapasitas_slot_tanggal
      WHERE tanggal_pengiriman = ? AND slot_pengiriman_id = ? FOR UPDATE', [$date, $row['id']])[0] ?? null);
    $current = (int) ($previous['kapasitas_pesanan'] ?? $default);
    if ($current !== ($input['expectedCapacity'] ?? null))
    {
      $this->conflict('Kapasitas slot berubah. Muat ulang kalender.');
    }
    if ($date === '')
    {
      if ($capacity === $default)
      {
        return ['code' => $code];
      }
      $this->write('UPDATE slot_pengiriman SET kuota_maksimum_pesanan_harian = ? WHERE id = ?', [$capacity, $row['id']]);
    }
    elseif ($capacity === null)
    {
      if ($previous === null)
      {
        return ['code' => $code, 'date' => $date];
      }
      $this->write('DELETE FROM kapasitas_slot_tanggal WHERE tanggal_pengiriman = ? AND slot_pengiriman_id = ?', [$date, $row['id']]);
    }
    else
    {
      if ($previous !== null && $capacity === $current)
      {
        return ['code' => $code, 'date' => $date];
      }
      $this->write('INSERT INTO kapasitas_slot_tanggal (tanggal_pengiriman, slot_pengiriman_id, kapasitas_pesanan)
        VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE kapasitas_pesanan = VALUES(kapasitas_pesanan)', [$date, $row['id'], $capacity]);
    }
    $scope = $date === '' ? 'default' : ($capacity === null ? 'reset' : 'date');
    $audit(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'CALENDAR_CAPACITY',
      'objectType' => 'slot_pengiriman', 'objectId' => $code, 'before' => ['capacity' => $current, 'override' => $previous !== null],
      'after' => ['capacity' => $capacity ?? $default, 'scope' => $scope,
        'date' => $date ?: DeliverySchedule::now()->format('Y-m-d')], 'reason' => $reason]);
    return ['code' => $code, 'date' => $date ?: null];
  }

  private function reschedule(array $actor, array $input, callable $audit): array
  {
    TaxonomyInput::fields($input, ['order', 'version', 'date', 'slot', 'reason', 'channel', 'agreedAt', 'agreed']);
    $reference = TaxonomyInput::text($input, 'order', 1, 20);
    $date = TaxonomyInput::text($input, 'date', 10, 10);
    $slot = TaxonomyInput::text($input, 'slot', 0, 5);
    $reason = TaxonomyInput::text($input, 'reason', 5, 250);
    $channel = TaxonomyInput::text($input, 'channel', 3, 30);
    $agreedAt = TaxonomyInput::text($input, 'agreedAt', 16, 16);
    $agreement = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $agreedAt, new DateTimeZone('Asia/Jakarta'));
    if (($input['agreed'] ?? false) !== true || !in_array($channel, ['Email', 'Telepon', 'WhatsApp', 'Tatap muka'], true)
      || !$agreement || $agreement->format('Y-m-d\TH:i') !== $agreedAt || $agreement > DeliverySchedule::now())
    {
      TaxonomyInput::fail('Catat persetujuan pelanggan, kanal komunikasi, dan waktu kesepakatan yang valid.');
    }
    $order = $this->rows('SELECT * FROM pesanan WHERE nomor_pesanan = ? FOR UPDATE', [$reference])[0] ?? null;
    if (!$order || (int) $order['versi_kunci_optimis'] !== TaxonomyInput::id($input['version'] ?? null))
    {
      $this->conflict('Pesanan berubah. Muat ulang kalender.');
    }
    $shipment = $this->rows('SELECT * FROM pengiriman WHERE pesanan_id = ? ORDER BY nomor_urut_pengiriman DESC, id DESC LIMIT 1 FOR UPDATE',
      [$order['id']])[0] ?? null;
    if (!$this->editable($order, $shipment['status_pengiriman'] ?? null)
      || $this->rows("SELECT id FROM permintaan_pembatalan WHERE pesanan_id = ? AND status_permintaan = 'DIAJUKAN' LIMIT 1", [$order['id']]))
    {
      $this->conflict('Jadwal hanya dapat diubah untuk pesanan siap diproses atau sedang disiapkan sebelum diserahkan ke kurir.');
    }
    $created = new DateTimeImmutable($order['dibuat_pada'], new DateTimeZone('UTC'));
    if ($agreement->getTimestamp() < intdiv($created->getTimestamp(), 60) * 60)
    {
      TaxonomyInput::fail('Waktu kesepakatan tidak boleh sebelum pesanan dibuat.');
    }
    if ($date === $order['tanggal_pengiriman'] && $slot === ($order['slot_pengiriman_kode'] ?? ''))
    {
      TaxonomyInput::fail('Pilih jadwal baru yang berbeda.');
    }
    $address = json_decode($order['snapshot_alamat_pengiriman'], true, 32, JSON_THROW_ON_ERROR);
    $local = $address['localDelivery'] ?? null;
    $leadHours = is_array($local) ? (int) $local['leadHours'] : null;
    $pickup = $this->schedule->validate($date, $slot, (bool) $order['mengandung_produk_mudah_layu'],
      true, (int) $order['id'], $leadHours);
    if (is_array($local))
    {
      if ($pickup === null || $pickup->getTimestamp() + (int) $local['durationMinutes'] * 60 >= $pickup->modify('tomorrow')->getTimestamp())
      {
        $this->conflict('Layanan kurir tidak dapat menyelesaikan pengiriman pada tanggal tersebut. Pilih slot lain.');
      }
      $address['localDelivery']['pickupAt'] = $pickup->format(DATE_ATOM);
    }
    $old = ['date' => $order['tanggal_pengiriman'], 'slot' => $order['slot_pengiriman_kode']];
    $new = ['date' => $date, 'slot' => $slot ?: null];
    $this->write('UPDATE pesanan SET tanggal_pengiriman = ?, slot_pengiriman_kode = ?,
      snapshot_alamat_pengiriman = ?, versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?',
      [$new['date'], $new['slot'], json_encode($address, JSON_THROW_ON_ERROR), $order['id']]);
    $this->write("UPDATE produksi_buket_pesanan SET waktu_target_selesai = ? WHERE pesanan_id = ?
      AND status_produksi_buket NOT IN ('SELESAI_DIRANGKAI', 'DIBATALKAN')",
      [$pickup?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') ?? $this->schedule->productionTarget($date, $slot), $order['id']]);
    $oldLabel = self::scheduleLabel($old['date'], $old['slot']);
    $newLabel = self::scheduleLabel($new['date'], $new['slot']);
    $this->write("INSERT INTO catatan_pesanan (pesanan_id, penulis_akun_id, jenis_catatan, kanal_komunikasi, waktu_kesepakatan_pelanggan, isi_catatan)
      VALUES (?, ?, 'PERSETUJUAN_PELANGGAN', ?, ?, ?)", [$order['id'], $actor['id'], $channel,
      $agreement->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), "Jadwal $oldLabel menjadi $newLabel. $reason"]);
    $event = $audit(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'ORDER_SCHEDULE_CHANGED',
      'objectType' => 'pesanan', 'objectId' => (string) $order['id'], 'before' => $old, 'after' => [...$new, 'reference' => $reference,
        'channel' => $channel, 'agreedAt' => $agreement->format(DATE_ATOM), 'courier' => $order['kode_kurir_pilihan'],
        'service' => $order['layanan_kurir_pilihan'], 'shippingCost' => (int) $order['biaya_pengiriman_rupiah']], 'reason' => $reason]);
    $this->notifications->order((int) $order['id'], 'schedule:' . $event['id'], 'N_08', 'Jadwal pengiriman diperbarui',
      "Sesuai kesepakatan, jadwal berubah dari $oldLabel menjadi $newLabel. Layanan kurir dan ongkir tetap sama.");
    return ['date' => $date, 'order' => $reference];
  }

  public static function scheduleLabel(?string $date, ?string $slot): string
  {
    $label = 'Tanpa tanggal';
    if ($date && DeliverySchedule::validDate($date))
    {
      $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
      $day = new DateTimeImmutable($date);
      $label = $day->format('j') . ' ' . $months[(int) $day->format('n') - 1] . ' ' . $day->format('Y');
    }
    return $label . ($slot ? ' · ' . ucfirst(strtolower($slot)) . ' WIB' : '');
  }

  private function editable(array $order, ?string $shipping): bool
  {
    return in_array($order['status_pesanan'], ['SIAP_DIPROSES', 'SEDANG_DISIAPKAN'], true)
      && ($order['status_pembayaran'] === 'BERHASIL' || ((bool) $order['status_adalah_cod'] && $order['status_pembayaran'] === 'MENUNGGU'))
      && $shipping === 'BELUM_DISERAHKAN';
  }

  private function orders(string $first, string $last, ?string $reference = null): array
  {
    $where = $reference === null ? 'o.tanggal_pengiriman BETWEEN ? AND ?' : 'o.nomor_pesanan = ?';
    $values = $reference === null ? [$first, $last] : [$reference];
    $rows = $this->rows("SELECT o.id, o.nomor_pesanan, o.tanggal_pengiriman, o.slot_pengiriman_kode, o.status_pesanan,
      o.status_pembayaran, o.status_adalah_cod, o.mengandung_produk_mudah_layu, o.versi_kunci_optimis,
      JSON_EXTRACT(o.snapshot_alamat_pengiriman, '$.localDelivery.leadHours') AS local_lead,
      JSON_EXTRACT(o.snapshot_alamat_pengiriman, '$.localDelivery.durationMinutes') AS local_duration,
      a.nama_lengkap, s.status_pengiriman, sp.nama_tampil_slot, o.kode_kurir_pilihan, o.layanan_kurir_pilihan, o.biaya_pengiriman_rupiah,
      EXISTS (SELECT 1 FROM permintaan_pembatalan p WHERE p.pesanan_id = o.id AND p.status_permintaan = 'DIAJUKAN') AS cancellation
      FROM pesanan o JOIN akun_pengguna a ON a.id = o.akun_pengguna_id LEFT JOIN pengiriman s ON s.id =
        (SELECT latest.id FROM pengiriman latest WHERE latest.pesanan_id = o.id ORDER BY latest.nomor_urut_pengiriman DESC, latest.id DESC LIMIT 1)
      LEFT JOIN slot_pengiriman sp ON sp.kode_slot = o.slot_pengiriman_kode
      WHERE $where ORDER BY o.tanggal_pengiriman, sp.jam_mulai_wib, o.id", $values);
    return array_map(function (array $row): array
    {
      $shipping = $row['status_pengiriman'] ?? 'BELUM_DISERAHKAN';
      $affected = in_array($row['status_pesanan'], ['MENUNGGU_PEMBAYARAN', 'SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'PERLU_PENANGANAN'], true)
        && $shipping === 'BELUM_DISERAHKAN';
      $label = static fn (?string $status): string => ucwords(strtolower(str_replace('_', ' ', $status ?? '')));
      return ['id' => $row['nomor_pesanan'], 'orderKey' => (string) $row['id'], 'customer' => $row['nama_lengkap'],
        'date' => $row['tanggal_pengiriman'], 'slot' => $row['nama_tampil_slot'] ?? 'Tanpa slot terjadwal', 'slotCode' => $row['slot_pengiriman_kode'],
        'status' => $label($row['status_pesanan']), 'payment' => $label($row['status_pembayaran']) . ($row['status_adalah_cod'] ? ' / COD' : ''),
        'shipping' => $label($shipping), 'perishable' => (bool) $row['mengandung_produk_mudah_layu'], 'version' => (int) $row['versi_kunci_optimis'],
        'leadHours' => $row['local_lead'] === null ? null : (int) $row['local_lead'],
        'durationMinutes' => $row['local_duration'] === null ? null : (int) $row['local_duration'],
        'affected' => $affected, 'editable' => $this->editable($row, $row['status_pengiriman']) && !$row['cancellation'],
        'courier' => $row['kode_kurir_pilihan'] . ' · ' . $row['layanan_kurir_pilihan'], 'shippingCost' => (int) $row['biaya_pengiriman_rupiah']];
    }, $rows);
  }

  private function closure(array $row): array
  {
    return ['date' => $row['tanggal_libur'], 'reason' => $row['keterangan_tutup'], 'actor' => $row['actor'] ?? 'Staf',
      'changedAt' => $this->iso($row['diperbarui_pada']), 'version' => hash('sha256', json_encode([$row['tanggal_libur'],
        $row['keterangan_tutup'], $row['ditetapkan_oleh_akun_id'], $row['diperbarui_pada']], JSON_THROW_ON_ERROR))];
  }

  private function history(array $actor, string $month): array
  {
    $values = [$month . '-%', $month . '-%'];
    $filter = '';
    if ($actor['peran'] !== 'SUPERADMIN')
    {
      $filter = ' AND l.pelaku_akun_id = ?';
      $values[] = $actor['id'];
    }
    $rows = $this->rows("SELECT l.*, a.nama_lengkap AS actor FROM vw_log_audit l LEFT JOIN akun_pengguna a ON a.id = l.pelaku_akun_id
      WHERE l.hasil_tindakan = 'BERHASIL' AND l.kode_tindakan IN ('CALENDAR_ADD', 'CALENDAR_EDIT', 'CALENDAR_REOPEN', 'CALENDAR_CAPACITY', 'ORDER_SCHEDULE_CHANGED')
      AND (JSON_UNQUOTE(JSON_EXTRACT(l.nilai_sesudah_json, '$.date')) LIKE ? OR JSON_UNQUOTE(JSON_EXTRACT(l.nilai_sebelum_json, '$.date')) LIKE ?)
      $filter ORDER BY l.id", $values);
    return array_map(function (array $row) use ($month): array
    {
      $before = json_decode($row['nilai_sebelum_json'] ?? '{}', true, 32, JSON_THROW_ON_ERROR);
      $after = json_decode($row['nilai_sesudah_json'] ?? '{}', true, 32, JSON_THROW_ON_ERROR);
      $action = match ($row['kode_tindakan']) {
        'CALENDAR_ADD' => 'Tanggal ditandai tutup', 'CALENDAR_EDIT' => 'Keterangan diperbarui', 'CALENDAR_REOPEN' => 'Tanggal dibuka kembali',
        'CALENDAR_CAPACITY' => 'Kapasitas slot ' . $row['id_objek'] . ' diperbarui', default => 'Jadwal pesanan ' . ($after['reference'] ?? '') . ' diperbarui',
      };
      $detail = match ($row['kode_tindakan']) {
        'CALENDAR_CAPACITY' => ($before['capacity'] ?? '') . ' → ' . ($after['capacity'] ?? '') . ' pesanan · '
          . match ($after['scope'] ?? 'default') {'date' => 'khusus tanggal ini', 'reset' => 'kembali ke kuota default', default => 'kuota default harian'},
        'ORDER_SCHEDULE_CHANGED' => self::scheduleLabel($before['date'] ?? null, $before['slot'] ?? null) . ' → '
          . self::scheduleLabel($after['date'] ?? null, $after['slot'] ?? null) . ' · ' . ($after['channel'] ?? ''),
        default => '',
      };
      $date = str_starts_with($after['date'] ?? '', $month) ? $after['date'] : ($before['date'] ?? $after['date']);
      return ['date' => $date, 'action' => $action, 'reason' => $row['alasan_tindakan'], 'detail' => $detail,
        'previousReason' => $before['reason'] ?? '', 'actor' => $row['actor'] ?? 'Staf', 'at' => $this->iso($row['waktu_kejadian'])];
    }, $rows);
  }

  private function iso(string $value): string
  {
    return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format(DATE_ATOM);
  }

  private function conflict(string $message): never
  {
    throw new HttpException(409, 'CALENDAR_CONFLICT', $message);
  }

  private function rows(string $sql, array $values = []): array
  {
    $query = $this->connection->prepare($sql);
    $query->execute($values);
    return $query->fetchAll(PDO::FETCH_ASSOC);
  }

  private function write(string $sql, array $values): void
  {
    $this->connection->prepare($sql)->execute($values);
  }
}
