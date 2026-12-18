<?php

declare(strict_types=1);

namespace App\Stock;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\Branch;
use App\Models\Godown;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Every branch has a main godown (ADR 0032 §4), code MAIN: made with the
 * branch, and by prepareAll() for branches made before the stock ledger.
 * Idempotent; permissions:sync runs prepareAll() (through CompanyBooks) on
 * every deploy. Each one made is audited. Several godowns, and transfers
 * between them, come in Phase 3.
 */
final readonly class Godowns
{
    public function __construct(
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * The branch's main godown, made now (with its audit entry, in one
     * transaction) if it has none. Made at the same moment elsewhere, the
     * unique (branch, code) index keeps one, and that one is returned.
     */
    public function main(Branch $branch, Actor $actor): Godown
    {
        $existing = Godown::query()->where('branch_id', $branch->id)->where('code', Godown::MAIN)->first();

        if ($existing instanceof Godown) {
            return $existing;
        }

        try {
            return $this->db->connection()->transaction(function () use ($branch, $actor): Godown {
                $godown = new Godown(['branch_id' => $branch->id, 'name' => Godown::MAIN_NAME, 'code' => Godown::MAIN]);
                $godown->save();

                $this->audit->record('godown.created', $godown, null, [
                    'branch_id' => $branch->id,
                    'name' => Godown::MAIN_NAME,
                    'code' => Godown::MAIN,
                ], RequestContext::fromRequest(request()), $actor);

                return $godown;
            });
        } catch (UniqueConstraintViolationException) {
            return Godown::query()->where('branch_id', $branch->id)->where('code', Godown::MAIN)->firstOrFail();
        }
    }

    /**
     * A main godown for every branch in use in the current tenant that
     * lacks one: one query when none does.
     *
     * @return int godowns made
     */
    public function prepareAll(): int
    {
        $branches = Branch::query()
            ->whereNull('archived_at')
            ->whereDoesntHave('godowns', fn ($query) => $query->where('code', Godown::MAIN))
            ->orderBy('id')
            ->get();

        foreach ($branches as $branch) {
            $this->main($branch, Actor::system());
        }

        return $branches->count();
    }
}
