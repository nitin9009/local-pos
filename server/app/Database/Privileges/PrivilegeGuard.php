<?php

declare(strict_types=1);

namespace App\Database\Privileges;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * The runtime user's rights, pinned (ADR 0006, ADR 0015, ADR 0016).
 *
 * drift() compares the runtime user's EFFECTIVE privileges, including those
 * inherited from group roles, with the matrix below. revokeGroupRole() removes
 * whatever the cPanel group role has been granted. Used by every deploy, by
 * the hourly scheduler, and by RuntimePrivilegesTest.
 */
class PrivilegeGuard
{
    /** Rights on every table not listed in TABLE_EXCEPTIONS. */
    public const TABLE_DEFAULT = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];

    public const TABLE_EXCEPTIONS = [
        'migrations' => [],
        // Written only through public.platform_create_tenant/update_tenant (ADR 0015).
        'tenants' => ['SELECT'],
        // Append-only (ADR 0015).
        'audit_log' => ['SELECT', 'INSERT'],
        'platform_audit_log' => ['SELECT', 'INSERT'],
        // Deactivated, archived or retired; never deleted (ADR 0018).
        'memberships' => ['SELECT', 'INSERT', 'UPDATE'],
        'permissions' => ['SELECT', 'INSERT', 'UPDATE'],
        'roles' => ['SELECT', 'INSERT', 'UPDATE'],
        'users' => ['SELECT', 'INSERT', 'UPDATE'],
        // Read only through public.platform_user_tenants(); kept by a trigger (ADR 0019).
        'user_tenant_directory' => [],
        // Revoked or accepted, kept for the record (ADR 0020).
        'member_invitations' => ['SELECT', 'INSERT', 'UPDATE'],
        'tenant_invitations' => ['SELECT', 'INSERT', 'UPDATE'],
    ];

    public const SEQUENCE_DEFAULT = ['USAGE', 'SELECT'];

    public const SEQUENCE_EXCEPTIONS = [
        // Created by `migrate` before the first migration grants anything.
        'migrations_id_seq' => [],
    ];

    /** Functions the runtime user must be able to call. */
    public const REQUIRED_FUNCTIONS = [
        'public.platform_create_tenant(uuid, text, jsonb)',
        'public.platform_update_tenant(uuid, text, text, jsonb)',
        'public.platform_user_tenants(uuid)',
    ];

    private const TABLE_PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'];

    private const SEQUENCE_PRIVILEGES = ['USAGE', 'SELECT', 'UPDATE'];

    public function __construct(private readonly DatabaseManager $db) {}

    /**
     * Problems with the runtime user's effective privileges; empty when they
     * match the matrix exactly.
     *
     * @return list<string>
     */
    public function drift(): array
    {
        return self::driftFor($this->db->connection(), config()->string('database.connections.pgsql.username'));
    }

    /**
     * Revokes every grant the cPanel group role holds on tables, sequences and
     * functions in public. Database-level rights (CONNECT) are left alone.
     *
     * @return int|null the number of grants removed, or null when no group
     *                  role is configured or it doesn't exist
     */
    public function revokeGroupRole(): ?int
    {
        $group = config()->string('database.cpanel_group_role');

        if ($group === '') {
            return null;
        }

        return self::revokeFrom(
            $this->db->connection('pgsql_owner'),
            $group,
            [
                config()->string('database.connections.pgsql.username'),
                (string) config('database.connections.pgsql_owner.username'),
            ],
        );
    }

    /**
     * @return list<string>
     */
    public static function driftFor(ConnectionInterface $db, string $role): array
    {
        $problems = [];

        $attributes = $db->selectOne('SELECT rolsuper, rolbypassrls FROM pg_catalog.pg_roles WHERE rolname = ?', [$role]);
        if (! is_object($attributes)) {
            return ["role {$role} does not exist"];
        }
        $attributes = (array) $attributes;
        if ($attributes['rolsuper'] === true) {
            $problems[] = "role {$role} is a superuser";
        }
        if ($attributes['rolbypassrls'] === true) {
            $problems[] = "role {$role} can bypass row-level security";
        }

        foreach (self::relations($db, $role, ['r', 'p'], 'has_table_privilege', self::TABLE_PRIVILEGES) as $name => $actual) {
            $expected = self::TABLE_EXCEPTIONS[$name] ?? self::TABLE_DEFAULT;
            if ($actual !== $expected) {
                $problems[] = self::mismatch('table', $name, $expected, $actual);
            }
        }

        foreach (self::relations($db, $role, ['S'], 'has_sequence_privilege', self::SEQUENCE_PRIVILEGES) as $name => $actual) {
            $expected = self::SEQUENCE_EXCEPTIONS[$name] ?? self::SEQUENCE_DEFAULT;
            if ($actual !== $expected) {
                $problems[] = self::mismatch('sequence', $name, $expected, $actual);
            }
        }

        // Owning a relation, directly or through a group, carries every right
        // and the power to re-grant them (ADR 0006).
        $owned = $db->select(<<<'SQL'
            SELECT c.relname FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND pg_catalog.pg_has_role(?, c.relowner, 'USAGE')
            ORDER BY c.relname
            SQL, [$role]);
        foreach ($owned as $row) {
            $problems[] = 'relation '.((array) $row)['relname']." is owned by {$role} or a role it inherits";
        }

        foreach (self::REQUIRED_FUNCTIONS as $function) {
            $row = $db->selectOne('SELECT pg_catalog.has_function_privilege(?, ?, ?) AS ok', [$role, $function, 'EXECUTE']);
            if (! is_object($row) || ((array) $row)['ok'] !== true) {
                $problems[] = "function {$function} is not executable by {$role}";
            }
        }

        // SECURITY DEFINER functions run with the owner's rights: never for PUBLIC.
        $open = $db->select(<<<'SQL'
            SELECT p.oid::regprocedure::text AS signature
            FROM pg_catalog.pg_proc p
            JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname = 'public' AND p.prosecdef
              AND (p.proacl IS NULL OR EXISTS (
                  SELECT 1 FROM pg_catalog.aclexplode(p.proacl) a WHERE a.grantee = 0 AND a.privilege_type = 'EXECUTE'
              ))
            SQL);
        foreach ($open as $row) {
            $problems[] = 'SECURITY DEFINER function '.((array) $row)['signature'].' is executable by PUBLIC';
        }

        return $problems;
    }

    /**
     * @param  list<string>  $neverRevokeFrom  role names that must not be treated as the group
     */
    public static function revokeFrom(ConnectionInterface $owner, string $group, array $neverRevokeFrom = []): ?int
    {
        if (preg_match('/^[A-Za-z0-9_]{1,63}$/', $group) !== 1) {
            throw new InvalidArgumentException("Invalid group role name [{$group}].");
        }

        if (in_array($group, [...$neverRevokeFrom, 'postgres', 'public', 'PUBLIC'], true)) {
            throw new InvalidArgumentException("Refusing to revoke from [{$group}]: it is one of the application's own roles.");
        }

        if ($owner->selectOne('SELECT 1 AS found FROM pg_catalog.pg_roles WHERE rolname = ?', [$group]) === null) {
            return null;
        }

        $before = self::grantsHeldBy($owner, $group);
        $quoted = '"'.$group.'"';

        $owner->transaction(function () use ($owner, $quoted): void {
            $owner->statement("REVOKE ALL ON ALL TABLES IN SCHEMA public FROM {$quoted}");
            $owner->statement("REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM {$quoted}");
            $owner->statement("REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM {$quoted}");
        });

        return $before - self::grantsHeldBy($owner, $group);
    }

    /**
     * Grants held directly by $role on relations and functions in public.
     */
    public static function grantsHeldBy(ConnectionInterface $db, string $role): int
    {
        $row = $db->selectOne(<<<'SQL'
            SELECT count(*) AS n FROM (
                SELECT (pg_catalog.aclexplode(c.relacl)).grantee AS grantee
                FROM pg_catalog.pg_class c
                JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND c.relacl IS NOT NULL
                UNION ALL
                SELECT (pg_catalog.aclexplode(p.proacl)).grantee
                FROM pg_catalog.pg_proc p
                JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                WHERE n.nspname = 'public' AND p.proacl IS NOT NULL
            ) grants
            WHERE grantee = (SELECT oid FROM pg_catalog.pg_roles WHERE rolname = ?)
            SQL, [$role]);

        return is_object($row) ? (int) ((array) $row)['n'] : 0;
    }

    /**
     * Effective privileges per relation of the given kinds in public.
     *
     * @param  list<string>  $kinds  pg_class.relkind values
     * @param  list<string>  $privileges
     * @return array<string, list<string>>
     */
    private static function relations(ConnectionInterface $db, string $role, array $kinds, string $function, array $privileges): array
    {
        $checks = implode(', ', array_map(
            fn (string $privilege): string => "CASE WHEN pg_catalog.{$function}(?, c.oid, '{$privilege}') THEN '{$privilege}' END",
            $privileges,
        ));
        $kindList = implode(', ', array_map(fn (string $kind): string => "'{$kind}'", $kinds));

        $rows = $db->select(<<<SQL
            SELECT c.relname, concat_ws(',', {$checks}) AS privileges
            FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind IN ({$kindList})
            ORDER BY c.relname
            SQL, array_fill(0, count($privileges), $role));

        $result = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $list = (string) $row['privileges'];
            $result[(string) $row['relname']] = $list === '' ? [] : explode(',', $list);
        }

        return $result;
    }

    /**
     * @param  list<string>  $expected
     * @param  list<string>  $actual
     */
    private static function mismatch(string $kind, string $name, array $expected, array $actual): string
    {
        $extra = array_values(array_diff($actual, $expected));
        $missing = array_values(array_diff($expected, $actual));

        return trim(sprintf(
            '%s %s: %s%s',
            $kind,
            $name,
            $extra === [] ? '' : 'has '.implode(', ', $extra).' (not allowed) ',
            $missing === [] ? '' : 'lacks '.implode(', ', $missing),
        ));
    }
}
