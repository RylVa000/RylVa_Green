<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Payments\Services;

use PDO;
use RylvaGreen\Http\HttpException;

final class PaymentReviewQueue
{
  private const FROM = " FROM percobaan_pembayaran_pesanan p JOIN pesanan o ON o.id = p.pesanan_id
    WHERE p.nama_penyedia_gateway <> 'COD_INTERNAL' AND (
      p.status_percobaan = 'PERLU_DITINJAU'
      OR (o.status_pesanan = 'PERLU_PENANGANAN' AND o.kode_perlu_penanganan IN ('PH_01', 'PH_02', 'PH_03'))
      OR (o.status_pesanan = 'MENUNGGU_PEMBAYARAN' AND p.status_percobaan = 'MENUNGGU'
        AND o.waktu_batas_pembayaran <= UTC_TIMESTAMP()))";
  private const FIELDS = 'SELECT p.id, p.id_transaksi_gateway, p.status_percobaan, p.nama_penyedia_gateway, p.metode_pembayaran,
    p.nominal_tagihan_rupiah, p.nominal_dibayar_terverifikasi_rupiah, p.mata_uang, o.nomor_pesanan,
    o.status_pesanan, o.kode_perlu_penanganan, p.diperbarui_pada';

  public function __construct(private readonly PDO $connection)
  {
  }

  public function page(string $search, int $page): array
  {
    $filter = $search === '' ? '' : ' AND (LOCATE(?, o.nomor_pesanan) > 0 OR LOCATE(?, p.id_transaksi_gateway) > 0)';
    $values = $search === '' ? [] : [$search, $search];
    $total = (int) $this->read('SELECT COUNT(*) AS total' . self::FROM . $filter, $values)[0]['total'];
    $pages = max(1, (int) ceil($total / 20));
    $page = max(1, min($page, $pages));
    $offset = ($page - 1) * 20;
    $rows = $this->read(self::FIELDS . self::FROM . $filter . " ORDER BY p.diperbarui_pada DESC, p.id DESC LIMIT 20 OFFSET $offset", $values);
    return ['items' => array_map($this->view(...), $rows), 'total' => $total, 'page' => $page, 'pages' => $pages];
  }

  public function detail(int $id): array
  {
    $row = $this->read(self::FIELDS . self::FROM . ' AND p.id = ?', [$id])[0] ?? null;
    if ($row === null)
    {
      throw new HttpException(404, 'PAYMENT_REVIEW_NOT_FOUND', 'Pembayaran ini tidak ada dalam antrean pemeriksaan.');
    }
    $activity = $this->read('SELECT jenis_peristiwa, hasil_pemrosesan, waktu_selesai_diproses FROM peristiwa_pembayaran
      WHERE percobaan_pembayaran_pesanan_id = ? ORDER BY id DESC LIMIT 15', [$id]);
    $checks = $this->read("SELECT waktu_kejadian, alasan_tindakan AS alasan, hasil_tindakan AS hasil FROM vw_log_audit
      WHERE jenis_objek = 'percobaan_pembayaran' AND id_objek = ? AND kode_tindakan = 'PAYMENT_REVIEW_CHECK'
      ORDER BY id DESC LIMIT 15", [(string) $id]);
    return [...$this->view($row), 'activity' => $activity, 'checks' => $checks];
  }

  public function outstanding(): array
  {
    $rows = $this->read("SELECT COUNT(*) AS count, COALESCE(SUM(ABS(CAST(p.nominal_tagihan_rupiah AS SIGNED)
      - CAST(p.nominal_dibayar_terverifikasi_rupiah AS SIGNED))), 0) AS difference" . self::FROM);
    return ['count' => (int) $rows[0]['count'], 'difference' => (int) $rows[0]['difference']];
  }

  private function view(array $row): array
  {
    return ['id' => (string) $row['id'], 'orderNo' => $row['nomor_pesanan'], 'reference' => $row['id_transaksi_gateway'],
      'status' => $row['status_percobaan'], 'orderStatus' => $row['status_pesanan'], 'method' => $row['metode_pembayaran'],
      'provider' => $row['nama_penyedia_gateway'], 'case' => $row['kode_perlu_penanganan'], 'currency' => $row['mata_uang'],
      'expected' => (int) $row['nominal_tagihan_rupiah'],
      'verified' => $row['nominal_dibayar_terverifikasi_rupiah'] === null ? null : (int) $row['nominal_dibayar_terverifikasi_rupiah'],
      'updatedAt' => str_replace(' ', 'T', $row['diperbarui_pada']) . 'Z'];
  }

  private function read(string $sql, array $values = []): array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }
}
