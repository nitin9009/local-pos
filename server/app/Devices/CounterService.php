<?php

declare(strict_types=1);

namespace App\Devices;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\Branch;
use App\Models\Counter;
use App\Models\Device;
use App\Models\User;
use App\Settings\SeriesCheck;
use App\Settings\SeriesFormat;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Adds, renames and archives counters (ADR 0022). Every change needs
 * devices.manage at the counter's branch and is audited. Counters are
 * never deleted.
 */
final readonly class CounterService
{
    public function __construct(
        private DeviceAuthorization $authorization,
        private AuditLogger $audit,
        private DatabaseManager $db,
        private SeriesCheck $series,
    ) {}

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function create(User $actor, Branch $branch, string $name, ?string $code = null, string $kind = Counter::KIND_DEVICE): Counter
    {
        $this->authorization->assertCanManage($actor, $branch);
        $name = $this->validName($name);

        if (! in_array($kind, Counter::KINDS, true)) {
            throw new InvalidArgumentException((string) __('Choose a PC with the counter app or a web counter.'));
        }

        if ($branch->archived_at !== null) {
            throw new InvalidArgumentException((string) __('This branch is archived.'));
        }

        $this->assertNameFree($branch->id, $name);
        $code = $code === null || trim($code) === '' ? $this->nextCode($branch) : $this->validCode($code);
        $this->assertCodeFree($branch->id, $code);

        return $this->db->connection()->transaction(function () use ($actor, $branch, $name, $code, $kind): Counter {
            $counter = new Counter(['branch_id' => $branch->id, 'name' => $name, 'code' => $code, 'kind' => $kind]);
            $counter->save();

            $this->assertSeriesStillFit($branch);
            $this->audit->record('counter.created', $counter, null, ['branch_id' => $branch->id, 'name' => $name, 'code' => $code, 'kind' => $kind], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $counter;
        });
    }

    /**
     * A counter's code appears in its invoice numbers (ADR 0025): changing
     * it is refused if any format of the company would then break.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function changeCode(User $actor, Counter $counter, string $code): Counter
    {
        $this->authorization->assertCanManage($actor, $counter->branch);
        $this->assertInUse($counter);
        $code = $this->validCode($code);

        if ($code === $counter->code) {
            return $counter;
        }

        $this->assertCodeFree($counter->branch_id, $code, $counter->id);

        return $this->db->connection()->transaction(function () use ($actor, $counter, $code): Counter {
            $counter->code = $code;
            $counter->save();

            $this->assertSeriesStillFit($counter->branch);
            $this->audit->recordChange('counter.code_changed', $counter, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $counter;
        });
    }

    /**
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function rename(User $actor, Counter $counter, string $name): Counter
    {
        $this->authorization->assertCanManage($actor, $counter->branch);
        $name = $this->validName($name);
        $this->assertInUse($counter);

        if ($name === $counter->name) {
            return $counter;
        }

        $this->assertNameFree($counter->branch_id, $name, $counter->id);

        return $this->db->connection()->transaction(function () use ($actor, $counter, $name): Counter {
            $counter->name = $name;
            $counter->save();

            $this->audit->recordChange('counter.renamed', $counter, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $counter;
        });
    }

    /**
     * A counter with devices still signed up or waiting can't be archived:
     * revoke or reject them first, so nothing keeps working on a counter
     * nobody sees any more.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archive(User $actor, Counter $counter): Counter
    {
        $this->authorization->assertCanManage($actor, $counter->branch);
        $this->assertInUse($counter);

        $inUse = Device::query()
            ->where('counter_id', $counter->id)
            ->whereIn('status', [Device::STATUS_ACTIVE, Device::STATUS_PENDING])
            ->exists();

        if ($inUse) {
            throw new InvalidArgumentException((string) __('Revoke or reject this counter’s devices first.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $counter): Counter {
            $counter->archived_at = now();
            $counter->save();

            $this->audit->recordChange('counter.archived', $counter, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $counter;
        });
    }

    private function validCode(string $code): string
    {
        $code = strtoupper(trim($code));

        if (preg_match('/^[A-Z0-9]{1,'.SeriesFormat::MAX_COUNTER_CODE.'}$/', $code) !== 1) {
            throw new InvalidArgumentException((string) __('A counter code is 1 to 5 letters or digits.'));
        }

        return $code;
    }

    /**
     * C1, C2, …: the first free one across the whole company, so the
     * default format, which has no {BR}, never gives two branches the same
     * invoice numbers.
     */
    private function nextCode(Branch $branch): string
    {
        $taken = Counter::query()
            ->whereIn('branch_id', Branch::query()->where('company_id', $branch->company_id)->select('id'))
            ->whereNull('archived_at')
            ->pluck('code')
            ->all();

        for ($n = 1; ; $n++) {
            if (! in_array('C'.$n, $taken, true)) {
                return 'C'.$n;
            }
        }
    }

    private function assertCodeFree(string $branchId, string $code, ?string $except = null): void
    {
        $taken = Counter::query()
            ->where('branch_id', $branchId)
            ->whereNull('archived_at')
            ->where('code', $code)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw new InvalidArgumentException((string) __('This branch already has a counter with that code.'));
        }
    }

    /** Rolls the transaction back if the company's invoice formats no longer work. */
    private function assertSeriesStillFit(Branch $branch): void
    {
        $problem = $this->series->problem($branch->company()->firstOrFail());

        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
    }

    private function validName(string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException((string) __('Give the counter a name of up to 100 characters.'));
        }

        return $name;
    }

    private function assertInUse(Counter $counter): void
    {
        if ($counter->isArchived()) {
            throw new InvalidArgumentException((string) __('This counter is archived.'));
        }
    }

    private function assertNameFree(string $branchId, string $name, ?string $except = null): void
    {
        $taken = Counter::query()
            ->where('branch_id', $branchId)
            ->whereNull('archived_at')
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw new InvalidArgumentException((string) __('This branch already has a counter with that name.'));
        }
    }
}
