<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Staff;

use PDO;
use PDOException;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\CatalogStockMovements;
use RylvaGreen\Domain\Catalog\CatalogStockReceipt;
use RylvaGreen\Domain\Catalog\ProductService;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SessionService;

final class ProductAdminController
{
  private readonly CatalogMediaStorage $media;
  private readonly ProductService $service;

  public function __construct(private readonly PDO $connection, private readonly array $settings)
  {
    $root = dirname(__DIR__, 4);
    $this->media = new CatalogMediaStorage($settings['catalogMediaDirectory'] ?? CatalogMediaStorage::directory($root), $settings['sessionSecret']);
    $this->service = new ProductService($connection, $this->media, $settings);
  }

  public static function create(): self
  {
    $settings = require dirname(__DIR__, 4) . '/config/security.php';
    $settings['baseUrl'] = AppConfig::get('APP_BASE_URL');
    $settings['previousAppKey'] = AppConfig::get('APP_KEY_PREVIOUS');
    return new self(DatabaseConnection::get(), $settings);
  }

  public function handle(Request $request, string $action): Response
  {
    $session = new SessionService($this->connection, 'STAF');
    $limiter = new MySqlRateLimiter($this->connection, $this->settings['sessionSecret']);
    try
    {
      if (!$limiter->consume('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan.', [], ['Retry-After' => '60']);
      }
      if ($action === 'image')
      {
        return $this->image($request, $session);
      }
      $actor = $session->account();
      $sessionHash = hash('sha256', session_id());
      if ($action === 'read')
      {
        $session->close();
        return Response::json($this->service->read($actor, $sessionHash, $request->query));
      }
      if ($action === 'stock-workspace')
      {
        $session->close();
        return Response::json((new CatalogStockMovements($this->connection))->read($actor, $sessionHash, $request->query));
      }
      CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
      if (strlen($request->body) > ($action === 'upload' ? 5 * 1024 * 1024 : 262144))
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Ukuran unggahan atau formulir terlalu besar.');
      }
      $input = $action === 'upload' ? null : $request->jsonObject();
      $session->close();
      if (!$limiter->consume('RL-13', 'catalog-write:' . $actor['id'], 30, 60)['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak perubahan katalog.', [], ['Retry-After' => '60']);
      }
      if ($action === 'upload')
      {
        if (!$limiter->consume('RL-15', 'catalog-image:' . $actor['id'], 30, 3600)['allowed'])
        {
          throw new HttpException(429, 'RATE_LIMITED', 'Batas unggahan foto tercapai. Coba lagi nanti.', [], ['Retry-After' => '3600']);
        }
        return Response::json($this->service->upload($actor, $sessionHash, $request->body));
      }
      if ($action === 'stock-receipt')
      {
        return Response::json((new CatalogStockReceipt($this->connection))->record($actor, $sessionHash, $input));
      }
      if ($action === 'stock-movement' || $action === 'stock-decision')
      {
        $movements = new CatalogStockMovements($this->connection);
        return Response::json($action === 'stock-movement' ? $movements->record($actor, $sessionHash, $input)
          : $movements->decide($actor, $sessionHash, $input));
      }
      return Response::json($this->service->mutate($actor, $sessionHash, $action, $input));
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'CATALOG_UNAVAILABLE', 'Hasil perubahan belum dapat dikonfirmasi. Periksa data terbaru sebelum mengirim lagi.');
    }
    finally
    {
      $session->close();
    }
  }

  private function image(Request $request, SessionService $session): Response
  {
    TaxonomyInput::fields($request->query, ['key']);
    $key = TaxonomyInput::text($request->query, 'key', 1, 255);
    $visibility = \RylvaGreen\Domain\Catalog\PublicCatalogRepository::visibleSql();
    $read = $this->connection->prepare("SELECT p.kategori_utama_id, ($visibility AND (g.varian_produk_id IS NULL OR EXISTS
        (SELECT 1 FROM varian_produk v WHERE v.id = g.varian_produk_id AND v.status_varian = 'AKTIF'))) AS visible
      FROM gambar_produk g JOIN produk p ON p.id = g.produk_id
      WHERE g.kunci_penyimpanan_berkas = ? ORDER BY visible DESC");
    $read->execute([$key]);
    $found = false;
    $public = false;
    while (($row = $read->fetch(PDO::FETCH_ASSOC)) !== false)
    {
      $found = true;
      if ((bool) $row['visible'] && \RylvaGreen\Domain\Catalog\PublicCatalogRepository::categoryVisible($this->connection, (int) $row['kategori_utama_id']))
      {
        $public = true;
        break;
      }
    }
    $read->closeCursor();
    if (!$found)
    {
      try
      {
        $offerRead = $this->connection->prepare(
          "SELECT (status_aktif = 'AKTIF'
              AND (mulai_tayang IS NULL OR mulai_tayang <= UTC_TIMESTAMP())
              AND (akhir_tayang IS NULL OR akhir_tayang > UTC_TIMESTAMP())) AS visible
           FROM promo_kartu_beranda
           WHERE kunci_gambar_kustom = ?
           ORDER BY visible DESC"
        );
        $offerRead->execute([$key]);
        while (($offerRow = $offerRead->fetch(PDO::FETCH_ASSOC)) !== false)
        {
          $found = true;
          if ((bool) $offerRow['visible'])
          {
            $public = true;
            break;
          }
        }
        $offerRead->closeCursor();
      }
      catch (PDOException)
      {
        // Abaikan bila tabel promo beranda belum terpasang pada skema lama.
      }
    }
    if (!$found)
    {
      throw new HttpException(404, 'IMAGE_NOT_FOUND', 'Foto tidak tersedia.');
    }
    if (!$public)
    {
      $session->account();
      $session->close();
    }
    $bytes = $this->media->bytes($key);
    return new Response($bytes, 200, ['Content-Type' => 'image/webp', 'X-Content-Type-Options' => 'nosniff',
      'Cache-Control' => 'private, no-store', 'Content-Length' => (string) strlen($bytes)]);
  }
}
