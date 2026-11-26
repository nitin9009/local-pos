<?php

declare(strict_types=1);

namespace App\Platform\Users;

use App\Audit\Actor;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Platform administration of users, for Super Admins (ADR 0004, ADR 0018):
 * deactivate and reactivate, grant and revoke Super Admin.
 *
 * Users are deactivated, never deleted. A deactivated user can't sign in,
 * and their sessions end at once. There is always at least one active
 * Super Admin: the last one can't be deactivated or demoted. That is
 * checked with every active Super Admin row locked, so two Super Admins
 * removing each other at the same moment can't both succeed.
 *
 * UserObserver writes each change, with its reason, to the platform audit
 * chain in the same transaction.
 */
final class UserAdministration
{
    public function __construct(private readonly DatabaseManager $db) {}

    public function deactivate(User $target, User $by, string $reason): User
    {
        return $this->change($target, $by, $reason, function (User $user): void {
            if (! $user->isActive()) {
                return;
            }

            if ($user->is_super_admin) {
                $this->assertNotLastActiveSuperAdmin($user, 'deactivated');
            }

            $user->deactivated_at = now();
            $user->save();

            // End every session now, not only at the next request.
            $this->db->connection()->table('sessions')->where('user_id', $user->id)->delete();
        });
    }

    public function reactivate(User $target, User $by, string $reason): User
    {
        return $this->change($target, $by, $reason, function (User $user): void {
            $user->deactivated_at = null;
            $user->save();
        });
    }

    public function grantSuperAdmin(User $target, User $by, string $reason): User
    {
        return $this->change($target, $by, $reason, function (User $user): void {
            if (! $user->isActive()) {
                throw new InvalidArgumentException('Reactivate this user before making them a Super Admin.');
            }

            $user->is_super_admin = true;
            $user->save();
        });
    }

    public function revokeSuperAdmin(User $target, User $by, string $reason): User
    {
        return $this->change($target, $by, $reason, function (User $user): void {
            if (! $user->is_super_admin) {
                return;
            }

            $this->assertNotLastActiveSuperAdmin($user, 'demoted');

            $user->is_super_admin = false;
            $user->save();
        });
    }

    /**
     * @param  callable(User): void  $apply
     */
    private function change(User $target, User $by, string $reason, callable $apply): User
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Give a reason; it is recorded in the audit log.');
        }

        return $this->db->connection()->transaction(function () use ($target, $by, $reason, $apply): User {
            // Lock every active Super Admin first, in a fixed order, before
            // reading anything: the check below then sees committed state.
            $superAdmins = User::query()
                ->where('is_super_admin', true)
                ->whereNull('deactivated_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if (! in_array($by->id, $superAdmins, true)) {
                throw new AuthorizationException('Only an active Super Admin can do this.');
            }

            $user = User::query()->lockForUpdate()->findOrFail($target->id);
            $user->auditReason = $reason;
            $user->auditActor = Actor::user($by->id);
            $apply($user);

            $target->setRawAttributes($user->getAttributes(), true);

            return $user;
        });
    }

    private function assertNotLastActiveSuperAdmin(User $user, string $verb): void
    {
        $others = User::query()
            ->where('is_super_admin', true)
            ->whereNull('deactivated_at')
            ->whereKeyNot($user->id)
            ->count();

        if ($others === 0) {
            throw new LastActiveSuperAdmin("The last active Super Admin can't be {$verb}. Make someone else a Super Admin first.");
        }
    }
}
