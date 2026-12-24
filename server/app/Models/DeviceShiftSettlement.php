<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A device shift's settlement (ADR 0044 amendment, S7b-3a): written once
 * every bill and note of the shift has posted or been decided. It keeps
 * the server's expected figures then, whether they differ from the
 * device's (on the close's count), and the difference's voucher when the
 * close needed no approval. A close beyond the tolerance is approved
 * after it, and the approval carries the voucher.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $shift_id
 * @property string $count_id
 * @property int $server_expected_cash_paise
 * @property int $server_expected_upi_paise
 * @property int $server_expected_card_paise
 * @property bool $expected_differs
 * @property string|null $voucher_id
 * @property CarbonImmutable $settled_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class DeviceShiftSettlement extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['*'];

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('Shifts are kept as recorded: a correction is a new entry.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Shifts are never deleted.');
    }

    protected function casts(): array
    {
        return [
            'server_expected_cash_paise' => 'integer',
            'server_expected_upi_paise' => 'integer',
            'server_expected_card_paise' => 'integer',
            'expected_differs' => 'boolean',
            'settled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
