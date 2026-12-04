<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Customer;

use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\PublicCatalogRepository;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Database\TransactionManager;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class WishlistController
{
  private const LIST_NAME = 'Favorit Saya';

  public function __construct(private readonly PDO $connection, private readonly array $settings)
  {
  }

  public static function create(): self
  {
    return new self(DatabaseConnection::get(), [
      ...require dirname(__DIR__, 4) . '/config/security.php', 'baseUrl' => AppConfig::get('APP_BASE_URL')
    ]);
  }

  public function handle(Request $request, string $action): Response
  {
    $session = new SessionService($this->connection, 'PELANGGAN');
    try
    {
      $session->start();
      $owner = isset($_SESSION['accountId']) ? (int) $session->account()['id'] : null;
      if ($action === 'read')
      {
        $token = CsrfTokenManager::issue($_SESSION);
        $session->close();
        return Response::json(['owner' => $owner === null ? null : (string) $owner,
          'items' => $owner === null ? [] : $this->items($owner), 'csrfToken' => $token]);
      }
      if ($owner === null)
      {
        throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Masuk kembali untuk menyimpan Wishlist.');
      }
      CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
    }
    finally
    {
      $session->close();
    }

    $rate = (new MySqlRateLimiter($this->connection, $this->settings['sessionSecret']))
      ->consume('RL-15', 'wishlist:' . $owner . ':' . ClientIpResolver::resolve(), 120, 60);
    if (!$rate['allowed'])
    {
      throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak perubahan Wishlist. Coba lagi sebentar.',
        [], ['Retry-After' => (string) $rate['retryAfter']]);
    }
    if (strlen($request->body) > 32768)
    {
      throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Isi Wishlist terlalu panjang.');
    }
    $input = $request->jsonObject();
    if (($input['owner'] ?? null) !== (string) $owner)
    {
      throw new HttpException(409, 'WISHLIST_SESSION_CHANGED', 'Akun berubah. Muat ulang Wishlist.');
    }
    if ($action === 'merge')
    {
      TaxonomyInput::fields($input, ['owner', 'items']);
      $ids = $input['items'] ?? null;
      if (!is_array($ids) || !array_is_list($ids) || count($ids) > 100)
      {
        TaxonomyInput::fail('Pilih maksimal 100 produk sementara untuk digabung sekaligus.');
      }
      $products = array_unique(array_map(TaxonomyInput::id(...), $ids));
      return Response::json($this->save($owner, $products, true, true));
    }
    TaxonomyInput::fields($input, ['owner', 'productId', 'desired']);
    if (!is_bool($input['desired'] ?? null))
    {
      TaxonomyInput::fail('Tindakan Wishlist tidak valid.');
    }
    return Response::json($this->save($owner, [TaxonomyInput::id($input['productId'] ?? null)], $input['desired'], false));
  }

  private function save(int $owner, array $products, bool $desired, bool $merge): array
  {
    return (new TransactionManager($this->connection))->run(function () use ($owner, $products, $desired, $merge): array
    {
      // The list row serializes writes because NULL variant ids do not enforce uniqueness in MySQL.
      $this->connection->prepare('INSERT INTO daftar_keinginan (akun_pengguna_id, nama_daftar) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE id = id')->execute([$owner, self::LIST_NAME]);
      $lookup = $this->connection->prepare('SELECT id FROM daftar_keinginan WHERE akun_pengguna_id = ? AND nama_daftar = ? FOR UPDATE');
      $lookup->execute([$owner, self::LIST_NAME]);
      $list = $lookup->fetchColumn();
      $accepted = [];
      $visible = PublicCatalogRepository::visibleSql();
      $insert = $this->connection->prepare("INSERT INTO item_daftar_keinginan (daftar_keinginan_id, produk_id)
        SELECT ?, p.id FROM produk p WHERE p.id = ? AND $visible");
      $delete = $this->connection->prepare('DELETE FROM item_daftar_keinginan WHERE daftar_keinginan_id = ? AND produk_id = ?');
      $existing = array_column($this->items($owner), 'savedAt', 'productId');
      foreach ($products as $product)
      {
        if (!$desired)
        {
          $delete->execute([$list, $product]);
          continue;
        }
        if (!isset($existing[$product]))
        {
          $insert->execute([$list, $product]);
          if ($insert->rowCount() === 0)
          {
            if ($merge)
            {
              continue;
            }
            throw new HttpException(404, 'PRODUCT_NOT_FOUND', 'Produk ini sudah tidak tersedia di katalog.');
          }
        }
        $accepted[] = (string) $product;
      }
      return ['owner' => (string) $owner, 'items' => $this->items($owner), 'accepted' => $accepted];
    });
  }

  private function items(int $owner): array
  {
    $statement = $this->connection->prepare('SELECT i.produk_id, MAX(i.dibuat_pada) AS saved_at
      FROM item_daftar_keinginan i JOIN daftar_keinginan d ON d.id = i.daftar_keinginan_id
      WHERE d.akun_pengguna_id = ? AND d.nama_daftar = ? GROUP BY i.produk_id ORDER BY saved_at DESC, i.produk_id DESC');
    $statement->execute([$owner, self::LIST_NAME]);
    return array_map(static fn (array $row): array => ['productId' => (string) $row['produk_id'],
      'savedAt' => strtotime($row['saved_at'] . ' UTC') * 1000], $statement->fetchAll(PDO::FETCH_ASSOC));
  }
}
