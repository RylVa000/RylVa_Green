<?php
declare(strict_types=1);

use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Catalog\TaxonomyService;
use RylvaGreen\Http\HttpException;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$service = new TaxonomyService($connection);
if (($argv[1] ?? '') === '--worker')
{
  $job = json_decode(file_get_contents($fixture['directory'] . '/taxonomy-race.json'), true, 16, JSON_THROW_ON_ERROR);
  try
  {
    $service->mutate($job['actor'], $job['sessionHash'], 'save', [...$job['input'], 'description' => 'Worker ' . $argv[2]]);
    echo 'SAVED';
  }
  catch (HttpException $error)
  {
    echo $error->errorCode;
  }
  exit;
}
$checks = [];
$check = static function (bool $passed, string $message) use (&$checks, $fixture): void
{
  if (!$passed)
  {
    file_put_contents($fixture['directory'] . '/taxonomy-failure.json', json_encode(['failedCheck' => $message, 'completed' => count($checks)], JSON_THROW_ON_ERROR));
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
    $check($error->errorCode === $code, 'Rejected: ' . $code);
    return;
  }
  throw new RuntimeException('Expected ' . $code);
};
$accounts = array_column($connection->query('SELECT * FROM akun_pengguna')->fetchAll(PDO::FETCH_ASSOC), null, 'peran');
$owner = $accounts['SUPERADMIN'];
$admin = $accounts['ADMIN'];
$customer = $accounts['CUSTOMER'];
$makeSession = static function (array $actor, bool $verified = true) use ($connection): string
{
  $sessionHash = hash('sha256', random_bytes(32));
  $read = $connection->prepare("INSERT INTO sesi_login (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi,
    token_csrf_sesi, alamat_ip_awal, prefiks_ip_terakhir, hash_agen_pengguna, status_mfa_terverifikasi,
    waktu_kedaluwarsa) VALUES (?, ?, 'STAF', ?, '127.0.0.1', '127.0.0.0', ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE))");
  $read->execute([$sessionHash, $actor['id'], bin2hex(random_bytes(32)), hash('sha256', 'Fixture'), (int) $verified]);
  return $sessionHash;
};
$sessionHash = $makeSession($owner);
$adminSession = $makeSession($admin);
$pendingSession = $makeSession($owner, false);
$category = ['kind' => 'categories', 'name' => 'Kategori Uji', 'code' => 'KATEGORI_UJI', 'slug' => 'kategori-uji',
  'domain' => 'TANAMAN_HIAS', 'parent' => '', 'position' => 0, 'description' => 'Deskripsi uji', 'active' => true, 'reason' => 'Pengujian kategori'];
$attribute = ['kind' => 'attributes', 'name' => 'Ukuran Uji', 'code' => 'UKURAN_UJI', 'type' => 'PILIHAN_TUNGGAL',
  'unit' => 'cm', 'variant' => true, 'filterable' => true, 'active' => false, 'position' => 0, 'reason' => 'Pengujian atribut'];
$read = static fn (string $kind, string $id): array => $service->read($owner, $sessionHash, ['kind' => $kind, 'id' => $id])['item'];
$save = static function (array $input) use ($service, $owner, $sessionHash, $read): array
{
  if (isset($input['id']))
  {
    $input['expectedVersion'] = $read($input['kind'], (string) $input['id'])['version'];
  }
  return $service->mutate($owner, $sessionHash, 'save', $input);
};
$beforeCount = (int) $connection->query('SELECT COUNT(*) FROM vw_log_audit')->fetchColumn();
$service->read($owner, $sessionHash, []);
$check((int) $connection->query('SELECT COUNT(*) FROM vw_log_audit')->fetchColumn() === $beforeCount, 'Listing never seeds data or writes audit');
$reject(static fn () => $service->read($customer, $sessionHash, []), 'ACCESS_DENIED');
$reject(static fn () => $service->read($owner, $adminSession, []), 'AUTHENTICATION_REQUIRED');
$reject(static fn () => $service->mutate($owner, $pendingSession, 'save', $category), 'AUTHENTICATION_REQUIRED');
$reject(static fn () => $save([...$category, 'role' => 'SUPERADMIN']), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$category, 'domain' => 'INVALID']), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$category, 'active' => 'true']), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$category, 'position' => -1]), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$category, 'reason' => '']), 'VALIDATION_FAILED');
$result = $save($category);
$categoryId = $result['id'];
$check($read('categories', $categoryId)['name'] === $category['name'], 'Category persists with canonical domain/code/slug');
$reject(static fn () => $save($category), 'TAXONOMY_DUPLICATE');
$childId = $save([...$category, 'name' => 'Anak Uji', 'code' => 'ANAK_UJI', 'slug' => 'anak-uji', 'parent' => $categoryId])['id'];
$reject(static fn () => $save([...$category, 'id' => $categoryId, 'parent' => $childId]), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$category, 'id' => $categoryId, 'active' => false]), 'TAXONOMY_IN_USE');
$reject(static fn () => $service->mutate($owner, $sessionHash, 'delete', ['kind' => 'categories', 'id' => $categoryId,
  'expectedVersion' => $read('categories', $categoryId)['version'], 'reason' => 'Hapus induk uji']), 'TAXONOMY_IN_USE');
