<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invitations (ADR 0012, ADR 0020): signed, expiring, single-use, bound to
 * one email address. The token is stored only as a SHA-256 hash; the
 * plaintext exists only in the email.
 *
 * - tenant_invitations (platform): a Super Admin invites the owner of a new
 *   business. Accepting it creates the tenant, so there is no tenant yet.
 * - member_invitations (tenant, row-level security): someone with
 *   users.manage invites a person into their business with one role.
 *
 * Accepted, revoked and expired invitations stay for the record: the
 * runtime user has no DELETE on either table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_invitations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('business_name', 150);
            $table->string('email');
            $table->char('token_hash', 64)->nullable()->unique();
            $table->timestampTz('expires_at')->nullable();
            $table->uuid('invited_by');
            $table->foreign('invited_by')->references('id')->on('users')->restrictOnDelete();
            $table->unsignedSmallInteger('send_count')->default(0);
            $table->timestampTz('last_sent_at')->nullable();
            $table->timestampTz('accepted_at')->nullable();
            $table->uuid('accepted_user_id')->nullable();
            $table->foreign('accepted_user_id')->references('id')->on('users')->restrictOnDelete();
            // The tenant its acceptance created. Not 'tenant_id': this is a platform table (TenantTablesTest).
            $table->uuid('created_tenant_id')->nullable();
            $table->foreign('created_tenant_id')->references('id')->on('tenants')->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('CREATE INDEX tenant_invitations_email_index ON public.tenant_invitations (lower(email))');

        TenantSchema::create('member_invitations', function (Blueprint $table): void {
            $table->string('email');
            TenantSchema::foreignUuid($table, 'role_id', 'roles');
            TenantSchema::foreignUuid($table, 'company_id', 'companies')->nullable();
            TenantSchema::foreignUuid($table, 'branch_id', 'branches')->nullable();
            $table->char('token_hash', 64)->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->uuid('invited_by');
            $table->foreign('invited_by')->references('id')->on('users')->restrictOnDelete();
            $table->unsignedSmallInteger('send_count')->default(0);
            $table->timestampTz('last_sent_at')->nullable();
            $table->timestampTz('accepted_at')->nullable();
            $table->uuid('accepted_user_id')->nullable();
            $table->foreign('accepted_user_id')->references('id')->on('users')->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['token_hash']);
        });
        DB::statement('ALTER TABLE public.member_invitations ADD CONSTRAINT member_invitations_one_scope_check CHECK (company_id IS NULL OR branch_id IS NULL)');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE DELETE, TRUNCATE ON public.tenant_invitations, public.member_invitations FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Invitations are kept for the record; not reversed.');
    }
};
