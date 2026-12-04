<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use PDO;
use RylvaGreen\Http\HttpException;

final class TaxonomyRepository
{
  public const TABLES = ['categories' => 'kategori_produk', 'attributes' => 'atribut_produk'];

  public function __construct(private readonly PDO $connection)
  {
  }

  public function table(string $kind): string
  {
    if (!isset(self::TABLES[$kind]))
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Jenis definisi tidak dikenal.');
    }
    return self::TABLES[$kind];
  }

  public function row(string $kind, int $id, bool $lock = false): array
  {
    $read = $this->connection->prepare('SELECT * FROM ' . $this->table($kind) . ' WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $read->execute([$id]);
    $row = $read->fetch(PDO::FETCH_ASSOC);
    if (!$row)
    {
      throw new HttpException(404, 'TAXONOMY_NOT_FOUND', 'Definisi sudah tidak tersedia. Muat ulang daftar.');
    }
    return $row;
  }

  public function version(string $kind, array $row): string
  {
    $read = $this->connection->prepare("SELECT COALESCE(MAX(id), 0) FROM vw_log_audit
      WHERE jenis_objek = ? AND id_objek = ? AND hasil_tindakan = 'BERHASIL'");
    $read->execute([$this->table($kind), (string) $row['id']]);
    $values = [$row, (string) $read->fetchColumn()];
    if ($kind === 'attributes')
    {
      $values[] = $this->options((int) $row['id']);
    }
    return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
  }

  public function options(int $attributeId): array
  {
    $read = $this->connection->prepare('SELECT * FROM pilihan_atribut_produk
      WHERE atribut_produk_id = ? ORDER BY urutan_tampil, id');
    $read->execute([$attributeId]);
    return $read->fetchAll(PDO::FETCH_ASSOC);
  }

  public function usage(string $kind, int $id, ?int $optionId = null): array
  {
    if ($kind === 'categories')
    {
      $source = 'SELECT id AS produk_id FROM produk WHERE kategori_utama_id = ?
        UNION SELECT produk_id FROM relasi_produk_kategori WHERE kategori_produk_id = ?';
    }
    else
    {
      $column = $optionId === null ? 'atribut_produk_id' : 'pilihan_atribut_produk_id';
      $source = 'SELECT produk_id FROM nilai_atribut_produk WHERE ' . $column . ' = ?
        UNION SELECT v.produk_id FROM nilai_atribut_varian n JOIN varian_produk v ON v.id = n.varian_produk_id
        WHERE n.' . $column . ' = ?';
    }
    $target = $optionId ?? $id;
    $from = ' FROM produk p JOIN (' . $source . ') u ON u.produk_id = p.id';
    $count = $this->connection->prepare("SELECT COUNT(*) AS total,
      COALESCE(SUM(p.status_produk = 'AKTIF'), 0) AS active" . $from);
    $count->execute([$target, $target]);
    $totals = $count->fetch(PDO::FETCH_ASSOC);
    $read = $this->connection->prepare('SELECT p.id, p.sku, p.nama_produk AS name, p.status_produk AS status'
      . $from . ' ORDER BY p.id LIMIT 50');
    $read->execute([$target, $target]);
    return ['total' => (int) $totals['total'], 'active' => (int) $totals['active'],
      'products' => $read->fetchAll(PDO::FETCH_ASSOC)];
  }

  public function detail(string $kind, int $id): array
  {
    $row = $this->row($kind, $id);
    $entity = $this->entity($kind, $row);
    $entity['version'] = $this->version($kind, $row);
    $entity['usage'] = $this->usage($kind, $id);
    $entity['options'] = [];
    if ($kind === 'attributes')
    {
      foreach ($this->options($id) as $option)
      {
        $entity['options'][] = ['id' => (string) $option['id'], 'code' => $option['kode_pilihan'],
          'name' => $option['nilai_tampil_pilihan'], 'position' => (int) $option['urutan_tampil'],
          'active' => $option['status_aktif'] === 'AKTIF', 'usage' => $this->usage($kind, $id, (int) $option['id'])];
      }
    }
    $history = $this->connection->prepare('SELECT id, waktu_kejadian, kode_tindakan, alasan_tindakan, hasil_tindakan
      FROM vw_log_audit WHERE jenis_objek = ? AND id_objek = ? ORDER BY id DESC LIMIT 30');
    $history->execute([$this->table($kind), (string) $id]);
    $entity['history'] = $history->fetchAll(PDO::FETCH_ASSOC);
    return $entity;
  }

  public function listing(array $query): array
  {
    $kind = $query['kind'] ?? 'categories';
    $status = $query['status'] ?? 'all';
    $sort = $query['sort'] ?? 'name';
    $search = $query['q'] ?? '';
    $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
    $pageSize = filter_var($query['limit'] ?? 20, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
    if (!is_string($kind) || !is_string($status) || !in_array($status, ['all', 'active', 'inactive', 'unused'], true)
      || !is_string($sort) || !in_array($sort, ['name', 'usage'], true)
      || !is_string($search) || mb_strlen($search) > 100 || $page === false || $pageSize === false)
    {
      throw new HttpException(422, 'VALIDATION_FAILED', 'Filter atau halaman tidak valid.');
    }
    $table = $this->table($kind);
    $category = $kind === 'categories';
    $name = $category ? 'nama_kategori' : 'nama_atribut';
    $code = $category ? 'kode_kategori' : 'kode_atribut';
    $usageSource = $category
      ? 'p.kategori_utama_id = d.id OR EXISTS (SELECT 1 FROM relasi_produk_kategori r WHERE r.produk_id = p.id AND r.kategori_produk_id = d.id)'
      : 'EXISTS (SELECT 1 FROM nilai_atribut_produk n WHERE n.produk_id = p.id AND n.atribut_produk_id = d.id)
        OR EXISTS (SELECT 1 FROM nilai_atribut_varian n JOIN varian_produk v ON v.id = n.varian_produk_id
          WHERE v.produk_id = p.id AND n.atribut_produk_id = d.id)';
    $unused = 'NOT EXISTS (SELECT 1 FROM produk p WHERE ' . $usageSource . ')';
    $summary = $this->connection->query("SELECT COUNT(*) AS total, COALESCE(SUM(d.status_aktif = 'AKTIF'), 0) AS activeCount,
      COALESCE(SUM(d.status_aktif = 'NONAKTIF'), 0) AS inactiveCount, COALESCE(SUM($unused), 0) AS unusedCount FROM $table d")
      ->fetch(PDO::FETCH_ASSOC);
    $where = ' WHERE 1 = 1';
    $values = [];
    if ($status === 'unused')
    {
      $where .= ' AND ' . $unused;
    }
    elseif ($status !== 'all')
    {
      $where .= ' AND status_aktif = ?';
      $values[] = $status === 'active' ? 'AKTIF' : 'NONAKTIF';
    }
    if (trim($search) !== '')
    {
      $pattern = '%' . str_replace(['=', '%', '_'], ['==', '=%', '=_'], trim($search)) . '%';
      $where .= " AND ($name LIKE ? ESCAPE '=' OR $code LIKE ? ESCAPE '='";
      array_push($values, $pattern, $pattern);
      if ($category)
      {
        $where .= " OR slug_kategori LIKE ? ESCAPE '='";
        $values[] = $pattern;
      }
      $where .= ')';
    }
    $count = $this->connection->prepare('SELECT COUNT(*) FROM ' . $table . ' d' . $where);
    $count->execute($values);
    $total = (int) $count->fetchColumn();
    $pageCount = max(1, (int) ceil($total / $pageSize));
    $page = min($page, $pageCount);
    $order = $sort === 'usage' ? 'usage_count DESC, ' . $name : $name;
    $optionCount = $category ? '' : ", (SELECT COUNT(*) FROM pilihan_atribut_produk o
      WHERE o.atribut_produk_id = d.id AND o.status_aktif = 'AKTIF') AS active_options";
    $read = $this->connection->prepare('SELECT d.*, (SELECT COUNT(*) FROM produk p WHERE ' . $usageSource . ') AS usage_count' . $optionCount
      . ' FROM ' . $table . ' d' . $where . ' ORDER BY ' . $order . ', id LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize));
    $read->execute($values);
    $entities = [];
    foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $row)
    {
      $entity = $this->entity($kind, $row);
      $entity['usageCount'] = (int) $row['usage_count'];
      if (!$category)
      {
        $entity['activeOptionCount'] = (int) $row['active_options'];
      }
      $entities[] = $entity;
    }
    return ['items' => $entities, 'total' => $total, 'page' => $page, 'pages' => $pageCount,
      'pageSize' => $pageSize, 'summary' => array_map('intval', $summary)];
  }

  public function categories(): array
  {
    $rows = $this->connection->query('SELECT id, nama_kategori AS name, kategori_induk_id AS parent,
      status_aktif AS status FROM kategori_produk ORDER BY nama_kategori, id LIMIT 1001')->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) > 1000)
    {
      throw new HttpException(503, 'TAXONOMY_CAPACITY', 'Daftar induk terlalu besar. Hubungi pengelola untuk penyesuaian pemilih kategori.');
    }
    return $rows;
  }

  private function entity(string $kind, array $row): array
  {
    $category = $kind === 'categories';
    $entity = ['id' => (string) $row['id'], 'name' => $row[$category ? 'nama_kategori' : 'nama_atribut'],
      'code' => $row[$category ? 'kode_kategori' : 'kode_atribut'], 'active' => $row['status_aktif'] === 'AKTIF',
      'position' => (int) $row['urutan_tampil']];
    return $category ? [...$entity, 'slug' => $row['slug_kategori'], 'parent' => (string) ($row['kategori_induk_id'] ?? ''),
      'domain' => $row['kelompok_domain'], 'description' => $row['deskripsi_kategori'] ?? '']
      : [...$entity, 'type' => $row['tipe_data_atribut'], 'unit' => $row['satuan_atribut'] ?? '',
        'variant' => (bool) $row['dapat_menjadi_pembeda_varian'], 'filterable' => (bool) $row['dapat_difilter_di_katalog']];
  }
}
