<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TableGuards;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier PINs and counter sessions (ADR 0023).
 *
 * - cashier_pins (tenant): one per membership. bcrypt over the hex HMAC of
 *   the PIN under a versioned pepper kept only in .env; the last 3 hashes
 *   for the reuse rule; the lock state. Never deleted.
 * - counter_sessions (tenant): a cashier signed in on one device. The
 *   token is kept as SHA-256. Ended, not deleted.
 * - pin_peppers (platform): per pepper version, an HMAC check value that
 *   lets the deploy notice a lost or mistyped pepper. No secret. Never
 *   deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('cashier_pins', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'membership_id', 'memberships');
            $table->string('pin_hash', 100);
            $table->smallInteger('pepper_version');
            // The last 3 PINs: [{hash, pepper_version}], newest first.
            $table->jsonb('previous_pins')->default('[]');
            $table->integer('pin_version')->default(1);
            $table->boolean('must_change')->default(false);
            $table->timestampTz('temporary_expires_at')->nullable();
            $table->uuid('set_by')->nullable();
            $table->foreign('set_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampTz('set_at');
            $table->smallInteger('failed_in_row')->default(0);
            $table->smallInteger('lock_level')->default(0);
            $table->timestampTz('locked_until')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['membership_id']);
        });

        TenantSchema::create('counter_sessions', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'device_id', 'devices');
            TenantSchema::foreignUuid($table, 'membership_id', 'memberships');
            $table->char('token_hash', 64);
            $table->boolean('must_change')->default(false);
            $table->timestampTz('started_at');
            $table->timestampTz('last_activity_at');
            $table->timestampTz('expires_at');
            $table->timestampTz('ended_at')->nullable();
            $table->string('end_reason', 20)->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['token_hash']);
            $table->index(['tenant_id', 'membership_id']);
            $table->index(['tenant_id', 'device_id']);
        });

        Schema::create('pin_peppers', function (Blueprint $table): void {
            $table->smallInteger('version')->primary();
            // HMAC-SHA256(pepper, "local-pos/pin-pepper-check"), hex.
            $table->char('check_hash', 64);
            $table->timestampTz('created_at');
        });
        TableGuards::protect('pin_peppers');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE DELETE, TRUNCATE ON public.cashier_pins FROM {$runtime}");
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.pin_peppers FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('PINs and sessions are kept for the record; not reversed.');
    }
};
