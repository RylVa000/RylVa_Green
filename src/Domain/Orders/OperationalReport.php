<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Stock\Services\MaterialInventoryRepository;
use RylvaGreen\Domain\Stock\Services\StockReservationService;
use RylvaGreen\Infrastructure\Database\TransactionManager;

final class OperationalReport
{
  private const ORDER_STATUS = [
    'MENUNGGU_PEMBAYARAN' => 'waiting', 'SIAP_DIPROSES' => 'ready', 'SEDANG_DISIAPKAN' => 'preparing',
    'DIKIRIM' => 'shipping', 'TERKIRIM' => 'delivered', 'SELESAI' => 'complete',
    'DIBATALKAN' => 'cancelled', 'PERLU_PENANGANAN' => 'attention',
  ];
  private const SHIPPING_STATUS = [
    'BELUM_DISERAHKAN' => 'pending', 'DALAM_PENGIRIMAN' => 'shipping', 'TERKENDALA' => 'issue',
    'TERKIRIM' => 'delivered', 'DIKEMBALIKAN' => 'returned',
  ];
  private const PRODUCTION_STATUS = [
    'MENUNGGU_JADWAL' => 'waiting', 'BAHAN_DISIAPKAN' => 'materials', 'SEDANG_DIRANGKAI' => 'assembling',
    'PEMERIKSAAN_KUALITAS' => 'quality', 'SELESAI_DIRANGKAI' => 'complete',
    'TERKENDALA_BAHAN' => 'issue', 'DIBATALKAN' => 'cancelled',
  ];

  public function __construct(private readonly PDO $connection)
  {
  }

