<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Accounts\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Orders\DeliverySchedule;
use RylvaGreen\Domain\Orders\OrderComplaints;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Security\PasswordHasher;

/**
 * Layanan operasional Manajemen Pelanggan untuk Admin dan SuperAdmin (Spesifikasi v2.6 Bagian 3.2).
 *
 * Profil dan alamat pelanggan bersifat baca-saja untuk staf. Admin dan SuperAdmin dapat mencari,
 * membuka konteks transaksi, menambahkan/menyelesaikan catatan operasional, serta menonaktifkan
 * sementara akun dengan alasan wajib dan pencabutan sesi segera. Pengaktifan kembali, anonimisasi,
 * dan ekspor CSV hanya diizinkan untuk SuperAdmin dengan konfirmasi kata sandi dan catatan audit.
 */
final class CustomerManagementService
{
  private const PAGE_SIZE = 5;
  private const MAX_EXPORT_ROWS = 5000;
  private const STATUS_TO_UI = [
    'AKTIF' => 'active',
    'BELUM_TERVERIFIKASI' => 'unverified',
    'DITANGGUHKAN' => 'suspended',
    'DINONAKTIFKAN' => 'inactive',
    'DIANONIMKAN' => 'anonymized',
  ];
  private const UI_TO_STATUS = [
    'active' => 'AKTIF',
    'unverified' => 'BELUM_TERVERIFIKASI',
    'suspended' => 'DITANGGUHKAN',
    'inactive' => 'DINONAKTIFKAN',
    'anonymized' => 'DIANONIMKAN',
  ];
  private const STATUS_LABELS = [
    'active' => 'Aktif',
    'unverified' => 'Belum Terverifikasi',
    'suspended' => 'Ditangguhkan',
    'inactive' => 'Dinonaktifkan',
    'anonymized' => 'Dianonimkan',
  ];
  private const ORDER_LABELS = [
    'MENUNGGU_PEMBAYARAN' => 'Menunggu Pembayaran',
    'SIAP_DIPROSES' => 'Siap Diproses',
    'SEDANG_DISIAPKAN' => 'Sedang Disiapkan',
    'DIKIRIM' => 'Dikirim',
    'TERKIRIM' => 'Terkirim',
    'SELESAI' => 'Selesai',
    'DIBATALKAN' => 'Dibatalkan',
    'PERLU_PENANGANAN' => 'Perlu Penanganan',
  ];
  private const PAYMENT_LABELS = [
    'MENUNGGU' => 'Menunggu',
    'BERHASIL' => 'Berhasil',
    'PERLU_DITINJAU' => 'Perlu Ditinjau',
    'GAGAL' => 'Gagal',
    'KEDALUWARSA' => 'Kedaluwarsa',
    'DIBATALKAN' => 'Dibatalkan',
    'REFUND_DIPROSES' => 'Refund Diproses',
    'DIKEMBALIKAN_SEBAGIAN' => 'Dikembalikan Sebagian',
    'DIKEMBALIKAN_PENUH' => 'Dikembalikan Penuh',
    'SENGKETA' => 'Sengketa',
  ];
  private const SHIPPING_LABELS = [
    'BELUM_DISERAHKAN' => 'Belum Diserahkan',
    'DALAM_PENGIRIMAN' => 'Dalam Pengiriman',
    'TERKENDALA' => 'Terkendala',
    'TERKIRIM' => 'Terkirim',
    'DIKEMBALIKAN' => 'Dikembalikan',
  ];
  private const METHOD_LABELS = [
    'QRIS' => 'QRIS',
    'E_WALLET' => 'E-Wallet',
    'TRANSFER_BANK' => 'Transfer Bank',
    'VIRTUAL_ACCOUNT' => 'Virtual Account',
    'KARTU_KREDIT_DEBIT' => 'Kartu Kredit/Debit',
    'COD' => 'COD',
  ];
  private const PH_DESCRIPTIONS = [
    'PH_01' => ['Stok tidak mencukupi pasca-pembayaran', 'Periksa opsi substitusi, pemenuhan sebagian, atau refund pada detail pesanan.'],
    'PH_02' => ['Pembayaran terlambat diterima', 'Cocokkan transaksi pembayaran dan keputusan pemenuhan pada detail pesanan.'],
    'PH_03' => ['Pembayaran perlu dicocokkan', 'Nominal atau status pembayaran memerlukan pemeriksaan dan rekonsiliasi.'],
    'PH_04' => ['Kendala pengiriman kurir', 'Periksa status pengantaran dan penjadwalan ulang pada detail pesanan.'],
    'PH_05' => ['Paket kembali atau gagal antar', 'Tinjau inspeksi paket kembali dan tindak lanjut pada detail pesanan.'],
    'PH_06' => ['Stok fisik atau bahan terkendala', 'Periksa solusi pemenuhan atau produksi pada detail pesanan.'],
    'PH_07' => ['Penanganan khusus operasional', 'Periksa rincian kendala dan keputusan pada detail pesanan.'],
  ];
  private const COMPLAINT_CATEGORIES = [
    'LAYU' => 'Produk layu',
    'RUSAK' => 'Produk rusak',
    'SALAH_PESANAN' => 'Salah pesanan',
    'KURANG_ITEM' => 'Kurang item',
    'TERLAMBAT' => 'Pengiriman terlambat',
    'TIDAK_DITERIMA' => 'Paket tidak diterima',
  ];
  private const AUDIT_LABELS = [
    'CUSTOMER_DETAIL_VIEWED' => 'Data operasional pelanggan diakses',
    'CUSTOMER_NOTE_ADDED' => 'Catatan operasional ditambahkan',
    'CUSTOMER_NOTE_RESOLVED' => 'Tindak lanjut catatan diselesaikan',
    'CUSTOMER_ACCOUNT_DEACTIVATED' => 'Akun dinonaktifkan sementara',
    'CUSTOMER_ACCOUNT_REACTIVATED' => 'Akun diaktifkan kembali',
    'CUSTOMER_DELETION_REQUESTED' => 'Pelanggan mengajukan penghapusan akun',
    'CUSTOMER_ANONYMIZED' => 'Akun pelanggan dianonimkan',
    'CUSTOMER_DATA_EXPORTED' => 'Data operasional pelanggan diekspor',
  ];

  private readonly AuditLogService $audit;
  private readonly CustomerDeletionService $deletion;
  private ?bool $notesTablePresent = null;
  private ?bool $rememberTablePresent = null;

  public function __construct(private readonly PDO $connection)
  {
    $this->audit = new AuditLogService($connection);
    $this->deletion = new CustomerDeletionService($connection);
  }

  public function notesAvailable(): bool
  {
    if ($this->notesTablePresent === null)
    {
      $this->notesTablePresent = $this->tableExists('catatan_pelanggan');
    }
    return $this->notesTablePresent;
  }

