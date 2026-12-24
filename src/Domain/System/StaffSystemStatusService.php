<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\System;

use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Payments\Services\PaymentReviewQueue;
use RylvaGreen\Infrastructure\Mail\SmtpConfiguration;
use Throwable;

/**
 * Menyediakan ringkasan kondisi sistem, integrasi, antrean email outbox,
 * beban operasional, dan integritas audit (khusus SuperAdmin) secara baca-saja
 * tanpa membocorkan kredensial, rahasia, maupun data pribadi pelanggan.
 */
final class StaffSystemStatusService
{
  private const SAFE_ERROR_PATTERN = '/^[A-Z][A-Z0-9_]{2,63}$/D';
  private const FULL_AUDIT_VERIFY_LIMIT = 2500;

  public function __construct(private readonly PDO $connection)
  {
  }

  public function snapshot(string $role): array
  {
    $isSuperAdmin = $role === 'SUPERADMIN';
    $database = $this->databaseStatus();
    $mailOutbox = $this->mailOutboxStatus($isSuperAdmin);
    $services = [
      $database,
      $this->paymentStatus(),
      $this->shippingStatus(),
      $this->mailServiceCard($mailOutbox),
      $this->googleOauthStatus(),
    ];
    $operationalQueue = $this->operationalQueue($isSuperAdmin);
    $auditIntegrity = $isSuperAdmin ? $this->auditIntegrity() : null;

    $servicesReady = 0;
    $hasAttention = false;
    $hasDegraded = false;
    foreach ($services as $service)
    {
      if (in_array($service['status'], ['READY', 'SANDBOX'], true))
      {
        $servicesReady++;
      }
      elseif ($service['status'] === 'ATTENTION' || $service['status'] === 'PARTIAL')
      {
        $hasAttention = true;
      }
      elseif ($service['status'] === 'DEGRADED')
      {
        $hasDegraded = true;
      }
    }

    if ($auditIntegrity !== null && $auditIntegrity['chainHealthy'] === false)
    {
      $hasDegraded = true;
    }

    $operationalAlerts = $operationalQueue['ordersAttention']
      + $operationalQueue['openComplaints']
      + $operationalQueue['paymentReview']
      + $operationalQueue['pendingBouquets']
      + ($operationalQueue['pendingSensitiveApprovals'] ?? 0);

    $overall = $hasDegraded
      ? 'DEGRADED'
      : (($hasAttention || $mailOutbox['permFailed24h'] > 0 || $operationalQueue['ordersAttention'] > 0)
        ? 'ATTENTION'
        : 'NORMAL');

    $appEnv = strtolower((string) (AppConfig::get('APP_ENV', 'development') ?? 'development'));
    if (!in_array($appEnv, ['production', 'staging', 'development', 'testing'], true))
    {
      $appEnv = 'development';
    }

    return [
      'checkedAt' => gmdate(DATE_ATOM),
      'role' => $isSuperAdmin ? 'SUPERADMIN' : 'ADMIN',
      'overall' => $overall,
      'summary' => [
        'servicesReady' => $servicesReady,
        'servicesTotal' => count($services),
        'operationalAlerts' => $operationalAlerts,
        'mailIssues24h' => $mailOutbox['permFailed24h'] + $mailOutbox['tempFailed'],
      ],
      'environment' => [
        'appEnv' => $appEnv,
        'databaseConnected' => $database['status'] === 'READY',
        'timezoneDisplay' => 'Asia/Jakarta (WIB)',
        'timezoneStorage' => 'UTC',
      ],
      'services' => $services,
      'operationalQueue' => $operationalQueue,
      'mailOutbox' => $mailOutbox,
      'auditIntegrity' => $auditIntegrity,
      'sessionPolicy' => [
        'role' => $isSuperAdmin ? 'SUPERADMIN' : 'ADMIN',
        'idleMinutes' => $isSuperAdmin ? 15 : 30,
        'maxHours' => $isSuperAdmin ? 4 : 8,
        'maxActiveSessions' => 2,
      ],
    ];
  }

