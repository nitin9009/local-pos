<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Tenancy\Bootstrappers\PostgresTenantBootstrapper;
use App\Tenancy\UuidV7Generator;
use Stancl\Tenancy\Bootstrappers\QueueTenancyBootstrapper;

/*
|--------------------------------------------------------------------------
| Tenancy (stancl/tenancy v3, single-database mode, ADR 0014)
|--------------------------------------------------------------------------
|
| Only the settings this application uses. The package's defaults are merged
| underneath by App\Providers\TenancyServiceProvider. The package itself is
| not auto-discovered, so its multi-database commands and its
| unauthenticated /tenancy/assets route are never registered.
|
*/

return [

    'tenant_model' => Tenant::class,

    // UUIDv7, like every other primary key (TDR-5).
    'id_generator' => UuidV7Generator::class,

    'database' => [
        // One shared database. Tenants are separated by row-level security.
        'central_connection' => env('DB_CONNECTION', 'pgsql'),
    ],

    'bootstrappers' => [
        // Sets app.tenant_id on the database session, which the row-level
        // security policies read.
        PostgresTenantBootstrapper::class,
        // Puts the tenant ID in every queued job's payload and restores the
        // tenant in the worker before the job runs.
        QueueTenancyBootstrapper::class,
        // Not used: CacheTenancyBootstrapper needs cache tags, which the
        // database cache store doesn't support (ADR 0003). Tenant-specific
        // cache keys include the tenant ID explicitly.
    ],

    'features' => [],

    'routes' => false,

];
