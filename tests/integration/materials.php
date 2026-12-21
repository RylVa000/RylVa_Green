<?php
declare(strict_types=1);

use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Catalog\CatalogStockMovements;
use RylvaGreen\Domain\Notifications\MaterialStockAlerts;
use RylvaGreen\Domain\Stock\Services\MaterialInventoryService;
use RylvaGreen\Http\HttpException;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$service = new MaterialInventoryService($connection);
$accounts = array_column($connection->query('SELECT * FROM akun_pengguna')->fetchAll(PDO::FETCH_ASSOC), null, 'peran');
$owner = $accounts['SUPERADMIN'];
$admin = $accounts['ADMIN'];
$makeSession = static function (array $account) use ($connection): string
{
  $hash = hash('sha256', random_bytes(32));
  $connection->prepare("INSERT INTO sesi_login (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi, token_csrf_sesi, alamat_ip_awal,
    prefiks_ip_terakhir, hash_agen_pengguna, status_mfa_terverifikasi, waktu_kedaluwarsa)
    VALUES (?, ?, 'STAF', ?, '127.0.0.1', '127.0.0.0', ?, 1, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))")
    ->execute([$hash, $account['id'], bin2hex(random_bytes(32)), hash('sha256', 'Fixture')]);
  return $hash;
};
$ownerSession = $makeSession($owner);
$adminSession = $makeSession($admin);
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks++;
};
$reject = static function (callable $operation, string $code) use ($check): void
{
  try
  {
    $operation();
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $code, 'Expected ' . $code . ', received ' . $error->errorCode);
    return;
  }
  throw new RuntimeException('Expected ' . $code);
};
$insert = static function (string $sql, array $values = []) use ($connection): int
{
  $connection->prepare($sql)->execute($values);
  return (int) $connection->lastInsertId();
};
$snapshot = static fn (): array => $service->read($owner, $ownerSession);
$mutate = static fn (string $action, array $input): array => $service->mutate($admin, $adminSession, $action, $input);
$asOwner = static fn (string $action, array $input): array => $service->mutate($owner, $ownerSession, $action, $input);
$material = static fn (string $id): array => array_column($snapshot()['materials'], null, 'id')[$id];
$uuid = static fn (int $number): string => sprintf('%08x-7046-4b1f-9790-8007a669ce3b', $number);
$check($snapshot()['materials'] === [], 'No example materials in the live inventory');
$input = ['name' => 'Mawar uji bahan', 'code' => 'BHN-UJI', 'category' => 'flowers', 'unit' => 'batang', 'minimum' => 6,
  'cost' => 3500, 'durability' => 'SEGAR_MUDAH_LAYU', 'shelfLife' => 7, 'active' => true, 'batchTracked' => true,
  'packaging' => [['name' => 'ikat', 'factor' => 5]], 'storage' => 'Simpan di tempat dingin.', 'notes' => 'Bahan uji lokal.', 'reason' => 'Buat bahan produksi pengujian'];
$id = $mutate('save', $input)['id'];
$check($material($id)['cost'] === 3500 && $material($id)['batchTracked'] && $material($id)['balances'] === [], 'Material cost, storage, packaging and batch settings persist');
$reject(static fn () => $mutate('save', $input), 'MATERIAL_CODE_DUPLICATE');
$location = $insert("INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi, status_aktif) VALUES ('BAHAN-UJI-1','Studio Uji','AKTIF')");
$destination = $insert("INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi, status_aktif) VALUES ('BAHAN-UJI-2','Gudang Uji','AKTIF')");
$expires = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->modify('+5 days')->format('Y-m-d');
$move = ['materialId' => $id, 'locationId' => $location, 'type' => 'receipt', 'quantity' => 2, 'unit' => 'ikat', 'batchId' => 'LOT-UJI',
  'expires' => $expires, 'reference' => 'DOK-001', 'reason' => 'Penerimaan bahan pengujian', 'idempotencyKey' => $uuid(1)];
