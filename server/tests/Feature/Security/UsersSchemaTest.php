<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Users have UUIDv7 keys and unique, case-insensitive email addresses
 * (ADR 0007, ADR 0017).
 */

it('gives users UUIDv7 keys, and sessions UUID user IDs', function () {
    $user = User::factory()->create();

    expect(Str::isUuid($user->id))->toBeTrue()
        ->and($user->id[14])->toBe('7');

    $types = DB::select(<<<'SQL'
        SELECT table_name, column_name, data_type FROM information_schema.columns
        WHERE table_schema = 'public'
          AND ((table_name = 'users' AND column_name = 'id') OR (table_name = 'sessions' AND column_name = 'user_id'))
        ORDER BY table_name
        SQL);

    expect(array_column($types, 'data_type'))->toBe(['uuid', 'uuid']);
});

it('rejects a second account with the same email in a different case', function () {
    User::factory()->create(['email' => 'same@example.com']);

    expectSqlState('23505', fn () => DB::insert(
        "INSERT INTO public.users (id, name, email, password, created_at, updated_at) VALUES (?, 'Twin', 'SAME@example.com', 'x', now(), now())",
        [(string) Str::uuid7()],
    ));
});
