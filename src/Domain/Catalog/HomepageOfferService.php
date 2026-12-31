<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\SeoUrlRouter;

final class HomepageOfferService
{
  public const MAX_PUBLIC_OFFERS = 3;
  public const MAX_TOTAL_OFFERS = 30;

  public const THEMES = [
    'sage' => [
      'key' => 'sage',
      'label' => 'Sage Lembut',
      'description' => 'Hijau botani lembut (standar RylVa)',
      'swatchBg' => '#e8eee6',
      'swatchAccent' => '#2b4728',
    ],
    'terracotta' => [
      'key' => 'terracotta',
      'label' => 'Terracotta Musim Gugur',
      'description' => 'Hangat untuk koleksi musiman & panen',
      'swatchBg' => '#f5e6dc',
      'swatchAccent' => '#9a4321',
    ],
    'forest' => [
      'key' => 'forest',
      'label' => 'Hijau Hutan Gelap',
      'description' => 'Kontras tinggi untuk penawaran premium',
      'swatchBg' => '#213a21',
      'swatchAccent' => '#e8f1e6',
    ],
    'blush' => [
      'key' => 'blush',
      'label' => 'Blush Romantis',
      'description' => 'Merah muda lembut untuk buket & hadiah',
      'swatchBg' => '#f6e7ea',
      'swatchAccent' => '#843449',
    ],
    'gold' => [
      'key' => 'gold',
      'label' => 'Krem Emas',
      'description' => 'Hangat cerah untuk paket & promo spesial',
      'swatchBg' => '#f6eed7',
      'swatchAccent' => '#6e4f12',
    ],
    'botanical_blue' => [
      'key' => 'botanical_blue',
      'label' => 'Biru Botani',
      'description' => 'Segar untuk terrarium & tanaman indoor',
      'swatchBg' => '#e3edf1',
      'swatchAccent' => '#1e4d60',
    ],
    'custom' => [
      'key' => 'custom',
      'label' => 'Warna Kustom',
      'description' => 'Atur sendiri warna latar, tombol, dan teks',
      'swatchBg' => '#f4efe6',
      'swatchAccent' => '#375534',
    ],
  ];

  public const DESTINATIONS = [
    'PRODUK',
    'BUKET_KUSTOM',
    'KATEGORI',
    'PROMO_SPESIAL',
    'KOLEKSI_BARU',
  ];

  public const IMAGE_SOURCES = [
    'OTOMATIS_PRODUK',
    'BAWAAN',
    'UNGGAHAN',
  ];

  public const BUILTIN_IMAGES = [
    'promo-kit.webp' => 'Paket & Kit Berkebun',
    'promo-bouquet.webp' => 'Buket Bunga RylVa',
    'promo-terrarium.webp' => 'Terrarium & Ekosistem Kaca',
    'category-indoor.webp' => 'Tanaman Hias',
    'category-tools.webp' => 'Alat Berkebun',
    'category-bouquet.webp' => 'Foto Buket Bunga Segar',
    'category-terrarium.webp' => 'Foto Terrarium & Moss',
    'category-outdoor.webp' => 'Tanaman Taman',
    'category-pots.webp' => 'Pot & Vas Estetik',
    'category-nutrients.webp' => 'Pupuk & Nutrisi',
    'category-media.webp' => 'Media Tanam',
    'category-seeds.webp' => 'Benih & Bibit',
    'hero-monstera.webp' => 'Koleksi Monstera',
    'hero-calathea-v2.webp' => 'Koleksi Calathea',
    'hero-marigold.webp' => 'Buket Musiman Marigold',
  ];

  private readonly CatalogStaffAccess $access;
  private readonly AuditLogService $audit;

  public function __construct(
    private readonly PDO $connection,
    private readonly CatalogMediaStorage $media
  )
  {
    $this->access = new CatalogStaffAccess($connection);
    $this->audit = new AuditLogService($connection);
  }

