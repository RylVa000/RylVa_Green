<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetProduction;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetRecipes;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\HomepageOfferService;
use RylvaGreen\Domain\Catalog\ProductCare;
use RylvaGreen\Domain\Catalog\ProductService;
use RylvaGreen\Domain\Catalog\PublicCatalogRepository;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Domain\System\ProductionPreflightService;
use RylvaGreen\Http\Controllers\PublicStore\HomepageOfferController;
use RylvaGreen\Http\Controllers\PublicStore\SeoDiscoveryController;
use RylvaGreen\Http\Controllers\Staff\ProductAdminController;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Http\SeoUrlRouter;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
require_once dirname(__DIR__, 2) . '/deploy/php/StagingQueryRouting.php';

$fixture = authFixture();
$db = authFixtureConnection($fixture);
$root = $fixture['root'];

$checks = [];
$assert = static function (bool $condition, string $label) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException('ASSERTION_FAILED: ' . $label);
  }
  $checks[] = $label;
};

// 1. Verifikasi tabel migrasi 0014, kolom warna kustom 0015, dan preflight schema parity
$tableExists = (bool) $db->query(
  "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_kartu_beranda'"
)->fetchColumn();
$assert($tableExists, 'migration.0014.promo_kartu_beranda_exists');
$customHexCols = (int) $db->query(
  "SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_kartu_beranda'
     AND COLUMN_NAME IN ('warna_latar_hex', 'warna_aksen_hex', 'warna_teks_hex')"
)->fetchColumn();
$assert($customHexCols === 3, 'migration.0015.custom_color_columns_exist');

// 1b. Verifikasi ProductCare membuang Kredit foto / Sumber foto dari storefront
$assert(ProductCare::isPhotoCreditTitle('Kredit foto')
  && ProductCare::isPhotoCreditTitle('Sumber Foto')
  && !ProductCare::isPhotoCreditTitle('Air & lokasi')
  && !ProductCare::isPhotoCreditTitle('Penanganan'),
  'product_care.identifies_photo_credit_sections');

$preflight = (new ProductionPreflightService($root, $db))->evaluate('staging');
$schemaCheck = array_values(array_filter($preflight['checks'], static fn (array $c): bool => $c['id'] === 'database.schema_parity'))[0] ?? null;
$assert($schemaCheck !== null && $schemaCheck['status'] === 'pass', 'preflight.schema_parity_includes_0014');

// Siapkan akun Admin, SuperAdmin, Customer, kategori & lokasi stok
$admin = $db->query("SELECT * FROM akun_pengguna WHERE email = 'admin@auth.example.test' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$superAdmin = $db->query("SELECT * FROM akun_pengguna WHERE email = 'superadmin@auth.example.test' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$customer = $db->query("SELECT * FROM akun_pengguna WHERE email = 'customer@auth.example.test' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

$makeStaffSession = static function (array $account) use ($db): string
{
  $hash = hash('sha256', random_bytes(32));
  $db->prepare(
    "INSERT INTO sesi_login (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi, token_csrf_sesi,
      alamat_ip_awal, prefiks_ip_terakhir, hash_agen_pengguna, status_mfa_terverifikasi, waktu_kedaluwarsa)
     VALUES (?, ?, 'STAF', ?, '127.0.0.1', '127.0.0.0', ?, 1, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))"
  )->execute([$hash, $account['id'], bin2hex(random_bytes(32)), hash('sha256', 'IntegrationTest')]);
  return $hash;
};
$adminSession = $makeStaffSession($admin);

