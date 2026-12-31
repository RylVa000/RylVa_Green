<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use PDO;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetOrders;
use RylvaGreen\Domain\Settings\SystemParameterStore;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\TransactionManager;

final class CartService
{
  private const MAX_LINES = 500;

  public function __construct(private readonly PDO $connection)
  {
  }

  public function read(?int $owner, array $guestItems = []): array
  {
    $read = function () use ($owner, $guestItems): array
    {
      $settings = new SystemParameterStore($this->connection);
      $retention = $settings->value('P-25');
      $cartId = $owner === null ? null : $this->currentCart($owner, $retention['accountDays']);
      $lines = $owner === null ? $this->guestLines($guestItems) : $this->accountLines($cartId);
      return $this->snapshot($owner, $cartId, $lines, $settings->value('P-05'), $retention);
    };
    return $this->connection->inTransaction() ? $read() : (new TransactionManager($this->connection))->run($read);
  }

  public function lockOwner(int $owner): void
  {
    if ($this->rows("SELECT id FROM akun_pengguna WHERE id = ? AND peran = 'CUSTOMER' AND status_akun = 'AKTIF' FOR UPDATE", [$owner]) === [])
    {
      throw new HttpException(403, 'ACCESS_DENIED', 'Akun pelanggan tidak dapat mengubah keranjang.');
    }
  }

  public function merge(int $owner, array $input): array
  {
    TaxonomyInput::fields($input, ['key', 'items']);
    $key = $input['key'] ?? null;
    if (!is_string($key) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $key)
      || !isset($input['items']) || !is_array($input['items']))
    {
      TaxonomyInput::fail('Identitas keranjang tamu tidak valid.');
    }
    $guest = $this->guestLines($input['items']);
    $token = hash('sha256', $owner . ':' . $key);
    return (new TransactionManager($this->connection))->run(function () use ($owner, $guest, $token): array
    {
      $this->lockOwner($owner);
      if ($this->rows('SELECT id FROM keranjang WHERE akun_pengguna_id = ? AND token_keranjang_tamu = ?', [$owner, $token]))
      {
        return [...$this->read($owner), 'mergeNotice' => 'Keranjang tamu sudah digabung. Periksa jumlah pada keranjang akun.'];
      }
      $settings = new SystemParameterStore($this->connection);
      $limits = $settings->value('P-05');
      $cartId = $this->currentCart($owner, $settings->value('P-25')['accountDays']);
      $lines = $this->accountLines($cartId);
      $skus = (new PublicCatalogRepository($this->connection))->cartSkus(array_values(array_unique(array_column($guest, 'productId'))));
      $productUnits = [];
      $total = 0;
      foreach ($lines as $line)
      {
        $id = $line['productId'];
        $productUnits[$id] = ($productUnits[$id] ?? 0) + $line['quantity'];
        $total += $line['quantity'];
      }
      $adjusted = false;
      foreach ($guest as $lineKey => $line)
      {
        $sku = $skus[$lineKey] ?? null;
        $id = $line['productId'];
        $existing = $lines[$lineKey]['quantity'] ?? 0;
        $added = max(0, min($line['quantity'], (int) ($sku['availableStock'] ?? 0) - $existing,
          $limits['perProduct'] - ($productUnits[$id] ?? 0), $limits['perOrder'] - $total));
        if (!isset($lines[$lineKey]) && count($lines) >= self::MAX_LINES)
        {
          $added = 0;
        }
        $adjusted = $adjusted || $added < $line['quantity'];
        if ($added > 0)
        {
          $cartId ??= $this->createCart($owner);
          $rowId = $this->persist($cartId, [...$line, 'quantity' => $existing + $added],
            $lines[$lineKey]['rowId'] ?? null, $sku['unit']);
          $lines[$lineKey] = [...$line, 'quantity' => $existing + $added, 'rowId' => $rowId];
          $productUnits[$id] = ($productUnits[$id] ?? 0) + $added;
          $total += $added;
        }
      }
      $this->connection->prepare("INSERT INTO keranjang (akun_pengguna_id, token_keranjang_tamu, status_keranjang)
        VALUES (?, ?, 'DIGABUNGKAN')")->execute([$owner, $token]);
      return [...$this->read($owner), 'mergeNotice' => $adjusted
        ? 'Keranjang tamu digabung. Item atau jumlah yang melampaui stok dan batas pembelian telah disesuaikan.'
        : 'Keranjang tamu digabung ke akun.'];
    });
  }

