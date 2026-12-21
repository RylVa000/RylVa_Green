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
    return array_map(fn (array $recipe): array => [
      'id' => $recipe['id'], 'productId' => $recipe['productId'], 'name' => $recipe['name'], 'variant' => $recipe['variant'], 'price' => $recipe['price'],
      'baseMaterials' => $this->baseMaterials($recipe['base']),
      'groups' => array_map(fn (array $group): array => [
        'id' => $group['id'], 'name' => $group['name'], 'min' => $group['minimum'], 'max' => $group['maximum'],
        'options' => array_values(array_map(fn (array $option): array => [
          'id' => $option['id'], 'name' => $option['name'], 'price' => $option['price'], 'incompatible' => $option['incompatible']
        ], array_filter($group['options'], fn (array $option): bool => $option['active'])))
      ], $recipe['groups'])
    ], $this->recipes->all(true));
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
    $needs = [];
    $add = static function (array $ingredients) use (&$needs): void
    {
      foreach ($ingredients as $ingredient)
      {
        $id = (int) $ingredient['materialId'];
        $needs[$id] = ($needs[$id] ?? 0) + $ingredient['units'];
      }
    };
    $add($recipe['base']);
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
        if (!$option['active'] || $selections[$option['id']] !== 1
          || ($option['incompatible'] !== '' && isset($selections[$option['incompatible']])))
        {
          TaxonomyInput::fail('Salah satu pilihan buket tidak tersedia atau tidak cocok.');
        }
        $draft['selections'][$option['id']] = 1;
        $count++;
        $choices[] = $option['name'];
        $extra += $option['price'];
        $add($option['ingredients']);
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
    $price = $recipe['price'] + $extra;
    return ['draft' => $draft, 'recipeId' => $recipe['id'], 'productId' => $recipe['productId'], 'version' => $recipe['version'],
      'name' => $recipe['name'], 'variant' => $recipe['variant'], 'sku' => $recipe['sku'], 'weight' => $recipe['weight'],
      'handling' => $recipe['handling'], 'slug' => $recipe['slug'], 'choices' => $choices, 'needs' => $needs,
      'baseMaterials' => $this->baseMaterials($recipe['base']),
      'basePrice' => $recipe['price'], 'extra' => $extra, 'unitPrice' => $price, 'subtotal' => $price * $quantity];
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