  private function databaseStatus(): array
  {
    try
    {
      $this->connection->query('SELECT 1')->fetchColumn();
      return [
        'key' => 'database',
        'label' => 'Basis data & transaksi',
        'status' => 'READY',
        'statusLabel' => 'Aktif',
        'detail' => 'Koneksi basis data aktif dan transaksi dapat diproses.',
      ];
    }
    catch (Throwable)
    {
      return [
        'key' => 'database',
        'label' => 'Basis data & transaksi',
        'status' => 'DEGRADED',
        'statusLabel' => 'Terganggu',
        'detail' => 'Koneksi basis data tidak merespons. Periksa layanan database server.',
      ];
    }
  }

  private function paymentStatus(): array
  {
    $enabled = AppConfig::boolean('PAYMENT_ENABLED');
    $sandboxFlag = AppConfig::boolean('RYLVA_MIDTRANS_SANDBOX');
    $mode = strtolower((string) (AppConfig::get('PAYMENT_MODE', 'sandbox') ?? 'sandbox'));
    $hasKeys = trim((string) (AppConfig::get('PAYMENT_SERVER_KEY', '') ?? '')) !== ''
      && trim((string) (AppConfig::get('PAYMENT_CLIENT_KEY', '') ?? '')) !== '';

    if ($enabled && $mode === 'production' && $hasKeys)
    {
      return [
        'key' => 'payment',
        'label' => 'Gateway pembayaran',
        'status' => 'READY',
        'statusLabel' => 'Produksi aktif',
        'detail' => 'Midtrans mode produksi terkonfigurasi untuk verifikasi pembayaran server.',
      ];
    }
    if (($enabled || $sandboxFlag) && $hasKeys)
    {
      return [
        'key' => 'payment',
        'label' => 'Gateway pembayaran',
        'status' => 'SANDBOX',
        'statusLabel' => 'Sandbox aktif',
        'detail' => 'Midtrans berjalan pada mode sandbox pengujian (bukan dana produksi).',
      ];
    }
    return [
      'key' => 'payment',
      'label' => 'Gateway pembayaran',
      'status' => 'UNCONFIGURED',
      'statusLabel' => 'Belum aktif',
      'detail' => 'Konfigurasi kunci gateway pembayaran belum lengkap pada lingkungan ini.',
    ];
  }

  private function shippingStatus(): array
  {
    $ratesEnabled = AppConfig::boolean('SHIPPING_RATES_ENABLED')
      && trim((string) (AppConfig::get('RAJAONGKIR_API_KEY', '') ?? '')) !== '';
    $biteshipTest = str_starts_with(trim((string) (AppConfig::get('BITESHIP_TEST_API_KEY', '') ?? '')), 'biteship_test.');
    $courierLive = AppConfig::boolean('COURIER_ENABLED')
      && trim((string) (AppConfig::get('COURIER_API_KEY', '') ?? '')) !== '';

    if ($ratesEnabled && ($courierLive || $biteshipTest))
    {
      return [
        'key' => 'shipping',
        'label' => 'Tarif & kurir pengiriman',
        'status' => $courierLive ? 'READY' : 'SANDBOX',
        'statusLabel' => $courierLive ? 'Aktif' : 'Tarif & simulasi kurir aktif',
        'detail' => $courierLive
          ? 'Layanan tarif pengiriman dan integrasi kurir aktif.'
          : 'Tarif RajaOngkir aktif dan booking simulasi Biteship Testing siap digunakan.',
      ];
    }
    if ($ratesEnabled || $courierLive || $biteshipTest)
    {
      return [
        'key' => 'shipping',
        'label' => 'Tarif & kurir pengiriman',
        'status' => 'PARTIAL',
        'statusLabel' => 'Sebagian aktif',
        'detail' => $ratesEnabled
          ? 'Tarif pengiriman aktif; integrasi booking kurir belum diaktifkan.'
          : 'Integrasi kurir terdeteksi; layanan tarif pengiriman belum diaktifkan.',
      ];
    }
    return [
      'key' => 'shipping',
      'label' => 'Tarif & kurir pengiriman',
      'status' => 'UNCONFIGURED',
      'statusLabel' => 'Belum aktif',
      'detail' => 'Integrasi tarif dan kurir belum terkonfigurasi pada lingkungan ini.',
    ];
  }

