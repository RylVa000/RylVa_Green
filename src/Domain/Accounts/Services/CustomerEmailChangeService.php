<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use PDO;
use PDOException;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Mail\AccountEmailLayout;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Mail\VerificationEmailTemplate;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\PasswordHasher;

final class CustomerEmailChangeService
{
  public function __construct(private readonly PDO $connection, private readonly AuthMailOutbox $outbox,
    private readonly string $secret, private readonly string $baseUrl)
  {
  }

  public function pending(int $accountId): ?array
  {
    $challenge = $this->latest($accountId);
    if (!$challenge)
    {
      return null;
    }
    $read = $this->connection->prepare('SELECT status_pengiriman_pesan FROM antrean_keluar WHERE kunci_idempotensi_kirim = ?');
    $read->execute(['email-change-' . $challenge['id']]);
    $status = $read->fetchColumn();
    $deliveryStatus = match ($status)
    {
      'TERKIRIM' => 'delivered',
      'MENUNGGU_KIRIM', 'SEDANG_DIKIRIM' => 'queued',
      'GAGAL_SEMENTARA' => 'retrying',
      default => 'failed',
    };
    return ['email' => $challenge['email_tujuan'],
      'expiresAt' => ($challenge['waktu_dibatalkan'] !== null ? min(time(), strtotime($challenge['waktu_kedaluwarsa'] . ' UTC'))
        : strtotime($challenge['waktu_kedaluwarsa'] . ' UTC')) * 1000,
      'resendAt' => (strtotime($challenge['dibuat_pada'] . ' UTC') + 60) * 1000,
      'failures' => (int) $challenge['jumlah_percobaan_salah'], 'sends' => 1,
      'sent' => $deliveryStatus === 'delivered', 'deliveryStatus' => $deliveryStatus,
      'verificationAvailable' => $deliveryStatus !== 'failed'];
  }

  public function request(int $accountId, array $input, bool $resend = false): int
  {
    $limiter = new MySqlRateLimiter($this->connection, $this->secret);
    if (!$resend)
    {
      $this->consume($limiter, 'RL-01', 'email-change-proof:' . $accountId, 5, 900);
    }
    return (new TransactionManager($this->connection))->run(function (PDO $connection) use ($accountId, $input, $resend, $limiter): int
    {
      $account = $this->owner($accountId, $input);
      $previous = $this->latest($accountId);
      if ($previous && strtotime($previous['dibuat_pada'] . ' UTC') > time() - 60)
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Tunggu sebelum meminta kode baru.', [],
          ['Retry-After' => (string) max(1, strtotime($previous['dibuat_pada'] . ' UTC') + 60 - time())]);
      }
      if ($resend && !$previous)
      {
        throw new HttpException(422, 'EMAIL_CHANGE_REQUIRED', 'Mulai kembali perubahan email Anda.');
      }
      if (!$resend && (empty($account['hash_kata_sandi']) || !(new PasswordHasher())->verify(
        AuthInput::text($input, 'currentPassword', 128, false), $account['hash_kata_sandi'])))
      {
        throw new HttpException(401, 'WRONG_PASSWORD', 'Kata sandi saat ini belum sesuai.', ['field' => 'currentPassword']);
      }
      $email = $resend ? $previous['email_tujuan'] : AuthInput::email($input);
      $this->requireAvailable($email);
      $this->consume($limiter, 'RL-04', 'account:' . $accountId, 5, 3600);
      $this->consume($limiter, 'RL-04', 'ip:' . ClientIpResolver::resolve(), 10, 3600);
      $cancel = $connection->prepare("UPDATE kode_verifikasi SET waktu_dibatalkan = UTC_TIMESTAMP()
        WHERE akun_pengguna_id = ? AND tujuan_verifikasi = 'VERIFIKASI_PERUBAHAN_EMAIL'
          AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL");
      $cancel->execute([$accountId]);
      $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
      $expiresAt = time() + 600;
      $insert = $connection->prepare("INSERT INTO kode_verifikasi
        (akun_pengguna_id, tujuan_verifikasi, email_tujuan, hash_kode_atau_token, waktu_kedaluwarsa, alamat_ip_peminta)
        VALUES (?, 'VERIFIKASI_PERUBAHAN_EMAIL', ?, ?, ?, ?)");
      $insert->execute([$accountId, $email, hash_hmac('sha256', $code, $this->secret),
        gmdate('Y-m-d H:i:s', $expiresAt), ClientIpResolver::resolve()]);
      $challengeId = (int) $connection->lastInsertId();
      $this->advanceVersion($accountId);
      $message = VerificationEmailTemplate::create($account['nama_lengkap'], $code, $this->baseUrl);
      return $this->outbox->enqueue(['id' => $accountId, 'email' => $email], 'N_01', 'Verifikasi perubahan email RylVa Green',
        $message['text'], 'email-change-' . $challengeId, $challengeId, $expiresAt,
        htmlBody: $message['html'], deliverySubject: $message['subject']);
    });
  }

