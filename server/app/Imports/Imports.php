<?php

declare(strict_types=1);

namespace App\Imports;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\AuditSource;
use App\Audit\RequestContext;
use App\Authorization\PermissionCatalogue;
use App\Jobs\RunImport;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\User;
use App\Support\FieldErrors;
use App\SupportAccess\SupportContext;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Importing items and parties from CSV files (ADR 0033). The only way an
 * import changes.
 *
 *  - upload: the file is read and every line checked, nothing saved but
 *    the import itself: its errors, or the records it would create or
 *    skip. The file is never kept; its name, size and SHA-256 are.
 *  - confirm: only by whoever uploaded it, within EXPIRES_HOURS, once.
 *    A queued job then saves CHUNK records at a time, each through the
 *    service the forms use, and queues itself again until all are done.
 *  - Rights are the kind's permission (items.manage, parties.manage,
 *    stock.adjust, vouchers.post), checked again by the services for every
 *    record. Support access never imports.
 *  - Opening entries (StopsOnFailure) post one voucher per record: a
 *    refusal stops the import there, and Carry on posts that record again.
 *    A check that adds to opening entries already there is confirmed only
 *    with a tick.
 *  - Audited: import.confirmed, then import.completed or import.stopped,
 *    with names and counts, never a line's values. Each record created is
 *    audited by its own service, with the import's ID.
 */
