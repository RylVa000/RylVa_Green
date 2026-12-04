<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\CustomerAddressService;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Settings\SystemParameterCatalog;
use RylvaGreen\Domain\Settings\SystemParameterService;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Security\TotpMfaService;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$service = new SystemParameterService($connection, $fixture['settings']);
$catalog = new SystemParameterCatalog();
$checks = [];
$check = static function (bool $passed, string $message) use (&$checks): void
{
  if (!$passed)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$reject = static function (callable $operation, string $code) use ($check): void
{
  try
  {
    $operation();
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $code, 'Expected rejection: ' . $code);
    return;
  }
  throw new RuntimeException('Expected rejection was not raised: ' . $code);
};
$actor = $connection->query("SELECT id, peran FROM akun_pengguna WHERE peran = 'SUPERADMIN' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$admin = $connection->query("SELECT id, peran FROM akun_pengguna WHERE peran = 'ADMIN' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$auditCount = static fn (): int => (int) $connection->query('SELECT COUNT(*) FROM vw_log_audit')->fetchColumn();
$snapshot = $service->list()['parameters'];
$check(count($snapshot) === 46 && count(array_filter($snapshot, static fn (array $item): bool => !$item['readonly'])) === 28,
  'All definitions are server controlled; only 28 operational parameters are editable');
$check($auditCount() === 0 && (int) $connection->query('SELECT COUNT(*) FROM pengaturan_sistem')->fetchColumn() === 0,
  'Reading an empty registry does not mutate settings or audit');
$check($service->initialize()['initializedCount'] === 46 && $auditCount() === 1, 'Initialization stores 46 defaults with one atomic audit entry');
$check($service->initialize()['initializedCount'] === 0 && $auditCount() === 1, 'Repeated initialization preserves existing rows without duplicate audit');
$read = static function (string $code) use ($service): array
{
  foreach ($service->list()['parameters'] as $item)
  {
    if ($item['code'] === $code)
    {
      return $item;
    }
  }
  throw new RuntimeException('Missing test parameter.');
};
$change = static fn (string $code, array $values): array => ['code' => $code, 'values' => $values, 'expectedVersion' => $read($code)['version']];
$input = static fn (array $changes, array $extra = []): array => [
  'changes' => $changes, 'reason' => 'Controlled local parameter test', 'reference' => 'TEST-SETTINGS',
  'currentPassword' => $fixture['password'], 'reviewed' => true, ...$extra,
];
$reject(static fn () => $service->save($admin, $input([$change('P-22', ['units' => 6])])), 'ACCESS_DENIED');
$reject(static fn () => $service->save($actor, $input([$change('P-22', ['units' => 6])], ['currentPassword' => 'incorrect'])), 'REAUTHENTICATION_REQUIRED');
$reject(static fn () => $service->save($actor, $input([['code' => 'P-47', 'values' => [], 'expectedVersion' => 0]])), 'PARAMETER_UNKNOWN');
$reject(static fn () => $service->save($actor, $input([$change('P-28', $catalog->baseline('P-28'))])), 'PARAMETER_READ_ONLY');
$reject(static fn () => $service->save($actor, $input([$change('P-22', ['units' => '6'])])), 'PARAMETER_INVALID');
$reject(static fn () => $service->save($actor, $input([$change('P-22', ['units' => -1])])), 'PARAMETER_INVALID');
$reject(static fn () => $service->save($actor, $input([$change('P-22', ['units' => 1.5])])), 'PARAMETER_INVALID');
$reject(static fn () => $service->save($actor, $input([$change('P-22', ['units' => 1000000001])])), 'PARAMETER_INVALID');
$reject(static fn () => $service->save($actor, $input([$change('P-22', ['units' => 6, 'role' => 'SUPERADMIN'])])), 'PARAMETER_INVALID');
$reject(static fn () => $service->save($actor, $input([$change('P-05', ['perProduct' => 6])])), 'PARAMETER_INVALID');
$reject(static fn () => $service->save($actor, $input([$change('P-22', ['units' => 6]), $change('P-22', ['units' => 7])])), 'PARAMETER_INVALID');
$reject(static fn () => $service->save($actor, $input([$change('P-22', ['units' => 6])], ['reason' => 'no'])), 'PARAMETER_REASON_REQUIRED');
$reject(static fn () => $service->save($actor, $input([$change('P-22', ['units' => 6]), $change('P-05', ['perProduct' => 51, 'perOrder' => 50])])), 'PARAMETER_INVALID');
$check($read('P-22')['values']['units'] === 5, 'A rejected batch leaves every setting unchanged');
$reject(static fn () => $service->save($actor, $input([$change('P-09', ['open' => '08:00', 'close' => '19:00'])])), 'PARAMETER_INVALID');
$reject(static fn () => $service->save($actor, $input([$change('P-08', [...$catalog->baseline('P-08'), 'morningStart' => '25:00'])])), 'PARAMETER_INVALID');
$previousAudit = $auditCount();
$slots = [...$catalog->baseline('P-08'), 'eveningEnd' => '21:00'];
$result = $service->save($actor, $input([$change('P-08', $slots), $change('P-09', ['open' => '08:00', 'close' => '21:00'])]));
$check($result['updatedCount'] === 2 && $auditCount() === $previousAudit + 1, 'Related slot and operating-hour changes commit as one audited batch');
$oldVersion = $read('P-22')['version'];
$service->save($actor, $input([$change('P-22', ['units' => 6])]));
$service->save($actor, $input([$change('P-22', ['units' => 5])]));
$check($read('P-22')['version'] === $oldVersion + 2, 'Revisions remain monotonic when a value returns to its original value');
$reject(static fn () => $service->save($actor, $input([['code' => 'P-22', 'values' => ['units' => 7], 'expectedVersion' => $oldVersion]])), 'PARAMETER_CONFLICT');
$reject(static fn () => $service->save($actor, $input([$change('P-22', ['units' => 5])])), 'PARAMETER_UNCHANGED');
$reject(static fn () => $service->save($actor, $input([$change('P-01', ['minutes' => 30])], ['mfaCode' => 'abcdef'])), 'PARAMETER_MFA_REQUIRED');
$code = (new TotpMfaService())->code($fixture['totpSecret'], time());
$service->save($actor, $input([$change('P-01', ['minutes' => 30])], ['mfaCode' => $code]));
$check($read('P-01')['values']['minutes'] === 30, 'A sensitive payment-window change requires real password and TOTP proof');
$reject(static fn () => $service->save($actor, $input([$change('P-01', ['minutes' => 40])], ['mfaCode' => $code])), 'PARAMETER_MFA_REQUIRED');
$clearCounter = $connection->prepare('UPDATE akun_pengguna SET counter_mfa_terakhir = NULL WHERE id = ?');
$clearCounter->execute([$actor['id']]);
$beforeFailure = $read('P-01');
$beforeAudit = $auditCount();
$connection->exec("CREATE TRIGGER test_parameter_audit_failure AFTER INSERT ON log_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Controlled fixture failure'");
try
{
  $service->save($actor, $input([$change('P-01', ['minutes' => 40])], ['mfaCode' => $code]));
  throw new RuntimeException('The controlled audit failure was ignored.');
}
catch (PDOException)
{
  $check($read('P-01')['version'] === $beforeFailure['version'] && $auditCount() === $beforeAudit,
    'Audit failure rolls back parameter rows and the audit entry');
  $check($connection->query('SELECT counter_mfa_terakhir FROM akun_pengguna WHERE id = ' . (int) $actor['id'])->fetchColumn() === null,
    'Audit rollback also preserves the unused TOTP counter');
}
finally
{
  $connection->exec('DROP TRIGGER test_parameter_audit_failure');
}
$clearCounter->execute([$actor['id']]);
$code = (new TotpMfaService())->code($fixture['totpSecret'], time());
$service->save($actor, $input([$change('P-26', ['addresses' => 2])], ['mfaCode' => $code]));
$store = new SystemParameterStore($connection);
$check($store->value('P-26')['addresses'] === 2, 'The runtime reader returns the saved address limit');
$customerId = (int) $connection->query("SELECT id FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetchColumn();
$addresses = new CustomerAddressService($connection);
$address = ['label' => 'Pengujian', 'recipient' => 'Penguji Parameter', 'recipientPhone' => '08123456789',
  'street' => 'Jalan Pengujian Nomor 10', 'village' => 'Kelurahan Uji', 'district' => 'Kecamatan Uji',
  'city' => 'Kota Uji', 'province' => 'Provinsi Uji', 'postcode' => '12345'];
for ($index = 0; $index < 2; $index++)
{
  $version = (int) $connection->query('SELECT versi_profil FROM akun_pengguna WHERE id = ' . $customerId)->fetchColumn();
  $addresses->mutate($customerId, 'address', [...$address, 'expectedVersion' => $version]);
}
$version = (int) $connection->query('SELECT versi_profil FROM akun_pengguna WHERE id = ' . $customerId)->fetchColumn();
$reject(static fn () => $addresses->mutate($customerId, 'address', [...$address, 'expectedVersion' => $version]), 'ADDRESS_LIMIT');
$check(count($addresses->list($customerId)) === 2, 'The actual address service enforces the changed P-26 limit');
$clearCounter->execute([$actor['id']]);
$code = (new TotpMfaService())->code($fixture['totpSecret'], time());
$service->save($actor, $input([$change('P-23', ['units' => 1])], ['mfaCode' => $code]));
$connection->exec("INSERT INTO kategori_produk (kode_kategori, nama_kategori, slug_kategori, kelompok_domain)
  VALUES ('PARAMETER-TEST', 'Pengujian Parameter', 'parameter-test', 'TANAMAN_HIAS')");
$categoryId = (int) $connection->lastInsertId();
$connection->exec("INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi, status_aktif)
  VALUES ('PARAMETER-TEST', 'Lokasi Pengujian Parameter', 'AKTIF')");
$locationId = (int) $connection->lastInsertId();
$createProduct = $connection->prepare('INSERT INTO produk
  (sku, nama_produk, slug_produk, kategori_utama_id, deskripsi_produk, memiliki_varian, wajib_pencatatan_batch,
   harga_dasar_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter)
  VALUES (?, ?, ?, ?, ?, 0, 0, 25000, 500, 100, 100, 200)');
$createProduct->execute(['PARAMETER-TEST', 'Produk Pengujian Parameter', 'parameter-test', $categoryId, 'Fixture terisolasi']);
$productId = (int) $connection->lastInsertId();
$ledger = new StockLedgerService($connection);
$movement = ['productId' => $productId, 'locationId' => $locationId, 'type' => 'PENYESUAIAN',
  'delta' => 2, 'referenceType' => 'PENGUJIAN', 'idempotencyKey' => 'parameter-adjustment-test',
  'reason' => 'Pengujian batas penyesuaian parameter'];
$reject(static fn () => $ledger->record($movement), 'STOCK_APPROVAL_REQUIRED');
$check($ledger->record([...$movement, 'delta' => 1])['balanceAfter'] === 1,
  'The actual stock ledger enforces the changed P-23 threshold without accepting an arbitrary approver');
$history = $service->history()['entries'];
$check(count($history) > 1 && $history[0]['after']['changes'][0]['code'] === 'P-23', 'History exposes persisted before/after values and revisions');
$setRaw = $connection->prepare('UPDATE pengaturan_sistem SET nilai_parameter_json = ? WHERE kode_register_parameter = ?');
$connection->beginTransaction();
try
{
  $setRaw->execute(['{"units":9}', 'P-22']);
  $legacy = $read('P-22');
  $check($legacy['version'] === 0 && $store->value('P-22')['units'] === 9,
    'Legacy value objects remain readable without rewriting their stored values');
  $setRaw->execute(['{"version":1,"values":{"units":"invalid"}}', 'P-22']);
  $reject(static fn () => $store->value('P-22'), 'PARAMETER_CONFIGURATION_INVALID');
  $setRaw->execute(['{"version":1,"values":{"units":5}}', 'P-22']);
  $connection->exec("UPDATE pengaturan_sistem SET kode_register_parameter = 'P-99' WHERE kode_register_parameter = 'P-22'");
  $reject(static fn () => $store->value('P-22'), 'PARAMETER_CONFIGURATION_INVALID');
  $reject(static fn () => $service->list(), 'PARAMETER_CONFIGURATION_INVALID');
}
finally
{
  $connection->rollBack();
}
$connection->beginTransaction();
try
{
  $setRaw->execute(['{"version":2,"values":{"minutes":1}}', 'P-01']);
  $reject(static fn () => $service->list(), 'PARAMETER_CONFIGURATION_INVALID');
}
finally
{
  $connection->rollBack();
}
$rawAudit = json_encode($connection->query('SELECT nilai_sebelum_json, nilai_sesudah_json FROM vw_log_audit')->fetchAll(PDO::FETCH_ASSOC));
$check(!str_contains($rawAudit, $fixture['password']) && !str_contains($rawAudit, $fixture['totpSecret']), 'Audit never stores password or MFA secrets');
$check((new AuditChainVerifier($connection))->verify()['valid'], 'The complete audit chain remains valid after updates and rejections');
echo json_encode(['passed' => true, 'count' => count($checks), 'checks' => $checks,
  'realProvidersUsed' => false, 'hostingOperations' => 0], JSON_THROW_ON_ERROR) . PHP_EOL;
