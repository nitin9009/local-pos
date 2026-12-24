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
 * Where a counter's bill or credit note and the server's working of it
 * part (ADR 0044):
 * the bill posts as printed, and this keeps the server's figures for the
 * bill's page. Written before the bill is posted; the voucher's
 * figures_differ flag carries the difference.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $invoice_id a bill's, or
 * @property string|null $credit_note_id a credit note's (S7b-2): exactly one is set
 * @property int $printed_total_paise
 * @property int|null $server_total_paise
 * @property int $difference_paise
 * @property string $reason recomputed|accepted
 * @property list<array{line_no: int, field: string, printed: int|string, server: int|string|null}> $lines
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class DeviceBillFigures extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** The server worked the bill out from its lines and got other figures. */
    public const RECOMPUTED = 'recomputed';

    /** An Admin accepted printed figures that didn't add up; the gap went to Round-off. */
    public const ACCEPTED = 'accepted';

    protected $table = 'device_bill_figures';

    protected $guarded = ['*'];

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A bill’s figures are kept as worked out.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A bill’s figures are kept as worked out.');
    }

    protected function casts(): array
    {
        return [
            'printed_total_paise' => 'integer',
            'server_total_paise' => 'integer',
            'difference_paise' => 'integer',
            'lines' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
