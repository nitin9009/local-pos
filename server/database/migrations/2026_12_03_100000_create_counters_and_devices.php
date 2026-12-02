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
 * Counters and devices (ADR 0022).
 *
 * - counters (tenant): billing points in a branch. Archived, never deleted.
 * - devices (tenant): a registered counter PC. Holds only the device's
 *   public key; the private key never leaves the device. Revoked, never
 *   deleted.
 * - device_enrolments (platform): one-time sign-up codes, stored as SHA-256
 *   hashes. A device types the code before anyone knows its tenant, so the
 *   code must lead to the tenant: enrolment_tenant_id. Not 'tenant_id',
 *   which marks row-level-security tables (TenantTablesTest).
 * - personal_access_tokens (platform): Sanctum's device tokens (TDR-9), as
 *   SHA-256 hashes, with UUIDv7 keys and the device's tenant, which the
 *   device guard needs before row-level security lets it read the device.
 *
 * New tables only, so the previous release runs unchanged (expand).
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('counters', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'branch_id', 'branches');
            $table->string('name', 100);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });
        // One name per branch among counters in use.
        DB::statement('CREATE UNIQUE INDEX counters_tenant_id_branch_id_name_unique ON public.counters (tenant_id, branch_id, lower(name)) WHERE archived_at IS NULL');

        TenantSchema::create('devices', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'branch_id', 'branches');
            // Required for counters; PWAs and connectors (later) belong to a branch only.
            TenantSchema::foreignUuid($table, 'counter_id', 'counters')->nullable();
            $table->string('kind', 20);
            $table->string('name', 100);
            $table->string('app_version', 50)->nullable();
            // SubjectPublicKeyInfo (DER), base64. ECDSA P-256 only.
            $table->text('public_key');
            // First 80 bits of SHA-256(SPKI), base32: shown on the device and the Devices page.
            $table->char('key_fingerprint', 16);
            $table->string('status', 10);
            $table->timestampTz('approved_at')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->foreign('approved_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampTz('rejected_at')->nullable();
            $table->uuid('rejected_by')->nullable();
            $table->foreign('rejected_by')->references('id')->on('users')->restrictOnDelete();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->uuid('revoked_by')->nullable();
            $table->foreign('revoked_by')->references('id')->on('users')->restrictOnDelete();
            $table->string('revocation_reason', 500)->nullable();
            // The one outstanding token challenge: SHA-256 of the nonce, used up atomically.
            $table->char('nonce_hash', 64)->nullable();
            $table->timestampTz('nonce_expires_at')->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            $table->string('last_seen_ip', 45)->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['key_fingerprint']);
            $table->index(['tenant_id', 'branch_id']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.devices
                ADD CONSTRAINT devices_kind_check CHECK (kind IN ('counter')),
                ADD CONSTRAINT devices_status_check CHECK (status IN ('pending', 'active', 'rejected', 'revoked')),
                ADD CONSTRAINT devices_counter_check CHECK (kind <> 'counter' OR counter_id IS NOT NULL)
            SQL);

        Schema::create('device_enrolments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('code_hash', 64)->unique();
            $table->uuid('enrolment_tenant_id');
            $table->foreign('enrolment_tenant_id')->references('id')->on('tenants')->restrictOnDelete();
            $table->uuid('counter_id');
            $table->foreign(['enrolment_tenant_id', 'counter_id'])->references(['tenant_id', 'id'])->on('counters')->restrictOnDelete();
            $table->uuid('created_by');
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->uuid('device_id')->nullable();
            $table->foreign(['enrolment_tenant_id', 'device_id'])->references(['tenant_id', 'id'])->on('devices')->restrictOnDelete();
            $table->timestampsTz();

            $table->index('expires_at');
        });
        TableGuards::protect('device_enrolments');

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tokenable_type', 50);
            $table->uuid('tokenable_id');
            $table->uuid('device_tenant_id');
            $table->foreign(['device_tenant_id', 'tokenable_id'])->references(['tenant_id', 'id'])->on('devices')->restrictOnDelete();
            $table->string('name', 100);
            $table->char('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampsTz();

            $table->index(['tokenable_type', 'tokenable_id']);
            $table->index('expires_at');
        });
        DB::statement("ALTER TABLE public.personal_access_tokens ADD CONSTRAINT personal_access_tokens_tokenable_type_check CHECK (tokenable_type IN ('device'))");
        TableGuards::protect('personal_access_tokens');

        // Archived or revoked, kept for the record (TableGuards::NEVER_DELETE adds guard_delete).
        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE DELETE, TRUNCATE ON public.counters, public.devices FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Counters and devices are kept for the record; not reversed.');
    }
};