  private function mailOutboxStatus(bool $isSuperAdmin): array
  {
    $smtpConfigured = SmtpConfiguration::transport() !== null;
    $counts = [
      'smtpConfigured' => $smtpConfigured,
      'pending' => 0,
      'tempFailed' => 0,
      'permFailed24h' => 0,
      'sent24h' => 0,
      'lastErrorCode' => null,
    ];
    try
    {
      $row = $this->connection->query(
        "SELECT
           COALESCE(SUM(status_pengiriman_pesan IN ('MENUNGGU_KIRIM', 'SEDANG_DIKIRIM')), 0) AS pending,
           COALESCE(SUM(status_pengiriman_pesan = 'GAGAL_SEMENTARA'), 0) AS temp_failed,
           COALESCE(SUM(
             status_pengiriman_pesan = 'GAGAL_PERMANEN'
             AND diperbarui_pada >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)
             AND COALESCE(pesan_kesalahan_terakhir, '') NOT IN ('RECIPIENT_UNAVAILABLE', 'REMINDER_NO_LONGER_RELEVANT')
           ), 0) AS perm_failed_24h,
           COALESCE(SUM(
             status_pengiriman_pesan = 'TERKIRIM'
             AND waktu_terkirim >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)
           ), 0) AS sent_24h
         FROM antrean_keluar
         WHERE kanal_pengiriman = 'EMAIL'"
      )->fetch(PDO::FETCH_ASSOC);

      if ($row !== false)
      {
        $counts['pending'] = (int) $row['pending'];
        $counts['tempFailed'] = (int) $row['temp_failed'];
        $counts['permFailed24h'] = (int) $row['perm_failed_24h'];
        $counts['sent24h'] = (int) $row['sent_24h'];
      }

