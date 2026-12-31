<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\System;

use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Catalog\CatalogImageProcessor;
use RylvaGreen\Http\SeoUrlRouter;
use RylvaGreen\Infrastructure\Mail\SmtpConfiguration;
use RylvaGreen\Infrastructure\Security\PolicyRelease;
use Throwable;

/**
 * Gerbang pemeriksaan kesiapan produksi & staging (baca-saja, tanpa membocorkan rahasia/kredensial/PII).
 */
final class ProductionPreflightService
{
  private const REQUIRED_EXTENSIONS = ['pdo', 'pdo_mysql', 'json', 'mbstring', 'openssl', 'curl'];

  private const REQUIRED_TABLES = [
    'akun_pengguna',
    'sesi_login',
    'batas_laju_permintaan',
    'log_audit',
    'produk',
    'varian_produk',
    'pesanan',
    'percobaan_pembayaran_pesanan',
    'pengembalian_dana',
    'reservasi_stok_pesanan',
    'antrean_keluar',
    'notifikasi',
    'persetujuan_operasi_sensitif',
    'profil_bahan_produksi',
    'batch_bahan_produksi',
    'profil_resep_buket',
    'produksi_buket_pesanan',
    'tanggal_tutup',
    'perangkat_pelanggan_diingat',
    'kapasitas_slot_tanggal',
    'catatan_pelanggan',
    'promo_kartu_beranda',
  ];

  private const REQUIRED_CRON_SCRIPTS = [
    'bin/cron/business-notifications.php',
    'bin/cron/poll-midtrans-payments.php',
    'bin/cron/auto-complete-orders.php',
    'bin/cron/audit-chain-verify.php',
    'bin/cron/expire-orders.php',
    'bin/cron/expire-stock-reservations.php',
    'bin/cron/purge-rate-limits.php',
    'bin/cron/cleanup-unverified-accounts.php',
    'bin/cron/payment-reminder.php',
    'bin/cron/ph-timeout.php',
    'bin/cron/refund-retry.php',
    'bin/cron/generate-seo-files.php',
  ];

  public function __construct(
    private readonly string $projectRoot,
    private readonly ?PDO $connection = null,
    private readonly ?string $webRoot = null
  )
  {
  }

  public function evaluate(string $targetMode = 'production', array $options = []): array
  {
    $mode = strtolower(trim($targetMode)) === 'staging' ? 'staging' : 'production';
    $allowSandboxPayment = (bool) ($options['allowSandboxPayment'] ?? false)
      || AppConfig::boolean('PAYMENT_ALLOW_SANDBOX_IN_PRODUCTION');
    $checks = [];

    $add = static function (string $id, string $category, string $status, string $message) use (&$checks): void
    {
      $checks[] = [
        'id' => $id,
        'category' => $category,
        'status' => $status,
        'message' => $message,
      ];
    };

    $this->checkRuntime($add);
    $this->checkEnvironmentConfig($mode, $add);
    $this->checkPolicyRelease($mode, $add);
    $this->checkIntegrations($mode, $allowSandboxPayment, $add);
    $this->checkStorageAndWebRoot($mode, $add);
    $this->checkCronScripts($add);
    $this->checkDatabaseAndAudit($mode, $add);

    $counts = ['pass' => 0, 'warn' => 0, 'fail' => 0];
    foreach ($checks as $check)
    {
      if (isset($counts[$check['status']]))
      {
        $counts[$check['status']]++;
      }
    }

    return [
      'checkedAt' => gmdate(DATE_ATOM),
      'mode' => $mode,
      'passed' => $counts['fail'] === 0,
      'summary' => $counts,
      'checks' => $checks,
    ];
  }

