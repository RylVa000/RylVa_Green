<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Mail;

use PDO;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use Throwable;

final class AuthMailOutbox
{
  public function __construct(private readonly PDO $connection, private readonly SecretBoxCrypto $crypto)
  {
  }

  public function enqueue(array $account, string $notification, string $subject, string $body,
    string $idempotencyKey, ?int $challengeId = null, ?int $expiresAt = null,
    ?string $htmlBody = null, ?string $deliverySubject = null): int
  {
    $payload = ['purpose' => 'auth', 'encrypted' => $this->crypto->encrypt(json_encode([
      'body' => $body, 'htmlBody' => $htmlBody, 'deliverySubject' => $deliverySubject,
      'challengeId' => $challengeId, 'expiresAt' => $expiresAt,
    ], JSON_THROW_ON_ERROR))];
    $statement = $this->connection->prepare("INSERT INTO antrean_keluar
      (kode_templat_notifikasi, kanal_pengiriman, akun_penerima_id, alamat_tujuan,
       subjek_pesan, muatan_data_json, kunci_idempotensi_kirim)
      VALUES (?, 'EMAIL', ?, ?, ?, ?, ?)
      ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
    $statement->execute([$notification, $account['id'], $account['email'], $subject,
      json_encode($payload, JSON_THROW_ON_ERROR), $idempotencyKey]);
    $messageId = (int) $this->connection->lastInsertId();
    if ($notification === 'N_17')
    {
      // Record only the generic security event; OTPs, recovery codes and links stay private.
      $this->connection->prepare("INSERT INTO notifikasi
        (akun_pengguna_id, antrean_keluar_id, kode_notifikasi, kanal_notifikasi, judul_notifikasi, isi_ringkasan, status_kirim)
        SELECT ?, ?, 'N_17', 'EMAIL', 'Pemberitahuan keamanan akun',
          'Ada pemberitahuan keamanan akun. Periksa email dan pengaturan keamanan Anda.', 'DIANTREKAN'
        WHERE NOT EXISTS (SELECT 1 FROM notifikasi WHERE antrean_keluar_id = ?)")
        ->execute([$account['id'], $messageId, $messageId]);
    }
    return $messageId;
  }

  public function deliverNext(MailTransportInterface $transport, string $hostname, ?int $messageId = null): bool
  {
    $transaction = new TransactionManager($this->connection);
    $message = $transaction->run(function (PDO $connection) use ($messageId): array|false
    {
      $read = $connection->prepare("SELECT * FROM antrean_keluar
        WHERE kanal_pengiriman = 'EMAIL' AND JSON_UNQUOTE(JSON_EXTRACT(muatan_data_json, '$.purpose')) = 'auth'
          AND waktu_percobaan_berikutnya <= UTC_TIMESTAMP()
          AND status_pengiriman_pesan IN ('MENUNGGU_KIRIM', 'GAGAL_SEMENTARA', 'SEDANG_DIKIRIM')
          AND jumlah_percobaan_kirim < 255
          AND (? IS NULL OR id = ?)
        ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED");
      $read->execute([$messageId, $messageId]);
      $row = $read->fetch(PDO::FETCH_ASSOC);
      if ($row !== false)
      {
        $claim = $connection->prepare("UPDATE antrean_keluar SET status_pengiriman_pesan = 'SEDANG_DIKIRIM',
          jumlah_percobaan_kirim = jumlah_percobaan_kirim + 1,
          waktu_percobaan_berikutnya = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 120 SECOND) WHERE id = ?");
        $claim->execute([$row['id']]);
      }
      return $row;
    });
    if ($message === false)
    {
      return false;
    }
    try
    {
      $payload = json_decode($message['muatan_data_json'], true, 16, JSON_THROW_ON_ERROR);
      $data = json_decode($this->crypto->decrypt($payload['encrypted']), true, 16, JSON_THROW_ON_ERROR);
      $available = empty($data['expiresAt']) || (int) $data['expiresAt'] > time();
      if (!empty($data['challengeId']))
      {
        $challenge = $this->connection->prepare('SELECT id FROM kode_verifikasi WHERE id = ?
          AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL AND waktu_kedaluwarsa > UTC_TIMESTAMP()');
        $challenge->execute([$data['challengeId']]);
        $available = $available && $challenge->fetchColumn() !== false;
      }
      if (!$available)
      {
        $cancel = $this->connection->prepare("UPDATE antrean_keluar SET status_pengiriman_pesan = 'GAGAL_PERMANEN',
          muatan_data_json = JSON_OBJECT('purpose', 'auth', 'expired', true),
          pesan_kesalahan_terakhir = 'AUTH_CHALLENGE_EXPIRED' WHERE id = ?");
        $cancel->execute([$message['id']]);
        return true;
      }
      $transport->send($message['alamat_tujuan'], $data['deliverySubject'] ?? $message['subjek_pesan'], $data['body'],
        '<auth-' . $message['id'] . '@' . $hostname . '>', $data['htmlBody'] ?? null);
      $done = $this->connection->prepare("UPDATE antrean_keluar SET status_pengiriman_pesan = 'TERKIRIM',
        waktu_terkirim = UTC_TIMESTAMP(), pesan_kesalahan_terakhir = NULL,
        muatan_data_json = JSON_OBJECT('purpose', 'auth', 'delivered', true) WHERE id = ?");
      $done->execute([$message['id']]);
    }
    catch (Throwable)
    {
      $delay = min(3600, 60 * (2 ** min(6, (int) $message['jumlah_percobaan_kirim'])));
      $retry = $this->connection->prepare("UPDATE antrean_keluar SET status_pengiriman_pesan = 'GAGAL_SEMENTARA',
        pesan_kesalahan_terakhir = 'AUTH_MAIL_DELIVERY_FAILED', waktu_percobaan_berikutnya = ? WHERE id = ?");
      $retry->execute([gmdate('Y-m-d H:i:s', time() + $delay), $message['id']]);
    }
    return true;
  }
}