  public function publicList(): array
  {
    $now = $this->utcNow();
    $rows = $this->rows(
      "SELECT * FROM promo_kartu_beranda
       WHERE status_aktif = 'AKTIF'
         AND (mulai_tayang IS NULL OR mulai_tayang <= ?)
         AND (akhir_tayang IS NULL OR akhir_tayang > ?)
       ORDER BY urutan_tampil ASC, id ASC",
      [$now, $now]
    );

    $offers = [];
    foreach ($rows as $row)
    {
      if (count($offers) >= self::MAX_PUBLIC_OFFERS)
      {
        break;
      }
      $resolved = $this->resolveDestination($row, $now, true);
      if ($resolved === null)
      {
        continue;
      }
      $offers[] = [
        'id' => (string) $row['id'],
        'badge' => $row['label_badge'],
        'title' => $row['judul_promo'],
        'description' => $row['deskripsi_singkat'],
        'ctaText' => $row['teks_tombol'],
        'theme' => $row['tema_warna'],
        'customColors' => $this->customColorsPayload($row),
        'destinationType' => $row['jenis_tujuan'],
        'href' => SeoUrlRouter::publicUrl($resolved['logicalHref']),
        'logicalHref' => $resolved['logicalHref'],
        'imageUrl' => $this->resolveImageUrl($row, $resolved['productImageKey'] ?? null),
        'imageAlt' => $row['teks_alternatif_gambar'] !== '' ? $row['teks_alternatif_gambar'] : $row['judul_promo'],
        'publishStart' => $this->iso($row['mulai_tayang']),
        'publishEnd' => $this->iso($row['akhir_tayang']),
        'product' => $resolved['product'] ?? null,
      ];
    }

    return [
      'offers' => $offers,
      'count' => count($offers),
      'maxCards' => self::MAX_PUBLIC_OFFERS,
      'preview' => false,
    ];
  }

  public function staffRead(array $actor, string $sessionHash): array
  {
    $this->access->require($actor, $sessionHash);
    $now = $this->utcNow();
    $rows = $this->rows('SELECT * FROM promo_kartu_beranda ORDER BY urutan_tampil ASC, id ASC');

    $liveShownCount = 0;
    $items = [];
    foreach ($rows as $row)
    {
      $resolved = $this->resolveDestination($row, $now, false);
      $displayStatus = $this->computeDisplayStatus($row, $now, $resolved);
      $isShownOnHome = false;
      if ($displayStatus === 'live' && $liveShownCount < self::MAX_PUBLIC_OFFERS)
      {
        $isShownOnHome = true;
        $liveShownCount++;
      }
      $items[] = [
        'id' => (string) $row['id'],
        'badge' => $row['label_badge'],
        'title' => $row['judul_promo'],
        'description' => $row['deskripsi_singkat'],
        'ctaText' => $row['teks_tombol'],
        'theme' => $row['tema_warna'],
        'customColors' => $this->customColorsPayload($row),
        'destinationType' => $row['jenis_tujuan'],
        'productId' => $row['produk_id'] === null ? '' : (string) $row['produk_id'],
        'categorySlug' => $row['slug_kategori'] ?? '',
        'imageSource' => $row['sumber_gambar'],
        'builtinImage' => $row['kunci_gambar_bawaan'] ?? '',
        'customImageKey' => $row['kunci_gambar_kustom'] ?? '',
        'imageAlt' => $row['teks_alternatif_gambar'] ?? '',
        'imageUrl' => $this->resolveImageUrl($row, $resolved['productImageKey'] ?? null),
        'publishStart' => $this->iso($row['mulai_tayang']),
        'publishEnd' => $this->iso($row['akhir_tayang']),
        'position' => (int) $row['urutan_tampil'],
        'active' => $row['status_aktif'] === 'AKTIF',
        'displayStatus' => $displayStatus,
        'isShownOnHome' => $isShownOnHome,
        'targetLabel' => $resolved['targetLabel'] ?? '',
        'isLimitedProduct' => (bool) ($resolved['product']['isLimited'] ?? false),
        'productPromoLabel' => (string) ($resolved['product']['promoLabel'] ?? ''),
        'productPublishStart' => $resolved['product']['publishStart'] ?? null,
        'productPublishEnd' => $resolved['product']['publishEnd'] ?? null,
        'updatedAt' => $this->iso($row['diperbarui_pada']),
      ];
    }

    return [
      'items' => $items,
      'themes' => array_values(self::THEMES),
      'builtinImages' => $this->builtinImageOptions(),
      'products' => $this->staffProducts($now),
      'categories' => $this->staffCategories(),
      'imageUploadAvailable' => CatalogImageProcessor::available(),
      'maxLiveCards' => self::MAX_PUBLIC_OFFERS,
      'maxTotalCards' => self::MAX_TOTAL_OFFERS,
      'isPreview' => false,
    ];
  }