$staleInput = [...$category, 'id' => $categoryId, 'expectedVersion' => $read('categories', $categoryId)['version']];
$save([...$category, 'id' => $categoryId, 'description' => 'Perubahan pertama']);
$save([...$category, 'id' => $categoryId]);
$reject(static fn () => $service->mutate($owner, $sessionHash, 'save', $staleInput), 'TAXONOMY_CONFLICT');
$check($service->read($admin, $adminSession, ['kind' => 'categories'])['total'] >= 2, 'Admin and SuperAdmin can manage the same database definitions');
$reject(static fn () => $service->read($owner, $sessionHash, ['page' => -1]), 'VALIDATION_FAILED');
$reject(static fn () => $service->read($owner, $sessionHash, ['kind' => "categories' OR 1=1"]), 'VALIDATION_FAILED');
$reject(static fn () => $service->read($owner, $sessionHash, ['q' => ['bad']]), 'VALIDATION_FAILED');
$check($service->read($owner, $sessionHash, ['q' => "%' OR 1=1 --"])['total'] === 0, 'Search input is a literal bound value');
$reject(static fn () => $save([...$attribute, 'active' => true]), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$attribute, 'type' => 'ANGKA_BULAT']), 'VALIDATION_FAILED');
$attributeId = $save($attribute)['id'];
$option = ['kind' => 'attributes', 'id' => $attributeId, 'code' => 'KECIL', 'name' => 'Kecil',
  'active' => true, 'position' => 0, 'reason' => 'Pilihan ukuran kecil'];
$optionSave = static function (array $values) use ($service, $owner, $sessionHash, $read): array
{
  return $service->mutate($owner, $sessionHash, 'option-save', [...$values,
    'expectedVersion' => $read('attributes', (string) $values['id'])['version']]);
};
$optionSave($option);
$optionId = $read('attributes', $attributeId)['options'][0]['id'];
$save([...$attribute, 'id' => $attributeId, 'active' => true]);
$check($read('attributes', $attributeId)['active'], 'A choice attribute activates only after an active controlled choice exists');
$reject(static fn () => $optionSave([...$option, 'optionId' => $optionId, 'active' => false]), 'TAXONOMY_IN_USE');
$reject(static fn () => $optionSave($option), 'TAXONOMY_DUPLICATE');
$reject(static fn () => $save([...$attribute, 'id' => $attributeId, 'type' => 'TEKS_PENDEK', 'variant' => false]), 'TAXONOMY_IN_USE');
$otherAttribute = $save([...$attribute, 'name' => 'Warna Uji', 'code' => 'WARNA_UJI'])['id'];
$reject(static fn () => $optionSave([...$option, 'id' => $otherAttribute, 'optionId' => $optionId]), 'TAXONOMY_NOT_FOUND');
$connection->prepare("INSERT INTO produk (sku, nama_produk, slug_produk, kategori_utama_id, deskripsi_produk,
  harga_dasar_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter)
  VALUES ('TAXONOMY-TEST', 'Produk Uji', 'produk-taxonomy-uji', ?, 'Uji', 1000, 10, 10, 10, 10)")->execute([$childId]);
