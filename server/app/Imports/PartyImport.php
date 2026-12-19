<?php

declare(strict_types=1);

namespace App\Imports;

use App\Models\Company;
use App\Models\CustomerGroup;
use App\Models\GstState;
use App\Models\Party;
use App\Models\User;
use App\Parties\CustomerGroupService;
use App\Parties\PartyAccess;
use App\Parties\PartyService;
use App\Parties\Phone;
use App\Parties\PinCodes;
use App\Settings\Gstin;
use App\Support\Rupees;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Customers and suppliers from a CSV file (ADR 0033), created through
 * PartyService as the form creates them, one line each.
 *
 * The place of supply follows ADR 0029: from the GSTIN for a registered
 * party, the state column (or the business's own state) for one that
 * isn't, and 96 for one overseas. A line with a GSTIN is a regular
 * registered party unless the registration column says otherwise.
 *
 * Only creates. A party is already there when an active party has its
 * GSTIN; or, for a line without one, its name and phone, or its exact name
 * and no phone yet; or, for a line with neither, its exact name. It is
 * skipped, and the columns where the file differs are listed by name only,
 * never their values. A line with a phone that no party of its name has is
 * added as a new party, and the check says so. Credit columns need
 * parties.manage for the whole business. A customer group not yet in use
 * is created first.
 *
 * @phpstan-type PartyFields array{name: string, is_customer: bool, is_supplier: bool, registration_type: string, gstin: string|null, state_code: string, phone: string|null, email: string|null, address: string|null, city: string|null, pin_code: string|null, credit_limit_paise?: int|null, credit_days?: int|null}
 */
final readonly class PartyImport implements ImportKind
{
    public function __construct(
        private PartyAccess $access,
        private PartyService $parties,
        private CustomerGroupService $groups,
        private DatabaseManager $db,
    ) {}

    public function permission(): string
    {
        return 'parties.manage';
    }

    public function columns(): array
    {
        return ['name', 'customer', 'supplier', 'registration', 'gstin', 'phone', 'email', 'address', 'city', 'state', 'pincode', 'customer_group', 'credit_limit', 'credit_days'];
    }

    public function required(): array
    {
        return ['name'];
    }

    public function preview(User $actor, CsvFile $file): Preview
    {
        $errors = new LineErrors;
        $cells = array_column($file->rows, 'cells');
        $credit = array_filter($cells, fn (array $row): bool => ($row['credit_limit'] ?? '') !== '' || ($row['credit_days'] ?? '') !== '') !== [];

        if ($credit && ! $this->access->canManageWholeBusiness($actor)) {
            $errors->add(null, 'credit_limit', (string) __('Setting credit needs “:permission” for the whole business, so leave the credit columns empty, or take them out.', [
                'permission' => $this->access->permissionName(),
            ]));
        }

        $states = GstState::query()->get()->keyBy('code')->all();
        $home = Company::query()->whereNull('archived_at')->orderBy('created_at')->value('state_code');
        $lines = [];

        foreach ($file->rows as $row) {
            $line = $this->line($row, $states, is_string($home) ? $home : null, $errors);

            if ($line !== null) {
                $lines[] = $line;
            }
        }

        $existing = $this->existing($lines);
        $groups = [];

        foreach (CustomerGroup::query()->whereNull('archived_at')->get(['id', 'name']) as $group) {
            $groups[mb_strtolower($group->name)] ??= $group;
        }

        $seen = [];
        $records = [];
        $newGroups = [];
        $sameNames = 0;

        foreach ($lines as $line) {
            $fields = $line['fields'];
            $key = self::key($fields);

            if (isset($seen[$key])) {
                $errors->add($line['line'], $fields['gstin'] !== null ? 'gstin' : 'name', $fields['gstin'] !== null
                    ? (string) __('This GSTIN is also on line :line.', ['line' => $seen[$key]])
                    : (string) __('Line :line is the same party: the same name and phone.', ['line' => $seen[$key]]));

                continue;
            }

            $seen[$key] = $line['line'];
            [$found, $sameName] = self::match($fields, $existing);
            $sameNames += $sameName ? 1 : 0;
            $group = $line['group'];

            if ($found === null && $group !== null && ! isset($groups[mb_strtolower($group)])) {
                $newGroups[mb_strtolower($group)] ??= $group;
            }

            $records[] = [
                'first_line' => $line['line'],
                'last_line' => $line['line'],
                'skip' => $found !== null,
                'existing_id' => $found?->id,
                'differs' => $found === null ? [] : self::differences($fields, $group, $found, $groups),
                'data' => ['party' => $fields, 'customer_group' => $group, 'shown' => ['state' => $line['state'], 'same_name' => $sameName]],
            ];
        }

        return new Preview($records, $errors, array_filter(['groups' => array_values($newGroups)]), array_filter(['same_name' => $sameNames]));
    }

    public function save(User $actor, array $data): array
    {
        /** @var PartyFields $fields */
        $fields = $data['party'];
        $group = is_string($data['customer_group'] ?? null) ? $data['customer_group'] : null;

        return $this->db->connection()->transaction(function () use ($actor, $fields, $group): array {
            [$found] = self::match($fields, $this->existing([['line' => 0, 'fields' => $fields, 'group' => $group, 'state' => '']]));

            if ($found !== null) {
                return ['skipped', $found->id];
            }

            $groupId = null;

            if ($group !== null) {
                $existing = CustomerGroup::query()->whereNull('archived_at')->whereRaw('lower(name) = lower(?)', [$group])->orderBy('id')->value('id');
                $groupId = is_string($existing) ? $existing : $this->groups->create($actor, $group)->id;
            }

            return ['created', $this->parties->create($actor, [...$fields, 'customer_group_id' => $groupId])->id];
        });
    }

    /**
     * One line, read and checked on its own; null when it has errors.
     *
     * @param  array{line: int, cells: array<string, string>, extra: bool}  $row
     * @param  array<string, GstState>  $states
     * @return array{line: int, fields: PartyFields, group: string|null, state: string}|null
     */
    private function line(array $row, array $states, ?string $home, LineErrors $errors): ?array
    {
        $n = $row['line'];
        $cells = $row['cells'];
        $add = fn (string $column, string $message) => $errors->add($n, $column, $message);

        if ($row['extra']) {
            $errors->add($n, null, (string) __('This line has more values than the file has columns. Check for a comma in a value that isn’t in quotes.'));
        }

        $name = ItemImport::cleanName($cells['name']);

        if ($name === '' || mb_strlen($name) > Party::NAME_MAX) {
            $add('name', (string) __('Give the party a name of up to :max characters.', ['max' => Party::NAME_MAX]));
        }

        $flags = [];

        foreach (['customer', 'supplier'] as $column) {
            try {
                $flags[$column] = ItemImport::yesNo($cells[$column] ?? '') ?? false;
            } catch (InvalidArgumentException $e) {
                $add($column, $e->getMessage());
                $flags[$column] = false;
            }
        }

        if (! $errors->onLine($n) && ! $flags['customer'] && ! $flags['supplier']) {
            $add('customer', (string) __('Say whether the party is a customer, a supplier or both: write yes in the customer or supplier column.'));
        }

        $gstin = strtoupper((string) preg_replace('/\s+/', '', $cells['gstin'] ?? ''));
        $gstin = $gstin === '' ? null : $gstin;
        $type = str_replace(' ', '_', mb_strtolower(trim($cells['registration'] ?? '')));
        $type = $type === '' ? ($gstin === null ? 'unregistered' : 'regular') : $type;
        $given = self::state($cells['state'] ?? '', $states);
        $state = null;

        if (($cells['state'] ?? '') !== '' && $given === null) {
            $add('state', (string) __('There is no state “:state”. Write the state’s name, such as Maharashtra, or its two-digit GST code, such as 27.', ['state' => $cells['state']]));
        }

        if (! in_array($type, Party::REGISTRATION_TYPES, true)) {
            $add('registration', (string) __('Write one of :types, or leave it empty.', ['types' => implode(', ', Party::REGISTRATION_TYPES)]));
        } elseif (in_array($type, Party::REGISTERED, true)) {
            $refusal = $gstin === null ? (string) __('A party registered under GST needs its GSTIN.') : Gstin::formatRefusal($gstin);
            $code = $gstin === null ? '' : substr($gstin, 0, 2);

            if ($refusal === null && (! isset($states[$code]) || $states[$code]->place_of_supply_only)) {
                $refusal = (string) __('The GSTIN begins with :code, which isn’t a GST state code.', ['code' => $code]);
            }

            if ($refusal !== null) {
                $add('gstin', $refusal);
            } elseif ($given !== null && $given !== $code) {
                $add('state', (string) __('The GSTIN is from :gstin_state, not :state. Leave the state empty for a party with a GSTIN, or correct it.', [
                    'gstin_state' => $states[$code]->name,
                    'state' => $states[$given]->name,
                ]));
            } else {
                $state = $code;
            }
        } elseif ($gstin !== null) {
            $add('gstin', Gstin::formatRefusal($gstin) ?? (string) __('Leave the GSTIN empty for a party that isn’t registered under GST, or write how it is registered.'));
        } elseif ($type === 'overseas') {
            $state = Party::FOREIGN_STATE;
        } else {
            $state = $given ?? $home;

            if ($state === null || ! isset($states[$state]) || $states[$state]->legacy || $states[$state]->place_of_supply_only) {
                $add('state', (string) __('Choose the state of the party’s address.'));
                $state = null;
            }
        }

        $phone = null;

        if (CsvFile::isScientific($cells['phone'] ?? '')) {
            $add('phone', ItemImport::scientific());
        } elseif (($cells['phone'] ?? '') !== '') {
            $phone = Phone::normalise($cells['phone']);

            if ($phone === null) {
                $add('phone', (string) __('Enter a 10-digit Indian phone number, such as 98123 45621.'));
            }
        }

        $email = mb_strtolower(trim($cells['email'] ?? ''));

        if ($email !== '' && (mb_strlen($email) > PartyService::EMAIL_MAX || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $add('email', (string) __('Enter an email address, such as name@example.com.'));
        }

        $address = trim((string) preg_replace('/[ \t]+/u', ' ', $cells['address'] ?? ''));

        if (mb_strlen($address) > PartyService::ADDRESS_MAX) {
            $add('address', (string) __('Keep the address to :max characters.', ['max' => PartyService::ADDRESS_MAX]));
        }

        $city = ItemImport::cleanName($cells['city'] ?? '');

        if (mb_strlen($city) > PartyService::CITY_MAX) {
            $add('city', (string) __('Keep the city to :max characters.', ['max' => PartyService::CITY_MAX]));
        }

        $pin = (string) preg_replace('/\s+/', '', $cells['pincode'] ?? '');

        if ($pin !== '' && $type === 'overseas') {
            $add('pincode', (string) __('A PIN code is for an address in India. Leave it blank for a party outside India.'));
        } elseif ($pin !== '' && ! PinCodes::isValid($pin)) {
            $add('pincode', (string) __('A PIN code is 6 digits, such as 110001.'));
        }

        $group = ItemImport::cleanName($cells['customer_group'] ?? '');

        if ($group !== '' && ! $flags['customer']) {
            $add('customer_group', (string) __('Only a customer goes in a customer group.'));
        } elseif (mb_strlen($group) > CustomerGroupService::NAME_MAX) {
            $add('customer_group', (string) __('Give the group a name of up to :max characters.', ['max' => CustomerGroupService::NAME_MAX]));
        }

        $fields = [
            'name' => $name,
            'is_customer' => $flags['customer'],
            'is_supplier' => $flags['supplier'],
            'registration_type' => $type,
            'gstin' => $gstin,
            'state_code' => (string) $state,
            'phone' => $phone,
            'email' => $email === '' ? null : $email,
            'address' => $address === '' ? null : $address,
            'city' => $city === '' ? null : $city,
            'pin_code' => $pin === '' ? null : $pin,
        ];

        if (($cells['credit_limit'] ?? '') !== '') {
            $fields['credit_limit_paise'] = Rupees::toPaise($cells['credit_limit']);

            if ($fields['credit_limit_paise'] === null) {
                $add('credit_limit', (string) __('Enter an amount in rupees and paise, such as 49.50.'));
            }
        }

        if (($cells['credit_days'] ?? '') !== '') {
            $days = $cells['credit_days'];

            if (preg_match('/^[0-9]{1,3}$/', $days) !== 1 || (int) $days > PartyService::CREDIT_DAYS_MAX) {
                $add('credit_days', (string) __('Credit days are from 0 to :max.', ['max' => PartyService::CREDIT_DAYS_MAX]));
            } else {
                $fields['credit_days'] = (int) $days;
            }
        }

        if ($errors->onLine($n) || $state === null) {
            return null;
        }

        return [
            'line' => $n,
            'fields' => $fields,
            'group' => $group === '' ? null : $group,
            'state' => $states[$state]->name,
        ];
    }

    /**
     * The parties in use the lines may be: by GSTIN; by phone and name, for
     * lines with a phone and no GSTIN; and by exact name, for every line
     * without a GSTIN. Three queries at most.
     *
     * @param  list<array{line: int, fields: PartyFields, group: string|null, state: string}>  $lines
     * @return array{gstin: array<string, Party>, phone: array<string, Party>, name: array<string, list<Party>>}
     */
    private function existing(array $lines): array
    {
        $gstins = [];
        $phones = [];
        $names = [];

        foreach ($lines as $line) {
            $fields = $line['fields'];

            if ($fields['gstin'] !== null) {
                $gstins[] = $fields['gstin'];

                continue;
            }

            if ($fields['phone'] !== null) {
                $phones[] = $fields['phone'];
            }

            $names[] = $fields['name'];
        }

        $found = ['gstin' => [], 'phone' => [], 'name' => []];
        $active = fn () => Party::query()->whereNull('archived_at')->orderBy('id');

        if ($gstins !== []) {
            foreach ($active()->whereIn('gstin', array_values(array_unique($gstins)))->get() as $party) {
                $found['gstin'][(string) $party->gstin] ??= $party;
            }
        }

        if ($phones !== []) {
            foreach ($active()->whereIn('phone', array_values(array_unique($phones)))->whereNull('gstin')->get() as $party) {
                $found['phone'][$party->phone.':'.$party->name] ??= $party;
            }
        }

        if ($names !== []) {
            foreach ($active()->whereIn('name', array_values(array_unique($names)))->get() as $party) {
                $found['name'][$party->name][] = $party;
            }
        }

        return $found;
    }

    /**
     * The party in use a line is, if any; and whether the line is added
     * beside parties of its exact name that have other phones.
     *
     * @param  PartyFields  $fields
     * @param  array{gstin: array<string, Party>, phone: array<string, Party>, name: array<string, list<Party>>}  $existing
     * @return array{0: Party|null, 1: bool}
     */
    private static function match(array $fields, array $existing): array
    {
        if ($fields['gstin'] !== null) {
            return [$existing['gstin'][$fields['gstin']] ?? null, false];
        }

        $named = $existing['name'][$fields['name']] ?? [];

        // With no phone, nothing else tells it from the party of its name.
        if ($fields['phone'] === null) {
            return [$named[0] ?? null, false];
        }

        $byPhone = $existing['phone'][$fields['phone'].':'.$fields['name']] ?? null;

        if ($byPhone !== null) {
            return [$byPhone, false];
        }

        // A party of its name with no phone yet is taken to be this one.
        foreach ($named as $party) {
            if ($party->phone === null) {
                return [$party, false];
            }
        }

        return [null, $named !== []];
    }

    /**
     * @param  PartyFields  $fields
     */
    private static function key(array $fields): string
    {
        return match (true) {
            $fields['gstin'] !== null => 'gstin:'.$fields['gstin'],
            $fields['phone'] !== null => 'phone:'.$fields['phone'].':'.$fields['name'],
            default => 'name:'.$fields['name'],
        };
    }

    /**
     * The columns where a skipped line differs from the party in use, by
     * name only.
     *
     * @param  PartyFields  $fields
     * @param  array<string, CustomerGroup>  $groups
     * @return list<string>
     */
    private static function differences(array $fields, ?string $group, Party $party, array $groups): array
    {
        $found = $group === null ? null : ($groups[mb_strtolower($group)] ?? null);
        $groupId = $group === null ? null : ($found->id ?? 'new');
        $differs = [
            'name' => $party->name !== $fields['name'],
            'customer' => $party->is_customer !== $fields['is_customer'],
            'supplier' => $party->is_supplier !== $fields['is_supplier'],
            'registration' => $party->registration_type !== $fields['registration_type'],
            'state' => $party->state_code !== $fields['state_code'],
            'phone' => $party->phone !== $fields['phone'],
            'email' => $party->email !== $fields['email'],
            'address' => $party->address !== $fields['address'],
            'city' => $party->city !== $fields['city'],
            'pincode' => $party->pin_code !== $fields['pin_code'],
            'customer_group' => $party->customer_group_id !== $groupId,
            'credit_limit' => array_key_exists('credit_limit_paise', $fields) && $party->credit_limit_paise !== $fields['credit_limit_paise'],
            'credit_days' => array_key_exists('credit_days', $fields) && $party->credit_days !== $fields['credit_days'],
        ];

        return array_keys(array_filter($differs));
    }

    /**
     * A state by its two-digit code ("27", "9") or its name, whatever the case.
     *
     * @param  array<string, GstState>  $states
     */
    private static function state(string $value, array $states): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^[0-9]{1,2}$/', $value) === 1) {
            $code = str_pad($value, 2, '0', STR_PAD_LEFT);

            return isset($states[$code]) ? $code : null;
        }

        foreach ($states as $code => $state) {
            if (mb_strtolower($state->name) === mb_strtolower($value)) {
                return (string) $code;
            }
        }

        return null;
    }
}
