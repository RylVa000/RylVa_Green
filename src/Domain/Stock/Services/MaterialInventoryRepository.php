<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Stock\Services;

use PDO;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Http\HttpException;

final class MaterialInventoryRepository
{
  public const GROUPS = ['flowers' => 'BUNGA_UTAMA', 'filler' => 'BUNGA_PENDAMPING_FILLER', 'foliage' => 'DAUN_HIAS_FOLIAGE',
    'wrapping' => 'KERTAS_PEMBUNGKUS', 'ribbon' => 'PITA_DAN_TALI', 'foam' => 'MEDIA_RANGKAI_FOAM',
    'cards' => 'KARTU_DAN_AKSESORI', 'accessories' => 'KARTU_DAN_AKSESORI'];
  public const UNITS = ['batang' => 'TANGKAI', 'ikat' => 'IKAT', 'lembar' => 'LEMBAR', 'meter' => 'METER', 'pcs' => 'PCS', 'balok' => 'BLOK', 'set' => 'SET'];
  public const PACKAGING = ['flowers' => ['ikat'], 'filler' => ['ikat'], 'foliage' => ['ikat'], 'wrapping' => ['pak', 'rol'],
    'ribbon' => ['rol'], 'foam' => ['pak', 'dus'], 'cards' => ['pak'], 'accessories' => ['pak', 'dus']];

  public function __construct(private readonly PDO $connection)
  {
  }