$productId = $connection->lastInsertId();
$connection->prepare('INSERT INTO relasi_produk_kategori (produk_id, kategori_produk_id) VALUES (?, ?)')->execute([$productId, $categoryId]);
$connection->prepare('INSERT INTO nilai_atribut_produk (produk_id, atribut_produk_id, pilihan_atribut_produk_id) VALUES (?, ?, ?)')
  ->execute([$productId, $attributeId, $optionId]);
$variantAttribute = $save([...$attribute, 'name' => 'Varian Saja', 'code' => 'VARIAN_SAJA'])['id'];
$optionSave([...$option, 'id' => $variantAttribute]);
$variantOption = $read('attributes', $variantAttribute)['options'][0]['id'];
$connection->prepare("INSERT INTO varian_produk (produk_id, sku_varian, nama_varian, harga_rupiah, berat_gram,
  panjang_milimeter, lebar_milimeter, tinggi_milimeter) VALUES (?, 'TAX-VARIANT', 'Varian Uji', 1000, 10, 10, 10, 10)")->execute([$productId]);
$variantId = $connection->lastInsertId();
$connection->prepare('INSERT INTO nilai_atribut_varian (varian_produk_id, atribut_produk_id, pilihan_atribut_produk_id) VALUES (?, ?, ?)')
  ->execute([$variantId, $variantAttribute, $variantOption]);
$variantDetail = $read('attributes', $variantAttribute);
$check($variantDetail['usage']['total'] === 1 && $variantDetail['options'][0]['usage']['total'] === 1,
  'Variant-only attribute and choice references count toward product usage');
$reject(static fn () => $service->mutate($owner, $sessionHash, 'delete', ['kind' => 'attributes', 'id' => $variantAttribute,
  'expectedVersion' => $variantDetail['version'], 'reason' => 'Uji hapus atribut varian']), 'TAXONOMY_IN_USE');
$reject(static fn () => $service->mutate($owner, $sessionHash, 'option-delete', ['kind' => 'attributes', 'id' => $variantAttribute,
  'optionId' => $variantOption, 'expectedVersion' => $variantDetail['version'], 'reason' => 'Uji hapus pilihan varian']), 'TAXONOMY_IN_USE');
$check($read('categories', $categoryId)['usage']['total'] === 1 && $read('categories', $childId)['usage']['total'] === 1,
  'Both primary and secondary product categories count toward usage');
$reject(static fn () => $save([...$category, 'id' => $categoryId, 'slug' => 'tautan-baru']), 'TAXONOMY_IN_USE');
$byUsage = $service->read($owner, $sessionHash, ['kind' => 'attributes', 'sort' => 'usage']);
$check($byUsage['items'][0]['usageCount'] === 1, 'Usage sorting is performed over database references');
$reject(static fn () => $service->read($owner, $sessionHash, ['sort' => 'name; DROP TABLE produk']), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$category, 'id' => $childId, 'name' => 'Anak Uji', 'code' => 'ANAK_UJI', 'slug' => 'anak-uji', 'active' => false]), 'TAXONOMY_IN_USE');
$reject(static fn () => $save([...$attribute, 'id' => $attributeId, 'active' => false]), 'TAXONOMY_IN_USE');
$reject(static fn () => $save([...$attribute, 'id' => $attributeId, 'name' => 'Nama Pengganti', 'active' => true]), 'TAXONOMY_IN_USE');
$reject(static fn () => $optionSave([...$option, 'optionId' => $optionId, 'name' => 'Diganti']), 'TAXONOMY_IN_USE');
$connection->exec("CREATE TRIGGER test_taxonomy_audit_failure AFTER INSERT ON log_audit FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Controlled fixture failure'");
try
{
  foreach (['category', 'option', 'delete'] as $operation)
  {
    $before = $read('categories', $categoryId);
    $optionsBefore = $read('attributes', $attributeId)['options'];
    try
    {
      if ($operation === 'category')
      {
        $save([...$category, 'id' => $categoryId, 'name' => 'Must roll back']);
      }
      elseif ($operation === 'option')
      {
        $optionSave([...$option, 'name' => 'Besar', 'code' => 'BESAR']);
      }
      else
      {
        $service->mutate($owner, $sessionHash, 'delete', ['kind' => 'attributes', 'id' => $otherAttribute,
          'expectedVersion' => $read('attributes', $otherAttribute)['version'], 'reason' => 'Hapus untuk rollback']);
      }
      throw new RuntimeException('Audit failure was ignored');
    }
    catch (PDOException)
    {
      $check($read('categories', $categoryId)['version'] === $before['version']
        && $read('attributes', $attributeId)['options'] === $optionsBefore
        && $read('attributes', $otherAttribute)['name'] === 'Warna Uji', 'Audit failure rolls back ' . $operation);
    }
  }
}
finally
{
  $connection->exec('DROP TRIGGER test_taxonomy_audit_failure');
}
$raceInput = [...$category, 'id' => $categoryId, 'expectedVersion' => $read('categories', $categoryId)['version']];
file_put_contents($fixture['directory'] . '/taxonomy-race.json', json_encode(['actor' => $owner,
  'sessionHash' => $sessionHash, 'input' => $raceInput], JSON_THROW_ON_ERROR));
