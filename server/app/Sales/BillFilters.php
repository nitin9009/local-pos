<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Branch;

/**
 * What the back office's bill and credit note lists are filtered by (ADR
 * 0043, S8). Dates are calendar days in India, inclusive. `counterIds` is
 * what the user may see at the branch (null: every counter); `counter`
 * narrows it to one. `kind`, `mode` and `flag` take the list's own values
 * (BillList::INVOICE_KINDS and so on), checked by the controller.
 */
final readonly class BillFilters
{
    /**
     * @param  list<string>|null  $counterIds
     */
    public function __construct(
        public Branch $branch,
        public ?array $counterIds,
        public string $from,
        public string $to,
        public ?string $counter = null,
        public ?string $shift = null,
        public ?string $kind = null,
        public ?string $mode = null,
        public ?string $customer = null,
        public ?string $flag = null,
    ) {}
}
