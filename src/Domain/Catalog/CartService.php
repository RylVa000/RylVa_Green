<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use PDO;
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
    TaxonomyInput::fields($input, ['mode', 'operation', 'revision', 'items', 'productId', 'variantId', 'quantity']);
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
      $sku = $skus[$key] ?? null;
      $items[] = [
        'lineId' => $key, 'productId' => (string) $line['productId'],
        'variantId' => $line['variantId'] === null ? null : (string) $line['variantId'],
        'quantity' => $line['quantity'], 'name' => $sku['productName'] ?? 'Produk tidak tersedia',
        'variant' => $line['variantId'] === null ? '' : ($sku['name'] ?? 'Varian tidak tersedia'),
        'sku' => $sku['sku'] ?? '', 'attributes' => $sku['sku'] ?? '', 'slug' => $sku['slug'] ?? null,
        'unit' => strtolower($sku['unit'] ?? ''), 'available' => $sku !== null,
        'handling' => ($sku['handling'] ?? '') === 'MUDAH_LAYU' ? 'perishable' : 'durable',
        'availableStock' => (int) ($sku['availableStock'] ?? 0),
        'price' => $sku === null ? null : (int) $sku['price'],
        'basePrice' => $sku === null ? null : (int) $sku['basePrice'],
        'image' => isset($sku['imageKey']) ? '/catalog/image?key=' . rawurlencode($sku['imageKey']) : null,
        'selected' => $sku !== null && (int) $sku['availableStock'] >= $line['quantity']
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
    foreach ($this->rows("SELECT id, produk_id, varian_produk_id, kuantitas FROM item_keranjang_belanja
      WHERE keranjang_id = ? AND hash_sidik_konfigurasi = 'STANDAR' ORDER BY id", [$cartId]) as $row)
    {
      $line = ['rowId' => (int) $row['id'], 'productId' => (int) $row['produk_id'],
        'variantId' => $row['varian_produk_id'] === null ? null : (int) $row['varian_produk_id'], 'quantity' => (int) $row['kuantitas']];
      $lines[$this->key($line)] = $line;
    }
    return $lines;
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
      static fn (array $line): array => [$line['rowId'] ?? null, $line['quantity']], $lines)], JSON_THROW_ON_ERROR));
  }

  private function rows(string $sql, array $values): array
  {
    $read = $this->connection->prepare($sql);
    $read->execute($values);
    return $read->fetchAll(PDO::FETCH_ASSOC);
  }
}