$workers = [];
foreach ([1, 2] as $workerNumber)
{
  $pipes = [];
  $process = proc_open([PHP_BINARY, __FILE__, '--worker', (string) $workerNumber],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
  fclose($pipes[0]);
  $workers[] = [$process, $pipes];
}
$outcomes = [];
foreach ($workers as [$process, $pipes])
{
  $outcomes[] = stream_get_contents($pipes[1]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $check(proc_close($process) === 0, 'Concurrent worker completed');
}
sort($outcomes);
$check($outcomes === ['SAVED', 'TAXONOMY_CONFLICT'], 'Two concurrent writers produce one save and one conflict');
unlink($fixture['directory'] . '/taxonomy-race.json');
$deleted = $service->mutate($owner, $sessionHash, 'delete', ['kind' => 'attributes', 'id' => $otherAttribute,
  'expectedVersion' => $read('attributes', $otherAttribute)['version'], 'reason' => 'Hapus atribut kosong']);
$check($deleted['deleted'], 'Unused definitions can be deleted with audit');
$reject(static fn () => $read('attributes', $otherAttribute), 'TAXONOMY_NOT_FOUND');
$unusedId = $save([...$attribute, 'name' => 'Pilihan Bebas', 'code' => 'PILIHAN_BEBAS'])['id'];
$optionSave([...$option, 'id' => $unusedId]);
$unused = $read('attributes', $unusedId);
$service->mutate($owner, $sessionHash, 'option-delete', ['kind' => 'attributes', 'id' => $unusedId,
  'optionId' => $unused['options'][0]['id'], 'expectedVersion' => $unused['version'], 'reason' => 'Hapus pilihan belum dipakai']);
$check($read('attributes', $unusedId)['options'] === [], 'An unused choice on an inactive attribute can be deleted');
foreach (range(1, 21) as $number)
{
  $save([...$category, 'name' => 'Halaman ' . $number, 'code' => 'HALAMAN_' . $number,
    'slug' => 'halaman-' . $number, 'active' => false]);
}
$listing = $service->read($owner, $sessionHash, ['kind' => 'categories', 'q' => 'Halaman', 'status' => 'inactive', 'page' => 2]);
$check($listing['total'] === 21 && $listing['pages'] === 2 && count($listing['items']) === 1,
  'Server search, inactive status and pagination agree on the full result set');
$reject(static fn () => $save([...$category, 'name' => 'HALAMAN 1', 'code' => 'LAIN', 'slug' => 'lain']), 'TAXONOMY_DUPLICATE');
$literalId = $save([...$category, 'name' => '<img src=x onerror=alert(1)>', 'code' => 'LITERAL_TEXT', 'slug' => 'literal-text'])['id'];
$check($read('categories', $literalId)['name'] === '<img src=x onerror=alert(1)>', 'Text is stored without conflating storage and HTML output escaping');
$connection->prepare("UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP() WHERE hash_id_sesi = ?")->execute([$sessionHash]);
$reject(static fn () => $save([...$category, 'name' => 'Sesi dicabut']), 'AUTHENTICATION_REQUIRED');
$verification = (new AuditChainVerifier($connection))->verify();
$check($verification['valid'], 'The audit chain remains valid after mutations, denials, rollbacks and concurrency');
echo json_encode(['passed' => true, 'count' => count($checks), 'checks' => $checks, 'hostingOperations' => 0], JSON_THROW_ON_ERROR);
