<?php

declare(strict_types=1);

namespace App\Devices;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Models\Device;
use App\Models\DeviceKeyEscrow;
use App\Support\FieldErrors;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Stores counters' database keys, encrypted on the device to the current
 * escrow public key (ADR 0047 §7). The server can't open them; it checks
 * only what binds a blob to its device and key, keeps the first blob for
 * each device, escrow key and database key, and adds a row for a new one.
 * Audited with IDs and the blob's hash, never the blob.
 */
final class KeyEscrows
{
    public function __construct(
        private readonly EscrowKeys $keys,
        private readonly AuditLogger $audit,
        private readonly DatabaseManager $db,
    ) {}

    /**
     * @return array{escrow: DeviceKeyEscrow, stored: bool} stored is false when the server already held it
     *
     * @throws FieldErrors what the device must change
     * @throws NoEscrowKey while no escrow key is in place
     */
    public function store(Device $device, string $escrowKeyId, string $dbKeyId, string $label, string $blob): array
    {
        $current = $this->keys->current() ?? throw new NoEscrowKey;
        $errors = [];

        if ($escrowKeyId !== $current) {
            $errors['escrow_key_id'] = __('Wrap the key to the current escrow key, :id.', ['id' => $current]);
        }

        if ($label !== EscrowKeys::label($device->id)) {
            $errors['label'] = __('The label must name this device.');
        }

        $raw = base64_decode($blob, true);

        if ($raw === false || strlen($raw) !== EscrowKeys::BLOB_BYTES || base64_encode($raw) !== $blob) {
            $errors['blob'] = __('The blob must be :bytes bytes of RSA-4096 ciphertext, in base64.', ['bytes' => EscrowKeys::BLOB_BYTES]);
        }

        if ($errors !== []) {
            throw new FieldErrors($errors);
        }

        $held = $this->held($device, $escrowKeyId, $dbKeyId);

        if ($held !== null) {
            return ['escrow' => $held, 'stored' => false];
        }

        try {
            $escrow = $this->db->connection()->transaction(function () use ($device, $escrowKeyId, $dbKeyId, $label, $blob, $raw): DeviceKeyEscrow {
                $escrow = (new DeviceKeyEscrow)->forceFill([
                    'device_id' => $device->id,
                    'escrow_key_id' => $escrowKeyId,
                    'db_key_id' => strtolower($dbKeyId),
                    'label' => $label,
                    'blob' => $blob,
                    'blob_sha256' => hash('sha256', (string) $raw),
                ]);
                $escrow->save();

                $this->audit->record('device.key_escrowed', $escrow, null, [
                    'device_id' => $device->id,
                    'escrow_key_id' => $escrowKeyId,
                    'db_key_id' => $escrow->db_key_id,
                    'blob_sha256' => $escrow->blob_sha256,
                ], null, Actor::device($device->id));

                return $escrow;
            });
        } catch (UniqueConstraintViolationException) {
            // The same device sent it twice at once: the first one is kept.
            $held = $this->held($device, $escrowKeyId, $dbKeyId);

            if ($held === null) {
                throw new LogicException('A key escrow clashed with a row that is not there.');
            }

            return ['escrow' => $held, 'stored' => false];
        }

        Log::info('Key escrow stored', ['device_id' => $device->id, 'escrow_key_id' => $escrowKeyId]);

        return ['escrow' => $escrow, 'stored' => true];
    }

    /**
     * What the pull's first page says (ADR 0047 §7): the escrow key to wrap
     * to, and which of this device's database keys the server holds for it.
     * A device whose key isn't listed sends its blob (A2).
     *
     * @return array{key_id: string|null, stored_db_key_ids: list<string>}
     */
    public function forPull(Device $device): array
    {
        $current = $this->keys->current();

        if ($current === null) {
            return ['key_id' => null, 'stored_db_key_ids' => []];
        }

        /** @var list<string> $stored */
        $stored = DeviceKeyEscrow::query()
            ->where('device_id', $device->id)
            ->where('escrow_key_id', $current)
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('db_key_id')
            ->all();

        return ['key_id' => $current, 'stored_db_key_ids' => $stored];
    }

    private function held(Device $device, string $escrowKeyId, string $dbKeyId): ?DeviceKeyEscrow
    {
        return DeviceKeyEscrow::query()
            ->where('device_id', $device->id)
            ->where('escrow_key_id', $escrowKeyId)
            ->where('db_key_id', strtolower($dbKeyId))
            ->first();
    }
}
