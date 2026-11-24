<?php

declare(strict_types=1);

namespace App\Tenancy;

use Illuminate\Support\Str;
use Stancl\Tenancy\Contracts\UniqueIdentifierGenerator;

/**
 * Tenant IDs are UUIDv7, like every other primary key (TDR-5).
 */
final class UuidV7Generator implements UniqueIdentifierGenerator
{
    public static function generate(mixed $resource): string
    {
        return (string) Str::uuid7();
    }
}