  private function checkRuntime(callable $add): void
  {
    $phpOk = version_compare(PHP_VERSION, '8.2.0', '>=');
    $add(
      'runtime.php_version',
      'runtime',
      $phpOk ? 'pass' : 'fail',
      $phpOk ? 'Versi PHP ' . PHP_VERSION . ' memenuhi syarat minimal 8.2.' : 'Versi PHP ' . PHP_VERSION . ' di bawah syarat minimal 8.2.'
    );

    $missing = [];
    foreach (self::REQUIRED_EXTENSIONS as $ext)
    {
      if (!extension_loaded($ext))
      {
        $missing[] = $ext;
      }
    }
    $add(
      'runtime.php_extensions',
      'runtime',
      $missing === [] ? 'pass' : 'fail',
      $missing === []
        ? 'Seluruh ekstensi PHP wajib tersedia (' . implode(', ', self::REQUIRED_EXTENSIONS) . ').'
        : 'Ekstensi PHP wajib belum aktif: ' . implode(', ', $missing) . '.'
    );

    if (CatalogImageProcessor::hasGd())
    {
      $add('runtime.image_processor', 'runtime', 'pass', 'Pemroses foto GD + WebP aktif langsung pada runtime PHP.');
    }
    elseif (CatalogImageProcessor::available())
    {
      $add('runtime.image_processor', 'runtime', 'pass', 'Pemroses foto WebP aktif melalui pembantu CLI terisolasi (CatalogImageProcessor).');
    }
    else
    {
      $add('runtime.image_processor', 'runtime', 'fail', 'Pemroses foto GD + WebP tidak tersedia pada runtime PHP maupun pembantu CLI.');
    }
  }

  private function checkEnvironmentConfig(string $mode, callable $add): void
  {
    $appEnv = strtolower((string) AppConfig::get('APP_ENV', 'development'));
    $appDebug = AppConfig::boolean('APP_DEBUG');
    $backendEnabled = AppConfig::boolean('BACKEND_ENABLED');
    $baseUrl = trim((string) AppConfig::get('APP_BASE_URL', ''));
    $baseParts = parse_url($baseUrl);

    if ($mode === 'production')
    {
      $add(
        'config.app_env',
        'config',
        $appEnv === 'production' ? 'pass' : 'fail',
        $appEnv === 'production'
          ? 'APP_ENV terkonfigurasi sebagai production.'
          : 'APP_ENV saat ini "' . $appEnv . '", harus "production" sebelum cutover produksi.'
      );
      $add(
        'config.app_debug',
        'config',
        !$appDebug ? 'pass' : 'fail',
        !$appDebug ? 'APP_DEBUG nonaktif (aman).' : 'APP_DEBUG harus false pada lingkungan produksi.'
      );
    }
    else
    {
      $add(
        'config.app_env',
        'config',
        in_array($appEnv, ['staging', 'testing', 'development'], true) ? 'pass' : 'warn',
        'APP_ENV aktif: ' . $appEnv . '.'
      );
      $add(
        'config.app_debug',
        'config',
        !$appDebug ? 'pass' : 'warn',
        !$appDebug ? 'APP_DEBUG nonaktif.' : 'APP_DEBUG aktif pada staging; disarankan false.'
      );
    }

    $add(
      'config.backend_enabled',
      'config',
      $backendEnabled ? 'pass' : 'fail',
      $backendEnabled ? 'BACKEND_ENABLED aktif.' : 'BACKEND_ENABLED harus true.'
    );

    $httpsBase = is_array($baseParts) && ($baseParts['scheme'] ?? '') === 'https' && !empty($baseParts['host']);
    $host = strtolower((string) ($baseParts['host'] ?? ''));
    $isStagingHost = str_starts_with($host, 'uat.') || $host === 'localhost' || $host === '127.0.0.1';
    if ($mode === 'production')
    {
      $ok = $httpsBase && !$isStagingHost;
      $add(
        'config.base_url',
        'config',
        $ok ? 'pass' : 'fail',
        $ok ? 'APP_BASE_URL memakai HTTPS domain produksi.' : 'APP_BASE_URL harus memakai HTTPS domain produksi yang sah.'
      );
    }
    else
    {
      $add(
        'config.base_url',
        'config',
        $httpsBase ? 'pass' : 'warn',
        $httpsBase ? 'APP_BASE_URL memakai HTTPS.' : 'APP_BASE_URL belum memakai HTTPS.'
      );
    }

    $appKeyLen = strlen(trim((string) AppConfig::get('APP_KEY', '')));
    $sessionSecretLen = strlen(trim((string) AppConfig::get('SESSION_SECRET', '')));
    $keysOk = $appKeyLen >= 32 && $sessionSecretLen >= 32;
    $add(
      'config.crypto_keys',
      'security',
      $keysOk ? 'pass' : 'fail',
      $keysOk ? 'APP_KEY dan SESSION_SECRET memenuhi panjang minimal 32 karakter.' : 'APP_KEY atau SESSION_SECRET belum terisi minimal 32 karakter.'
    );

    $rateLimit = AppConfig::boolean('RATE_LIMIT_ENABLED', true);
    $add(
      'config.rate_limit',
      'security',
      $rateLimit ? 'pass' : ($mode === 'production' ? 'fail' : 'warn'),
      $rateLimit ? 'Rate limiter aktif.' : 'RATE_LIMIT_ENABLED dinonaktifkan secara eksplisit.'
    );

    $rewriteMode = SeoUrlRouter::configuredMode();
    $cleanRewrite = in_array($rewriteMode, [SeoUrlRouter::MODE_PRETTY, SeoUrlRouter::MODE_DIRECTORY], true);
    $add(
      'config.url_rewrite_mode',
      'seo',
      $cleanRewrite ? 'pass' : ($mode === 'production' ? 'warn' : 'pass'),
      'URL_REWRITE_MODE aktif: ' . $rewriteMode . ($cleanRewrite
        ? ' (URL ramah SEO aktif).'
        : ' (disarankan mengaktifkan URL_REWRITE_MODE=pretty atau directory).')
    );
  }

