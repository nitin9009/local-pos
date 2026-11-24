<?php

declare(strict_types=1);

namespace App\Providers;

use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use Stancl\Tenancy\Contracts\Tenant as TenantContract;
use Stancl\Tenancy\Contracts\UniqueIdentifierGenerator;
use Stancl\Tenancy\Events\TenancyEnded;
use Stancl\Tenancy\Events\TenancyInitialized;
use Stancl\Tenancy\Listeners\BootstrapTenancy;
use Stancl\Tenancy\Listeners\RevertToCentralContext;
use Stancl\Tenancy\Tenancy;

/**
 * Registers the parts of stancl/tenancy v3 this application uses (ADR 0014).
 *
 * It replaces the package's own provider, which is excluded from package
 * discovery in composer.json. That keeps out its multi-database commands
 * (tenants:migrate, tenants:migrate-fresh, tenants:rollback, tenants:seed)
 * and its unauthenticated /tenancy/assets route, none of which belong in a
 * single shared database.
 */
final class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom($this->packageConfigPath(), 'tenancy');

        $this->app->singleton(Tenancy::class);
        $this->app->bind(TenantContract::class, fn ($app) => $app->make(Tenancy::class)->tenant);
        $this->app->scoped(TenantContext::class);

        /** @var list<class-string> $bootstrappers */
        $bootstrappers = config('tenancy.bootstrappers', []);
        foreach ($bootstrappers as $bootstrapper) {
            if (method_exists($bootstrapper, '__constructStatic')) {
                $bootstrapper::__constructStatic($this->app);
            }
            $this->app->singleton($bootstrapper);
        }

        /** @var class-string<UniqueIdentifierGenerator> $generator */
        $generator = config('tenancy.id_generator');
        $this->app->bind(UniqueIdentifierGenerator::class, $generator);
    }

    public function boot(): void
    {
        Event::listen(TenancyInitialized::class, BootstrapTenancy::class);
        Event::listen(TenancyEnded::class, RevertToCentralContext::class);
    }

    private function packageConfigPath(): string
    {
        $source = (string) (new ReflectionClass(Tenancy::class))->getFileName();

        return dirname($source, 2).'/assets/config.php';
    }
}
