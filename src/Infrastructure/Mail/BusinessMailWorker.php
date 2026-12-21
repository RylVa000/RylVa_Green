<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Mail;

use PDO;
use RylvaGreen\Domain\Notifications\BusinessNotifications;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use Throwable;

final class BusinessMailWorker
{
  private const MAX_ATTEMPTS = 5;

  public function __construct(private readonly PDO $connection, private readonly MailTransportInterface $transport,
    private readonly string $baseUrl)
  {
  }

  public function deliverNext(): bool
  {
    $message = (new TransactionManager($this->connection))->run(function (PDO $connection): array|false
    {
      $read = $connection->query("SELECT q.id, q.jumlah_percobaan_kirim, q.kode_templat_notifikasi, q.akun_penerima_id,
        n.judul_notifikasi, n.isi_ringkasan, n.tautan_tujuan_internal, n.dibuat_pada AS event_at, a.email, a.status_akun
        FROM antrean_keluar q JOIN notifikasi n ON n.antrean_keluar_id = q.id
        LEFT JOIN akun_pengguna a ON a.id = q.akun_penerima_id
        WHERE q.kanal_pengiriman = 'EMAIL' AND JSON_UNQUOTE(JSON_EXTRACT(q.muatan_data_json, '$.purpose')) = 'business'
          AND q.status_pengiriman_pesan IN ('MENUNGGU_KIRIM','GAGAL_SEMENTARA','SEDANG_DIKIRIM')
          AND q.waktu_percobaan_berikutnya <= UTC_TIMESTAMP()
          AND NOT EXISTS (SELECT 1 FROM notifikasi earlier JOIN antrean_keluar preceding ON preceding.id = earlier.antrean_keluar_id
            WHERE earlier.akun_pengguna_id = n.akun_pengguna_id AND earlier.tautan_tujuan_internal = n.tautan_tujuan_internal
              AND (n.tautan_tujuan_internal LIKE '/pages/customer/order-detail.html?orderId=%'
                OR n.tautan_tujuan_internal LIKE '/pages/staff/orders-queue.html?order=%')
              AND preceding.id < q.id AND preceding.kanal_pengiriman = 'EMAIL'
              AND JSON_UNQUOTE(JSON_EXTRACT(preceding.muatan_data_json, '$.purpose')) = 'business'
              AND (preceding.status_pengiriman_pesan IN ('MENUNGGU_KIRIM','GAGAL_SEMENTARA','SEDANG_DIKIRIM')
                OR (preceding.status_pengiriman_pesan = 'TERKIRIM'
                  AND preceding.waktu_terkirim > TIMESTAMPADD(SECOND, -5, UTC_TIMESTAMP()))))
          ORDER BY q.id LIMIT 1 FOR UPDATE SKIP LOCKED");
      $row = $read->fetch(PDO::FETCH_ASSOC);
      if ($row !== false)
      {
        $connection->prepare("UPDATE antrean_keluar SET status_pengiriman_pesan = 'SEDANG_DIKIRIM',
          jumlah_percobaan_kirim = LEAST(255, jumlah_percobaan_kirim + 1),
          waktu_percobaan_berikutnya = TIMESTAMPADD(MINUTE, 5, UTC_TIMESTAMP()) WHERE id = ?")->execute([$row['id']]);
      }
      return $row;
    });
    if ($message === false)
    {
      return false;
    }
    $id = (int) $message['id'];
    if ($message['status_akun'] !== 'AKTIF' || !filter_var($message['email'], FILTER_VALIDATE_EMAIL))
    {
      $this->finish($message, 'GAGAL_PERMANEN', 'RECIPIENT_UNAVAILABLE');
      return true;
    }
    if ($message['kode_templat_notifikasi'] === 'N_04')
    {
      $target = $message['tautan_tujuan_internal'];
      preg_match('/orderId=([0-9]+)$/D', (string) $target, $matches);
      $query = $this->connection->prepare("SELECT id FROM pesanan WHERE id = ? AND akun_pengguna_id = ?
        AND status_pesanan = 'MENUNGGU_PEMBAYARAN' AND status_pembayaran = 'MENUNGGU' AND waktu_batas_pembayaran > UTC_TIMESTAMP()");
      $query->execute([$matches[1] ?? 0, $message['akun_penerima_id']]);
      if ($query->fetchColumn() === false)
      {
        $this->finish($message, 'GAGAL_PERMANEN', 'REMINDER_NO_LONGER_RELEVANT');
        return true;
      }
    }
    try
    {
      $parts = parse_url($this->baseUrl);
      if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true) || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']))
      {
        throw new \RuntimeException('Application URL unavailable.');
      }
      $target = NotificationLinks::url($this->baseUrl, $message['tautan_tujuan_internal']);
      $title = $message['judul_notifikasi'];
      $body = $message['isi_ringkasan'];
      $eventTime = (new \DateTimeImmutable($message['event_at'], new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Jakarta'));
      $eventLabel = 'Waktu kejadian ' . $eventTime->format('d/m/Y H:i:s') . ' WIB';
      $html = '<p style="font-size:16px;line-height:1.7;">' . AccountEmailLayout::escape($body) . '</p>'
        . '<p style="color:#53665a;font-size:13px;">' . AccountEmailLayout::escape($eventLabel) . '</p>';
      if ($target !== null)
      {
        $html .= AccountEmailLayout::action('Buka RylVa Green', $target);
      }
      $html = AccountEmailLayout::render($title, $body, $html, 'Lihat pembaruan terbaru di akun RylVa Green.', $this->baseUrl);
      $this->transport->send($message['email'], 'RylVa Green – ' . $title,
        $body . "\n" . $eventLabel . ($target === null ? '' : "\n\n" . $target), '<business-' . $id . '@' . $parts['host'] . '>', $html);
      $this->finish($message, 'TERKIRIM', null);
    }
    catch (Throwable)
    {
      $status = (int) $message['jumlah_percobaan_kirim'] + 1 >= self::MAX_ATTEMPTS ? 'GAGAL_PERMANEN' : 'GAGAL_SEMENTARA';
      $this->finish($message, $status, 'BUSINESS_MAIL_DELIVERY_FAILED');
    }
    return true;
  }

  private function finish(array $message, string $status, ?string $error): void
  {
    (new TransactionManager($this->connection))->run(function (PDO $connection) use ($message, $status, $error): void
    {
      $delay = min(3600, 60 * (2 ** min(6, (int) $message['jumlah_percobaan_kirim'])));
      $update = $connection->prepare("UPDATE antrean_keluar SET status_pengiriman_pesan = ?, pesan_kesalahan_terakhir = ?,
        waktu_terkirim = IF(? = 'TERKIRIM', UTC_TIMESTAMP(), NULL),
        waktu_percobaan_berikutnya = ? WHERE id = ? AND status_pengiriman_pesan = 'SEDANG_DIKIRIM'
        AND jumlah_percobaan_kirim = ?");
      $update->execute([$status, $error, $status, gmdate('Y-m-d H:i:s', time() + $delay), $message['id'],
        min(255, (int) $message['jumlah_percobaan_kirim'] + 1)]);
      if ($update->rowCount() !== 1)
      {
        return;
      }
      $connection->prepare('UPDATE notifikasi SET status_kirim = ? WHERE antrean_keluar_id = ?')
        ->execute([$status === 'TERKIRIM' ? 'TERKIRIM' : ($status === 'GAGAL_PERMANEN' ? 'GAGAL' : 'DIANTREKAN'), $message['id']]);
      if ($status === 'TERKIRIM' && $message['kode_templat_notifikasi'] === 'N_04')
      {
        preg_match('/orderId=([0-9]+)$/D', (string) $message['tautan_tujuan_internal'], $matches);
        $connection->prepare('UPDATE pesanan SET waktu_pengingat_bayar_terkirim = COALESCE(waktu_pengingat_bayar_terkirim, UTC_TIMESTAMP())
          WHERE id = ? AND akun_pengguna_id = ?')->execute([$matches[1] ?? 0, $message['akun_penerima_id']]);
      }
      if ($status === 'GAGAL_PERMANEN' && $error === 'BUSINESS_MAIL_DELIVERY_FAILED')
      {
        (new BusinessNotifications($connection))->staff('mail-failure:' . $message['id'], 'N_18',
          'Email notifikasi gagal dikirim', 'Pengiriman email telah mencapai batas percobaan. Periksa layanan SMTP dan riwayat notifikasi.',
          '/pages/staff/staff-notifications.html', BusinessNotifications::SUPERVISORS, false);
      }
    });
  }
}