  private function checkPolicyRelease(string $mode, callable $add): void
  {
    $configured = trim((string) AppConfig::get('POLICY_VERSION', ''));
    $active = PolicyRelease::activeVersion($this->projectRoot, $configured);
    if ($active !== '')
    {
      $add(
        'security.policy_release',
        'security',
        'pass',
        'Versi kebijakan publik terverifikasi SHA-256 aktif (' . $active . ').'
      );
      return;
    }

    if ($configured === '')
    {
      $add(
        'security.policy_release',
        'security',
        $mode === 'production' ? 'warn' : 'warn',
        'POLICY_VERSION belum diisi pada .env; registrasi pelanggan memerlukan POLICY_VERSION yang cocok dengan config/policy-release.php.'
      );
      return;
    }

    $add(
      'security.policy_release',
      'security',
      'fail',
      'POLICY_VERSION (' . $configured . ') tidak cocok dengan manifest/dokumen Kebijakan Privasi & Syarat Ketentuan.'
    );
  }

  private function checkIntegrations(string $mode, bool $allowSandboxPayment, callable $add): void
  {
    $smtpOk = SmtpConfiguration::transport() !== null;
    $add(
      'integration.smtp',
      'integration',
      $smtpOk ? 'pass' : ($mode === 'production' ? 'fail' : 'warn'),
      $smtpOk ? 'Konfigurasi SMTP email transaksional lengkap.' : 'Konfigurasi SMTP belum lengkap.'
    );

    $payEnabled = AppConfig::boolean('PAYMENT_ENABLED');
    $payMode = strtolower((string) AppConfig::get('PAYMENT_MODE', 'sandbox'));
    $sandboxFlag = AppConfig::boolean('RYLVA_MIDTRANS_SANDBOX');
    $payKeys = trim((string) AppConfig::get('PAYMENT_SERVER_KEY', '')) !== ''
      && trim((string) AppConfig::get('PAYMENT_CLIENT_KEY', '')) !== '';
    $webhookSecret = trim((string) AppConfig::get('PAYMENT_WEBHOOK_SECRET', '')) !== '';

    if ($mode === 'production')
    {
      $prodOk = $payEnabled && $payMode === 'production' && !$sandboxFlag && $payKeys && $webhookSecret;
      $sandboxOk = ($payEnabled || $sandboxFlag) && $payKeys;
      if ($prodOk)
      {
        $add(
          'integration.payment',
          'integration',
          'pass',
          'Midtrans mode produksi aktif lengkap dengan kunci dan secret webhook.'
        );
      }
      elseif ($allowSandboxPayment && $sandboxOk)
      {
        $add(
          'integration.payment',
          'integration',
          'warn',
          'Midtrans berjalan pada mode Sandbox sementara sesuai persetujuan pemilik (menunggu verifikasi dokumen produksi).'
        );
      }
      else
      {
        $add(
          'integration.payment',
          'integration',
          'fail',
          'Midtrans produksi belum lengkap (pastikan PAYMENT_ENABLED=true, PAYMENT_MODE=production, RYLVA_MIDTRANS_SANDBOX=false, dan seluruh kunci terisi; atau gunakan --allow-sandbox-payment bila sedang menunggu verifikasi dokumen Midtrans).'
        );
      }
    }
    else
    {
      $ok = ($payEnabled || $sandboxFlag) && $payKeys;
      $add(
        'integration.payment',
        'integration',
        $ok ? 'pass' : 'warn',
        $ok ? 'Midtrans sandbox/pengujian terkonfigurasi.' : 'Midtrans belum terkonfigurasi pada staging.'
      );
    }

    $turnstileOk = trim((string) AppConfig::get('CAPTCHA_SITE_KEY', '')) !== ''
      && trim((string) AppConfig::get('CAPTCHA_SECRET_KEY', '')) !== '';
    $add(
      'integration.turnstile',
      'security',
      $turnstileOk ? 'pass' : ($mode === 'production' ? 'fail' : 'warn'),
      $turnstileOk ? 'Kunci Turnstile anti-bot terkonfigurasi.' : 'CAPTCHA_SITE_KEY / CAPTCHA_SECRET_KEY belum terisi.'
    );

    $shippingOk = AppConfig::boolean('SHIPPING_RATES_ENABLED')
      && trim((string) AppConfig::get('RAJAONGKIR_API_KEY', '')) !== '';
    $add(
      'integration.shipping',
      'integration',
      $shippingOk ? 'pass' : 'warn',
      $shippingOk ? 'Integrasi tarif pengiriman RajaOngkir aktif.' : 'Integrasi tarif pengiriman RajaOngkir belum aktif.'
    );

    if (AppConfig::boolean('GOOGLE_ENABLED'))
    {
      $googleOk = trim((string) AppConfig::get('GOOGLE_CLIENT_ID', '')) !== ''
        && trim((string) AppConfig::get('GOOGLE_CLIENT_SECRET', '')) !== ''
        && str_starts_with(trim((string) AppConfig::get('GOOGLE_REDIRECT_URI', '')), 'https://');
      $add(
        'integration.google_oidc',
        'integration',
        $googleOk ? 'pass' : 'fail',
        $googleOk ? 'Konfigurasi Google OIDC aktif dengan callback HTTPS.' : 'GOOGLE_ENABLED aktif tetapi kredensial atau callback HTTPS belum lengkap.'
      );
    }
    else
    {
      $add('integration.google_oidc', 'integration', 'warn', 'Login Google pelanggan saat ini dinonaktifkan.');
    }
  }

