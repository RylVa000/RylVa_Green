<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use PDO;
use RuntimeException;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Mail\VerificationEmailTemplate;
use RylvaGreen\Infrastructure\Mail\PasswordEmailTemplate;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;

final class EmailChallengeService
{
  public function __construct(private readonly PDO $connection, private readonly AuthMailOutbox $outbox,
    private readonly string $secret, private readonly string $baseUrl)
  {
    if (strlen($secret) < 32)
    {
      throw new RuntimeException('A private verification key is required.');
    }
  }

  public function issue(array $account, string $purpose): ?int
  {
    if (!$this->connection->inTransaction() || !in_array($purpose, ['verify', 'reset'], true))
    {
      throw new RuntimeException('An authentication transaction and known challenge purpose are required.');
    }
    $type = $purpose === 'verify' ? 'VERIFIKASI_EMAIL_REGISTRASI' : 'PEMULIHAN_KATA_SANDI';
    $last = $this->connection->prepare('SELECT dibuat_pada FROM kode_verifikasi
      WHERE akun_pengguna_id = ? AND tujuan_verifikasi = ? ORDER BY id DESC LIMIT 1 FOR UPDATE');
    $last->execute([$account['id'], $type]);
    $created = $last->fetchColumn();
    if ($purpose === 'verify' && $created !== false && strtotime($created . ' UTC') > time() - 60)
    {
      return null;
    }
    $cancel = $this->connection->prepare('UPDATE kode_verifikasi SET waktu_dibatalkan = UTC_TIMESTAMP()
      WHERE akun_pengguna_id = ? AND tujuan_verifikasi = ? AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL');
    $cancel->execute([$account['id'], $type]);
    $token = $purpose === 'verify' ? str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT) : bin2hex(random_bytes(32));
    $expires = time() + ($purpose === 'verify' ? 600 : 900);
    $insert = $this->connection->prepare('INSERT INTO kode_verifikasi
      (akun_pengguna_id, tujuan_verifikasi, email_tujuan, hash_kode_atau_token, waktu_kedaluwarsa, alamat_ip_peminta)
      VALUES (?, ?, ?, ?, ?, ?)');
    $insert->execute([$account['id'], $type, $account['email'], $this->hash($token),
      gmdate('Y-m-d H:i:s', $expires), ClientIpResolver::resolve()]);
    $id = (int) $this->connection->lastInsertId();
    if ($purpose === 'verify')
    {
      $email = VerificationEmailTemplate::create($account['nama_lengkap'] ?? '', $token, $this->baseUrl);
      // The delivered subject contains the code for mobile inboxes, so it belongs in the encrypted payload too.
      return $this->outbox->enqueue($account, 'N_01', 'Verifikasi email RylVa Green', $email['text'],
        'auth-challenge-' . $id, $id, $expires, htmlBody: $email['html'], deliverySubject: $email['subject']);
    }
    $email = PasswordEmailTemplate::recovery($account['nama_lengkap'] ?? '', $token, $this->baseUrl);
    return $this->outbox->enqueue($account, 'N_02', $email['subject'], $email['text'],
      'auth-challenge-' . $id, $id, $expires, htmlBody: $email['html']);
  }

  public function verify(string $email, string $code): array
  {
    if (!preg_match('/^[0-9]{6}$/D', $code))
    {
      throw new HttpException(422, 'INVALID_CODE', 'Masukkan kode verifikasi enam digit.', ['field' => 'code']);
    }
    $outcome = (new TransactionManager($this->connection))->run(function (PDO $connection) use ($email, $code): array
    {
      $read = $connection->prepare("SELECT c.*, a.peran, a.status_akun FROM kode_verifikasi c
        JOIN akun_pengguna a ON a.id = c.akun_pengguna_id
        WHERE a.email = ? AND a.peran = 'CUSTOMER' AND a.status_akun = 'BELUM_TERVERIFIKASI'
          AND c.tujuan_verifikasi = 'VERIFIKASI_EMAIL_REGISTRASI'
        ORDER BY c.id DESC LIMIT 1 FOR UPDATE");
      $read->execute([$email]);
      $challenge = $read->fetch(PDO::FETCH_ASSOC);
      if (!$challenge || $challenge['waktu_digunakan'] !== null || $challenge['waktu_dibatalkan'] !== null
        || strtotime($challenge['waktu_kedaluwarsa'] . ' UTC') <= time())
      {
        return ['error' => 'INVALID_CODE'];
      }
      if (!hash_equals($challenge['hash_kode_atau_token'], $this->hash($code)))
      {
        $attempts = (int) $challenge['jumlah_percobaan_salah'] + 1;
        $update = $connection->prepare('UPDATE kode_verifikasi SET jumlah_percobaan_salah = ?,
          waktu_dibatalkan = CASE WHEN ? >= batas_maksimum_percobaan THEN UTC_TIMESTAMP() ELSE NULL END WHERE id = ?');
        $update->execute([$attempts, $attempts, $challenge['id']]);
        return ['error' => $attempts >= 5 ? 'CODE_LOCKED' : 'INVALID_CODE'];
      }
      $used = $connection->prepare('UPDATE kode_verifikasi SET waktu_digunakan = UTC_TIMESTAMP() WHERE id = ?');
      $used->execute([$challenge['id']]);
      $activate = $connection->prepare("UPDATE akun_pengguna SET status_akun = 'AKTIF',
        waktu_aktivitas_terakhir = UTC_TIMESTAMP() WHERE id = ?");
      $activate->execute([$challenge['akun_pengguna_id']]);
      $read = $connection->prepare('SELECT id, peran, email, nama_lengkap, nomor_telepon FROM akun_pengguna WHERE id = ?');
      $read->execute([$challenge['akun_pengguna_id']]);
      return ['account' => $read->fetch(PDO::FETCH_ASSOC)];
    });
    if (isset($outcome['error']))
    {
      throw new HttpException(422, $outcome['error'], 'Kode tidak cocok, kedaluwarsa, atau tidak dapat digunakan. Minta kode baru.', ['field' => 'code']);
    }
    return $outcome['account'];
  }

  public function verificationId(string $email): ?int
  {
    $read = $this->connection->prepare("SELECT c.id FROM kode_verifikasi c
      JOIN akun_pengguna a ON a.id = c.akun_pengguna_id
      WHERE a.email = ? AND a.peran = 'CUSTOMER' AND a.status_akun = 'BELUM_TERVERIFIKASI'
        AND c.tujuan_verifikasi = 'VERIFIKASI_EMAIL_REGISTRASI' ORDER BY c.id DESC LIMIT 1");
    $read->execute([$email]);
    $id = $read->fetchColumn();
    return $id === false ? null : (int) $id;
  }

  public function cancelVerification(?int $id): void
  {
    if ($id === null)
    {
      return;
    }
    $cancel = $this->connection->prepare('UPDATE kode_verifikasi SET waktu_dibatalkan = UTC_TIMESTAMP()
      WHERE id = ? AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL');
    $cancel->execute([$id]);
  }

  public function resetAccount(string $token): array|false
  {
    if (!preg_match('/^[a-f0-9]{64}$/D', $token))
    {
      return false;
    }
    $statement = $this->connection->prepare("SELECT c.id AS challengeId, a.* FROM kode_verifikasi c
      JOIN akun_pengguna a ON a.id = c.akun_pengguna_id
      WHERE c.hash_kode_atau_token = ? AND c.tujuan_verifikasi = 'PEMULIHAN_KATA_SANDI'
        AND c.waktu_digunakan IS NULL AND c.waktu_dibatalkan IS NULL AND c.waktu_kedaluwarsa > UTC_TIMESTAMP()
        AND a.peran = 'CUSTOMER' AND a.status_akun = 'AKTIF' LIMIT 1 FOR UPDATE");
    $statement->execute([$this->hash($token)]);
    return $statement->fetch(PDO::FETCH_ASSOC);
  }

  private function hash(string $token): string
  {
    return hash_hmac('sha256', $token, $this->secret);
  }
}
