<?php

declare(strict_types=1);

namespace App\Parties;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\CustomerGroup;
use App\Models\Party;
use App\Models\User;
use App\Support\FieldErrors;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * Customer groups (ADR 0029 §3): one group per customer, for price lists
 * and reports later. A business starts with none. Adding one needs
 * parties.manage anywhere; renaming, archiving and restoring change it for
 * everyone, so they need it for the whole business. Audited; never
 * deleted.
 */
final readonly class CustomerGroupService
{
    public const NAME_MAX = 60;

    public function __construct(
        private PartyAccess $access,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with a translated reason
     */
    public function create(User $actor, string $name): CustomerGroup
    {
        $this->access->assertCanManage($actor);
        $name = self::name($name);
        $this->assertNameFree($name);

        return $this->saving(function () use ($actor, $name): CustomerGroup {
            $group = new CustomerGroup(['name' => $name]);
            $group->save();
            $this->audit->record('customer_group.created', $group, null, ['name' => $name], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $group;
        });
    }

    /**
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with a translated reason
     */
    public function rename(User $actor, CustomerGroup $group, string $name): CustomerGroup
    {
        $this->access->assertCanManageWholeBusiness($actor);

        if ($group->isArchived()) {
            throw new InvalidArgumentException((string) __('This is archived.'));
        }

        $name = self::name($name);
        $this->assertNameFree($name, $group->id);

        return $this->saving(function () use ($actor, $group, $name): CustomerGroup {
            $group->name = $name;

            if ($group->isDirty()) {
                $group->save();
                $this->audit->recordChange('customer_group.changed', $group, RequestContext::fromRequest(request()), Actor::user($actor->id));
            }

            return $group;
        });
    }

    /**
     * Customers keep an archived group, and still show it; no other
     * customer can join it until it is restored.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archive(User $actor, CustomerGroup $group): CustomerGroup
    {
        $this->access->assertCanManageWholeBusiness($actor);

        if ($group->isArchived()) {
            throw new InvalidArgumentException((string) __('This is archived.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $group): CustomerGroup {
            $group->archived_at = now()->toImmutable();
            $group->save();
            $this->audit->recordChange('customer_group.archived', $group, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $group;
        });
    }

    /**
     * Brings a group back, unless one in use has its name now.
     *
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with a translated reason
     */
    public function restore(User $actor, CustomerGroup $group): CustomerGroup
    {
        $this->access->assertCanManageWholeBusiness($actor);

        if (! $group->isArchived()) {
            throw new InvalidArgumentException((string) __('This is in use.'));
        }

        $this->assertNameFree($group->name, $group->id);

        return $this->saving(function () use ($actor, $group): CustomerGroup {
            $group->archived_at = null;
            $group->save();
            $this->audit->recordChange('customer_group.restored', $group, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $group;
        });
    }

    /**
     * How many active customers are in each group, in one query.
     *
     * @return array<string, int>
     */
    public function customerCounts(): array
    {
        $counts = [];

        foreach (Party::query()->whereNull('archived_at')->whereNotNull('customer_group_id')->groupBy('customer_group_id')->selectRaw('customer_group_id AS id, count(*) AS parties')->get() as $row) {
            $counts[(string) $row->getAttribute('id')] = (int) $row->getAttribute('parties');
        }

        return $counts;
    }

    /** Trimmed, with runs of spaces made one. */
    private static function name(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            throw FieldErrors::of('name', (string) __('Give the group a name of up to :max characters.', ['max' => self::NAME_MAX]));
        }

        return $name;
    }

    private function assertNameFree(string $name, ?string $except = null): void
    {
        $taken = CustomerGroup::query()
            ->whereNull('archived_at')
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw FieldErrors::of('name', (string) __('There is already a customer group with that name.'));
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    private function saving(Closure $change): mixed
    {
        try {
            return $this->db->connection()->transaction($change);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23505') {
                throw new InvalidArgumentException((string) __('Someone has just saved one with this name. Reload and check.'));
            }

            throw $e;
        }
    }
}
