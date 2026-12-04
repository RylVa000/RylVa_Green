<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Database;

use InvalidArgumentException;
use RuntimeException;

/** Produces reviewed SQL offline; never connects to a hosting database. */
final class AuditPrivilegePlan
{
  public static function build(string $database, array $accounts, string $baseline, string $migration): array
  {
    if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $database) !== 1)
    {
      throw new InvalidArgumentException('Invalid database identifier.');
    }
    $identities = [];
    $names = [];
    foreach (['runtime', 'writer', 'owner', 'verifier'] as $role)
    {
      $user = $accounts[$role]['user'] ?? '';
      $host = $accounts[$role]['host'] ?? '';
      if (!is_string($user) || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,31}$/D', $user) !== 1
        || !is_string($host) || preg_match('/^[A-Za-z0-9.:-]{1,255}$/D', $host) !== 1)
      {
        throw new InvalidArgumentException('Invalid or wildcard database account identity.');
      }
      $identities[$role] = "'" . $user . "'@'" . $host . "'";
      $names[] = $user;
    }
    if (count(array_unique($names)) !== 4)
    {
      throw new InvalidArgumentException('Runtime, writer, owner and verifier must be distinct accounts.');
    }
    $schema = '`' . $database . '`';
    $auditTable = $schema . '.`log_audit`';
    $definitions = [];
    $tables = [];
    $views = [];
    foreach (SqlScript::statements($baseline) as $statement)
    {
      if (preg_match('/^CREATE TABLE `([a-z0-9_]+)`/', $statement, $match))
      {
        $tables[] = $match[1];
      }
      if (preg_match('/\bVIEW\s+`([a-z0-9_]+)`/', $statement, $match))
      {
        $views[] = $match[1];
      }
      if (preg_match('/^CREATE TRIGGER `(trg_log_audit_cegah_(?:ubah|hapus))`/', $statement, $match))
      {
        $definitions[$match[1]] = str_replace('CREATE TRIGGER ',
          'CREATE DEFINER = ' . $identities['owner'] . ' TRIGGER ', $statement);
      }
    }
    foreach (SqlScript::statements($migration) as $statement)
    {
      if (str_starts_with($statement, 'CREATE TRIGGER trg_log_audit_sebelum_insert'))
      {
        $definitions['trg_log_audit_sebelum_insert'] = str_replace('CREATE TRIGGER ',
          'CREATE DEFINER = ' . $identities['owner'] . ' TRIGGER ', $statement);
      }
      elseif (str_starts_with($statement, 'CREATE PROCEDURE audit_append('))
      {
        $definitions['audit_append'] = str_replace('CREATE PROCEDURE ',
          'CREATE DEFINER = ' . $identities['writer'] . ' PROCEDURE ', $statement);
      }
      elseif (str_starts_with($statement, 'CREATE ALGORITHM = TEMPTABLE SQL SECURITY DEFINER VIEW vw_log_audit'))
      {
        $definitions['vw_log_audit'] = str_replace('SQL SECURITY DEFINER VIEW ',
          'DEFINER = ' . $identities['owner'] . ' SQL SECURITY DEFINER VIEW ', $statement);
      }
    }
    if (count($tables) !== 68 || count($views) !== 10 || count($definitions) !== 5)
    {
      throw new RuntimeException('The audit privilege plan does not match the reviewed schema.');
    }
    $statements = [
      'USE ' . $schema,
      'CREATE USER ' . $identities['owner'] . ' ACCOUNT LOCK',
      'CREATE USER ' . $identities['writer'] . ' ACCOUNT LOCK',
      'GRANT SELECT, TRIGGER ON ' . $auditTable . ' TO ' . $identities['owner'],
      'GRANT UPDATE (versi_hash, hash_sebelumnya, hash_entri) ON ' . $auditTable . ' TO ' . $identities['owner'],
      'GRANT INSERT ON ' . $auditTable . ' TO ' . $identities['writer'],
    ];
    foreach (['trg_log_audit_cegah_hapus', 'trg_log_audit_cegah_ubah', 'trg_log_audit_sebelum_insert'] as $trigger)
    {
      $statements[] = 'DROP TRIGGER `' . $trigger . '`';
      $statements[] = $definitions[$trigger];
    }
    $statements[] = 'DROP PROCEDURE audit_append';
    $statements[] = $definitions['audit_append'];
    $statements[] = 'DROP VIEW vw_log_audit';
    $statements[] = $definitions['vw_log_audit'];
    $statements[] = 'GRANT EXECUTE ON PROCEDURE ' . $schema . '.audit_append TO ' . $identities['writer'];
    $statements[] = 'GRANT EXECUTE ON PROCEDURE ' . $schema . '.audit_append TO ' . $identities['runtime'];
    foreach (['runtime', 'verifier'] as $role)
    {
      $statements[] = 'GRANT SELECT ON ' . $schema . '.vw_log_audit TO ' . $identities[$role];
    }
    foreach ($tables as $table)
    {
      if ($table !== 'log_audit')
      {
        $statements[] = 'GRANT SELECT, INSERT, UPDATE, DELETE ON ' . $schema . '.`' . $table . '` TO ' . $identities['runtime'];
      }
    }
    foreach ($views as $view)
    {
      $statements[] = 'GRANT SELECT ON ' . $schema . '.`' . $view . '` TO ' . $identities['runtime'];
    }
    return $statements;
  }
}
