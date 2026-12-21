<?php
declare(strict_types=1);

use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\TotpMfaService;
use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
use RylvaGreen\Domain\Payments\Services\MidtransRefundService;

require __DIR__ . '/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$command = $argv[1] ?? '';
if ($command === 'block-audit-writes')
{
  $connection->exec("CREATE TRIGGER fixture_audit_write_block BEFORE INSERT ON log_audit FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FIXTURE_AUDIT_BLOCKED'");
  echo '{}';
}
elseif ($command === 'unblock-audit-writes')
{
  $connection->exec('DROP TRIGGER IF EXISTS fixture_audit_write_block');
  echo '{}';
}
elseif ($command === 'recovery-owner')
{
  $connection->exec("INSERT INTO akun_pengguna (peran, email, nama_lengkap, hash_kata_sandi,
    rahasia_mfa_terenkripsi, status_mfa_aktif, status_akun)
    SELECT 'SUPERADMIN', 'recovery-owner@auth.example.test', 'Recovery Owner', hash_kata_sandi,
      rahasia_mfa_terenkripsi, 1, 'AKTIF' FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'");
  echo '{}';
}
elseif ($command === 'reset-checkout-test-limit')
{
  $owner = $connection->query("SELECT id FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetchColumn();
  (new RylvaGreen\Infrastructure\Security\MySqlRateLimiter($connection, $fixture['settings']['sessionSecret']))
    ->reset('RL-09', 'checkout:' . $owner, 3600);
  echo '{}';
}
elseif ($command === 'defer-next-mail')
{
  file_put_contents($fixture['directory'] . '/defer-next-mail', 'local-fixture');
  echo '{}';
}
elseif ($command === 'expire-remembered-devices')
{
  $connection->exec('UPDATE perangkat_pelanggan_diingat SET waktu_kedaluwarsa = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)');
  echo '{}';
}
elseif ($command === 'google-expire-cooldown')
{
  $connection->exec("UPDATE kode_verifikasi SET dibuat_pada = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 61 SECOND)
    WHERE tujuan_verifikasi = 'TAUTAN_AKUN_GOOGLE'");
  echo '{}';
}
elseif ($command === 'google-inspect')
{
  $read = $connection->query("SELECT a.hash_kata_sandi, a.versi_persetujuan_privasi, a.waktu_persetujuan_privasi,
    a.peran, a.status_akun FROM akun_pengguna a WHERE a.email = 'google-new@auth.example.test'");
  $account = $read->fetch(PDO::FETCH_ASSOC);
  echo json_encode(['newGoogleAccountHasNoPassword' => $account && $account['hash_kata_sandi'] === null,
    'consentRecorded' => $account && $account['versi_persetujuan_privasi'] === $fixture['settings']['policyVersion']
      && $account['waktu_persetujuan_privasi'] !== null,
    'activeCustomer' => $account && $account['peran'] === 'CUSTOMER' && $account['status_akun'] === 'AKTIF',
    'linkedIdentities' => (int) $connection->query('SELECT COUNT(*) FROM identitas_eksternal')->fetchColumn()], JSON_THROW_ON_ERROR);
}
elseif ($command === 'expire-email-change')
{
  $connection->exec("UPDATE kode_verifikasi c JOIN akun_pengguna a ON a.id = c.akun_pengguna_id
    SET c.dibuat_pada = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 61 SECOND),
      c.waktu_kedaluwarsa = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)
    WHERE a.email = 'changed@auth.example.test' AND c.tujuan_verifikasi = 'VERIFIKASI_PERUBAHAN_EMAIL'
      AND c.waktu_digunakan IS NULL");
  echo '{}';
}
elseif ($command === 'address-counts')
{
  $read = $connection->query("SELECT COUNT(*) AS total, SUM(a.status_aktif = 1) AS active
    FROM alamat_pengguna a JOIN akun_pengguna u ON u.id = a.akun_pengguna_id
    WHERE u.email = 'customer@auth.example.test'");
  echo json_encode($read->fetch(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
}
elseif ($command === 'staff-backup-fixture')
{
  $bundle = RylvaGreen\Domain\Accounts\Services\StaffMfaService::createBackupCodes();
  $update = $connection->prepare("UPDATE akun_pengguna SET hash_kode_cadangan_mfa = ?,
    waktu_terkunci_hingga = NULL WHERE email = 'superadmin@auth.example.test' AND peran = 'SUPERADMIN'");
  $update->execute([json_encode($bundle['hashes'], JSON_THROW_ON_ERROR)]);
  // Private test-runner response; never copied into the public verification report.
  echo json_encode(['code' => $bundle['codes'][0]], JSON_THROW_ON_ERROR);
}
elseif ($command === 'expire-registration-cooldown')
{
  $connection->exec("UPDATE kode_verifikasi SET dibuat_pada = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 61 SECOND)
    WHERE tujuan_verifikasi = 'VERIFIKASI_EMAIL_REGISTRASI'");
  echo json_encode(['updated' => true], JSON_THROW_ON_ERROR);
}
elseif ($command === 'deliver')
{
  $outbox = new AuthMailOutbox($connection, new SecretBoxCrypto($fixture['settings']['appKey']));
  $count = 0;
  while ($count < 20 && $outbox->deliverNext(new AuthFixtureMailTransport($fixture['directory']), 'auth.example.test'))
  {
    $count++;
  }
  echo json_encode(['processed' => $count], JSON_THROW_ON_ERROR);
}
elseif ($command === 'recovery-counts')
{
  echo json_encode([
    'accounts' => (int) $connection->query('SELECT COUNT(*) FROM akun_pengguna')->fetchColumn(),
    'challenges' => (int) $connection->query("SELECT COUNT(*) FROM kode_verifikasi
      WHERE tujuan_verifikasi = 'PEMULIHAN_KATA_SANDI'")->fetchColumn(),
    'messages' => (int) $connection->query("SELECT COUNT(*) FROM antrean_keluar
      WHERE kode_templat_notifikasi = 'N_02'")->fetchColumn(),
  ], JSON_THROW_ON_ERROR);
}
elseif ($command === 'totp')
{
  // Captured privately by the test runner; never included in the test report.
  echo (new TotpMfaService())->code($fixture['totpSecret'], time());
}
elseif ($command === 'poll-fixture-payments')
{
  require __DIR__ . '/midtrans-sandbox.php';
  $connection->exec("UPDATE percobaan_pembayaran_pesanan SET diperbarui_pada = TIMESTAMPADD(MINUTE, -2, UTC_TIMESTAMP())
    WHERE nama_penyedia_gateway = 'MIDTRANS_SANDBOX' AND status_percobaan IN ('DIBUAT', 'MENUNGGU')");
  $gateway = checkoutFixtureGateway($fixture['directory']);
  $result = (new PaymentConfirmationAlgorithm($connection, $gateway))->reconcile(4);
  $result['refundsChecked'] = (new MidtransRefundService($connection, $gateway))->poll(null, 4);
  echo json_encode($result, JSON_THROW_ON_ERROR);
}
elseif ($command === 'reset-rate-fixture')
{
  $connection->exec('DELETE FROM batas_laju_permintaan');
  echo '{}';
}
elseif ($command === 'inspect')
{
  $rows = $connection->query("SELECT email, status_akun, hash_kata_sandi, versi_persetujuan_privasi, waktu_persetujuan_privasi
    FROM akun_pengguna WHERE email = 'registered@auth.example.test'")->fetchAll(PDO::FETCH_ASSOC);
  $payloads = $connection->query("SELECT muatan_data_json FROM antrean_keluar WHERE status_pengiriman_pesan = 'TERKIRIM'")->fetchAll(PDO::FETCH_COLUMN);
  $safe = array_reduce($payloads, static fn (bool $result, string $payload): bool => $result && !str_contains($payload, 'encrypted'), true);
  echo json_encode(['registeredCount' => count($rows), 'registeredActive' => ($rows[0]['status_akun'] ?? '') === 'AKTIF',
    'consentVersionRecorded' => ($rows[0]['versi_persetujuan_privasi'] ?? '') === $fixture['settings']['policyVersion']
      && !empty($rows[0]['waktu_persetujuan_privasi']),
    'passwordHashed' => str_starts_with($rows[0]['hash_kata_sandi'] ?? '', '$argon2id$')
      || str_starts_with($rows[0]['hash_kata_sandi'] ?? '', 'rg-bcrypt-sha384:'), 'deliveredSecretsCleared' => $safe,
    'otpAbsentFromStoredSubjects' => (int) $connection->query("SELECT COUNT(*) FROM antrean_keluar
      WHERE subjek_pesan REGEXP '[0-9]{6}'")->fetchColumn() === 0], JSON_THROW_ON_ERROR);
}
elseif ($command === 'outbox-recovery')
{
  $outbox = new AuthMailOutbox($connection, new SecretBoxCrypto($fixture['settings']['appKey']));
  $account = $connection->query("SELECT id, email FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
  $id = $outbox->enqueue($account, 'N_17', 'Local retry fixture', 'Private fixture body', 'local-retry-fixture');
  $failing = new class implements \RylvaGreen\Infrastructure\Mail\MailTransportInterface
  {
    public function send(string $recipient, string $subject, string $body, string $messageId, ?string $htmlBody = null): void
    {
      throw new RuntimeException('Private fixture provider detail');
    }
  };
  $outbox->deliverNext($failing, 'auth.example.test');
  $read = $connection->prepare('SELECT status_pengiriman_pesan, pesan_kesalahan_terakhir,
    waktu_percobaan_berikutnya > UTC_TIMESTAMP() AS retryDelayed FROM antrean_keluar WHERE id = ?');
  $read->execute([$id]);
  $failed = $read->fetch(PDO::FETCH_ASSOC);
  $update = $connection->prepare('UPDATE antrean_keluar SET waktu_percobaan_berikutnya = UTC_TIMESTAMP() WHERE id = ?');
  $update->execute([$id]);
  $outbox->deliverNext(new AuthFixtureMailTransport($fixture['directory']), 'auth.example.test');
  $read->execute([$id]);
  $retried = $read->fetch(PDO::FETCH_ASSOC);
  $expiredId = $outbox->enqueue($account, 'N_01', 'Expired local fixture', 'Expired secret', 'local-expired-fixture', null, time() - 1);
  $outbox->deliverNext(new AuthFixtureMailTransport($fixture['directory']), 'auth.example.test');
  $read->execute([$expiredId]);
  $expired = $read->fetch(PDO::FETCH_ASSOC);
  echo json_encode([
    'retryDelayed' => $failed['status_pengiriman_pesan'] === 'GAGAL_SEMENTARA' && (bool) $failed['retryDelayed'],
    'providerDetailsHidden' => $failed['pesan_kesalahan_terakhir'] === 'AUTH_MAIL_DELIVERY_FAILED',
    'retryDelivered' => $retried['status_pengiriman_pesan'] === 'TERKIRIM',
    'expiredCancelled' => $expired['status_pengiriman_pesan'] === 'GAGAL_PERMANEN',
  ], JSON_THROW_ON_ERROR);
}
elseif ($command === 'audit-summary')
{
  $counts = [];
  foreach ($connection->query('SELECT kode_tindakan, hasil_tindakan, COUNT(*) AS total FROM log_audit
    GROUP BY kode_tindakan, hasil_tindakan')->fetchAll(PDO::FETCH_ASSOC) as $row)
  {
    $counts[$row['kode_tindakan'] . ':' . $row['hasil_tindakan']] = (int) $row['total'];
  }
  $chain = (new RylvaGreen\Domain\Audit\Services\AuditChainVerifier($connection))->verify();
  echo json_encode(['counts' => $counts, 'chainValid' => $chain['valid'], 'chainChecked' => $chain['checked'],
    'addresses' => $connection->query('SELECT DISTINCT alamat_ip_pelaku FROM log_audit')->fetchAll(PDO::FETCH_COLUMN),
    'successActors' => array_map('intval', $connection->query("SELECT DISTINCT pelaku_akun_id FROM log_audit
      WHERE hasil_tindakan = 'BERHASIL' AND kode_tindakan IN ('STAFF_ACCOUNT_DEACTIVATED', 'STAFF_ACCOUNT_REACTIVATED',
        'STAFF_INVITATION_CREATED', 'STAFF_INVITATION_REISSUED', 'STAFF_INVITATION_REVOKED', 'STAFF_MFA_RESET')")->fetchAll(PDO::FETCH_COLUMN)),
    'emailLeaks' => (int) $connection->query("SELECT COUNT(*) FROM log_audit
      WHERE CAST(nilai_sebelum_json AS CHAR) LIKE '%example.test%' OR CAST(nilai_sesudah_json AS CHAR) LIKE '%example.test%'
        OR alasan_tindakan LIKE '%example.test%'")->fetchColumn()], JSON_THROW_ON_ERROR);
}
else
{
  throw new InvalidArgumentException('Unknown local fixture command.');
}
