<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Audit\AuditChain;
use App\Audit\ChainVerification;
use App\Audit\PlatformAuditLogger;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Checks every audit chain (ADR 0015). Exits 1 if any chain is broken.
 *
 * A hash chain alone can't reveal entries removed from its end. With
 * --anchor (run daily by the scheduler), each intact tenant chain's latest
 * seq and hash are recorded in the platform chain, and later runs check
 * that the tenant chain still reaches that anchor with the same hash.
 */
final class AuditVerifyCommand extends Command
{
    /** @var string */
    protected $signature = 'audit:verify
        {--tenant=* : Only check these tenant IDs}
        {--anchor : Record each intact tenant chain\'s head in the platform chain}';

    /** @var string */
    protected $description = 'Verify the audit hash chains (platform and every tenant)';

    public function handle(TenantContext $tenants, PlatformAuditLogger $platformAudit, DatabaseManager $db): int
    {
        $connection = $db->connection();
        $rows = [];
        $broken = 0;

        $platform = AuditChain::platform()->verify($connection);
        $rows[] = ['platform', $platform->entries, $this->describe($platform)];
        $broken += $platform->intact ? 0 : 1;

        $query = Tenant::query()->orderBy('created_at')->orderBy('id');
        /** @var list<string> $only */
        $only = array_values(array_filter((array) $this->option('tenant'), 'is_string'));
        if ($only !== []) {
            $query->whereIn('id', $only);
        }

        foreach ($query->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            [$result, $anchorProblem] = $tenants->run($tenant, function () use ($connection, $tenant): array {
                $result = AuditChain::forTenant($tenant->id)->verify($connection);

                return [$result, $result->intact ? $this->anchorProblem($connection, $tenant->id) : null];
            });

            $ok = $result->intact && $anchorProblem === null;
            $rows[] = [$tenant->id, $result->entries, $anchorProblem ?? $this->describe($result)];
            $broken += $ok ? 0 : 1;

            if ($ok && $this->option('anchor') === true && $result->entries > 0) {
                $platformAudit->record('audit.anchored', Actor::system(), 'tenant', $tenant->id, null, [
                    'seq' => $result->entries,
                    'hash' => $result->lastHash,
                ]);
            }
        }

        $this->table(['Chain', 'Entries', 'Result'], $rows);

        if ($broken > 0) {
            $this->components->error("{$broken} audit chain(s) failed verification.");

            return self::FAILURE;
        }

        $this->components->info('All audit chains are intact.');

        return self::SUCCESS;
    }

    private function describe(ChainVerification $result): string
    {
        return $result->intact
            ? 'intact'
            : "BROKEN at seq {$result->brokenAtSeq}: {$result->problem}";
    }

    /**
     * Compares a tenant chain with its latest anchor in the platform chain.
     * Must run inside the tenant's context.
     */
    private function anchorProblem(ConnectionInterface $db, string $tenantId): ?string
    {
        $anchorRow = $db->selectOne(<<<'SQL'
            SELECT new_values->>'seq' AS anchored_seq, new_values->>'hash' AS anchored_hash
            FROM public.platform_audit_log
            WHERE action = 'audit.anchored' AND subject_type = 'tenant' AND subject_id = ?
            ORDER BY seq DESC
            LIMIT 1
            SQL, [$tenantId]);

        if (! is_object($anchorRow)) {
            return null;
        }

        $anchor = (array) $anchorRow;
        $anchoredSeq = (int) ($anchor['anchored_seq'] ?? 0);
        $anchoredHash = (string) ($anchor['anchored_hash'] ?? '');

        $currentRow = $db->selectOne(
            'SELECT hash FROM public.audit_log WHERE tenant_id = ? AND seq = ?',
            [$tenantId, $anchoredSeq],
        );

        if (! is_object($currentRow)) {
            return "BROKEN: entries up to anchored seq {$anchoredSeq} are gone";
        }

        if (! hash_equals($anchoredHash, (string) ((array) $currentRow)['hash'])) {
            return "BROKEN: entry {$anchoredSeq} no longer matches its anchor";
        }

        return null;
    }
}
