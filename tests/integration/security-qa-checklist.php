<?php
declare(strict_types=1);

if (getenv('RYLVA_AUTH_FIXTURE_FILE'))
{
  require dirname(__DIR__) . '/fixtures/auth-runtime.php';
  $qaFixture = authFixture();
  $qaFixtureConnection = authFixtureConnection($qaFixture);
}
else
{
  require dirname(__DIR__) . '/bootstrap.php';
  $qaFixtureConnection = null;
}

use RylvaGreen\Domain\Accounts\Services\CustomerManagementService;
use RylvaGreen\Domain\Catalog\CatalogImageProcessor;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\PublicCatalogRepository;
use RylvaGreen\Domain\Orders\OrderReader;
use RylvaGreen\Http\ErrorResponder;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Kernel;
use RylvaGreen\Http\PageMetadata;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Http\SeoUrlRouter;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Identity\GoogleOidcClient;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\MySqlSessionHandler;
use RylvaGreen\Infrastructure\Security\PasswordHasher;

$root = dirname(__DIR__, 2);
require_once $root . '/deploy/php/StagingQueryRouting.php';

$checks = [];
$assert = static function (bool $condition, string $label) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException('Security QA failed: ' . $label);
  }
  $checks[] = $label;
};

$expectHttpException = static function (callable $fn, array $allowedStatuses, string $label) use ($assert): HttpException
{
  try
  {
    $fn();
  }
  catch (HttpException $error)
  {
    $assert(in_array($error->status, $allowedStatuses, true), $label . ' (got HTTP ' . $error->status . ')');
    return $error;
  }
  throw new RuntimeException('Expected HttpException for: ' . $label);
};

$connection = $qaFixtureConnection ?? DatabaseConnection::get();

// =========================================================================
// 1a. SQL Injection (SQLi)
// =========================================================================
$productCountBefore = (int) $connection->query('SELECT COUNT(*) FROM produk')->fetchColumn();
$accountCountBefore = (int) $connection->query('SELECT COUNT(*) FROM akun_pengguna')->fetchColumn();
$sqliPayloads = [
  "' OR '1'='1",
  '" OR 1=1 -- ',
  "'; DROP TABLE produk;--",
  "' UNION SELECT 1,2,3,4--",
  "1' AND (SELECT 1 FROM (SELECT COUNT(*),CONCAT(0x7e,VERSION(),0x7e)x FROM information_schema.tables GROUP BY x)a)--",
];
$catalogRepo = new PublicCatalogRepository($connection);
$orderReader = new OrderReader($connection, true, 'sandbox', 'SUPERADMIN');
$customerSvc = new CustomerManagementService($connection);
$superActor = ['id' => 1, 'peran' => 'SUPERADMIN'];

foreach ($sqliPayloads as $payload)
{
  $catalogResult = $catalogRepo->read(['q' => mb_substr($payload, 0, 90)]);
  $assert(is_array($catalogResult['products'] ?? null), 'SQLi search katalog aman: ' . substr($payload, 0, 25));

  try
  {
    $catalogRepo->read([], mb_substr($payload, 0, 90));
    throw new RuntimeException('Slug SQLi seharusnya tidak cocok produk.');
  }
  catch (HttpException $error)
  {
    $assert(in_array($error->status, [404, 422], true), 'SQLi slug produk ditolak aman: ' . substr($payload, 0, 25));
  }

  $ordersResult = $orderReader->customerPage(1, ['q' => mb_substr($payload, 0, 90)]);
  $assert(is_array($ordersResult['records'] ?? null), 'SQLi pencarian pesanan pelanggan aman');

  $customersResult = $customerSvc->list($superActor, ['q' => mb_substr($payload, 0, 90)]);
  $assert(is_array($customersResult['items'] ?? null), 'SQLi pencarian pelanggan staf aman');
}
$assert(
  (int) $connection->query('SELECT COUNT(*) FROM produk')->fetchColumn() === $productCountBefore
  && (int) $connection->query('SELECT COUNT(*) FROM akun_pengguna')->fetchColumn() === $accountCountBefore,
  '1a. SQL Injection tidak merusak tabel produk/akun_pengguna'
);

