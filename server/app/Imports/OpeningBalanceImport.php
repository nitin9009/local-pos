<?php

declare(strict_types=1);

namespace App\Imports;

use App\Accounting\AccountingAccess;
use App\Accounting\DraftLine;
use App\Accounting\PostingService;
use App\Accounting\VoucherDraft;
use App\Authorization\PermissionCatalogue;
use App\Models\Account;
use App\Models\Company;
use App\Models\Party;
use App\Models\User;
use App\Models\VoucherLine;
use App\Parties\Phone;
use App\Settings\Gstin;
use App\Support\FieldErrors;
use App\Support\Rupees;
use InvalidArgumentException;

/**
 * Customers' and suppliers' opening balances from a CSV file (ADR 0033,
 * amendment of 20 Dec 2026), posted through PostingService as opening
 * balances, as the page posts them: dated the day the books begin, each
 * line on Customers or Suppliers with its party, and the difference on
 * Difference in opening balances.
 *
 *  - Each line names a company (by GSTIN or name; none, with one company),
 *    a party by its GSTIN, else its name and phone, else its exact name,
 *    an amount in rupees, and Dr or Cr. Parties must be there already; a
 *    name two parties share, with no phone to tell them apart, is a
 *    problem, never a guess.
 *  - The account: Customers for a customer, Suppliers for a supplier. A
 *    party that is both goes on Customers when Dr (they owe you) and on
 *    Suppliers when Cr (you owe them).
 *  - vouchers.post at the company, whose first day must be open. One
 *    voucher per company, of up to 500 lines, in parts beyond that
 *    (StopsOnFailure).
 *  - A party with an opening balance already in that company: importing
 *    adds another. The check counts them, and confirming needs a tick.
 *  - Party names are personal for parties without a GSTIN: refusals name
 *    no party, and the lines' details are cleared with a parties file's.
 *
 * @phpstan-type Line array{line: int, party_id: string, side: 'dr'|'cr', paise: int, party: string, gstin: string|null, account: 'customers'|'suppliers', again: bool}
 */