  public function list(array $actor, array $query): array
  {
    $this->requireStaff($actor);
    $filters = $this->parseListFilters($query);
    $window = $this->thirtyDayWindow();
    $summary = $this->computeSummary($window);
    $filtered = $this->queryCustomerRows($filters, $window, false);
    $total = $filtered['total'];
    $pageCount = max(1, (int) ceil($total / self::PAGE_SIZE));
    $page = min($filters['page'], $pageCount);
    $offset = ($page - 1) * self::PAGE_SIZE;
    $pageRows = $this->queryCustomerRows([...$filters, 'page' => $page], $window, true, self::PAGE_SIZE, $offset)['rows'];

    return [
      'role' => $actor['peran'],
      'serverNow' => gmdate(DATE_ATOM),
      'period' => [
        'start' => $window['startDate'],
        'end' => $window['endDate'],
      ],
      'summary' => $summary,
      'items' => array_map($this->formatListRow(...), $pageRows),
      'total' => $total,
      'page' => $page,
      'pageCount' => $pageCount,
      'pageSize' => self::PAGE_SIZE,
      'notesAvailable' => $this->notesAvailable(),
      'deletionAvailable' => $this->deletion->available(),
      'permissions' => $this->permissions($actor['peran']),
      'isPreview' => false,
    ];
  }

  public function detail(array $actor, int $accountId, bool $recordAccess = true): array
  {
    $this->requireStaff($actor);
    $account = $this->loadCustomerRow($accountId, false);
    if ($recordAccess)
    {
      $this->audit->recordStandalone([
        'actorId' => (int) $actor['id'],
        'role' => $actor['peran'],
        'action' => 'CUSTOMER_DETAIL_VIEWED',
        'objectType' => 'akun_pengguna',
        'objectId' => (string) $accountId,
        'result' => 'BERHASIL',
      ]);
    }

    $orders = $this->loadOrders($accountId);
    $cases = $this->loadOpenCases($accountId);
    $addresses = $this->loadAddresses($accountId);
    $notes = $this->loadNotes($accountId);
    $activities = $this->loadActivities($actor, $accountId);
    $openNotesCount = count(array_filter($notes, static fn (array $note): bool => $note['followup'] && !$note['resolved'] && !$note['anonymized']));
    $activeOrderCount = count(array_filter($orders, static fn (array $order): bool => $order['active']));
    $netPaid = 0;
    foreach ($orders as $order)
    {
      $netPaid += max(0, $order['paidRupiah'] - $order['refundRupiah']);
    }
    $city = '';
    foreach ($addresses as $address)
    {
      if ($address['primary'] && $address['city'] !== '')
      {
        $city = $address['city'];
        break;
      }
      if ($city === '' && $address['city'] !== '')
      {
        $city = $address['city'];
      }
    }
    $deletionAvailable = $this->deletion->available();
    $deletionRequestedAt = $deletionAvailable ? ($account['waktu_permintaan_penghapusan'] ?? null) : null;
    $status = self::STATUS_TO_UI[$account['status_akun']] ?? 'inactive';
    $blockers = $actor['peran'] === 'SUPERADMIN' ? $this->deletion->anonymizeBlockers($accountId, $account) : [];

    return [
      'role' => $actor['peran'],
      'serverNow' => gmdate(DATE_ATOM),
      'customer' => [
        'id' => $accountId,
        'code' => self::customerCode($accountId),
        'name' => $account['nama_lengkap'],
        'status' => $status,
        'rawStatus' => $account['status_akun'],
        'phone' => $account['nomor_telepon'] ?? '',
        'maskedEmail' => self::maskEmail($account['email'] ?? '', $account['status_akun']),
        'city' => $city,
        'joinedAt' => self::utc($account['dibuat_pada']),
        'lastLoginAt' => self::utc($account['waktu_login_terakhir']),
        'deactivationReason' => $account['alasan_penonaktifan'],
        'deletionRequested' => $deletionRequestedAt !== null && $account['status_akun'] !== 'DIANONIMKAN',
        'deletionRequestedAt' => self::utc($deletionRequestedAt),
        'version' => (int) ($account['versi_profil'] ?? 1),
        'orderCount' => count($orders),
        'activeOrderCount' => $activeOrderCount,
        'attentionCount' => count($cases) + $openNotesCount,
        'netPaidRupiah' => $netPaid,
      ],
      'orders' => $orders,
      'cases' => $cases,
      'addresses' => $addresses,
      'notes' => $notes,
      'activities' => $activities,
      'anonymize' => [
        'eligible' => $actor['peran'] === 'SUPERADMIN' && $blockers === [],
        'blockers' => $blockers,
        'deletionAvailable' => $deletionAvailable,
        'deletionRequested' => $deletionRequestedAt !== null && $account['status_akun'] !== 'DIANONIMKAN',
      ],
      'notesAvailable' => $this->notesAvailable(),
      'permissions' => $this->permissions($actor['peran']),
      'isPreview' => false,
    ];
  }

