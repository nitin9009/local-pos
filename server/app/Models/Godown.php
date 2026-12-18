<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\GodownFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A stock location of a branch (architecture §7, INV-03). Every branch has
 * a main godown, code MAIN, made with it (App\Stock\Godowns); more come
 * with transfers in Phase 3 (ADR 0032).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $branch_id
 * @property string $name
 * @property string $code
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Godown extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<GodownFactory> */
    use HasFactory;

    use HasUuids;

    public const MAIN = 'MAIN';

    /** Stored in English; shown translated while it is unchanged. */
    public const MAIN_NAME = 'Main godown';

    protected $fillable = ['branch_id', 'name', 'code'];

    /** The name in the reader's language for the main godown, until it is renamed. */
    public function shownName(): string
    {
        return $this->code === self::MAIN && $this->name === self::MAIN_NAME ? self::mainName() : $this->name;
    }

    /** MAIN_NAME in the reader's language (a literal, for TranslationKeys). */
    public static function mainName(): string
    {
        return (string) __('Main godown');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    protected function casts(): array
    {
        return [
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
