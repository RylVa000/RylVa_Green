<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\StaffEnrollmentService;
use RylvaGreen\Domain\Accounts\Services\SuperAdminRecoveryService;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$crypto = new SecretBoxCrypto($fixture['settings']['appKey']);
$outbox = new AuthMailOutbox($connection, $crypto);
$enrollment = new StaffEnrollmentService($connection, $crypto, new PasswordPolicy(static fn (): bool => false),
  $outbox, $fixture['settings']['sessionSecret'], 'https://auth.example.test');
$service = new SuperAdminRecoveryService($connection, $enrollment, $outbox,
  $fixture['settings']['sessionSecret'], 'https://auth.example.test');
$checks = [];
$check = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$rejects = static function (callable $operation, string $code) use ($check): void
{
  try
  {
    $operation();
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $code, 'Recovery refuses ' . $code);
    return;
  }
  throw new RuntimeException('Expected recovery refusal: ' . $code);
};
$actor = $connection->query("SELECT * FROM akun_pengguna WHERE peran = 'SUPERADMIN'")->fetch(PDO::FETCH_ASSOC);
$actorId = (int) $actor['id'];
$credentialProof = $service->passwordProof($actor['hash_kata_sandi']);
$rejects(static fn () => $service->issue($actorId, $credentialProof), 'SECOND_APPROVER_REQUIRED');
$connection->exec("INSERT INTO akun_pengguna (peran, email, nama_lengkap, hash_kata_sandi,
  rahasia_mfa_terenkripsi, status_mfa_aktif, status_akun)
  SELECT 'SUPERADMIN', 'recovery-owner@auth.example.test', 'Recovery Owner', hash_kata_sandi,
    rahasia_mfa_terenkripsi, 1, 'AKTIF' FROM akun_pengguna WHERE id = " . $actorId);
$targetId = (int) $connection->lastInsertId();
$rejects(static fn () => $service->issue($targetId, 'old-proof'), 'AUTHENTICATION_REQUIRED');
$issued = $service->issue($targetId, $credentialProof);
$read = $connection->prepare('SELECT muatan_data_json FROM antrean_keluar WHERE id = ?');
$read->execute([$issued['messageId']]);
$payload = json_decode($read->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
$private = json_decode($crypto->decrypt($payload['encrypted']), true, 16, JSON_THROW_ON_ERROR);
preg_match('/\b[0-9]{6}\b/', $private['body'], $matches);
$code = $matches[0];
$proof = $issued['proof'];
$reason = 'Autentikator perangkat hilang pada fixture lokal';
$rejects(static fn () => $service->request($proof, '000000', $reason), 'RECOVERY_PROOF_INVALID');
$rejects(static fn () => $service->request([...$proof, 'expiresAt' => time() - 1], $code, $reason), 'RECOVERY_PROOF_INVALID');
$rejects(static fn () => $service->request([...$proof, 'attempts' => 6], $code, $reason), 'RECOVERY_PROOF_INVALID');
$id = $service->request($proof, $code, $reason);
$check($service->request($proof, $code, $reason) === $id, 'A duplicate verified request reuses the pending approval');
$check(count($service->pending()) === 1, 'Only one active request is listed');
$command = ['requestId' => $id, 'reason' => 'Identitas pemilik diperiksa melalui prosedur terpisah',
  'currentPassword' => $fixture['password'], 'identityVerified' => true];
$targetActor = ['id' => $targetId, 'peran' => 'SUPERADMIN'];
$rejects(static fn () => $service->decide($targetActor, $command, true), 'SECOND_APPROVER_REQUIRED');
$rejects(static fn () => $service->decide(['id' => $actorId, 'peran' => 'ADMIN'], $command, true), 'ACCESS_DENIED');
$rejects(static fn () => $service->decide($actor, [...$command, 'currentPassword' => 'wrong-password'], true), 'REAUTHENTICATION_REQUIRED');
$rejects(static fn () => $service->decide($actor, [...$command, 'identityVerified' => false], true), 'VALIDATION_FAILED');
$service->decide($actor, $command, false);
$check((int) $connection->query('SELECT status_mfa_aktif FROM akun_pengguna WHERE id = ' . $targetId)->fetchColumn() === 1,
  'Rejecting preserves the target credentials');
$rejects(static fn () => $service->decide($actor, $command, true), 'RECOVERY_UNAVAILABLE');
$id = $service->request($proof, $code, $reason);
$connection->exec("UPDATE persetujuan_operasi_sensitif SET dibuat_pada = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 25 HOUR) WHERE id = " . $id);
$rejects(static fn () => $service->decide($actor, [...$command, 'requestId' => $id], true), 'RECOVERY_UNAVAILABLE');
$id = $service->request($proof, $code, $reason);
$result = $service->decide($actor, [...$command, 'requestId' => $id], true);
$target = $connection->query('SELECT * FROM akun_pengguna WHERE id = ' . $targetId)->fetch(PDO::FETCH_ASSOC);
$check($target['status_akun'] === 'BELUM_TERVERIFIKASI' && !$target['status_mfa_aktif']
  && $target['hash_kata_sandi'] === null && $target['rahasia_mfa_terenkripsi'] === null,
  'Approval clears old credentials and requires full re-enrollment');
$check($result['messageId'] > 0 && $service->pending() === [], 'Approval queues an activation link and leaves no active request');
$approval = $connection->query('SELECT * FROM persetujuan_operasi_sensitif WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
$check((int) $approval['penyetuju_kedua_akun_id'] !== (int) $approval['pengaju_akun_id']
  && $approval['status_persetujuan'] === 'DISETUJUI_DAN_DIEKSEKUSI', 'The recorded requester and approver are distinct accounts');
$rejects(static fn () => $service->decide($actor, [...$command, 'requestId' => $id], true), 'RECOVERY_UNAVAILABLE');
$check((new AuditChainVerifier($connection))->verify()['valid'], 'Recovery operations preserve the audit chain');
$report = ['passed' => true, 'count' => count($checks), 'checks' => $checks,
  'realEmailSent' => false, 'productionDatabaseTouched' => false];
$engine = str_contains($fixture['database'], '_mariadb_') ? 'mariadb' : 'mysql';
file_put_contents($fixture['root'] . '/storage/reports/foundation/superadmin-recovery-' . $engine . '.json',
  json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks)], JSON_THROW_ON_ERROR) . PHP_EOL;