  public function addNote(array $actor, array $input): array
  {
    $this->requireStaff($actor);
    if (!$this->notesAvailable())
    {
      throw new HttpException(503, 'NOTES_UNAVAILABLE', 'Penyimpanan catatan pelanggan menunggu pembaruan database.');
    }
    $accountId = self::positiveId($input['accountId'] ?? null, 'accountId', 'Akun pelanggan tidak valid.');
    $text = self::multilineText($input, 'note', 5, 1000, 'Tulis catatan antara 5 dan 1.000 karakter.');
    $followup = (bool) ($input['followup'] ?? false);

    $noteId = $this->audit->run(function (PDO $connection, callable $record) use ($actor, $accountId, $text, $followup): int
    {
      $account = $this->loadCustomerRow($accountId, true);
      if ($account['status_akun'] === 'DIANONIMKAN')
      {
        throw new HttpException(409, 'CUSTOMER_ANONYMIZED', 'Profil sudah dianonimkan. Catatan tidak dapat ditambahkan.');
      }
      $insert = $connection->prepare('INSERT INTO catatan_pelanggan
        (akun_pelanggan_id, penulis_akun_id, isi_catatan, perlu_tindak_lanjut)
        VALUES (?, ?, ?, ?)');
      $insert->execute([$accountId, (int) $actor['id'], $text, $followup ? 1 : 0]);
      $id = (int) $connection->lastInsertId();
      $record([
        'actorId' => (int) $actor['id'],
        'role' => $actor['peran'],
        'action' => 'CUSTOMER_NOTE_ADDED',
        'objectType' => 'akun_pengguna',
        'objectId' => (string) $accountId,
        'after' => ['noteId' => $id, 'followup' => $followup],
        'result' => 'BERHASIL',
      ]);
      return $id;
    });

    return ['outcome' => 'noteAdded', 'noteId' => $noteId, 'detail' => $this->detail($actor, $accountId, false)];
  }

  public function resolveNote(array $actor, array $input): array
  {
    $this->requireStaff($actor);
    if (!$this->notesAvailable())
    {
      throw new HttpException(503, 'NOTES_UNAVAILABLE', 'Penyimpanan catatan pelanggan menunggu pembaruan database.');
    }
    $noteId = self::positiveId($input['noteId'] ?? null, 'noteId', 'Catatan tidak valid.');
    $resolution = self::multilineText($input, 'resolution', 5, 500, 'Tulis hasil tindak lanjut antara 5 dan 500 karakter.');

    $accountId = $this->audit->run(function (PDO $connection, callable $record) use ($actor, $noteId, $resolution): int
    {
      $read = $connection->prepare("SELECT n.*, a.status_akun FROM catatan_pelanggan n
        JOIN akun_pengguna a ON a.id = n.akun_pelanggan_id
        WHERE n.id = ? AND a.peran = 'CUSTOMER' FOR UPDATE");
      $read->execute([$noteId]);
      $note = $read->fetch(PDO::FETCH_ASSOC);
      if ($note === false)
      {
        throw new HttpException(404, 'NOTE_NOT_FOUND', 'Catatan pelanggan tidak ditemukan.');
      }
      if ((int) $note['status_dianonimkan'] === 1 || $note['status_akun'] === 'DIANONIMKAN')
      {
        throw new HttpException(409, 'CUSTOMER_ANONYMIZED', 'Profil sudah dianonimkan. Catatan tidak dapat diperbarui.');
      }
      if ((int) $note['perlu_tindak_lanjut'] !== 1 || (int) $note['sudah_ditindaklanjuti'] === 1)
      {
        throw new HttpException(409, 'NOTE_ALREADY_RESOLVED', 'Tindak lanjut catatan ini sudah diselesaikan.');
      }
      $update = $connection->prepare('UPDATE catatan_pelanggan
        SET sudah_ditindaklanjuti = 1, hasil_tindak_lanjut = ?, diselesaikan_oleh_akun_id = ?, waktu_diselesaikan = UTC_TIMESTAMP()
        WHERE id = ?');
      $update->execute([$resolution, (int) $actor['id'], $noteId]);
      $customerId = (int) $note['akun_pelanggan_id'];
      $record([
        'actorId' => (int) $actor['id'],
        'role' => $actor['peran'],
        'action' => 'CUSTOMER_NOTE_RESOLVED',
        'objectType' => 'akun_pengguna',
        'objectId' => (string) $customerId,
        'before' => ['noteId' => $noteId, 'resolved' => false],
        'after' => ['noteId' => $noteId, 'resolved' => true],
        'reason' => $resolution,
        'result' => 'BERHASIL',
      ]);
      return $customerId;
    });

    return ['outcome' => 'noteResolved', 'noteId' => $noteId, 'detail' => $this->detail($actor, $accountId, false)];
  }

  public function deactivate(array $actor, array $input): array
  {
    $this->requireStaff($actor);
    $accountId = self::positiveId($input['accountId'] ?? null, 'accountId', 'Akun pelanggan tidak valid.');
    $reason = self::reasonText($input, 5, 500);
    $expectedVersion = array_key_exists('expectedVersion', $input) ? (string) $input['expectedVersion'] : null;

    try
    {
      $sessionsRevoked = $this->audit->run(function (PDO $connection, callable $record) use ($actor, $accountId, $reason, $expectedVersion): int
      {
        $account = $this->loadCustomerRow($accountId, true);
        if ($expectedVersion !== null && $expectedVersion !== '' && $expectedVersion !== (string) $account['versi_profil'])
        {
          throw new HttpException(409, 'ACCOUNT_CONFLICT', 'Status akun telah berubah. Muat ulang detail pelanggan sebelum melanjutkan.');
        }
        if (!in_array($account['status_akun'], ['AKTIF', 'BELUM_TERVERIFIKASI', 'DITANGGUHKAN'], true))
        {
          throw new HttpException(409, 'CUSTOMER_STATUS_CONFLICT', 'Status akun ini tidak dapat dinonaktifkan sementara.');
        }
        $update = $connection->prepare("UPDATE akun_pengguna
          SET status_akun = 'DINONAKTIFKAN', alasan_penonaktifan = ?, dinonaktifkan_oleh_akun_id = ?,
            versi_profil = versi_profil + 1
          WHERE id = ?");
        $update->execute([$reason, (int) $actor['id'], $accountId]);
        $cancelCodes = $connection->prepare('UPDATE kode_verifikasi SET waktu_dibatalkan = UTC_TIMESTAMP()
          WHERE akun_pengguna_id = ? AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL');
        $cancelCodes->execute([$accountId]);
        if ($this->rememberTableExists())
        {
          $devices = $connection->prepare('DELETE p FROM perangkat_pelanggan_diingat p
            JOIN sesi_login s ON s.id = p.sesi_login_id WHERE s.akun_pengguna_id = ?');
          $devices->execute([$accountId]);
        }
        $revoke = $connection->prepare("UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP(),
          alasan_pencabutan = 'AKUN_NONAKTIF', muatan_sesi = NULL
          WHERE akun_pengguna_id = ? AND waktu_dicabut IS NULL");
        $revoke->execute([$accountId]);
        $revoked = $revoke->rowCount();
        $record([
          'actorId' => (int) $actor['id'],
          'role' => $actor['peran'],
          'action' => 'CUSTOMER_ACCOUNT_DEACTIVATED',
          'objectType' => 'akun_pengguna',
          'objectId' => (string) $accountId,
          'before' => ['status' => $account['status_akun']],
          'after' => ['status' => 'DINONAKTIFKAN', 'sessionsRevoked' => $revoked],
          'reason' => $reason,
          'result' => 'BERHASIL',
        ]);
        return $revoked;
      });
    }
    catch (HttpException $error)
    {
      $this->recordRejected($actor, 'CUSTOMER_ACCOUNT_DEACTIVATED', (string) $accountId, $error);
      throw $error;
    }

    return [
      'outcome' => 'customerDeactivated',
      'accountId' => $accountId,
      'sessionsRevoked' => $sessionsRevoked,
      'detail' => $this->detail($actor, $accountId, false),
    ];
  }

  public function reactivate(array $actor, array $input): array
  {
    $accountId = self::positiveId($input['accountId'] ?? null, 'accountId', 'Akun pelanggan tidak valid.');
    if (($actor['peran'] ?? '') !== 'SUPERADMIN')
    {
      $error = new HttpException(403, 'ACCESS_DENIED', 'Hanya SuperAdmin yang dapat mengaktifkan kembali akun pelanggan.');
      $this->recordRejected($actor, 'CUSTOMER_ACCOUNT_REACTIVATED', (string) $accountId, $error);
      throw $error;
    }
    $reason = self::reasonText($input, 5, 500);
    $password = AuthInput::text($input, 'currentPassword', 128, false);
    $expectedVersion = array_key_exists('expectedVersion', $input) ? (string) $input['expectedVersion'] : null;

    try
    {
      $restoredStatus = $this->audit->run(function (PDO $connection, callable $record) use ($actor, $accountId, $reason, $password, $expectedVersion): string
      {
        $this->reauthenticateSuperAdmin($connection, (int) $actor['id'], $password);
        $account = $this->loadCustomerRow($accountId, true);
        if ($expectedVersion !== null && $expectedVersion !== '' && $expectedVersion !== (string) $account['versi_profil'])
        {
          throw new HttpException(409, 'ACCOUNT_CONFLICT', 'Status akun telah berubah. Muat ulang detail pelanggan sebelum melanjutkan.');
        }
        if (!in_array($account['status_akun'], ['DINONAKTIFKAN', 'DITANGGUHKAN'], true))
        {
          throw new HttpException(409, 'CUSTOMER_STATUS_CONFLICT', 'Akun pelanggan ini tidak dalam kondisi nonaktif atau ditangguhkan.');
        }
        $targetStatus = $this->resolveRestoredStatus($connection, $accountId);
        $update = $connection->prepare('UPDATE akun_pengguna
          SET status_akun = ?, alasan_penonaktifan = NULL, dinonaktifkan_oleh_akun_id = NULL,
            jumlah_gagal_login_berturut = 0, waktu_gagal_login_pertama = NULL, waktu_terkunci_hingga = NULL,
            versi_profil = versi_profil + 1
          WHERE id = ?');
        $update->execute([$targetStatus, $accountId]);
        $record([
          'actorId' => (int) $actor['id'],
          'role' => 'SUPERADMIN',
          'action' => 'CUSTOMER_ACCOUNT_REACTIVATED',
          'objectType' => 'akun_pengguna',
          'objectId' => (string) $accountId,
          'before' => ['status' => $account['status_akun']],
          'after' => ['status' => $targetStatus],
          'reason' => $reason,
          'result' => 'BERHASIL',
        ]);
        return $targetStatus;
      });
    }
    catch (HttpException $error)
    {
      $this->recordRejected($actor, 'CUSTOMER_ACCOUNT_REACTIVATED', (string) $accountId, $error);
      throw $error;
    }

    return [
      'outcome' => 'customerReactivated',
      'accountId' => $accountId,
      'restoredStatus' => $restoredStatus,
      'detail' => $this->detail($actor, $accountId, false),
    ];
  }

  public function anonymize(array $actor, array $input): array
  {
    $accountId = self::positiveId($input['accountId'] ?? null, 'accountId', 'Akun pelanggan tidak valid.');
    if (($actor['peran'] ?? '') !== 'SUPERADMIN')
    {
      $error = new HttpException(403, 'ACCESS_DENIED', 'Hanya SuperAdmin yang dapat menganonimkan akun pelanggan.');
      $this->recordRejected($actor, 'CUSTOMER_ANONYMIZED', (string) $accountId, $error);
      throw $error;
    }
    $phrase = is_string($input['confirmationPhrase'] ?? null) ? trim($input['confirmationPhrase']) : '';
    if ($phrase !== 'ANONIMKAN')
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Ketik ANONIMKAN persis untuk mengonfirmasi anonimisasi.',
        ['field' => 'confirmationPhrase']);
    }
    try
    {
      $result = $this->deletion->anonymize($actor, [
        'accountId' => $accountId,
        'reason' => $input['reason'] ?? '',
        'currentPassword' => $input['currentPassword'] ?? '',
        'confirmed' => ($input['confirmed'] ?? false) === true,
        'expectedVersion' => $input['expectedVersion'] ?? null,
      ]);
    }
    catch (HttpException $error)
    {
      $this->recordRejected($actor, 'CUSTOMER_ANONYMIZED', (string) $accountId, $error);
      throw $error;
    }

    return [
      'outcome' => 'anonymized',
      ...$result,
      'detail' => $this->detail($actor, $accountId, false),
    ];
  }

  public function exportCsv(array $actor, array $input): array
  {
    if (($actor['peran'] ?? '') !== 'SUPERADMIN')
    {
      $error = new HttpException(403, 'ACCESS_DENIED', 'Hanya SuperAdmin yang dapat mengekspor data pelanggan.');
      $this->recordRejected($actor, 'CUSTOMER_DATA_EXPORTED', 'EXPORT', $error);
      throw $error;
    }
    $reason = self::reasonText($input, 5, 500);
    $password = AuthInput::text($input, 'currentPassword', 128, false);
    $filters = $this->parseListFilters($input);
    $window = $this->thirtyDayWindow();

    try
    {
      return $this->audit->run(function (PDO $connection, callable $record) use ($actor, $password, $reason, $filters, $window): array
      {
        $this->reauthenticateSuperAdmin($connection, (int) $actor['id'], $password);
        $countResult = $this->queryCustomerRows($filters, $window, false);
        if ($countResult['total'] === 0)
        {
          throw new HttpException(409, 'EXPORT_EMPTY', 'Tidak ada data pelanggan sesuai filter untuk diekspor.');
        }
        if ($countResult['total'] > self::MAX_EXPORT_ROWS)
        {
          throw new HttpException(422, 'EXPORT_TOO_LARGE', 'Hasil filter melebihi batas ekspor 5.000 baris. Persempit filter terlebih dahulu.');
        }
        $rows = $this->queryCustomerRows($filters, $window, true, self::MAX_EXPORT_ROWS, 0)['rows'];
        $lines = [
          self::csvRow([
            'ID pelanggan',
            'Nama',
            'Telepon',
            'Email tersamarkan',
            'Status akun',
            'Jumlah pesanan',
            'Pembayaran bersih IDR',
            'Tanggal bergabung WIB',
          ]),
        ];
        foreach ($rows as $row)
        {
          $item = $this->formatListRow($row);
          $joinedWib = $row['dibuat_pada']
            ? (new DateTimeImmutable($row['dibuat_pada'], new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('Asia/Jakarta'))
                ->format('Y-m-d')
            : '';
          $lines[] = self::csvRow([
            $item['code'],
            $item['name'],
            $item['phone'],
            $item['maskedEmail'],
            self::STATUS_LABELS[$item['status']] ?? $item['status'],
            (string) $item['orderCount'],
            (string) $item['netPaidRupiah'],
            $joinedWib,
          ]);
        }
        $csv = "\xEF\xBB\xBF" . implode("\r\n", $lines);
        $record([
          'actorId' => (int) $actor['id'],
          'role' => 'SUPERADMIN',
          'action' => 'CUSTOMER_DATA_EXPORTED',
          'objectType' => 'akun_pengguna',
          'objectId' => 'EXPORT',
          'after' => [
            'rowCount' => count($rows),
            'segment' => $filters['segment'],
            'status' => $filters['status'],
            'sort' => $filters['sort'],
            'hasSearch' => $filters['search'] !== '',
          ],
          'reason' => $reason,
          'result' => 'BERHASIL',
        ]);
        return [
          'outcome' => 'exported',
          'filename' => 'rylva-pelanggan-' . DeliverySchedule::now()->format('Ymd-His') . '.csv',
          'csv' => $csv,
          'rowCount' => count($rows),
          'exportedAt' => gmdate(DATE_ATOM),
          'isPreview' => false,
        ];
      });
    }
    catch (HttpException $error)
    {
      $this->recordRejected($actor, 'CUSTOMER_DATA_EXPORTED', 'EXPORT', $error);
      throw $error;
    }
  }

  private function parseListFilters(array $input): array
  {
    $search = is_string($input['search'] ?? null) ? trim($input['search']) : '';
    if (mb_strlen($search) > 100 || !mb_check_encoding($search, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $search) === 1)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Kata kunci pencarian tidak valid.', ['field' => 'search']);
    }
    $segment = is_string($input['segment'] ?? null) ? $input['segment'] : 'all';
    if (!in_array($segment, ['all', 'recent', 'new', 'attention'], true))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Segmen filter pelanggan tidak valid.', ['field' => 'segment']);
    }
    $status = is_string($input['status'] ?? null) ? $input['status'] : 'all';
    if ($status !== 'all' && !isset(self::UI_TO_STATUS[$status]))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Status akun filter tidak valid.', ['field' => 'status']);
    }
    $sort = is_string($input['sort'] ?? null) ? $input['sort'] : 'attention';
    if (!in_array($sort, ['attention', 'name', 'newest', 'lastOrder'], true))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Urutan daftar pelanggan tidak valid.', ['field' => 'sort']);
    }
    $pageRaw = $input['page'] ?? 1;
    $page = is_scalar($pageRaw) && preg_match('/^[1-9][0-9]{0,6}$/D', (string) $pageRaw) === 1 ? (int) $pageRaw : 1;
    return [
      'search' => $search,
      'segment' => $segment,
      'status' => $status,
      'sort' => $sort,
      'page' => $page,
    ];
  }

  private function thirtyDayWindow(): array
  {
    $today = DeliverySchedule::now()->setTime(0, 0, 0);
    $start = $today->modify('-29 days');
    $endExclusive = $today->modify('+1 day');
    return [
      'startDate' => $start->format('Y-m-d'),
      'endDate' => $today->format('Y-m-d'),
      'startUtc' => $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
      'endUtc' => $endExclusive->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
    ];
  }

  private function computeSummary(array $window): array
  {
    $openCases = $this->openCasesSql('a.id');
    $openNotes = $this->openNotesSql('a.id');
    $sql = "SELECT
      COUNT(*) AS allCount,
      COALESCE(SUM(CASE WHEN EXISTS (
        SELECT 1 FROM pesanan p WHERE p.akun_pengguna_id = a.id AND p.dibuat_pada >= ? AND p.dibuat_pada < ?
      ) THEN 1 ELSE 0 END), 0) AS recentCount,
      COALESCE(SUM(CASE WHEN a.dibuat_pada >= ? AND a.dibuat_pada < ? THEN 1 ELSE 0 END), 0) AS newCount,
      COALESCE(SUM(CASE WHEN (($openCases) + ($openNotes)) > 0 THEN 1 ELSE 0 END), 0) AS attentionCount
      FROM akun_pengguna a
      WHERE a.peran = 'CUSTOMER'";
    $statement = $this->connection->prepare($sql);
    $statement->execute([$window['startUtc'], $window['endUtc'], $window['startUtc'], $window['endUtc']]);
    $row = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
      'all' => (int) ($row['allCount'] ?? 0),
      'recent' => (int) ($row['recentCount'] ?? 0),
      'new' => (int) ($row['newCount'] ?? 0),
      'attention' => (int) ($row['attentionCount'] ?? 0),
    ];
  }

  private function queryCustomerRows(array $filters, array $window, bool $fetchRows, int $limit = self::PAGE_SIZE, int $offset = 0): array
  {
    $where = ["a.peran = 'CUSTOMER'"];
    $values = [];
    $openCases = $this->openCasesSql('a.id');
    $openNotes = $this->openNotesSql('a.id');

    if ($filters['status'] !== 'all')
    {
      $where[] = 'a.status_akun = ?';
      $values[] = self::UI_TO_STATUS[$filters['status']];
    }
    if ($filters['segment'] === 'recent')
    {
      $where[] = 'EXISTS (SELECT 1 FROM pesanan p WHERE p.akun_pengguna_id = a.id AND p.dibuat_pada >= ? AND p.dibuat_pada < ?)';
      array_push($values, $window['startUtc'], $window['endUtc']);
    }
    elseif ($filters['segment'] === 'new')
    {
      $where[] = 'a.dibuat_pada >= ? AND a.dibuat_pada < ?';
      array_push($values, $window['startUtc'], $window['endUtc']);
    }
    elseif ($filters['segment'] === 'attention')
    {
      $where[] = "(($openCases) + ($openNotes)) > 0";
    }

    if ($filters['search'] !== '')
    {
      $needle = $this->contains($filters['search']);
      $searchParts = [
        "a.nama_lengkap LIKE ? ESCAPE '!'",
        "a.email LIKE ? ESCAPE '!'",
        "COALESCE(a.nomor_telepon, '') LIKE ? ESCAPE '!'",
        "EXISTS (SELECT 1 FROM pesanan ps WHERE ps.akun_pengguna_id = a.id AND ps.nomor_pesanan LIKE ? ESCAPE '!')",
        "EXISTS (SELECT 1 FROM komplain ks WHERE ks.akun_pengguna_id = a.id AND ks.nomor_tiket_komplain LIKE ? ESCAPE '!')",
      ];
      array_push($values, $needle, $needle, $needle, $needle, $needle);
      if (preg_match('/^(?:PLG-)?0*([1-9][0-9]{0,17})$/iD', $filters['search'], $idMatch) === 1)
      {
        $searchParts[] = 'a.id = ?';
        $values[] = (int) $idMatch[1];
      }
      $digits = preg_replace('/\D+/', '', $filters['search']);
      if (strlen($digits) >= 4)
      {
        $searchParts[] = "REPLACE(REPLACE(REPLACE(COALESCE(a.nomor_telepon, ''), '-', ''), ' ', ''), '+', '') LIKE ? ESCAPE '!'";
        $values[] = $this->contains($digits);
      }
      $where[] = '(' . implode(' OR ', $searchParts) . ')';
    }

    $whereSql = implode(' AND ', $where);
    if (!$fetchRows)
    {
      $count = $this->connection->prepare("SELECT COUNT(*) FROM akun_pengguna a WHERE $whereSql");
      $count->execute($values);
      return ['total' => (int) $count->fetchColumn(), 'rows' => []];
    }

    $deletionSelect = $this->deletion->available() ? 'a.waktu_permintaan_penghapusan' : 'NULL AS waktu_permintaan_penghapusan';
    $orderBy = match ($filters['sort'])
    {
      'name' => 'a.nama_lengkap ASC, a.id ASC',
      'newest' => 'a.dibuat_pada DESC, a.id DESC',
      'lastOrder' => 'lastOrderAt DESC, a.nama_lengkap ASC, a.id ASC',
      default => 'attentionCount DESC, a.nama_lengkap ASC, a.id ASC',
    };
    $sql = "SELECT
      a.id,
      a.nama_lengkap,
      a.email,
      a.nomor_telepon,
      a.status_akun,
      a.dibuat_pada,
      $deletionSelect,
      (SELECT COUNT(*) FROM pesanan po WHERE po.akun_pengguna_id = a.id) AS orderCount,
      (SELECT MAX(po.dibuat_pada) FROM pesanan po WHERE po.akun_pengguna_id = a.id) AS lastOrderAt,
      COALESCE((
        SELECT SUM(GREATEST(
          CASE
            WHEN po.status_pembayaran IN ('BERHASIL', 'REFUND_DIPROSES', 'DIKEMBALIKAN_SEBAGIAN', 'DIKEMBALIKAN_PENUH')
            THEN CAST(po.total_tagihan_rupiah AS SIGNED)
            ELSE 0
          END - COALESCE((
            SELECT SUM(CAST(rf.total_nominal_refund_rupiah AS SIGNED))
            FROM pengembalian_dana rf
            WHERE rf.pesanan_id = po.id AND rf.status_refund = 'BERHASIL'
          ), 0),
          0
        ))
        FROM pesanan po WHERE po.akun_pengguna_id = a.id
      ), 0) AS netPaidRupiah,
      (($openCases) + ($openNotes)) AS attentionCount
      FROM akun_pengguna a
      WHERE $whereSql
      ORDER BY $orderBy
      LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset);
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return ['total' => 0, 'rows' => $statement->fetchAll(PDO::FETCH_ASSOC)];
  }

  private function formatListRow(array $row): array
  {
    $id = (int) $row['id'];
    $rawStatus = (string) $row['status_akun'];
    return [
      'id' => $id,
      'code' => self::customerCode($id),
      'name' => (string) $row['nama_lengkap'],
      'phone' => (string) ($row['nomor_telepon'] ?? ''),
      'maskedEmail' => self::maskEmail((string) ($row['email'] ?? ''), $rawStatus),
      'status' => self::STATUS_TO_UI[$rawStatus] ?? 'inactive',
      'joinedAt' => self::utc($row['dibuat_pada']),
      'orderCount' => (int) ($row['orderCount'] ?? 0),
      'lastOrderAt' => self::utc($row['lastOrderAt'] ?? null),
      'netPaidRupiah' => max(0, (int) ($row['netPaidRupiah'] ?? 0)),
      'attentionCount' => (int) ($row['attentionCount'] ?? 0),
      'deletionRequested' => ($row['waktu_permintaan_penghapusan'] ?? null) !== null && $rawStatus !== 'DIANONIMKAN',
    ];
  }

  private function loadCustomerRow(int $accountId, bool $forUpdate): array
  {
    $sql = "SELECT * FROM akun_pengguna WHERE id = ? AND peran = 'CUSTOMER'" . ($forUpdate ? ' FOR UPDATE' : '');
    $read = $this->connection->prepare($sql);
    $read->execute([$accountId]);
    $row = $read->fetch(PDO::FETCH_ASSOC);
    if ($row === false)
    {
      throw new HttpException(404, 'CUSTOMER_NOT_FOUND', 'Akun pelanggan tidak ditemukan.');
    }
    return $row;
  }

  private function loadOrders(int $accountId): array
  {
    $sql = "SELECT
      o.id,
      o.nomor_pesanan,
      o.status_pesanan,
      o.status_pembayaran,
      o.metode_pembayaran_utama,
      o.status_adalah_cod,
      o.total_tagihan_rupiah,
      o.tanggal_pengiriman,
      o.dibuat_pada,
      COALESCE(s.status_pengiriman, 'BELUM_DISERAHKAN') AS status_pengiriman,
      COALESCE((
        SELECT SUM(r.total_nominal_refund_rupiah)
        FROM pengembalian_dana r
        WHERE r.pesanan_id = o.id AND r.status_refund = 'BERHASIL'
      ), 0) AS refund_berhasil_rupiah
      FROM pesanan o
      LEFT JOIN pengiriman s ON s.id = (
        SELECT latest.id FROM pengiriman latest
        WHERE latest.pesanan_id = o.id
        ORDER BY latest.nomor_urut_pengiriman DESC, latest.id DESC LIMIT 1
      )
      WHERE o.akun_pengguna_id = ?
      ORDER BY o.dibuat_pada DESC, o.id DESC";
    $read = $this->connection->prepare($sql);
    $read->execute([$accountId]);
    $rows = $read->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === [])
    {
      return [];
    }
    $orderIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $itemQuery = $this->connection->prepare("SELECT pesanan_id, nama_produk_snapshot, nama_varian_snapshot
      FROM item_pesanan WHERE pesanan_id IN ($placeholders) ORDER BY id ASC");
    $itemQuery->execute($orderIds);
    $itemsByOrder = [];
    foreach ($itemQuery->fetchAll(PDO::FETCH_ASSOC) as $item)
    {
      $itemsByOrder[(int) $item['pesanan_id']][] = $item;
    }

    return array_map(static function (array $row) use ($itemsByOrder): array
    {
      $id = (int) $row['id'];
      $items = $itemsByOrder[$id] ?? [];
      $firstItem = $items[0] ?? null;
      $firstLabel = $firstItem === null ? 'Pesanan pelanggan'
        : trim($firstItem['nama_produk_snapshot'] . (!empty($firstItem['nama_varian_snapshot']) ? ' — ' . $firstItem['nama_varian_snapshot'] : ''));
      if (count($items) > 1)
      {
        $firstLabel .= ' + ' . (count($items) - 1) . ' item';
      }
      $paymentStatus = (string) $row['status_pembayaran'];
      $total = (int) $row['total_tagihan_rupiah'];
      $paid = in_array($paymentStatus, ['BERHASIL', 'REFUND_DIPROSES', 'DIKEMBALIKAN_SEBAGIAN', 'DIKEMBALIKAN_PENUH'], true) ? $total : 0;
      $refund = min($total, (int) $row['refund_berhasil_rupiah']);
      $isCod = (int) $row['status_adalah_cod'] === 1 || $row['metode_pembayaran_utama'] === 'COD';
      $methodLabel = $isCod && $paymentStatus === 'MENUNGGU'
        ? 'COD / UNPAID'
        : (self::METHOD_LABELS[$row['metode_pembayaran_utama']] ?? $row['metode_pembayaran_utama']);
      $orderStatus = (string) $row['status_pesanan'];
      $shippingStatus = (string) $row['status_pengiriman'];
      return [
        'id' => $id,
        'reference' => (string) $row['nomor_pesanan'],
        'createdAt' => self::utc($row['dibuat_pada']),
        'deliveryDate' => $row['tanggal_pengiriman'],
        'itemSummary' => $firstLabel,
        'totalRupiah' => $total,
        'paidRupiah' => $paid,
        'refundRupiah' => $refund,
        'orderStatus' => $orderStatus,
        'orderStatusLabel' => self::ORDER_LABELS[$orderStatus] ?? $orderStatus,
        'paymentStatus' => $paymentStatus,
        'paymentStatusLabel' => self::PAYMENT_LABELS[$paymentStatus] ?? $paymentStatus,
        'shippingStatus' => $shippingStatus,
        'shippingStatusLabel' => self::SHIPPING_LABELS[$shippingStatus] ?? $shippingStatus,
        'methodLabel' => $methodLabel,
        'active' => !in_array($orderStatus, ['SELESAI', 'DIBATALKAN'], true),
      ];
    }, $rows);
  }

  private function loadOpenCases(int $accountId): array
  {
    $cases = [];
    $phRead = $this->connection->prepare("SELECT o.nomor_pesanan, o.kode_perlu_penanganan,
      COALESCE(owner.nama_lengkap, 'Belum ditugaskan') AS owner_name
      FROM pesanan o
      LEFT JOIN akun_pengguna owner ON owner.id = o.pemilik_penanganan_akun_id
      WHERE o.akun_pengguna_id = ? AND o.status_pesanan = 'PERLU_PENANGANAN'
      ORDER BY o.dibuat_pada DESC, o.id DESC");
    $phRead->execute([$accountId]);
    foreach ($phRead->fetchAll(PDO::FETCH_ASSOC) as $row)
    {
      $code = (string) ($row['kode_perlu_penanganan'] ?? 'PH_07');
      [$title, $description] = self::PH_DESCRIPTIONS[$code] ?? self::PH_DESCRIPTIONS['PH_07'];
      $cases[] = [
        'kind' => 'handling',
        'badgeLabel' => 'Penanganan pesanan',
        'tone' => 'warning',
        'code' => str_replace('_', '-', $code),
        'orderReference' => (string) $row['nomor_pesanan'],
        'title' => $title,
        'description' => $description,
        'owner' => (string) $row['owner_name'],
      ];
    }

    $complaintRead = $this->connection->prepare("SELECT k.nomor_tiket_komplain, k.kategori_komplain,
      k.status_komplain, k.jumlah_pengajuan_banding, k.deskripsi_keluhan, o.nomor_pesanan,
      COALESCE(handler.nama_lengkap, 'Tim Operasional') AS owner_name
      FROM komplain k
      JOIN pesanan o ON o.id = k.pesanan_id
      LEFT JOIN akun_pengguna handler ON handler.id = COALESCE(k.pemutus_banding_superadmin_id, k.diputuskan_oleh_akun_id)
      WHERE k.akun_pengguna_id = ? AND k.status_komplain NOT IN ('SELESAI', 'DITOLAK')
      ORDER BY k.dibuat_pada DESC, k.id DESC");
    $complaintRead->execute([$accountId]);
    foreach ($complaintRead->fetchAll(PDO::FETCH_ASSOC) as $row)
    {
      $statusLabel = OrderComplaints::statusLabel($row['status_komplain'], (int) $row['jumlah_pengajuan_banding']);
      $categoryLabel = self::COMPLAINT_CATEGORIES[$row['kategori_komplain']] ?? $row['kategori_komplain'];
      $overdue = $row['status_komplain'] === 'DIESKALASI' && (int) $row['jumlah_pengajuan_banding'] === 0;
      $cases[] = [
        'kind' => 'complaint',
        'badgeLabel' => $statusLabel ?: 'Komplain terbuka',
        'tone' => $overdue || $row['status_komplain'] === 'DIAJUKAN' ? 'critical' : 'warning',
        'code' => (string) $row['nomor_tiket_komplain'],
        'orderReference' => (string) $row['nomor_pesanan'],
        'title' => 'Komplain: ' . $categoryLabel,
        'description' => mb_strimwidth(trim((string) $row['deskripsi_keluhan']), 0, 220, '…'),
        'owner' => $overdue ? 'SuperAdmin (eskalasi tenggat)' : (string) $row['owner_name'],
      ];
    }
    return $cases;
  }

  private function loadAddresses(int $accountId): array
  {
    $read = $this->connection->prepare('SELECT id, label_alamat, nama_penerima, nomor_telepon_penerima,
      alamat_lengkap, kelurahan, kecamatan, kota_kabupaten, provinsi, kode_pos, patokan_lokasi,
      titik_lintang, titik_bujur, status_alamat_utama
      FROM alamat_pengguna
      WHERE akun_pengguna_id = ? AND status_aktif = 1
      ORDER BY status_alamat_utama DESC, diperbarui_pada DESC, id DESC');
    $read->execute([$accountId]);
    return array_map(static function (array $row): array
    {
      $parts = array_values(array_filter([
        trim((string) $row['alamat_lengkap']),
        trim((string) $row['kelurahan']),
        trim((string) $row['kecamatan']),
        trim((string) $row['kota_kabupaten']),
        trim((string) $row['provinsi']),
        trim((string) $row['kode_pos']),
      ], static fn (string $part): bool => $part !== '' && $part !== '00000'));
      return [
        'id' => (int) $row['id'],
        'label' => (string) $row['label_alamat'],
        'recipient' => (string) $row['nama_penerima'],
        'phone' => (string) $row['nomor_telepon_penerima'],
        'formattedAddress' => implode(', ', $parts),
        'city' => (string) $row['kota_kabupaten'],
        'instructions' => trim((string) ($row['patokan_lokasi'] ?? '')) ?: 'Tidak ada catatan patokan.',
        'primary' => (int) $row['status_alamat_utama'] === 1,
        'hasCoordinates' => $row['titik_lintang'] !== null && $row['titik_bujur'] !== null,
      ];
    }, $read->fetchAll(PDO::FETCH_ASSOC));
  }

  private function loadNotes(int $accountId): array
  {
    if (!$this->notesAvailable())
    {
      return [];
    }
    $read = $this->connection->prepare('SELECT n.id, n.isi_catatan, n.perlu_tindak_lanjut,
      n.sudah_ditindaklanjuti, n.hasil_tindak_lanjut, n.waktu_diselesaikan, n.status_dianonimkan, n.dibuat_pada,
      author.nama_lengkap AS author_name, resolver.nama_lengkap AS resolver_name
      FROM catatan_pelanggan n
      LEFT JOIN akun_pengguna author ON author.id = n.penulis_akun_id
      LEFT JOIN akun_pengguna resolver ON resolver.id = n.diselesaikan_oleh_akun_id
      WHERE n.akun_pelanggan_id = ?
      ORDER BY n.dibuat_pada DESC, n.id DESC');
    $read->execute([$accountId]);
    return array_map(static fn (array $row): array => [
      'id' => (int) $row['id'],
      'code' => 'CT-' . str_pad((string) $row['id'], 3, '0', STR_PAD_LEFT),
      'text' => (string) $row['isi_catatan'],
      'followup' => (int) $row['perlu_tindak_lanjut'] === 1,
      'resolved' => (int) $row['sudah_ditindaklanjuti'] === 1,
      'resolution' => $row['hasil_tindak_lanjut'],
      'actorName' => (string) ($row['author_name'] ?? 'Staf RylVa'),
      'resolvedByName' => $row['resolver_name'],
      'createdAt' => self::utc($row['dibuat_pada']),
      'resolvedAt' => self::utc($row['waktu_diselesaikan']),
      'anonymized' => (int) $row['status_dianonimkan'] === 1,
    ], $read->fetchAll(PDO::FETCH_ASSOC));
  }

  private function loadActivities(array $actor, int $accountId): array
  {
    $values = [(string) $accountId];
    $scopeFilter = '';
    if ($actor['peran'] === 'ADMIN')
    {
      $scopeFilter = ' AND l.pelaku_akun_id = ?';
      $values[] = (int) $actor['id'];
    }
    $sql = "SELECT l.id, l.waktu_kejadian, l.pelaku_akun_id, l.peran_pelaku, l.jenis_pelaku,
      l.kode_tindakan, l.alasan_tindakan, l.hasil_tindakan, l.nilai_sesudah_json, a.nama_lengkap
      FROM vw_log_audit l
      LEFT JOIN akun_pengguna a ON a.id = l.pelaku_akun_id
      WHERE l.jenis_objek = 'akun_pengguna' AND l.id_objek = ? $scopeFilter
      ORDER BY l.id DESC
      LIMIT 50";
    $read = $this->connection->prepare($sql);
    $read->execute($values);
    return array_map(static function (array $row): array
    {
      $code = (string) $row['kode_tindakan'];
      $label = self::AUDIT_LABELS[$code] ?? ucfirst(strtolower(str_replace('_', ' ', $code)));
      $detail = trim((string) ($row['alasan_tindakan'] ?? ''));
      if ($detail === '')
      {
        $after = is_string($row['nilai_sesudah_json']) ? json_decode($row['nilai_sesudah_json'], true) : null;
        if ($code === 'CUSTOMER_DETAIL_VIEWED')
        {
          $detail = 'Detail pelanggan dibuka untuk operasional.';
        }
        elseif ($code === 'CUSTOMER_NOTE_ADDED')
        {
          $detail = !empty($after['followup']) ? 'Ditandai untuk tindak lanjut.' : 'Catatan internal.';
        }
        elseif ($code === 'CUSTOMER_DELETION_REQUESTED')
        {
          $detail = 'Pelanggan meminta peninjauan penghapusan akun.';
        }
        elseif (($row['hasil_tindakan'] ?? '') === 'DITOLAK')
        {
          $detail = 'Tindakan ditolak oleh validasi server.';
        }
        else
        {
          $detail = 'Tercatat pada audit log sistem.';
        }
      }
      return [
        'id' => (int) $row['id'],
        'action' => $code,
        'label' => $label,
        'detail' => $detail,
        'result' => (string) $row['hasil_tindakan'],
        'actorName' => (string) ($row['nama_lengkap'] ?? $row['jenis_pelaku']),
        'actorRole' => (string) $row['peran_pelaku'],
        'at' => self::utc($row['waktu_kejadian']),
      ];
    }, $read->fetchAll(PDO::FETCH_ASSOC));
  }

  private function resolveRestoredStatus(PDO $connection, int $accountId): string
  {
    $read = $connection->prepare("SELECT nilai_sebelum_json FROM vw_log_audit
      WHERE jenis_objek = 'akun_pengguna' AND id_objek = ?
        AND kode_tindakan = 'CUSTOMER_ACCOUNT_DEACTIVATED' AND hasil_tindakan = 'BERHASIL'
      ORDER BY id DESC LIMIT 1");
    $read->execute([(string) $accountId]);
    $json = $read->fetchColumn();
    if (is_string($json) && $json !== '')
    {
      $before = json_decode($json, true);
      if (($before['status'] ?? '') === 'BELUM_TERVERIFIKASI')
      {
        return 'BELUM_TERVERIFIKASI';
      }
    }
    return 'AKTIF';
  }

  private function reauthenticateSuperAdmin(PDO $connection, int $actorId, string $password): void
  {
    $verify = $connection->prepare("SELECT hash_kata_sandi FROM akun_pengguna WHERE id = ?
      AND peran = 'SUPERADMIN' AND status_akun = 'AKTIF' AND status_mfa_aktif = 1 FOR UPDATE");
    $verify->execute([$actorId]);
    $hash = $verify->fetchColumn();
    if (!is_string($hash) || !(new PasswordHasher())->verify($password, $hash))
    {
      throw new HttpException(401, 'REAUTHENTICATION_REQUIRED', 'Konfirmasikan kata sandi SuperAdmin Anda.');
    }
  }

  private function recordRejected(array $actor, string $action, string $objectId, HttpException $error): void
  {
    if ($error->errorCode === 'AUDIT_BUSY' || !isset($actor['id']))
    {
      return;
    }
    $role = in_array($actor['peran'] ?? '', ['ADMIN', 'SUPERADMIN'], true) ? $actor['peran'] : 'ADMIN';
    $this->audit->recordBestEffort([
      'actorId' => (int) $actor['id'],
      'role' => $role,
      'action' => $action,
      'objectType' => 'akun_pengguna',
      'objectId' => $objectId,
      'after' => ['code' => $error->errorCode],
      'result' => 'DITOLAK',
    ]);
  }

  private function openCasesSql(string $accountColumn): string
  {
    return "(SELECT COUNT(*) FROM pesanan pc WHERE pc.akun_pengguna_id = $accountColumn AND pc.status_pesanan = 'PERLU_PENANGANAN')"
      . " + (SELECT COUNT(*) FROM komplain kc WHERE kc.akun_pengguna_id = $accountColumn AND kc.status_komplain NOT IN ('SELESAI', 'DITOLAK'))";
  }

  private function openNotesSql(string $accountColumn): string
  {
    if (!$this->notesAvailable())
    {
      return '0';
    }
    return "(SELECT COUNT(*) FROM catatan_pelanggan nc WHERE nc.akun_pelanggan_id = $accountColumn"
      . ' AND nc.perlu_tindak_lanjut = 1 AND nc.sudah_ditindaklanjuti = 0 AND nc.status_dianonimkan = 0)';
  }

  private function rememberTableExists(): bool
  {
    if ($this->rememberTablePresent === null)
    {
      $this->rememberTablePresent = $this->tableExists('perangkat_pelanggan_diingat');
    }
    return $this->rememberTablePresent;
  }

  private function tableExists(string $tableName): bool
  {
    $read = $this->connection->prepare('SELECT COUNT(*) FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $read->execute([$tableName]);
    return (int) $read->fetchColumn() === 1;
  }

  private function permissions(string $role): array
  {
    $superadmin = $role === 'SUPERADMIN';
    return [
      'canDeactivate' => true,
      'canReactivate' => $superadmin,
      'canAnonymize' => $superadmin,
      'canAddNote' => $this->notesAvailable(),
      'canExport' => $superadmin,
    ];
  }

  private function requireStaff(array $actor): void
  {
    if (!isset($actor['id']) || !in_array($actor['peran'] ?? '', ['ADMIN', 'SUPERADMIN'], true))
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Akses manajemen pelanggan hanya tersedia untuk staf.');
    }
  }

  private function contains(string $value): string
  {
    return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value) . '%';
  }

  private static function positiveId(mixed $value, string $field, string $message): int
  {
    if (is_string($value) && preg_match('/^PLG-0*([1-9][0-9]{0,17})$/iD', trim($value), $match) === 1)
    {
      return (int) $match[1];
    }
    $id = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : '');
    if (preg_match('/^[1-9][0-9]{0,17}$/D', $id) !== 1)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', $message, ['field' => $field]);
    }
    return (int) $id;
  }

  private static function reasonText(array $input, int $min, int $max): string
  {
    $reason = AuthInput::text($input, 'reason', $max);
    if (mb_strlen($reason) < $min)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', "Alasan harus berisi {$min}–{$max} karakter.", ['field' => 'reason']);
    }
    return $reason;
  }

  private static function multilineText(array $input, string $field, int $min, int $max, string $message): string
  {
    $raw = $input[$field] ?? '';
    if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8'))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', $message, ['field' => $field]);
    }
    $normalized = trim(str_replace(["\r\n", "\r"], "\n", $raw));
    if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $normalized) === 1)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Teks mengandung karakter tidak valid.', ['field' => $field]);
    }
    $length = mb_strlen($normalized);
    if ($length < $min || $length > $max)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', $message, ['field' => $field]);
    }
    return $normalized;
  }

  public static function customerCode(int $id): string
  {
    return 'PLG-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
  }

  public static function maskEmail(string $email, string $status): string
  {
    if ($status === 'DIANONIMKAN' || $email === '' || !str_contains($email, '@'))
    {
      return '';
    }
    [$local, $domain] = explode('@', $email, 2);
    $prefix = mb_substr($local, 0, min(2, mb_strlen($local)));
    return $prefix . '***@' . $domain;
  }

  private static function csvRow(array $cells): string
  {
    return implode(',', array_map(static function (string $value): string
    {
      $safe = preg_match('/^[=+@\-\t\r]/', $value) === 1 ? "'" . $value : $value;
      return '"' . str_replace('"', '""', $safe) . '"';
    }, $cells));
  }

  private static function utc(?string $value): ?string
  {
    return $value === null ? null : str_replace(' ', 'T', $value) . 'Z';
  }
}
