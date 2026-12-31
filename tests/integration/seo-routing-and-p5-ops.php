<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Config\IntegrationConfiguration;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\System\OperationalMaintenanceService;
use RylvaGreen\Domain\System\ProductionPreflightService;
use RylvaGreen\Http\Controllers\PublicStore\SeoDiscoveryController;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\PageMetadata;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Http\SeoUrlRouter;
use RylvaGreen\Infrastructure\Mail\AccountEmailLayout;
use RylvaGreen\Infrastructure\Mail\NotificationLinks;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
require_once dirname(__DIR__, 2) . '/deploy/php/StagingQueryRouting.php';

$fixture = authFixture();
$db = authFixtureConnection($fixture);
$seedOnly = in_array('--seed', $argv, true);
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

// Siapkan kategori & produk aktif untuk sitemap.xml, canonical, JSON-LD, dan uji browser pretty URL.
$db->exec("INSERT IGNORE INTO kategori_produk (kode_kategori, nama_kategori, slug_kategori, kelompok_domain, status_aktif)
  VALUES ('KAT-P5-SEO', 'Tanaman Indoor SEO', 'tanaman-indoor-seo', 'TANAMAN_HIAS', 'AKTIF')");
$categoryId = (int) $db->query("SELECT id FROM kategori_produk WHERE slug_kategori = 'tanaman-indoor-seo'")->fetchColumn();

$db->exec("INSERT IGNORE INTO lokasi_stok (kode_lokasi, nama_lokasi, status_aktif)
  VALUES ('LOK-P5-SEO', 'Gudang P5 SEO', 'AKTIF')");
$locationId = (int) $db->query("SELECT id FROM lokasi_stok WHERE kode_lokasi = 'LOK-P5-SEO'")->fetchColumn();

$existingProduct = $db->query("SELECT id FROM produk WHERE slug_produk = 'monstera-deliciosa-seo'")->fetchColumn();
if ($existingProduct === false)
{
  $stmt = $db->prepare("INSERT INTO produk
    (sku, nama_produk, slug_produk, kategori_utama_id, jenis_produk, satuan_jual, deskripsi_produk,
     harga_dasar_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter, status_produk)
    VALUES ('P5-MONSTERA-SEO', 'Monstera Deliciosa SEO', 'monstera-deliciosa-seo', ?, 'PRODUK_STANDAR', 'POT',
      'Tanaman hias Monstera Deliciosa daun lebar siap pajang untuk ruang tamu.', 185000, 1200, 300, 300, 500, 'AKTIF')");
  $stmt->execute([$categoryId]);
  $productId = (int) $db->lastInsertId();
  $db->prepare('INSERT IGNORE INTO relasi_produk_kategori (produk_id, kategori_produk_id) VALUES (?, ?)')
    ->execute([$productId, $categoryId]);
  $db->prepare('UPDATE produk SET jumlah_stok_jual = 12 WHERE id = ?')->execute([$productId]);
}
else
{
  $productId = (int) $existingProduct;
}
if ((int) $db->query('SELECT COUNT(*) FROM gambar_produk WHERE produk_id = ' . $productId)->fetchColumn() === 0)
{
  $db->prepare("INSERT INTO gambar_produk
    (produk_id, kunci_penyimpanan_berkas, teks_alternatif_seo, urutan_tampil, status_gambar_utama)
    VALUES (?, 'monstera-seo-cover.webp', 'Monstera Deliciosa SEO dalam pot terakota', 1, 1)")
    ->execute([$productId]);
}

// Produk bervarian untuk uji AggregateOffer JSON-LD
$existingVarProduct = $db->query("SELECT id FROM produk WHERE slug_produk = 'pot-terakota-seo'")->fetchColumn();
if ($existingVarProduct === false)
{
  $stmtVar = $db->prepare("INSERT INTO produk
    (sku, nama_produk, slug_produk, kategori_utama_id, jenis_produk, memiliki_varian, satuan_jual, deskripsi_produk,
     harga_dasar_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter, status_produk)
    VALUES ('P5-POT-SEO', 'Pot Terakota SEO', 'pot-terakota-seo', ?, 'PRODUK_STANDAR', 1, 'PCS',
      'Pot terakota bernapas dengan pilihan ukuran kecil hingga besar.', 45000, 800, 150, 150, 150, 'AKTIF')");
  $stmtVar->execute([$categoryId]);
  $varProductId = (int) $db->lastInsertId();
  $db->prepare('INSERT IGNORE INTO relasi_produk_kategori (produk_id, kategori_produk_id) VALUES (?, ?)')
    ->execute([$varProductId, $categoryId]);
  $db->prepare("INSERT INTO varian_produk
    (produk_id, sku_varian, nama_varian, satuan_jual_varian, harga_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter, jumlah_stok_varian, status_varian_utama, urutan_tampil, status_varian)
    VALUES (?, 'P5-POT-15', 'Ukuran 15 cm', 'PCS', 45000, 800, 150, 150, 150, 10, 1, 1, 'AKTIF'),
           (?, 'P5-POT-25', 'Ukuran 25 cm', 'PCS', 85000, 1600, 250, 250, 250, 6, 0, 2, 'AKTIF')")
    ->execute([$varProductId, $varProductId]);
}

// Siapkan SuperAdmin kedua untuk preflight quorum check
$db->exec("INSERT IGNORE INTO akun_pengguna (peran, email, nama_lengkap, hash_kata_sandi,
    rahasia_mfa_terenkripsi, status_mfa_aktif, status_akun)
  SELECT 'SUPERADMIN', 'sa2-p5@auth.example.test', 'SuperAdmin Kedua P5', hash_kata_sandi,
    rahasia_mfa_terenkripsi, 1, 'AKTIF' FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'");

// Siapkan 1 pesanan aktif untuk uji detail pesanan via nomor_pesanan di browser E2E
$customerIdSeed = (int) $db->query("SELECT id FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetchColumn();
$existingSeedOrder = $db->query("SELECT id FROM pesanan WHERE nomor_pesanan = 'RV-20261225-A1B2C3'")->fetchColumn();
if ($existingSeedOrder === false)
{
  $db->prepare("INSERT INTO pesanan
    (nomor_pesanan, akun_pengguna_id, status_pesanan, status_pembayaran, metode_pembayaran_utama,
     snapshot_alamat_pengiriman, kode_kurir_pilihan, layanan_kurir_pilihan,
     subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah)
    VALUES ('RV-20261225-A1B2C3', ?, 'SIAP_DIPROSES', 'BERHASIL', 'QRIS', ?, 'JNE', 'REG', 185000, 15000, 200000)")
    ->execute([$customerIdSeed, json_encode(['name' => 'Local Test customer', 'address' => 'Jl. Melati 12'], JSON_THROW_ON_ERROR)]);
  $seedOrderId = (int) $db->lastInsertId();
  $db->prepare("INSERT INTO item_pesanan
    (pesanan_id, produk_id, sku_snapshot, nama_produk_snapshot, satuan_jual_snapshot, jenis_produk_snapshot,
     jenis_penanganan_snapshot, harga_normal_satuan_snapshot, harga_satuan_final_snapshot, kuantitas, subtotal_baris_rupiah)
    VALUES (?, ?, 'P5-MONSTERA-SEO', 'Monstera Deliciosa SEO', 'POT', 'TANAMAN_HIAS', 'MUDAH_LAYU', 185000, 185000, 1, 185000)")
    ->execute([$seedOrderId, $productId]);
}
else
{
  $seedOrderId = (int) $existingSeedOrder;
}

if ($seedOnly)
{
  echo json_encode([
    'seeded' => true,
    'categorySlug' => 'tanaman-indoor-seo',
    'productSlug' => 'monstera-deliciosa-seo',
    'orderId' => (string) $seedOrderId,
    'orderNo' => 'RV-20261225-A1B2C3',
    'customerEmail' => 'customer@auth.example.test',
    'staffEmail' => 'superadmin@auth.example.test',
    'password' => $fixture['password'],
    'totpSecret' => $fixture['totpSecret'],
  ], JSON_THROW_ON_ERROR) . PHP_EOL;
  exit(0);
}

// =========================================================================
// 1. Pengujian SeoUrlRouter (round-trip 50+ rute, dynamic slug, 301, keamanan)
// =========================================================================
$config = SeoUrlRouter::config();
$assert(count($config['pages']) >= 45, 'Peta SEO memuat seluruh halaman publik, pelanggan, dan staf');

foreach ($config['pages'] as $clean => $logical)
{
  $publicPretty = SeoUrlRouter::publicUrl($logical, SeoUrlRouter::MODE_PRETTY);
  $assert($publicPretty === $clean, 'Pretty URL cocok untuk ' . $logical . ' -> ' . $clean);

  $resolvedPretty = SeoUrlRouter::resolveIncoming(new Request('GET', $clean), SeoUrlRouter::MODE_PRETTY);
  $assert($resolvedPretty['request']->path === $logical && $resolvedPretty['redirect'] === null,
    'Resolve pretty langsung tanpa redirect untuk ' . $clean);

  $resolvedLegacyQuery = SeoUrlRouter::resolveIncoming(
    new Request('GET', '/index.php', ['route' => $logical]),
    SeoUrlRouter::MODE_PRETTY
  );
  $assert($resolvedLegacyQuery['request']->path === $logical && $resolvedLegacyQuery['redirect'] === $clean,
    'Legacy ?route=' . $logical . ' dialihkan 301 ke ' . $clean);

  $resolvedQueryMode = SeoUrlRouter::resolveIncoming(
    new Request('GET', '/index.php', ['route' => $logical]),
    SeoUrlRouter::MODE_QUERY
  );
  $assert($resolvedQueryMode['request']->path === $logical && $resolvedQueryMode['redirect'] === null,
    'Mode query tetap meneruskan ' . $logical . ' tanpa redirect');
}

// Dynamic slug: produk, kategori, panduan perawatan
$assert(
  SeoUrlRouter::publicUrl('/pages/public/product-detail.html?product=monstera-deliciosa-seo&variant=2', SeoUrlRouter::MODE_PRETTY)
    === '/produk/monstera-deliciosa-seo?variant=2',
  'Slug produk dipromosikan ke /produk/{slug} sambil mempertahankan query lain'
);
$assert(
  SeoUrlRouter::publicUrl('/pages/public/product-detail.html?preview=staff-draft&snapshot=tok123', SeoUrlRouter::MODE_PRETTY)
    === '/produk?preview=staff-draft&snapshot=tok123',
  'Pratinjau draf staf tidak memakan slug produk'
);
$assert(
  SeoUrlRouter::publicUrl('/pages/public/category.html?category=tanaman-indoor-seo&q=monstera', SeoUrlRouter::MODE_PRETTY)
    === '/kategori/tanaman-indoor-seo?q=monstera',
  'Slug kategori dipromosikan ke /kategori/{slug}'
);
$assert(
  SeoUrlRouter::publicUrl('/pages/public/care-guide-detail.html?guide=monstera', SeoUrlRouter::MODE_PRETTY)
    === '/panduan-perawatan/monstera',
  'Slug panduan perawatan dipromosikan ke /panduan-perawatan/{slug}'
);

$resolvedProduct = SeoUrlRouter::resolveIncoming(new Request('GET', '/produk/monstera-deliciosa-seo', ['variant' => '2']), SeoUrlRouter::MODE_PRETTY);
$assert(
  $resolvedProduct['request']->path === '/pages/public/product-detail.html'
    && ($resolvedProduct['request']->query['product'] ?? null) === 'monstera-deliciosa-seo'
    && ($resolvedProduct['request']->query['variant'] ?? null) === '2'
    && $resolvedProduct['redirect'] === null,
  'Resolve /produk/{slug} menginjeksi query product secara transparan'
);

$resolvedLegacyProduct = SeoUrlRouter::resolveIncoming(
  new Request('GET', '/index.php', ['route' => '/pages/public/product-detail.html', 'product' => 'monstera-deliciosa-seo']),
  SeoUrlRouter::MODE_PRETTY
);
$assert($resolvedLegacyProduct['redirect'] === '/produk/monstera-deliciosa-seo', 'Legacy detail produk dialihkan 301 ke /produk/{slug}');

// Mode directory (berjalan di Nginx try_files $uri $uri/ =404 tanpa akses root)
$assert(
  SeoUrlRouter::publicUrl('/pages/customer/account.html', SeoUrlRouter::MODE_DIRECTORY) === '/akun/',
  'Mode directory memetakan /pages/customer/account.html -> /akun/'
);
$assert(
  SeoUrlRouter::publicUrl('/pages/public/home.html', SeoUrlRouter::MODE_DIRECTORY) === '/',
  'Mode directory menjaga beranda tetap /'
);
$assert(
  SeoUrlRouter::publicUrl('/pages/public/product-detail.html?product=monstera-deliciosa-seo', SeoUrlRouter::MODE_DIRECTORY)
    === '/produk/?product=monstera-deliciosa-seo',
  'Mode directory memetakan detail produk ke /produk/?product={slug}'
);
$assert(
  SeoUrlRouter::publicUrl('/pages/staff/orders-queue.html?order=RG-1', SeoUrlRouter::MODE_DIRECTORY)
    === '/staf/pesanan/?order=RG-1',
  'Mode directory memetakan halaman staf ke /staf/pesanan/'
);
$assert(
  SeoUrlRouter::publicUrl('/api/orders?tab=all', SeoUrlRouter::MODE_DIRECTORY)
    === '/index.php?route=%2Fapi%2Forders&tab=all',
  'Mode directory meneruskan API latar belakang lewat /index.php?route= agar POST/GET berjalan di Nginx =404'
);
$resolvedDirAccount = SeoUrlRouter::resolveIncoming(new Request('GET', '/akun/'), SeoUrlRouter::MODE_DIRECTORY);
$assert($resolvedDirAccount['request']->path === '/pages/customer/account.html' && $resolvedDirAccount['redirect'] === null,
  'Resolve /akun/ di mode directory berhasil tanpa redirect loop');
$resolvedDirLegacy = SeoUrlRouter::resolveIncoming(
  new Request('GET', '/index.php', ['route' => '/pages/customer/account.html']),
  SeoUrlRouter::MODE_DIRECTORY
);
$assert($resolvedDirLegacy['redirect'] === '/akun/', 'Legacy ?route= di mode directory dialihkan 301 ke /akun/');
$resolvedDirIndexPhp = SeoUrlRouter::resolveIncoming(new Request('GET', '/akun/index.php'), SeoUrlRouter::MODE_DIRECTORY);
$assert($resolvedDirIndexPhp['redirect'] === '/akun/', 'Permintaan eksplisit /akun/index.php dialihkan 301 ke /akun/');

$assert(
  SeoUrlRouter::publicUrl('/pages/auth/customer-login.html?returnTo=%2Fpages%2Fcustomer%2Faccount.html', SeoUrlRouter::MODE_DIRECTORY)
    === '/masuk/?returnTo=%2Fakun%2F',
  'Mode directory membersihkan returnTo pada tautan masuk menjadi /akun/ tanpa /pages/...html'
);
$assert(
  SeoUrlRouter::publicUrl('/pages/auth/customer-login.html?returnTo=%2Fpages%2Fcustomer%2Faccount.html', SeoUrlRouter::MODE_PRETTY)
    === '/masuk?returnTo=%2Fakun',
  'Mode pretty membersihkan returnTo pada tautan masuk menjadi /akun tanpa /pages/...html'
);
$assert(
  \RylvaGreen\Infrastructure\Identity\GoogleOidcClient::destination('/akun/') === '/pages/customer/account.html',
  'GoogleOidcClient::destination menerima returnTo bersih /akun/'
);
$assert(
  \RylvaGreen\Infrastructure\Identity\GoogleOidcClient::destination('/keranjang/') === '/pages/customer/cart.html',
  'GoogleOidcClient::destination menerima returnTo bersih /keranjang/'
);

// Mode pathinfo
$assert(
  SeoUrlRouter::publicUrl('/pages/customer/account.html', SeoUrlRouter::MODE_PATHINFO) === '/index.php/akun',
  'Mode pathinfo memetakan /pages/customer/account.html -> /index.php/akun'
);
$assert(
  SeoUrlRouter::publicUrl('/pages/public/home.html', SeoUrlRouter::MODE_PATHINFO) === '/',
  'Mode pathinfo menjaga beranda tetap /'
);
$resolvedPathInfo = SeoUrlRouter::resolveIncoming(new Request('GET', '/index.php/akun'), SeoUrlRouter::MODE_PATHINFO);
$assert($resolvedPathInfo['request']->path === '/pages/customer/account.html' && $resolvedPathInfo['redirect'] === null,
  'Resolve PATH_INFO /index.php/akun berhasil tanpa redirect');

// Alias & trailing slash
$assert(
  SeoUrlRouter::resolveIncoming(new Request('GET', '/bantuan'), SeoUrlRouter::MODE_PRETTY)['redirect'] === '/faq',
  'Alias /bantuan dialihkan 301 ke /faq'
);
$assert(
  SeoUrlRouter::resolveIncoming(new Request('GET', '/katalog/'), SeoUrlRouter::MODE_PRETTY)['redirect'] === '/katalog',
  'Trailing slash /katalog/ dialihkan 301 ke /katalog'
);

// Endpoint sensitif (API, OAuth callback, Midtrans webhook) tidak pernah diredirect
foreach ([
  new Request('POST', '/webhooks/midtrans'),
  new Request('POST', '/index.php', ['route' => '/webhooks/midtrans']),
  new Request('GET', '/auth/google/callback', ['code' => 'abc', 'state' => 'xyz']),
  new Request('GET', '/index.php', ['route' => '/auth/google/callback', 'code' => 'abc', 'state' => 'xyz']),
  new Request('GET', '/api/orders'),
  new Request('POST', '/staff/auth/login'),
  new Request('GET', '/robots.txt'),
  new Request('GET', '/sitemap.xml'),
] as $bypassReq)
{
  $res = SeoUrlRouter::resolveIncoming($bypassReq, SeoUrlRouter::MODE_PRETTY);
  $assert($res['redirect'] === null, 'Endpoint ' . $bypassReq->method . ' ' . $bypassReq->path . ' tidak pernah di-redirect');
}

// Penolakan traversal & route tidak sah
foreach (['//example.org', '/../config/.env', '/%2e%2e/config', '/path\\file'] as $badRoute)
{
  $rejected = false;
  try
  {
    SeoUrlRouter::resolveIncoming(new Request('GET', '/index.php', ['route' => $badRoute]), SeoUrlRouter::MODE_PRETTY);
  }
  catch (HttpException $error)
  {
    $rejected = $error->status === 400 && $error->errorCode === 'INVALID_ROUTE';
  }
  $assert($rejected, 'Route tidak valid ditolak dengan 400: ' . $badRoute);
}

// =========================================================================
// 2. Pengujian StagingQueryRouting::response (HTML rewrite, asset path, preview note)
// =========================================================================
$sampleHtml = '<!doctype html><html lang="id"><head><title>Uji</title>'
  . '<link rel="stylesheet" href="../../assets/css/storefront/home.css">'
  . '<script src="/assets/js/shared/query-routing.js" data-logical-page="/pages/public/about.html"></script>'
  . '</head><body>'
  . '<p class="home-preview-note" id="storefront-preview-note" role="status">Pratinjau situs RylVa Green.</p>'
  . '<a href="/pages/customer/account.html">Akun</a>'
  . '<a href="/index.php?route=%2Fpages%2Fpublic%2Fcatalog.html&amp;q=monstera">Katalog</a>'
  . '<a href="#tentang">Anchor</a>'
  . '<a href="https://wa.me/6289656110902">WA</a>'
  . '</body></html>';

$rendered = StagingQueryRouting::response(
  new Response('<html data-backend-enabled="true">' . substr($sampleHtml, strlen('<!doctype html><html lang="id">')), 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/about.html'),
  SeoUrlRouter::MODE_PRETTY
);
$assert(str_contains($rendered->body, 'href="/assets/css/storefront/home.css"'), 'Aset relatif ../../assets/ dinormalisasi menjadi /assets/');
$assert(str_contains($rendered->body, '<base href="/tentang-kami">'), 'Base tag memakai alamat kanonis halaman saat ini');
$assert(str_contains($rendered->body, 'href="/akun"'), 'Tautan /pages/customer/account.html ditulis ulang menjadi /akun');
$assert(str_contains($rendered->body, 'href="/katalog?q=monstera"'), 'Tautan legacy ?route= ditulis ulang menjadi /katalog?q=monstera');
$assert(str_contains($rendered->body, 'href="#tentang"'), 'Tautan anchor #tentang tetap utuh');
$assert(str_contains($rendered->body, 'href="https://wa.me/6289656110902"'), 'Tautan eksternal WA tidak berubah');
$assert(str_contains($rendered->body, 'data-url-mode="pretty"'), 'Script query-routing membawa data-url-mode="pretty"');
$assert(preg_match('~<p[^>]*id="storefront-preview-note"[^>]*\bhidden\b~i', $rendered->body) === 1, 'Banner pratinjau otomatis disembunyikan saat backend aktif');
$assert(str_contains($rendered->body, '<link rel="canonical" href="https://rylvagreen.biz.id/tentang-kami">'), 'Canonical memakai URL bersih tanpa index.php?route=');
$assert(str_contains($rendered->body, 'application/ld+json'), 'JSON-LD terinjeksi pada halaman publik terindeks');

// =========================================================================
// 3. Pengujian PageMetadata JSON-LD, robots.txt, sitemap.xml, NotificationLinks, IntegrationConfig
// =========================================================================
$homeMeta = PageMetadata::describe(new Request('GET', '/pages/public/home.html'), 200);
$assert($homeMeta['url'] === 'https://rylvagreen.biz.id/', 'Canonical beranda bersih https://rylvagreen.biz.id/');
$assert(count($homeMeta['structuredData']) === 3, 'Beranda memiliki JSON-LD Organization, WebSite, dan Florist');
$homeSchemaTypes = array_column($homeMeta['structuredData'], '@type');
$assert(in_array('Organization', $homeSchemaTypes, true)
  && in_array('WebSite', $homeSchemaTypes, true)
  && in_array('Florist', $homeSchemaTypes, true), 'Beranda memancarkan Organization, WebSite, dan Florist');

$staffMeta = PageMetadata::describe(new Request('GET', '/pages/auth/staff-login.html'), 200);
$assert(!str_contains($staffMeta['description'], 'Pratinjau'), 'Deskripsi meta staff-login bersih tanpa kata Pratinjau');
$assert($staffMeta['structuredData'] === [], 'Halaman noindex tidak memancarkan JSON-LD');

// Uji SeoDiscoveryController (staging vs production)
$setEnv = static function (array $vars): void
{
  foreach ($vars as $key => $value)
  {
    putenv($value === null ? $key : $key . '=' . $value);
  }
};
$setEnv([
  'APP_ENV' => 'staging',
  'APP_DEBUG' => 'false',
  'BACKEND_ENABLED' => 'true',
  'APP_BASE_URL' => 'https://uat.rylvagreen.biz.id',
  'URL_REWRITE_MODE' => 'pretty',
  'POLICY_VERSION' => '2026-12-31',
  'GOOGLE_SITE_VERIFICATION' => 'gsc-token-uji-rylva-12345',
  'DB_HOST' => $fixture['connection']['host'],
  'DB_PORT' => (string) $fixture['connection']['port'],
  'DB_NAME' => $fixture['database'],
  'DB_USER' => $fixture['connection']['user'],
  'DB_PASSWORD' => $fixture['connection']['password'],
  'APP_KEY' => $fixture['settings']['appKey'],
  'SESSION_SECRET' => $fixture['settings']['sessionSecret'],
]);

// 3b. Uji metadata kategori ?domain=..., foto produk asli, AggregateOffer, FAQPage, Article, HTTP 404 asli, & SSR <a href>
$domainMeta = PageMetadata::describe(new Request('GET', '/pages/public/category.html', ['domain' => 'TANAMAN_HIAS']), 200);
$assert($domainMeta['title'] === 'Tanaman Hias Bandung | RylVa Green' && $domainMeta['indexable'] === true
  && $domainMeta['url'] === 'https://rylvagreen.biz.id/kategori?domain=TANAMAN_HIAS',
  'Kategori ?domain=TANAMAN_HIAS memiliki judul, indexable, dan canonical khusus');

$invalidDomainRes = PageMetadata::apply(
  new Response('<!doctype html><html lang="id"><head><title>X</title></head><body></body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/category.html', ['domain' => 'DOMAIN_TIDAK_ADA'])
);
$assert($invalidDomainRes->status === 404 && str_contains($invalidDomainRes->body, 'noindex, nofollow, noarchive'),
  'Kategori dengan domain tidak valid mengembalikan HTTP 404 asli + noindex');

$productRes = PageMetadata::apply(
  new Response('<!doctype html><html lang="id"><head><title>X</title></head><body></body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/product-detail.html', ['product' => 'monstera-deliciosa-seo'])
);
$assert($productRes->status === 200, 'Produk aktif mengembalikan HTTP 200');
$assert(str_contains($productRes->body, 'og:image" content="https://rylvagreen.biz.id/catalog/image?key=monstera-seo-cover.webp"'),
  'og:image produk memakai foto asli dari gambar_produk (bukan banner generik)');
$assert(str_contains($productRes->body, 'og:image:type" content="image/webp"'),
  'og:image:type menyesuaikan MIME foto produk asli (.webp)');
$assert(str_contains($productRes->body, 'product:price:amount" content="185000"')
  && str_contains($productRes->body, 'product:price:currency" content="IDR"')
  && str_contains($productRes->body, 'product:availability" content="in stock"'),
  'Open Graph produk (price, currency, availability) disuntikkan');
$assert(str_contains($productRes->body, '"hasMerchantReturnPolicy"') && str_contains($productRes->body, '"shippingDetails"'),
  'JSON-LD Product menyertakan MerchantReturnPolicy dan OfferShippingDetails untuk GSC Merchant Listings');
$assert(str_contains($productRes->body, 'google-site-verification" content="gsc-token-uji-rylva-12345"')
  && str_contains($productRes->body, 'hreflang="id-ID"')
  && str_contains($productRes->body, '/assets/images/storefront/icon-48.png'),
  'Halaman indeksabel menyuntikkan google-site-verification, hreflang id-ID, dan ikon 48px');

$variantProdMeta = PageMetadata::describe(new Request('GET', '/pages/public/product-detail.html', ['product' => 'pot-terakota-seo']), 200);
$variantProductSchema = array_values(array_filter(
  $variantProdMeta['structuredData'],
  static fn (array $s): bool => ($s['@type'] ?? '') === 'Product'
))[0] ?? null;
$assert(is_array($variantProductSchema)
  && ($variantProductSchema['offers']['@type'] ?? '') === 'AggregateOffer'
  && ($variantProductSchema['offers']['lowPrice'] ?? '') === '45000'
  && ($variantProductSchema['offers']['highPrice'] ?? '') === '85000'
  && ($variantProductSchema['offers']['offerCount'] ?? 0) === 2,
  'Produk multi-varian memancarkan AggregateOffer (lowPrice=45000, highPrice=85000, offerCount=2)');

$missingProductRes = PageMetadata::apply(
  new Response('<!doctype html><html lang="id"><head><title>X</title></head><body></body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/product-detail.html', ['product' => 'produk-hilang-404'])
);
$assert($missingProductRes->status === 404 && str_contains($missingProductRes->body, 'noindex, nofollow, noarchive'),
  'Slug produk tidak ditemukan mengembalikan HTTP 404 asli + noindex');

$faqRes = PageMetadata::apply(
  new Response((string) file_get_contents($root . '/public/pages/public/faq.html'), 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/faq.html')
);
$assert($faqRes->status === 200 && str_contains($faqRes->body, '"@type":"FAQPage"') && str_contains($faqRes->body, '"@type":"Question"'),
  'Halaman FAQ memancarkan JSON-LD FAQPage dari konten HTML aktual');

$guideRes = PageMetadata::apply(
  new Response('<!doctype html><html lang="id"><head><title>X</title></head><body></body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/care-guide-detail.html', ['guide' => 'monstera'])
);
$assert($guideRes->status === 200 && str_contains($guideRes->body, '"@type":"Article"'),
  'Detail panduan perawatan memancarkan JSON-LD Article');

$missingGuideRes = PageMetadata::apply(
  new Response('<!doctype html><html lang="id"><head><title>X</title></head><body></body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/care-guide-detail.html', ['guide' => 'panduan-hilang-404'])
);
$assert($missingGuideRes->status === 404, 'Panduan tidak ditemukan mengembalikan HTTP 404 asli');

$contactMeta = PageMetadata::describe(new Request('GET', '/pages/public/contact.html'), 200);
$assert(in_array('Florist', array_column($contactMeta['structuredData'], '@type'), true),
  'Halaman Kontak memancarkan JSON-LD Florist (LocalBusiness)');

// Uji konversi navigasi publik <button> -> <a href> langsung di SSR HTML
$homeSsr = StagingQueryRouting::response(
  new Response((string) file_get_contents($root . '/public/pages/public/home.html'), 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/home.html'),
  SeoUrlRouter::MODE_DIRECTORY,
  $root . '/public'
);
$assert(str_contains($homeSsr->body, 'href="/katalog/"')
  && str_contains($homeSsr->body, 'href="/kategori/?domain=TANAMAN_HIAS"')
  && str_contains($homeSsr->body, 'href="/kategori/?domain=FLORIST_DAN_BUKET"')
  && str_contains($homeSsr->body, 'href="/faq/"')
  && str_contains($homeSsr->body, 'href="/panduan-perawatan/"'),
  'SSR mempromosikan tautan publik header, kartu kategori beranda, dan footer ke <a href>');
$assert(str_contains($homeSsr->body, '<button class="storefront-account-action" type="button" data-storefront-page="Akun">'),
  'Tombol interaktif privat (Akun/Wishlist/Keranjang) tetap berupa <button>');

$seoController = new SeoDiscoveryController($db);
$stagingRobots = $seoController->robots(new Request('GET', '/robots.txt'));
$assert(trim($stagingRobots->body) === "User-agent: *\nDisallow: /", 'robots.txt non-produksi selalu menutup perayapan (Disallow: /)');

$sitemapRes = $seoController->sitemap(new Request('GET', '/sitemap.xml'));
$assert($sitemapRes->status === 200 && str_contains($sitemapRes->headers['Content-Type'], 'application/xml'), 'sitemap.xml mengembalikan XML valid');
$assert(str_contains($sitemapRes->body, 'xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"'), 'sitemap.xml mendukung ekstensi Image Sitemap');
$assert(str_contains($sitemapRes->body, '<loc>https://rylvagreen.biz.id/</loc>'), 'sitemap.xml memuat beranda bersih');
$assert(str_contains($sitemapRes->body, '<loc>https://rylvagreen.biz.id/katalog</loc>'), 'sitemap.xml memuat /katalog');
$assert(str_contains($sitemapRes->body, '<loc>https://rylvagreen.biz.id/kategori/tanaman-indoor-seo</loc>'), 'sitemap.xml memuat kategori aktif dari DB');
$assert(str_contains($sitemapRes->body, '<loc>https://rylvagreen.biz.id/kategori?domain=TANAMAN_HIAS</loc>'), 'sitemap.xml memuat domain kategori aktif dari DB');
$assert(str_contains($sitemapRes->body, '<loc>https://rylvagreen.biz.id/produk/monstera-deliciosa-seo</loc>'), 'sitemap.xml memuat produk aktif dari DB');
$assert(str_contains($sitemapRes->body, '<image:loc>https://rylvagreen.biz.id/catalog/image?key=monstera-seo-cover.webp</image:loc>'), 'sitemap.xml menyertakan foto utama produk pada <image:image>');
$assert(!str_contains($sitemapRes->body, '/staf'), 'sitemap.xml tidak membocorkan halaman staf');

// Uji NotificationLinks & AccountEmailLayout memakai URL bersih
$assert(
  NotificationLinks::url('https://rylvagreen.biz.id', '/pages/customer/order-detail.html?orderId=42', SeoUrlRouter::MODE_PRETTY)
    === 'https://rylvagreen.biz.id/pesanan?orderId=42',
  'NotificationLinks menghasilkan tautan email ramah SEO'
);
$assert(
  AccountEmailLayout::pageUrl('https://rylvagreen.biz.id', '/pages/public/contact.html')
    === 'https://rylvagreen.biz.id/kontak',
  'AccountEmailLayout::pageUrl menghasilkan tautan kontak ramah SEO'
);

// Uji IntegrationConfiguration menerima callback bersih dan legacy
$googleClean = IntegrationConfiguration::normalize([
  'google' => [
    'enabled' => true,
    'clientId' => 'cid.apps.googleusercontent.com',
    'clientSecret' => 'secret-value-123456',
    'redirectUri' => 'https://rylvagreen.biz.id/auth/google/callback',
  ],
], 'https://rylvagreen.biz.id');
$assert($googleClean['google']['redirectUri'] === 'https://rylvagreen.biz.id/auth/google/callback', 'Google OIDC menerima callback bersih /auth/google/callback');
$googleLegacy = IntegrationConfiguration::normalize([
  'google' => [
    'enabled' => true,
    'clientId' => 'cid.apps.googleusercontent.com',
    'clientSecret' => 'secret-value-123456',
    'redirectUri' => 'https://uat.rylvagreen.biz.id/index.php?route=%2Fauth%2Fgoogle%2Fcallback',
  ],
], 'https://uat.rylvagreen.biz.id');
$assert(str_contains($googleLegacy['google']['redirectUri'], 'route=%2Fauth%2Fgoogle%2Fcallback'), 'Google OIDC tetap kompatibel dengan callback legacy UAT');

// =========================================================================
// 4. Pengujian OperationalMaintenanceService (cron pemeliharaan)
// =========================================================================
$customerId = (int) $db->query("SELECT id FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetchColumn();
$maintenance = new OperationalMaintenanceService($db);

// 4a. Pesanan kedaluwarsa tanpa attempt MENUNGGU -> harus dibatalkan & reservasi dilepas
$db->prepare("INSERT INTO pesanan
  (nomor_pesanan, akun_pengguna_id, status_pesanan, status_pembayaran, metode_pembayaran_utama,
   snapshot_alamat_pengiriman, kode_kurir_pilihan, layanan_kurir_pilihan,
   subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah, waktu_batas_pembayaran)
  VALUES ('RG-P5-EXPIRED-1', ?, 'MENUNGGU_PEMBAYARAN', 'MENUNGGU', 'QRIS', '{}', 'JNE', 'REG',
    185000, 15000, 200000, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE))")
  ->execute([$customerId]);
$expiredOrderId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO reservasi_stok_pesanan
  (pesanan_id, produk_id, lokasi_stok_id, metode_pembayaran, kuantitas_direservasi, kunci_idempotensi, waktu_kedaluwarsa)
  VALUES (?, ?, ?, 'QRIS', 2, 'p5-expire-res-1', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE))")
  ->execute([$expiredOrderId, $productId, $locationId]);

// 4b. Pesanan kedaluwarsa yang MASIH memiliki attempt Midtrans MENUNGGU -> TIDAK boleh ditutup paksa
$db->prepare("INSERT INTO pesanan
  (nomor_pesanan, akun_pengguna_id, status_pesanan, status_pembayaran, metode_pembayaran_utama,
   snapshot_alamat_pengiriman, kode_kurir_pilihan, layanan_kurir_pilihan,
   subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah, waktu_batas_pembayaran)
  VALUES ('RG-P5-PENDING-GW', ?, 'MENUNGGU_PEMBAYARAN', 'MENUNGGU', 'QRIS', '{}', 'JNE', 'REG',
    185000, 15000, 200000, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE))")
  ->execute([$customerId]);
$pendingGwOrderId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO percobaan_pembayaran_pesanan
  (pesanan_id, nomor_urut_percobaan, nama_penyedia_gateway, id_transaksi_gateway, metode_pembayaran,
   nominal_tagihan_rupiah, status_percobaan, waktu_kedaluwarsa_percobaan)
  VALUES (?, 1, 'MIDTRANS_SANDBOX', 'RG-P5-PENDING-GW-1', 'QRIS', 200000, 'MENUNGGU', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE))")
  ->execute([$pendingGwOrderId]);

$expireRes = $maintenance->expireOrders(50);
$assert($expireRes['ordersExpired'] === 1, 'expireOrders menutup 1 pesanan kedaluwarsa tanpa attempt aktif');
$expiredRow = $db->query('SELECT status_pesanan, status_pembayaran FROM pesanan WHERE id = ' . $expiredOrderId)->fetch(PDO::FETCH_ASSOC);
$assert($expiredRow['status_pesanan'] === 'DIBATALKAN' && $expiredRow['status_pembayaran'] === 'KEDALUWARSA', 'Status pesanan kedaluwarsa menjadi DIBATALKAN / KEDALUWARSA');
$resStatus = $db->query('SELECT status_reservasi FROM reservasi_stok_pesanan WHERE pesanan_id = ' . $expiredOrderId)->fetchColumn();
$assert($resStatus === 'EXPIRED', 'Reservasi stok pesanan kedaluwarsa dilepas menjadi EXPIRED');
$pendingRow = $db->query('SELECT status_pesanan FROM pesanan WHERE id = ' . $pendingGwOrderId)->fetchColumn();
$assert($pendingRow === 'MENUNGGU_PEMBAYARAN', 'Pesanan dengan attempt Midtrans MENUNGGU dilindungi dari penutupan prematur');

// 4c. Purge rate limit lama, sesi lama, keranjang lama
$oldWindow = time() - 72 * 3600;
$freshWindow = time() - 60;
$db->prepare("INSERT INTO batas_laju_permintaan (kunci_batas_laju, awal_jendela_waktu, kode_aturan_rl, jumlah_permintaan)
  VALUES (?, ?, 'RL-15', 5), (?, ?, 'RL-15', 2)")
  ->execute([hash('sha256', 'p5-old-rl'), $oldWindow, hash('sha256', 'p5-fresh-rl'), $freshWindow]);
$db->prepare("INSERT INTO sesi_login
  (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi, token_csrf_sesi, alamat_ip_awal, prefiks_ip_terakhir,
   hash_agen_pengguna, waktu_dibuat, waktu_terlihat_terakhir, waktu_kedaluwarsa)
  VALUES (?, ?, 'PELANGGAN', ?, '127.0.0.1', '127.0.0.0', ?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY),
    DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY), DATE_SUB(UTC_TIMESTAMP(), INTERVAL 35 DAY))")
  ->execute([hash('sha256', 'p5-old-session'), $customerId, bin2hex(random_bytes(32)), hash('sha256', 'UA')]);
$db->prepare("INSERT INTO keranjang (akun_pengguna_id, status_keranjang, waktu_aktivitas_terakhir)
  VALUES (?, 'AKTIF', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY))")
  ->execute([$customerId]);

$purgeRes = $maintenance->purgeRateLimitsAndSessions(48, 30, 30);
$assert($purgeRes['rateLimitsRemoved'] >= 1, 'purgeRateLimits menghapus baris rate limit lama');
$assert($purgeRes['sessionsRemoved'] >= 1, 'purgeRateLimits menghapus sesi kedaluwarsa lama');
$assert($purgeRes['cartsExpired'] >= 1, 'purgeRateLimits menandai keranjang tidak aktif > 30 hari sebagai KEDALUWARSA');
$freshRlCount = (int) $db->query("SELECT COUNT(*) FROM batas_laju_permintaan WHERE kunci_batas_laju = '" . hash('sha256', 'p5-fresh-rl') . "'")->fetchColumn();
$assert($freshRlCount === 1, 'Baris rate limit aktif tidak ikut terhapus');

// 4d. Cleanup akun belum terverifikasi (>72 jam, tanpa transaksi) & token lama
$db->exec("INSERT INTO akun_pengguna (peran, email, nama_lengkap, status_akun, dibuat_pada)
  VALUES ('CUSTOMER', 'stale-unverified@auth.example.test', 'Akun Lama Belum Verif', 'BELUM_TERVERIFIKASI',
    DATE_SUB(UTC_TIMESTAMP(), INTERVAL 96 HOUR))");
$staleUnverifiedId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO kode_verifikasi
  (akun_pengguna_id, tujuan_verifikasi, email_tujuan, hash_kode_atau_token, waktu_kedaluwarsa)
  VALUES (?, 'VERIFIKASI_EMAIL_REGISTRASI', 'customer@auth.example.test', ?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 20 DAY))")
  ->execute([$customerId, hash('sha256', 'p5-old-token')]);

$cleanupRes = $maintenance->cleanupUnverifiedAccounts(72, 14);
$assert($cleanupRes['verificationTokensRemoved'] >= 1, 'cleanupUnverifiedAccounts membersihkan kode verifikasi lama');
$assert($cleanupRes['unverifiedAccountsRemoved'] >= 1, 'cleanupUnverifiedAccounts menghapus akun belum terverifikasi > 72 jam');
$stillExists = (int) $db->query('SELECT COUNT(*) FROM akun_pengguna WHERE id = ' . $staleUnverifiedId)->fetchColumn();
$assert($stillExists === 0, 'Akun belum terverifikasi lama sudah terhapus');
$freshUnverifiedExists = (int) $db->query("SELECT COUNT(*) FROM akun_pengguna WHERE email = 'unverified@auth.example.test'")->fetchColumn();
$assert($freshUnverifiedExists === 1, 'Akun belum terverifikasi baru (< 72 jam) tetap dipertahankan');

// Uji resolusi pesanan pelanggan via nomor_pesanan non-sekuensial + isolasi kepemilikan
$orderReader = new \RylvaGreen\Domain\Orders\OrderReader($db, true, null);
$resolvedByNo = \RylvaGreen\Domain\Orders\OrderReader::resolveCustomerOrderId($db, $customerId, 'RV-20261225-A1B2C3');
$assert($resolvedByNo === $seedOrderId, 'resolveCustomerOrderId menerima nomor_pesanan RV-20261225-A1B2C3');
$resolvedByNumeric = \RylvaGreen\Domain\Orders\OrderReader::resolveCustomerOrderId($db, $customerId, (string) $seedOrderId);
$assert($resolvedByNumeric === $seedOrderId, 'resolveCustomerOrderId tetap kompatibel dengan ID numerik lama');
$detailByNo = $orderReader->detail($customerId, 'RV-20261225-A1B2C3');
$assert($detailByNo['orderNo'] === 'RV-20261225-A1B2C3', 'OrderReader::detail pelanggan menerima nomor_pesanan non-sekuensial');

$otherUserId = (int) $db->query("SELECT id FROM akun_pengguna WHERE email = 'unverified@auth.example.test'")->fetchColumn();
$deniedOther = false;
try
{
  $orderReader->detail($otherUserId, 'RV-20261225-A1B2C3');
}
catch (HttpException $error)
{
  $deniedOther = $error->status === 404;
}
$assert($deniedOther, 'OrderReader::detail menolak akses nomor_pesanan milik pelanggan lain (404)');

$auditCheck = (new AuditChainVerifier($db))->verify();
$assert($auditCheck['valid'] === true, 'Rantai hash log audit tetap valid setelah pemeliharaan operasional');

// =========================================================================
// 5. Pengujian ProductionPreflightService (staging vs production gate)
// =========================================================================
$preflightStaging = (new ProductionPreflightService($root, $db))->evaluate('staging');
$stagingFails = array_values(array_filter($preflightStaging['checks'], static fn (array $c): bool => $c['status'] === 'fail'));
$assert($preflightStaging['passed'] === true, 'Gerbang preflight mode staging lulus: ' . json_encode($stagingFails));

$preflightProdFail = (new ProductionPreflightService($root, $db))->evaluate('production');
$assert($preflightProdFail['passed'] === false && $preflightProdFail['summary']['fail'] > 0,
  'Gerbang preflight mode produksi menolak konfigurasi staging');

// Uji dengan konfigurasi produksi penuh -> lulus semua gerbang + robots.txt Allow
$prodEnvVars = [
  'APP_ENV' => 'production',
  'APP_DEBUG' => 'false',
  'BACKEND_ENABLED' => 'true',
  'APP_BASE_URL' => 'https://rylvagreen.biz.id',
  'URL_REWRITE_MODE' => 'pretty',
  'POLICY_VERSION' => '2026-12-31',
  'RATE_LIMIT_ENABLED' => 'true',
  'DB_HOST' => $fixture['connection']['host'],
  'DB_PORT' => (string) $fixture['connection']['port'],
  'DB_NAME' => $fixture['database'],
  'DB_USER' => $fixture['connection']['user'],
  'DB_PASSWORD' => $fixture['connection']['password'],
  'APP_KEY' => $fixture['settings']['appKey'],
  'SESSION_SECRET' => $fixture['settings']['sessionSecret'],
  'SMTP_HOST' => 'smtp.example.test',
  'SMTP_PORT' => '587',
  'SMTP_USER' => 'mailer@rylvagreen.biz.id',
  'SMTP_PASSWORD' => 'SecretSmtpPasswordNotToLeak!',
  'EMAIL_FROM' => 'no-reply@rylvagreen.biz.id',
  'PAYMENT_ENABLED' => 'true',
  'PAYMENT_MODE' => 'production',
  'RYLVA_MIDTRANS_SANDBOX' => 'false',
  'PAYMENT_SERVER_KEY' => 'Mid-server-TestKeyOnly',
  'PAYMENT_CLIENT_KEY' => 'Mid-client-TestKeyOnly',
  'PAYMENT_WEBHOOK_SECRET' => 'Mid-webhook-SecretOnly',
  'CAPTCHA_SITE_KEY' => 'turnstile-site-key',
  'CAPTCHA_SECRET_KEY' => 'turnstile-secret-key',
  'GOOGLE_ENABLED' => 'true',
  'GOOGLE_CLIENT_ID' => 'google-client-id',
  'GOOGLE_CLIENT_SECRET' => 'google-client-secret',
  'GOOGLE_REDIRECT_URI' => 'https://rylvagreen.biz.id/auth/google/callback',
];
$setEnv($prodEnvVars);

$prodRobots = $seoController->robots(new Request('GET', '/robots.txt'));
$assert(str_contains($prodRobots->body, 'Allow: /')
  && str_contains($prodRobots->body, 'Allow: /api/catalog')
  && str_contains($prodRobots->body, 'Allow: /catalog/image')
  && str_contains($prodRobots->body, 'Allow: /index.php?route=%2Fapi%2Fcatalog')
  && str_contains($prodRobots->body, 'Allow: /index.php?route=%2Fcatalog%2Fimage')
  && str_contains($prodRobots->body, 'Sitemap: https://rylvagreen.biz.id/sitemap.xml')
  && str_contains($prodRobots->body, 'Disallow: /api/')
  && str_contains($prodRobots->body, 'Disallow: /staf/'),
  'robots.txt produksi mengizinkan katalog & foto produk untuk Googlebot sambil memblokir API privat dan area staf');

// Uji CLI generator berkas SEO fisik bin/cron/generate-seo-files.php (produksi -> tulis robots.txt + sitemap.xml)
$seoWebTemp = $fixture['directory'] . '/seo-web-prod';
mkdir($seoWebTemp, 0755, true);
$genOut = [];
$genCode = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/cron/generate-seo-files.php')
  . ' --web-root=' . escapeshellarg($seoWebTemp) . ' --env=', $genOut, $genCode);
$genReport = json_decode(implode("\n", $genOut), true);
$assert($genCode === 0 && is_array($genReport) && ($genReport['sitemapPublished'] ?? false) === true
  && is_file($seoWebTemp . '/robots.txt') && is_file($seoWebTemp . '/sitemap.xml')
  && str_contains((string) file_get_contents($seoWebTemp . '/robots.txt'), 'Allow: /api/catalog')
  && str_contains((string) file_get_contents($seoWebTemp . '/sitemap.xml'), 'monstera-deliciosa-seo'),
  'bin/cron/generate-seo-files.php menulis robots.txt & sitemap.xml fisik siap GSC pada produksi');

// Uji ulang generator pada mode staging -> robots.txt Disallow: / & sitemap.xml dihapus
$setEnv(['APP_ENV' => 'staging']);
$genStageOut = [];
$genStageCode = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/cron/generate-seo-files.php')
  . ' --web-root=' . escapeshellarg($seoWebTemp) . ' --env=', $genStageOut, $genStageCode);
clearstatcache(true, $seoWebTemp . '/sitemap.xml');
$assert($genStageCode === 0
  && trim((string) file_get_contents($seoWebTemp . '/robots.txt')) === "User-agent: *\nDisallow: /"
  && !is_file($seoWebTemp . '/sitemap.xml'),
  'bin/cron/generate-seo-files.php melindungi staging (Disallow: / & hapus sitemap.xml publik)');
$setEnv(['APP_ENV' => 'production']);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/cron/generate-seo-files.php')
  . ' --web-root=' . escapeshellarg($seoWebTemp) . ' --env=', $genOut2, $genCode2);
clearstatcache(true, $seoWebTemp . '/sitemap.xml');
$assert($genCode2 === 0 && is_file($seoWebTemp . '/sitemap.xml'), 'Regenerasi berkas SEO produksi berhasil');

$preflightProdOk = (new ProductionPreflightService($root, $db, $seoWebTemp))->evaluate('production');
$prodFails = array_values(array_filter($preflightProdOk['checks'], static fn (array $c): bool => $c['status'] === 'fail'));
$imageProcCheck = array_values(array_filter(
  $preflightProdOk['checks'],
  static fn (array $c): bool => ($c['id'] ?? '') === 'runtime.image_processor'
))[0] ?? null;
$assert(is_array($imageProcCheck) && ($imageProcCheck['status'] ?? '') === 'pass',
  'Preflight memverifikasi ketersediaan pemroses foto WebP melalui runtime.image_processor');
$preflightJson = json_encode($preflightProdOk, JSON_THROW_ON_ERROR);
$assert($preflightProdOk['passed'] === true, 'Gerbang preflight mode produksi lulus penuh: ' . json_encode($prodFails));
$assert(!str_contains($preflightJson, 'SecretSmtpPasswordNotToLeak') && !str_contains($preflightJson, $fixture['settings']['appKey']),
  'Laporan preflight tidak membocorkan kunci/rahasia apa pun');

// Uji CLI nyata bin/production-preflight.php
$envProdFile = $fixture['directory'] . '/prod-cli.env';
$envLines = [];
foreach ($prodEnvVars as $k => $v)
{
  $envLines[] = $k . '=' . $v;
}
file_put_contents($envProdFile, implode("\n", $envLines) . "\n");
$cliOut = [];
$cliCode = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/production-preflight.php')
  . ' --mode=production --env=' . escapeshellarg($envProdFile), $cliOut, $cliCode);
$cliReport = json_decode(implode("\n", $cliOut), true);
$assert($cliCode === 0 && is_array($cliReport) && ($cliReport['passed'] ?? false) === true,
  'CLI bin/production-preflight.php keluar dengan kode 0 dan passed=true');

// 5b. Uji mode transisi Midtrans Sandbox pada preflight produksi (--allow-sandbox-payment) & CheckoutController
$sandboxProdEnv = $prodEnvVars;
$sandboxProdEnv['PAYMENT_MODE'] = 'sandbox';
$sandboxProdEnv['RYLVA_MIDTRANS_SANDBOX'] = 'true';
$sandboxProdEnv['PAYMENT_MERCHANT_ID'] = 'G-TEST-SANDBOX';
$sandboxProdEnv['PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION'] = 'false';
$setEnv($sandboxProdEnv);
$assert(\RylvaGreen\Http\Controllers\Customer\CheckoutController::available() === false,
  'CheckoutController::available() tetap false di produksi+sandbox bila PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION tidak aktif');
$sandboxStrict = (new ProductionPreflightService($root, $db, $seoWebTemp))->evaluate('production');
$assert($sandboxStrict['passed'] === false,
  'Preflight produksi ketat tetap menolak Midtrans Sandbox bila --allow-sandbox-payment tidak diberikan');
$sandboxAllowed = (new ProductionPreflightService($root, $db, $seoWebTemp))->evaluate('production', ['allowSandboxPayment' => true]);
$sandboxPaymentCheck = array_values(array_filter(
  $sandboxAllowed['checks'],
  static fn (array $c): bool => ($c['id'] ?? '') === 'integration.payment'
))[0] ?? null;
$assert($sandboxAllowed['passed'] === true && ($sandboxPaymentCheck['status'] ?? '') === 'warn',
  'Preflight produksi dengan allowSandboxPayment=true lulus sambil memberi status warn pada integration.payment');

$setEnv(['PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION' => 'true']);
$assert(\RylvaGreen\Http\Controllers\Customer\CheckoutController::available() === true
  && \RylvaGreen\Http\Controllers\Customer\CheckoutController::paymentGateway()?->mode() === 'sandbox',
  'CheckoutController::available() & paymentGateway() aktif dalam mode Midtrans Sandbox transisi saat PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION=true');
$sandboxEnvFlagReport = (new ProductionPreflightService($root, $db, $seoWebTemp))->evaluate('production');
$assert($sandboxEnvFlagReport['passed'] === true,
  'Preflight produksi otomatis mengenali PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION=true');
$setEnv(['PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION' => 'false']);

$envSandboxFile = $fixture['directory'] . '/prod-sandbox-cli.env';
$sandboxLines = [];
foreach ($sandboxProdEnv as $k => $v)
{
  $sandboxLines[] = $k . '=' . $v;
}
file_put_contents($envSandboxFile, implode("\n", $sandboxLines) . "\n");
$sbCliOut = [];
$sbCliCode = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/production-preflight.php')
  . ' --mode=production --allow-sandbox-payment --env=' . escapeshellarg($envSandboxFile), $sbCliOut, $sbCliCode);
$sbCliReport = json_decode(implode("\n", $sbCliOut), true);
$assert($sbCliCode === 0 && is_array($sbCliReport) && ($sbCliReport['passed'] ?? false) === true,
  'CLI bin/production-preflight.php --mode=production --allow-sandbox-payment lulus dengan kode 0');

// 5c. Uji mismatch POLICY_VERSION pada preflight
$setEnv(['POLICY_VERSION' => '2020-01-01']);
$policyMismatch = (new ProductionPreflightService($root, $db, $seoWebTemp))->evaluate('production', ['allowSandboxPayment' => true]);
$policyCheck = array_values(array_filter(
  $policyMismatch['checks'],
  static fn (array $c): bool => ($c['id'] ?? '') === 'security.policy_release'
))[0] ?? null;
$assert($policyMismatch['passed'] === false && ($policyCheck['status'] ?? '') === 'fail',
  'Preflight mendeteksi ketidaksesuaian POLICY_VERSION dengan sidik jari dokumen hukum');
$setEnv($prodEnvVars);

echo json_encode([
  'passed' => true,
  'checksCount' => count($checks),
  'auditChainValid' => $auditCheck['valid'],
  'preflightProductionSummary' => $preflightProdOk['summary'],
], JSON_THROW_ON_ERROR) . PHP_EOL;
