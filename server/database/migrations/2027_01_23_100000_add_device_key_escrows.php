<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * The offline key escrow's blobs (ADR 0047 §7): each counter's database
 * key, encrypted on the device to an escrow public key whose private key
 * never reaches the host. The server can't open a blob.
 *
 * One row per device, escrow key and database key. A new database key or a
 * new escrow key adds a row; nothing is replaced (the newest row wins).
 * Insert-only (TableGuards NEVER_UPDATE and NEVER_DELETE; SELECT and INSERT
 * for the runtime user).
 *
 * The label binds a blob to its device: the device uses it as the OAEP
 * label, and the check here refuses any other.
 *
 * Expand only: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('device_key_escrows', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'device_id', 'devices');
            // The escrow key wrapped to, as config/escrow.php names it: v1, v2, …
            $table->string('escrow_key_id', 10);
            // The device's own ID for its database key; a new key gets a new ID.
            $table->uuid('db_key_id');
            $table->string('label', 120);
            // RSA-4096 OAEP ciphertext: 512 bytes, base64.
            $table->string('blob', 684);
            $table->char('blob_sha256', 64);
            $table->timestampsTz();

            TenantSchema::unique($table, ['device_id', 'escrow_key_id', 'db_key_id']);
            $table->index(['tenant_id', 'escrow_key_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.device_key_escrows
                ADD CONSTRAINT device_key_escrows_escrow_key_check CHECK (escrow_key_id ~ '^v[1-9][0-9]{0,8}$'),
                ADD CONSTRAINT device_key_escrows_label_check
                    CHECK (label = 'com.adaptiveenterprisesolutions.localpos.counter.db-key.v1:' || device_id::text),
                ADD CONSTRAINT device_key_escrows_blob_check CHECK (length(blob) = 684 AND blob ~ '^[A-Za-z0-9+/]+={0,2}$'),
                ADD CONSTRAINT device_key_escrows_blob_sha256_check CHECK (blob_sha256 ~ '^[0-9a-f]{64}$')
            SQL);

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.device_key_escrows FROM {$runtime}");
        }
    }

    public function down(): void
    {
        DB::statement('DROP TABLE public.device_key_escrows');
    }
};
