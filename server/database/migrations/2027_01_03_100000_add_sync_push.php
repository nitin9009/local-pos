<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a counter pushes (ADR 0039, S7a).
 *
 * - sync_batches: each signed batch that brought something new, as it
 *   arrived (body and signature), so a dispute can be checked later.
 * - sync_entries: the entries an approved device sent, in its sequence;
 *   unique per device and sequence number. The payload is kept with its
 *   SHA-256, so a resent entry can be compared.
 * - sync_held_entries: the quarantine. Whatever a revoked device sends, a
 *   bill whose number couldn't be recorded, and anything that can't be
 *   applied, kept as received for an Admin to accept or reject.
 * - sync_held_decisions: an Admin's answer, one per held entry.
 * - device_bills: bills received and numbered, waiting to post until S3's
 *   poster posts them. The saved document for the numbering rule.
 * - counter_customer_links: the customer a counter made (by its own ID),
 *   and the party it became.
 * - devices: the sequence accepted, the last push and pull, what the
 *   counter reports of its outbox, and why it needs attention.
 * - document_number_gaps.reason gains "cancelled": a rejected bill's
 *   number (GSTR-1 Table 13).
 *
 * All new tables are insert-only: guard_update and guard_delete, and no
 * UPDATE or DELETE for the runtime user.
 *
 * Expand-safe: nullable columns without defaults on devices (no rewrite on
 * PostgreSQL 10), and the previous release never reads the new tables or
 * writes the new gap reason.
 */
