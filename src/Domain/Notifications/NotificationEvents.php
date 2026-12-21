<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Notifications;

use PDO;

final class NotificationEvents
{
  private readonly BusinessNotifications $notifications;

  public function __construct(PDO $connection)
  {
    $this->notifications = new BusinessNotifications($connection);
  }

  public function history(int $orderId, int $historyId, string $transition, string $payment): void
  {
    $staff = BusinessNotifications::STAFF;
    $event = match ($transition)
    {
      'T_01' => ['N_03', 'Pesanan berhasil dibuat', 'Silakan selesaikan pembayaran melalui Detail Pesanan.', []],
      'T_20' => ['N_06', 'Pesanan COD dikonfirmasi', 'Pesanan siap diproses. Bayar saat paket diterima.', $staff],
      'T_02', 'T_15' => ['N_06', 'Pembayaran berhasil', 'Pembayaran terverifikasi. Pesanan siap diproses dan invoice tersedia.', $staff],
      'T_04', 'T_05', 'T_06', 'T_08', 'T_10', 'T_17' => ['N_05', 'Pesanan dibatalkan',
        $payment === 'KEDALUWARSA' ? 'Batas pembayaran telah berakhir.' : 'Lihat detail pembatalan dan pengembalian dana jika berlaku.', $staff],
      'T_03', 'T_18' => ['N_07', 'Pembayaran perlu ditinjau', 'Toko sedang memeriksa pembayaran pesanan Anda.', BusinessNotifications::SUPERVISORS],
      'T_07' => ['N_09', 'Pesanan sedang disiapkan', 'Toko sedang menyiapkan pesanan Anda.', []],
      'T_09', 'T_16' => ['N_09', 'Pesanan dikirim', 'Informasi kurir dan nomor resi tersedia melalui Lacak Pengiriman.', []],
      'T_14' => ['N_07', 'Penanganan pengiriman selesai', 'Lihat status pengiriman terbaru di Detail Pesanan.', []],
      'T_11' => ['N_10', 'Pengiriman terkendala', 'Toko sedang menindaklanjuti kendala pengiriman.', $staff],
      'T_12' => ['N_11', 'Paket telah diterima', 'Periksa paket dan konfirmasikan penerimaan. Ajukan komplain sebelum tenggat jika ada masalah.', []],
      'T_13' => ['N_12', 'Pesanan selesai', 'Terima kasih sudah berbelanja di RylVa Green.', []],
      'T_19' => ['N_07', 'Status pesanan diperbarui', 'Buka Detail Pesanan untuk membaca status terakhir.', $staff],
      default => null,
    };
    if ($event === null)
    {
      return;
    }
    [$code, $title, $message, $roles] = $event;
    $staffMessage = match ($transition)
    {
      'T_02', 'T_15', 'T_20' => 'Pesanan siap masuk antrean pemenuhan.',
      'T_03', 'T_18' => 'Periksa kasus pembayaran di Manajemen Pesanan.',
      'T_11' => 'Tinjau status perjalanan dan tindak lanjut pengiriman.',
      default => null,
    };
    $staffCode = in_array($transition, ['T_03', 'T_18'], true) ? 'N_18' : null;
    $this->notifications->order($orderId, 'history:' . $historyId, $code, $title, $message, $roles, null, $staffMessage, $staffCode);
  }