  public function read(array $query, string $role): array
  {
    $now = DeliverySchedule::now();
    $start = $query['start'] ?? $now->modify('-6 days')->format('Y-m-d');
    $end = $query['end'] ?? $now->format('Y-m-d');
    if (!is_string($start) || !is_string($end) || !DeliverySchedule::validDate($start)
      || !DeliverySchedule::validDate($end) || $start > $end)
    {
      TaxonomyInput::fail('Pilih tanggal awal dan akhir laporan yang valid.');
    }
    $first = new DateTimeImmutable($start, $now->getTimezone());
    $last = new DateTimeImmutable($end, $now->getTimezone());
    $bounds = [$this->utc($first), $this->utc($last->modify('+1 day'))];

    return (new TransactionManager($this->connection))->run(function () use ($now, $start, $end, $bounds, $role): array
    {
      $locations = $this->rows('SELECT id, nama_lokasi AS name FROM lokasi_stok ORDER BY nama_lokasi, id');
      $summary = $this->rows("SELECT COALESCE(SUM(o.status_pesanan = 'PERLU_PENANGANAN'), 0) AS attention,
        COALESCE(SUM(s.status_pengiriman = 'TERKENDALA' AND o.status_pesanan NOT IN ('DIBATALKAN','SELESAI')), 0) AS issues
        FROM pesanan o " . $this->shipmentJoin())[0];
      $overdue = $this->rows("SELECT COUNT(*) AS total FROM produksi_buket_pesanan
        WHERE waktu_target_selesai < ? AND status_produksi_buket NOT IN ('SELESAI_DIRANGKAI','DIBATALKAN')", [$this->utc($now)])[0];
      return [
        'role' => $role, 'snapshot' => $now->format('Y-m-d'), 'updatedAt' => $now->format(DATE_ATOM),
        'start' => $start, 'end' => $end,
        'summary' => [...array_map('intval', $summary), 'productionOverdue' => (int) $overdue['total']],
        'locations' => array_map(static fn (array $row): array => ['id' => (string) $row['id'], 'name' => $row['name']], $locations),
        'orders' => $this->orders($start, $end, $bounds),
        'inventory' => [...$this->productInventory(), ...$this->materialInventory($now->format('Y-m-d'))],
        'movements' => $this->movements($bounds), 'production' => $this->production($bounds, $now),
      ];
    });
  }

  private function shipmentJoin(): string
  {
    return 'LEFT JOIN pengiriman s ON s.id = (SELECT latest.id FROM pengiriman latest WHERE latest.pesanan_id = o.id
      ORDER BY latest.nomor_urut_pengiriman DESC, latest.id DESC LIMIT 1)';
  }

  private function orders(string $start, string $end, array $bounds): array
  {
    $rows = $this->rows("SELECT o.id AS orderId, o.nomor_pesanan AS reference,
      DATE(DATE_ADD(o.dibuat_pada, INTERVAL 7 HOUR)) AS created, o.tanggal_pengiriman AS delivery,
      DATE(DATE_ADD(COALESCE(s.waktu_diserahkan_ke_kurir, s.waktu_terkirim), INTERVAL 7 HOUR)) AS handoff,
      sl.nama_tampil_slot AS slot, o.status_pesanan AS status, s.status_pengiriman AS shipping,
      COALESCE(s.nama_layanan_kurir, o.layanan_kurir_pilihan) AS courier, s.kode_kurir AS carrier,
      s.nomor_resi_atau_referensi AS tracking, s.alasan_kendala_pengiriman AS issue, s.keterangan_kendala AS issueDetail,
      i.id AS itemId, i.produk_id AS productId, i.sku_snapshot AS sku, i.nama_produk_snapshot AS product,
      i.nama_varian_snapshot AS variant, i.satuan_jual_snapshot AS unit, i.kuantitas AS quantity, k.nama_kategori AS category
      FROM pesanan o " . $this->shipmentJoin() . "
      LEFT JOIN slot_pengiriman sl ON sl.kode_slot = o.slot_pengiriman_kode
      LEFT JOIN item_pesanan i ON i.pesanan_id = o.id
      LEFT JOIN produk p ON p.id = i.produk_id LEFT JOIN kategori_produk k ON k.id = p.kategori_utama_id
      WHERE (o.dibuat_pada >= ? AND o.dibuat_pada < ?) OR o.tanggal_pengiriman BETWEEN ? AND ?
      OR (o.tanggal_pengiriman IS NULL AND COALESCE(s.waktu_diserahkan_ke_kurir, s.waktu_terkirim) >= ?
          AND COALESCE(s.waktu_diserahkan_ke_kurir, s.waktu_terkirim) < ?)
      ORDER BY o.dibuat_pada DESC, o.id DESC, i.id", [...$bounds, $start, $end, ...$bounds]);
    $orders = [];
    foreach ($rows as $row)
    {
      $id = $row['orderId'];
      if (!isset($orders[$id]))
      {
        $orders[$id] = [
          'id' => $row['reference'], 'created' => $row['created'], 'delivery' => $row['delivery'],
          'handoff' => $row['handoff'], 'shippingDate' => $row['delivery'] ?? $row['handoff'] ?? $row['created'],
          'slot' => $row['slot'] ?? '', 'status' => self::ORDER_STATUS[$row['status']],
          'shipping' => self::SHIPPING_STATUS[$row['shipping'] ?? 'BELUM_DISERAHKAN'],
          'courier' => ($row['courier'] ?: 'Belum ditentukan') . ($row['carrier'] === 'BITESHIP_TEST' ? ' · Biteship Sandbox' : ''),
          'tracking' => $row['tracking'], 'issue' => implode(' · ', array_filter([$this->label($row['issue']), $row['issueDetail']])), 'items' => [],
        ];
      }
      if ($row['itemId'] !== null)
      {
        $orders[$id]['items'][] = [
          'productId' => (string) $row['productId'], 'name' => $this->productName($row['product'], $row['variant']),
          'sku' => $row['sku'], 'category' => $row['category'] ?? 'Tanpa kategori',
          'unit' => strtolower($row['unit']), 'quantity' => (int) $row['quantity'],
        ];
      }
    }
    return array_values($orders);
  }

  private function productInventory(): array
  {
    $held = StockReservationService::heldSql();
    $rows = $this->rows("SELECT p.id AS entityId, p.nama_produk AS name, v.nama_varian AS variant,
      COALESCE(v.sku_varian, p.sku) AS code, COALESCE(v.satuan_jual_varian, p.satuan_jual) AS unit,
      COALESCE(b.balance, v.jumlah_stok_varian, p.jumlah_stok_jual) AS balance, COALESCE(b.held, 0) AS held,
      COALESCE(b.minimum, v.ambang_stok_rendah, p.ambang_stok_rendah) AS minimum, l.id AS locationId, l.nama_lokasi AS location
      FROM produk p LEFT JOIN varian_produk v ON p.memiliki_varian = 1 AND v.produk_id = p.id AND v.status_varian = 'AKTIF'
      LEFT JOIN (SELECT produk_id, varian_produk_id, lokasi_stok_id, SUM(balance) AS balance,
        SUM(held) AS held, MAX(minimum) AS minimum FROM (
        SELECT produk_id, varian_produk_id, lokasi_stok_id, jumlah_stok_saldo AS balance, 0 AS held, titik_pesan_ulang AS minimum FROM stok_varian_produk
        UNION ALL SELECT produk_id, varian_produk_id, lokasi_stok_id, 0, kuantitas_direservasi, NULL FROM reservasi_stok_pesanan WHERE $held
      ) entries GROUP BY produk_id, varian_produk_id, lokasi_stok_id) b ON b.produk_id = p.id AND b.varian_produk_id <=> v.id
      LEFT JOIN lokasi_stok l ON l.id = b.lokasi_stok_id
      WHERE p.status_produk = 'AKTIF' AND p.jenis_produk <> 'BUKET_KUSTOM' AND (p.memiliki_varian = 0 OR v.id IS NOT NULL)
      ORDER BY p.nama_produk, code, l.nama_lokasi");
    return array_map(fn (array $row): array => $this->inventoryRow($row, 'produk'), $rows);
  }

  private function materialInventory(string $today): array
  {
    $rows = $this->rows("SELECT b.id AS entityId, b.nama_bahan AS name, NULL AS variant, b.kode_bahan AS code, b.satuan_bahan AS unit,
      COALESCE(s.jumlah_stok_saldo, b.jumlah_stok_bahan) AS balance, COALESCE(s.jumlah_stok_dialokasikan, 0) AS held,
      b.ambang_stok_rendah AS minimum, COALESCE(x.expiredFree, 0) AS expiredFree, l.id AS locationId, l.nama_lokasi AS location
      FROM bahan_produksi b LEFT JOIN stok_bahan_produksi s ON s.bahan_produksi_id = b.id
      LEFT JOIN (SELECT bahan_produksi_id, lokasi_stok_id, SUM(GREATEST(saldo - dialokasikan, 0)) AS expiredFree
        FROM batch_bahan_produksi WHERE tanggal_kedaluwarsa < ? GROUP BY bahan_produksi_id, lokasi_stok_id) x
      ON x.bahan_produksi_id = b.id AND x.lokasi_stok_id = s.lokasi_stok_id
      LEFT JOIN lokasi_stok l ON l.id = s.lokasi_stok_id WHERE b.status_aktif = 'AKTIF' ORDER BY b.nama_bahan, l.nama_lokasi", [$today]);
    return array_map(fn (array $row): array => $this->inventoryRow($row, 'bahan'), $rows);
  }

  private function inventoryRow(array $row, string $type): array
  {
    $expired = (float) ($row['expiredFree'] ?? 0);
    $balance = (float) $row['balance'];
    $held = (float) $row['held'];
    return [
      'type' => $type, 'entityId' => (string) $row['entityId'], 'name' => $this->productName($row['name'], $row['variant']),
      'code' => $row['code'], 'unit' => $this->unit($row['unit'], $type), 'locationId' => (string) ($row['locationId'] ?? ''),
      'location' => $row['location'] ?? 'Tanpa lokasi tercatat', 'balance' => $balance, 'held' => $held,
      'expired' => $expired, 'available' => round(max(0, $balance - $held - $expired), 2), 'minimum' => (float) $row['minimum'],
    ];
  }

  private function movements(array $bounds): array
  {
    $rows = $this->rows("SELECT 'produk' AS type, r.id, p.id AS entityId, p.nama_produk AS name, v.nama_varian AS variant,
      COALESCE(v.sku_varian, p.sku) AS code, COALESCE(v.satuan_jual_varian, p.satuan_jual) AS unit,
      l.id AS locationId, l.nama_lokasi AS location, r.jenis_mutasi_stok AS action, r.perubahan_kuantitas AS amount,
      r.jenis_referensi AS referenceType, r.referensi_id AS referenceId, o.nomor_pesanan AS documentReference, r.dibuat_pada AS occurred
      FROM riwayat_perubahan_stok_produk r JOIN produk p ON p.id = r.produk_id LEFT JOIN varian_produk v ON v.id = r.varian_produk_id
      JOIN lokasi_stok l ON l.id = r.lokasi_stok_id LEFT JOIN pesanan o ON r.jenis_referensi = 'PESANAN' AND o.id = r.referensi_id
      WHERE r.dibuat_pada >= ? AND r.dibuat_pada < ?
      UNION ALL SELECT 'bahan', r.id, b.id, b.nama_bahan, NULL, b.kode_bahan, b.satuan_bahan, l.id, l.nama_lokasi,
      r.jenis_mutasi_bahan, r.perubahan_kuantitas, r.jenis_referensi, r.referensi_id, NULLIF(d.referensi_dokumen, ''), r.dibuat_pada
      FROM riwayat_perubahan_stok_bahan r JOIN bahan_produksi b ON b.id = r.bahan_produksi_id JOIN lokasi_stok l ON l.id = r.lokasi_stok_id
      LEFT JOIN detail_mutasi_bahan d ON d.riwayat_id = r.id WHERE r.dibuat_pada >= ? AND r.dibuat_pada < ?
      ORDER BY occurred DESC, type, id DESC", [...$bounds, ...$bounds]);
    return array_map(fn (array $row): array => [
      'id' => (string) $row['id'], 'type' => $row['type'], 'entityId' => (string) $row['entityId'],
      'name' => $this->productName($row['name'], $row['variant']), 'code' => $row['code'], 'unit' => $this->unit($row['unit'], $row['type']),
      'locationId' => (string) $row['locationId'], 'location' => $row['location'], 'action' => $this->label($row['action']),
      'amount' => (float) $row['amount'], 'date' => substr($this->wib($row['occurred']), 0, 10), 'at' => $this->wib($row['occurred']),
      'reference' => $row['documentReference'] ?? ($this->label($row['referenceType']) . ($row['referenceId'] ? ' #' . $row['referenceId'] : '')),
    ], $rows);
  }

  private function production(array $bounds, DateTimeImmutable $now): array
  {
    $rows = $this->rows("SELECT j.id, j.nomor_instruksi_kerja AS code, o.nomor_pesanan AS orderNo,
      i.nama_produk_snapshot AS name, i.nama_varian_snapshot AS variant, i.kuantitas AS quantity,
      l.id AS locationId, l.nama_lokasi AS location, j.status_produksi_buket AS status,
      j.dibuat_pada AS created, j.waktu_target_selesai AS target, j.waktu_selesai_rangkai AS completed
      FROM produksi_buket_pesanan j JOIN pesanan o ON o.id = j.pesanan_id JOIN item_pesanan i ON i.id = j.item_pesanan_id
      JOIN lokasi_stok l ON l.id = j.lokasi_stok_id WHERE COALESCE(j.waktu_target_selesai, j.dibuat_pada) >= ?
      AND COALESCE(j.waktu_target_selesai, j.dibuat_pada) < ? ORDER BY j.waktu_target_selesai, j.id", $bounds);
    return array_map(fn (array $row): array => [
      'id' => (string) $row['id'], 'code' => $row['code'], 'orderNo' => $row['orderNo'],
      'name' => $this->productName($row['name'], $row['variant']), 'quantity' => (int) $row['quantity'],
      'locationId' => (string) $row['locationId'], 'location' => $row['location'], 'status' => self::PRODUCTION_STATUS[$row['status']],
      'created' => $this->wib($row['created']), 'target' => $this->wib($row['target']), 'completed' => $this->wib($row['completed']),
      'date' => $this->wib($row['target'] ?? $row['created']), 'overdue' => $row['target'] !== null
        && $row['target'] < $this->utc($now) && !in_array($row['status'], ['SELESAI_DIRANGKAI', 'DIBATALKAN'], true),
    ], $rows);
  }

  private function productName(string $name, ?string $variant): string
  {
    return $variant && $variant !== $name ? $name . ' · ' . $variant : $name;
  }

  private function label(?string $value): string
  {
    return $value === null ? '' : ucfirst(strtolower(str_replace('_', ' ', $value)));
  }

  private function unit(string $unit, string $type): string
  {
    return $type === 'bahan' ? (array_search($unit, MaterialInventoryRepository::UNITS, true) ?: strtolower($unit)) : strtolower($unit);
  }

  private function utc(DateTimeImmutable $date): string
  {
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
  }

  private function wib(?string $value): ?string
  {
    return $value === null ? null : (new DateTimeImmutable($value, new DateTimeZone('UTC')))
      ->setTimezone(new DateTimeZone('Asia/Jakarta'))->format(DATE_ATOM);
  }

  private function rows(string $sql, array $values = []): array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }
}