$db->exec("INSERT IGNORE INTO kategori_produk (kode_kategori, nama_kategori, slug_kategori, kelompok_domain, status_aktif)
  VALUES ('KAT-INDOOR', 'Tanaman Indoor', 'tanaman-indoor', 'TANAMAN_HIAS', 'AKTIF'),
         ('KAT-KIT', 'Paket & Kit Berkebun', 'paket-kit-berkebun', 'PAKET_BERKEBUN', 'AKTIF'),
         ('KAT-BUKET-TST', 'Buket Bunga', 'buket-bunga', 'FLORIST_DAN_BUKET', 'AKTIF')");
$catIndoorId = (int) $db->query("SELECT id FROM kategori_produk WHERE slug_kategori = 'tanaman-indoor'")->fetchColumn();
$catKitId = (int) $db->query("SELECT id FROM kategori_produk WHERE slug_kategori = 'paket-kit-berkebun'")->fetchColumn();

$db->exec("INSERT IGNORE INTO lokasi_stok (kode_lokasi, nama_lokasi, status_lokasi_default_jual, status_aktif)
  VALUES ('GUDANG-TST', 'Gudang Uji Utama', 1, 'AKTIF')");
$locationId = (int) $db->query("SELECT id FROM lokasi_stok WHERE kode_lokasi = 'GUDANG-TST'")->fetchColumn();

// Media storage terisolasi & gambar contoh WebP
$mediaDir = $fixture['directory'] . '/catalog-media';
$media = new CatalogMediaStorage($mediaDir, $fixture['settings']['sessionSecret']);
$sampleWebp = file_get_contents($root . '/public/assets/images/homepage/promo-kit.webp');
$assert(is_string($sampleWebp) && strlen($sampleWebp) > 100, 'fixture.sample_webp_loaded');
$uploadedProductImg = $media->upload($sampleWebp, (int) $admin['id']);
$uploadedOfferImg = $media->upload($sampleWebp, (int) $admin['id']);

$productService = new ProductService($db, $media, $fixture['settings']);
$offerService = new HomepageOfferService($db, $media);
$publicCatalog = new PublicCatalogRepository($db);

// 2. Validasi jadwal tayang tidak sah (publishStart >= publishEnd ditolak 422)
$invalidScheduleRejected = false;
try
{
  $productService->mutate($admin, $adminSession, 'save', [
    'sku' => 'LIM-BAD-01',
    'name' => 'Produk Jadwal Salah',
    'slug' => 'produk-jadwal-salah',
    'type' => 'PRODUK_STANDAR',
    'handling' => 'TAHAN_LAMA',
    'stockPolicy' => 'BUKAN_PAKET',
    'brand' => 'RylVa',
    'material' => '',
    'unit' => 'PCS',
    'completeness' => '',
    'description' => 'Produk uji validasi periode tayang terbalik.',
    'care' => '',
    'warning' => '',
    'species' => '',
    'price' => 100000,
    'salePrice' => null,
    'saleStart' => null,
    'saleEnd' => null,
    'publishStart' => '2027-05-10T00:00:00Z',
    'publishEnd' => '2027-05-01T23:59:59Z',
    'promoLabel' => 'Edisi Musiman',
    'weight' => 500,
    'length' => 100,
    'width' => 100,
    'height' => 100,
    'lowStock' => 5,
    'hasVariants' => false,
    'batchRequired' => false,
    'active' => true,
    'categoryIds' => [$catIndoorId],
    'primaryCategory' => $catIndoorId,
    'attributes' => [],
    'variants' => [],
    'images' => [['key' => $uploadedProductImg['key'], 'proof' => $uploadedProductImg['proof'], 'alt' => 'Foto uji']],
    'reason' => 'Uji validasi periode tayang terbalik',
  ]);
}
catch (HttpException $error)
{
  $invalidScheduleRejected = $error->status === 422;
}
$assert($invalidScheduleRejected, 'limited_product.invalid_window_rejected_422');

// 3. Simpan Produk Kit / Paket Edisi Terbatas (sedang tayang aktif + stok > 0)
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$startPast = $now->modify('-1 day')->format('Y-m-d\TH:i:s\Z');
$endFuture = $now->modify('+90 days')->format('Y-m-d\TH:i:s\Z');
$startFuture = $now->modify('+10 days')->format('Y-m-d\TH:i:s\Z');
$endFarFuture = $now->modify('+100 days')->format('Y-m-d\TH:i:s\Z');
$endPast = $now->modify('-1 hour')->format('Y-m-d\TH:i:s\Z');

$kitSaved = $productService->mutate($admin, $adminSession, 'save', [
  'sku' => 'KIT-AUTUMN-01',
  'name' => 'Paket Urban Jungle Musim Gugur',
  'slug' => 'paket-urban-jungle-musim-gugur',
  'type' => 'PAKET_BERKEBUN',
  'handling' => 'TAHAN_LAMA',
  'stockPolicy' => 'STOK_PAKET_MANDIRI',
  'brand' => 'RylVa Green',
  'material' => 'Keramik & Media Organik',
  'unit' => 'SET',
  'completeness' => '3 tanaman mini, 3 pot gerabah, sekop mini, dan media tanam 1 kg.',
  'description' => 'Paket starter kit berkebun edisi musim gugur selama 3 bulan.',
  'care' => '',
  'warning' => '',
  'species' => '',
  'price' => 245000,
  'salePrice' => 195000,
  'saleStart' => $startPast,
  'saleEnd' => $endFuture,
  'publishStart' => $startPast,
  'publishEnd' => $endFuture,
  'promoLabel' => 'Edisi Musim Gugur',
  'weight' => 1800,
  'length' => 300,
  'width' => 250,
  'height' => 250,
  'lowStock' => 3,
  'hasVariants' => false,
  'batchRequired' => false,
  'active' => true,
  'categoryIds' => [$catKitId],
  'primaryCategory' => $catKitId,
  'attributes' => [],
  'variants' => [],
  'images' => [['key' => $uploadedProductImg['key'], 'proof' => $uploadedProductImg['proof'], 'alt' => 'Paket Urban Jungle Musim Gugur']],
  'careSections' => [
    ['title' => 'Air & lokasi', 'text' => 'Siram 2x seminggu.', 'icon' => 'PENYIRAMAN', 'open' => true],
    ['title' => 'Penanganan', 'text' => 'Jauhkan dari sinar terik.', 'icon' => 'INFO_UMUM', 'open' => false],
    ['title' => 'Kredit foto', 'text' => 'Ninix8 CC BY 4.0', 'icon' => 'INFO_UMUM', 'open' => false],
  ],
  'reason' => 'Membuat paket kit edisi terbatas 3 bulan',
]);
$kitId = (int) $kitSaved['id'];

// Verifikasi BR-36 & filter Kredit foto pada detail storefront
$beforeStockCard = $publicCatalog->read([], 'paket-urban-jungle-musim-gugur')['product'];
$assert(array_column($beforeStockCard['care'] ?? [], 'title') === ['Air & lokasi', 'Penanganan'],
  'product_care.storefront_db_strips_kredit_foto');
$assert($beforeStockCard['isKit'] === true, 'kit_product.isKit_true');
$assert($beforeStockCard['isLimited'] === true, 'limited_product.isLimited_true');
$assert($beforeStockCard['promoLabel'] === 'Edisi Musim Gugur', 'limited_product.promoLabel_preserved');
$assert($beforeStockCard['activePromoLabel'] === '', 'limited_product.br36_stock_zero_hides_promo_label');

// Tambah stok -> activePromoLabel tampil
(new StockLedgerService($db))->record([
  'productId' => $kitId,
  'variantId' => null,
  'locationId' => $locationId,
  'type' => 'BARANG_MASUK',
  'delta' => 12,
  'referenceType' => 'PENERIMAAN',
  'idempotencyKey' => 'int-test-kit-stock-01',
  'actorId' => (int) $admin['id'],
  'reason' => 'Stok awal paket musim gugur',
]);
$afterStockCard = $publicCatalog->read([], 'paket-urban-jungle-musim-gugur')['product'];
$assert($afterStockCard['activePromoLabel'] === 'Edisi Musim Gugur', 'limited_product.br36_stock_positive_shows_promo_label');
$assert($afterStockCard['price'] === 195000 && $afterStockCard['basePrice'] === 245000, 'kit_product.active_discount_applied');

// 4. Produk terjadwal (belum mulai tayang) tidak tampil di katalog publik & sitemap
$uploadedImg2 = $media->upload($sampleWebp, (int) $admin['id']);
$scheduledSaved = $productService->mutate($admin, $adminSession, 'save', [
  'sku' => 'LIM-FUT-01',
  'name' => 'Buket Musim Semi Mendatang',
  'slug' => 'buket-musim-semi-mendatang',
  'type' => 'PRODUK_STANDAR',
  'handling' => 'MUDAH_LAYU',
  'stockPolicy' => 'BUKAN_PAKET',
  'brand' => 'RylVa',
  'material' => '',
  'unit' => 'BUKET',
  'completeness' => '',
  'description' => 'Produk yang dijadwalkan mulai tayang bulan depan.',
  'care' => '',
  'warning' => '',
  'species' => '',
  'price' => 175000,
  'salePrice' => null,
  'saleStart' => null,
  'saleEnd' => null,
  'publishStart' => $startFuture,
  'publishEnd' => $endFarFuture,
  'promoLabel' => 'Spring Collection',
  'weight' => 600,
  'length' => 250,
  'width' => 200,
  'height' => 350,
  'lowStock' => 3,
  'hasVariants' => false,
  'batchRequired' => false,
  'active' => true,
  'categoryIds' => [$catIndoorId],
  'primaryCategory' => $catIndoorId,
  'attributes' => [],
  'variants' => [],
  'images' => [['key' => $uploadedImg2['key'], 'proof' => $uploadedImg2['proof'], 'alt' => 'Buket Musim Semi']],
  'reason' => 'Menjadwalkan produk musim mendatang',
]);

$publicListing = $publicCatalog->read(['limit' => 20]);
$publicSlugs = array_column($publicListing['products'], 'slug');
$assert(in_array('paket-urban-jungle-musim-gugur', $publicSlugs, true), 'limited_product.active_visible_in_catalog');
$assert(!in_array('buket-musim-semi-mendatang', $publicSlugs, true), 'limited_product.scheduled_hidden_from_catalog');

$sitemapXml = (new SeoDiscoveryController($db))->buildSitemapData(SeoUrlRouter::MODE_DIRECTORY)['xml'];
$assert(str_contains($sitemapXml, 'paket-urban-jungle-musim-gugur'), 'sitemap.includes_active_limited_product');
$assert(!str_contains($sitemapXml, 'buket-musim-semi-mendatang'), 'sitemap.excludes_scheduled_limited_product');

// 5. Uji Homepage Offer Cards (6 tema, link ke produk, auto-hide saat produk berakhir, upload gambar & proteksi prune)
$offerKit = $offerService->save($admin, $adminSession, [
  'badge' => 'HEMAT 20%',
  'title' => 'Paket Urban Jungle Musim Gugur',
  'description' => 'Paket lengkap 3 tanaman mini, pot terakota, dan sekop berkebun.',
  'ctaText' => 'Lihat Paket',
  'theme' => 'terracotta',
  'destinationType' => 'PRODUK',
  'productId' => (string) $kitId,
  'categorySlug' => '',
  'imageSource' => 'OTOMATIS_PRODUK',
  'builtinImage' => '',
  'customImageKey' => '',
  'imageAlt' => 'Paket Urban Jungle Musim Gugur',
  'publishStart' => $startPast,
  'publishEnd' => $endFuture,
  'position' => 1,
  'active' => true,
  'reason' => 'Membuat kartu promo paket musim gugur',
]);

$offerBouquet = $offerService->save($admin, $adminSession, [
  'badge' => 'RACIK SENDIRI',
  'title' => 'Studio Buket Kustom RylVa',
  'description' => 'Pilih bunga segar, kertas pembungkus, pita, dan kartu ucapan sesuka Anda.',
  'ctaText' => 'Racik Sekarang',
  'theme' => 'blush',
  'destinationType' => 'BUKET_KUSTOM',
  'productId' => '',
  'categorySlug' => '',
  'imageSource' => 'UNGGAHAN',
  'builtinImage' => '',
  'customImageKey' => $uploadedOfferImg['key'],
  'customImageProof' => $uploadedOfferImg['proof'],
  'imageAlt' => 'Studio Buket Kustom',
  'publishStart' => null,
  'publishEnd' => null,
  'position' => 2,
  'active' => true,
  'reason' => 'Membuat kartu promo buket kustom dengan unggahan kustom',
]);

$offerCat = $offerService->save($admin, $adminSession, [
  'badge' => 'KOLEKSI INDOOR',
  'title' => 'Tanaman Hias Dalam Ruangan',
  'description' => 'Segarkan sudut rumah dengan pilihan tanaman indoor mudah dirawat.',
  'ctaText' => 'Jelajahi Kategori',
  'theme' => 'botanical_blue',
  'destinationType' => 'KATEGORI',
  'productId' => '',
  'categorySlug' => 'tanaman-indoor',
  'imageSource' => 'BAWAAN',
  'builtinImage' => 'category-indoor.webp',
  'customImageKey' => '',
  'imageAlt' => 'Tanaman Indoor',
  'publishStart' => null,
  'publishEnd' => null,
  'position' => 3,
  'active' => true,
  'reason' => 'Membuat kartu promo kategori indoor',
]);

// Kartu ke-4 aktif: harus tidak muncul di publicList karena batas maksimal 3 kartu
$offerFourth = $offerService->save($admin, $adminSession, [
  'badge' => 'PROMO #4',
  'title' => 'Promo Spesial Mingguan',
  'description' => 'Penawaran ekstra yang antre di posisi ke-4.',
  'ctaText' => 'Cek Promo',
  'theme' => 'gold',
  'destinationType' => 'PROMO_SPESIAL',
  'productId' => '',
  'categorySlug' => '',
  'imageSource' => 'BAWAAN',
  'builtinImage' => 'promo-terrarium.webp',
  'customImageKey' => '',
  'imageAlt' => '',
  'publishStart' => null,
  'publishEnd' => null,
  'position' => 4,
  'active' => true,
  'reason' => 'Uji batas maksimal 3 kartu aktif di Beranda',
]);

$publicOffers = $offerService->publicList();
$assert($publicOffers['count'] === 3, 'home_offers.max_3_live_enforced');
$assert($publicOffers['offers'][0]['theme'] === 'terracotta', 'home_offers.theme_terracotta_preserved');
$assert(str_contains($publicOffers['offers'][0]['imageUrl'], rawurlencode($uploadedProductImg['key'])), 'home_offers.auto_product_image_resolved');
$assert(str_contains($publicOffers['offers'][0]['logicalHref'], 'paket-urban-jungle-musim-gugur'), 'home_offers.product_link_resolved');
$assert($publicOffers['offers'][1]['logicalHref'] === '/pages/customer/bouquet-customizer.html', 'home_offers.bouquet_link_resolved');
$assert(str_contains($publicOffers['offers'][2]['logicalHref'], 'category=tanaman-indoor'), 'home_offers.category_link_resolved');

// Verifikasi gambar unggahan kartu promo dilindungi dari prune() & dapat diakses publik melalui /catalog/image
touch($mediaDir . '/' . $uploadedOfferImg['key'], time() - 5 * 86400);
$pruneResult = $media->prune($db);
$assert(is_file($mediaDir . '/' . $uploadedOfferImg['key']), 'home_offers.custom_image_protected_from_prune');

$prodCtrl = new ProductAdminController($db, [...$fixture['settings'], 'catalogMediaDirectory' => $mediaDir, 'baseUrl' => 'http://127.0.0.1']);
$imgRes = $prodCtrl->handle(new Request('GET', '/catalog/image', ['key' => $uploadedOfferImg['key']]), 'image');
$assert($imgRes->status === 200 && ($imgRes->headers['Content-Type'] ?? '') === 'image/webp', 'home_offers.custom_image_served_publicly');

// 6. Simulasikan pesanan lama untuk produk terbatas, lalu jadikan periode_akhir_tayang kedaluwarsa ->
//    produk hilang otomatis dari katalog, detail (404), sitemap, DAN kartu promo terkait otomatis hilang,
//    sementara pesanan historis tetap utuh!
$db->prepare(
  "INSERT INTO pesanan
    (nomor_pesanan, akun_pengguna_id, status_pesanan, status_pembayaran, metode_pembayaran_utama,
     snapshot_alamat_pengiriman, kode_kurir_pilihan, layanan_kurir_pilihan,
     subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah)
   VALUES ('RV-LIM-20261229-01', ?, 'SELESAI', 'BERHASIL', 'QRIS', '{\"name\":\"Uji\"}', 'JNE', 'REG', 195000, 15000, 210000)"
)->execute([$customer['id']]);
$histOrderId = (int) $db->lastInsertId();
$db->prepare(
  "INSERT INTO item_pesanan
    (pesanan_id, produk_id, sku_snapshot, nama_produk_snapshot, satuan_jual_snapshot, jenis_produk_snapshot,
     jenis_penanganan_snapshot, harga_normal_satuan_snapshot, harga_satuan_final_snapshot, kuantitas, subtotal_baris_rupiah)
   VALUES (?, ?, 'KIT-AUTUMN-01', 'Paket Urban Jungle Musim Gugur', 'SET', 'PAKET_BERKEBUN', 'TAHAN_LAMA', 245000, 195000, 1, 195000)"
)->execute([$histOrderId, $kitId]);

// Perbarui periode_akhir_tayang menjadi sudah lewat (tanpa menghapus produk!)
$kitDetailBeforeExpire = $productService->read($admin, $adminSession, ['id' => (string) $kitId])['item'];
$productService->mutate($admin, $adminSession, 'save', [
  'id' => (string) $kitId,
  'expectedVersion' => $kitDetailBeforeExpire['version'],
  'sku' => 'KIT-AUTUMN-01',
  'name' => 'Paket Urban Jungle Musim Gugur',
  'slug' => 'paket-urban-jungle-musim-gugur',
  'type' => 'PAKET_BERKEBUN',
  'handling' => 'TAHAN_LAMA',
  'stockPolicy' => 'STOK_PAKET_MANDIRI',
  'brand' => 'RylVa Green',
  'material' => 'Keramik & Media Organik',
  'unit' => 'SET',
  'completeness' => '3 tanaman mini, 3 pot gerabah, sekop mini, dan media tanam 1 kg.',
  'description' => 'Paket starter kit berkebun edisi musim gugur selama 3 bulan.',
  'care' => '',
  'warning' => '',
  'species' => '',
  'price' => 245000,
  'salePrice' => 195000,
  'saleStart' => $startPast,
  'saleEnd' => $endFuture,
  'publishStart' => $startPast,
  'publishEnd' => $endPast,
  'promoLabel' => 'Edisi Musim Gugur',
  'weight' => 1800,
  'length' => 300,
  'width' => 250,
  'height' => 250,
  'lowStock' => 3,
  'hasVariants' => false,
  'batchRequired' => false,
  'active' => true,
  'categoryIds' => [$catKitId],
  'primaryCategory' => $catKitId,
  'attributes' => [],
  'variants' => [],
  'images' => [['key' => $uploadedProductImg['key'], 'alt' => 'Paket Urban Jungle Musim Gugur']],
  'reason' => 'Mengakhiri periode tayang musim gugur tanpa menghapus data produk',
]);

$expiredListing = $publicCatalog->read(['limit' => 20]);
$assert(!in_array('paket-urban-jungle-musim-gugur', array_column($expiredListing['products'], 'slug'), true),
  'limited_product.expired_hidden_from_public_catalog');

$expiredDetail404 = false;
try
{
  $publicCatalog->read([], 'paket-urban-jungle-musim-gugur');
}
catch (HttpException $error)
{
  $expiredDetail404 = $error->status === 404;
}
$assert($expiredDetail404, 'limited_product.expired_detail_returns_404');

$sitemapAfterExpire = (new SeoDiscoveryController($db))->buildSitemapData(SeoUrlRouter::MODE_DIRECTORY)['xml'];
$assert(!str_contains($sitemapAfterExpire, 'paket-urban-jungle-musim-gugur'), 'sitemap.excludes_expired_limited_product');

// Pesanan historis tetap utuh 100%!
$orderIntact = (int) $db->query("SELECT COUNT(*) FROM item_pesanan WHERE pesanan_id = $histOrderId AND produk_id = $kitId")->fetchColumn();
$assert($orderIntact === 1, 'limited_product.historical_order_preserved_intact');

// StaffCatalogProjection menampilkan status expired dan filter status=expired & status=limited bekerja
$staffExpired = $productService->read($admin, $adminSession, ['status' => 'expired']);
$assert(count($staffExpired['items']) === 1 && $staffExpired['items'][0]['scheduleStatus'] === 'expired',
  'staff_catalog.filter_expired_works');
$staffLimited = $productService->read($admin, $adminSession, ['status' => 'limited']);
$assert(count($staffLimited['items']) === 1 && $staffLimited['items'][0]['scheduleStatus'] === 'scheduled',
  'staff_catalog.filter_limited_works');

// Kartu promo terkait produk yang sudah kedaluwarsa otomatis disembunyikan dari Beranda dan pos #4 otomatis naik mengisi slot ke-3!
$offersAfterExpire = $offerService->publicList();
$assert($offersAfterExpire['count'] === 3, 'home_offers.slot_auto_filled_by_next_live_offer');
$offerIdsLive = array_column($offersAfterExpire['offers'], 'id');
$assert(!in_array($offerKit['id'], $offerIdsLive, true), 'home_offers.expired_product_offer_auto_hidden');
$assert(in_array($offerFourth['id'], $offerIdsLive, true), 'home_offers.fourth_offer_promoted_when_first_hidden');

$staffOffers = $offerService->staffRead($admin, $adminSession);
$kitOfferRow = array_values(array_filter($staffOffers['items'], static fn (array $r): bool => $r['id'] === $offerKit['id']))[0];
$assert($kitOfferRow['displayStatus'] === 'product_hidden' && $kitOfferRow['isShownOnHome'] === false,
  'home_offers.staff_shows_product_hidden_status');

// Hapus kartu promo #4 dengan audit reason
$delRes = $offerService->delete($admin, $adminSession, ['id' => $offerFourth['id'], 'reason' => 'Menghapus kartu promo pengujian']);
$assert($delRes['deleted'] === true, 'home_offers.delete_succeeded');

// 6b. Uji tema warna kustom (validasi hex ketat, luminansi teks otomatis & payload publik)
$badHexRejected = false;
try
{
  $offerService->save($admin, $adminSession, [
    'badge' => 'KUSTOM',
    'title' => 'Uji Warna Tidak Valid',
    'description' => 'Harus ditolak jika bukan kode hex 6 digit.',
    'ctaText' => 'Lihat',
    'theme' => 'custom',
    'customBg' => 'red;injection',
    'customAccent' => '#375534',
    'customText' => '#FFFFFF',
    'destinationType' => 'PROMO_SPESIAL',
    'productId' => '',
    'categorySlug' => '',
    'imageSource' => 'BAWAAN',
    'builtinImage' => 'category-tools.webp',
    'customImageKey' => '',
    'imageAlt' => '',
    'publishStart' => null,
    'publishEnd' => null,
    'position' => 5,
    'active' => true,
    'reason' => 'Uji penolakan hex warna kustom tidak valid',
  ]);
}
catch (HttpException $error)
{
  $badHexRejected = $error->status === 422;
}
$assert($badHexRejected, 'home_offers.custom_color_invalid_hex_rejected_422');

$customOffer = $offerService->save($admin, $adminSession, [
  'badge' => 'WARNA KUSTOM',
  'title' => 'Koleksi Alat Berkebun Estetik',
  'description' => 'Sekop kayu, gunting pangkas, dan teko penyiram matte.',
  'ctaText' => 'Lihat Alat',
  'theme' => 'custom',
  'customBg' => '#1e2f23',
  'customAccent' => '#e8b954',
  'customText' => '',
  'destinationType' => 'PROMO_SPESIAL',
  'productId' => '',
  'categorySlug' => '',
  'imageSource' => 'BAWAAN',
  'builtinImage' => 'category-tools.webp',
  'customImageKey' => '',
  'imageAlt' => 'Alat Berkebun RylVa',
  'publishStart' => null,
  'publishEnd' => null,
  'position' => 1,
  'active' => true,
  'reason' => 'Uji tema warna kustom dengan kontras teks otomatis',
]);
$customPublic = $offerService->publicList()['offers'][0];
$assert($customPublic['id'] === $customOffer['id'] && $customPublic['theme'] === 'custom', 'home_offers.custom_theme_live');
$assert(($customPublic['customColors']['bg'] ?? '') === '#1E2F23'
  && ($customPublic['customColors']['accent'] ?? '') === '#E8B954'
  && ($customPublic['customColors']['text'] ?? '') === '#FFFFFF'
  && ($customPublic['customColors']['ctaText'] ?? '') === '#142214',
  'home_offers.custom_color_auto_contrast_computed');

$staffAfterCustom = $offerService->staffRead($admin, $adminSession);
$kitProdOption = array_values(array_filter($staffAfterCustom['products'], static fn (array $p): bool => $p['id'] === (string) $kitId))[0] ?? null;
$assert($kitProdOption !== null && $kitProdOption['isLimited'] === true && $kitProdOption['promoLabel'] === 'Edisi Musim Gugur',
  'home_offers.staff_products_expose_limited_tag_and_label');
$kitOfferMeta = array_values(array_filter($staffAfterCustom['items'], static fn (array $r): bool => $r['id'] === $offerKit['id']))[0] ?? null;
$assert($kitOfferMeta !== null && $kitOfferMeta['isLimitedProduct'] === true && $kitOfferMeta['productPromoLabel'] === 'Edisi Musim Gugur',
  'home_offers.staff_items_expose_is_limited_product');

// 7. Uji robots.txt mengizinkan /api/home-offers di mode production
putenv('APP_ENV=production');
putenv('APP_BASE_URL=https://rylvagreen.biz.id');
$robots = (new SeoDiscoveryController($db))->robots(new Request('GET', '/robots.txt'));
$assert(str_contains($robots->body, 'Allow: /api/home-offers'), 'robots.production_allows_api_home_offers');

// 8. Uji SSR live StagingQueryRouting: footer Kontak RylVa jadi plain text, home-offers statis disembunyikan, kategori home jadi <a>
putenv('APP_ENV=staging');
putenv('BACKEND_ENABLED=true');
$homeHtml = (string) file_get_contents($root . '/public/pages/public/home.html');
$homeRes = \StagingQueryRouting::response(
  new Response($homeHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/home.html'),
  SeoUrlRouter::MODE_DIRECTORY
);
$assert(str_contains($homeRes->body, '<div class="storefront-social-item">'), 'ssr.footer_contacts_plain_text_div');
$assert(!str_contains($homeRes->body, 'data-storefront-page="Facebook RylVa_Green"'), 'ssr.footer_contacts_no_facebook_button');
$assert(!str_contains($homeRes->body, 'data-storefront-page="Instagram @Va_RylVa"'), 'ssr.footer_contacts_no_instagram_button');
$assert(preg_match('~<section[^>]*class="home-offers"[^>]*\bhidden\b~i', $homeRes->body) === 1, 'ssr.live_home_hides_static_prototype_offers');
$assert(str_contains($homeRes->body, 'data-home-collection="plants"') && str_contains($homeRes->body, 'Tanaman Hias'),
  'ssr.home_category_circle_1_merged_to_tanaman_hias');
$assert(str_contains($homeRes->body, 'data-home-collection="tools"')
  && str_contains($homeRes->body, 'Alat Berkebun')
  && str_contains($homeRes->body, 'category-tools.webp'),
  'ssr.home_category_circle_2_switched_to_alat_berkebun');

// 8b. Uji perbaikan audit halaman informasi publik (SSR about.html domain live + penghapusan aria-label "2 produk contoh")
$aboutHtml = (string) file_get_contents($root . '/public/pages/public/about.html');
$aboutRes = StagingQueryRouting::response(
  new Response($aboutHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/about.html'),
  SeoUrlRouter::MODE_DIRECTORY
);
$assert(str_contains($aboutRes->body, '/kategori/?domain=TANAMAN_HIAS')
  && str_contains($aboutRes->body, '/kategori/?domain=ALAT_BERKEBUN')
  && !str_contains($aboutRes->body, 'category=plants')
  && !str_contains($aboutRes->body, '2 produk contoh'),
  'ssr.about_live_domains_and_clean_cart_aria');

// Uji juga bentuk HTML rilis UAT pre-adapted (/index.php?route=%2Fpages%2Fpublic%2Fcatalog.html&amp;category=...)
$aboutAdaptedHtml = str_replace(
  '/pages/public/catalog.html?category=',
  '/index.php?route=%2Fpages%2Fpublic%2Fcatalog.html&amp;category=',
  $aboutHtml
);
$aboutAdaptedRes = StagingQueryRouting::response(
  new Response($aboutAdaptedHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/about.html'),
  SeoUrlRouter::MODE_DIRECTORY
);
$assert(str_contains($aboutAdaptedRes->body, '/kategori/?domain=TANAMAN_HIAS')
  && str_contains($aboutAdaptedRes->body, '/kategori/?domain=ALAT_BERKEBUN')
  && !str_contains($aboutAdaptedRes->body, 'category=plants')
  && !str_contains($aboutAdaptedRes->body, '2 produk contoh'),
  'ssr.about_preadapted_release_html_live_domains_and_clean_cart_aria');

$faqHtml = (string) file_get_contents($root . '/public/pages/public/faq.html');
$faqRes = StagingQueryRouting::response(
  new Response($faqHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/faq.html'),
  SeoUrlRouter::MODE_DIRECTORY
);
$assert(!str_contains($faqRes->body, '2 produk contoh')
  && str_contains($faqRes->body, 'aria-label="Keranjang"'),
  'ssr.faq_clean_cart_aria');

// 9. Uji bin/import-bouquet-catalog-preset.php (--check, --apply, --apply idempoten)
$presetEnv = $fixture['directory'] . '/preset.env';
file_put_contents($presetEnv,
  "APP_ENV=testing\nAPP_BASE_URL=http://127.0.0.1\nAPP_TIMEZONE=UTC\nBACKEND_ENABLED=true\n"
  . "APP_KEY={$fixture['settings']['appKey']}\nSESSION_SECRET={$fixture['settings']['sessionSecret']}\n"
  . "DB_HOST=127.0.0.1\nDB_PORT={$fixture['connection']['port']}\nDB_NAME={$fixture['database']}\n"
  . "DB_USER={$fixture['connection']['user']}\nDB_PASSWORD={$fixture['connection']['password']}\n"
);
$runPreset = static function (string $flag) use ($root, $presetEnv): array
{
  $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/import-bouquet-catalog-preset.php')
    . ' ' . $flag . ' --env=' . escapeshellarg($presetEnv);
  exec($cmd . ' 2>&1', $out, $code);
  if ($code !== 0)
  {
    throw new RuntimeException("Preset importer gagal ($flag): " . implode("\n", $out));
  }
  return json_decode(implode("\n", $out), true, 64, JSON_THROW_ON_ERROR);
};
$checkOut = $runPreset('--check');
$assert($checkOut['actionNeeded'] === true && $checkOut['materialsToCreate'] === 21 && $checkOut['signatureRecipeExists'] === false,
  'bouquet_preset.check_before_apply');
$apply1 = $runPreset('--apply');
$assert($apply1['status'] === 'OK' && $apply1['materialsCreated'] === 21 && $apply1['recipeStatus'] === 'CREATED',
  'bouquet_preset.apply_pass_1_creates_all');
$apply2 = $runPreset('--apply');
$assert($apply2['status'] === 'OK' && $apply2['materialsCreated'] === 0 && $apply2['recipeStatus'] === 'ALREADY_EXISTS',
  'bouquet_preset.apply_pass_2_idempotent');

// 9b. Uji urutan default BouquetRecipes::all(true): resep 45-opsi (Signature) selalu di posisi #1 di atas resep uji 1-opsi!
$catBuketId = (int) $db->query("SELECT id FROM kategori_produk WHERE slug_kategori = 'buket-bunga'")->fetchColumn();
$db->prepare(
  "INSERT INTO produk
    (sku, nama_produk, slug_produk, kategori_utama_id, jenis_produk, satuan_jual, deskripsi_produk,
     harga_dasar_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter,
     status_produk, jenis_penanganan, dibuat_oleh_akun_id)
   VALUES ('BK-MINI-01', 'Buket Uji 1 Opsi', 'buket-uji-1-opsi', ?, 'BUKET_KUSTOM', 'BUKET',
     'Resep uji sederhana dengan 1 opsi.', 20000, 300, 200, 150, 300, 'AKTIF', 'MUDAH_LAYU', ?)"
)->execute([$catBuketId, (int) $admin['id']]);
$miniProdId = (int) $db->lastInsertId();
$anyMaterialId = (string) $db->query("SELECT id FROM bahan_produksi WHERE status_aktif = 'AKTIF' LIMIT 1")->fetchColumn();
(new BouquetProduction($db))->mutate($admin, $adminSession, 'save', [
  'productId' => (string) $miniProdId,
  'name' => 'Buket Uji 1 Opsi',
  'productCode' => 'BUKET-MINI-TST',
  'variant' => 'Reguler',
  'price' => 20000,
  'active' => true,
  'version' => 0,
  'base' => [['materialId' => $anyMaterialId, 'units' => 100]],
  'groups' => [[
    'id' => 'g1', 'name' => 'Bunga', 'minimum' => 1, 'maximum' => 1,
    'options' => [[
      'id' => 'o1', 'name' => 'Mawar 1', 'price' => 10000, 'pack' => '1', 'max' => 1,
      'visualType' => 'flower-rose', 'visualColor' => '#B8293D', 'active' => true, 'incompatible' => '',
      'ingredients' => [['materialId' => $anyMaterialId, 'units' => 100]],
    ]],
  ]],
  'changeReason' => 'Membuat resep 1 opsi untuk uji prioritas urutan publik',
]);
$publicRecipes = (new BouquetRecipes($db))->all(true);
$assert(count($publicRecipes) >= 2 && $publicRecipes[0]['productCode'] === 'BUKET-SIG-KONVA',
  'bouquet_recipes.public_sorts_richest_signature_recipe_first');

// 10. Verifikasi keutuhan rantai hash audit log seluruh operasi!
$chain = (new AuditChainVerifier($db))->verify();
$assert($chain['valid'] === true && $chain['checked'] > 0, 'audit.hash_chain_valid_after_all_operations');

echo json_encode([
  'status' => 'PASS',
  'checksPassed' => count($checks),
  'auditChecked' => $chain['checked'],
  'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
