<?php

declare(strict_types=1);

namespace App\Imports;

/**
 * A file checked, nothing saved (ADR 0033): the records it would create or
 * skip, in file order, and what is wrong with it. Confirmable only when
 * there are no errors.
 *
 * @phpstan-type Record array{first_line: int, last_line: int, skip: bool, existing_id: string|null, differs: list<string>, data: array<string, mixed>}
 */
final readonly class Preview
{
    /**
     * @param  list<Record>  $records
     * @param  array<string, list<string>>  $new  names to be created first: categories, brands, groups
     * @param  array<string, int>  $notes  counts the check points out, such as same_name: parties added beside one of the same name
     */
    public function __construct(
        public array $records,
        public LineErrors $errors,
        public array $new = [],
        public array $notes = [],
    ) {}
}
