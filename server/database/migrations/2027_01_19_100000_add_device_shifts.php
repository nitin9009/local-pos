<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shifts from the counter app (ADR 0044 amendment, S7b-3a).
 *
 * - device_bills.shift_id: the shift a received bill or note was printed
 *   in, as the device sent it, so a device shift's close knows which bills
 *   it waits for. Nullable: bills received before this have none.
 * - device_shift_settlements: insert-only, one per device shift once every
 *   bill and note of it has posted or been decided. It records the
 *   server's expected figures then, whether they differ from the device's
 *   (expected_differs), and the difference's voucher when it posted
 *   without approval.
 * - check_one_open_shift: one open shift per counter and device. A shift
 *   left open by a replaced PC doesn't stop its replacement opening one.
 *
 * Expand only: the previous release writes no device shift.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_bills', function (Blueprint $table): void {
            $table->uuid('shift_id')->nullable();
            $table->index(['tenant_id', 'shift_id']);
        });

        TenantSchema::create('device_shift_settlements', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'shift_id', 'counter_shifts');
            $table->uuid('count_id');
            $table->bigInteger('server_expected_cash_paise');
            $table->bigInteger('server_expected_upi_paise');
            $table->bigInteger('server_expected_card_paise');
            $table->boolean('expected_differs');
            TenantSchema::foreignUuid($table, 'voucher_id', 'vouchers')->nullable();
            $table->timestampTz('settled_at');
            $table->timestampsTz();

            TenantSchema::unique($table, ['shift_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.device_shift_settlements
                ADD CONSTRAINT device_shift_settlements_count_foreign FOREIGN KEY (tenant_id, count_id, shift_id)
                    REFERENCES public.shift_counts (tenant_id, id, shift_id) ON DELETE RESTRICT
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.check_one_open_shift() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                open_shifts integer;
            BEGIN
                PERFORM 1 FROM public.counter_shifts s WHERE s.tenant_id = NEW.tenant_id AND s.id = NEW.id;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'shift % can''t be checked: its rows are not visible', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;

                SELECT count(*) INTO open_shifts
                FROM public.counter_shifts s
                WHERE s.tenant_id = NEW.tenant_id AND s.counter_id = NEW.counter_id
                  AND s.device_id IS NOT DISTINCT FROM NEW.device_id
                  AND NOT EXISTS (
                      SELECT 1 FROM public.shift_closes c WHERE c.tenant_id = s.tenant_id AND c.shift_id = s.id
                  );

                IF open_shifts > 1 THEN
                    RAISE EXCEPTION 'counter %: % shifts are open, but only one may be', NEW.counter_id, open_shifts
                        USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.check_one_open_shift() FROM PUBLIC');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.device_shift_settlements FROM {$runtime}");
        }
    }

    public function down(): void
    {
        // Forward only (expand/contract).
    }
};
