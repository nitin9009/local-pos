<?php

declare(strict_types=1);

namespace App\Imports;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

/**
 * One kind of file (ADR 0033): its columns, how a file is checked without
 * saving anything (in a fixed number of queries, whatever its length), and
 * how one record is saved, through the service the forms use, which
 * checks it again.
 */
interface ImportKind
{
    /**
     * The permission to import, see and confirm this kind.
     */
    public function permission(): string;

    /**
     * The columns a file may have, for this user.
     *
     * @return list<string>
     */
    public function columns(): array;

    /** @return list<string> */
    public function required(): array;

    public function preview(User $actor, CsvFile $file): Preview;

    /**
     * Creates one record, or finds it already there.
     *
     * @param  array<string, mixed>  $data  as the preview left it
     * @return array{0: 'created'|'skipped', 1: string} and the record's ID
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function save(User $actor, array $data): array;
}