$mutate('movement', $move);
$check($material($id)['balances'][$location]['balance'] === 1000 && $mutate('movement', $move)['replayed'], 'Receipt converts two packs into ten base units and replays once');
$reject(static fn () => $mutate('movement', [...$move, 'quantity' => 3]), 'MATERIAL_IDEMPOTENCY_CONFLICT');
$base = [...$move, 'quantity' => 2, 'unit' => 'batang', 'expires' => '', 'type' => 'transfer', 'destination' => $destination, 'idempotencyKey' => $uuid(2)];
$mutate('movement', $base);
$check($material($id)['balances'][$location]['balance'] === 800 && $material($id)['balances'][$destination]['balance'] === 200
  && $mutate('movement', $base)['replayed'], 'Transfer is atomic across locations and preserves batch expiry');
$mutate('movement', [...$base, 'type' => 'damage', 'quantity' => 1, 'idempotencyKey' => $uuid(3)]);
$check($material($id)['balances'][$location]['balance'] === 700, 'Damage reduces only the selected material lot');
$proposal = $mutate('movement', [...$base, 'type' => 'adjustment', 'quantity' => 25, 'idempotencyKey' => $uuid(4)]);
$check(isset($proposal['approvalId']) && $material($id)['balances'][$location]['balance'] === 700, 'P-23 adjustment stays pending without changing stock');
$check((new CatalogStockMovements($connection))->read($owner, $ownerSession, ['workspace' => 'approvals'])['pending'] === 0, 'Material requests are isolated from merchandise stock approvals');
$decision = ['id' => $proposal['approvalId'], 'approve' => true, 'reason' => 'Stok opname sudah diperiksa', 'currentPassword' => $fixture['password']];
$reject(static fn () => $mutate('decision', $decision), 'ACCESS_DENIED');
$reject(static fn () => $asOwner('decision', [...$decision, 'currentPassword' => 'invalid']), 'REAUTHENTICATION_REQUIRED');
$asOwner('decision', $decision);
$check($material($id)['balances'][$location]['balance'] === 3200, 'Distinct SuperAdmin approval applies stock once');
$reject(static fn () => $asOwner('decision', $decision), 'MATERIAL_APPROVAL_STALE');
$own = $asOwner('movement', [...$base, 'type' => 'adjustment', 'quantity' => 25, 'idempotencyKey' => $uuid(5)]);
$reject(static fn () => $asOwner('decision', [...$decision, 'id' => $own['approvalId']]), 'SECOND_APPROVER_REQUIRED');
$category = $insert("INSERT INTO kategori_produk (kode_kategori, nama_kategori, slug_kategori, kelompok_domain) VALUES ('BUKET-UJI','Buket Uji','buket-uji-material','FLORIST_DAN_BUKET')");
$product = $insert("INSERT INTO produk (sku, nama_produk, slug_produk, kategori_utama_id, deskripsi_produk, harga_dasar_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter)
  VALUES ('BUKET-UJI-MAT','Buket uji','buket-uji-mat',?,'Uji bahan',20000,100,100,100,100)", [$category]);
$order = $insert("INSERT INTO pesanan (nomor_pesanan, akun_pengguna_id, status_pesanan, snapshot_alamat_pengiriman, kode_kurir_pilihan, layanan_kurir_pilihan,
  subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah) VALUES ('RV-MAT-UJI',?,'SIAP_DIPROSES','{}','MOCK','MOCK',20000,0,20000)", [$accounts['CUSTOMER']['id']]);
$item = $insert("INSERT INTO item_pesanan (pesanan_id, produk_id, sku_snapshot, nama_produk_snapshot, jenis_penanganan_snapshot,
  harga_normal_satuan_snapshot, harga_satuan_final_snapshot, kuantitas, subtotal_baris_rupiah) VALUES (?,?,'BUKET-UJI-MAT','Buket uji','TAHAN_LAMA',20000,20000,1,20000)", [$order, $product]);
$job = $insert("INSERT INTO produksi_buket_pesanan (pesanan_id, item_pesanan_id, lokasi_stok_id, nomor_instruksi_kerja)
  VALUES (?,?,?,'PRD-UJI-MATERIAL')", [$order, $item, $location]);
$mutate('movement', [...$base, 'type' => 'allocate', 'quantity' => 5, 'jobId' => $job, 'idempotencyKey' => $uuid(6)]);
$allocation = $snapshot()['allocations'][0]['id'];
$check($material($id)['balances'][$location]['allocated'] === 500 && $material($id)['balances'][$location]['balance'] === 3200, 'Production allocation reserves actual stock without reducing physical balance');
$reject(static fn () => $mutate('movement', [...$base, 'type' => 'damage', 'quantity' => 28, 'idempotencyKey' => $uuid(7)]), 'MATERIAL_STOCK_RESERVED');
$mutate('movement', [...$base, 'type' => 'consume', 'quantity' => 2, 'allocationId' => $allocation, 'idempotencyKey' => $uuid(8)]);
$check($material($id)['balances'][$location]['balance'] === 3000 && $material($id)['balances'][$location]['allocated'] === 300, 'Consumption deducts physical and reserved balances');
$release = ['allocationId' => $allocation, 'reason' => 'Lepas sisa alokasi uji', 'idempotencyKey' => $uuid(9)];
$mutate('release', $release);
$check($material($id)['balances'][$location]['balance'] === 3000 && $material($id)['balances'][$location]['allocated'] === 0
  && $mutate('release', $release)['replayed'], 'Release is idempotent and does not change physical stock');
$connection->exec("UPDATE batch_bahan_produksi SET tanggal_kedaluwarsa = DATE_SUB(CURDATE(), INTERVAL 2 DAY) WHERE bahan_produksi_id = " . (int) $id);
$check($material($id)['balances'][$location]['available'] === 0 && $material($id)['balances'][$location]['expired'] === 3000, 'Expired batches are excluded from availability');
$reject(static fn () => $mutate('movement', [...$base, 'type' => 'allocate', 'quantity' => 1, 'jobId' => $job, 'idempotencyKey' => $uuid(10)]), 'MATERIAL_BATCH_EXPIRED');
$alerts = new MaterialStockAlerts($connection);
$alerts->run();
$count = (int) $connection->query("SELECT COUNT(*) FROM notifikasi WHERE judul_notifikasi IN ('Stok bahan produksi menipis','Batch bahan melewati batas pakai')")->fetchColumn();
$alerts->run();
$check($count >= 4 && (int) $connection->query("SELECT COUNT(*) FROM notifikasi WHERE judul_notifikasi IN ('Stok bahan produksi menipis','Batch bahan melewati batas pakai')")->fetchColumn() === $count, 'Low-stock and expiry alerts are deduplicated in staff notification center');
$current = $material($id);
$reject(static fn () => $asOwner('delete', ['id' => $id, 'version' => $current['version'], 'reason' => 'Hapus uji bahan bersejarah']), 'MATERIAL_IN_USE');
$meter = $mutate('save', [...$input, 'code' => 'BHN-PITA', 'name' => 'Pita uji', 'category' => 'ribbon', 'unit' => 'meter', 'batchTracked' => false,
  'durability' => 'BAHAN_PENDUKUNG_MATI', 'packaging' => [['name' => 'rol', 'factor' => 12.5]]])['id'];
$mutate('movement', [...$move, 'materialId' => $meter, 'unit' => 'rol', 'quantity' => 2, 'batchId' => '', 'expires' => '', 'idempotencyKey' => $uuid(11)]);
$mutate('movement', [...$base, 'materialId' => $meter, 'unit' => 'meter', 'quantity' => -0.25, 'batchId' => '', 'type' => 'adjustment', 'idempotencyKey' => $uuid(12)]);
$check($material($meter)['balances'][$location]['balance'] === 2475, 'Decimal meter stock and receipt packaging use exact hundredths');
$check((new AuditChainVerifier($connection))->verify()['valid'], 'Material audit chain remains valid');
echo json_encode(['passed' => true, 'count' => $checks], JSON_THROW_ON_ERROR);