return new class extends Migration
{
    private const TABLES = ['sync_batches', 'sync_entries', 'sync_held_entries', 'sync_held_decisions', 'device_bills', 'counter_customer_links'];

    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->bigInteger('sync_last_seq')->nullable();
            $table->timestampTz('sync_last_push_at')->nullable();
            $table->timestampTz('sync_last_pull_at')->nullable();
            $table->integer('outbox_count')->nullable();
            $table->timestampTz('outbox_oldest_at')->nullable();
            $table->timestampTz('outbox_reported_at')->nullable();
            $table->string('attention_reason', 20)->nullable();
            $table->timestampTz('attention_at')->nullable();
        });

        TenantSchema::create('sync_batches', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'device_id', 'devices');
            $table->string('via', 9);
            $table->text('body');
            $table->string('signature', 100);
            $table->bigInteger('first_seq');
            $table->bigInteger('last_seq');
            $table->integer('entry_count');
            $table->timestampsTz();

            $table->index(['tenant_id', 'device_id']);
        });

        TenantSchema::create('sync_entries', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'device_id', 'devices');
            TenantSchema::foreignUuid($table, 'batch_id', 'sync_batches');
            $table->bigInteger('seq');
            $table->string('kind', 30);
            $table->text('payload');
            $table->char('payload_sha256', 64);
            $table->timestampTz('device_time')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['device_id', 'seq']);
        });

        TenantSchema::create('sync_held_entries', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'device_id', 'devices');
            TenantSchema::foreignUuid($table, 'batch_id', 'sync_batches');
            $table->uuid('entry_id');
            $table->bigInteger('seq');
            $table->string('kind', 30);
            $table->text('payload');
            $table->char('payload_sha256', 64);
            $table->timestampTz('device_time')->nullable();
            $table->string('reason', 20);
            $table->string('detail', 500)->nullable();
            TenantSchema::foreignUuid($table, 'sync_entry_id', 'sync_entries')->nullable();
            TenantSchema::foreignUuid($table, 'conflict_id', 'document_number_conflicts')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['device_id', 'entry_id']);
        });

        TenantSchema::create('sync_held_decisions', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'held_entry_id', 'sync_held_entries');
            $table->string('decision', 8);
            $table->string('number', 16)->nullable();
            TenantSchema::foreignUuid($table, 'document_number_id', 'document_numbers')->nullable();
            $table->string('reason', 500)->nullable();
            $table->uuid('decided_by');
            $table->foreign('decided_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampsTz();

            TenantSchema::unique($table, ['held_entry_id']);
        });

        TenantSchema::create('device_bills', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'device_id', 'devices');
            TenantSchema::foreignUuid($table, 'counter_id', 'counters');
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            $table->string('doc_type', 20);
            $table->string('number', 16);
            $table->date('document_date');
            TenantSchema::foreignUuid($table, 'document_number_id', 'document_numbers');
            TenantSchema::foreignUuid($table, 'sync_entry_id', 'sync_entries')->nullable();
            TenantSchema::foreignUuid($table, 'held_entry_id', 'sync_held_entries')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'device_id']);
        });

        TenantSchema::create('counter_customer_links', function (Blueprint $table): void {
            $table->uuid('counter_customer_id');
            TenantSchema::foreignUuid($table, 'party_id', 'parties');
            TenantSchema::foreignUuid($table, 'device_id', 'devices');
            TenantSchema::foreignUuid($table, 'sync_entry_id', 'sync_entries');
            $table->string('match', 8);
            TenantSchema::foreignUuid($table, 'duplicate_of_party_id', 'parties')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['counter_customer_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.devices
                ADD CONSTRAINT devices_sync_last_seq_check CHECK (sync_last_seq IS NULL OR sync_last_seq >= 0),
                ADD CONSTRAINT devices_outbox_count_check CHECK (outbox_count IS NULL OR outbox_count >= 0),
                ADD CONSTRAINT devices_attention_reason_check CHECK (attention_reason IS NULL OR attention_reason IN ('sequence_conflict'))
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE public.sync_batches
                ADD CONSTRAINT sync_batches_via_check CHECK (via IN ('token', 'signature')),
                ADD CONSTRAINT sync_batches_seq_check CHECK (first_seq >= 1 AND last_seq >= first_seq AND entry_count >= 1)
            SQL);
        DB::statement('ALTER TABLE public.sync_entries ADD CONSTRAINT sync_entries_seq_check CHECK (seq >= 1)');
        DB::statement(<<<'SQL'
            ALTER TABLE public.sync_held_entries
                ADD CONSTRAINT sync_held_entries_seq_check CHECK (seq >= 1),
                ADD CONSTRAINT sync_held_entries_reason_check CHECK (reason IN ('device_revoked', 'sequence_conflict', 'number_refused', 'number_quarantined', 'invalid_entry', 'unknown_kind', 'duplicate_bill', 'customer_refused'))
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE public.sync_held_decisions
                ADD CONSTRAINT sync_held_decisions_decision_check CHECK (
                    (decision = 'accepted')
                    OR (decision = 'rejected' AND reason IS NOT NULL AND document_number_id IS NULL)
                )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE public.device_bills
                ADD CONSTRAINT device_bills_doc_type_check CHECK (doc_type IN ('sales_invoice', 'credit_note')),
                ADD CONSTRAINT device_bills_source_check CHECK ((sync_entry_id IS NULL) <> (held_entry_id IS NULL))
            SQL);
        DB::statement("ALTER TABLE public.counter_customer_links ADD CONSTRAINT counter_customer_links_match_check CHECK (match IN ('created', 'gstin', 'phone'))");

        // Expand: the previous release writes only lost_with_device.
        DB::statement('ALTER TABLE public.document_number_gaps DROP CONSTRAINT document_number_gaps_reason_check');
        DB::statement("ALTER TABLE public.document_number_gaps ADD CONSTRAINT document_number_gaps_reason_check CHECK (reason IN ('lost_with_device', 'cancelled'))");

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement('REVOKE UPDATE, DELETE, TRUNCATE ON public.'.implode(', public.', self::TABLES)." FROM {$runtime}");
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }

        DB::statement('ALTER TABLE public.document_number_gaps DROP CONSTRAINT document_number_gaps_reason_check');
        DB::statement("ALTER TABLE public.document_number_gaps ADD CONSTRAINT document_number_gaps_reason_check CHECK (reason IN ('lost_with_device'))");
        DB::statement('ALTER TABLE public.devices DROP COLUMN IF EXISTS sync_last_seq, DROP COLUMN IF EXISTS sync_last_push_at, DROP COLUMN IF EXISTS sync_last_pull_at, DROP COLUMN IF EXISTS outbox_count, DROP COLUMN IF EXISTS outbox_oldest_at, DROP COLUMN IF EXISTS outbox_reported_at, DROP COLUMN IF EXISTS attention_reason, DROP COLUMN IF EXISTS attention_at');
    }
};