  public function verify(int $accountId, array $input): int
  {
    try
    {
      $result = (new TransactionManager($this->connection))->run(function (PDO $connection) use ($accountId, $input): array
      {
        $account = $this->owner($accountId, $input);
        $challenge = $this->latest($accountId);
        if (!$challenge || $challenge['waktu_dibatalkan'] !== null
          || strtotime($challenge['waktu_kedaluwarsa'] . ' UTC') <= time())
        {
          throw new HttpException(422, 'CODE_EXPIRED', 'Kode kedaluwarsa atau tidak dapat digunakan. Minta kode baru.', ['field' => 'code']);
        }
        $code = AuthInput::text($input, 'code', 6, false);
        if (!hash_equals($challenge['hash_kode_atau_token'], hash_hmac('sha256', $code, $this->secret)))
        {
          $attempts = (int) $challenge['jumlah_percobaan_salah'] + 1;
          $update = $connection->prepare('UPDATE kode_verifikasi SET jumlah_percobaan_salah = ?,
            waktu_dibatalkan = CASE WHEN ? >= batas_maksimum_percobaan THEN UTC_TIMESTAMP() ELSE NULL END WHERE id = ?');
          $update->execute([$attempts, $attempts, $challenge['id']]);
          return ['invalid' => true, 'locked' => $attempts >= (int) $challenge['batas_maksimum_percobaan']];
        }
        $this->requireAvailable($challenge['email_tujuan']);
        $update = $connection->prepare('UPDATE akun_pengguna SET email = ?, versi_profil = versi_profil + 1 WHERE id = ?');
        $update->execute([$challenge['email_tujuan'], $accountId]);
        $consume = $connection->prepare('UPDATE kode_verifikasi SET waktu_digunakan = UTC_TIMESTAMP() WHERE id = ?');
        $consume->execute([$challenge['id']]);
        $revoke = $connection->prepare("UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP(),
          alasan_pencabutan = 'PERUBAHAN_EMAIL', muatan_sesi = NULL WHERE akun_pengguna_id = ?
          AND jenis_kanal_sesi = 'PELANGGAN' AND hash_id_sesi <> ? AND waktu_dicabut IS NULL");
        $revoke->execute([$accountId, hash('sha256', session_id())]);
        $help = AccountEmailLayout::pageUrl($this->baseUrl, '/pages/public/contact.html');
        $body = '<p>Email akun RylVa Green Anda telah diubah setelah verifikasi email baru.</p>'
          . '<p>Jika Anda tidak melakukan perubahan ini, segera hubungi bantuan RylVa Green.</p>'
          . AccountEmailLayout::action('Hubungi Bantuan', $help);
        $html = AccountEmailLayout::render('Email akun berhasil diubah', 'Pemberitahuan keamanan akun', $body,
          'Pemberitahuan ini dikirim ke email akun sebelumnya untuk menjaga keamanan akun Anda.', $this->baseUrl);
        $messageId = $this->outbox->enqueue($account, 'N_17', 'Email akun RylVa Green diubah',
          "Email akun Anda telah diubah. Jika Anda tidak melakukannya, hubungi bantuan: " . $help,
          'email-changed-' . $challenge['id'], htmlBody: $html);
        return ['messageId' => $messageId];
      });
    }
    catch (PDOException $error)
    {
      if (($error->errorInfo[1] ?? null) === 1062)
      {
        throw new HttpException(409, 'EMAIL_CONFLICT', 'Email baru tidak dapat digunakan. Pilih alamat email lain.', ['field' => 'email']);
      }
      throw $error;
    }
    if (!empty($result['invalid']))
    {
      throw new HttpException(422, $result['locked'] ? 'CODE_LOCKED' : 'CODE_INVALID',
        $result['locked'] ? 'Batas kesalahan tercapai. Minta kode baru.' : 'Kode belum sesuai. Periksa kembali email baru Anda.', ['field' => 'code']);
    }
    return $result['messageId'];
  }

  private function owner(int $accountId, array $input): array
  {
    $read = $this->connection->prepare("SELECT * FROM akun_pengguna WHERE id = ? AND peran = 'CUSTOMER'
      AND status_akun = 'AKTIF' FOR UPDATE");
    $read->execute([$accountId]);
    $account = $read->fetch(PDO::FETCH_ASSOC);
    if (!$account || !is_int($input['expectedVersion'] ?? null) || (int) $account['versi_profil'] !== $input['expectedVersion'])
    {
      throw new HttpException(409, 'ACCOUNT_CONFLICT', 'Akun sudah berubah. Muat data terbaru dan tinjau kembali isian Anda.');
    }
    return $account;
  }

  private function latest(int $accountId): array|false
  {
    $read = $this->connection->prepare("SELECT * FROM kode_verifikasi WHERE akun_pengguna_id = ?
      AND tujuan_verifikasi = 'VERIFIKASI_PERUBAHAN_EMAIL' ORDER BY id DESC LIMIT 1");
    $read->execute([$accountId]);
    $challenge = $read->fetch(PDO::FETCH_ASSOC);
    return $challenge && $challenge['waktu_digunakan'] === null ? $challenge : false;
  }

  private function requireAvailable(string $email): void
  {
    $read = $this->connection->prepare('SELECT id FROM akun_pengguna WHERE email = ?');
    $read->execute([$email]);
    if ($read->fetchColumn() !== false)
    {
      throw new HttpException(409, 'EMAIL_CONFLICT', 'Email baru tidak dapat digunakan. Pilih alamat email lain.', ['field' => 'email']);
    }
  }

  private function advanceVersion(int $accountId): void
  {
    $update = $this->connection->prepare('UPDATE akun_pengguna SET versi_profil = versi_profil + 1 WHERE id = ?');
    $update->execute([$accountId]);
  }

  private function consume(MySqlRateLimiter $limiter, string $rule, string $subject, int $limit, int $seconds): void
  {
    $budget = $limiter->consume($rule, $subject, $limit, $seconds);
    if (!$budget['allowed'])
    {
      throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak percobaan. Tunggu sebelum mencoba kembali.', [],
        ['Retry-After' => (string) $budget['retryAfter']]);
    }
  }
}
