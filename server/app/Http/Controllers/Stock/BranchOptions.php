<?php

declare(strict_types=1);

namespace App\Http\Controllers\Stock;

use App\Models\Branch;
use App\Models\Company;

/**
 * The branches a stock page offers: by name, and with their company when
 * they belong to more than one ("Gwalior, Asha Stores").
 */
final class BranchOptions
{
    /**
     * @param  list<Branch>  $branches  with their companies loaded
     * @return list<array{id: string, name: string}>
     */
    public static function of(array $branches): array
    {
        $several = count(array_unique(array_map(fn (Branch $branch): string => $branch->company_id, $branches))) > 1;

        return array_map(fn (Branch $branch): array => [
            'id' => $branch->id,
            'name' => $several
                ? (string) __(':branch, :company', ['branch' => $branch->name, 'company' => $branch->company instanceof Company ? $branch->company->name : ''])
                : $branch->name,
        ], $branches);
    }

    /**
     * The branch asked for, else the first; 404 for one not offered.
     *
     * @param  list<Branch>  $branches
     */
    public static function pick(array $branches, ?string $id): ?Branch
    {
        if ($id === null) {
            return $branches[0] ?? null;
        }

        foreach ($branches as $branch) {
            if ($branch->id === $id) {
                return $branch;
            }
        }

        abort(404);
    }
}