  public function save(array $actor, string $sessionHash, array $input): array
  {
    $this->access->require($actor, $sessionHash);
    TaxonomyInput::fields($input, [
      'id', 'badge', 'title', 'description', 'ctaText', 'theme', 'customBg', 'customAccent', 'customText',
      'destinationType', 'productId', 'categorySlug', 'imageSource', 'builtinImage', 'customImageKey',
      'customImageProof', 'imageAlt', 'publishStart', 'publishEnd', 'position',
      'active', 'reason',
    ]);

    $id = isset($input['id']) && $input['id'] !== '' ? TaxonomyInput::id($input['id']) : null;
    $reason = TaxonomyInput::text($input, 'reason', 5, 500);
    $badge = TaxonomyInput::text($input, 'badge', 2, 40);
    $title = TaxonomyInput::text($input, 'title', 3, 80);
    $description = TaxonomyInput::text($input, 'description', 5, 180);
    $ctaText = TaxonomyInput::text($input, 'ctaText', 2, 32);

    $theme = $input['theme'] ?? '';
    if (!is_string($theme) || !isset(self::THEMES[$theme]))
    {
      TaxonomyInput::fail('Tema warna kartu promo tidak valid.');
    }

    $customBg = null;
    $customAccent = null;
    $customText = null;
    if ($theme === 'custom')
    {
      $customBg = $this->parseHexColor($input['customBg'] ?? null, 'Warna latar kartu');
      $customAccent = $this->parseHexColor($input['customAccent'] ?? null, 'Warna tombol & lencana');
      $rawText = $input['customText'] ?? null;
      $customText = ($rawText === null || trim((string) $rawText) === '')
        ? $this->readableOnColor($customBg)
        : $this->parseHexColor($rawText, 'Warna teks kartu');
    }

    $destinationType = $input['destinationType'] ?? '';
    if (!is_string($destinationType) || !in_array($destinationType, self::DESTINATIONS, true))
    {
      TaxonomyInput::fail('Jenis tujuan kartu promo tidak valid.');
    }

    $imageSource = $input['imageSource'] ?? '';
    if (!is_string($imageSource) || !in_array($imageSource, self::IMAGE_SOURCES, true))
    {
      TaxonomyInput::fail('Sumber gambar kartu promo tidak valid.');
    }

    if (!is_int($input['position'] ?? null) || $input['position'] < 1 || $input['position'] > 999)
    {
      TaxonomyInput::fail('Urutan tampil harus bilangan bulat 1–999.');
    }
    $position = $input['position'];

    if (!is_bool($input['active'] ?? null))
    {
      TaxonomyInput::fail('Status aktif kartu promo tidak valid.');
    }
    $active = $input['active'];

    $publishStart = $this->parseOptionalUtc($input['publishStart'] ?? null, 'Mulai tayang');
    $publishEnd = $this->parseOptionalUtc($input['publishEnd'] ?? null, 'Akhir tayang');
    if ($publishStart !== null && $publishEnd !== null && $publishStart >= $publishEnd)
    {
      TaxonomyInput::fail('Waktu mulai tayang kartu promo harus lebih awal dari waktu akhir tayang.');
    }

    $imageAlt = ($input['imageAlt'] ?? null) === null ? '' : TaxonomyInput::text($input, 'imageAlt', 0, 150);

    $productId = null;
    $categorySlug = null;
    if ($destinationType === 'PRODUK')
    {
      if (($input['productId'] ?? '') === '')
      {
        TaxonomyInput::fail('Pilih produk atau paket/kit tujuan untuk kartu promo ini.');
      }
      $productId = TaxonomyInput::id($input['productId']);
    }
    elseif ($destinationType === 'KATEGORI')
    {
      $categorySlug = TaxonomyInput::text($input, 'categorySlug', 1, 180);
      if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $categorySlug))
      {
        TaxonomyInput::fail('Slug kategori tujuan tidak valid.');
      }
    }

    $builtinImage = null;
    $customImageKey = null;
    if ($imageSource === 'OTOMATIS_PRODUK')
    {
      if ($destinationType !== 'PRODUK')
      {
        TaxonomyInput::fail('Sumber gambar otomatis produk hanya berlaku bila tujuan kartu adalah Produk / Paket.');
      }
    }
    elseif ($imageSource === 'BAWAAN')
    {
      $builtinImage = TaxonomyInput::text($input, 'builtinImage', 1, 120);
      if (!isset(self::BUILTIN_IMAGES[$builtinImage]))
      {
        TaxonomyInput::fail('Gambar bawaan kartu promo tidak dikenali.');
      }
    }
    else
    {
      $customImageKey = TaxonomyInput::text($input, 'customImageKey', 1, 255);
    }

    return $this->audit->run(function (PDO $connection, callable $record) use (
      $actor, $sessionHash, $id, $reason, $badge, $title, $description, $ctaText,
      $theme, $customBg, $customAccent, $customText, $destinationType, $productId, $categorySlug, $imageSource,
      $builtinImage, $customImageKey, $input, $imageAlt, $publishStart, $publishEnd,
      $position, $active
    ): array
    {
      $this->access->require($actor, $sessionHash, true);

      $existing = null;
      if ($id !== null)
      {
        $rows = $this->rows('SELECT * FROM promo_kartu_beranda WHERE id = ? FOR UPDATE', [$id]);
        if ($rows === [])
        {
          throw new HttpException(404, 'OFFER_NOT_FOUND', 'Kartu promo tidak ditemukan. Muat ulang daftar.');
        }
        $existing = $rows[0];
      }
      else
      {
        $total = (int) $connection->query('SELECT COUNT(*) FROM promo_kartu_beranda')->fetchColumn();
        if ($total >= self::MAX_TOTAL_OFFERS)
        {
          TaxonomyInput::fail('Jumlah kartu promo tersimpan telah mencapai batas maksimal (' . self::MAX_TOTAL_OFFERS . '). Hapus atau perbarui kartu lama.');
        }
      }

      if ($productId !== null)
      {
        $productRows = $this->rows('SELECT id FROM produk WHERE id = ?', [$productId]);
        if ($productRows === [])
        {
          TaxonomyInput::fail('Produk tujuan tidak ditemukan.');
        }
      }

      if ($categorySlug !== null)
      {
        $categoryRows = $this->rows('SELECT id FROM kategori_produk WHERE slug_kategori = ?', [$categorySlug]);
        if ($categoryRows === [])
        {
          TaxonomyInput::fail('Kategori tujuan tidak ditemukan.');
        }
      }

      if ($imageSource === 'UNGGAHAN')
      {
        $isExistingKey = $existing !== null && ($existing['kunci_gambar_kustom'] ?? '') === $customImageKey;
        $proof = is_string($input['customImageProof'] ?? null) ? $input['customImageProof'] : null;
        $this->media->verify((string) $customImageKey, $proof, (int) $actor['id'], $isExistingKey);
      }

      $columns = [
        'label_badge' => $badge,
        'judul_promo' => $title,
        'deskripsi_singkat' => $description,
        'teks_tombol' => $ctaText,
        'tema_warna' => $theme,
        'warna_latar_hex' => $customBg,
        'warna_aksen_hex' => $customAccent,
        'warna_teks_hex' => $customText,
        'jenis_tujuan' => $destinationType,
        'produk_id' => $productId,
        'slug_kategori' => $categorySlug,
        'sumber_gambar' => $imageSource,
        'kunci_gambar_bawaan' => $builtinImage,
        'kunci_gambar_kustom' => $customImageKey,
        'teks_alternatif_gambar' => $imageAlt,
        'mulai_tayang' => $publishStart === null ? null : str_replace('T', ' ', substr($publishStart, 0, 19)),
        'akhir_tayang' => $publishEnd === null ? null : str_replace('T', ' ', substr($publishEnd, 0, 19)),
        'urutan_tampil' => $position,
        'status_aktif' => $active ? 'AKTIF' : 'NONAKTIF',
        'diperbarui_oleh_akun_id' => (int) $actor['id'],
      ];

      if ($id === null)
      {
        $columns['dibuat_oleh_akun_id'] = (int) $actor['id'];
        $sql = 'INSERT INTO promo_kartu_beranda (' . implode(', ', array_keys($columns)) . ') VALUES ('
          . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $connection->prepare($sql)->execute(array_values($columns));
        $targetId = (int) $connection->lastInsertId();
      }
      else
      {
        $sql = 'UPDATE promo_kartu_beranda SET '
          . implode(', ', array_map(static fn (string $col): string => $col . ' = ?', array_keys($columns)))
          . ' WHERE id = ?';
        $connection->prepare($sql)->execute([...array_values($columns), $id]);
        $targetId = $id;
      }

      $after = $this->rows('SELECT * FROM promo_kartu_beranda WHERE id = ?', [$targetId])[0];
      $record([
        'actorId' => (int) $actor['id'],
        'role' => $actor['peran'],
        'action' => 'HOMEPAGE_OFFER_SAVED',
        'objectType' => 'promo_kartu_beranda',
        'objectId' => (string) $targetId,
        'before' => $existing,
        'after' => $after,
        'reason' => $reason,
      ]);

      return ['id' => (string) $targetId, 'saved' => true, 'isPreview' => false];
    });
  }

  public function delete(array $actor, string $sessionHash, array $input): array
  {
    $this->access->require($actor, $sessionHash);
    TaxonomyInput::fields($input, ['id', 'reason']);
    $id = TaxonomyInput::id($input['id'] ?? null);
    $reason = TaxonomyInput::text($input, 'reason', 5, 500);

    return $this->audit->run(function (PDO $connection, callable $record) use ($actor, $sessionHash, $id, $reason): array
    {
      $this->access->require($actor, $sessionHash, true);
      $rows = $this->rows('SELECT * FROM promo_kartu_beranda WHERE id = ? FOR UPDATE', [$id]);
      if ($rows === [])
      {
        throw new HttpException(404, 'OFFER_NOT_FOUND', 'Kartu promo tidak ditemukan.');
      }
      $existing = $rows[0];
      $connection->prepare('DELETE FROM promo_kartu_beranda WHERE id = ?')->execute([$id]);
      $record([
        'actorId' => (int) $actor['id'],
        'role' => $actor['peran'],
        'action' => 'HOMEPAGE_OFFER_DELETED',
        'objectType' => 'promo_kartu_beranda',
        'objectId' => (string) $id,
        'before' => $existing,
        'after' => null,
        'reason' => $reason,
      ]);

      return ['id' => (string) $id, 'deleted' => true, 'isPreview' => false];
    });
  }

  private function resolveDestination(array $row, string $now, bool $requirePublicVisible): ?array
  {
    $type = $row['jenis_tujuan'];
    if ($type === 'PRODUK')
    {
      $productId = (int) ($row['produk_id'] ?? 0);
      if ($productId <= 0)
      {
        return null;
      }
      $products = $this->rows(
        'SELECT p.id, p.nama_produk, p.slug_produk, p.jenis_produk, p.status_produk,
          p.kategori_utama_id, p.harga_dasar_rupiah, p.harga_diskon_rupiah,
          p.waktu_mulai_diskon, p.waktu_selesai_diskon,
          p.periode_mulai_tayang, p.periode_akhir_tayang, p.label_promosi,
          (SELECT g.kunci_penyimpanan_berkas FROM gambar_produk g
            WHERE g.produk_id = p.id ORDER BY g.status_gambar_utama DESC, g.urutan_tampil, g.id LIMIT 1) AS primary_image_key
         FROM produk p WHERE p.id = ? LIMIT 1',
        [$productId]
      );
      if ($products === [])
      {
        return null;
      }
      $product = $products[0];
      $visible = $product['status_produk'] === 'AKTIF'
        && ($product['periode_mulai_tayang'] === null || $product['periode_mulai_tayang'] <= $now)
        && ($product['periode_akhir_tayang'] === null || $product['periode_akhir_tayang'] > $now)
        && PublicCatalogRepository::categoryVisible($this->connection, (int) $product['kategori_utama_id']);

      if ($requirePublicVisible && !$visible)
      {
        return null;
      }

      $basePrice = (int) $product['harga_dasar_rupiah'];
      $salePrice = $product['harga_diskon_rupiah'] === null ? null : (int) $product['harga_diskon_rupiah'];
      $effectivePrice = ($salePrice !== null && $salePrice < $basePrice
        && $product['waktu_mulai_diskon'] !== null && $product['waktu_selesai_diskon'] !== null
        && $product['waktu_mulai_diskon'] <= $now && $product['waktu_selesai_diskon'] > $now)
        ? $salePrice
        : $basePrice;

      return [
        'visible' => $visible,
        'logicalHref' => '/pages/public/product-detail.html?product=' . rawurlencode($product['slug_produk']),
        'productImageKey' => $product['primary_image_key'] ?: null,
        'targetLabel' => 'Produk: ' . $product['nama_produk'],
        'product' => [
          'id' => (string) $product['id'],
          'slug' => $product['slug_produk'],
          'name' => $product['nama_produk'],
          'price' => $effectivePrice,
          'basePrice' => $basePrice,
          'isKit' => $product['jenis_produk'] === 'PAKET_BERKEBUN',
          'isLimited' => $product['periode_mulai_tayang'] !== null || $product['periode_akhir_tayang'] !== null,
          'promoLabel' => (string) ($product['label_promosi'] ?? ''),
          'publishStart' => $this->iso($product['periode_mulai_tayang']),
          'publishEnd' => $this->iso($product['periode_akhir_tayang']),
        ],
      ];
    }

    if ($type === 'KATEGORI')
    {
      $slug = trim((string) ($row['slug_kategori'] ?? ''));
      if ($slug === '')
      {
        return null;
      }
      $categories = $this->rows('SELECT id, nama_kategori, slug_kategori, status_aktif FROM kategori_produk WHERE slug_kategori = ? LIMIT 1', [$slug]);
      if ($categories === [])
      {
        return null;
      }
      $category = $categories[0];
      $visible = $category['status_aktif'] === 'AKTIF'
        && PublicCatalogRepository::categoryVisible($this->connection, (int) $category['id']);
      if ($requirePublicVisible && !$visible)
      {
        return null;
      }
      return [
        'visible' => $visible,
        'logicalHref' => '/pages/public/category.html?category=' . rawurlencode($category['slug_kategori']),
        'targetLabel' => 'Kategori: ' . $category['nama_kategori'],
      ];
    }

    return match ($type)
    {
      'BUKET_KUSTOM' => [
        'visible' => true,
        'logicalHref' => '/pages/customer/bouquet-customizer.html',
        'targetLabel' => 'Halaman Buket Kustom',
      ],
      'PROMO_SPESIAL' => [
        'visible' => true,
        'logicalHref' => '/pages/public/special-offers.html',
        'targetLabel' => 'Halaman Promo Spesial',
      ],
      default => [
        'visible' => true,
        'logicalHref' => '/pages/public/new-collection.html',
        'targetLabel' => 'Halaman Koleksi Baru',
      ],
    };
  }

  private function computeDisplayStatus(array $row, string $now, ?array $resolved): string
  {
    if ($row['status_aktif'] !== 'AKTIF')
    {
      return 'inactive';
    }
    if ($row['akhir_tayang'] !== null && $row['akhir_tayang'] <= $now)
    {
      return 'expired';
    }
    if ($row['mulai_tayang'] !== null && $row['mulai_tayang'] > $now)
    {
      return 'scheduled';
    }
    if ($resolved === null || !($resolved['visible'] ?? false))
    {
      return $row['jenis_tujuan'] === 'KATEGORI' ? 'category_hidden' : 'product_hidden';
    }
    return 'live';
  }

  private function resolveImageUrl(array $row, ?string $productImageKey): string
  {
    $source = $row['sumber_gambar'];
    if ($source === 'OTOMATIS_PRODUK' && $productImageKey !== null && $productImageKey !== '')
    {
      return '/catalog/image?key=' . rawurlencode($productImageKey);
    }
    if ($source === 'UNGGAHAN' && !empty($row['kunci_gambar_kustom']))
    {
      return '/catalog/image?key=' . rawurlencode($row['kunci_gambar_kustom']);
    }
    if ($source === 'BAWAAN' && !empty($row['kunci_gambar_bawaan']) && isset(self::BUILTIN_IMAGES[$row['kunci_gambar_bawaan']]))
    {
      return '/assets/images/homepage/' . $row['kunci_gambar_bawaan'];
    }
    return '/assets/images/homepage/promo-kit.webp';
  }

  private function builtinImageOptions(): array
  {
    $options = [];
    foreach (self::BUILTIN_IMAGES as $file => $label)
    {
      $options[] = [
        'key' => $file,
        'label' => $label,
        'url' => '/assets/images/homepage/' . $file,
      ];
    }
    return $options;
  }

  private function staffProducts(string $now): array
  {
    $rows = $this->rows(
      'SELECT p.id, p.nama_produk, p.slug_produk, p.sku, p.jenis_produk, p.status_produk,
        p.harga_dasar_rupiah, p.harga_diskon_rupiah, p.waktu_mulai_diskon, p.waktu_selesai_diskon,
        p.periode_mulai_tayang, p.periode_akhir_tayang, p.label_promosi,
        (SELECT g.kunci_penyimpanan_berkas FROM gambar_produk g
          WHERE g.produk_id = p.id ORDER BY g.status_gambar_utama DESC, g.urutan_tampil, g.id LIMIT 1) AS primary_image_key
       FROM produk p ORDER BY p.nama_produk ASC, p.id ASC LIMIT 500'
    );
    $result = [];
    foreach ($rows as $row)
    {
      $basePrice = (int) $row['harga_dasar_rupiah'];
      $salePrice = $row['harga_diskon_rupiah'] === null ? null : (int) $row['harga_diskon_rupiah'];
      $price = ($salePrice !== null && $salePrice < $basePrice
        && $row['waktu_mulai_diskon'] !== null && $row['waktu_selesai_diskon'] !== null
        && $row['waktu_mulai_diskon'] <= $now && $row['waktu_selesai_diskon'] > $now)
        ? $salePrice
        : $basePrice;
      $result[] = [
        'id' => (string) $row['id'],
        'name' => $row['nama_produk'],
        'slug' => $row['slug_produk'],
        'sku' => $row['sku'],
        'type' => $row['jenis_produk'],
        'active' => $row['status_produk'] === 'AKTIF',
        'price' => $price,
        'basePrice' => $basePrice,
        'isLimited' => $row['periode_mulai_tayang'] !== null || $row['periode_akhir_tayang'] !== null,
        'promoLabel' => (string) ($row['label_promosi'] ?? ''),
        'publishStart' => $this->iso($row['periode_mulai_tayang']),
        'publishEnd' => $this->iso($row['periode_akhir_tayang']),
        'imageUrl' => !empty($row['primary_image_key'])
          ? '/catalog/image?key=' . rawurlencode($row['primary_image_key'])
          : '',
      ];
    }
    return $result;
  }

  private function staffCategories(): array
  {
    return $this->rows(
      "SELECT id, nama_kategori AS name, slug_kategori AS slug, kelompok_domain AS domain
       FROM kategori_produk WHERE status_aktif = 'AKTIF' ORDER BY urutan_tampil, nama_kategori, id LIMIT 200"
    );
  }

  private function parseHexColor(mixed $value, string $label): string
  {
    if (!is_string($value) || preg_match('/^#[0-9A-Fa-f]{6}$/D', trim($value)) !== 1)
    {
      TaxonomyInput::fail($label . ' harus berupa kode warna hex 6 digit (#RRGGBB).');
    }
    return strtoupper(trim($value));
  }

  private function relativeLuminance(string $hex): float
  {
    $r = hexdec(substr($hex, 1, 2)) / 255;
    $g = hexdec(substr($hex, 3, 2)) / 255;
    $b = hexdec(substr($hex, 5, 2)) / 255;
    $linear = static fn (float $c): float => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    return 0.2126 * $linear($r) + 0.7152 * $linear($g) + 0.0722 * $linear($b);
  }

  private function readableOnColor(string $hex): string
  {
    return $this->relativeLuminance($hex) < 0.42 ? '#FFFFFF' : '#142214';
  }

  private function customColorsPayload(array $row): ?array
  {
    if (($row['tema_warna'] ?? '') !== 'custom')
    {
      return null;
    }
    $bg = is_string($row['warna_latar_hex'] ?? null) && preg_match('/^#[0-9A-Fa-f]{6}$/D', $row['warna_latar_hex']) === 1
      ? strtoupper($row['warna_latar_hex'])
      : '#F4EFE6';
    $accent = is_string($row['warna_aksen_hex'] ?? null) && preg_match('/^#[0-9A-Fa-f]{6}$/D', $row['warna_aksen_hex']) === 1
      ? strtoupper($row['warna_aksen_hex'])
      : '#375534';
    $text = is_string($row['warna_teks_hex'] ?? null) && preg_match('/^#[0-9A-Fa-f]{6}$/D', $row['warna_teks_hex']) === 1
      ? strtoupper($row['warna_teks_hex'])
      : $this->readableOnColor($bg);
    return [
      'bg' => $bg,
      'accent' => $accent,
      'text' => $text,
      'ctaText' => $this->readableOnColor($accent),
    ];
  }

  private function parseOptionalUtc(mixed $value, string $label): ?string
  {
    if ($value === null || $value === '')
    {
      return null;
    }
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value))
    {
      TaxonomyInput::fail($label . ' harus berupa waktu UTC yang sah.');
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
    if ($date === false || $date->format('Y-m-d\TH:i:s\Z') !== $value)
    {
      TaxonomyInput::fail($label . ' harus berupa waktu UTC yang sah.');
    }
    return $value;
  }

  private function iso(?string $mysqlDate): ?string
  {
    return $mysqlDate === null ? null : str_replace(' ', 'T', $mysqlDate) . 'Z';
  }

  private function utcNow(): string
  {
    return (string) $this->connection->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
  }

  private function rows(string $sql, array $values = []): array
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute($values);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }
}
