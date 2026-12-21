<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Domain\Payments\Services\PaymentReviewQueue;

final class OperationalDashboard
{
  public function __construct(private readonly PDO $connection, private readonly string $role, private readonly int $actor)
  {
  }

  public function read(array $query, bool $summaryOnly = false): array
  {
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Jakarta'));
    $counts = $this->rows("SELECT
      COALESCE(SUM(status_pesanan = 'SIAP_DIPROSES'), 0) AS ready,
      COALESCE(SUM(status_pesanan IN ('SIAP_DIPROSES','SEDANG_DISIAPKAN') AND tanggal_pengiriman = ?), 0) AS dueToday,
      COALESCE(SUM(status_pesanan = 'PERLU_PENANGANAN'), 0) AS attention
      FROM pesanan", [$today->format('Y-m-d')])[0];
    $complaints = $this->rows("SELECT COUNT(*) AS total FROM komplain WHERE status_komplain <> 'SELESAI'")[0];
    $unread = $this->rows('SELECT COUNT(*) AS total FROM notifikasi WHERE akun_pengguna_id = ? AND status_sudah_dibaca = 0', [$this->actor])[0];
    $stocks = $this->rows('SELECT COUNT(*) AS total FROM vw_stok_tersedia_checkout
      WHERE stok_tersedia_untuk_checkout <= ambang_stok_rendah')[0];
    $payments = new PaymentReviewQueue($this->connection);
    $review = $payments->outstanding();
    $summary = [...array_map('intval', $counts), 'complaints' => (int) $complaints['total'],
      'unread' => (int) $unread['total'], 'lowStock' => (int) $stocks['total'], 'paymentReview' => (int) $review['count']];
    if ($summaryOnly)
    {
      return ['summary' => $summary];
    }

    $tab = $query['tab'] ?? 'all';
    if (!in_array($tab, ['all', 'ready', 'preparing', 'shipping'], true))
    {
      $tab = 'all';
    }
    $orders = (new OrderReader($this->connection, staffRole: $this->role))->staffPage([
      'tab' => $tab, 'q' => $query['q'] ?? '', 'page' => $query['page'] ?? '1',
    ], true);
    $tasks = $this->tasks();
    $materialRows = (new \RylvaGreen\Domain\Stock\Services\MaterialInventoryRepository($this->connection))->availability();
    $material = ['total' => count($materialRows),
      'available' => count(array_filter($materialRows, static fn (array $row): bool => (float) $row['available'] > 0)),
      'lowCount' => count(array_filter($materialRows, static fn (array $row): bool => (float) $row['available'] <= (float) $row['minimum']))];
    $groups = $this->rows('SELECT jenis_produk AS kind, COUNT(*) AS total,
      SUM(stok_tersedia_untuk_checkout > 0) AS available,
      SUM(stok_tersedia_untuk_checkout <= ambang_stok_rendah) AS low FROM vw_stok_tersedia_checkout GROUP BY jenis_produk ORDER BY jenis_produk');
    $restock = $this->rows('SELECT produk_id AS productId, sku_aktif AS sku, nama_produk AS name, nama_varian AS variant,
      satuan_jual AS unit, jenis_produk AS kind, stok_tersedia_untuk_checkout AS available, ambang_stok_rendah AS threshold
      FROM vw_stok_tersedia_checkout WHERE stok_tersedia_untuk_checkout <= ambang_stok_rendah
      ORDER BY stok_tersedia_untuk_checkout, sku_aktif LIMIT 8');
    $paymentPage = $payments->page('', 1);
    $paymentItems = array_map(static fn (array $item): array => ['id' => $item['orderNo'], 'case' => $item['case'],
      'status' => $item['status'], 'orderStatus' => $item['orderStatus']], array_slice($paymentPage['items'], 0, 5));
    return ['summary' => $summary, 'date' => $today->format('Y-m-d'), 'serverNow' => gmdate(DATE_ATOM),
      'orders' => $orders, 'tasks' => $tasks, 'paymentItems' => $paymentItems,
      'stockGroups' => $groups, 'material' => array_map('intval', $material), 'restock' => $restock];
  }

  private function tasks(): array
  {
    $rows = $this->rows("SELECT cases.*, COUNT(*) OVER () AS total,
      SUM(CASE WHEN deadline <= UTC_TIMESTAMP() THEN 1 ELSE 0 END) OVER () AS overdue
      FROM (
        SELECT o.nomor_pesanan AS orderNo, CONCAT('Penanganan ', COALESCE(o.kode_perlu_penanganan, '')) AS title,
          'case' AS kind, o.batas_waktu_tindakan_awal_ph AS deadline, '' AS code
        FROM pesanan o WHERE o.status_pesanan = 'PERLU_PENANGANAN'
        UNION ALL SELECT o.nomor_pesanan, 'Permintaan pembatalan', 'cancel', c.batas_waktu_keputusan, ''
        FROM permintaan_pembatalan c JOIN pesanan o ON o.id = c.pesanan_id WHERE c.status_permintaan = 'DIAJUKAN'
        UNION ALL SELECT o.nomor_pesanan, CASE r.status_refund WHEN 'DIAJUKAN' THEN 'Refund menunggu keputusan'
          WHEN 'GAGAL' THEN 'Refund gagal' ELSE 'Refund dalam proses' END, 'refund', r.batas_waktu_target_selesai, r.nomor_referensi_refund
        FROM pengembalian_dana r JOIN pesanan o ON o.id = r.pesanan_id WHERE r.status_refund IN ('DIAJUKAN','DISETUJUI','DIPROSES','GAGAL')
        UNION ALL SELECT o.nomor_pesanan, CASE WHEN k.status_komplain = 'DIESKALASI' AND k.jumlah_pengajuan_banding = 0
          THEN 'Komplain lewat tenggat' WHEN k.status_komplain = 'DIESKALASI' THEN 'Banding komplain'
          WHEN k.status_komplain = 'DALAM_TINJAUAN' THEN 'Komplain dalam tinjauan'
          WHEN k.status_komplain = 'DISETUJUI' THEN 'Tindak lanjut komplain' ELSE 'Komplain baru' END,
          'complaint', CASE WHEN k.waktu_respons_pertama IS NULL AND k.status_komplain IN ('DIAJUKAN','DIESKALASI')
            THEN k.batas_waktu_respons_awal ELSE NULL END, k.nomor_tiket_komplain
        FROM komplain k JOIN pesanan o ON o.id = k.pesanan_id WHERE k.status_komplain IN ('DIAJUKAN','DALAM_TINJAUAN','DIESKALASI','DISETUJUI')
        UNION ALL SELECT o.nomor_pesanan, 'Pengiriman terkendala', 'shipping', NULL, ''
        FROM pesanan o JOIN pengiriman s ON s.id = (SELECT latest.id FROM pengiriman latest WHERE latest.pesanan_id = o.id
          ORDER BY latest.nomor_urut_pengiriman DESC, latest.id DESC LIMIT 1)
        WHERE o.status_pesanan NOT IN ('DIBATALKAN','SELESAI') AND s.status_pengiriman IN ('TERKENDALA','DIKEMBALIKAN')
      ) cases ORDER BY deadline IS NULL, deadline, orderNo, kind LIMIT 8");
    return ['total' => (int) ($rows[0]['total'] ?? 0), 'overdue' => (int) ($rows[0]['overdue'] ?? 0),
      'items' => array_map(static fn (array $row): array => ['orderNo' => $row['orderNo'], 'title' => str_replace('_', '-', $row['title']),
        'kind' => $row['kind'], 'code' => $row['code'],
        'deadline' => $row['deadline'] === null ? null : str_replace(' ', 'T', $row['deadline']) . 'Z'], $rows)];
  }

  private function rows(string $sql, array $values = []): array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }
}
