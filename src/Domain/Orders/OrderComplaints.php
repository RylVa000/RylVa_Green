<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Payments\Services\MidtransRefundService;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Http\HttpException;

final class OrderComplaints
{
  public const LATEST_TICKET_ORDER = "ORDER BY (status_komplain <> 'SELESAI') DESC, id DESC LIMIT 1";
  public const DEADLINE_ESCALATED = "k.status_komplain = 'DIESKALASI' AND k.jumlah_pengajuan_banding = 0";
  private const RESPONSE_OVERDUE = "status_komplain = 'DIAJUKAN' AND waktu_respons_pertama IS NULL
    AND batas_waktu_respons_awal <= UTC_TIMESTAMP()";
  private const STATUS_LABELS = [
    'DIAJUKAN' => 'Diajukan',
    'DALAM_TINJAUAN' => 'Dalam Tinjauan',
    'DISETUJUI' => 'Disetujui',
    'DITOLAK' => 'Ditolak',
    'DIESKALASI' => 'Banding Ditinjau',
    'SELESAI' => 'Selesai',
  ];
  private const CATEGORIES = [
    'LAYU' => 'Layu / tidak segar', 'RUSAK' => 'Rusak', 'SALAH_PESANAN' => 'Salah / tidak sesuai pesanan',
    'KURANG_ITEM' => 'Kurang item', 'TERLAMBAT' => 'Terlambat lebih dari 2 jam', 'TIDAK_DITERIMA' => 'Tidak diterima',
  ];
  private const RESOLUTIONS = [
    'replace' => 'KIRIM_PENGGANTI_TANPA_BIAYA', 'partial' => 'REFUND_SEBAGIAN',
    'full' => 'REFUND_PENUH', 'reject' => 'DITOLAK_DENGAN_ALASAN',
  ];

  public function __construct(private readonly PDO $connection, private readonly ?CatalogMediaStorage $evidence = null)
  {
  }

  public function limits(): array
  {
    $parameters = new SystemParameterStore($this->connection);
    $photos = $parameters->value('P-27');
    $upload = $parameters->value('P-42');
    return ['min' => $photos['complaintMin'], 'max' => min($photos['complaintMax'], $upload['complaintFiles']),
      'sizeMb' => $upload['fileMb'], 'dimensionPx' => $upload['dimensionPx']];
  }

  public function canSubmit(array $order): bool
  {
    return $order['status_pesanan'] === 'TERKIRIM' && $order['waktu_batas_jendela_komplain'] !== null
      && strtotime($order['waktu_batas_jendela_komplain'] . ' UTC') > time();
  }

  public function form(array $order): array
  {
    $categories = self::CATEGORIES;
    if (!$order['mengandung_produk_mudah_layu'])
    {
      unset($categories['TERLAMBAT']);
    }
    return ['categories' => $categories, ...$this->limits()];
  }

  public function upload(int $owner, int $id, array $input): array
  {
    TaxonomyInput::fields($input, ['action', 'order', 'evidence']);
    $order = $this->order('id = ? AND akun_pengguna_id = ?', [$id, $owner]);
    if (!$this->canSubmit($order) || $this->ticket($id) !== [])
    {
      $this->conflict();
    }
    $encoded = $input['evidence'] ?? null;
    $limits = $this->limits();
    $maxBytes = $limits['sizeMb'] * 1024 * 1024;
    $bytes = is_string($encoded) && strlen($encoded) <= 4 * ceil($maxBytes / 3) ? base64_decode($encoded, true) : false;
    if (!$bytes || strlen($bytes) > $maxBytes)
    {
      TaxonomyInput::fail('Ukuran foto bukti melebihi batas unggahan.');
    }
    $size = @getimagesizefromstring($bytes);
    if (!$size || max($size[0], $size[1]) > $limits['dimensionPx'])
    {
      TaxonomyInput::fail('Foto tidak terbaca atau dimensinya melebihi batas.');
    }
    return $this->storage()->upload($bytes, $owner);
  }

