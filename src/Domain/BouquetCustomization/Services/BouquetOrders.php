<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\BouquetCustomization\Services;

use PDO;
use RylvaGreen\Domain\Catalog\TaxonomyInput;
use RylvaGreen\Domain\Stock\Services\MaterialInventoryRepository as Materials;
use RylvaGreen\Http\HttpException;

final class BouquetOrders
{
  private readonly BouquetRecipes $recipes;
  private readonly Materials $materials;

  public function __construct(private readonly PDO $connection)
  {
    $this->recipes = new BouquetRecipes($connection);
    $this->materials = new Materials($connection);
  }

  public function configurations(): array
  {
    $locations = array_map(
      static fn (array $row): int => (int) $row['id'],
      $this->materials->rows("SELECT id FROM lokasi_stok WHERE status_aktif = 'AKTIF'")
    );
    $stockCache = [];
    $availableFor = function (int $materialId, int $locationId) use (&$stockCache): int
    {
      $key = $materialId . ':' . $locationId;
      if (array_key_exists($key, $stockCache))
      {
        return $stockCache[$key];
      }
      $material = $this->materials->material($materialId);
      $position = $this->materials->project($material);
      if (!$position['active'])
      {
        return $stockCache[$key] = 0;
      }
      $rows = $position['batchTracked']
        ? $this->materials->rows('SELECT COALESCE(SUM(saldo - dialokasikan), 0) AS available FROM batch_bahan_produksi
          WHERE bahan_produksi_id = ? AND lokasi_stok_id = ? AND tanggal_kedaluwarsa >= ?', [$materialId, $locationId, Materials::today()])
        : $this->materials->rows('SELECT jumlah_stok_saldo - jumlah_stok_dialokasikan AS available FROM stok_bahan_produksi
          WHERE bahan_produksi_id = ? AND lokasi_stok_id = ?', [$materialId, $locationId]);
      return $stockCache[$key] = max(0, Materials::minor($rows[0]['available'] ?? '0'));
    };

    $maxPacksForOption = static function (array $baseNeeds, array $optionIngredients, int $optionMax) use ($locations, $availableFor): int
    {
      $best = 0;
      foreach ($locations as $locationId)
      {
        $baseOk = true;
        foreach ($baseNeeds as $matId => $units)
        {
          if ($availableFor($matId, $locationId) < $units)
          {
            $baseOk = false;
            break;
          }
        }
        if (!$baseOk)
        {
          continue;
        }
        $limit = $optionMax;
        foreach ($optionIngredients as $ingredient)
        {
          $matId = (int) $ingredient['materialId'];
          $unitNeed = (int) $ingredient['units'];
          $free = $availableFor($matId, $locationId) - ($baseNeeds[$matId] ?? 0);
          if ($unitNeed <= 0 || $free < $unitNeed)
          {
            $limit = 0;
            break;
          }
          $limit = min($limit, intdiv($free, $unitNeed));
        }
        if ($limit > $best)
        {
          $best = $limit;
        }
      }
      return $best;
    };

    return array_map(function (array $recipe) use ($maxPacksForOption): array
    {
      $baseNeeds = [];
      foreach ($recipe['base'] as $ingredient)
      {
        $matId = (int) $ingredient['materialId'];
        $baseNeeds[$matId] = ($baseNeeds[$matId] ?? 0) + (int) $ingredient['units'];
      }
      $baseAvailable = $baseNeeds === [] ? 20 : $this->available($baseNeeds);
      return [
        'id' => $recipe['id'],
        'productId' => $recipe['productId'],
        'slug' => $recipe['slug'] ?? null,
        'image' => $recipe['image'] ?? null,
        'name' => $recipe['name'],
        'variant' => $recipe['variant'],
        'price' => $recipe['price'],
        'version' => $recipe['version'],
        'baseAvailable' => $baseAvailable,
        'baseMaterials' => $this->baseMaterials($recipe['base']),
        'groups' => array_map(static fn (array $group): array => [
          'id' => $group['id'],
          'name' => $group['name'],
          'min' => $group['minimum'],
          'max' => $group['maximum'],
          'options' => array_values(array_map(static function (array $option) use ($baseNeeds, $maxPacksForOption): array
          {
            $configuredMax = max(1, min(20, (int) ($option['max'] ?? 1)));
            $stockPacks = $maxPacksForOption($baseNeeds, $option['ingredients'] ?? [], $configuredMax);
            return [
              'id' => $option['id'],
              'name' => $option['name'],
              'price' => $option['price'],
              'pack' => $option['pack'] ?? '1 pilihan',
              'max' => $configuredMax,
              'availablePacks' => $stockPacks,
              'available' => $stockPacks > 0,
              'visualType' => $option['visualType'] ?? 'auto',
              'visualColor' => $option['visualColor'] ?? '',
              'incompatible' => $option['incompatible'],
            ];
          }, array_filter($group['options'], static fn (array $option): bool => $option['active']))),
        ], $recipe['groups']),
      ];
    }, $this->recipes->all(true));
  }

  public function quote(array $input, bool $complete = true): array
  {
    $recipe = $this->recipes->find(TaxonomyInput::id($input['productId'] ?? null), true);
    $quantity = $input['quantity'] ?? null;
    $selections = $input['selections'] ?? null;
    if (!is_int($quantity) || $quantity < 1 || $quantity > 20 || !is_array($selections))
    {
      TaxonomyInput::fail('Jumlah buket atau pilihan tidak valid.');
    }
    $draft = ['productId' => $recipe['id'], 'quantity' => $quantity, 'selections' => []];
    foreach (['label' => 100, 'theme' => 100, 'message' => 200, 'sender' => 100, 'note' => 300] as $field => $limit)
    {
      $draft[$field] = TaxonomyInput::text($input, $field, 0, $limit);
    }
    $layout = $this->sanitizeLayout($input['layout'] ?? null);
    if ($layout !== null)
    {
      $draft['layout'] = $layout;
    }
    $needs = [];
    $add = static function (array $ingredients, int $multiplier = 1) use (&$needs): void
    {
      foreach ($ingredients as $ingredient)
      {
        $id = (int) $ingredient['materialId'];
        $needs[$id] = ($needs[$id] ?? 0) + ($ingredient['units'] * $multiplier);
      }
    };
    $add($recipe['base'], 1);
    $choices = [];
    $extra = 0;
    foreach ($recipe['groups'] as $group)
    {
      $count = 0;
      foreach ($group['options'] as $option)
      {
        if (!array_key_exists($option['id'], $selections))
        {
          continue;
        }
        $optionQty = $selections[$option['id']];
        $optionMax = max(1, min(20, (int) ($option['max'] ?? 1)));
        if (!$option['active'] || !is_int($optionQty) || $optionQty < 1 || $optionQty > $optionMax
          || ($option['incompatible'] !== '' && isset($selections[$option['incompatible']])))
        {
          TaxonomyInput::fail('Salah satu pilihan buket tidak tersedia, melebihi batas paket, atau tidak cocok.');
        }
        $draft['selections'][$option['id']] = $optionQty;
        $count++;
        $packLabel = trim((string) ($option['pack'] ?? ''));
        $choices[] = $optionQty > 1
          ? $option['name'] . ' × ' . $optionQty . ($packLabel !== '' && $packLabel !== '1 pilihan' ? ' (' . $packLabel . ')' : '')
          : $option['name'];
        $extra += $option['price'] * $optionQty;
        $add($option['ingredients'], $optionQty);
      }
      if ($count > $group['maximum'] || ($complete && $count < $group['minimum']))
      {
        TaxonomyInput::fail('Lengkapi pilihan kelompok ' . $group['name'] . '.');
      }
    }
    if (count($draft['selections']) !== count($selections))
    {
      TaxonomyInput::fail('Pilihan buket tidak dikenal.');
    }
    if ($complete && !$needs)
    {
      TaxonomyInput::fail('Konfigurasi belum memiliki kebutuhan bahan.');
    }
    ksort($draft['selections']);
    ksort($needs);
    foreach ($needs as $id => $units)
    {
      $material = $this->materials->material($id);
      if ($material['status_aktif'] !== 'AKTIF')
      {
        throw new HttpException(409, 'BOUQUET_STOCK_SHORTAGE', 'Bahan buket sedang tidak tersedia.');
      }
    }
    $availableStock = $needs === [] ? 20 : $this->available($needs);
    $price = $recipe['price'] + $extra;
    return [
      'draft' => $draft,
      'recipeId' => $recipe['id'],
      'productId' => $recipe['productId'],
      'version' => $recipe['version'],
      'name' => $recipe['name'],
      'variant' => $recipe['variant'],
      'sku' => $recipe['sku'],
      'weight' => $recipe['weight'],
      'handling' => $recipe['handling'],
      'slug' => $recipe['slug'],
      'choices' => $choices,
      'needs' => $needs,
      'baseMaterials' => $this->baseMaterials($recipe['base']),
      'basePrice' => $recipe['price'],
      'extra' => $extra,
      'unitPrice' => $price,
      'subtotal' => $price * $quantity,
      'availableStock' => $availableStock,
      'stockSufficient' => $availableStock >= $quantity,
    ];
  }

  private function sanitizeLayout(mixed $raw): ?array
  {
    if (!is_array($raw))
    {
      return null;
    }
    $offsets = [];
    if (isset($raw['offsets']) && is_array($raw['offsets']))
    {
      foreach ($raw['offsets'] as $key => $point)
      {
        if (count($offsets) >= 60)
        {
          break;
        }
        if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]{1,120}$/D', $key) || !is_array($point))
        {
          continue;
        }
        $x = $point['x'] ?? null;
        $y = $point['y'] ?? null;
        if ((is_int($x) || is_float($x)) && (is_int($y) || is_float($y)) && is_finite((float) $x) && is_finite((float) $y))
        {
          $offsets[$key] = [
            'x' => max(0, min(460, (int) round((float) $x))),
            'y' => max(0, min(440, (int) round((float) $y))),
          ];
        }
      }
      ksort($offsets);
    }
    $layers = [];
    if (isset($raw['layers']) && is_array($raw['layers']))
    {
      foreach ($raw['layers'] as $key => $order)
      {
        if (count($layers) >= 60)
        {
          break;
        }
        if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]{1,120}$/D', $key))
        {
          continue;
        }
        if ((is_int($order) || is_float($order)) && is_finite((float) $order))
        {
          $layers[$key] = max(-500, min(5000, (int) round((float) $order)));
        }
      }
      ksort($layers);
    }
    $previewImage = '';
    if (isset($raw['previewImage']) && is_string($raw['previewImage']) && strlen($raw['previewImage']) <= 165000)
    {
      if (preg_match('/^data:image\/(jpeg|webp);base64,([A-Za-z0-9+\/=]+)$/D', $raw['previewImage'], $matches))
      {
        $binary = base64_decode($matches[2], true);
        if (is_string($binary) && strlen($binary) > 32 && strlen($binary) <= 122880)
        {
          $isJpeg = $matches[1] === 'jpeg' && str_starts_with($binary, "\xFF\xD8\xFF");
          $isWebp = $matches[1] === 'webp' && str_starts_with($binary, 'RIFF') && substr($binary, 8, 4) === 'WEBP';
          if ($isJpeg || $isWebp)
          {
            $previewImage = $raw['previewImage'];
          }
        }
      }
    }
    if ($offsets === [] && $layers === [] && $previewImage === '')
    {
      return null;
    }
    $clean = [];
    if ($offsets !== [])
    {
      $clean['offsets'] = $offsets;
    }
    if ($layers !== [])
    {
      $clean['layers'] = $layers;
    }
    if ($previewImage !== '')
    {
      $clean['previewImage'] = $previewImage;
    }
    return $clean;
  }

