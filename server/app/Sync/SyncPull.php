<?php

declare(strict_types=1);

namespace App\Sync;

use App\Counter\CounterSessions;
use App\Devices\KeyEscrows;
use App\Models\Account;
use App\Models\Counter;
use App\Models\Device;
use App\Models\Tenant;
use App\Settings\Settings;
use App\Settings\SettingsCatalogue;
use App\Shifts\PettyExpenseAccounts;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use LogicException;
use stdClass;

/**
 * One page of a counter's pull (ADR 0038).
 *
 * A pull begins with the cashiers who may sign in at the counter, in full
 * (anyone missing, or with a changed pin_version, is revoked there), each
 * with the counter permissions and limits they hold there (A7-0), and
 * the counter's settings, in full, and the shop it bills as (CounterShop:
 * its company's printed details, GSTIN and state, the branch and counter
 * codes, the HSN and e-invoicing terms, and its annual returns' dates for
 * the credit note cutoff), and where its own numbering
 * stands (CounterSeries). For A8 (ADR 0038 amendment of 31 Dec 2026),
 * each cashier's pay-out rights there, what each customer with a credit
 * limit owes at the company (CounterCredit), and the petty expense
 * accounts the drawer may pay. Then the rows of SyncTables, table by table, in
 * sync_seq order, up to sync.page_size rows a page.
 *
 * After a finished pull, the next sends rows with a higher sync_seq than
 * it sent, plus rows whose transaction wasn't finished in the snapshot it
 * began with: the overlap window, sized by the database, so a late commit
 * is never missed and a long transaction elsewhere costs nothing.
 *
 * Queries per page are fixed: the snapshot, the cashiers, settings, shop
 * (its annual returns included), series, escrow, credit balances and
 * expense accounts on a pull's first page, and at most one per table.
 */