  private function checkStorageAndWebRoot(string $mode, callable $add): void
  {
    $dirs = [
      'storage/logs' => $this->projectRoot . '/storage/logs',
      'storage/uploads' => $this->projectRoot . '/storage/uploads',
      'storage/audit' => AppConfig::get('AUDIT_ANCHOR_DIRECTORY') ?: ($this->projectRoot . '/storage/audit'),
    ];
    $problems = [];
    foreach ($dirs as $label => $path)
    {
      if (!is_dir($path) || !is_writable($path))
      {
        $problems[] = $label;
      }
    }
    $add(
      'storage.writable',
      'storage',
      $problems === [] ? 'pass' : 'warn',
      $problems === []
        ? 'Direktori penyimpanan privat (logs, uploads, audit) dapat ditulis.'
        : 'Direktori penyimpanan belum ada atau belum dapat ditulis: ' . implode(', ', $problems) . '.'
    );

    if ($this->webRoot !== null && $this->webRoot !== '')
    {
      $realWeb = realpath($this->webRoot);
      $realStorage = realpath($this->projectRoot . '/storage');
      $exposedEnv = is_file($this->webRoot . '/.env') || is_file($this->webRoot . '/config/.env');
      $storageInsideWeb = $realWeb !== false && $realStorage !== false
        && str_starts_with(strtolower(str_replace('\\', '/', $realStorage)) . '/', strtolower(str_replace('\\', '/', $realWeb)) . '/');
      $add(
        'storage.webroot_isolation',
        'security',
        (!$exposedEnv && !$storageInsideWeb) ? 'pass' : 'fail',
        (!$exposedEnv && !$storageInsideWeb)
          ? 'Berkas .env dan folder storage terisolasi di luar web root.'
          : 'Terdeteksi berkas .env atau folder storage berada di dalam web root.'
      );

      $this->checkSeoDiscoveryFiles($mode, $add);
    }
  }