final readonly class OpeningBalanceImport implements StopsOnFailure
{
    public const PERMISSION = 'vouchers.post';

    public function __construct(
        private PostingService $posting,
        private OpeningEntries $entries,
        private AccountingAccess $access,
        private PermissionCatalogue $permissions,
    ) {}

    public function permission(): string
    {
        return self::PERMISSION;
    }

    public function columns(): array
    {
        return ['company', 'gstin', 'name', 'phone', 'amount', 'dr_cr'];
    }

    public function required(): array
    {
        return ['amount', 'dr_cr'];
    }

    public function preview(User $actor, CsvFile $file): Preview
    {
        $errors = new LineErrors;
        $companies = array_values(Company::query()->whereNull('archived_at')->orderBy('name')->orderBy('id')->get()->all());
        $books = $this->entries->books($companies);
        $lookups = $this->lookups($file);
        $refused = [];
        $seen = [];
        /** @var array<string, list<Line>> $byCompany */
        $byCompany = [];
        $byId = [];

        foreach ($companies as $company) {
            $byId[$company->id] = $company;
        }

        foreach ($file->rows as $row) {
            $n = $row['line'];
            $cells = $row['cells'];
            $company = $this->company($cells['company'] ?? '', $companies, $n, $errors);

            if ($company !== null && ! array_key_exists($company->id, $refused)) {
                $refused[$company->id] = $this->companyRefused($actor, $company, $books, $n, $errors);
            }

            $line = $this->line($n, $cells, $lookups, $errors);

            if ($company === null || $line === null || $refused[$company->id]) {
                continue;
            }

            $key = $company->id.'|'.$line['party_id'];

            if (isset($seen[$key])) {
                $errors->add($n, ($cells['gstin'] ?? '') !== '' ? 'gstin' : 'name', (string) __('Line :line is the same party in the same company. Put its balance on one line.', ['line' => $seen[$key]]));

                continue;
            }

            $seen[$key] = $n;
            $byCompany[$company->id][] = $line;
        }

        $byCompany = $this->markAgain($byCompany);
        $records = [];
        $totals = [];
        $again = 0;

        foreach ($byCompany as $companyId => $lines) {
            $company = $byId[$companyId];
            $debit = 0;
            $credit = 0;
            $companyAgain = 0;

            foreach ($lines as $line) {
                if ($line['side'] === 'dr') {
                    $debit += $line['paise'];
                } else {
                    $credit += $line['paise'];
                }

                $companyAgain += $line['again'] ? 1 : 0;
            }

            foreach (OpeningEntries::parts($lines, $file->name) as $part) {
                $records[] = [
                    'first_line' => $part['first_line'],
                    'last_line' => $part['last_line'],
                    'skip' => false,
                    'existing_id' => null,
                    'differs' => [],
                    'data' => [
                        'company_id' => $company->id,
                        'company' => $company->name,
                        'entry_id' => $part['entry_id'],
                        'narration' => $part['narration'],
                        'part' => $part['part'],
                        'parts' => $part['parts'],
                        'debit_paise' => array_sum(array_map(fn (array $line): int => $line['side'] === 'dr' ? $line['paise'] : 0, $part['lines'])),
                        'credit_paise' => array_sum(array_map(fn (array $line): int => $line['side'] === 'cr' ? $line['paise'] : 0, $part['lines'])),
                        'lines' => $part['lines'],
                    ],
                ];
            }

            $totals[] = [
                'company' => $company->name,
                'lines' => count($lines),
                'again' => $companyAgain,
                'debit_paise' => $debit,
                'credit_paise' => $credit,
            ];
            $again += $companyAgain;
        }

        usort($records, fn (array $a, array $b): int => $a['first_line'] <=> $b['first_line']);

        return new Preview($records, $errors, notes: array_filter(['again' => $again]), totals: $totals);
    }

    public function save(User $actor, array $data): array
    {
        $company = Company::query()->find(self::text($data['company_id'] ?? null))
            ?? throw new InvalidArgumentException((string) __('This company can no longer be found.'));
        $lines = is_array($data['lines'] ?? null) ? array_values($data['lines']) : [];
        $partyIds = array_values(array_filter(array_map(fn (mixed $line): string => is_array($line) ? self::text($line['party_id'] ?? null) : '', $lines)));
        // The party's flags now decide the account, as on the page.
        $parties = $partyIds === [] ? [] : Party::query()->whereIn('id', $partyIds)->get(['id', 'tenant_id', 'is_customer', 'is_supplier'])->keyBy('id')->all();
        $accounts = Account::query()->where('company_id', $company->id)->whereIn('system_key', ['customers', 'suppliers'])->pluck('id', 'system_key')->all();
        $draft = [];

        foreach ($lines as $line) {
            $line = is_array($line) ? $line : [];
            $partyId = self::text($line['party_id'] ?? null);
            $party = $parties[$partyId] ?? null;
            $side = ($line['side'] ?? null) === 'cr' ? 'cr' : 'dr';
            $paise = is_int($line['paise'] ?? null) ? $line['paise'] : 0;
            $account = $party === null ? 'customers' : self::account($side, $party->is_customer, $party->is_supplier);
            $draft[] = new DraftLine((string) ($accounts[$account] ?? ''), $side === 'dr' ? $paise : 0, $side === 'cr' ? $paise : 0, $partyId);
        }

        $narration = self::text($data['narration'] ?? null);

        try {
            $voucher = $this->posting->post($actor, $company, new VoucherDraft(
                kind: 'opening',
                sourceType: 'opening_entry',
                sourceId: self::text($data['entry_id'] ?? null),
                documentDate: '',
                lines: $draft,
                narration: $narration === '' ? null : $narration,
            ));
        } catch (FieldErrors $e) {
            throw new InvalidArgumentException(OpeningEntries::onLines($e, $lines));
        }

        return ['created', $voucher->id];
    }

    /**
     * The account a party's balance goes on.
     *
     * @param  'dr'|'cr'  $side
     * @return 'customers'|'suppliers'
     */
    public static function account(string $side, bool $customer, bool $supplier): string
    {
        if ($customer && $supplier) {
            return $side === 'dr' ? 'customers' : 'suppliers';
        }

        return $supplier ? 'suppliers' : 'customers';
    }

    /**
     * @param  list<Company>  $companies
     */
    private function company(string $typed, array $companies, int $n, LineErrors $errors): ?Company
    {
        $typed = ItemImport::cleanName($typed);

        if ($typed === '') {
            if (count($companies) === 1) {
                return $companies[0];
            }

            $errors->add($n, 'company', $companies === []
                ? (string) __('This business has no company in use.')
                : (string) __('Write the company’s GSTIN or name: this business has more than one company.'));

            return null;
        }

        foreach ($companies as $company) {
            if (($company->gstin !== null && strtoupper($typed) === $company->gstin) || mb_strtolower($typed) === mb_strtolower($company->name)) {
                return $company;
            }
        }

        $errors->add($n, 'company', (string) __('No company in use has the GSTIN or name “:company”.', ['company' => $typed]));

        return null;
    }

    /**
     * Whether a company can't take opening balances from this user now;
     * said once, on its first line.
     *
     * @param  array<string, array{begin: string|null, locked: bool}>  $books
     */
    private function companyRefused(User $actor, Company $company, array $books, int $n, LineErrors $errors): bool
    {
        if (! $this->access->can($actor, self::PERMISSION, $company)) {
            $errors->add($n, 'company', (string) __('You need the permission “:permission” at :company.', [
                'permission' => __($this->permissions->tenantPermissions()[self::PERMISSION] ?? self::PERMISSION),
                'company' => $company->name,
            ]));

            return true;
        }

        $book = $books[$company->id] ?? ['begin' => null, 'locked' => false];
        $refusal = OpeningEntries::bookRefusal($book, $company->name);

        if ($refusal !== null) {
            $errors->add($n, 'company', $refusal, $book['locked'] ? 'financial_years' : null);

            return true;
        }

        return false;
    }

    /**
     * One line, read and checked on its own; null when it has problems.
     *
     * @param  array<string, string>  $cells
     * @param  array{by_gstin: array<string, list<Party>>, by_name: array<string, list<Party>>}  $lookups
     * @return Line|null
     */
    private function line(int $n, array $cells, array $lookups, LineErrors $errors): ?array
    {
        $before = $errors->count();
        $add = function (string $column, string $message) use ($errors, $n): void {
            $errors->add($n, $column, $message);
        };
        $party = $this->party($cells, $lookups, $add);
        $paise = null;
        $amount = trim($cells['amount'] ?? '');

        if ($amount !== '') {
            $paise = Rupees::toPaise($amount);
        }

        if ($paise === null || $paise <= 0) {
            $add('amount', (string) __('Enter an amount in rupees above zero, such as 1,250.50. Say whether it is Dr or Cr in the dr_cr column.'));
        } elseif ($paise > PostingService::MAX_PAISE) {
            $add('amount', (string) __('That amount is more than one voucher can hold.'));
        }

        $side = match (mb_strtolower(trim($cells['dr_cr'] ?? ''))) {
            'dr', 'debit' => 'dr',
            'cr', 'credit' => 'cr',
            default => null,
        };

        if ($side === null) {
            $add('dr_cr', (string) __('Write Dr (they owe you) or Cr (you owe them).'));
        }

        if ($party === null || $side === null || $paise === null || $errors->count() > $before) {
            return null;
        }

        return [
            'line' => $n,
            'party_id' => $party->id,
            'side' => $side,
            'paise' => $paise,
            'party' => $party->name,
            'gstin' => $party->gstin,
            'account' => self::account($side, $party->is_customer, $party->is_supplier),
            'again' => false,
        ];
    }

    /**
     * The party a line names: by GSTIN, else name and phone, else exact
     * name. Never a guess between two.
     *
     * @param  array<string, string>  $cells
     * @param  array{by_gstin: array<string, list<Party>>, by_name: array<string, list<Party>>}  $lookups
     * @param  \Closure(string, string): void  $add
     */
    private function party(array $cells, array $lookups, \Closure $add): ?Party
    {
        $gstin = strtoupper(trim($cells['gstin'] ?? ''));
        $name = ItemImport::cleanName($cells['name'] ?? '');
        $phoneText = $cells['phone'] ?? '';

        if ($gstin !== '') {
            $refusal = Gstin::formatRefusal($gstin);

            if ($refusal !== null) {
                $add('gstin', $refusal);

                return null;
            }

            return self::one($lookups['by_gstin'][$gstin] ?? [], 'gstin', $add, (string) __('No customer or supplier has this GSTIN. Import customers and suppliers first.'));
        }

        if ($name === '') {
            $add('name', (string) __('Say which party: write its GSTIN, or its name (and phone, if two parties share the name).'));

            return null;
        }

        $named = $lookups['by_name'][$name] ?? [];

        if ($phoneText !== '') {
            if (CsvFile::isScientific($phoneText)) {
                $add('phone', ItemImport::scientific());

                return null;
            }

            $phone = Phone::normalise($phoneText);

            if ($phone === null) {
                $add('phone', (string) __('Enter a 10-digit Indian phone number, such as 98123 45621.'));

                return null;
            }

            return self::one(array_values(array_filter($named, fn (Party $party): bool => $party->phone === $phone)), 'phone', $add, (string) __('No customer or supplier of this name has this phone number. Import customers and suppliers first, or check the phone.'));
        }

        return self::one($named, 'name', $add, (string) __('No customer or supplier has this name. Import customers and suppliers first, or check the spelling.'));
    }

    /**
     * The one party in use among $found, preferring those in use; refused
     * when there are none, or more than one.
     *
     * @param  list<Party>  $found
     * @param  \Closure(string, string): void  $add
     */
    private static function one(array $found, string $column, \Closure $add, string $none): ?Party
    {
        $active = array_values(array_filter($found, fn (Party $party): bool => $party->archived_at === null));

        if (count($active) === 1) {
            return $active[0];
        }

        $add($column, match (true) {
            count($active) > 1 => $column === 'gstin'
                ? (string) __('More than one customer or supplier has this GSTIN. Archive the one not in use.')
                : (string) __('More than one customer or supplier has this name. Add their phone or GSTIN to say which.'),
            $found !== [] => (string) __('This party is archived. Restore it first, or leave this line out.'),
            default => $none,
        });

        return null;
    }

    /**
     * Marks the lines for a party with an opening balance already in that
     * company (not reversed): importing adds another. One query.
     *
     * @param  array<string, list<Line>>  $byCompany
     * @return array<string, list<Line>>
     */
    private function markAgain(array $byCompany): array
    {
        $partyIds = [];

        foreach ($byCompany as $lines) {
            foreach ($lines as $line) {
                $partyIds[$line['party_id']] = true;
            }
        }

        if ($partyIds === []) {
            return $byCompany;
        }

        $opened = [];
        $found = VoucherLine::query()
            ->whereIn('company_id', array_keys($byCompany))
            ->whereIn('party_id', array_keys($partyIds))
            ->whereHas('voucher', fn ($query) => $query->where('kind', 'opening')->whereDoesntHave('reversal'))
            ->get(['company_id', 'party_id']);

        foreach ($found as $line) {
            $opened[$line->company_id.'|'.$line->party_id] = true;
        }

        $marked = [];

        foreach ($byCompany as $companyId => $lines) {
            $marked[$companyId] = array_map(function (array $line) use ($opened, $companyId): array {
                $line['again'] = isset($opened[$companyId.'|'.$line['party_id']]);

                return $line;
            }, $lines);
        }

        return $marked;
    }

    /**
     * The parties the lines name, by GSTIN and by exact name: two queries
     * at most, whatever the file's length.
     *
     * @return array{by_gstin: array<string, list<Party>>, by_name: array<string, list<Party>>}
     */
    private function lookups(CsvFile $file): array
    {
        $gstins = [];
        $names = [];

        foreach (array_column($file->rows, 'cells') as $row) {
            $gstin = strtoupper(trim($row['gstin'] ?? ''));

            if ($gstin !== '') {
                $gstins[$gstin] = true;

                continue;
            }

            $name = ItemImport::cleanName($row['name'] ?? '');

            if ($name !== '') {
                $names[$name] = true;
            }
        }

        $columns = ['id', 'tenant_id', 'name', 'gstin', 'phone', 'is_customer', 'is_supplier', 'archived_at'];
        $byGstin = [];
        $byName = [];

        if ($gstins !== []) {
            foreach (Party::query()->whereIn('gstin', array_map('strval', array_keys($gstins)))->orderBy('id')->get($columns) as $party) {
                $byGstin[(string) $party->gstin][] = $party;
            }
        }

        if ($names !== []) {
            foreach (Party::query()->whereIn('name', array_map('strval', array_keys($names)))->orderBy('id')->get($columns) as $party) {
                $byName[$party->name][] = $party;
            }
        }

        return ['by_gstin' => $byGstin, 'by_name' => $byName];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
