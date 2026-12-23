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
 * One refund of a credit note (ADR 0041): the amount given back in one
 * mode. "credit" goes back to the bill's customer's account; "exchange"
 * is set against a new bill. Never changed or deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $credit_note_id
 * @property int $line_no
 * @property string $mode cash, upi, card, credit or exchange
 * @property int $amount_paise
 * @property string|null $party_id a credit refund's party: the note's
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SalesCreditNoteRefund extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const MODES = ['cash', 'upi', 'card', 'credit', 'exchange'];

    protected $guarded = ['*'];

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('Issued credit notes never change.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Issued credit notes are never deleted.');
    }

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'amount_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