  private function checkSeoDiscoveryFiles(string $mode, callable $add): void
  {
    $robotsFile = rtrim((string) $this->webRoot, '/\\') . DIRECTORY_SEPARATOR . 'robots.txt';
    $sitemapFile = rtrim((string) $this->webRoot, '/\\') . DIRECTORY_SEPARATOR . 'sitemap.xml';
    $rewriteMode = SeoUrlRouter::configuredMode();

    if ($mode === 'production')
    {
      $issues = [];
      if (is_file($robotsFile))
      {
        $robotsContent = (string) file_get_contents($robotsFile);
        if (preg_match('/^Disallow:\s*\/\s*$/m', $robotsContent) === 1 && !str_contains($robotsContent, 'Allow: /'))
        {
          $issues[] = 'robots.txt masih memblokir seluruh perayapan (Disallow: /)';
        }
        elseif (!str_contains($robotsContent, 'Allow: /api/catalog'))
        {
          $issues[] = 'robots.txt belum mengizinkan /api/catalog untuk perenderan Googlebot';
        }
      }
      elseif ($rewriteMode === SeoUrlRouter::MODE_DIRECTORY)
      {
        $issues[] = 'robots.txt fisik belum tersedia di web root';
      }

      if ($rewriteMode === SeoUrlRouter::MODE_DIRECTORY && !is_file($sitemapFile))
      {
        $issues[] = 'sitemap.xml fisik belum tersedia di web root (jalankan bin/cron/generate-seo-files.php)';
      }

      $add(
        'seo.discovery_files',
        'seo',
        $issues === [] ? 'pass' : 'warn',
        $issues === []
          ? 'Berkas robots.txt dan kesiapan sitemap.xml produksi telah sesuai untuk Google Search Console.'
          : 'Kesiapan berkas SEO perlu ditinjau: ' . implode('; ', $issues) . '.'
      );
      return;
    }

    $stagingProtected = is_file($robotsFile)
      && preg_match('/^Disallow:\s*\/\s*$/m', (string) file_get_contents($robotsFile)) === 1
      && !is_file($sitemapFile);
    $add(
      'seo.discovery_files',
      'seo',
      $stagingProtected ? 'pass' : 'warn',
      $stagingProtected
        ? 'Lingkungan staging terlindungi dari perayapan (robots.txt Disallow: /, tanpa sitemap publik).'
        : 'Pastikan robots.txt staging menutup perayapan (Disallow: /) dan tidak menaruh sitemap.xml publik.'
    );
  }

