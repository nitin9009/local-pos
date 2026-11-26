<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Models\User;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * The tenants the signed-in user can open: their active memberships in
 * active tenants (ADR 0019), read through public.platform_user_tenants().
 *
 * The database function returns whatever user it is asked about, so this
 * class only ever asks about the user signed in on the web guard. Never
 * call the function from anywhere else.
 */
final class UserTenants
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly AuthFactory $auth,
    ) {}

    /**
     * @return list<array{id: string, name: string}>
     */
    public function forSignedInUser(User $user): array
    {
        $signedIn = $this->auth->guard('web')->user();

        if (! $signedIn instanceof User || $signedIn->id !== $user->id) {
            throw new LogicException('Only the signed-in user\'s own tenants can be listed.');
        }

        if (! $user->isActive()) {
            return [];
        }

        $rows = $this->db->connection()->select('SELECT tenant_id, tenant_name FROM public.platform_user_tenants(?)', [$user->id]);

        return array_values(array_map(function (mixed $row): array {
            $row = (array) $row;

            return ['id' => (string) $row['tenant_id'], 'name' => (string) $row['tenant_name']];
        }, $rows));
    }

    public function includes(User $user, string $tenantId): bool
    {
        foreach ($this->forSignedInUser($user) as $tenant) {
            if ($tenant['id'] === $tenantId) {
                return true;
            }
        }

        return false;
    }
}
