<?php

declare(strict_types=1);

namespace App\Database;

use App\Tenancy\TenantSession;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Creates tenant-owned tables (ADR 0014). Never hand-roll these rules.
 *
 * Every table made with create() gets:
 *  - `id` (UUIDv7, set by the model) and `tenant_id` (NOT NULL, references tenants);
 *  - a unique (tenant_id, id) key, so child tables can reference it with a
 *    composite foreign key. PostgreSQL checks foreign keys without row-level
 *    security, so a plain foreign key would let one tenant point at another
 *    tenant's row;
 *  - ENABLE and FORCE ROW LEVEL SECURITY. FORCE also binds the table owner,
 *    which runs migrations;
 *  - a RESTRICTIVE policy, `tenant_isolation`, that limits every read and
 *    write to app.tenant_id, plus a PERMISSIVE base policy, `tenant_rows`.
 *    Policies added later can narrow access further, but can never widen it
 *    beyond the tenant, because restrictive policies are always ANDed.
 *
 * Unique keys must start with tenant_id (unique()). A unique key across
 * tenants would reveal, through its error, that another tenant holds a value.
 */
final class TenantSchema
{
    public static function create(string $table, Closure $callback): void
    {
        self::assertIdentifier($table);

        Schema::create($table, function (Blueprint $blueprint) use ($callback): void {
            $blueprint->uuid('id')->primary();
            $blueprint->uuid('tenant_id');
            $blueprint->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete();
            $blueprint->unique(['tenant_id', 'id']);

            $callback($blueprint);
        });

        self::enableRowLevelSecurity($table);

        // ADR 0021. Tables made before the guards existed got them from the
        // migration that introduced them.
        if (TableGuards::available()) {
            TableGuards::protect($table);
        }
    }

    /**
     * A UUID column that references another tenant-owned table through
     * (tenant_id, column), so the referenced row must belong to the same tenant.
     */
    public static function foreignUuid(Blueprint $blueprint, string $column, string $references): ColumnDefinition
    {
        self::assertIdentifier($column);
        self::assertIdentifier($references);

        $definition = $blueprint->uuid($column);

        $blueprint->foreign(['tenant_id', $column])
            ->references(['tenant_id', 'id'])
            ->on($references)
            ->restrictOnDelete();

        return $definition;
    }

    /**
     * A unique key scoped to the tenant: tenant_id comes first.
     *
     * @param  list<string>  $columns
     */
    public static function unique(Blueprint $blueprint, array $columns, ?string $name = null): void
    {
        foreach ($columns as $column) {
            self::assertIdentifier($column);
        }

        $blueprint->unique(['tenant_id', ...$columns], $name);
    }

    /**
     * Turns on row-level security for an existing tenant-owned table.
     * create() calls this; use it directly only for a table that already exists.
     */
    public static function enableRowLevelSecurity(string $table): void
    {
        self::assertIdentifier($table);

        $current = TenantSession::CURRENT_TENANT_SQL;

        DB::statement("ALTER TABLE public.{$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE public.{$table} FORCE ROW LEVEL SECURITY");
        DB::statement(
            "CREATE POLICY tenant_isolation ON public.{$table} AS RESTRICTIVE FOR ALL "
            ."USING (tenant_id = {$current}) WITH CHECK (tenant_id = {$current})"
        );
        DB::statement(
            "CREATE POLICY tenant_rows ON public.{$table} AS PERMISSIVE FOR ALL USING (true) WITH CHECK (true)"
        );
    }

    /**
     * Identifiers are written into SQL, so only plain lower-case names are allowed.
     */
    private static function assertIdentifier(string $name): void
    {
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid identifier [{$name}].");
        }
    }
}