  private function checkCronScripts(callable $add): void
  {
    $missing = [];
    foreach (self::REQUIRED_CRON_SCRIPTS as $relative)
    {
      if (!is_file($this->projectRoot . '/' . $relative))
      {
        $missing[] = $relative;
      }
    }
    $add(
      'ops.cron_scripts',
      'operations',
      $missing === [] ? 'pass' : 'fail',
      $missing === []
        ? 'Seluruh ' . count(self::REQUIRED_CRON_SCRIPTS) . ' skrip cron operasional tersedia.'
        : 'Skrip cron belum ditemukan: ' . implode(', ', $missing) . '.'
    );
  }

  private function checkDatabaseAndAudit(string $mode, callable $add): void
  {
    if ($this->connection === null)
    {
      $add('database.connection', 'database', 'fail', 'Koneksi basis data tidak tersedia.');
      return;
    }

    try
    {
      $this->connection->query('SELECT 1')->fetchColumn();
      $add('database.connection', 'database', 'pass', 'Koneksi basis data aktif dan responsif.');
    }
    catch (Throwable)
    {
      $add('database.connection', 'database', 'fail', 'Koneksi basis data gagal merespons.');
      return;
    }

    try
    {
      $existingTables = $this->connection->query(
        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
      )->fetchAll(PDO::FETCH_COLUMN);
      $tableSet = array_flip(array_map('strtolower', $existingTables));
      $missingTables = [];
      foreach (self::REQUIRED_TABLES as $table)
      {
        if (!isset($tableSet[strtolower($table)]))
        {
          $missingTables[] = $table;
        }
      }
      $add(
        'database.schema_parity',
        'database',
        $missingTables === [] ? 'pass' : 'fail',
        $missingTables === []
          ? 'Seluruh tabel migrasi utama (0001–0014) tersedia.'
          : 'Tabel migrasi berikut belum ada: ' . implode(', ', $missingTables) . '.'
      );

      $superAdmins = (int) $this->connection->query(
        "SELECT COUNT(*) FROM akun_pengguna WHERE peran = 'SUPERADMIN' AND status_akun = 'AKTIF' AND status_mfa_aktif = 1"
      )->fetchColumn();
      $add(
        'security.superadmin_quorum',
        'security',
        $superAdmins >= 2 ? 'pass' : ($mode === 'production' ? 'fail' : 'warn'),
        $superAdmins >= 2
          ? 'Terdapat ' . $superAdmins . ' SuperAdmin aktif dengan MFA (siap maker-checker).'
          : 'Jumlah SuperAdmin aktif dengan MFA saat ini ' . $superAdmins . ' (disarankan minimal 2 akun untuk maker-checker).'
      );

      $auditCheck = (new AuditChainVerifier($this->connection))->verify();
      $add(
        'security.audit_chain',
        'security',
        $auditCheck['valid'] ? 'pass' : 'fail',
        $auditCheck['valid']
          ? 'Rantai hash log audit valid (' . $auditCheck['checked'] . ' entri diperiksa).'
          : 'Rantai hash log audit rusak pada ID ' . ($auditCheck['brokenAtId'] ?? 'unknown') . ' (' . ($auditCheck['reason'] ?? 'UNKNOWN') . ').'
      );

      $outboxBacklog = (int) $this->connection->query(
        "SELECT COUNT(*) FROM antrean_keluar
         WHERE kanal_pengiriman = 'EMAIL'
           AND status_pengiriman_pesan IN ('MENUNGGU_KIRIM', 'GAGAL_SEMENTARA')"
      )->fetchColumn();
      $add(
        'ops.mail_outbox',
        'operations',
        $outboxBacklog === 0 ? 'pass' : 'warn',
        $outboxBacklog === 0
          ? 'Antrean email keluar bersih (0 tertunda).'
          : 'Terdapat ' . $outboxBacklog . ' email menunggu kirim atau gagal sementara di outbox.'
      );
    }
    catch (Throwable)
    {
      $add('database.inspection', 'database', 'fail', 'Pemeriksaan skema atau integritas audit gagal dijalankan.');
    }
  }
}