  public function rows(string $sql, array $params = []): array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }

  public static function minor(mixed $value): int
  {
    if ((!is_string($value) && !is_int($value) && !is_float($value))
      || !preg_match('/^-?\d{1,10}(?:\.\d{1,2})?$/D', (string) $value))
    {
      TaxonomyInput::fail('Jumlah harus angka dengan maksimal dua desimal.');
    }
    $negative = str_starts_with((string) $value, '-');
    $parts = explode('.', ltrim((string) $value, '-'));
    $units = (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
    return $negative ? -$units : $units;
  }

  public static function decimal(int $minor): string
  {
    return ($minor < 0 ? '-' : '') . intdiv(abs($minor), 100) . '.' . str_pad((string) (abs($minor) % 100), 2, '0', STR_PAD_LEFT);
  }

  public static function today(): string
  {
    return (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
  }

  public function availability(): array
  {
    return $this->rows("SELECT b.id, b.kode_bahan AS code, b.nama_bahan AS name, b.satuan_bahan AS unit, b.ambang_stok_rendah AS minimum,
      COALESCE(SUM(GREATEST(0, s.jumlah_stok_saldo - s.jumlah_stok_dialokasikan - COALESCE(x.expiredFree, 0))), 0) AS available,
      COALESCE(SUM(x.expiredPhysical), 0) AS expired
      FROM bahan_produksi b LEFT JOIN stok_bahan_produksi s ON s.bahan_produksi_id = b.id
      LEFT JOIN (SELECT bahan_produksi_id, lokasi_stok_id, SUM(GREATEST(saldo - dialokasikan, 0)) AS expiredFree,
        SUM(saldo) AS expiredPhysical FROM batch_bahan_produksi WHERE tanggal_kedaluwarsa < ? GROUP BY bahan_produksi_id, lokasi_stok_id) x
        ON x.bahan_produksi_id = s.bahan_produksi_id AND x.lokasi_stok_id = s.lokasi_stok_id
      WHERE b.status_aktif = 'AKTIF' GROUP BY b.id, b.kode_bahan, b.nama_bahan, b.satuan_bahan, b.ambang_stok_rendah ORDER BY b.id", [self::today()]);
  }

  public function material(int $id, bool $lock = false): array
  {
    $row = $this->rows('SELECT b.*, p.kelompok_ui, p.lacak_batch, p.kemasan_json, p.petunjuk_penyimpanan, p.catatan_bahan
      FROM bahan_produksi b LEFT JOIN profil_bahan_produksi p ON p.bahan_produksi_id = b.id WHERE b.id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id])[0] ?? null;
    if ($row === null)
    {
      throw new HttpException(404, 'MATERIAL_NOT_FOUND', 'Bahan tidak ditemukan. Muat ulang daftar.');
    }
    return $row;
  }

  public function referenced(int $id): bool
  {
    $row = $this->rows("SELECT (
      EXISTS (SELECT 1 FROM riwayat_perubahan_stok_bahan WHERE bahan_produksi_id = ?)
      OR EXISTS (SELECT 1 FROM stok_bahan_produksi WHERE bahan_produksi_id = ?)
      OR EXISTS (SELECT 1 FROM detail_resep_buket WHERE bahan_produksi_id = ?)
      OR EXISTS (SELECT 1 FROM kebutuhan_bahan_opsi_buket WHERE bahan_produksi_id = ?)
      OR EXISTS (SELECT 1 FROM bahan_konfigurasi_buket WHERE bahan_produksi_id = ?)
      OR EXISTS (SELECT 1 FROM kebutuhan_bahan_buket_pesanan WHERE bahan_produksi_id = ?)
      OR EXISTS (SELECT 1 FROM persetujuan_operasi_sensitif WHERE jenis_operasi = 'PENYESUAIAN_STOK_DI_ATAS_P23'
        AND jenis_objek_target = 'bahan_produksi' AND id_objek_target = ?)) AS used", array_fill(0, 7, $id))[0];
    return (bool) $row['used'];
  }

  public function version(array $row): string
  {
    return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
  }

  public function project(array $row): array
  {
    $category = $row['kelompok_ui'] ?: array_search($row['kelompok_bahan'], self::GROUPS, true);
    return ['id' => (string) $row['id'], 'name' => $row['nama_bahan'], 'code' => $row['kode_bahan'], 'category' => $category,
      'unit' => array_search($row['satuan_bahan'], self::UNITS, true), 'minimum' => (float) $row['ambang_stok_rendah'],
      'cost' => (int) $row['biaya_pokok_satuan_rupiah'], 'durability' => $row['jenis_ketahanan_bahan'], 'shelfLife' => $row['masa_simpan_hari'] === null ? '' : (int) $row['masa_simpan_hari'],
      'active' => $row['status_aktif'] === 'AKTIF', 'batchTracked' => (bool) $row['lacak_batch'],
      'storage' => $row['petunjuk_penyimpanan'] ?? '', 'notes' => $row['catatan_bahan'] ?? '',
      'packaging' => json_decode($row['kemasan_json'] ?? '[]', true, 16, JSON_THROW_ON_ERROR), 'version' => $this->version($row),
      'referenced' => $this->referenced((int) $row['id']), 'batches' => [], 'balances' => []];
  }

  public function snapshot(array $actor): array
  {
    $materials = [];
    foreach ($this->rows('SELECT b.*, p.kelompok_ui, p.lacak_batch, p.kemasan_json, p.petunjuk_penyimpanan, p.catatan_bahan
      FROM bahan_produksi b LEFT JOIN profil_bahan_produksi p ON p.bahan_produksi_id = b.id ORDER BY b.nama_bahan, b.id') as $row)
    {
      $materials[$row['id']] = $this->project($row);
      $materials[$row['id']]['summary'] = self::minor($row['jumlah_stok_bahan']);
    }
    $today = self::today();
    foreach ($this->rows('SELECT * FROM stok_bahan_produksi') as $row)
    {
      $balance = self::minor($row['jumlah_stok_saldo']);
      $allocated = self::minor($row['jumlah_stok_dialokasikan']);
      $materials[$row['bahan_produksi_id']]['balances'][$row['lokasi_stok_id']] = ['balance' => $balance, 'allocated' => $allocated,
        'expired' => 0, 'available' => max(0, $balance - $allocated), 'removable' => max(0, $balance - $allocated), 'batches' => []];
    }
    foreach ($this->rows('SELECT * FROM batch_bahan_produksi ORDER BY tanggal_kedaluwarsa, id') as $row)
    {
      $material = &$materials[$row['bahan_produksi_id']];
      $code = $row['nomor_batch'];
      $material['batches'][$code] = ['id' => $code, 'received' => $row['tanggal_terima'], 'expires' => $row['tanggal_kedaluwarsa']];
      $balance = self::minor($row['saldo']);
      $allocated = self::minor($row['dialokasikan']);
      $expired = $row['tanggal_kedaluwarsa'] < $today ? $balance : 0;
      $available = $expired > 0 ? 0 : max(0, $balance - $allocated);
      $stock = &$material['balances'][$row['lokasi_stok_id']];
      $stock['batches'][$code] = ['balance' => $balance, 'allocated' => $allocated, 'expired' => $expired,
        'available' => $available, 'removable' => max(0, $balance - $allocated)];
      $stock['expired'] = ($stock['expired'] ?? 0) + $expired;
      $stock['available'] = max(0, ($stock['available'] ?? 0) - max(0, $expired - $allocated));
      unset($stock, $material);
    }
    foreach ($materials as &$material)
    {
      $material['batches'] = array_values($material['batches']);
      $material['inconsistent'] = array_sum(array_column($material['balances'], 'balance')) !== $material['summary'];
      unset($material['summary']);
    }
    unset($material);
    $jobs = $this->rows("SELECT j.id, j.nomor_instruksi_kerja AS code, i.nama_produk_snapshot AS name, o.nomor_pesanan AS orderNo,
      j.lokasi_stok_id AS locationId, j.status_produksi_buket AS status, o.status_pesanan AS orderStatus FROM produksi_buket_pesanan j
      JOIN pesanan o ON o.id = j.pesanan_id JOIN item_pesanan i ON i.id = j.item_pesanan_id ORDER BY j.id DESC");
    $jobRows = array_map(static fn (array $row): array => ['id' => (string) $row['id'], 'name' => $row['name'], 'order' => $row['orderNo'],
      'code' => $row['code'], 'locationId' => (string) $row['locationId'], 'active' => !in_array($row['status'], ['SELESAI_DIRANGKAI', 'DIBATALKAN'], true)
        && in_array($row['orderStatus'], ['SIAP_DIPROSES', 'SEDANG_DISIAPKAN', 'PERLU_PENANGANAN'], true)], $jobs);
    $allocations = array_map(static fn (array $row): array => ['id' => (string) $row['id'], 'materialId' => (string) $row['bahan_produksi_id'],
      'locationId' => (string) $row['lokasi_stok_id'], 'batchId' => $row['batch'] ?? '', 'jobId' => (string) $row['produksi_buket_pesanan_id'],
      'units' => self::minor($row['jumlah']), 'consumed' => self::minor($row['terpakai']), 'released' => self::minor($row['dilepas']),
      'actor' => $row['actor'], 'at' => self::iso($row['dibuat_pada'])], $this->rows('SELECT a.*, b.nomor_batch AS batch, u.nama_lengkap AS actor
        FROM alokasi_bahan_produksi a LEFT JOIN batch_bahan_produksi b ON b.id = a.batch_bahan_id JOIN akun_pengguna u ON u.id = a.pengaju_akun_id ORDER BY a.id'));
    $typeMap = ['PENERIMAAN_BAHAN' => 'receipt', 'ALOKASI_PRODUKSI_BUKET' => 'allocate', 'PEMAKAIAN_PRODUKSI_BUKET' => 'consume',
      'PEMBATALAN_ALOKASI_BUKET' => 'release', 'BAHAN_LAYU_RUSAK_BUANG' => 'damage', 'PENYESUAIAN_OPNAME_BAHAN' => 'adjustment', 'KONVERSI_DARI_BARANG_DAGANGAN' => 'conversion'];
    $ledger = array_map(static fn (array $row): array => ['id' => (string) $row['id'], 'materialId' => (string) $row['bahan_produksi_id'],
      'locationId' => (string) $row['lokasi_stok_id'], 'batchId' => $row['batch'] ?? '', 'units' => self::minor($row['perubahan_kuantitas']),
      'type' => $row['jenis_ui'] ?? $typeMap[$row['jenis_mutasi_bahan']], 'reference' => $row['referensi_dokumen'] ?? $row['jenis_referensi'],
      'reason' => $row['alasan_mutasi'], 'actor' => $row['actor'] ?? 'Sistem', 'at' => self::iso($row['dibuat_pada'])], $this->rows('SELECT r.*, d.jenis_ui, d.referensi_dokumen, b.nomor_batch AS batch, a.nama_lengkap AS actor
        FROM riwayat_perubahan_stok_bahan r LEFT JOIN detail_mutasi_bahan d ON d.riwayat_id = r.id
        LEFT JOIN batch_bahan_produksi b ON b.id = d.batch_bahan_id LEFT JOIN akun_pengguna a ON a.id = r.pelaku_akun_id ORDER BY r.id'));
    $approvals = [];
    foreach ($this->rows("SELECT s.*, a.nama_lengkap AS actor, c.nama_lengkap AS checker FROM persetujuan_operasi_sensitif s
      JOIN akun_pengguna a ON a.id = s.pengaju_akun_id LEFT JOIN akun_pengguna c ON c.id = s.penyetuju_kedua_akun_id
      WHERE s.jenis_operasi = 'PENYESUAIAN_STOK_DI_ATAS_P23' AND s.jenis_objek_target = 'bahan_produksi' ORDER BY s.id") as $row)
    {
      $payload = json_decode($row['usulan_perubahan_json'], true, 32, JSON_THROW_ON_ERROR);
      if (!isset($materials[$row['id_objek_target']]))
      {
        continue;
      }
      $approvals[] = ['id' => (string) $row['id'], 'materialId' => (string) $row['id_objek_target'], 'locationId' => (string) $payload['locationId'],
        'batchId' => $payload['batch'], 'units' => $payload['quantity'], 'reference' => $payload['reference'], 'reason' => $row['alasan_tertulis_pengajuan'],
        'actor' => $row['actor'], 'checker' => $row['checker'], 'decisionReason' => $row['catatan_penyetuju_kedua'],
        'status' => match ($row['status_persetujuan']) { 'MENUNGGU_PERSETUJUAN_KEDUA' => 'pending', 'DISETUJUI_DAN_DIEKSEKUSI' => 'approved', default => 'rejected' },
        'canDecide' => $actor['peran'] === 'SUPERADMIN' && (int) $row['pengaju_akun_id'] !== (int) $actor['id'], 'at' => self::iso($row['dibuat_pada'])];
    }
    $actions = ['MATERIAL_CREATED' => 'Bahan dibuat', 'MATERIAL_UPDATED' => 'Informasi bahan diubah', 'MATERIAL_STATUS_CHANGED' => 'Status bahan diubah',
      'MATERIAL_DELETED' => 'Bahan dihapus', 'MATERIAL_ADJUSTMENT_REQUESTED' => 'Penyesuaian diajukan', 'MATERIAL_ADJUSTMENT_DECIDED' => 'Keputusan penyesuaian',
      'MATERIAL_STOCK_RECORDED' => 'Mutasi persediaan dicatat'];
    $history = array_map(static fn (array $row): array => ['materialId' => (string) $row['id_objek'], 'action' => $actions[$row['kode_tindakan']] ?? $row['kode_tindakan'],
      'reason' => $row['alasan_tindakan'] ?? '', 'actor' => $row['actor'] ?? 'Sistem', 'at' => self::iso($row['waktu_kejadian'])],
      $this->rows("SELECT l.id_objek, l.kode_tindakan, l.alasan_tindakan, l.waktu_kejadian, a.nama_lengkap AS actor FROM vw_log_audit l
        LEFT JOIN akun_pengguna a ON a.id = l.pelaku_akun_id WHERE l.jenis_objek = 'bahan_produksi' AND l.hasil_tindakan = 'BERHASIL' ORDER BY l.id"));
    $locations = $this->rows("SELECT id, nama_lokasi AS name, status_aktif AS status FROM lokasi_stok ORDER BY status_lokasi_default_jual DESC, id");
    if (!$locations && $actor['peran'] === 'SUPERADMIN')
    {
      $locations[] = ['id' => 'initial', 'name' => 'Gudang Pusat', 'status' => 'AKTIF'];
    }
    return ['materials' => array_values($materials), 'locations' => $locations, 'jobs' => $jobRows, 'allocations' => $allocations,
      'ledger' => $ledger, 'approvals' => $approvals, 'history' => $history, 'today' => $today,
      'adjustmentLimit' => (int) (new SystemParameterStore($this->connection))->value('P-23')['units']];
  }

  private static function iso(string $value): string
  {
    return str_replace(' ', 'T', $value) . 'Z';
  }
}