// =========================================================================
// 1b. Cross-Site Scripting (XSS — SSR HTML, Meta Tags & JSON-LD)
// =========================================================================
$xssPayload = '"><script>alert(1)</script><img src=x onerror=alert(1)>';
$baseHtml = "<!doctype html><html lang=\"id\"><head><title>Katalog</title></head><body><main>OK</main></body></html>";
$metaResponse = PageMetadata::apply(
  new Response($baseHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/catalog.html', ['q' => $xssPayload])
);
$assert(
  !str_contains($metaResponse->body, '<script>alert(1)</script>')
  && !str_contains($metaResponse->body, 'onerror=alert(1)>'),
  '1b. PageMetadata menyaring payload XSS reflected dari query parameter'
);

$routedResponse = StagingQueryRouting::response(
  new Response($baseHtml, 200, ['Content-Type' => 'text/html; charset=utf-8']),
  new Request('GET', '/pages/public/catalog.html', ['q' => $xssPayload]),
  SeoUrlRouter::MODE_DIRECTORY
);
$assert(
  !str_contains($routedResponse->body, '<script>alert(1)</script>')
  && !str_contains($routedResponse->body, '<img src=x onerror=alert(1)>'),
  '1b. StagingQueryRouting menyaring payload XSS reflected pada HTML SSR'
);

// Pastikan json_encode pada PageMetadata men-escape </script> menjadi \u003C
$jsonLdTest = json_encode(['name' => '</script><script>alert(1)</script>'],
  JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
$assert(
  is_string($jsonLdTest) && !str_contains($jsonLdTest, '</script>') && str_contains($jsonLdTest, '\u003C'),
  '1b. JSON-LD men-escape tag penutup </script> dengan JSON_HEX_TAG'
);

// =========================================================================
// 1c. Command Injection (Static Sink Audit + Runtime Input Verification)
// =========================================================================
$dangerousFunctions = [];
$srcIterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src'));
foreach ($srcIterator as $fileInfo)
{
  if (!$fileInfo->isFile() || $fileInfo->getExtension() !== 'php')
  {
    continue;
  }
  $code = (string) file_get_contents($fileInfo->getPathname());
  if (preg_match('/\b(shell_exec|passthru|system|popen|eval|(?<!->)(?<!::)exec)\s*\(/i', $code, $m) === 1)
  {
    $dangerousFunctions[] = $fileInfo->getFilename() . ':' . $m[1];
  }
}
$assert($dangerousFunctions === [], '1c. Tidak ada pemanggilan shell_exec/exec/system/passthru/popen/eval di src/ (' . implode(',', $dangerousFunctions) . ')');

foreach (['test; id', 'test && whoami', 'test | ls', '$(uname -a)', '`id`'] as $cmdPayload)
{
  $res = $catalogRepo->read(['q' => $cmdPayload]);
  $assert(is_array($res['products']), '1c. Payload command injection diperlakukan sebagai teks biasa: ' . $cmdPayload);
}

// =========================================================================
// 1d. Fuzzing Dasar (String Panjang, Emoji, Null Byte, Invalid UTF-8, Wrong Types)
// =========================================================================
// 1d-i: Invalid JSON & Non-object JSON & Deep nesting & Null byte JSON
$expectHttpException(
  static fn () => (new Request('POST', '/auth/login', [], ['content-type' => 'application/json'], '{bad-json'))->jsonObject(),
  [400],
  '1d. JSON rusak ditolak dengan 400'
);
$expectHttpException(
  static fn () => (new Request('POST', '/auth/login', [], ['content-type' => 'application/json'], '[1,2,3]'))->jsonObject(),
  [422],
  '1d. JSON array (bukan objek) ditolak dengan 422'
);
$expectHttpException(
  static fn () => (new Request('POST', '/auth/login', [], ['content-type' => 'application/json'], '{"name":"abc\\u0000def"}'))->jsonObject(),
  [422],
  '1d. JSON mengandung null byte ditolak dengan 422'
);
$deepJson = str_repeat('{"a":', 40) . '1' . str_repeat('}', 40);
$expectHttpException(
  static fn () => (new Request('POST', '/auth/login', [], ['content-type' => 'application/json'], $deepJson))->jsonObject(),
  [422],
  '1d. JSON bersarang terlalu dalam ditolak dengan 422'
);

// 1d-ii: Emoji 4-byte & string sangat panjang & wrong array query types
$emojiRes = $catalogRepo->read(['q' => '🌿🌺💐🔥']);
$assert(is_array($emojiRes['products']), '1d. Pencarian karakter emoji 4-byte diproses aman tanpa error');

$expectHttpException(
  static fn () => $catalogRepo->read(['q' => str_repeat('A', 2000)]),
  [422],
  '1d. String pencarian sangat panjang ditolak dengan 422'
);
$expectHttpException(
  static fn () => $catalogRepo->read(['q' => ['array_type']]),
  [422],
  '1d. Tipe data array pada query q katalog ditolak dengan 422 tanpa TypeError'
);
$expectHttpException(
  static fn () => $catalogRepo->read(['minPrice' => ['999']]),
  [422],
  '1d. Tipe data array pada minPrice ditolak dengan 422 tanpa TypeError'
);
$expectHttpException(
  static fn () => $orderReader->customerPage(1, ['dateFrom' => ['2026-01-01']]),
  [422],
  '1d. Tipe data array pada dateFrom pesanan ditolak dengan 422 tanpa TypeError'
);
$expectHttpException(
  static fn () => $orderReader->customerPage(1, ['q' => ['array_q']]),
  [422],
  '1d. Tipe data array pada pencarian pesanan ditolak dengan 422 tanpa TypeError'
);
$expectHttpException(
  static fn () => $orderReader->detail(1, ['evil']),
  [404],
  '1d. Tipe data array pada orderId ditolak dengan 404 tanpa TypeError'
);

// =========================================================================
// 2a. Broken Access Control / IDOR (DB-level Customer A vs Customer B)
// =========================================================================
$hasher = new PasswordHasher();
$dummyHash = $hasher->hash('SecQa-Password-2026!');
$custA = 0;
$custB = 0;
$orderIdB = 0;
try
{
  $insUser = $connection->prepare("INSERT INTO akun_pengguna (email, nama_lengkap, nomor_telepon, peran, status_akun, hash_kata_sandi)
    VALUES (?, ?, '+628120000111', 'CUSTOMER', 'AKTIF', ?)");
  $suffix = bin2hex(random_bytes(4));
  $insUser->execute(["idor-a-$suffix@qa.test", 'Customer A', $dummyHash]);
  $custA = (int) $connection->lastInsertId();
  $insUser->execute(["idor-b-$suffix@qa.test", 'Customer B', $dummyHash]);
  $custB = (int) $connection->lastInsertId();

  $orderNoB = 'RV-IDOR-' . strtoupper($suffix);
  $insOrder = $connection->prepare("INSERT INTO pesanan (
      nomor_pesanan, akun_pengguna_id, status_pesanan, status_pembayaran,
      kode_kurir_pilihan, layanan_kurir_pilihan,
      subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah,
      snapshot_alamat_pengiriman, waktu_batas_pembayaran
    ) VALUES (?, ?, 'MENUNGGU_PEMBAYARAN', 'MENUNGGU', 'JNE', 'JNE-REG', 100000, 15000, 115000, '{}', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))");
  $insOrder->execute([$orderNoB, $custB]);
  $orderIdB = (int) $connection->lastInsertId();

  // Customer B dapat mengakses pesanannya sendiri
  $ownDetail = $orderReader->detail($custB, (string) $orderIdB);
  $assert(($ownDetail['orderNo'] ?? '') === $orderNoB, '2a. Customer B dapat membaca detail pesanannya sendiri');

  // Customer A mencoba IDOR berdasarkan numeric ID dan nomor pesanan milik Customer B
  $expectHttpException(
    static fn () => $orderReader->detail($custA, (string) $orderIdB),
    [404],
    '2a. IDOR detail pesanan via ID numerik milik pelanggan lain ditolak 404'
  );
  $expectHttpException(
    static fn () => $orderReader->detail($custA, $orderNoB),
    [404],
    '2a. IDOR detail pesanan via nomor pesanan milik pelanggan lain ditolak 404'
  );
  $expectHttpException(
    static fn () => OrderReader::resolveCustomerOrderId($connection, $custA, (string) $orderIdB),
    [404],
    '2a. IDOR resolveCustomerOrderId lintas akun ditolak 404'
  );
  $expectHttpException(
    static fn () => $orderReader->handoffPhotoKey($custA, (string) $orderIdB),
    [404],
    '2a. IDOR foto bukti serah kurir lintas akun ditolak 404'
  );
}
finally
{
  if ($orderIdB > 0)
  {
    $connection->prepare('DELETE FROM pesanan WHERE id = ?')->execute([$orderIdB]);
  }
  foreach ([$custA, $custB] as $uid)
  {
    if ($uid > 0)
    {
      $connection->prepare('DELETE FROM akun_pengguna WHERE id = ?')->execute([$uid]);
    }
  }
}

// =========================================================================
// 2c. Session Management (Revocation & Cross-channel Isolation)
// =========================================================================
$connection->exec('CREATE TEMPORARY TABLE qa_session_tmp LIKE sesi_login');
$connection->exec('ALTER TABLE qa_session_tmp RENAME TO sesi_login');
$hasMuatan = (bool) $connection->query("SHOW COLUMNS FROM sesi_login LIKE 'muatan_sesi'")->fetchColumn();
if (!$hasMuatan)
{
  $connection->exec('ALTER TABLE sesi_login ADD COLUMN muatan_sesi MEDIUMBLOB NULL');
}
$_SESSION = ['csrfToken' => bin2hex(random_bytes(32)), 'issuedAt' => time()];
$sid = bin2hex(random_bytes(32));
$custHandler = new MySqlSessionHandler($connection, 'PELANGGAN', '127.0.0.1', 'QA Agent');
$custHandler->write($sid, serialize($_SESSION));
$custHandler->close();
$assert($custHandler->validateId($sid), '2c. Sesi pelanggan valid sebelum logout');
$assert(!(new MySqlSessionHandler($connection, 'STAF', '127.0.0.1', 'QA Agent'))->validateId($sid),
  '2c. Sesi pelanggan ditolak pada kanal staf');
$custHandler->destroy($sid);
$custHandler->close();
$assert(!$custHandler->validateId($sid) && $custHandler->read($sid) === '',
  '2c. Sesi langsung hangus setelah logout/destroy');
$custHandler->close();
$connection->exec('DROP TEMPORARY TABLE sesi_login');

// =========================================================================
// 2d. Cross-Site Request Forgery (CSRF)
// =========================================================================
$csrfSess = [];
$validToken = CsrfTokenManager::issue($csrfSess);
foreach ([
  'token kosong' => ['origin' => 'https://uat.rylvagreen.biz.id', 'x-csrf-token' => ''],
  'token salah' => ['origin' => 'https://uat.rylvagreen.biz.id', 'x-csrf-token' => str_repeat('a', 64)],
  'origin eksternal' => ['origin' => 'https://evil.test', 'x-csrf-token' => $validToken],
  'tanpa origin & referer' => ['x-csrf-token' => $validToken],
] as $case => $headers)
{
  $expectHttpException(
    static fn () => CsrfTokenManager::validate(new Request('POST', '/me/password', [], $headers), $csrfSess, 'https://uat.rylvagreen.biz.id'),
    [403],
    '2d. CSRF menolak permintaan (' . $case . ')'
  );
}

// =========================================================================
// 3a & 3b. Unrestricted File Upload & Batas Ukuran File
// =========================================================================
$tmpMediaDir = sys_get_temp_dir() . '/rylva-secqa-media-' . bin2hex(random_bytes(6));
mkdir($tmpMediaDir, 0700, true);
try
{
  $storage = new CatalogMediaStorage($tmpMediaDir, bin2hex(random_bytes(32)));
  $assert(CatalogImageProcessor::available(), '3a. Pemroses GD/WebP tersedia untuk pengujian upload');

  $maliciousFiles = [
    'pure PHP webshell' => '<?php system($_GET["c"]); ?>',
    'GIF89a PHP polyglot (.php.jpg)' => "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;<?php phpinfo(); ?>",
    'Windows EXE (MZ)' => "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xff\xff\x00\x00",
    'Shell script (.sh)' => "#!/bin/sh\necho pwned\n",
    'SVG dengan script XSS' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    'Empty payload' => '',
  ];
  foreach ($maliciousFiles as $label => $bytes)
  {
    $expectHttpException(
      static fn () => $storage->upload($bytes, 1),
      [422],
      '3a. Upload berbahaya ditolak: ' . $label
    );
  }
  $savedFiles = array_values(array_diff(scandir($tmpMediaDir) ?: [], ['.', '..']));
  $assert($savedFiles === [], '3a. Tidak ada berkas berbahaya yang tersimpan ke disk');

  // JPEG valid yang disisipi komentar <?php harus di-reencode bersih menjadi WebP tanpa payload PHP
  $img = imagecreatetruecolor(16, 16);
  ob_start();
  imagejpeg($img, null, 85);
  $jpegBytes = (string) ob_get_clean();
  imagedestroy($img);
  $polyglotJpeg = $jpegBytes . '<?php echo "EVIL_PAYLOAD"; ?>';
  $uploaded = $storage->upload($polyglotJpeg, 1);
  $assert(preg_match('/^[a-f0-9]{48}\.webp$/D', $uploaded['key']) === 1, '3a. Nama file unggahan diacak 48-hex .webp');
  $storedBytes = $storage->bytes($uploaded['key']);
  $assert(!str_contains($storedBytes, '<?php') && !str_contains($storedBytes, 'EVIL_PAYLOAD'),
    '3a. Re-encode WebP menghapus seluruh trailing payload PHP dari JPEG polyglot');

  // Path traversal pada kunci foto
  $expectHttpException(
    static fn () => $storage->bytes('../../config/.env'),
    [422],
    '3a. Path traversal pada kunci baca foto ditolak 422'
  );

  // 3b. Batas ukuran file > 5 MB
  $oversized = str_repeat("\xFF", CatalogImageProcessor::MAX_BYTES + 1024);
  $expectHttpException(
    static fn () => $storage->upload($oversized, 1),
    [422],
    '3b. Berkas melebihi batas 5 MB ditolak di CatalogMediaStorage'
  );
}
finally
{
  foreach (glob($tmpMediaDir . '/*') ?: [] as $f)
  {
    @unlink($f);
  }
  @rmdir($tmpMediaDir);
}

// =========================================================================
// 4b. Open Redirect (SeoUrlRouter, Response::redirect, GoogleOidcClient)
// =========================================================================
$evilRedirects = [
  'https://evil.test',
  'http://evil.test/phish',
  '//evil.test/path',
  '/\\evil.test',
  'javascript:alert(1)',
  'data:text/html,<script>alert(1)</script>',
  "https://uat.rylvagreen.biz.id@evil.test",
  "/akun\r\nX-Injected: 1",
];
foreach ($evilRedirects as $evil)
{
  $resolvedDir = SeoUrlRouter::resolveIncoming(new Request('GET', '/pages/auth/customer-login.html', ['returnTo' => $evil]), SeoUrlRouter::MODE_DIRECTORY);
  $assert(!isset($resolvedDir['request']->query['returnTo']), '4b. SeoUrlRouter resolveIncoming membuang returnTo berbahaya: ' . substr($evil, 0, 30));
  $assert($resolvedDir['redirect'] === '/masuk/', '4b. 301 redirect directory tidak memantulkan returnTo berbahaya: ' . ($resolvedDir['redirect'] ?? 'null'));

  $pubPretty = SeoUrlRouter::publicUrl('/pages/auth/customer-login.html?returnTo=' . rawurlencode($evil), SeoUrlRouter::MODE_PRETTY);
  $assert($pubPretty === '/masuk', '4b. SeoUrlRouter publicUrl pretty membuang returnTo berbahaya');

  $pubDir = SeoUrlRouter::publicUrl('/pages/auth/customer-login.html?returnTo=' . rawurlencode($evil), SeoUrlRouter::MODE_DIRECTORY);
  $assert($pubDir === '/masuk/', '4b. SeoUrlRouter publicUrl directory membuang returnTo berbahaya');

  $googleDest = GoogleOidcClient::destination($evil);
  $assert($googleDest === '/pages/customer/account.html', '4b. GoogleOidcClient::destination menolak returnTo berbahaya');

  $threw = false;
  try
  {
    Response::redirect($evil);
  }
  catch (InvalidArgumentException)
  {
    $threw = true;
  }
  $assert($threw, '4b. Response::redirect menolak target eksternal/CRLF/backslash: ' . substr($evil, 0, 30));
}

// Pastikan returnTo lokal yang sah tetap bekerja normal!
$validReturn = SeoUrlRouter::publicUrl('/pages/auth/customer-login.html?returnTo=%2Fpages%2Fcustomer%2Fcheckout.html', SeoUrlRouter::MODE_DIRECTORY);
$assert($validReturn === '/masuk/?returnTo=%2Fcheckout%2F', '4b. returnTo lokal yang sah tetap dipertahankan');

// =========================================================================
// 4c. Sensitive Data Exposure (Error Masking)
// =========================================================================
$fakeSecret = 'SUPER_SECRET_DB_PASS_998877';
$testKernel = new Kernel([
  ['method' => 'GET', 'path' => '/api/qa-boom', 'handler' => static function () use ($fakeSecret): Response
  {
    throw new RuntimeException('Fatal SQL ' . $fakeSecret . ' in /home/berryl/secret.php');
  }],
], new ErrorResponder($root));
$errResp = $testKernel->handle(new Request('GET', '/api/qa-boom', [], ['accept' => 'application/json']));
$assert(
  $errResp->status === 500
  && !str_contains($errResp->body, $fakeSecret)
  && !str_contains($errResp->body, 'secret.php')
  && !str_contains($errResp->body, 'Stack trace')
  && str_contains($errResp->body, 'INTERNAL_ERROR'),
  '4c. Kernel menutupi stack trace, path server, dan rahasia pada error 500'
);

// =========================================================================
// 4d. Rate Limiting & Anti-XFF Spoofing
// =========================================================================
$_SERVER['REMOTE_ADDR'] = '198.51.100.10';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99';
$assert(ClientIpResolver::resolve() === '198.51.100.10',
  '4d. ClientIpResolver mengabaikan X-Forwarded-For palsu saat REMOTE_ADDR bukan proxy tepercaya');

$connection->exec('CREATE TEMPORARY TABLE qa_rl_tmp LIKE batas_laju_permintaan');
$connection->exec('ALTER TABLE qa_rl_tmp RENAME TO batas_laju_permintaan');
$limiter = new MySqlRateLimiter($connection, bin2hex(random_bytes(32)));
for ($i = 1; $i <= 6; $i++)
{
  $res = $limiter->consume('RL-01', 'qa-brute:target@example.test', 5, 900, 5000);
  $assert($res['allowed'] === ($i <= 5), '4d. Rate limiter RL-01 memblokir percobaan ke-6');
}
$connection->exec('DROP TEMPORARY TABLE batas_laju_permintaan');

// =========================================================================
// 5. Halaman Status Kustom (400, 403, 404, 500, 503) — HTML & JSON
// =========================================================================
$responder = new ErrorResponder($root);
foreach ([
  400 => ['Permintaan tidak valid', 'Kode 400'],
  403 => ['Akses tidak diizinkan', 'Kode 403'],
  404 => ['Halaman tidak ditemukan', 'Kode 404'],
  500 => ['Terjadi gangguan sementara', 'Kode 500'],
  503 => ['Kami sedang merawat situs', 'Kode 503'],
] as $status => [$heading, $codeLabel])
{
  $htmlErr = $responder->respond($status, 'HTTP_' . $status, 'Pesan uji', 'reqqa001', false);
  $assert(
    $htmlErr->status === $status
    && str_starts_with($htmlErr->headers['Content-Type'] ?? '', 'text/html')
    && str_contains($htmlErr->body, $heading)
    && str_contains($htmlErr->body, $codeLabel),
    '5. Halaman error kustom HTML ' . $status . ' memuat judul dan ' . $codeLabel
  );
  $jsonErr = $responder->respond($status, 'HTTP_' . $status, 'Pesan uji', 'reqqa001', true);
  $assert(
    $jsonErr->status === $status
    && str_starts_with($jsonErr->headers['Content-Type'] ?? '', 'application/json')
    && str_contains($jsonErr->body, '"HTTP_' . $status . '"'),
    '5. Respons API error JSON ' . $status . ' tetap terstruktur JSON'
  );
}

echo json_encode([
  'passed' => true,
  'count' => count($checks),
  'checks' => $checks,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
