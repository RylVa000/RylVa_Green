<?php
declare(strict_types=1);

/**
 * Importer CLI aman & idempoten untuk melengkapi katalog bahan & resep Buket Kustom Signature RylVa
 * (6 kelompok pilihan, 45 opsi bunga/daun/pembungkus/pita/kartu/pelengkap, 39 visual Konva.js).
 *
 * Penggunaan:
 *   php bin/import-bouquet-catalog-preset.php --check [--env=/path/to/.env]
 *   php bin/import-bouquet-catalog-preset.php --apply [--env=/path/to/.env] [--actor=1]
 */

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetProduction;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetRecipes;
use RylvaGreen\Domain\Catalog\PublicCatalogRepository;
use RylvaGreen\Domain\Stock\Services\MaterialInventoryService;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;

if (PHP_SAPI !== 'cli')
{
  fwrite(STDERR, "Skrip ini hanya dapat dijalankan melalui CLI.\n");
  exit(1);
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$options = getopt('', ['check', 'apply', 'env::', 'actor::']);
$apply = array_key_exists('apply', $options);
$check = array_key_exists('check', $options) || !$apply;
$envPath = is_string($options['env'] ?? null) && trim($options['env']) !== ''
  ? trim($options['env'])
  : $root . '/config/.env';
$requestedActorId = isset($options['actor']) && ctype_digit((string) $options['actor'])
  ? (int) $options['actor']
  : null;

if (!is_file($envPath))
{
  fwrite(STDERR, "Berkas konfigurasi .env tidak ditemukan: {$envPath}\n");
  exit(1);
}

AppConfig::boot($envPath);
$db = DatabaseConnection::get();

$materialDefs = [
  ['key' => 'foam',     'name' => 'Busa Floral & Kertas Pelindung',    'cat' => 'foam',        'unit' => 'pcs',    'cost' => 4000,  'qty' => 120, 'fresh' => false, 'seq' => 1],
  ['key' => 'roseRed',  'name' => 'Mawar Merah Segar',                 'cat' => 'flowers',     'unit' => 'batang', 'cost' => 6500,  'qty' => 120, 'fresh' => true,  'seq' => 2],
  ['key' => 'roseWht',  'name' => 'Mawar Putih Ivory',                 'cat' => 'flowers',     'unit' => 'batang', 'cost' => 6500,  'qty' => 90,  'fresh' => true,  'seq' => 3],
  ['key' => 'tulip',    'name' => 'Tulip Pink Pastel',                 'cat' => 'flowers',     'unit' => 'batang', 'cost' => 9500,  'qty' => 60,  'fresh' => true,  'seq' => 4],
  ['key' => 'sun',      'name' => 'Bunga Matahari Segar',              'cat' => 'flowers',     'unit' => 'batang', 'cost' => 11000, 'qty' => 50,  'fresh' => true,  'seq' => 5],
  ['key' => 'peony',    'name' => 'Peony Blush Premium',               'cat' => 'flowers',     'unit' => 'batang', 'cost' => 14000, 'qty' => 40,  'fresh' => true,  'seq' => 6],
  ['key' => 'hydro',    'name' => 'Hydrangea Biru Langit',             'cat' => 'flowers',     'unit' => 'batang', 'cost' => 32000, 'qty' => 25,  'fresh' => true,  'seq' => 7],
  ['key' => 'lily',     'name' => 'Lili Putih Casablanca',             'cat' => 'flowers',     'unit' => 'batang', 'cost' => 13000, 'qty' => 45,  'fresh' => true,  'seq' => 8],
  ['key' => 'orchid',   'name' => 'Anggrek Ungu Segar',                'cat' => 'flowers',     'unit' => 'batang', 'cost' => 15000, 'qty' => 30,  'fresh' => true,  'seq' => 9],
  ['key' => 'euca',     'name' => 'Daun Eucalyptus Silver',            'cat' => 'foliage',     'unit' => 'ikat',   'cost' => 9000,  'qty' => 80,  'fresh' => true,  'seq' => 10],
  ['key' => 'baby',     'name' => "Baby's Breath Putih",               'cat' => 'foliage',     'unit' => 'ikat',   'cost' => 11000, 'qty' => 80,  'fresh' => true,  'seq' => 11],
  ['key' => 'fern',     'name' => 'Daun Pakis Hias',                   'cat' => 'foliage',     'unit' => 'ikat',   'cost' => 7000,  'qty' => 60,  'fresh' => true,  'seq' => 12],
  ['key' => 'wrapKor',  'name' => 'Korean Wrapping Paper',             'cat' => 'wrapping',    'unit' => 'lembar', 'cost' => 4500,  'qty' => 200, 'fresh' => false, 'seq' => 13],
  ['key' => 'wrapKrf',  'name' => 'Kertas Kraft Rustic',               'cat' => 'wrapping',    'unit' => 'lembar', 'cost' => 3500,  'qty' => 150, 'fresh' => false, 'seq' => 14],
  ['key' => 'wrapTrn',  'name' => 'Kain Tile / Cellophane Transparan', 'cat' => 'wrapping',    'unit' => 'lembar', 'cost' => 5500,  'qty' => 120, 'fresh' => false, 'seq' => 15],
  ['key' => 'ribbon',   'name' => 'Pita Satin Florist',                'cat' => 'ribbon',      'unit' => 'meter',  'cost' => 2000,  'qty' => 200, 'fresh' => false, 'seq' => 16],
  ['key' => 'card',     'name' => 'Kartu Ucapan Linen RylVa',          'cat' => 'cards',       'unit' => 'pcs',    'cost' => 2500,  'qty' => 150, 'fresh' => false, 'seq' => 17],
  ['key' => 'doll',     'name' => 'Boneka Beruang Mini Wisuda',        'cat' => 'accessories', 'unit' => 'pcs',    'cost' => 18000, 'qty' => 40,  'fresh' => false, 'seq' => 18],
  ['key' => 'choco',    'name' => 'Cokelat Praline Gift Box',          'cat' => 'accessories', 'unit' => 'pcs',    'cost' => 16000, 'qty' => 50,  'fresh' => false, 'seq' => 19],
  ['key' => 'topper',   'name' => 'Topper Ucapan Akrilik Gold',        'cat' => 'accessories', 'unit' => 'pcs',    'cost' => 7000,  'qty' => 60,  'fresh' => false, 'seq' => 20],
  ['key' => 'lights',   'name' => 'Lampu LED Fairy Lights Mini',       'cat' => 'accessories', 'unit' => 'pcs',    'cost' => 9500,  'qty' => 45,  'fresh' => false, 'seq' => 21],
];

$findMaterial = $db->prepare('SELECT id FROM bahan_produksi WHERE LOWER(nama_bahan) = LOWER(?) LIMIT 1');
$existingMaterials = [];
$missingMaterials = [];
foreach ($materialDefs as $def)
{
  $findMaterial->execute([$def['name']]);
  $foundId = $findMaterial->fetchColumn();
  if ($foundId !== false)
  {
    $existingMaterials[$def['key']] = (string) $foundId;
  }
  else
  {
    $missingMaterials[] = $def['name'];
  }
}

$existingRecipe = $db->query("SELECT id, produk_id, status_aktif FROM resep_buket WHERE kode_resep = 'BUKET-SIG-KONVA' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$existingProduct = $db->query("SELECT id, status_produk, kategori_utama_id, periode_mulai_tayang, periode_akhir_tayang FROM produk WHERE sku = 'BK-SIG-01' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$locationRow = $db->query("SELECT id, nama_lokasi FROM lokasi_stok WHERE status_aktif = 'AKTIF' ORDER BY status_lokasi_default_jual DESC, id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

$findVisibleFloristCategory = static function (PDO $pdo, bool $createIfMissing): ?int
{
  $rows = $pdo->query(
    "SELECT id FROM kategori_produk
     WHERE kelompok_domain = 'FLORIST_DAN_BUKET' AND status_aktif = 'AKTIF'
     ORDER BY (kategori_induk_id IS NULL) DESC, urutan_tampil ASC, id ASC"
  )->fetchAll(PDO::FETCH_COLUMN);
  foreach ($rows as $candidateId)
  {
    if (PublicCatalogRepository::categoryVisible($pdo, (int) $candidateId))
    {
      return (int) $candidateId;
    }
  }
  if (!$createIfMissing)
  {
    return null;
  }
  $pdo->exec(
    "INSERT INTO kategori_produk (kode_kategori, nama_kategori, slug_kategori, kelompok_domain, status_aktif)
     VALUES ('KAT-BUKET-SIG', 'Buket Bunga & Florist', 'buket-bunga-florist', 'FLORIST_DAN_BUKET', 'AKTIF')"
  );
  return (int) $pdo->lastInsertId();
};

$signatureCategoryVisible = $existingProduct !== false
  && PublicCatalogRepository::categoryVisible($db, (int) $existingProduct['kategori_utama_id']);
$signatureNeedsVisibilityFix = $existingRecipe !== false && (
  ($existingRecipe['status_aktif'] ?? '') !== 'AKTIF'
  || $existingProduct === false
  || ($existingProduct['status_produk'] ?? '') !== 'AKTIF'
  || !$signatureCategoryVisible
);

$summarizePublicRecipes = static function (PDO $pdo): array
{
  $recipes = (new BouquetRecipes($pdo))->all(true);
  return array_map(static function (array $recipe): array
  {
    $optCount = 0;
    foreach ($recipe['groups'] ?? [] as $group)
    {
      $optCount += count(array_filter($group['options'] ?? [], static fn (array $o): bool => !empty($o['active'])));
    }
    return [
      'id' => $recipe['id'],
      'code' => $recipe['productCode'],
      'name' => $recipe['name'],
      'groups' => count($recipe['groups'] ?? []),
      'activeOptions' => $optCount,
    ];
  }, $recipes);
};

if ($check && !$apply)
{
  echo json_encode([
    'mode' => 'check',
    'location' => $locationRow ?: null,
    'materialsExisting' => count($existingMaterials),
    'materialsToCreate' => count($missingMaterials),
    'missingMaterialNames' => $missingMaterials,
    'signatureProductExists' => $existingProduct !== false,
    'signatureRecipeExists' => $existingRecipe !== false,
    'signatureCategoryVisible' => $signatureCategoryVisible,
    'signatureNeedsVisibilityFix' => $signatureNeedsVisibilityFix,
    'publicRecipes' => $summarizePublicRecipes($db),
    'actionNeeded' => ($missingMaterials !== [] || $existingRecipe === false || $signatureNeedsVisibilityFix),
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
  exit(0);
}

$actorStmt = $requestedActorId !== null
  ? $db->prepare("SELECT * FROM akun_pengguna WHERE id = ? AND peran IN ('ADMIN', 'SUPERADMIN') AND status_akun = 'AKTIF' LIMIT 1")
  : $db->prepare("SELECT * FROM akun_pengguna WHERE peran IN ('SUPERADMIN', 'ADMIN') AND status_akun = 'AKTIF' ORDER BY FIELD(peran, 'SUPERADMIN', 'ADMIN'), id ASC LIMIT 1");
$requestedActorId !== null ? $actorStmt->execute([$requestedActorId]) : $actorStmt->execute();
$actor = $actorStmt->fetch(PDO::FETCH_ASSOC);
if ($actor === false)
{
  fwrite(STDERR, "Tidak ditemukan akun Admin/SuperAdmin aktif untuk mencatat audit impor.\n");
  exit(1);
}

// Pastikan ada minimal 1 lokasi stok aktif
if ($locationRow === false)
{
  $db->exec("INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi, status_lokasi_default_jual, status_aktif) VALUES ('GUDANG-PUSAT', 'Gudang Pusat RylVa', 1, 'AKTIF')");
  $locationId = (int) $db->lastInsertId();
}
else
{
  $locationId = (int) $locationRow['id'];
}

// Buat sesi staf CLI sementara agar service domain tervalidasi penuh, lalu cabut kembali setelah selesai
$sessionHash = hash('sha256', random_bytes(32));
$db->prepare(
  "INSERT INTO sesi_login (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi, token_csrf_sesi,
    alamat_ip_awal, prefiks_ip_terakhir, hash_agen_pengguna, status_mfa_terverifikasi, waktu_kedaluwarsa)
   VALUES (?, ?, 'STAF', ?, '127.0.0.1', '127.0.0.0', ?, 1, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE))"
)->execute([$sessionHash, $actor['id'], bin2hex(random_bytes(32)), hash('sha256', 'CLI-Bouquet-Preset')]);

try
{
  $materials = new MaterialInventoryService($db);
  $expires = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->modify('+21 days')->format('Y-m-d');
  $materialIds = $existingMaterials;
  $createdMaterials = 0;

  foreach ($materialDefs as $def)
  {
    if (isset($materialIds[$def['key']]))
    {
      continue;
    }
    $saved = $materials->mutate($actor, $sessionHash, 'save', [
      'name' => $def['name'],
      'code' => '',
      'category' => $def['cat'],
      'unit' => $def['unit'],
      'minimum' => 5,
      'cost' => $def['cost'],
      'durability' => $def['fresh'] ? 'SEGAR_MUDAH_LAYU' : 'BAHAN_PENDUKUNG_MATI',
      'shelfLife' => $def['fresh'] ? 14 : 365,
      'active' => true,
      'batchTracked' => $def['fresh'],
      'packaging' => [],
      'storage' => $def['fresh'] ? 'Ruang sejuk 16-20 C.' : 'Rak kering studio florist.',
      'notes' => 'Preset katalog Buket Kustom RylVa Green.',
      'reason' => 'Impor preset bahan Buket Kustom Signature RylVa',
    ]);
    $matId = (string) $saved['id'];
    $materialIds[$def['key']] = $matId;
    $createdMaterials++;

    if ($def['qty'] > 0)
    {
      $idemKey = sprintf('9b3e1a0c-2026-4f9e-8a11-%012d', $def['seq']);
      $materials->mutate($actor, $sessionHash, 'movement', [
        'materialId' => $matId,
        'locationId' => $locationId,
        'type' => 'receipt',
        'quantity' => $def['qty'],
        'unit' => $def['unit'],
        'batchId' => $def['fresh'] ? 'PRESET-' . str_pad((string) $def['seq'], 3, '0', STR_PAD_LEFT) : '',
        'expires' => $def['fresh'] ? $expires : '',
        'reference' => 'PRESET-BUKET-KONVA',
        'reason' => 'Stok awal preset bahan Buket Kustom Signature',
        'idempotencyKey' => $idemKey,
      ]);
    }
  }

  $recipeStatus = 'ALREADY_EXISTS';
  $recipeId = $existingRecipe !== false ? (string) $existingRecipe['id'] : null;
  $visibilityRepaired = false;

  if ($existingRecipe !== false)
  {
    $linkedProductId = (int) $existingRecipe['produk_id'];
    $linkedProduct = $db->query(
      'SELECT id, status_produk, kategori_utama_id FROM produk WHERE id = ' . $linkedProductId . ' LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);
    if ($linkedProduct !== false)
    {
      $catVisible = PublicCatalogRepository::categoryVisible($db, (int) $linkedProduct['kategori_utama_id']);
      if (!$catVisible || $linkedProduct['status_produk'] !== 'AKTIF')
      {
        $visibleCatId = $catVisible ? (int) $linkedProduct['kategori_utama_id'] : (int) $findVisibleFloristCategory($db, true);
        $db->prepare("UPDATE produk SET status_produk = 'AKTIF', kategori_utama_id = ?, periode_mulai_tayang = NULL, periode_akhir_tayang = NULL WHERE id = ?")
          ->execute([$visibleCatId, $linkedProductId]);
        $db->prepare('INSERT IGNORE INTO relasi_produk_kategori (produk_id, kategori_produk_id) VALUES (?, ?)')
          ->execute([$linkedProductId, $visibleCatId]);
        $visibilityRepaired = true;
      }
    }
    if (($existingRecipe['status_aktif'] ?? '') !== 'AKTIF')
    {
      $db->prepare("UPDATE resep_buket SET status_aktif = 'AKTIF' WHERE id = ?")->execute([(int) $existingRecipe['id']]);
      $visibilityRepaired = true;
    }
    if ($visibilityRepaired)
    {
      $recipeStatus = 'VISIBILITY_REPAIRED';
    }
  }

  if ($existingRecipe === false)
  {
    if ($existingProduct !== false)
    {
      $bouquetProdId = (int) $existingProduct['id'];
      if (!PublicCatalogRepository::categoryVisible($db, (int) $existingProduct['kategori_utama_id'])
        || $existingProduct['status_produk'] !== 'AKTIF')
      {
        $catId = (int) $findVisibleFloristCategory($db, true);
        $db->prepare("UPDATE produk SET status_produk = 'AKTIF', kategori_utama_id = ? WHERE id = ?")
          ->execute([$catId, $bouquetProdId]);
        $db->prepare('INSERT IGNORE INTO relasi_produk_kategori (produk_id, kategori_produk_id) VALUES (?, ?)')
          ->execute([$bouquetProdId, $catId]);
      }
    }
    else
    {
      $catId = (int) $findVisibleFloristCategory($db, true);

      $slug = 'buket-kustom-signature';
      if ($db->prepare('SELECT id FROM produk WHERE slug_produk = ? LIMIT 1')->execute([$slug])
        && $db->query("SELECT id FROM produk WHERE slug_produk = 'buket-kustom-signature' LIMIT 1")->fetchColumn() !== false)
      {
        $slug = 'buket-kustom-signature-rylva';
      }

      $db->prepare(
        "INSERT INTO produk
          (sku, nama_produk, slug_produk, kategori_utama_id, jenis_produk, satuan_jual, deskripsi_produk,
           harga_dasar_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter,
           status_produk, jenis_penanganan, dibuat_oleh_akun_id)
         VALUES ('BK-SIG-01', 'Buket Kustom Signature RylVa', ?, ?, 'BUKET_KUSTOM', 'BUKET',
           'Rakit sendiri buket bunga segar RylVa Green dengan pilihan bunga utama, daun pendamping, kain pembungkus, pita pengikat, kartu ucapan, dan pelengkap.',
           45000, 650, 350, 250, 450, 'AKTIF', 'MUDAH_LAYU', ?)"
      )->execute([$slug, $catId, (int) $actor['id']]);
      $bouquetProdId = (int) $db->lastInsertId();
      $db->prepare('INSERT IGNORE INTO relasi_produk_kategori (produk_id, kategori_produk_id) VALUES (?, ?)')
        ->execute([$bouquetProdId, $catId]);
    }

    $m = $materialIds;
    $production = new BouquetProduction($db);
    $savedRecipe = $production->mutate($actor, $sessionHash, 'save', [
      'productId' => (string) $bouquetProdId,
      'name' => 'Buket Kustom Signature RylVa',
      'productCode' => 'BUKET-SIG-KONVA',
      'variant' => 'Ukuran Reguler & Premium',
      'price' => 45000,
      'active' => true,
      'version' => 0,
      'base' => [
        ['materialId' => $m['foam'], 'units' => 100],
      ],
      'groups' => [
        [
          'id' => 'bunga-utama',
          'name' => 'Bunga Utama',
          'minimum' => 1,
          'maximum' => 4,
          'options' => [
            ['id' => 'rose-red', 'name' => 'Mawar Merah Premium', 'price' => 25000, 'pack' => 'Paket 3 tangkai', 'max' => 5, 'visualType' => 'flower-rose', 'visualColor' => '#B8293D', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['roseRed'], 'units' => 300]]],
            ['id' => 'rose-white', 'name' => 'Mawar Putih Ivory', 'price' => 25000, 'pack' => 'Paket 3 tangkai', 'max' => 5, 'visualType' => 'flower-rose', 'visualColor' => '#FAF6EE', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['roseWht'], 'units' => 300]]],
            ['id' => 'rose-pink', 'name' => 'Mawar Pink Pastel', 'price' => 27000, 'pack' => 'Paket 3 tangkai', 'max' => 5, 'visualType' => 'flower-rose', 'visualColor' => '#E89AB2', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['roseWht'], 'units' => 300]]],
            ['id' => 'tulip-pink', 'name' => 'Tulip Pink Pastel', 'price' => 35000, 'pack' => 'Paket 3 tangkai', 'max' => 4, 'visualType' => 'flower-tulip', 'visualColor' => '#E48FA6', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['tulip'], 'units' => 300]]],
            ['id' => 'sunflower', 'name' => 'Bunga Matahari Cerah', 'price' => 30000, 'pack' => 'Paket 2 tangkai', 'max' => 4, 'visualType' => 'flower-sunflower', 'visualColor' => '#E6AE2E', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['sun'], 'units' => 200]]],
            ['id' => 'peony-blush', 'name' => 'Peony Blush', 'price' => 40000, 'pack' => 'Paket 2 tangkai', 'max' => 3, 'visualType' => 'flower-peony', 'visualColor' => '#EB9BB0', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['peony'], 'units' => 200]]],
            ['id' => 'hydrangea-blue', 'name' => 'Hydrangea Biru Langit', 'price' => 45000, 'pack' => '1 kuntum besar', 'max' => 2, 'visualType' => 'flower-hydrangea', 'visualColor' => '#6D9BC3', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['hydro'], 'units' => 100]]],
            ['id' => 'lily-white', 'name' => 'Lili Putih Harum', 'price' => 38000, 'pack' => 'Paket 2 tangkai', 'max' => 3, 'visualType' => 'flower-lily', 'visualColor' => '#FAF5EC', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['lily'], 'units' => 200]]],
            ['id' => 'carnation-pink', 'name' => 'Anyelir Pink Ruffled', 'price' => 22000, 'pack' => 'Paket 3 tangkai', 'max' => 4, 'visualType' => 'flower-carnation', 'visualColor' => '#F29CB0', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['roseWht'], 'units' => 200]]],
            ['id' => 'chrysant-gold', 'name' => 'Krisan Pompom Pastel', 'price' => 24000, 'pack' => 'Paket 3 tangkai', 'max' => 4, 'visualType' => 'flower-chrysanthemum', 'visualColor' => '#F7E19C', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['sun'], 'units' => 100]]],
            ['id' => 'anemone-white', 'name' => 'Anemone Putih Panda', 'price' => 36000, 'pack' => 'Paket 2 tangkai', 'max' => 3, 'visualType' => 'flower-anemone', 'visualColor' => '#FAF6EE', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['peony'], 'units' => 100]]],
            ['id' => 'gerbera-coral', 'name' => 'Gerbera Coral Cerah', 'price' => 26000, 'pack' => 'Paket 3 tangkai', 'max' => 4, 'visualType' => 'flower-gerbera', 'visualColor' => '#F08C5B', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['sun'], 'units' => 100]]],
            ['id' => 'lavender-purple', 'name' => 'Lavender Ungu Harum', 'price' => 28000, 'pack' => '1 ikat', 'max' => 3, 'visualType' => 'flower-lavender', 'visualColor' => '#8B6FC2', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['euca'], 'units' => 100]]],
            ['id' => 'orchid-purple', 'name' => 'Anggrek Ungu Segar', 'price' => 42000, 'pack' => 'Paket 2 tangkai', 'max' => 3, 'visualType' => 'flower-orchid', 'visualColor' => '#9D7EC7', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['orchid'], 'units' => 200]]],
          ],
        ],
        [
          'id' => 'daun-pengisi',
          'name' => 'Daun & Pengisi',
          'minimum' => 0,
          'maximum' => 3,
          'options' => [
            ['id' => 'eucalyptus', 'name' => 'Daun Eucalyptus Silver', 'price' => 15000, 'pack' => '1 ikat', 'max' => 3, 'visualType' => 'foliage-eucalyptus', 'visualColor' => '#6D8E74', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['euca'], 'units' => 100]]],
            ['id' => 'baby-breath', 'name' => "Baby's Breath Putih", 'price' => 18000, 'pack' => '1 ikat', 'max' => 3, 'visualType' => 'foliage-babybreath', 'visualColor' => '#FBF9F4', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['baby'], 'units' => 100]]],
            ['id' => 'chamomile', 'name' => 'Chamomile Putih Mini', 'price' => 19000, 'pack' => '1 ikat', 'max' => 3, 'visualType' => 'foliage-chamomile', 'visualColor' => '#FFFDF6', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['baby'], 'units' => 100]]],
            ['id' => 'fern-green', 'name' => 'Daun Pakis Segar', 'price' => 12000, 'pack' => '1 ikat', 'max' => 2, 'visualType' => 'foliage-fern', 'visualColor' => '#4F7553', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['fern'], 'units' => 100]]],
            ['id' => 'foliage-tropical', 'name' => 'Pakis Tropis Lebar', 'price' => 14000, 'pack' => '1 ikat', 'max' => 2, 'visualType' => 'foliage-tropical', 'visualColor' => '#48734C', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['fern'], 'units' => 100]]],
            ['id' => 'foliage-ruscus', 'name' => 'Daun Ruscus / Olive', 'price' => 15000, 'pack' => '1 ikat', 'max' => 2, 'visualType' => 'foliage-ruscus', 'visualColor' => '#5A7E56', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['euca'], 'units' => 100]]],
          ],
        ],
        [
          'id' => 'kain-pembungkus',
          'name' => 'Kain / Kertas Pembungkus',
          'minimum' => 1,
          'maximum' => 1,
          'options' => [
            ['id' => 'wrap-sage', 'name' => 'Korean Fan — Sage Green', 'price' => 15000, 'pack' => 'Model Korean Fan', 'max' => 1, 'visualType' => 'wrap-korean', 'visualColor' => '#7E9C86', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['wrapKor'], 'units' => 300]]],
            ['id' => 'wrap-blush', 'name' => 'Korean Fan — Dusty Pink', 'price' => 15000, 'pack' => 'Model Korean Fan', 'max' => 1, 'visualType' => 'wrap-korean', 'visualColor' => '#D9A7B2', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['wrapKor'], 'units' => 300]]],
            ['id' => 'wrap-charcoal', 'name' => 'Korean Fan — Hitam Elegan', 'price' => 18000, 'pack' => 'Model Korean Fan', 'max' => 1, 'visualType' => 'wrap-korean', 'visualColor' => '#333A37', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['wrapKor'], 'units' => 300]]],
            ['id' => 'wrap-kraft', 'name' => 'Kerucut Kraft Rustic', 'price' => 12000, 'pack' => 'Model V-Cone Kraft', 'max' => 1, 'visualType' => 'wrap-kraft', 'visualColor' => '#BA8E62', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['wrapKrf'], 'units' => 200]]],
            ['id' => 'wrap-clear', 'name' => 'Organza / Tile Puff Transparan', 'price' => 20000, 'pack' => 'Model Awan Transparan', 'max' => 1, 'visualType' => 'wrap-transparent', 'visualColor' => '#EAF0EC', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['wrapTrn'], 'units' => 200]]],
            ['id' => 'wrap-linen', 'name' => 'Kain Linen / Goni Berenda', 'price' => 22000, 'pack' => 'Model Linen + Renda Krem', 'max' => 1, 'visualType' => 'wrap-linen', 'visualColor' => '#D6C4A8', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['wrapKrf'], 'units' => 200]]],
            ['id' => 'wrap-round-blush', 'name' => 'French Round Scalloped — Blush', 'price' => 24000, 'pack' => 'Model Bulat Scalloped', 'max' => 1, 'visualType' => 'wrap-round', 'visualColor' => '#DFB8C1', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['wrapKor'], 'units' => 300]]],
            ['id' => 'wrap-round-sage', 'name' => 'French Round Scalloped — Sage', 'price' => 24000, 'pack' => 'Model Bulat Scalloped', 'max' => 1, 'visualType' => 'wrap-round', 'visualColor' => '#9CB4A0', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['wrapKor'], 'units' => 300]]],
          ],
        ],
        [
          'id' => 'pita-satin',
          'name' => 'Pita Pengikat',
          'minimum' => 1,
          'maximum' => 1,
          'options' => [
            ['id' => 'ribbon-cream', 'name' => 'Pita Satin Ekor Panjang — Krem', 'price' => 5000, 'pack' => 'Model Satin Klasik', 'max' => 1, 'visualType' => 'ribbon-satin', 'visualColor' => '#E7DCC6', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['ribbon'], 'units' => 100]]],
            ['id' => 'ribbon-forest', 'name' => 'Pita Satin Ekor Panjang — Hijau Hutan', 'price' => 5000, 'pack' => 'Model Satin Klasik', 'max' => 1, 'visualType' => 'ribbon-satin', 'visualColor' => '#375534', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['ribbon'], 'units' => 100]]],
            ['id' => 'ribbon-maroon', 'name' => 'Pita Satin Ekor Panjang — Marun', 'price' => 5000, 'pack' => 'Model Satin Klasik', 'max' => 1, 'visualType' => 'ribbon-satin', 'visualColor' => '#8E2434', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['ribbon'], 'units' => 100]]],
            ['id' => 'ribbon-organza', 'name' => 'Pita Organza Lebar Transparan', 'price' => 8000, 'pack' => 'Model Double Organza', 'max' => 1, 'visualType' => 'ribbon-organza', 'visualColor' => '#F3C8D6', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['ribbon'], 'units' => 100]]],
            ['id' => 'ribbon-twine', 'name' => 'Tali Goni / Jute Rustic', 'price' => 6000, 'pack' => 'Model Tali Rami Lilit', 'max' => 1, 'visualType' => 'ribbon-twine', 'visualColor' => '#A68259', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['ribbon'], 'units' => 100]]],
            ['id' => 'ribbon-pearl', 'name' => 'Pita Sutra + Bros & Rantai Mutiara', 'price' => 15000, 'pack' => 'Model Bros Mutiara', 'max' => 1, 'visualType' => 'ribbon-pearl', 'visualColor' => '#D6A8B4', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['ribbon'], 'units' => 100]]],
          ],
        ],
        [
          'id' => 'model-kartu',
          'name' => 'Model Kartu Ucapan',
          'minimum' => 0,
          'maximum' => 1,
          'options' => [
            ['id' => 'card-linen', 'name' => 'Kartu Linen Minimalis RylVa', 'price' => 8000, 'pack' => 'Model Persegi Linen', 'max' => 1, 'visualType' => 'card-greeting', 'visualColor' => '#375534', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['card'], 'units' => 100]]],
            ['id' => 'card-arch', 'name' => 'Kartu Arch Lengkung Emas', 'price' => 12000, 'pack' => 'Model Lengkung Gold Foil', 'max' => 1, 'visualType' => 'card-arch', 'visualColor' => '#C99B3B', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['card'], 'units' => 100]]],
            ['id' => 'card-kraft', 'name' => 'Tag Kraft Rustic + Segel Lilin', 'price' => 12000, 'pack' => 'Model Tag + Wax Seal', 'max' => 1, 'visualType' => 'card-kraft', 'visualColor' => '#A87C50', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['card'], 'units' => 100]]],
            ['id' => 'card-floral', 'name' => 'Kartu Scalloped Floral Romantis', 'price' => 10000, 'pack' => 'Model Blush Scalloped', 'max' => 1, 'visualType' => 'card-floral', 'visualColor' => '#D4889E', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['card'], 'units' => 100]]],
          ],
        ],
        [
          'id' => 'kartu-pelengkap',
          'name' => 'Pelengkap & Hiasan',
          'minimum' => 0,
          'maximum' => 5,
          'options' => [
            ['id' => 'addon-bear', 'name' => 'Boneka Beruang Mini', 'price' => 35000, 'pack' => '1 pcs · menyatu di sela bunga', 'max' => 1, 'visualType' => 'addon-doll', 'visualColor' => '#C7986F', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['doll'], 'units' => 100]]],
            ['id' => 'addon-choco', 'name' => 'Cokelat Ferrero Praline', 'price' => 30000, 'pack' => '3 pcs · terselip di rangkaian', 'max' => 2, 'visualType' => 'addon-chocolate', 'visualColor' => '#6E4126', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['choco'], 'units' => 100]]],
            ['id' => 'addon-butterfly', 'name' => 'Hiasan Kupu-Kupu 3D (2 pcs)', 'price' => 14000, 'pack' => '2 pcs · bertengger di kelopak', 'max' => 1, 'visualType' => 'addon-butterfly', 'visualColor' => '#E6A935', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['topper'], 'units' => 100]]],
            ['id' => 'addon-crown', 'name' => 'Mini Mahkota / Tiara Emas', 'price' => 28000, 'pack' => '1 pcs · mahkota puncak buket', 'max' => 1, 'visualType' => 'addon-crown', 'visualColor' => '#DFB145', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['topper'], 'units' => 100]]],
            ['id' => 'addon-pearls', 'name' => 'Tusuk & Rantai Mutiara Florist', 'price' => 16000, 'pack' => '1 set · menyebar di bunga', 'max' => 1, 'visualType' => 'addon-pearls', 'visualColor' => '#FAF6EE', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['topper'], 'units' => 100]]],
            ['id' => 'addon-topper', 'name' => 'Topper Ucapan Akrilik Emas', 'price' => 15000, 'pack' => '1 pcs', 'max' => 1, 'visualType' => 'addon-topper', 'visualColor' => '#D5A848', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['topper'], 'units' => 100]]],
            ['id' => 'addon-led', 'name' => 'Lampu LED Mini Warm White', 'price' => 20000, 'pack' => '1 untai', 'max' => 1, 'visualType' => 'addon-lights', 'visualColor' => '#FFE082', 'active' => true, 'incompatible' => '', 'ingredients' => [['materialId' => $m['lights'], 'units' => 100]]],
          ],
        ],
      ],
      'changeReason' => 'Impor resep preset Buket Kustom Signature RylVa (6 kategori, 45 opsi)',
    ]);
    $recipeId = (string) $savedRecipe['id'];
    $recipeStatus = 'CREATED';
  }

  echo json_encode([
    'mode' => 'apply',
    'status' => 'OK',
    'actorId' => (int) $actor['id'],
    'locationId' => $locationId,
    'materialsCreated' => $createdMaterials,
    'materialsTotalPreset' => count($materialDefs),
    'recipeStatus' => $recipeStatus,
    'recipeId' => $recipeId,
    'visibilityRepaired' => $visibilityRepaired,
    'publicRecipes' => $summarizePublicRecipes($db),
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
}
finally
{
  $db->prepare('UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP() WHERE hash_id_sesi = ?')->execute([$sessionHash]);
}
