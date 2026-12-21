<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers;

use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Notifications\BusinessNotifications;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Mail\NotificationLinks;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\SessionService;

final class NotificationController
{
  private const PAGE_SIZE = 15;
  private const CATEGORY = "CASE WHEN n.kode_notifikasi IN ('N_01','N_02','N_17','N_20') THEN 'security'
    WHEN n.kode_notifikasi IN ('N_13','N_14','N_15','N_18') THEN 'finance'
    WHEN n.kode_notifikasi = 'N_19' AND (n.tautan_tujuan_internal LIKE '/pages/public/%' OR n.judul_notifikasi LIKE 'Info toko%') THEN 'system'
    WHEN n.kode_notifikasi = 'N_19' AND n.tautan_tujuan_internal LIKE '/pages/staff/products.html%' THEN 'stock'
    WHEN n.kode_notifikasi IN ('N_19','N_16','N_03','N_04','N_05','N_06','N_07','N_08','N_09','N_10','N_11','N_12') THEN 'orders'
    ELSE 'system' END";
  private const ORDER_GROUP = "(n.tautan_tujuan_internal LIKE '/pages/customer/order-detail.html%'
    OR n.tautan_tujuan_internal LIKE '/pages/staff/orders-queue.html%'
    OR n.kode_notifikasi IN ('N_03','N_04','N_05','N_06','N_07','N_08','N_09','N_10','N_11','N_12','N_13','N_14','N_15','N_16'))";
  private const ATTENTION = "(n.kode_notifikasi IN ('N_07','N_10','N_16','N_18','N_19')
    OR (n.kode_notifikasi = 'N_13' AND n.judul_notifikasi = 'Refund diajukan'))";

  public function __construct(private readonly PDO $connection, private readonly string $baseUrl)
  {
  }

  public static function create(): self
  {
    return new self(DatabaseConnection::get(), AppConfig::get('APP_BASE_URL', ''));
  }

  public function handle(Request $request, bool $staff, bool $mark): Response
  {
    $session = new SessionService($this->connection, $staff ? 'STAF' : 'PELANGGAN');
    try
    {
      $account = $session->account();
      if ($mark)
      {
        CsrfTokenManager::validate($request, $_SESSION, $this->baseUrl);
      }
    }
    finally
    {
      $session->close();
    }
    $owner = (int) $account['id'];
    if ($mark)
    {
      if (strlen($request->body) > 4096)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Permintaan notifikasi terlalu panjang.');
      }
      $input = $request->jsonObject();
      if (!is_bool($input['read'] ?? null))
      {
        throw new HttpException(422, 'INVALID_NOTIFICATION', 'Pilih status baca yang valid.');
      }
      $this->mark($owner, $input);
      return Response::json(['ok' => true]);
    }
    if (($request->query['summary'] ?? null) === '1')
    {
      return Response::json(['counts' => $this->counts($owner)]);
    }
    return Response::json($this->page($owner, $request->query, $staff));
  }

  public function announce(Request $request): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    try
    {
      $actor = $session->account();
      if ($actor['peran'] !== 'SUPERADMIN')
      {
        throw new HttpException(403, 'ACCESS_DENIED', 'Pengumuman toko hanya dapat diterbitkan SuperAdmin.');
      }
      CsrfTokenManager::validate($request, $_SESSION, $this->baseUrl);
    }
    finally
    {
      $session->close();
    }
    if (strlen($request->body) > 4096)
    {
      throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Pengumuman terlalu panjang.');
    }
    $input = $request->jsonObject();
    $title = $input['title'] ?? null;
    $message = $input['message'] ?? null;
    $key = $input['key'] ?? null;
    if (!is_string($title) || !is_string($message) || !is_string($key) || mb_strlen(trim($title)) < 3
      || mb_strlen($title) > 100 || mb_strlen(trim($message)) < 5 || mb_strlen($message) > 400
      || preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $key) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $title . $message))
    {
      throw new HttpException(422, 'INVALID_ANNOUNCEMENT', 'Isi judul dan pesan pengumuman yang valid.');
    }
    (new AuditLogService($this->connection))->run(function (PDO $db, callable $audit) use ($actor, $title, $message, $key): void
    {
      $service = new BusinessNotifications($db);
      if ($service->rows("SELECT id FROM vw_log_audit WHERE kode_tindakan = 'STORE_ANNOUNCEMENT_PUBLISHED' AND id_objek = ? LIMIT 1", [$key]))
      {
        return;
      }
      $recipients = $service->rows("SELECT id, email, peran FROM akun_pengguna WHERE status_akun = 'AKTIF' ORDER BY id");
      foreach ($recipients as $recipient)
      {
        $target = $recipient['peran'] === 'CUSTOMER' ? '/pages/customer/account.html?section=notifications&group=system'
          : '/pages/staff/staff-notifications.html?group=system';
        $service->publish($recipient, 'store-announcement:' . $key, 'N_19', 'Info toko · ' . trim($title), trim($message), $target, false);
      }
      $audit(['actorId' => (int) $actor['id'], 'role' => 'SUPERADMIN', 'action' => 'STORE_ANNOUNCEMENT_PUBLISHED',
        'objectType' => 'notifikasi', 'objectId' => $key, 'after' => ['title' => trim($title), 'recipients' => count($recipients)]]);
    });
    return Response::json(['ok' => true]);
  }

  private function filter(int $owner, array $input): array
  {
    $where = 'n.akun_pengguna_id = ?';
    $values = [$owner];
    $category = $input['category'] ?? 'all';
    $status = $input['filter'] ?? 'all';
    $group = $input['group'] ?? 'all';
    $query = $input['q'] ?? '';
    if (!in_array($category, ['all', 'orders', 'stock', 'finance', 'security', 'system'], true)
      || !in_array($status, ['all', 'unread', 'read', 'attention'], true)
      || !in_array($group, ['all', 'orders', 'system'], true) || !is_string($query) || mb_strlen($query) > 100)
    {
      throw new HttpException(422, 'INVALID_NOTIFICATION_FILTER', 'Filter notifikasi tidak valid.');
    }
    if ($category !== 'all')
    {
      $where .= ' AND (' . self::CATEGORY . ') = ?';
      $values[] = $category;
    }
    if ($group !== 'all')
    {
      $where .= $group === 'orders' ? ' AND ' . self::ORDER_GROUP : ' AND NOT COALESCE(' . self::ORDER_GROUP . ', 0)';
    }
    if ($status === 'unread' || $status === 'read')
    {
      $where .= ' AND n.status_sudah_dibaca = ?';
      $values[] = $status === 'read' ? 1 : 0;
    }
    elseif ($status === 'attention')
    {
      $where .= ' AND ' . self::ATTENTION;
    }
    if (trim($query) !== '')
    {
      $where .= ' AND (LOCATE(?, n.judul_notifikasi) > 0 OR LOCATE(?, n.isi_ringkasan) > 0)';
      $values[] = trim($query);
      $values[] = trim($query);
    }
    return [$where, $values];
  }

  private function counts(int $owner): array
  {
    $stats = $this->connection->prepare('SELECT COUNT(*) AS total,
      COALESCE(SUM(n.status_sudah_dibaca = 0), 0) AS unread,
      COALESCE(SUM(n.status_sudah_dibaca = 0 AND COALESCE(' . self::ORDER_GROUP . ', 0)), 0) AS unreadOrders,
      COALESCE(SUM(n.status_sudah_dibaca = 0 AND NOT COALESCE(' . self::ORDER_GROUP . ', 0)), 0) AS unreadSystem,
      COALESCE(SUM(' . self::ATTENTION . '), 0) AS attention
      FROM notifikasi n WHERE n.akun_pengguna_id = ?');
    $stats->execute([$owner]);
    return array_map('intval', $stats->fetch(PDO::FETCH_ASSOC));
  }

  private function page(int $owner, array $input, bool $staff): array
  {
    [$where, $values] = $this->filter($owner, $input);
    $counts = $this->counts($owner);
    $count = $this->connection->prepare('SELECT COUNT(*) FROM notifikasi n WHERE ' . $where);
    $count->execute($values);
    $total = (int) $count->fetchColumn();
    $pageInput = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
    $page = min($pageInput, max(1, (int) ceil($total / self::PAGE_SIZE)));
    $offset = ($page - 1) * self::PAGE_SIZE;
    $sort = ($input['sort'] ?? '') === 'attention' ? self::ATTENTION . ' DESC, ' : '';
    $statement = $this->connection->prepare('SELECT n.id, n.judul_notifikasi, n.isi_ringkasan, n.tautan_tujuan_internal,
      n.status_sudah_dibaca, n.dibuat_pada, n.kanal_notifikasi, n.status_kirim, q.status_pengiriman_pesan, q.kanal_pengiriman,
      ' . self::CATEGORY . ' AS category, ' . self::ATTENTION . ' AS attention
      FROM notifikasi n LEFT JOIN antrean_keluar q ON q.id = n.antrean_keluar_id WHERE ' . $where
      . ' ORDER BY ' . $sort . 'n.dibuat_pada DESC, n.id DESC LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset);
    $statement->execute($values);
    $items = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row)
    {
      $target = NotificationLinks::internal($row['tautan_tujuan_internal']);
      if ($target !== null && ($staff ? str_starts_with($target, '/pages/customer/')
        : !(str_starts_with($target, '/pages/customer/') || str_starts_with($target, '/pages/public/'))))
      {
        $target = null;
      }
      $items[] = ['id' => (string) $row['id'], 'title' => $row['judul_notifikasi'], 'description' => $row['isi_ringkasan'],
        'target' => $target, 'read' => (bool) $row['status_sudah_dibaca'], 'category' => $row['category'],
        'attention' => (bool) $row['attention'], 'at' => str_replace(' ', 'T', $row['dibuat_pada']) . 'Z',
        'delivery' => $row['status_pengiriman_pesan'] ?? $row['status_kirim'],
        'email' => ($row['kanal_pengiriman'] ?? $row['kanal_notifikasi']) === 'EMAIL'];
    }
    return ['items' => $items, 'counts' => $counts, 'total' => $total, 'page' => $page, 'pageSize' => self::PAGE_SIZE];
  }

  private function mark(int $owner, array $input): void
  {
    if (($input['all'] ?? false) === true)
    {
      [$where, $values] = $this->filter($owner, $input);
    }
    else
    {
      $id = $input['id'] ?? null;
      if ((!is_string($id) && !is_int($id)) || preg_match('/^[1-9][0-9]{0,18}$/D', (string) $id) !== 1)
      {
        throw new HttpException(422, 'INVALID_NOTIFICATION', 'Notifikasi tidak valid.');
      }
      $where = 'n.akun_pengguna_id = ? AND n.id = ?';
      $values = [$owner, $id];
    }
    $read = $input['read'] ? 1 : 0;
    $this->connection->prepare('UPDATE notifikasi n SET status_sudah_dibaca = ?,
      waktu_dibaca = IF(? = 1, COALESCE(waktu_dibaca, UTC_TIMESTAMP()), NULL) WHERE ' . $where)
      ->execute([$read, $read, ...$values]);
  }
}