  private function baseMaterials(array $ingredients): array
  {
    $materials = [];
    foreach ($ingredients as $ingredient)
    {
      $material = $this->materials->material((int) $ingredient['materialId']);
      $unit = array_search($material['satuan_bahan'], Materials::UNITS, true);
      $materials[] = ['name' => $material['nama_bahan'], 'quantity' => $ingredient['units'] / 100,
        'unit' => $unit ?: strtolower($material['satuan_bahan'])];
    }
    return $materials;
  }

  public function availableAt(array $needs, int $locationId, int $quantity): bool
  {
    foreach ($needs as $id => $units)
    {
      $material = $this->materials->material((int) $id);
      $position = $this->materials->project($material);
      if (!$position['active'])
      {
        return false;
      }
      $rows = $position['batchTracked']
        ? $this->materials->rows('SELECT COALESCE(SUM(saldo - dialokasikan), 0) AS available FROM batch_bahan_produksi
          WHERE bahan_produksi_id = ? AND lokasi_stok_id = ? AND tanggal_kedaluwarsa >= ?', [$id, $locationId, Materials::today()])
        : $this->materials->rows('SELECT jumlah_stok_saldo - jumlah_stok_dialokasikan AS available FROM stok_bahan_produksi
          WHERE bahan_produksi_id = ? AND lokasi_stok_id = ?', [$id, $locationId]);
      if (Materials::minor($rows[0]['available'] ?? '0') < $units * $quantity)
      {
        return false;
      }
    }
    return true;
  }

  public function available(array $needs): int
  {
    $max = 0;
    foreach ($this->materials->rows("SELECT id FROM lokasi_stok WHERE status_aktif = 'AKTIF'") as $location)
    {
      for ($qty = 20; $qty > $max; $qty--)
      {
        if ($this->availableAt($needs, (int) $location['id'], $qty))
        {
          $max = $qty;
          break;
        }
      }
    }
    return $max;
  }

  public function createProduction(int $orderId, int $itemId, int $locationId, array $quote, int $quantity,
    string $date, string $slot, ?string $pickupTarget = null): void
  {
    $draft = $quote['draft'];
    $snapshot = ['recipeId' => $quote['recipeId'], 'version' => $quote['version'], 'choices' => $quote['choices'],
      'baseMaterials' => $quote['baseMaterials'], 'draft' => $draft];
    $this->connection->prepare('INSERT INTO konfigurasi_buket_pesanan (item_pesanan_id, nama_label_buket_snapshot, tema_warna_dominan_snapshot,
      pesan_kartu_ucapan_buket_snapshot, nama_pengirim_kartu_buket_snapshot, catatan_perangkai_snapshot, harga_dasar_buket_snapshot_rupiah,
      total_tambahan_opsi_snapshot_rupiah, harga_akhir_per_buket_snapshot_rupiah, ringkasan_konfigurasi_json)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
      ->execute([$itemId, $draft['label'], $draft['theme'], $draft['message'], $draft['sender'], $draft['note'],
        $quote['basePrice'], $quote['extra'], $quote['unitPrice'], json_encode($snapshot, JSON_THROW_ON_ERROR)]);
    $configuration = (int) $this->connection->lastInsertId();
    foreach ($quote['needs'] as $materialId => $units)
    {
      $material = $this->materials->material((int) $materialId);
      $this->connection->prepare('INSERT INTO kebutuhan_bahan_buket_pesanan (pesanan_id, konfigurasi_buket_pesanan_id,
        bahan_produksi_id, nama_bahan_snapshot, satuan_bahan_snapshot, kuantitas_per_unit_buket, kuantitas_buket_dipesan, total_kuantitas_bahan_dibutuhkan)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([$orderId, $configuration, $materialId, $material['nama_bahan'],
          $material['satuan_bahan'], Materials::decimal($units), $quantity, Materials::decimal($units * $quantity)]);
    }
    $target = $pickupTarget;
    if ($target === null && $date !== '')
    {
      $time = $this->materials->rows('SELECT jam_mulai_wib FROM slot_pengiriman WHERE kode_slot = ?', [$slot])[0]['jam_mulai_wib'] ?? '';
      $start = substr($time, 0, 5);
      if (preg_match('/^\d{2}:\d{2}$/D', $start))
      {
        $target = (new \DateTimeImmutable($date . ' ' . $start, new \DateTimeZone('Asia/Jakarta')))
          ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
      }
    }
    $this->connection->prepare('INSERT INTO produksi_buket_pesanan (pesanan_id, item_pesanan_id, konfigurasi_buket_pesanan_id,
      lokasi_stok_id, nomor_instruksi_kerja, waktu_target_selesai) VALUES (?, ?, ?, ?, ?, ?)')
      ->execute([$orderId, $itemId, $configuration, $locationId, 'PRD-' . $orderId . '-' . $itemId, $target]);
    $jobId = (int) $this->connection->lastInsertId();
    $this->connection->prepare("INSERT INTO riwayat_status_produksi_buket (produksi_buket_pesanan_id, status_baru, catatan_perubahan)
      VALUES (?, 'MENUNGGU_JADWAL', 'Snapshot kebutuhan bahan dibentuk saat checkout.')")->execute([$jobId]);
  }
}
