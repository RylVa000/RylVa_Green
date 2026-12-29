<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use PDO;
use PDOException;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;

final class ProductService
{
  private readonly ProductRepository $repository;
  private readonly CatalogStaffAccess $access;
  private readonly AuditLogService $audit;

  public function __construct(private readonly PDO $connection, private readonly CatalogMediaStorage $media,
    private readonly array $settings)
  {
    $this->repository = new ProductRepository($connection);
    $this->access = new CatalogStaffAccess($connection);
    $this->audit = new AuditLogService($connection);
  }

  public function read(array $actor, string $sessionHash, array $query): array
  {
    $this->access->require($actor, $sessionHash);
    TaxonomyInput::fields($query, ['id', 'q', 'status', 'category', 'availability', 'handling', 'sort', 'location', 'page']);
    $this->connection->beginTransaction();
    try
    {
      $result = isset($query['id']) ? ['item' => $this->repository->detail(TaxonomyInput::id($query['id']))]
        : $this->repository->listing($query);
      if (isset($result['item']) && !$result['item']['hasVariants'])
      {
        $item = $result['item'];
        $result['item']['primarySkuConversionRequired'] = $item['stock']['balance'] !== 0
          || $this->repository->references('produk', (int) $item['id']) > 0;
      }
      $result['metadata'] = $this->repository->metadata();
      if ($actor['peran'] === 'SUPERADMIN' && $result['metadata']['locations'] === []
        && !$this->repository->hasStockLocations())
      {
        $result['metadata']['initialStockLocation'] = CatalogStockReceipt::INITIAL_LOCATION_NAME;
      }
      $result['alerts'] = $this->repository->rows("SELECT judul_notifikasi AS title, isi_ringkasan AS message,
        tautan_tujuan_internal AS target FROM notifikasi WHERE akun_pengguna_id = ? AND kode_notifikasi = 'N_19'
        AND kanal_notifikasi = 'DASBOR_INTERNAL' AND judul_notifikasi = 'Perubahan harga besar'
        ORDER BY id DESC LIMIT 10", [$actor['id']]);
      $result['priceThreshold'] = (new SystemParameterStore($this->connection))->value('P-24')['percent'];
      $result['metadata']['stockAdjustmentLimit'] = (new SystemParameterStore($this->connection))->value('P-23')['units'];
      $this->connection->commit();
    }
    catch (\Throwable $error)
    {
      $this->connection->rollBack();
      throw $error;
    }
    $result['metadata']['imageUploadAvailable'] = CatalogImageProcessor::available();
    return [...$result, 'isPreview' => false];
  }

  public function upload(array $actor, string $sessionHash, string $bytes): array
  {
    $this->access->require($actor, $sessionHash);
    return $this->media->upload($bytes, (int) $actor['id']);
  }

  public function mutate(array $actor, string $sessionHash, string $action, array $input): array
  {
    $id = null;
    try
    {
      $this->access->require($actor, $sessionHash);
      if (!in_array($action, ['save', 'delete', 'variant-delete'], true))
      {
        TaxonomyInput::fail('Tindakan produk tidak valid.');
      }
      if ($action !== 'save')
      {
        TaxonomyInput::fields($input, ['id', 'variantId', 'expectedVersion', 'reason']);
        if ($actor['peran'] !== 'SUPERADMIN')
        {
          throw new HttpException(403, 'ACCESS_DENIED', 'Hapus permanen hanya tersedia untuk SuperAdmin. Gunakan status nonaktif.');
        }
      }
      $id = isset($input['id']) ? TaxonomyInput::id($input['id']) : null;
      $reason = TaxonomyInput::text($input, 'reason', 5, 500);
      if (($action !== 'save' && $id === null) || ($id !== null && !is_string($input['expectedVersion'] ?? null)))
      {
        TaxonomyInput::fail('Muat ulang data produk sebelum mengubahnya.');
      }
      $values = $action === 'save' ? ProductInput::product($input) : [];
      $result = $this->audit->run(function (PDO $connection, callable $record) use
        ($actor, $sessionHash, $action, $input, $values, $id, $reason): array
      {
        $this->access->require($actor, $sessionHash, true);
        $before = $id === null ? null : $this->repository->product($id, true);
        if ($before !== null && !hash_equals($this->repository->version($id), $input['expectedVersion']))
        {
          throw new HttpException(409, 'PRODUCT_CONFLICT', 'Produk sudah berubah. Draf tetap ada; periksa versi terbaru sebelum menyimpan lagi.');
        }
        if ($action !== 'save')
        {
          return $this->delete($actor, $action, $id, $input, $reason, $record);
        }
        $existing = $id === null ? null : $this->repository->detail($id);
        $beforeSnapshot = $before === null ? null : $this->productAudit($before, $existing);
        $normalized = (new ProductRelations($connection, $this->repository))->validate($values, $existing);
        if ($normalized['active'] && $normalized['type'] === 'BUKET_KUSTOM'
          && ($id === null || $normalized['hasVariants'] || !$this->repository->rows(
            "SELECT r.id FROM resep_buket r JOIN profil_resep_buket p ON p.resep_buket_id = r.id WHERE r.produk_id = ? AND r.status_aktif = 'AKTIF'", [$id])))
        {
          TaxonomyInput::fail('Aktifkan konfigurasi Buket Kustom terlebih dahulu. Produk buket menggunakan bahan produksi.');
        }
        $oldVariants = $id === null ? [] : array_column($this->repository->variants($id), null, 'id');
        $conversion = $normalized['preservePrimarySku'] ? new PrimarySkuConversion($connection) : null;
        $conversion?->validate($before, $normalized, $oldVariants);
        // SKU induk tetap menjadi identitas pesanan lama. Hanya varian yang mewarisi stok boleh memakai kode yang sama.
        $legacySkuId = null;
        foreach ($oldVariants as $oldVariant)
        {
          if ($oldVariant['sku_varian'] === $before['sku'])
          {
            $legacySkuId = (int) $oldVariant['id'];
            break;
          }
        }
        $seenIds = [];
        $seenSkus = [];
        if ($normalized['sku'] !== '')
        {
          $this->sku($normalized['sku'], $id, $legacySkuId, $seenSkus);
        }
        $priceChanges = [];
        if ($before !== null)
        {
          $references = $this->repository->references('produk', $id);
          if ($before['jenis_produk'] !== $normalized['type']
            && in_array('BUKET_KUSTOM', [$before['jenis_produk'], $normalized['type']], true)
            && ($references > 0 || (int) $before['jumlah_stok_jual'] !== 0))
          {
            throw new HttpException(409, 'PRODUCT_IN_USE', 'Jenis Buket Kustom tidak dapat diubah pada produk yang sudah memiliki stok atau referensi.');
          }
          if (($legacySkuId !== null || $references > 0 || (int) $before['jumlah_stok_jual'] !== 0)
            && ($before['sku'] !== $normalized['sku'] || $before['satuan_jual'] !== $normalized['unit']
              || ($conversion === null && (bool) $before['memiliki_varian'] !== $normalized['hasVariants'])
              || (bool) $before['wajib_pencatatan_batch'] !== $normalized['batchRequired']
              || $before['kebijakan_stok_paket'] !== $normalized['stockPolicy']))
          {
            throw new HttpException(409, 'PRODUCT_IN_USE', 'SKU, satuan dan kebijakan persediaan produk berreferensi tidak dapat diubah.');
          }
          $this->priceChanges($this->values($before, ProductInput::FIELDS), $normalized, $priceChanges);
        }
        foreach ($normalized['variants'] as $position => $variant)
        {
          $variantId = $variant['id'];
          if ($variantId !== null && (!isset($oldVariants[$variantId]) || isset($seenIds[$variantId])))
          {
            throw new HttpException(404, 'VARIANT_NOT_FOUND', 'Varian bukan milik produk ini atau diulang dalam formulir.');
          }
          if ($variantId !== null)
          {
            $seenIds[$variantId] = true;
            $old = $oldVariants[$variantId];
            $oldDefinition = array_values(array_filter($existing['variants'], static fn (array $item): bool => (int) $item['id'] === $variantId))[0];
            if (($variantId === $legacySkuId || $this->repository->references('varian_produk', $variantId) > 0
              || (int) $old['jumlah_stok_varian'] !== 0)
              && ($old['sku_varian'] !== $variant['sku'] || $old['satuan_jual_varian'] !== $variant['unit']
                || $this->combination($oldDefinition['attributes']) !== $this->combination($variant['attributes'])))
            {
              throw new HttpException(409, 'PRODUCT_IN_USE', 'Identitas, satuan dan kombinasi varian berreferensi harus dipertahankan.');
            }
            $this->priceChanges($this->values($old, ProductInput::VARIANT_FIELDS), $variant, $priceChanges);
          }
          $inheritsPrimarySku = $conversion !== null && $position === 0;
          if ($inheritsPrimarySku)
          {
            $this->priceChanges($this->values($before, ProductInput::FIELDS), $variant, $priceChanges);
          }
          elseif ($variant['sku'] !== '' && ($variantId === null || $variantId !== $legacySkuId))
          {
            $this->sku($variant['sku'], null, $variantId, $seenSkus);
          }
        }
        if (array_diff(array_keys($oldVariants), array_keys($seenIds)) !== [])
        {
          TaxonomyInput::fail('Varian tersimpan tidak boleh dihilangkan lewat formulir. Nonaktifkan atau gunakan hapus varian terkontrol.');
        }
        if ($priceChanges !== [] && ($input['priceConfirmed'] ?? false) !== true)
        {
          throw new HttpException(422, 'PRICE_REVIEW_REQUIRED', 'Perubahan harga melewati ambang P-24. Tinjau harga dan konfirmasikan dampaknya sebelum menyimpan.');
        }
        $images = $this->images($normalized['images'], (int) $actor['id'], $existing['images'] ?? []);
        $imageVariants = [];
        foreach ($id === null ? [] : $this->repository->images($id) as $image)
        {
          $imageVariants[$image['kunci_penyimpanan_berkas']] = $image['varian_produk_id'];
        }
        $balances = $conversion?->takePrimaryBalance($id, (int) $before['jumlah_stok_jual'], (int) $actor['id']) ?? [];
        $productColumns = [...$this->columns($normalized, ProductInput::FIELDS),
          'kategori_utama_id' => $normalized['primaryCategory'], ...($id === null ? ['dibuat_oleh_akun_id' => $actor['id']] : [])];
        if ($normalized['sku'] === '')
        {
          // Obtain the real product ID before generating its SKU in the same transaction.
          $productColumns['sku'] = 'TMP-' . bin2hex(random_bytes(16));
        }
        $targetId = $this->persist('produk', $id, $productColumns);
        $normalized = $this->completeSkus($normalized, $targetId, $seenSkus);
        (new ProductRelations($connection, $this->repository))->write($targetId, $normalized);
        if (array_key_exists('careSections', $normalized))
        {
          (new ProductCare($connection))->replace($targetId, $normalized['careSections']);
        }
        else
        {
          $normalized['careSections'] = $existing['careSections'] ?? [];
        }
        $relations = new ProductRelations($connection, $this->repository);
        $oldAttributes = array_column($existing['attributes'] ?? [], null, 'attributeId');
        $newAttributes = array_column($normalized['attributes'], null, 'attributeId');
        foreach (array_unique([...array_keys($oldAttributes), ...array_keys($newAttributes)]) as $attributeId)
        {
          $record(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'PRODUCT_ATTRIBUTE_SAVED',
            'objectType' => 'produk', 'objectId' => (string) $targetId,
            'before' => $oldAttributes[$attributeId] ?? null, 'after' => $newAttributes[$attributeId] ?? null, 'reason' => $reason]);
        }
        $defaultVariant = null;
        foreach ($normalized['variants'] as $position => $variant)
        {
          if ($variant['active'] && ($defaultVariant === null
            || (isset($oldVariants[$variant['id']]) && (bool) $oldVariants[$variant['id']]['status_varian_utama'])))
          {
            $defaultVariant = $position;
          }
        }
        foreach ($normalized['variants'] as $position => $variant)
        {
          $variantId = $this->persist('varian_produk', $variant['id'], [...$this->columns($variant, ProductInput::VARIANT_FIELDS),
            'produk_id' => $targetId, 'urutan_tampil' => $position, 'status_varian_utama' => (int) ($position === ($defaultVariant ?? 0))]);
          $relations->writeAttributes($variantId, $variant['attributes'], true);
          if ($conversion !== null && $position === 0)
          {
            $conversion->assignToVariant($targetId, $variantId, $balances, (int) $actor['id']);
            $record(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'PRODUCT_PRIMARY_SKU_CONVERTED',
              'objectType' => 'produk', 'objectId' => (string) $targetId,
              'before' => ['sku' => $before['sku'], 'balance' => (int) $before['jumlah_stok_jual']],
              'after' => ['sku' => $variant['sku'], 'variantId' => $variantId, 'attributes' => $variant['attributes']],
              'reason' => $reason]);
          }
          $record(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'PRODUCT_VARIANT_SAVED',
            'objectType' => 'produk', 'objectId' => (string) $targetId,
            'before' => isset($oldVariants[$variantId]) ? [...$this->variantAudit($oldVariants[$variantId]),
              'attributes' => array_values(array_filter($existing['variants'], static fn (array $item): bool => (int) $item['id'] === $variantId))[0]['attributes']] : null,
            'after' => ['variantId' => $variantId, ...$variant], 'reason' => $reason]);
        }
        $connection->prepare('DELETE FROM gambar_produk WHERE produk_id = ?')->execute([$targetId]);
        foreach ($images as $position => $image)
        {
          $this->persist('gambar_produk', null, ['produk_id' => $targetId, 'varian_produk_id' => $imageVariants[$image['key']] ?? null,
            'kunci_penyimpanan_berkas' => $image['key'],
            'teks_alternatif_seo' => $image['alt'], 'urutan_tampil' => $position + 1, 'status_gambar_utama' => (int) ($position === 0),
            'lebar_piksel' => $image['width'], 'tinggi_piksel' => $image['height'], 'ukuran_byte' => $image['bytes']]);
        }
        $event = $record(['actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'PRODUCT_SAVED',
          'objectType' => 'produk', 'objectId' => (string) $targetId, 'before' => $beforeSnapshot,
          'after' => $this->productAudit($this->repository->product($targetId), $normalized), 'reason' => $reason]);
        if ($priceChanges !== [])
        {
          $this->notify($actor, $targetId, $normalized['name'], $event['id']);
        }
        return ['id' => (string) $targetId, 'deleted' => false, 'unpaidOrders' => $this->repository->unpaidOrders($targetId),
          'priceWarningQueued' => $priceChanges !== []];
      });
      return [...$result, 'isPreview' => false];
    }
    catch (HttpException $error)
    {
      $this->audit->recordBestEffort(['actorId' => (int) $actor['id'], 'role' => $actor['peran'],
        'action' => 'PRODUCT_CHANGE_DENIED', 'objectType' => 'produk', 'objectId' => (string) ($id ?? 'new'), 'result' => 'DITOLAK']);
      throw $error;
    }
    catch (PDOException $error)
    {
      if ($error->getCode() === '23000')
      {
        $this->audit->recordBestEffort(['actorId' => (int) $actor['id'], 'role' => $actor['peran'],
          'action' => 'PRODUCT_CHANGE_DENIED', 'objectType' => 'produk', 'objectId' => (string) ($id ?? 'new'), 'result' => 'DITOLAK']);
        throw new HttpException(409, 'PRODUCT_IN_USE', 'SKU/slug sudah digunakan atau produk masih memiliki referensi. Periksa data terbaru.');
      }
      throw $error;
    }
  }

  private function sku(string $sku, ?int $productId, ?int $variantId, array &$seen): void
  {
    if ($this->skuInUse($sku, $productId, $variantId, $seen))
    {
      throw new HttpException(409, 'SKU_DUPLICATE', 'SKU sudah dipakai produk/varian lain, termasuk yang nonaktif.');
    }
    $seen[strtolower($sku)] = true;
  }

  private function skuInUse(string $sku, ?int $productId, ?int $variantId, array $seen): bool
  {
    return isset($seen[strtolower($sku)])
      || $this->repository->rows('SELECT id FROM produk WHERE sku = ? AND id <> ?', [$sku, $productId ?? 0]) !== []
      || $this->repository->rows('SELECT id FROM varian_produk WHERE sku_varian = ? AND id <> ?', [$sku, $variantId ?? 0]) !== [];
  }

  private function completeSkus(array $product, int $id, array $seen): array
  {
    if ($product['sku'] !== '' && !in_array('', array_column($product['variants'], 'sku'), true))
    {
      return $product;
    }

    $category = (new TaxonomyRepository($this->connection))->row('categories', $product['primaryCategory'], true);
    $prefix = ProductSku::prefix($id, $category['kode_kategori'], $product['name'], $product['skuName']);
    if ($product['sku'] === '')
    {
      $base = ProductSku::base($prefix, $product['skuVariant'], $product['skuSuffix']);
      $product['sku'] = $this->automaticSku($base, $id, $seen);
      $this->persist('produk', $id, ['sku' => $product['sku']]);
    }
    foreach ($product['variants'] as $index => $variant)
    {
      if ($variant['sku'] === '')
      {
        $base = ProductSku::base($prefix, $variant['name'], $product['skuSuffix']);
        $product['variants'][$index]['sku'] = $this->automaticSku($base, null, $seen);
      }
    }
    return $product;
  }

  private function automaticSku(string $base, ?int $productId, array &$seen): string
  {
    for ($attempt = 1; $attempt <= 1000; $attempt++)
    {
      $candidate = ProductSku::candidate($base, $attempt);
      if (!$this->skuInUse($candidate, $productId, null, $seen))
      {
        $seen[strtolower($candidate)] = true;
        return $candidate;
      }
    }
    throw new HttpException(409, 'SKU_DUPLICATE', 'SKU otomatis belum tersedia. Isi SKU unik secara manual.');
  }

  private function images(array $input, int $actorId, array $existing): array
  {
    $images = [];
    foreach ($input as $image)
    {
      TaxonomyInput::fields($image, ['key', 'proof', 'alt']);
      $key = TaxonomyInput::text($image, 'key', 1, 255);
      if (isset($images[$key]))
      {
        TaxonomyInput::fail('Foto yang sama tidak boleh diulang.');
      }
      $old = in_array($key, array_column($existing, 'key'), true);
      $images[$key] = ['key' => $key, 'alt' => TaxonomyInput::text($image, 'alt', 2, 150),
        ...$this->media->verify($key, is_string($image['proof'] ?? null) ? $image['proof'] : null, $actorId, $old)];
    }
    return array_values($images);
  }

  private function priceChanges(array $old, array $new, array &$changes): void
  {
    $percent = (new SystemParameterStore($this->connection))->value('P-24')['percent'];
    foreach (['price', 'salePrice'] as $field)
    {
      $previous = (int) ($old[$field] ?? $old['price']);
      $next = (int) ($new[$field] ?? $new['price']);
      if ($previous !== $next && ($previous === 0 || abs($next - $previous) * 100 > $previous * $percent))
      {
        $changes[] = ['sku' => $new['sku'], 'field' => $field, 'previous' => $previous, 'next' => $next];
      }
    }
    $periodChanged = false;
    foreach (['saleStart', 'saleEnd'] as $key)
    {
      $next = $new[$key] === null ? null : str_replace('T', ' ', substr($new[$key], 0, 19));
      $periodChanged = $periodChanged || $old[$key] !== $next;
    }
    if ($periodChanged && $new['salePrice'] !== null && (int) $old['price'] > 0
      && abs((int) $old['price'] - $new['salePrice']) * 100 > (int) $old['price'] * $percent)
    {
      $changes[] = ['sku' => $new['sku'], 'field' => 'discountPeriod'];
    }
  }

  private function delete(array $actor, string $action, int $id, array $input, string $reason, callable $record): array
  {
    $product = $this->repository->product($id);
    $variantId = $action === 'variant-delete' ? TaxonomyInput::id($input['variantId'] ?? null) : null;
    $variants = $this->repository->variants($id);
    if ($variantId !== null)
    {
      $variants = array_values(array_filter($variants, static fn (array $variant): bool => (int) $variant['id'] === $variantId));
      if ($variants === [])
      {
        throw new HttpException(404, 'VARIANT_NOT_FOUND', 'Varian tidak ditemukan pada produk ini.');
      }
    }
    $used = $this->repository->references('produk', $id) > 0 || (int) $product['jumlah_stok_jual'] !== 0
      || (int) $product['jumlah_unit_terjual'] > 0;
    foreach ($variants as $variant)
    {
      $used = $used || $this->repository->references('varian_produk', (int) $variant['id']) > 0
        || (int) $variant['jumlah_stok_varian'] !== 0
        || ($variantId !== null && $variant['sku_varian'] === $product['sku']);
    }
    if ($used)
    {
      throw new HttpException(409, 'PRODUCT_IN_USE', 'Produk/varian memiliki transaksi, saldo, buku besar atau referensi lain. Gunakan status nonaktif.');
    }
    if ($variantId === null)
    {
      $this->connection->prepare('DELETE FROM varian_produk WHERE produk_id = ?')->execute([$id]);
    }
    $this->connection->prepare('DELETE FROM ' . ($variantId === null ? 'produk' : 'varian_produk') . ' WHERE id = ?')->execute([$variantId ?? $id]);
    if ($variantId !== null && $this->repository->variants($id) === [])
    {
      $this->connection->prepare('UPDATE produk SET memiliki_varian = 0 WHERE id = ?')->execute([$id]);
    }
    $record(['actorId' => (int) $actor['id'], 'role' => $actor['peran'],
      'action' => $variantId === null ? 'PRODUCT_DELETED' : 'PRODUCT_VARIANT_DELETED', 'objectType' => 'produk',
      'objectId' => (string) $id, 'before' => ['sku' => $product['sku'], 'variantId' => $variantId], 'reason' => $reason]);
    return ['id' => (string) $id, 'deleted' => $variantId === null];
  }

  private function notify(array $actor, int $id, string $name, int $eventId): void
  {
    $recipients = $this->repository->rows("SELECT id, email FROM akun_pengguna WHERE status_akun = 'AKTIF'
      AND (peran = 'SUPERADMIN' OR id = ?) ORDER BY id", [$actor['id']]);
    $outbox = new AuthMailOutbox($this->connection, new SecretBoxCrypto($this->settings['appKey'], $this->settings['previousAppKey'] ?? null));
    $target = '/pages/staff/products.html?product=' . $id;
    $message = 'Perubahan harga besar pada produk ' . mb_substr($name, 0, 150) . '. Periksa harga baru dan riwayat audit. Pesanan lama tetap memakai snapshot.';
    foreach ($recipients as $recipient)
    {
      $mailId = $outbox->enqueue($recipient, 'N_19', 'Peringatan perubahan harga produk', $message, 'catalog-price:' . $eventId . ':' . $recipient['id']);
      $this->persist('notifikasi', null, ['akun_pengguna_id' => $recipient['id'], 'antrean_keluar_id' => $mailId,
        'kode_notifikasi' => 'N_19', 'kanal_notifikasi' => 'DASBOR_INTERNAL', 'judul_notifikasi' => 'Perubahan harga besar',
        'isi_ringkasan' => $message, 'tautan_tujuan_internal' => $target]);
    }
  }

  private function persist(string $table, ?int $id, array $columns): int
  {
    $sql = $id === null ? 'INSERT INTO ' . $table . ' (' . implode(', ', array_keys($columns)) . ') VALUES ('
      . implode(', ', array_fill(0, count($columns), '?')) . ')'
      : 'UPDATE ' . $table . ' SET ' . implode(', ', array_map(static fn (string $key): string => $key . ' = ?', array_keys($columns))) . ' WHERE id = ?';
    $this->connection->prepare($sql)->execute([...array_values($columns), ...($id === null ? [] : [$id])]);
    return $id ?? (int) $this->connection->lastInsertId();
  }

  private function columns(array $input, array $fields): array
  {
    $columns = [];
    foreach ($fields as $key => $column)
    {
      $value = $input[$key];
      if ($key === 'active')
      {
        $value = $value ? 'AKTIF' : 'NONAKTIF';
      }
      elseif (is_bool($value))
      {
        $value = (int) $value;
      }
      elseif (in_array($key, ['saleStart', 'saleEnd', 'publishStart', 'publishEnd'], true) && $value !== null)
      {
        $value = str_replace('T', ' ', substr($value, 0, 19));
      }
      elseif ($key === 'promoLabel' && $value === '')
      {
        $value = null;
      }
      $columns[$column] = $value;
    }
    return $columns;
  }

  private function values(array $row, array $fields): array
  {
    $result = [];
    foreach ($fields as $key => $column)
    {
      $result[$key] = $row[$column];
    }
    return $result;
  }

  private function combination(array $attributes): string
  {
    $values = [];
    foreach ($attributes as $attribute)
    {
      $values[(int) $attribute['attributeId']] = array_map('intval', $attribute['optionIds']);
    }
    ksort($values, SORT_NUMERIC);
    return json_encode($values, JSON_THROW_ON_ERROR);
  }

  private function productAudit(array $row, array $details): array
  {
    $snapshot = [];
    foreach (ProductInput::FIELDS as $key => $column)
    {
      if (in_array($key, ['description', 'care'], true))
      {
        $snapshot[$key . 'Digest'] = hash('sha256', $row[$column] ?? '');
      }
      else
      {
        $snapshot[$key] = $row[$column];
      }
    }
    return [...$snapshot, 'categoryIds' => $details['categoryIds'], 'primaryCategory' => $details['primaryCategory'],
      'careSectionsDigest' => hash('sha256', json_encode($details['careSections'], JSON_THROW_ON_ERROR)),
      'attributesDigest' => hash('sha256', json_encode($details['attributes'], JSON_THROW_ON_ERROR)),
      'images' => array_map(static fn (array $image): array => ['key' => $image['key'], 'alt' => $image['alt']], $details['images'])];
  }

  private function variantAudit(array $row): array
  {
    return ['variantId' => $row['id'], ...$this->values($row, ProductInput::VARIANT_FIELDS)];
  }
}
