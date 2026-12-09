<?php

declare(strict_types=1);

namespace App\Parties;

use App\Models\Party;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reads parties for lists and lookups (ADR 0029 §7):
 *  - a phone number or GSTIN is found with = only, which uses its index
 *    under row-level security;
 *  - a name with ILIKE and a limit, which reads the business's rows;
 *  - pages are keyset on the UUIDv7 id, newest first, never OFFSET.
 * A page is two queries, however many parties it shows.
 */
final class PartyList
{
    public const PAGE = 50;

    public const KINDS = ['customer', 'supplier'];

    /**
     * @param  'customer'|'supplier'|null  $kind
     * @return array{parties: Collection<int, Party>, next: string|null}
     */
    public function page(?string $search, ?string $kind, ?string $groupId, bool $archived, ?string $after, int $size = self::PAGE): array
    {
        $search = $search === null ? '' : trim($search);

        $parties = Party::query()
            ->when($archived, fn (Builder $query) => $query->whereNotNull('archived_at'), fn (Builder $query) => $query->whereNull('archived_at'))
            ->when($kind === 'customer', fn (Builder $query) => $query->where('is_customer', true))
            ->when($kind === 'supplier', fn (Builder $query) => $query->where('is_supplier', true))
            ->when($groupId !== null, fn (Builder $query) => $query->where('customer_group_id', $groupId))
            ->when($after !== null, fn (Builder $query) => $query->where('id', '<', $after))
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'ILIKE', '%'.self::escapeLike($search).'%');
                $phone = Phone::normalise($search);
                $gstin = strtoupper((string) preg_replace('/\s+/', '', $search));

                if ($phone !== null) {
                    $query->orWhere('phone', $phone);
                }

                if (preg_match('/^[0-9]{2}[0-9A-Z]{13}$/', $gstin) === 1) {
                    $query->orWhere('gstin', $gstin);
                }
            }))
            ->with('customerGroup:id,name')
            ->orderByDesc('id')
            ->limit($size + 1)
            ->get();

        $next = null;

        if ($parties->count() > $size) {
            $parties = $parties->take($size);
            $next = $parties->last()?->id;
        }

        return ['parties' => $parties->values(), 'next' => $next];
    }

    private static function escapeLike(string $text): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text);
    }
}
