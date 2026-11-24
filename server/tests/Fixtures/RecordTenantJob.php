<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Tenancy\TenantContext;
use App\Tenancy\TenantSession;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Records which tenant a queued job ran as: in the application and in the
 * database session. Used by the tenancy tests only.
 */
final class RecordTenantJob implements ShouldQueue
{
    use Queueable;

    public static ?string $applicationTenant = null;

    public static ?string $databaseTenant = null;

    public static int $companiesVisible = -1;

    public static function reset(): void
    {
        self::$applicationTenant = null;
        self::$databaseTenant = null;
        self::$companiesVisible = -1;
    }

    public function handle(TenantContext $tenants): void
    {
        self::$applicationTenant = $tenants->id();
        self::$databaseTenant = TenantSession::current(DB::connection());
        $row = DB::selectOne('SELECT count(*) AS n FROM public.companies');
        self::$companiesVisible = is_object($row) ? (int) $row->n : -1;
    }
}