final readonly class Imports
{
    public const EXPIRES_HOURS = 24;

    /** Records saved per job, each in its own savepoint. */
    public const CHUNK = 100;

    /** A party's contact details stay this long after the import finishes. */
    public const CONTACTS_KEPT_DAYS = 7;

    /** Kinds whose lines carry parties' details, cleared after CONTACTS_KEPT_DAYS. */
    public const PERSONAL_KINDS = ['parties', 'opening_balances'];

    /** A running import with no progress for this long can be carried on. */
    public const STALLED_MINUTES = 15;

    public function __construct(
        private ItemImport $items,
        private PartyImport $parties,
        private OpeningStockImport $openingStock,
        private OpeningBalanceImport $openingBalances,
        private PackImport $packs,
        private Gate $gate,
        private PermissionCatalogue $permissions,
        private SupportContext $support,
        private AuditLogger $audit,
        private AuditSource $source,
        private DatabaseManager $db,
        private TenantContext $tenants,
    ) {}

    public function kind(string $kind): ImportKind
    {
        return match ($kind) {
            'items' => $this->items,
            'parties' => $this->parties,
            'opening_stock' => $this->openingStock,
            'opening_balances' => $this->openingBalances,
            'packs' => $this->packs,
            default => throw new LogicException("Unknown import kind [{$kind}]."),
        };
    }

    public function may(User $actor, string $kind): bool
    {
        return ! $this->support->active() && $this->gate->forUser($actor)->allows($this->kind($kind)->permission());
    }

    /**
     * @throws AuthorizationException with a translated reason
     */
    public function assertMay(User $actor, string $kind): void
    {
        if ($this->support->active()) {
            throw new AuthorizationException((string) __('Support access never imports files.'));
        }

        $permission = $this->kind($kind)->permission();

        if (! $this->gate->forUser($actor)->allows($permission)) {
            throw new AuthorizationException((string) __('You need the permission “:permission” to do this.', [
                'permission' => __($this->permissions->tenantPermissions()[$permission] ?? $permission),
            ]));
        }
    }

    /**
     * Reads and checks a file, saving nothing but the import.
     *
     * @throws AuthorizationException|ImportRefused with translated reasons
     */
    public function upload(User $actor, string $kind, string $fileName, string $bytes): Import
    {
        $this->assertMay($actor, $kind);

        if (strlen($bytes) > CsvFile::MAX_BYTES) {
            throw ImportRefused::because((string) __('A file can be up to 1 MB. Split it into smaller files.'));
        }

        $reader = $this->kind($kind);
        $fileName = mb_substr(basename(str_replace('\\', '/', $fileName)), 0, 255);
        $file = CsvFile::read($bytes, $reader->columns(), $reader->required())->named($fileName);
        $preview = $reader->preview($actor, $file);
        $valid = $preview->errors->count() === 0;
        $skipping = array_filter($preview->records, fn (array $record): bool => $record['skip']);

        return $this->db->connection()->transaction(function () use ($actor, $kind, $fileName, $bytes, $file, $preview, $valid, $skipping): Import {
            $import = new Import;
            $import->forceFill([
                'tenant_id' => $this->tenants->id() ?? throw new LogicException('An import belongs to a business.'),
                'kind' => $kind,
                'status' => $valid ? Import::STATUS_READY : Import::STATUS_INVALID,
                'file_name' => $fileName,
                'file_bytes' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
                'locale' => app()->getLocale(),
                'line_count' => count($file->rows),
                'record_count' => $valid ? count($preview->records) : 0,
                'errors' => $valid ? null : $preview->errors->all(),
                'error_count' => $preview->errors->count(),
                'summary' => $valid ? [
                    'create' => count($preview->records) - count($skipping),
                    'skip' => count($skipping),
                    'differ' => count(array_filter($skipping, fn (array $record): bool => $record['differs'] !== [])),
                    'new' => $preview->new,
                    'notes' => $preview->notes,
                    ...($preview->totals === [] ? [] : ['totals' => $preview->totals]),
                ] : null,
                'created_by' => $actor->id,
            ])->save();

            if ($valid) {
                $this->saveRows($import, $preview->records);
            }

            return $import;
        });
    }

    /**
     * Starts saving a checked file, once. A check that adds to opening
     * entries already there needs $acknowledged: the tick.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function confirm(User $actor, Import $import, bool $acknowledged = false): void
    {
        $this->assertMay($actor, $import->kind);

        if ($import->created_by !== $actor->id) {
            throw new AuthorizationException((string) __('Only the person who uploaded this file can confirm it.'));
        }

        if (self::status($import) === Import::STATUS_EXPIRED) {
            throw new InvalidArgumentException((string) __('This check is more than :hours hours old. Upload the file again to check it afresh.', ['hours' => self::EXPIRES_HOURS]));
        }

        $again = self::addsToExisting($import);

        if ($again > 0 && ! $acknowledged) {
            throw FieldErrors::of('acknowledge', (string) __('Tick the box to say you mean to add to the opening entries already there.'));
        }

        $this->db->connection()->transaction(function () use ($actor, $import, $again): void {
            $started = Import::query()
                ->whereKey($import->id)
                ->where('status', Import::STATUS_READY)
                ->update(['status' => Import::STATUS_RUNNING, 'confirmed_at' => now(), 'updated_at' => now()]);

            if ($started !== 1) {
                throw new InvalidArgumentException((string) __('This import has already been confirmed.'));
            }

            $import->refresh();
            $this->audit->record('import.confirmed', $import, null, [
                'kind' => $import->kind,
                'file_name' => $import->file_name,
                'sha256' => $import->sha256,
                'lines' => $import->line_count,
                'records' => $import->record_count,
                ...($again > 0 ? ['adds_to_existing' => $again] : []),
            ], RequestContext::fromRequest(request()), Actor::user($actor->id));

            RunImport::dispatch($import->id, $import->tenant_id)->afterCommit();
        });
    }

    /**
     * Carries on an import that stopped, or that has made no progress for
     * STALLED_MINUTES, from where it got to. What is done stays done.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function carryOn(User $actor, Import $import): void
    {
        $this->assertMay($actor, $import->kind);

        if (! self::canCarryOn($import)) {
            throw new InvalidArgumentException((string) __('This import isn’t stopped.'));
        }

        $this->db->connection()->transaction(function () use ($actor, $import): void {
            $import->forceFill(['status' => Import::STATUS_RUNNING, 'stopped_because' => null])->save();
            $this->audit->recordChange('import.carried_on', $import, RequestContext::fromRequest(request()), Actor::user($actor->id));

            RunImport::dispatch($import->id, $import->tenant_id)->afterCommit();
        });
    }

    /**
     * Saves the next CHUNK records of a running import, in the business it
     * belongs to. Whether there are more.
     */
    public function runChunk(string $importId): bool
    {
        return $this->db->connection()->transaction(function () use ($importId): bool {
            $import = Import::query()->whereKey($importId)->lockForUpdate()->first();

            if ($import === null || $import->status !== Import::STATUS_RUNNING) {
                return false;
            }

            $actor = User::query()->find($import->created_by);
            $reader = $this->kind($import->kind);
            $rows = ImportRow::query()
                ->where('import_id', $import->id)
                ->whereIn('status', [ImportRow::STATUS_PENDING, ImportRow::STATUS_SKIP])
                ->orderBy('position')
                ->limit(self::CHUNK)
                ->get();
            $locale = app()->getLocale();
            app()->setLocale($import->locale);

            try {
                foreach ($rows as $row) {
                    if (! $actor instanceof User) {
                        $this->stop($import, (string) __('The person who confirmed this import can no longer be found.'));

                        return false;
                    }

                    try {
                        $stopped = $this->saveRow($import, $row, $reader, $actor);
                    } catch (AuthorizationException $e) {
                        $stopped = $e->getMessage();
                    }

                    if ($stopped !== null) {
                        $this->stop($import, $stopped);

                        return false;
                    }
                }

                $more = ImportRow::query()
                    ->where('import_id', $import->id)
                    ->whereIn('status', [ImportRow::STATUS_PENDING, ImportRow::STATUS_SKIP])
                    ->exists();

                if (! $more) {
                    $import->status = Import::STATUS_DONE;
                    $import->finished_at = CarbonImmutable::now();
                }

                $import->save();

                if (! $more) {
                    $this->audit->record('import.completed', $import, null, self::counts($import), null, Actor::user($import->created_by));
                }

                return $more;
            } finally {
                app()->setLocale($locale);
            }
        });
    }

    /**
     * Stops an import whose job failed, so it can be carried on.
     */
    public function stopAfterFailure(string $importId): void
    {
        $this->db->connection()->transaction(function () use ($importId): void {
            $import = Import::query()->whereKey($importId)->lockForUpdate()->first();

            if ($import !== null && $import->status === Import::STATUS_RUNNING) {
                $this->stop($import, (string) __('Something went wrong part way through. What is done is saved: carry on to do the rest.'));
            }
        });
    }

    /**
     * In the current business: checks never confirmed in time expire, and
     * a party's contact details go CONTACTS_KEPT_DAYS after the import
     * finishes. A stopped import then can't carry on, and is finished.
     *
     * @return int imports changed
     */
    public function prune(): int
    {
        $changed = 0;
        $now = CarbonImmutable::now();

        foreach (Import::query()->where('status', Import::STATUS_READY)->where('created_at', '<', $now->subHours(self::EXPIRES_HOURS))->get() as $import) {
            $this->db->connection()->transaction(function () use ($import): void {
                ImportRow::query()->where('import_id', $import->id)->update(['data' => null]);
                $import->forceFill(['status' => Import::STATUS_EXPIRED, 'contacts_cleared_at' => now()])->save();
            });
            $changed++;
        }

        $old = Import::query()
            ->whereIn('kind', self::PERSONAL_KINDS)
            ->whereNull('contacts_cleared_at')
            ->whereIn('status', [Import::STATUS_DONE, Import::STATUS_STOPPED])
            ->where('updated_at', '<', $now->subDays(self::CONTACTS_KEPT_DAYS))
            ->get();

        foreach ($old as $import) {
            $this->db->connection()->transaction(function () use ($import): void {
                // A refusal may quote the party too.
                ImportRow::query()->where('import_id', $import->id)->update(['data' => null, 'message' => null]);
                $import->contacts_cleared_at = CarbonImmutable::now();

                if ($import->status === Import::STATUS_STOPPED) {
                    $import->status = Import::STATUS_DONE;
                    $import->finished_at = CarbonImmutable::now();
                }

                $import->save();
            });
            $changed++;
        }

        return $changed;
    }

    /** The status to show: a check not confirmed in time has expired. */
    public static function status(Import $import): string
    {
        $expired = $import->status === Import::STATUS_READY
            && ($import->created_at === null || $import->created_at->lessThanOrEqualTo(CarbonImmutable::now()->subHours(self::EXPIRES_HOURS)));

        return $expired ? Import::STATUS_EXPIRED : $import->status;
    }

    /**
     * The lines of a check that add to opening entries already there: the
     * uploader ticks to confirm them.
     */
    public static function addsToExisting(Import $import): int
    {
        $notes = $import->summary['notes'] ?? null;
        $again = is_array($notes) ? ($notes['again'] ?? 0) : 0;

        return is_int($again) ? $again : 0;
    }

    public static function canCarryOn(Import $import): bool
    {
        return $import->status === Import::STATUS_STOPPED
            || ($import->status === Import::STATUS_RUNNING && $import->updated_at !== null
                && $import->updated_at->lessThan(CarbonImmutable::now()->subMinutes(self::STALLED_MINUTES)));
    }

    /**
     * One record, in its own savepoint: created, skipped as already there,
     * or failed with the service's reason. A refusal of rights stops the
     * whole import (thrown). So does any refusal of an opening entry
     * (StopsOnFailure): the record stays to be saved, and the reason to
     * stop is returned.
     *
     * @throws AuthorizationException
     */
    private function saveRow(Import $import, ImportRow $row, ImportKind $reader, User $actor): ?string
    {
        if ($row->status === ImportRow::STATUS_SKIP) {
            $row->status = ImportRow::STATUS_SKIPPED;
            $import->skipped_count++;
            $row->save();

            return null;
        }

        try {
            if ($row->data === null) {
                throw new InvalidArgumentException((string) __('This line’s details were cleared before it was saved.'));
            }

            $data = $row->data;
            [$outcome, $id] = $this->source->during(['import_id' => $import->id], fn (): array => $reader->save($actor, $data));
            $row->status = $outcome === 'created' ? ImportRow::STATUS_CREATED : ImportRow::STATUS_SKIPPED;
            $row->record_id = $outcome === 'created' ? $id : null;
            $row->existing_id = $outcome === 'created' ? null : $id;
            $row->message = null;
            $outcome === 'created' ? $import->created_count++ : $import->skipped_count++;
        } catch (InvalidArgumentException $e) {
            $reason = mb_substr($e instanceof FieldErrors ? implode(' ', array_unique(array_values($e->errors))) : $e->getMessage(), 0, 500);

            if ($reader instanceof StopsOnFailure) {
                $row->message = $reason;
                $row->save();

                return (string) __('Lines :first to :last weren’t posted, and nothing of them was saved: :reason Put this right, then carry on.', [
                    'first' => $row->first_line,
                    'last' => $row->last_line,
                    'reason' => $reason,
                ]);
            }

            $row->status = ImportRow::STATUS_FAILED;
            $row->message = $reason;
            $import->failed_count++;
        }

        $row->save();

        return null;
    }

    private function stop(Import $import, string $reason): void
    {
        $import->forceFill(['status' => Import::STATUS_STOPPED, 'stopped_because' => mb_substr($reason, 0, 500)])->save();
        $this->audit->record('import.stopped', $import, null, self::counts($import), null, Actor::user($import->created_by));
    }

    /**
     * @param  list<array{first_line: int, last_line: int, skip: bool, existing_id: string|null, differs: list<string>, data: array<string, mixed>}>  $records
     */
    private function saveRows(Import $import, array $records): void
    {
        $now = CarbonImmutable::now();
        $rows = [];

        foreach ($records as $position => $record) {
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'tenant_id' => $import->tenant_id,
                'import_id' => $import->id,
                'position' => $position,
                'first_line' => $record['first_line'],
                'last_line' => $record['last_line'],
                'status' => $record['skip'] ? ImportRow::STATUS_SKIP : ImportRow::STATUS_PENDING,
                'data' => json_encode($record['data'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'existing_id' => $record['existing_id'],
                'differs' => $record['differs'] === [] ? null : json_encode($record['differs'], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $this->db->connection()->table('import_rows')->insert($chunk);
        }
    }

    /** @return array{kind: string, created: int, skipped: int, failed: int} */
    private static function counts(Import $import): array
    {
        return [
            'kind' => $import->kind,
            'created' => $import->created_count,
            'skipped' => $import->skipped_count,
            'failed' => $import->failed_count,
        ];
    }
}
