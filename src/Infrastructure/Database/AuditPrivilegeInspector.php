<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Database;

use InvalidArgumentException;
use PDO;

/** Read-only inspection of the current account; raw grants can contain authentication hashes. */
final class AuditPrivilegeInspector
{
  public static function inspect(PDO $connection, string $mode): array
  {
    if (!in_array($mode, ['runtime', 'verifier'], true))
    {
      throw new InvalidArgumentException('Choose runtime or verifier privilege inspection.');
    }
    $database = (string) $connection->query('SELECT DATABASE()')->fetchColumn();
    $objects = $connection->query('SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_KEY_PAIR);
    $issues = [];
    $canReadAudit = false;
    $canAppendAudit = false;
    foreach ($connection->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant)
    {
      if (str_contains($grant, 'WITH GRANT OPTION')
        || !preg_match('/^GRANT (.+?) ON (.+?) TO /', $grant, $match))
      {
        $issues[] = 'ROLE_OR_UNEXPECTED_GRANT';
        continue;
      }
      $privileges = array_map('trim', explode(',', $match[1]));
      $target = $match[2];
      if ($target === '*.*' && $privileges === ['USAGE'])
      {
        continue;
      }
      if (preg_match('/^PROCEDURE `([^`]+)`\.`([^`]+)`$/', $target, $object))
      {
        if ($mode === 'runtime' && $object[1] === $database && $object[2] === 'audit_append'
          && $privileges === ['EXECUTE'])
        {
          $canAppendAudit = true;
          continue;
        }
        $issues[] = 'UNEXPECTED_ROUTINE_PRIVILEGE';
        continue;
      }
      if (!preg_match('/^`([^`]+)`\.`([^`]+)`$/', $target, $object)
        || $object[1] !== $database || !isset($objects[$object[2]]))
      {
        $issues[] = 'GLOBAL_SCHEMA_OR_FOREIGN_PRIVILEGE';
        continue;
      }
      $name = $object[2];
      if ($name === 'vw_log_audit' && $privileges === ['SELECT'])
      {
        $canReadAudit = true;
        continue;
      }
      $allowed = $objects[$name] === 'VIEW' ? ['SELECT'] : ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];
      if ($mode !== 'runtime' || $name === 'log_audit' || array_diff($privileges, $allowed) !== [])
      {
        $issues[] = 'UNEXPECTED_TABLE_PRIVILEGE';
      }
    }
    if (!$canReadAudit || ($mode === 'runtime' && !$canAppendAudit))
    {
      $issues[] = 'AUDIT_GATEWAY_PRIVILEGES_MISSING';
    }
    return ['safe' => $issues === [], 'mode' => $mode, 'issues' => array_values(array_unique($issues))];
  }
}