  public function consume(int $owner, array $items): void
  {
    $cartId = $this->currentCart($owner, (new SystemParameterStore($this->connection))->value('P-25')['accountDays']);
    foreach ($items as $item)
    {
      $identity = [$cartId, $item['productId'], $item['variantId']];
      $where = "keranjang_id = ? AND produk_id = ? AND varian_produk_id <=> ? AND hash_sidik_konfigurasi = 'STANDAR'";
      if (isset($item['configurationRef']))
      {
        $identity = [$cartId, substr($item['lineId'], 3)];
        $where = 'keranjang_id = ? AND id = ?';
      }
      $quantity = $item['quantity'];
      $remaining = $this->connection->prepare("UPDATE item_keranjang_belanja SET kuantitas = kuantitas - ?
        WHERE $where AND kuantitas > ?");
      $remaining->execute([$quantity, ...$identity, $quantity]);
      if ($remaining->rowCount() === 0)
      {
        $this->connection->prepare("DELETE FROM item_keranjang_belanja WHERE $where")->execute($identity);
      }
    }
    $this->connection->prepare("UPDATE keranjang SET waktu_aktivitas_terakhir = UTC_TIMESTAMP(),
      status_keranjang = IF(EXISTS (SELECT 1 FROM item_keranjang_belanja WHERE keranjang_id = ?), 'AKTIF', 'DIKONVERSI_PESANAN')
      WHERE id = ?")->execute([$cartId, $cartId]);
  }

  public function change(?int $owner, array $input): array
  {
    TaxonomyInput::fields($input, ['mode', 'operation', 'revision', 'items', 'productId', 'variantId', 'quantity', 'lineId']);
    $mode = $owner === null ? 'guest' : 'account';
    if (($input['mode'] ?? null) !== $mode)
    {
      throw new HttpException(409, 'CART_CHANGED', 'Sesi keranjang berubah. Muat ulang keranjang sebelum melanjutkan.');
    }
    $operation = $input['operation'] ?? null;
    if (!in_array($operation, ['add', 'set', 'remove'], true))
    {
      TaxonomyInput::fail('Tindakan keranjang tidak valid.');
    }
    if (isset($input['lineId']))
    {
      if ($owner === null || $operation === 'add' || !preg_match('/^bq-[1-9][0-9]*$/D', (string) $input['lineId']))
      {
        TaxonomyInput::fail('Rakitan keranjang tidak valid.');
      }
      return $this->changeBouquet($owner, $input, $operation);
    }
    $identity = $this->identity($input);
    $key = $this->key($identity);
    $quantity = $operation === 'remove' ? null : $this->quantity($input['quantity'] ?? null);
    if ($owner === null && (!isset($input['items']) || !is_array($input['items'])))
    {
      TaxonomyInput::fail('Isi keranjang tamu tidak valid.');
    }

    return (new TransactionManager($this->connection))->run(function () use ($owner, $input, $operation, $identity, $key, $quantity): array
    {
      if ($owner !== null)
      {
        // Serialize all writes for this owner, including simultaneous first additions.
        $this->lockOwner($owner);
      }
      $settings = new SystemParameterStore($this->connection);
      $retention = $settings->value('P-25');
      $limits = $settings->value('P-05');
      $cartId = $owner === null ? null : $this->currentCart($owner, $retention['accountDays']);
      $lines = $owner === null ? $this->guestLines($input['items']) : $this->accountLines($cartId);
      if ($owner !== null && ($input['revision'] ?? null) !== $this->revision($cartId, $lines))
      {
        throw new HttpException(409, 'CART_CHANGED', 'Keranjang sudah berubah. Muat ulang sebelum mengirim perubahan.');
      }
      $previous = $lines[$key] ?? null;
      if ($operation !== 'add' && $previous === null)
      {
        throw new HttpException(409, 'CART_ITEM_MISSING', 'Item sudah tidak ada di keranjang aktif.');
      }
      if ($quantity === null)
      {
        unset($lines[$key]);
      }
      else
      {
        $next = $operation === 'add' ? $quantity + ($previous['quantity'] ?? 0) : $quantity;
        $lines[$key] = [...$identity, 'quantity' => $next, 'rowId' => $previous['rowId'] ?? null];
      }
      if (count($lines) > self::MAX_LINES)
      {
        throw new HttpException(422, 'CART_LIMIT', 'Keranjang sudah mencapai batas baris. Kurangi beberapa item.');
      }
      $snapshot = $this->snapshot($owner, $cartId, $lines, $limits, $retention);
      if ($quantity !== null)
      {
        $this->validateChange($snapshot['items'], $key, $limits, $previous['quantity'] ?? 0);
      }
      if ($owner !== null)
      {
        $cartId ??= $this->createCart($owner);
        $item = array_column($snapshot['items'], null, 'lineId')[$key] ?? null;
        $rowId = $this->persist($cartId, $lines[$key] ?? null, $previous['rowId'] ?? null, $item['unit'] ?? '');
        if (isset($lines[$key]))
        {
          $lines[$key]['rowId'] = $rowId;
        }
        $snapshot['revision'] = $this->revision($cartId, $lines);
      }
      return $snapshot;
    });
  }

  private function snapshot(?int $owner, ?int $cartId, array $lines, array $limits, array $retention): array
  {
    $skus = (new PublicCatalogRepository($this->connection))->cartSkus(array_values(array_unique(array_column($lines, 'productId'))));
    $items = [];
    foreach ($lines as $key => $line)
    {
      if (isset($line['bouquet']))
      {
        $items[] = $this->bouquetItem($key, $line);
        continue;
      }
      $sku = $skus[$key] ?? null;
      $availableStock = (int) ($sku['availableStock'] ?? 0);
      $physicalAvailable = (int) ($sku['physicalAvailableStock'] ?? $availableStock);
      $unit = strtolower($sku['unit'] ?? '');
      $unitLabel = $unit !== '' ? $unit : 'unit';
      $batchShortage = $sku !== null && !empty($sku['batchRequired']) && $availableStock < $physicalAvailable;
      $issue = '';
      $stockIssue = null;
      if ($sku === null)
      {
        $issue = 'Produk ini sedang tidak tersedia atau sudah tidak tayang. Hapus untuk melanjutkan Checkout.';
        $stockIssue = ['available' => 0, 'reason' => $issue];
      }
      elseif ($availableStock < 1)
      {
        $issue = $batchShortage
          ? 'Stok batch layak jual habis atau kedaluwarsa. Hapus item ini untuk melanjutkan Checkout.'
          : 'Stok produk sedang habis. Hapus item ini untuk melanjutkan Checkout.';
        $stockIssue = ['available' => 0, 'reason' => $issue];
      }
      elseif ($line['quantity'] > $availableStock)
      {
        $issue = $batchShortage
          ? 'Stok batch layak jual tersisa ' . $availableStock . ' ' . $unitLabel . '. Kurangi jumlah agar dapat di-checkout.'
          : 'Stok tersedia tersisa ' . $availableStock . ' ' . $unitLabel . '. Kurangi jumlah agar dapat di-checkout.';
        $stockIssue = ['available' => $availableStock, 'reason' => $issue];
      }
      $items[] = [
        'lineId' => $key, 'productId' => (string) $line['productId'],
        'variantId' => $line['variantId'] === null ? null : (string) $line['variantId'],
        'quantity' => $line['quantity'], 'name' => $sku['productName'] ?? 'Produk tidak tersedia',
        'variant' => $line['variantId'] === null ? '' : ($sku['name'] ?? 'Varian tidak tersedia'),
        'sku' => $sku['sku'] ?? '', 'attributes' => $sku['sku'] ?? '', 'slug' => $sku['slug'] ?? null,
        'unit' => $unit, 'available' => $sku !== null,
        'handling' => ($sku['handling'] ?? '') === 'MUDAH_LAYU' ? 'perishable' : 'durable',
        'availableStock' => $availableStock,
        'price' => $sku === null ? null : (int) $sku['price'],
        'basePrice' => $sku === null ? null : (int) $sku['basePrice'],
        'image' => isset($sku['imageKey']) ? '/catalog/image?key=' . rawurlencode($sku['imageKey']) : null,
        'selected' => $sku !== null && $availableStock >= $line['quantity'],
        ...($issue !== '' ? ['issue' => $issue] : []),
        ...($stockIssue !== null ? ['stockIssue' => $stockIssue] : []),
      ];
    }
    return ['items' => $items, 'mode' => $owner === null ? 'guest' : 'account',
      'limits' => [...$limits, 'lowStock' => 5], 'guestDays' => $retention['guestDays'],
      'revision' => $this->revision($cartId, $lines)];
  }

  private function validateChange(array $items, string $key, array $limits, int $previous): void
  {
    $changed = array_column($items, null, 'lineId')[$key];
    if (!$changed['available'] || $changed['quantity'] > $changed['availableStock'])
    {
      throw new HttpException(422, 'CART_STOCK', 'Jumlah melebihi stok terbaru untuk SKU ini atau produk tidak lagi tersedia.');
    }
    if ($changed['quantity'] <= $previous)
    {
      return;
    }
    $productUnits = array_sum(array_column(array_filter($items,
      static fn (array $item): bool => $item['productId'] === $changed['productId']), 'quantity'));
    if ($productUnits > $limits['perProduct'] || array_sum(array_column($items, 'quantity')) > $limits['perOrder'])
    {
      throw new HttpException(422, 'CART_LIMIT', 'Batas jumlah keranjang tercapai. Kurangi jumlah atau hubungi toko untuk pesanan besar.');
    }
  }

  private function currentCart(int $owner, int $days): ?int
  {
    $rows = $this->rows("SELECT id FROM keranjang WHERE akun_pengguna_id = ? AND status_keranjang = 'AKTIF'
      AND waktu_aktivitas_terakhir >= TIMESTAMPADD(DAY, ?, UTC_TIMESTAMP()) ORDER BY id DESC LIMIT 1", [$owner, -$days]);
    return $rows === [] ? null : (int) $rows[0]['id'];
  }

  private function createCart(int $owner): int
  {
    $this->connection->prepare("UPDATE keranjang SET status_keranjang = 'KEDALUWARSA'
      WHERE akun_pengguna_id = ? AND status_keranjang = 'AKTIF'")->execute([$owner]);
    $this->connection->prepare('INSERT INTO keranjang (akun_pengguna_id, waktu_aktivitas_terakhir)
      VALUES (?, UTC_TIMESTAMP())')->execute([$owner]);
    return (int) $this->connection->lastInsertId();
  }

  private function accountLines(?int $cartId): array
  {
    if ($cartId === null)
    {
      return [];
    }
    $lines = [];
    foreach ($this->rows("SELECT i.id, i.produk_id, i.varian_produk_id, i.kuantitas, i.hash_sidik_konfigurasi,
      r.konfigurasi_json, r.harga_disetujui, r.versi_disetujui FROM item_keranjang_belanja i
      LEFT JOIN rakitan_buket_keranjang r ON r.item_keranjang_id = i.id
      WHERE i.keranjang_id = ? AND (i.hash_sidik_konfigurasi = 'STANDAR' OR r.item_keranjang_id IS NOT NULL) ORDER BY i.id", [$cartId]) as $row)
    {
      $line = ['rowId' => (int) $row['id'], 'productId' => (int) $row['produk_id'],
        'variantId' => $row['varian_produk_id'] === null ? null : (int) $row['varian_produk_id'], 'quantity' => (int) $row['kuantitas']];
      if ($row['konfigurasi_json'] !== null)
      {
        $line['bouquet'] = json_decode($row['konfigurasi_json'], true, 32, JSON_THROW_ON_ERROR);
        $line['approvedPrice'] = (int) $row['harga_disetujui'];
        $line['approvedVersion'] = (int) $row['versi_disetujui'];
        $lines['bq-' . $row['id']] = $line;
      }
      else
      {
        $lines[$this->key($line)] = $line;
      }
    }
    return $lines;
  }

  private function bouquetItem(string $key, array $line): array
  {
    $draft = [...$line['bouquet'], 'quantity' => $line['quantity']];
    $service = new BouquetOrders($this->connection);
    $quote = null;
    $available = false;
    $stock = 0;
    try
    {
      $quote = $service->quote($draft);
      $stock = $service->available($quote['needs']);
      $available = $quote['version'] === $line['approvedVersion'] && $quote['unitPrice'] === $line['approvedPrice'];
    }
    catch (HttpException)
    {
      // Preserve the cart line so the customer can remove or edit an outdated configuration.
    }
    $summary = [];
    foreach ($quote['baseMaterials'] ?? [] as $material)
    {
      $quantity = rtrim(rtrim(number_format($material['quantity'], 2, ',', ''), '0'), ',');
      $summary[] = 'Bahan dasar (tetap): ' . $material['name'] . ' – ' . $quantity . ' ' . $material['unit'] . ' per buket';
    }
    foreach ($quote['choices'] ?? [] as $choice)
    {
      $summary[] = 'Pilihan: ' . $choice;
    }
    $imageKey = $this->rows('SELECT ' . PublicCatalogRepository::skuImageSql('p.id', 'NULL') . ' AS imageKey
      FROM produk p WHERE p.id = ?', [$line['productId']])[0]['imageKey'] ?? null;

    foreach (['theme' => 'Tema', 'message' => 'Kartu', 'sender' => 'Dari', 'note' => 'Catatan florist'] as $field => $label)
    {
      if ($draft[$field] !== '')
      {
        $summary[] = $label . ': ' . $draft[$field];
      }
    }
    return ['lineId' => $key, 'productId' => (string) $line['productId'], 'variantId' => null,
      'quantity' => $line['quantity'], 'name' => $draft['label'] ?: ($quote['name'] ?? 'Buket Kustom'),
      'variant' => $quote['variant'] ?? 'Rakitan buket', 'sku' => $quote['sku'] ?? '', 'attributes' => 'Buket Kustom',
      'slug' => null, 'unit' => 'buket', 'available' => $available, 'availableStock' => $stock,
      'handling' => $quote['handling'] ?? 'perishable', 'price' => $line['approvedPrice'], 'basePrice' => $line['approvedPrice'],
      'configurationBasePrice' => $quote['basePrice'] ?? null,
      'image' => $imageKey ? '/catalog/image?key=' . rawurlencode($imageKey) : null, 'selected' => $available && $stock >= $line['quantity'],
      'configuration' => $summary, 'configurationRef' => $key, 'configurationDraft' => $draft, 'hasBouquetCard' => $draft['message'] !== '',
      'configurationRevision' => $line['approvedVersion'],
      'issue' => !$available ? 'Rakitan berubah atau belum tersedia. Buka Ubah rakitan untuk memeriksa pilihan dan harga terbaru.'
        : ($stock < $line['quantity'] ? 'Stok bahan buket belum mencukupi untuk jumlah ini.' : '')];
  }

  public function saveBouquet(int $owner, array $input): array
  {
    TaxonomyInput::fields($input, ['draft', 'lineId', 'revision', 'idempotencyKey', 'unitPrice', 'version']);
    $key = TaxonomyInput::text($input, 'idempotencyKey', 36, 36);
    if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $key) || !is_array($input['draft'] ?? null))
    {
      TaxonomyInput::fail('Identitas rakitan tidak valid.');
    }
    return (new TransactionManager($this->connection))->run(function () use ($owner, $input, $key): array
    {
      $this->lockOwner($owner);
      $fingerprint = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
      $previous = $this->rows('SELECT * FROM aksi_rakitan_buket WHERE kunci = ?', [$key])[0] ?? null;
      if ($previous)
      {
        if ((int) $previous['akun_pengguna_id'] !== $owner || !hash_equals($previous['sidik'], $fingerprint))
        {
          throw new HttpException(409, 'CART_CHANGED', 'Identitas rakitan sudah digunakan.');
        }
        return ['cart' => $this->read($owner)];
      }
      $service = new BouquetOrders($this->connection);
      $quote = $service->quote($input['draft']);
      if (($input['unitPrice'] ?? null) !== $quote['unitPrice'])
      {
        throw new HttpException(
          409,
          'BOUQUET_PRICE_CHANGED',
          'Harga rakitan berubah. Tinjau harga terbaru sebelum menyimpan.',
          [
            'oldPrice' => is_int($input['unitPrice'] ?? null) ? $input['unitPrice'] : null,
            'newPrice' => $quote['unitPrice'],
            'version' => $quote['version'],
          ]
        );
      }
      if (($input['version'] ?? null) !== $quote['version'])
      {
        throw new HttpException(409, 'CART_CHANGED', 'Konfigurasi berubah. Hitung ulang dan setujui pilihan terbaru.');
      }
      $settings = new SystemParameterStore($this->connection);
      $limits = $settings->value('P-05');
      $cartId = $this->currentCart($owner, $settings->value('P-25')['accountDays']);
      $lines = $this->accountLines($cartId);
      if (($input['revision'] ?? null) !== $this->revision($cartId, $lines))
      {
        throw new HttpException(409, 'CART_CHANGED', 'Keranjang berubah. Muat ulang sebelum menyimpan rakitan.');
      }
      $edit = $input['lineId'] ?? null;
      if ($edit !== null && (!is_string($edit) || !isset($lines[$edit]['bouquet'])))
      {
        throw new HttpException(409, 'CART_ITEM_MISSING', 'Rakitan sudah tidak tersedia.');
      }
      $draft = $quote['draft'];
      $quantity = $draft['quantity'];
      unset($draft['quantity']);
      $identity = hash('sha256', json_encode($draft, JSON_THROW_ON_ERROR));
      $cartId ??= $this->createCart($owner);
      $duplicate = $this->rows('SELECT id, kuantitas FROM item_keranjang_belanja WHERE keranjang_id = ? AND produk_id = ?
        AND hash_sidik_konfigurasi = ? FOR UPDATE', [$cartId, $quote['productId'], $identity])[0] ?? null;
      $old = $edit !== null ? $lines[$edit] : null;
      if ($duplicate && (!$old || (int) $duplicate['id'] !== $old['rowId']))
      {
        $quantity += (int) $duplicate['kuantitas'];
      }
      $ignore = array_filter([$old['rowId'] ?? null, $duplicate ? (int) $duplicate['id'] : null]);
      $remaining = array_filter($lines, fn (array $line): bool => !in_array($line['rowId'], $ignore, true));
      $total = array_sum(array_column($remaining, 'quantity')) + $quantity;
      $productTotal = array_sum(array_column(array_filter($remaining, fn (array $line): bool =>
        (string) $line['productId'] === $quote['productId']), 'quantity')) + $quantity;
      if ($quantity > $service->available($quote['needs']) || $productTotal > $limits['perProduct'] || $total > $limits['perOrder']
        || count($remaining) >= self::MAX_LINES)
      {
        throw new HttpException(409, 'CART_STOCK', 'Stok bahan atau batas jumlah keranjang tidak mencukupi.');
      }
      if ($old && $duplicate && $old['rowId'] !== (int) $duplicate['id'])
      {
        $this->connection->prepare('DELETE FROM item_keranjang_belanja WHERE id = ? AND keranjang_id = ?')->execute([$old['rowId'], $cartId]);
      }
      $rowId = $duplicate['id'] ?? $old['rowId'] ?? null;
      if ($rowId === null)
      {
        $this->connection->prepare("INSERT INTO item_keranjang_belanja (keranjang_id, produk_id, kuantitas, satuan_jual_saat_ini, hash_sidik_konfigurasi)
          VALUES (?, ?, ?, 'BUKET', ?)")->execute([$cartId, $quote['productId'], $quantity, $identity]);
        $rowId = (int) $this->connection->lastInsertId();
      }
      else
      {
        $this->connection->prepare('UPDATE item_keranjang_belanja SET produk_id = ?, kuantitas = ?, hash_sidik_konfigurasi = ? WHERE id = ? AND keranjang_id = ?')
          ->execute([$quote['productId'], $quantity, $identity, $rowId, $cartId]);
      }
      $this->connection->prepare('INSERT INTO rakitan_buket_keranjang (item_keranjang_id, resep_buket_id, konfigurasi_json, harga_disetujui, versi_disetujui)
        VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE resep_buket_id = VALUES(resep_buket_id), konfigurasi_json = VALUES(konfigurasi_json),
        harga_disetujui = VALUES(harga_disetujui), versi_disetujui = VALUES(versi_disetujui)')
        ->execute([$rowId, $quote['recipeId'], json_encode($draft, JSON_THROW_ON_ERROR), $quote['unitPrice'], $quote['version']]);
      $this->connection->prepare('INSERT INTO aksi_rakitan_buket (kunci, akun_pengguna_id, sidik) VALUES (?, ?, ?)')->execute([$key, $owner, $fingerprint]);
      $this->connection->prepare('UPDATE keranjang SET waktu_aktivitas_terakhir = UTC_TIMESTAMP() WHERE id = ?')->execute([$cartId]);
      return ['cart' => $this->read($owner), 'merged' => (bool) $duplicate && (!$old || (int) $duplicate['id'] !== $old['rowId'])];
    });
  }

  private function changeBouquet(int $owner, array $input, string $operation): array
  {
    return (new TransactionManager($this->connection))->run(function () use ($owner, $input, $operation): array
    {
      $this->lockOwner($owner);
      $settings = new SystemParameterStore($this->connection);
      $retention = $settings->value('P-25');
      $limits = $settings->value('P-05');
      $cartId = $this->currentCart($owner, $retention['accountDays']);
      $lines = $this->accountLines($cartId);
      $key = $input['lineId'];
      if (($input['revision'] ?? null) !== $this->revision($cartId, $lines) || !isset($lines[$key]['bouquet']))
      {
        throw new HttpException(409, 'CART_CHANGED', 'Keranjang berubah. Muat ulang rakitan.');
      }
      $rowId = $lines[$key]['rowId'];
      if ($operation === 'remove')
      {
        $this->persist($cartId, null, $rowId, '');
      }
      else
      {
        $previous = $lines[$key]['quantity'];
        $lines[$key]['quantity'] = $this->quantity($input['quantity'] ?? null);
        $snapshot = $this->snapshot($owner, $cartId, $lines, $limits, $retention);
        $this->validateChange($snapshot['items'], $key, $limits, $previous);
        $this->persist($cartId, $lines[$key], $rowId, 'buket');
      }
      return $this->read($owner);
    });
  }

  private function guestLines(array $items): array
  {
    if (!array_is_list($items) || count($items) > self::MAX_LINES)
    {
      TaxonomyInput::fail('Daftar item keranjang tamu tidak valid.');
    }
    $lines = [];
    foreach ($items as $item)
    {
      if (!is_array($item))
      {
        TaxonomyInput::fail('Item keranjang tamu tidak valid.');
      }
      TaxonomyInput::fields($item, ['productId', 'variantId', 'quantity']);
      $line = [...$this->identity($item), 'quantity' => $this->quantity($item['quantity'] ?? null)];
      $key = $this->key($line);
      if (isset($lines[$key]))
      {
        TaxonomyInput::fail('Item keranjang tamu berulang.');
      }
      $lines[$key] = $line;
    }
    return $lines;
  }

  private function persist(int $cartId, ?array $line, ?int $rowId, string $unit): ?int
  {
    if ($line === null)
    {
      $this->connection->prepare('DELETE FROM item_keranjang_belanja WHERE id = ? AND keranjang_id = ?')->execute([$rowId, $cartId]);
    }
    elseif ($rowId === null)
    {
      $this->connection->prepare('INSERT INTO item_keranjang_belanja
        (keranjang_id, produk_id, varian_produk_id, kuantitas, satuan_jual_saat_ini) VALUES (?, ?, ?, ?, ?)')
        ->execute([$cartId, $line['productId'], $line['variantId'], $line['quantity'], strtoupper($unit)]);
      $rowId = (int) $this->connection->lastInsertId();
    }
    else
    {
      $this->connection->prepare('UPDATE item_keranjang_belanja SET kuantitas = ?, satuan_jual_saat_ini = ?
        WHERE id = ? AND keranjang_id = ?')->execute([$line['quantity'], strtoupper($unit), $rowId, $cartId]);
    }
    $this->connection->prepare('UPDATE keranjang SET waktu_aktivitas_terakhir = UTC_TIMESTAMP() WHERE id = ?')->execute([$cartId]);
    return $rowId;
  }

  private function identity(array $input): array
  {
    return ['productId' => TaxonomyInput::id($input['productId'] ?? null),
      'variantId' => isset($input['variantId']) ? TaxonomyInput::id($input['variantId']) : null];
  }

  private function quantity(mixed $quantity): int
  {
    if (!is_int($quantity) || $quantity < 1 || $quantity > 1000000)
    {
      TaxonomyInput::fail('Jumlah harus berupa bilangan bulat positif.');
    }
    return $quantity;
  }

  private function key(array $line): string
  {
    return $line['productId'] . '-' . ($line['variantId'] ?? 0);
  }

  private function revision(?int $cartId, array $lines): string
  {
    return hash('sha256', json_encode([$cartId, array_map(
      static fn (array $line): array => [$line['rowId'] ?? null, $line['quantity'], $line['bouquet'] ?? null, $line['approvedVersion'] ?? null], $lines)], JSON_THROW_ON_ERROR));
  }

  private function rows(string $sql, array $values): array
  {
    $read = $this->connection->prepare($sql);
    $read->execute($values);
    return $read->fetchAll(PDO::FETCH_ASSOC);
  }
}
