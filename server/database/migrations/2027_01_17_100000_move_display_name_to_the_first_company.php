<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Models\Company;
use App\Models\SettingValue;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;

/**
 * "Name shown on bills and screens" becomes a company's own setting (ADR
 * 0045 amendment): a business-wide value printed one company's name on
 * another company's bills. Until the Companies and branches page (#143) a
 * business had one company, the setup wizard's, so a business-wide value
 * is copied to its first company, which keeps printing what it printed.
 * Audited as the system. The business-wide row stays (settings are never
 * deleted), so the previous release reads the same name.
 *
 * Data only, per business inside its tenant context (FORCE row-level
 * security binds the owner too). Nothing to undo: the copy is a company's
 * own value, which an Admin may change or reset.
 */
return new class extends Migration
{
    private const KEY = 'business.display_name';

    public function up(): void
    {
        $context = app(TenantContext::class);
        $audit = app(AuditLogger::class);

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $context->run($tenant, function () use ($audit): void {
                $shared = SettingValue::query()->where('key', self::KEY)->where('scope_type', 'tenant')->first();
                $first = Company::query()->orderBy('created_at')->orderBy('id')->first();

                if (! $shared instanceof SettingValue || ! $first instanceof Company || trim((string) json_encode($shared->value)) === '""') {
                    return;
                }

                if (SettingValue::query()->where('key', self::KEY)->where('scope_type', 'company')->where('scope_id', $first->id)->exists()) {
                    return;
                }

                $copy = new SettingValue;
                $copy->forceFill(['key' => self::KEY, 'scope_type' => 'company', 'scope_id' => $first->id, 'value' => $shared->value, 'updated_by' => null])->save();

                $audit->record('setting.changed', null,
                    ['key' => self::KEY, 'scope_type' => 'company', 'scope_id' => $first->id, 'value' => null],
                    ['key' => self::KEY, 'scope_type' => 'company', 'scope_id' => $first->id, 'value' => $shared->value],
                    ['reason' => 'The name shown on bills is now each company’s own (ADR 0045 amendment).'],
                    Actor::system());
            });
        }
    }

    public function down(): void
    {
        // Data only; see above.
    }
};