  public function submit(int $owner, int $id, array $input): void
  {
    TaxonomyInput::fields($input, ['action', 'order', 'version', 'category', 'description', 'photos']);
    $version = TaxonomyInput::id($input['version'] ?? null);
    $category = TaxonomyInput::text($input, 'category', 1, 30);
    $description = TaxonomyInput::text($input, 'description', 1, 2000);
    if (!isset(self::CATEGORIES[$category]))
    {
      TaxonomyInput::fail('Pilih kategori komplain yang tersedia.');
    }
    $photos = $input['photos'] ?? null;
    $limits = $this->limits();
    $minimum = $category === 'TIDAK_DITERIMA' ? 0 : $limits['min'];
    if (!is_array($photos) || !array_is_list($photos) || count($photos) < $minimum || count($photos) > $limits['max'])
    {
      TaxonomyInput::fail('Lampirkan ' . $minimum . '–' . $limits['max'] . ' foto bukti untuk kategori ini.');
    }
    (new AuditLogService($this->connection))->run(function (PDO $db, callable $audit) use
      ($owner, $id, $version, $category, $description, $photos): void
    {
      $order = $this->order('id = ? AND akun_pengguna_id = ?', [$id, $owner], true);
      $previous = $this->ticket($id);
      if ($previous !== [] && $previous['kategori_komplain'] === $category && $previous['deskripsi_keluhan'] === $description)
      {
        return;
      }
      if ($previous !== [] || (int) $order['versi_kunci_optimis'] !== $version || !$this->canSubmit($order))
      {
        $this->conflict();
      }
      if ($category === 'TERLAMBAT' && !$order['mengandung_produk_mudah_layu'])
      {
        TaxonomyInput::fail('Kategori ini berlaku untuk pengiriman terjadwal produk Mudah Layu.');
      }
      $ticketNo = 'KP-' . bin2hex(random_bytes(8));
      $hours = (int) (new SystemParameterStore($db))->value('P-12')['hours'];
      $this->write('INSERT INTO komplain (nomor_tiket_komplain, pesanan_id, akun_pengguna_id, kategori_komplain,
        deskripsi_keluhan, batas_waktu_respons_awal) VALUES (?, ?, ?, ?, ?, TIMESTAMPADD(HOUR, ?, UTC_TIMESTAMP()))',
        [$ticketNo, $id, $owner, $category, $description, $hours]);
      $ticketId = (int) $db->lastInsertId();
      $seen = [];
      foreach ($photos as $index => $photo)
      {
        if (!is_array($photo))
        {
          TaxonomyInput::fail('Data foto bukti tidak valid.');
        }
        $key = TaxonomyInput::text($photo, 'key', 53, 53);
        $proof = TaxonomyInput::text($photo, 'proof', 1, 100);
        if (isset($seen[$key]))
        {
          TaxonomyInput::fail('Setiap lampiran harus menggunakan foto unggahan yang berbeda.');
        }
        $seen[$key] = true;
        $file = $this->storage()->verify($key, $proof, $owner);
        $this->write('INSERT INTO foto_komplain (komplain_id, kunci_penyimpanan_berkas, urutan_foto, ukuran_byte)
          VALUES (?, ?, ?, ?)', [$ticketId, $key, $index + 1, $file['bytes']]);
      }
      $this->touchOrder($id);
      $audit(['actorId' => $owner, 'role' => 'CUSTOMER', 'action' => 'ORDER_COMPLAINT_SUBMITTED', 'objectType' => 'komplain',
        'objectId' => (string) $ticketId, 'after' => ['orderId' => $id, 'category' => $category, 'photos' => count($photos)]]);
    });
  }