  public function audit(array $entry, int $auditId): void
  {
    if (($entry['result'] ?? 'BERHASIL') !== 'BERHASIL')
    {
      return;
    }
    $action = $entry['action'];
    $id = (int) $entry['objectId'];
    $key = 'audit:' . $auditId;
    if ($action === 'ORDER_COD_CONFIRMED')
    {
      $this->notifications->order($id, $key, 'N_06', 'Pembayaran COD terkonfirmasi', 'Pembayaran COD telah dicatat. Invoice tersedia.');
      return;
    }
    if ($action === 'ORDER_AFTERCARE_UPDATED')
    {
      $operation = $entry['after']['operation'] ?? '';
      $event = match ($operation)
      {
        'requestCancel' => ['Permintaan pembatalan diterima', 'Toko akan meninjau permintaan Anda.', BusinessNotifications::STAFF],
        'decline-cancel' => ['Permintaan pembatalan ditolak', 'Baca keputusan toko di Detail Pesanan.', []],
        'return-received' => ['Retur diterima toko', 'Toko akan memeriksa barang yang dikembalikan.', []],
        'return-saleable', 'return-damaged' => ['Pemeriksaan retur selesai', 'Lihat hasil penanganan retur di Detail Pesanan.', []],
        default => null,
      };
      if ($event !== null)
      {
        $this->notifications->order($id, $key, 'N_07', $event[0], $event[1], $event[2]);
      }
      return;
    }
    if ($entry['objectType'] !== 'komplain' || !str_starts_with($action, 'ORDER_COMPLAINT_'))
    {
      return;
    }
    $ticket = $this->notifications->rows('SELECT pesanan_id, nomor_tiket_komplain FROM komplain WHERE id = ?', [$id])[0] ?? null;
    if ($ticket === null)
    {
      return;
    }
    $reference = 'Tiket ' . $ticket['nomor_tiket_komplain'] . '. ';
    $status = $entry['after']['status'] ?? '';
    $event = match ($action)
    {
      'ORDER_COMPLAINT_SUBMITTED' => ['Komplain diterima', 'Laporan Anda telah tercatat dan menunggu respons toko.',
        BusinessNotifications::STAFF, 'Komplain baru', 'Tinjau laporan pelanggan sebelum tenggat.'],
      'ORDER_COMPLAINT_APPEALED' => ['Banding diterima', 'Penanggung jawab toko akan meninjau banding Anda.',
        BusinessNotifications::SUPERVISORS, 'Banding komplain baru', 'Banding menunggu keputusan SuperAdmin.'],
      'ORDER_COMPLAINT_DEADLINE_ESCALATED' => ['Komplain lewat tenggat', 'Laporan diteruskan ke penanggung jawab toko. Pesanan tetap tertahan.',
        BusinessNotifications::SUPERVISORS, 'Lewat Tenggat – komplain perlu penanganan', 'Respons awal terlewati. Segera tangani tiket.'],
      'ORDER_COMPLAINT_UPDATED', 'ORDER_COMPLAINT_RECONCILED' => match ($status)
      {
        'DALAM_TINJAUAN' => ['Komplain dalam tinjauan', 'Toko sedang meninjau laporan Anda.', [], null, null],
        'DISETUJUI' => ['Komplain disetujui', 'Keputusan dan tindak lanjut tersedia di Lihat Komplain.', [], null, null],
        'DITOLAK' => ['Komplain ditolak', 'Baca alasan keputusan dan opsi banding jika tersedia.', [], null, null],
        'SELESAI' => ['Penanganan komplain selesai', 'Lihat hasil penanganan di Detail Pesanan.', [], null, null],
        default => null,
      },
      default => null,
    };
    if ($event !== null)
    {
      [$title, $message, $roles, $staffTitle, $staffMessage] = $event;
      $this->notifications->order((int) $ticket['pesanan_id'], $key, 'N_16', $title, $reference . $message,
        $roles, $staffTitle, $staffMessage === null ? null : $reference . $staffMessage,
        $action === 'ORDER_COMPLAINT_DEADLINE_ESCALATED' ? 'N_19' : null);
    }
  }

  public function refund(int $refundId): void
  {
    $refund = $this->notifications->rows('SELECT pesanan_id, status_refund, total_nominal_refund_rupiah
      FROM pengembalian_dana WHERE id = ?', [$refundId])[0] ?? null;
    if ($refund === null)
    {
      return;
    }
    $status = $refund['status_refund'];
    [$code, $title, $message, $roles] = match ($status)
    {
      'DIAJUKAN' => ['N_13', 'Refund diajukan', 'Pengembalian dana menunggu pemeriksaan staf.', BusinessNotifications::STAFF],
      'DISETUJUI' => ['N_13', 'Refund disetujui', 'Pengembalian dana akan diproses melalui penyedia pembayaran.', []],
      'DITOLAK' => ['N_13', 'Refund ditolak', 'Lihat alasan keputusan di Detail Pesanan.', []],
      'DIPROSES' => ['N_14', 'Refund sedang diproses', 'Pengembalian dana sedang diproses oleh penyedia pembayaran.', []],
      'BERHASIL' => ['N_15', 'Refund berhasil', 'Pengembalian dana telah dikonfirmasi oleh penyedia pembayaran.', []],
      'GAGAL' => ['N_15', 'Refund memerlukan penanganan', 'Pengembalian dana belum berhasil. Toko akan menindaklanjuti.', BusinessNotifications::STAFF],
    };
    $amount = 'Rp ' . number_format((int) $refund['total_nominal_refund_rupiah'], 0, ',', '.');
    $this->notifications->order((int) $refund['pesanan_id'], "refund:$refundId:$status", $code, $title,
      "$amount. $message", $roles, null, $status === 'DIAJUKAN' ? "$amount. Refund menunggu pemeriksaan staf lain." : null,
      $status === 'GAGAL' ? 'N_18' : null);
  }
}
