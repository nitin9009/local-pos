<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A GST state or union territory code (ADR 0026 §1). A platform master:
 * the runtime user may only read it, and rows change only by migration.
 *
 * @property string $code two digits, the start of a GSTIN
 * @property string $name
 * @property string|null $intra_state_levy SGST or UTGST; null for 96 Foreign Country
 * @property bool $legacy kept by existing companies, not offered to new ones (25, 28)
 * @property bool $place_of_supply_only never a company's state (96)
 */
class GstState extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    /**
     * The states a company may choose: not legacy, not place of supply only.
     *
     * @param  Builder<self>  $query
     */
    public function scopeForCompanies(Builder $query): void
    {
        $query->where('legacy', false)->where('place_of_supply_only', false);
    }

    /**
     * Whether a company may have this state. $current is the state it
     * already has: a legacy state is kept when it is saved unchanged.
     */
    public static function allowedForCompany(string $code, ?string $current = null): bool
    {
        $state = self::query()->find($code);

        return $state instanceof self
            && ! $state->place_of_supply_only
            && (! $state->legacy || $code === $current);
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('GST states change only by migration.');
    }

    protected function casts(): array
    {
        return [
            'legacy' => 'boolean',
            'place_of_supply_only' => 'boolean',
        ];
    }
}