  public function appeal(int $owner, int $id, array $input): void
  {
    TaxonomyInput::fields($input, ['action', 'order', 'version', 'reason']);
    $reason = TaxonomyInput::text($input, 'reason', 5, 500);
    $version = TaxonomyInput::id($input['version'] ?? null);
    (new AuditLogService($this->connection))->run(function (PDO $db, callable $audit) use ($owner, $id, $version, $reason): void
    {
      $order = $this->order('id = ? AND akun_pengguna_id = ?', [$id, $owner], true);
      $ticket = $this->ticket($id);
      if (($ticket['status_komplain'] ?? null) === 'DIESKALASI' && $ticket['alasan_banding_pelanggan'] === $reason)
      {
        return;
      }
      $deadline = $this->appealDeadline($ticket);
      if ($order['status_pesanan'] !== 'TERKIRIM' || (int) $order['versi_kunci_optimis'] !== $version
        || $deadline === null || $deadline <= time())
      {
        $this->conflict();
      }
      $this->write("UPDATE komplain SET status_komplain = 'DIESKALASI', alasan_banding_pelanggan = ?,
        jumlah_pengajuan_banding = 1, waktu_banding_diajukan = UTC_TIMESTAMP() WHERE id = ?", [$reason, $ticket['id']]);
      $this->touchOrder($id);
      $audit(['actorId' => $owner, 'role' => 'CUSTOMER', 'action' => 'ORDER_COMPLAINT_APPEALED',
        'objectType' => 'komplain', 'objectId' => (string) $ticket['id'], 'after' => ['status' => 'DIESKALASI']]);
    });
  }

  public function staff(array $actor, array $input): string
  {
    if (!in_array($actor['peran'] ?? null, ['ADMIN', 'SUPERADMIN'], true))
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Keputusan komplain memerlukan akun staf.');
    }
    TaxonomyInput::fields($input, ['action', 'order', 'version', 'reason', 'resolution', 'responsibility', 'item', 'amount']);
    $reference = TaxonomyInput::text($input, 'order', 1, 20);
    $version = TaxonomyInput::id($input['version'] ?? null);
    $action = TaxonomyInput::text($input, 'action', 1, 30);
    $reason = $action === 'complaint-review'
      ? 'Toko mulai meninjau laporan pelanggan.'
      : TaxonomyInput::text($input, 'reason', 5, 500);
    (new AuditLogService($this->connection))->run(function (PDO $db, callable $audit) use
      ($actor, $input, $reference, $version, $action, $reason): void
    {
      $order = $this->order('nomor_pesanan = ?', [$reference], true);
      $id = (int) $order['id'];
      $ticket = $this->ticket($id);
      if ($order['status_pesanan'] !== 'TERKIRIM' || (int) $order['versi_kunci_optimis'] !== $version || $ticket === [])
      {
        $this->conflict();
      }
      $before = $ticket['status_komplain'];
      $actorId = (int) $actor['id'];
      if ($actor['peran'] !== 'SUPERADMIN' && in_array($action, ['complaint-review', 'complaint-decision'], true)
        && self::requiresSuperAdmin($ticket))
      {
        if ($before === 'DIESKALASI' && (int) $ticket['jumlah_pengajuan_banding'] > 0)
        {
          throw new HttpException(403, 'COMPLAINT_APPEAL_ROLE', 'Keputusan banding memerlukan SuperAdmin.');
        }
        throw new HttpException(403, 'COMPLAINT_DEADLINE_ROLE', 'Komplain lewat tenggat perlu ditangani SuperAdmin.');
      }
      if ($action === 'complaint-review' && $before === 'DIAJUKAN')
      {
        $status = 'DALAM_TINJAUAN';
        $this->write('UPDATE komplain SET status_komplain = ?, waktu_respons_pertama = UTC_TIMESTAMP()
          WHERE id = ?', [$status, $ticket['id']]);
      }
      elseif ($action === 'complaint-replacement' && $before === 'DISETUJUI'
        && $ticket['jenis_resolusi'] === 'KIRIM_PENGGANTI_TANPA_BIAYA')
      {
        $status = 'SELESAI';
        $this->write('UPDATE komplain SET status_komplain = ?, waktu_selesai_komplain = UTC_TIMESTAMP(),
          alasan_keputusan_admin = CONCAT_WS(CHAR(10), alasan_keputusan_admin, ?) WHERE id = ?', [$status, $reason, $ticket['id']]);
      }
      elseif ($action === 'complaint-decision' && in_array($before, ['DIAJUKAN', 'DALAM_TINJAUAN', 'DIESKALASI'], true))
      {
        $status = $this->decide($order, $ticket, $actor, $input, $reason);
      }
      else
      {
        $this->conflict();
      }
      $this->touchOrder($id);
      $audit(['actorId' => $actorId, 'role' => $actor['peran'], 'action' => 'ORDER_COMPLAINT_UPDATED',
        'objectType' => 'komplain', 'objectId' => (string) $ticket['id'], 'before' => ['status' => $before],
        'after' => ['status' => $status, 'operation' => $action], 'reason' => $reason]);
    });
    return $reference;
  }

  private function decide(array $order, array $ticket, array $actor, array $input, string $reason): string
  {
    $appeal = $ticket['status_komplain'] === 'DIESKALASI' && (int) $ticket['jumlah_pengajuan_banding'] > 0;
    $choice = TaxonomyInput::text($input, 'resolution', 1, 20);
    $party = TaxonomyInput::text($input, 'responsibility', 1, 30);
    if (!isset(self::RESOLUTIONS[$choice]) || !in_array($party, ['BELUM_DITETAPKAN', 'TOKO_PEMENUHAN',
      'KURIR_PENGIRIMAN', 'PELANGGAN', 'KEADAAN_LUAR_KENDALI'], true))
    {
      TaxonomyInput::fail('Pilih resolusi dan pihak yang bertanggung jawab.');
    }
    $actorId = (int) $actor['id'];
    $id = (int) $ticket['id'];
    $itemId = $amount = null;
    if (in_array($choice, ['partial', 'full'], true))
    {
      if ($order['status_adalah_cod'])
      {
        throw new HttpException(409, 'REFUND_NOT_ELIGIBLE', 'Pengajuan refund pembayaran COD belum tersedia melalui alur ini.');
      }
      $products = (int) $order['subtotal_produk_rupiah'];
      $shipping = (int) $order['biaya_pengiriman_rupiah'];
      if ($choice === 'partial')
      {
        $itemId = TaxonomyInput::id($input['item'] ?? null);
        $products = TaxonomyInput::id($input['amount'] ?? null);
        $item = $this->read('SELECT subtotal_baris_rupiah FROM item_pesanan WHERE id = ? AND pesanan_id = ?', [$itemId, $order['id']]);
        if ($item === [] || $products > (int) $item['subtotal_baris_rupiah'])
        {
          TaxonomyInput::fail('Nominal refund sebagian harus sesuai dengan nilai item pada pesanan ini.');
        }
        $shipping = 0;
      }
      (new MidtransRefundService($this->connection))->queue($order, $products, $shipping, 'KOMPLAIN', $actorId, $id);
      $amount = $products + $shipping;
    }
    $status = $choice === 'reject' ? ($appeal ? 'SELESAI' : 'DITOLAK') : 'DISETUJUI';
    $now = gmdate('Y-m-d H:i:s');
    $this->write('UPDATE komplain SET status_komplain = ?, jenis_resolusi = ?, pihak_bertanggung_jawab = ?,
      item_pesanan_id = ?, nominal_refund_disetujui_rupiah = ?, waktu_respons_pertama = COALESCE(waktu_respons_pertama, UTC_TIMESTAMP()),
      diputuskan_oleh_akun_id = COALESCE(?, diputuskan_oleh_akun_id), alasan_keputusan_admin = COALESCE(?, alasan_keputusan_admin),
      pemutus_banding_superadmin_id = COALESCE(?, pemutus_banding_superadmin_id), keputusan_akhir_banding = COALESCE(?, keputusan_akhir_banding),
      waktu_ditolak_awal = COALESCE(?, waktu_ditolak_awal), waktu_selesai_komplain = ? WHERE id = ?',
      [$status, self::RESOLUTIONS[$choice], $party, $itemId, $amount, $appeal ? null : $actorId,
        $appeal ? null : $reason, $appeal ? $actorId : null, $appeal ? $reason : null,
        $status === 'DITOLAK' ? $now : null, $status === 'SELESAI' ? $now : null, $id]);
    return $status;
  }

  public function ticket(int $id): array
  {
    return $this->read('SELECT * FROM komplain WHERE pesanan_id = ? ' . self::LATEST_TICKET_ORDER, [$id]);
  }

  public static function statusLabel(?string $status, int $appealCount = 1): ?string
  {
    if ($status === 'DIESKALASI' && $appealCount === 0)
    {
      return 'Lewat Tenggat';
    }
    return self::STATUS_LABELS[$status] ?? null;
  }

  public static function requiresSuperAdmin(array $ticket): bool
  {
    $status = $ticket['status_komplain'] ?? null;
    return $status === 'DIESKALASI' || ($status === 'DIAJUKAN' && $ticket['waktu_respons_pertama'] === null
      && strtotime($ticket['batas_waktu_respons_awal'] . ' UTC') <= time());
  }

  public function display(array $ticket): ?array
  {
    if ($ticket === [])
    {
      return null;
    }
    $resolutions = ['KIRIM_PENGGANTI_TANPA_BIAYA' => 'Kirim pengganti tanpa biaya', 'REFUND_SEBAGIAN' => 'Refund sebagian',
      'REFUND_PENUH' => 'Refund penuh', 'DITOLAK_DENGAN_ALASAN' => 'Komplain ditolak'];
    $deadline = $this->appealDeadline($ticket);
    $query = $this->connection->prepare('SELECT id, urutan_foto FROM foto_komplain WHERE komplain_id = ? ORDER BY urutan_foto');
    $query->execute([$ticket['id']]);
    return ['number' => $ticket['nomor_tiket_komplain'],
      'status' => self::statusLabel($ticket['status_komplain'], (int) $ticket['jumlah_pengajuan_banding']),
      'category' => self::CATEGORIES[$ticket['kategori_komplain']], 'description' => $ticket['deskripsi_keluhan'],
      'decision' => $ticket['jenis_resolusi'] === null ? null
        : ($ticket['keputusan_akhir_banding'] ?: $ticket['alasan_keputusan_admin']),
      'resolution' => $resolutions[$ticket['jenis_resolusi']] ?? null,
      'deadline' => str_replace(' ', 'T', $ticket['batas_waktu_respons_awal']) . 'Z',
      'appealReason' => $ticket['alasan_banding_pelanggan'], 'appealDeadline' => $deadline ? gmdate(DATE_ATOM, $deadline) : null,
      'photos' => array_map(static fn (array $photo): array => ['id' => (string) $photo['id'], 'name' => 'Foto ' . $photo['urutan_foto']],
        $query->fetchAll(PDO::FETCH_ASSOC))];
  }

  public function appealDeadline(array $ticket): ?int
  {
    if (($ticket['status_komplain'] ?? null) !== 'DITOLAK' || (int) $ticket['jumlah_pengajuan_banding'] > 0
      || $ticket['waktu_ditolak_awal'] === null)
    {
      return null;
    }
    $hours = (int) (new SystemParameterStore($this->connection))->value('P-17')['hours'];
    return strtotime($ticket['waktu_ditolak_awal'] . ' UTC') + 3600 * $hours;
  }

  public function escalateOverdue(int $limit = 30): int
  {
    $limit = max(1, min($limit, 50));
    $query = $this->connection->query("SELECT pesanan_id FROM komplain JOIN pesanan ON pesanan.id = komplain.pesanan_id
      WHERE pesanan.status_pesanan = 'TERKIRIM' AND " . self::RESPONSE_OVERDUE
      . " ORDER BY batas_waktu_respons_awal, komplain.id LIMIT $limit");
    $escalated = 0;
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $id)
    {
      $escalated += (int) (new AuditLogService($this->connection))->run(function (PDO $db, callable $audit) use ($id): bool
      {
        $order = $this->order('id = ?', [$id], true);
        if ($order['status_pesanan'] !== 'TERKIRIM')
        {
          return false;
        }
        $ticket = $this->ticket((int) $id);
        if ($ticket === [])
        {
          return false;
        }
        $update = $db->prepare("UPDATE komplain SET status_komplain = 'DIESKALASI' WHERE id = ? AND " . self::RESPONSE_OVERDUE);
        $update->execute([$ticket['id']]);
        if ($update->rowCount() !== 1)
        {
          return false;
        }
        $this->touchOrder((int) $id);
        $audit(['actorType' => 'SISTEM', 'role' => 'SYSTEM', 'action' => 'ORDER_COMPLAINT_DEADLINE_ESCALATED',
          'objectType' => 'komplain', 'objectId' => (string) $ticket['id'], 'before' => ['status' => 'DIAJUKAN'],
          'after' => ['status' => 'DIESKALASI', 'assignedRole' => 'SUPERADMIN', 'orderId' => (int) $id],
          'reason' => 'Tenggat respons pertama terlewati dan komplain belum ditanggapi.']);
        return true;
      });
    }
    return $escalated;
  }

  public function settleDecisions(int $limit = 30): int
  {
    $limit = max(1, min($limit, 50));
    $hours = (int) (new SystemParameterStore($this->connection))->value('P-17')['hours'];
    $query = $this->connection->prepare("SELECT k.pesanan_id FROM komplain k JOIN pesanan o ON o.id = k.pesanan_id
      LEFT JOIN pengembalian_dana r ON r.id = (SELECT latest.id FROM pengembalian_dana latest
        WHERE latest.komplain_id = k.id ORDER BY latest.id DESC LIMIT 1)
      WHERE o.status_pesanan = 'TERKIRIM' AND ((k.status_komplain = 'DITOLAK' AND k.jumlah_pengajuan_banding = 0
        AND k.waktu_ditolak_awal <= TIMESTAMPADD(HOUR, ?, UTC_TIMESTAMP()))
        OR (k.status_komplain = 'DISETUJUI' AND k.jenis_resolusi IN ('REFUND_PENUH', 'REFUND_SEBAGIAN')
          AND r.status_refund IN ('BERHASIL', 'DITOLAK')))
      ORDER BY k.id LIMIT $limit");
    $query->execute([-$hours]);
    $changed = 0;
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $id)
    {
      $changed += (int) (new AuditLogService($this->connection))->run(function (PDO $db, callable $audit) use ($id): bool
      {
        $order = $this->order('id = ?', [$id], true);
        if ($order['status_pesanan'] !== 'TERKIRIM')
        {
          return false;
        }
        $ticket = $this->ticket((int) $id);
        $deadline = $this->appealDeadline($ticket);
        $status = $deadline !== null && $deadline <= time() ? 'SELESAI' : null;
        if (($ticket['status_komplain'] ?? null) === 'DISETUJUI'
          && in_array($ticket['jenis_resolusi'], ['REFUND_PENUH', 'REFUND_SEBAGIAN'], true))
        {
          $refund = $this->read('SELECT status_refund FROM pengembalian_dana WHERE komplain_id = ? ORDER BY id DESC LIMIT 1',
            [$ticket['id']]);
          $status = match ($refund['status_refund'] ?? null)
          {
            'BERHASIL' => 'SELESAI',
            'DITOLAK' => (int) $ticket['jumlah_pengajuan_banding'] > 0 ? 'DIESKALASI' : 'DALAM_TINJAUAN',
            default => null,
          };
        }
        if ($status === null)
        {
          return false;
        }
        $this->write('UPDATE komplain SET status_komplain = ?, waktu_selesai_komplain = ? WHERE id = ?',
          [$status, $status === 'SELESAI' ? gmdate('Y-m-d H:i:s') : null, $ticket['id']]);
        $this->touchOrder((int) $id);
        $audit(['actorType' => 'SISTEM', 'role' => 'SYSTEM', 'action' => 'ORDER_COMPLAINT_RECONCILED',
          'objectType' => 'komplain', 'objectId' => (string) $ticket['id'], 'before' => ['status' => $ticket['status_komplain']],
          'after' => ['status' => $status]]);
        return true;
      });
    }
    return $changed;
  }

  public function photo(int $photo, ?int $owner): string
  {
    $row = $this->read('SELECT f.kunci_penyimpanan_berkas FROM foto_komplain f JOIN komplain k ON k.id = f.komplain_id
      JOIN pesanan o ON o.id = k.pesanan_id WHERE f.id = ?'
      . ($owner === null ? '' : ' AND o.akun_pengguna_id = ?'), $owner === null ? [$photo] : [$photo, $owner]);
    if ($row === [])
    {
      throw new HttpException(404, 'IMAGE_NOT_FOUND', 'Foto bukti tidak ditemukan.');
    }
    return $this->storage()->bytes($row['kunci_penyimpanan_berkas']);
  }

  private function touchOrder(int $id): void
  {
    $this->write('UPDATE pesanan SET versi_kunci_optimis = versi_kunci_optimis + 1 WHERE id = ?', [$id]);
  }

  private function order(string $condition, array $parameters, bool $lock = false): array
  {
    return $this->read("SELECT * FROM pesanan WHERE $condition" . ($lock ? ' FOR UPDATE' : ''), $parameters)
      ?: throw new HttpException(404, 'ORDER_NOT_FOUND', 'Pesanan tidak ditemukan atau tidak dapat diakses.');
  }

  private function storage(): CatalogMediaStorage
  {
    return $this->evidence ?? throw new HttpException(503, 'MEDIA_UNAVAILABLE', 'Penyimpanan foto komplain belum tersedia.');
  }

  private function conflict(): never
  {
    throw new HttpException(409, 'ORDER_CONFLICT', 'Status atau tenggat komplain berubah. Muat ulang rincian pesanan.');
  }

  private function read(string $sql, array $values): array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->fetch(PDO::FETCH_ASSOC) ?: [];
  }

  private function write(string $sql, array $values): void
  {
    $this->connection->prepare($sql)->execute($values);
  }
}
