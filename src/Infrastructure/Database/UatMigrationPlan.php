<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Database;

use InvalidArgumentException;
use RuntimeException;

/** Qualifies objects in the three reviewed migrations without changing their SQL logic. */
final class UatMigrationPlan
{
  private const OBJECTS = [
    '0003_customer_deletion_request.sql' => ['akun_pengguna'],
    '0004_stock_balance_guards.sql' => ['varian_produk', 'stok_varian_produk', 'batch_persediaan'],
    '0005_audit_hash_v2.sql' => ['log_audit', 'trg_log_audit_sebelum_insert', 'audit_append', 'vw_log_audit'],
  ];

  public static function scripts(string $root, string $databaseName): array
  {
    if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $databaseName))
    {
      throw new InvalidArgumentException('Use a plain database identifier.');
    }
    $scripts = [];
    $keywords = 'ALTER\s+TABLE|REFERENCES|DROP\s+TRIGGER|CREATE\s+TRIGGER|CREATE\s+PROCEDURE|VIEW|ON|FROM|INSERT\s+INTO';
    foreach (self::OBJECTS as $filename => $objects)
    {
      $source = file_get_contents($root . '/database/migrations/' . $filename);
      if ($source === false)
      {
        throw new RuntimeException('A reviewed migration is unavailable.');
      }
      $body = preg_replace('/^\h*--[^\r\n]*(?:\R|$)/m', '', $source);
      $pattern = '~\b(' . $keywords . ')\s+`?(' . implode('|', $objects) . ')`?(?![A-Za-z0-9_])~i';
      $qualified = preg_replace_callback($pattern, static function (array $match) use ($databaseName): string
      {
        return $match[1] . ' `' . $databaseName . '`.`' . strtolower($match[2]) . '`';
      }, $body);
      if ($qualified === null)
      {
        throw new RuntimeException('A reviewed migration could not be qualified.');
      }
      // Enforce that qualification is the only SQL change, including compound statements.
      $restored = preg_replace('~`' . preg_quote($databaseName, '~') . '`\.`(' . implode('|', $objects) . ')`~', '$1', $qualified);
      if (SqlScript::statements($restored) !== SqlScript::statements($source))
      {
        throw new RuntimeException('A migration changed beyond schema qualification.');
      }
      $scripts[$filename] = '-- Profil shared-account-uat, database ' . $databaseName . ".\n"
        . "-- Jalankan sekali, berurutan 0003, 0004, 0005 setelah backup dan HTTP 503 maintenance.\n"
        . "-- Hentikan pada error pertama; DDL tidak dapat di-rollback sebagai satu transaksi.\n"
        . "-- DEFINER bawaan akun sendiri; isolasi audit produksi belum terpenuhi (ADR-007).\n"
        . '-- Sumber: database/migrations/' . $filename . "\n"
        . '-- SHA-256 sumber: ' . hash('sha256', $source) . "\n\n" . ltrim($qualified);
    }
    return $scripts;
  }
}