final class SyncPull
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly SyncCursors $cursors,
        private readonly SyncClock $clock,
        private readonly CounterSessions $sessions,
        private readonly Settings $settings,
        private readonly SettingsCatalogue $catalogue,
        private readonly Repository $config,
        private readonly KeyEscrows $escrows,
        private readonly CounterShop $shop,
        private readonly CounterSeries $series,
        private readonly CounterCredit $credit,
        private readonly PettyExpenseAccounts $expenseAccounts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function page(Device $device, Tenant $tenant, ?string $cursor): array
    {
        $epoch = $tenant->syncEpoch();
        $position = $cursor === null || $cursor === ''
            ? SyncPosition::start($device->id, $tenant->id, $epoch)
            : $this->cursors->open($cursor);

        if ($position === null
            || $position->deviceId !== $device->id
            || $position->tenantId !== $tenant->id
            || $position->epoch !== $epoch) {
            return ['full_resync' => true];
        }

        $page = [];

        if ($position->isBetweenPulls()) {
            $position = $position->begin($this->clock->snapshot());
            $page['cashiers'] = $this->sessions->cashiersFor($device, withRights: true);
            $counter = $this->counterOf($device);
            $page['settings'] = $this->settingsFor($counter);
            $page['shop'] = $this->shop->of($counter);
            $page['series'] = $this->series->of($counter);
            // The escrow key to wrap the database key to, and which of the
            // device's keys the server holds for it (ADR 0047 §7).
            $page['escrow'] = $this->escrows->forPull($device);
            // For A8: credit limits (A8-2) and petty expenses (A8-3b).
            $page['credit'] = $this->credit->of($counter);
            $page['expense_accounts'] = $this->expenseAccountsOf($counter);
        }

        [$changes, $position, $more] = $this->walk($position);

        $page['changes'] = $changes === [] ? new stdClass : $changes;
        $page['has_more'] = $more;
        $page['cursor'] = $this->cursors->seal($more ? $position : $position->finish());

        return $page;
    }

    /**
     * @return array{0: array<string, list<array<string, mixed>>>, 1: SyncPosition, 2: bool}
     */
    private function walk(SyncPosition $position): array
    {
        $names = array_keys(SyncTables::PAYLOAD);
        $budget = max(1, (int) $this->config->get('sync.page_size', 500));
        $changes = [];
        $max = $position->max;

        for ($table = $position->table; $table < count($names); $table++) {
            $name = $names[$table];
            $rows = $this->rows($name, $position, $table === $position->table ? $position->after : 0, $budget + 1);
            $full = count($rows) > $budget;
            $rows = array_slice($rows, 0, $budget);
            $after = 0;

            if ($rows !== []) {
                $after = (int) $rows[array_key_last($rows)]['sync_seq'];
                $max = max($max, $after);
                $changes[$name] = array_map(fn (array $row): array => $this->shape($name, $row), $rows);
            }

            $budget -= count($rows);

            if ($full) {
                return [$changes, $position->at($table, $after, $max), true];
            }

            if ($budget === 0) {
                return [$changes, $position->at($table + 1, 0, $max), $table + 1 < count($names)];
            }
        }

        return [$changes, $position->at(count($names), 0, $max), false];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $name, SyncPosition $position, int $after, int $limit): array
    {
        ['table' => $table, 'columns' => $columns] = SyncTables::PAYLOAD[$name];
        $select = implode(', ', array_map(fn (string $column): string => "t.{$column}", ['id', 'sync_seq', ...array_keys($columns)]));
        $sql = "SELECT {$select} FROM public.{$table} t WHERE t.tenant_id = ? AND t.sync_seq > ?";
        $bindings = [$position->tenantId, $after];

        if (! $position->isFull()) {
            $snapshot = (string) $position->baseSnapshot;
            $sql .= ' AND (t.sync_seq > ? OR (t.sync_xid >= ? AND NOT pg_catalog.txid_visible_in_snapshot(t.sync_xid, ?::txid_snapshot)))';
            array_push($bindings, $position->baseSeq, SyncPosition::xmin($snapshot), $snapshot);
        }

        $sql .= ' ORDER BY t.sync_seq LIMIT ?';
        $bindings[] = $limit;

        return array_values(array_map(fn (mixed $row): array => (array) $row, $this->db->connection()->select($sql, $bindings)));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function shape(string $name, array $row): array
    {
        if ($name === 'customers' && ! (bool) $row['is_customer']) {
            return ['id' => (string) $row['id'], 'is_customer' => false];
        }

        if ($name === 'customers') {
            $row = SyncTables::withheldForUnregistered($row);
        }

        $shaped = ['id' => (string) $row['id']];

        foreach (SyncTables::PAYLOAD[$name]['columns'] as $column => $type) {
            $value = $row[$column];
            $shaped[$column] = $value === null ? null : match ($type) {
                'i' => (int) $value,
                'b' => (bool) $value,
                'j' => json_decode((string) $value, true, 16, JSON_THROW_ON_ERROR),
                't' => CarbonImmutable::parse((string) $value)->utc()->format('Y-m-d\TH:i:s\Z'),
                default => (string) $value,
            };
        }

        return $shaped;
    }

    /**
     * Every setting marked for the counter, as it applies there.
     *
     * @return array<string, mixed>
     */
    private function settingsFor(Counter $counter): array
    {
        $values = [];

        foreach ($this->catalogue->all() as $key => $definition) {
            if (($definition['counter'] ?? false) && ! ($definition['retired'] ?? false)) {
                $values[$key] = $this->settings->get($key, $counter);
            }
        }

        return $values;
    }

    /**
     * The petty expense accounts the drawer may pay at the counter's
     * company, in the order chosen: a built-in one by its system key too,
     * so the app shows its name in the cashier's language.
     *
     * @return list<array{id: string, system_key: string|null, name: string}>
     */
    private function expenseAccountsOf(Counter $counter): array
    {
        $company = $counter->branch->company ?? throw new LogicException('A branch belongs to a company.');

        return array_values($this->expenseAccounts->chosen($company)->map(fn (Account $account): array => [
            'id' => $account->id,
            'system_key' => $account->system_key,
            'name' => $account->shownName(),
        ])->all());
    }

    private function counterOf(Device $device): Counter
    {
        $device->loadMissing('counter.branch.company');

        return $device->counter ?? throw new LogicException('Only a counter device pulls.');
    }
}