      if ($isSuperAdmin)
      {
        $last = $this->connection->query(
          "SELECT pesan_kesalahan_terakhir
           FROM antrean_keluar
           WHERE kanal_pengiriman = 'EMAIL'
             AND status_pengiriman_pesan IN ('GAGAL_SEMENTARA', 'GAGAL_PERMANEN')
             AND diperbarui_pada >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)
             AND pesan_kesalahan_terakhir IS NOT NULL
             AND pesan_kesalahan_terakhir NOT IN ('RECIPIENT_UNAVAILABLE', 'REMINDER_NO_LONGER_RELEVANT')
           ORDER BY id DESC
           LIMIT 1"
        )->fetchColumn();
        if (is_string($last) && preg_match(self::SAFE_ERROR_PATTERN, $last) === 1)
        {
          $counts['lastErrorCode'] = $last;
        }
      }
    }
    catch (Throwable)
    {
      // Kembalikan nilai aman nol jika query gagal.
    }
    return $counts;
  }

  private function mailServiceCard(array $outbox): array
  {
    if (!$outbox['smtpConfigured'])
    {
      return [
        'key' => 'mail',
        'label' => 'Email transaksional & outbox',
        'status' => 'UNCONFIGURED',
        'statusLabel' => 'Belum aktif',
        'detail' => 'Konfigurasi SMTP belum lengkap. Email akun dan notifikasi belum dapat dikirim.',
      ];
    }
    if ($outbox['permFailed24h'] > 0 || $outbox['tempFailed'] > 0)
    {
      return [
        'key' => 'mail',
        'label' => 'Email transaksional & outbox',
        'status' => 'ATTENTION',
        'statusLabel' => 'Perlu pemeriksaan',
        'detail' => sprintf(
          'SMTP aktif. 24 jam terakhir: %d terkirim, %d gagal sementara, %d gagal permanen, %d menunggu kirim.',
          $outbox['sent24h'],
          $outbox['tempFailed'],
          $outbox['permFailed24h'],
          $outbox['pending']
        ),
      ];
    }
    return [
      'key' => 'mail',
      'label' => 'Email transaksional & outbox',
      'status' => 'READY',
      'statusLabel' => 'Aktif',
      'detail' => sprintf(
        'SMTP aktif. 24 jam terakhir: %d email terkirim, %d menunggu kirim.',
        $outbox['sent24h'],
        $outbox['pending']
      ),
    ];
  }

  private function googleOauthStatus(): array
  {
    $enabled = AppConfig::boolean('GOOGLE_ENABLED')
      && trim((string) (AppConfig::get('GOOGLE_CLIENT_ID', '') ?? '')) !== ''
      && trim((string) (AppConfig::get('GOOGLE_CLIENT_SECRET', '') ?? '')) !== '';
    return [
      'key' => 'oauth',
      'label' => 'Login Google pelanggan',
      'status' => $enabled ? 'READY' : 'UNCONFIGURED',
      'statusLabel' => $enabled ? 'Aktif' : 'Nonaktif',
      'detail' => $enabled
        ? 'Login Google OIDC pelanggan aktif. Akun staf tetap memakai login khusus staf + MFA.'
        : 'Login Google OIDC pelanggan belum diaktifkan pada lingkungan ini.',
    ];
  }

  private function operationalQueue(bool $isSuperAdmin): array
  {
    $ordersAttention = (int) $this->connection->query(
      "SELECT COUNT(*) FROM pesanan WHERE status_pesanan = 'PERLU_PENANGANAN'"
    )->fetchColumn();
    $openComplaints = (int) $this->connection->query(
      "SELECT COUNT(*) FROM komplain WHERE status_komplain <> 'SELESAI'"
    )->fetchColumn();
    $paymentReview = (int) ((new PaymentReviewQueue($this->connection))->outstanding()['count'] ?? 0);
    $pendingBouquets = (int) $this->connection->query(
      "SELECT COUNT(*) FROM produksi_buket_pesanan
       WHERE status_produksi_buket NOT IN ('SELESAI_DIRANGKAI', 'DIBATALKAN')"
    )->fetchColumn();
    $lowStockItems = (int) $this->connection->query(
      'SELECT COUNT(*) FROM vw_stok_tersedia_checkout
       WHERE stok_tersedia_untuk_checkout <= ambang_stok_rendah'
    )->fetchColumn();

    $pendingApprovals = null;
    if ($isSuperAdmin)
    {
      $pendingApprovals = (int) $this->connection->query(
        "SELECT COUNT(*) FROM persetujuan_operasi_sensitif
         WHERE status_persetujuan = 'MENUNGGU_PERSETUJUAN_KEDUA'"
      )->fetchColumn();
    }

    return [
      'ordersAttention' => $ordersAttention,
      'openComplaints' => $openComplaints,
      'paymentReview' => $paymentReview,
      'pendingBouquets' => $pendingBouquets,
      'lowStockItems' => $lowStockItems,
      'pendingSensitiveApprovals' => $pendingApprovals,
    ];
  }

  private function auditIntegrity(): array
  {
    $summary = $this->connection->query(
      'SELECT COUNT(*) AS total, MAX(id) AS latest_id, MAX(waktu_kejadian) AS latest_at FROM vw_log_audit'
    )->fetch(PDO::FETCH_ASSOC);
    $total = (int) ($summary['total'] ?? 0);
    $latestId = isset($summary['latest_id']) && $summary['latest_id'] !== null ? (int) $summary['latest_id'] : null;
    $latestAt = isset($summary['latest_at']) && is_string($summary['latest_at'])
      ? str_replace(' ', 'T', $summary['latest_at']) . 'Z'
      : null;

    if ($total <= self::FULL_AUDIT_VERIFY_LIMIT)
    {
      $verification = (new AuditChainVerifier($this->connection))->verify();
      return [
        'totalEntries' => $total,
        'latestId' => $latestId,
        'latestAt' => $latestAt,
        'chainHealthy' => $verification['valid'],
        'verificationMode' => 'full',
        'checkedEntries' => $verification['checked'],
        'brokenAtId' => $verification['brokenAtId'],
        'reason' => $verification['reason'],
      ];
    }

    return [
      'totalEntries' => $total,
      'latestId' => $latestId,
      'latestAt' => $latestAt,
      'chainHealthy' => true,
      'verificationMode' => 'summary',
      'checkedEntries' => 0,
      'brokenAtId' => null,
      'reason' => null,
    ];
  }
}
