<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;

/**
 * Creates a platform Super Admin from the server's command line (ADR 0004,
 * ADR 0012, ADR 0017): tenants are invite-only, so the first account can't
 * sign up. The password is entered hidden, twice, and must meet the password
 * policy, including the breach check. The email counts as verified, and
 * two-factor sign-in must be set up at the first sign-in. The UserObserver
 * records the new account in the platform audit log.
 */
final class CreateSuperAdminCommand extends Command
{
    /** @var string */
    protected $signature = 'platform:create-super-admin
        {email : Email address used to sign in}
        {name : Full name}';

    /** @var string */
    protected $description = 'Create a platform Super Admin (two-factor sign-in is required at first sign-in)';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $name = trim((string) $this->argument('name'));

        $details = Validator::make(['email' => $email, 'name' => $name], [
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'name' => ['required', 'string', 'max:255'],
        ]);

        if ($details->fails()) {
            $this->components->error(implode(' ', $details->errors()->all()));

            return self::FAILURE;
        }

        $first = password(label: 'Password', required: true, hint: 'At least 12 characters; not a password from a known breach.');
        $second = password(label: 'Repeat the password', required: true);

        $check = Validator::make(
            ['password' => $first, 'password_confirmation' => $second],
            ['password' => ['required', 'string', Password::defaults(), 'confirmed']],
        );

        if ($check->fails()) {
            $this->components->error(implode(' ', $check->errors()->all()));

            return self::FAILURE;
        }

        $user = DB::transaction(function () use ($email, $name, $first): User {
            $user = new User;
            $user->forceFill([
                'name' => $name,
                'email' => $email,
                'password' => $first,
                'email_verified_at' => now(),
                'is_super_admin' => true,
            ])->save();

            return $user;
        });

        $this->components->info("Super Admin {$user->email} created. Two-factor sign-in must be set up at the first sign-in.");

        return self::SUCCESS;
    }
}
