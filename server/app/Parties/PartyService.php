<?php

declare(strict_types=1);

namespace App\Parties;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\Company;
use App\Models\CustomerGroup;
use App\Models\Device;
use App\Models\GstState;
use App\Models\Party;
use App\Models\User;
use App\Settings\Gstin;
use App\Support\FieldErrors;
use App\Support\Refusals;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * Customers and suppliers (ADR 0029). The only way to change a party.
 *
 *  - parties.manage anywhere adds and changes parties; credit limits and
 *    days, archiving and restoring need it for the whole business;
 *  - the place of supply comes from the GSTIN for a registered party, from
 *    the address for an unregistered party or a consumer (the business's
 *    own state when none is given), and is 96 for an overseas party;
 *  - one active party per GSTIN; a shared phone number is only a warning;
 *  - audited: business fields with their values, personal fields (phone,
 *    email, address, and the name of a party without a GSTIN) by name
 *    only, so the audit log holds no one's contact details;
 *  - never deleted: archived, or anonymised by the owner.
 *
 * @phpstan-type PartyData array{
 *     name: string,
 *     is_customer: bool,
 *     is_supplier: bool,
 *     registration_type: string,
 *     gstin?: string|null,
 *     state_code?: string|null,
 *     customer_group_id?: string|null,
 *     phone?: string|null,
 *     email?: string|null,
 *     address?: string|null,
 *     city?: string|null,
 *     pin_code?: string|null,
 *     credit_limit_paise?: int|null,
 *     credit_days?: int|null,
 * }
 */
final readonly class PartyService
{
    public const ADDRESS_MAX = 250;

    public const CITY_MAX = 60;

    public const EMAIL_MAX = 254;

    public const CREDIT_DAYS_MAX = 365;

    /** Stored in place of an anonymised party's name; shown translated. */
    public const ANONYMISED_NAME = 'Anonymised party';

    public function __construct(
        private PartyAccess $access,
        private PartyBalances $balances,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * Credit limit and days are set only when given, and need the whole
     * business.
     *
     * @param  PartyData  $data
     *
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with translated reasons
     */
    public function create(User $actor, array $data): Party
    {
        $this->access->assertCanManage($actor);
        $party = new Party;
        $this->apply($actor, $party, $data);

        return $this->saving(function () use ($actor, $party): Party {
            $party->save();
            [, $new] = self::auditValues($party, array_keys(array_filter($party->getAttributes(), fn ($value): bool => $value !== null)), false);
            $this->audit->record('party.created', $party, null, $new, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $party;
        });
    }

    /**
     * A customer a counter added at billing (ADR 0039), keeping the ID the
     * counter gave it. The device is the actor: it was authorised by its
     * sync token, and a cashier's PIN session carries no parties rights.
     * Only a customer's name, phone, GSTIN, how it is registered and its
     * state; never credit.
     *
     * @param  array{name: string, registration_type: string, gstin?: string|null, state_code?: string|null, phone?: string|null}  $data
     *
     * @throws FieldErrors with translated reasons
     */
    public function createForCounter(Device $device, string $id, array $data): Party
    {
        $party = new Party;
        $party->id = $id;
        $this->apply(null, $party, [
            'name' => $data['name'],
            'is_customer' => true,
            'is_supplier' => false,
            'registration_type' => $data['registration_type'],
            'gstin' => $data['gstin'] ?? null,
            'state_code' => $data['state_code'] ?? null,
            'phone' => $data['phone'] ?? null,
        ]);

        return $this->saving(function () use ($device, $party): Party {
            $party->save();
            [, $new] = self::auditValues($party, array_keys(array_filter($party->getAttributes(), fn ($value): bool => $value !== null)), false);
            $this->audit->record('party.created', $party, null, $new, ['counter_id' => $device->counter_id], Actor::device($device->id));

            return $party;
        });
    }

    /**
     * A credit field left out of $data is left as it is.
     *
     * @param  PartyData  $data
     *
     * @throws AuthorizationException|FieldErrors|InvalidArgumentException with translated reasons
     */
    public function update(User $actor, Party $party, array $data): Party
    {
        $this->access->assertCanManage($actor);

        if ($party->isArchived()) {
            throw new InvalidArgumentException((string) __('This party is archived. Restore it to change it.'));
        }

        $wasPersonal = $party->nameIsPersonal();
        $this->apply($actor, $party, $data);

        return $this->saving(function () use ($actor, $party, $wasPersonal): Party {
            if ($party->isDirty()) {
                $party->save();
                $this->recordChange('party.changed', $party, $actor, $wasPersonal);
            }

            return $party;
        });
    }

    /**
     * Documents keep an archived party; it can't be chosen for new ones
     * until it is restored.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function archive(User $actor, Party $party): Party
    {
        $this->access->assertCanManageWholeBusiness($actor);

        if ($party->isArchived()) {
            throw new InvalidArgumentException((string) __('This is archived.'));
        }

        return $this->db->connection()->transaction(function () use ($actor, $party): Party {
            $party->archived_at = now()->toImmutable();
            $party->save();
            $this->recordChange('party.archived', $party, $actor, $party->nameIsPersonal());

            return $party;
        });
    }

    /**
     * Brings a party back, unless it was anonymised, or an active party has
     * its GSTIN now.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function restore(User $actor, Party $party): Party
    {
        $this->access->assertCanManageWholeBusiness($actor);

        if (! $party->isArchived()) {
            throw new InvalidArgumentException((string) __('This is in use.'));
        }

        if ($party->isAnonymised()) {
            throw new InvalidArgumentException((string) __('An anonymised party can’t be restored.'));
        }

        if ($party->gstin !== null) {
            $holder = self::gstinHolder($party->gstin, $party->id);

            if ($holder !== null) {
                throw new InvalidArgumentException((string) __('“:name” has this GSTIN now, so this party can’t be restored.', ['name' => $holder->name]));
            }
        }

        return $this->saving(function () use ($actor, $party): Party {
            $party->archived_at = null;
            $party->save();
            $this->recordChange('party.restored', $party, $actor, $party->nameIsPersonal());

            return $party;
        });
    }

    /**
     * Whether $actor may anonymise $party now: only the owner, not twice,
     * and not while it has a balance in any company. The anonymise route
     * asks this before the password, so nobody types a password only to
     * be refused (CheckAnonymiseFirst).
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function assertMayAnonymise(User $actor, Party $party): void
    {
        $this->access->assertCanAnonymise($actor);

        if ($party->isAnonymised()) {
            throw new InvalidArgumentException((string) __('This party is already anonymised.'));
        }

        if ($this->balances->hasOpenBalance($party)) {
            throw new InvalidArgumentException((string) __('This party has a balance. Settle it before anonymising the party.'));
        }
    }

    /**
     * Blanks the party's name and contact details for good, keeping the
     * row, its ID and its GST details for the documents that refer to it
     * (ADR 0029 §5). Archived with it; never restored. Only the owner, and
     * not while the party has a balance.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function anonymise(User $actor, Party $party): Party
    {
        return $this->db->connection()->transaction(function () use ($actor, $party): Party {
            // Again under the party's lock: a posting either committed
            // first, or waits and finds the party archived.
            $party = Party::query()->lockForUpdate()->findOrFail($party->id);
            $this->assertMayAnonymise($actor, $party);

            $blanked = array_values(array_filter(Party::PERSONAL, fn (string $field): bool => $party->getAttribute($field) !== null));
            $now = now()->toImmutable();

            $party->name = self::ANONYMISED_NAME;
            foreach (Party::PERSONAL as $field) {
                $party->setAttribute($field, null);
            }
            $party->anonymised_at = $now;
            $party->archived_at ??= $now;
            $party->save();

            $this->audit->record('party.anonymised', $party, null, [
                'anonymised_at' => $now->toIso8601String(),
                'archived_at' => ($party->archived_at ?? $now)->toIso8601String(),
                // What was blanked, never what it said.
                'personal_fields' => ['name', ...$blanked],
            ], RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $party;
        });
    }

    /**
     * What to check after saving, as translated sentences: another active
     * party with the same phone, and a PIN code that doesn't match the
     * state. Neither stops the save (ADR 0029 §4, §6). At most two queries.
     *
     * @return list<string>
     */
    public function warnings(Party $party): array
    {
        $warnings = [];

        if ($party->phone !== null) {
            $others = Party::query()
                ->where('phone', $party->phone)
                ->whereNull('archived_at')
                ->whereKeyNot($party->id)
                ->orderBy('name')
                ->limit(3)
                ->pluck('name')
                ->all();

            if ($others !== []) {
                $warnings[] = (string) __('The same phone number is saved for :names.', [
                    'names' => implode(', ', array_map(fn (string $name): string => '“'.$name.'”', $others)),
                ]);
            }
        }

        if ($party->pin_code !== null && $party->state_code !== Party::FOREIGN_STATE && ! PinCodes::matches($party->pin_code, $party->state_code)) {
            $warnings[] = (string) __('PIN code :pin is not usually in :state. Check the PIN code and the state.', [
                'pin' => $party->pin_code,
                'state' => GstState::query()->whereKey($party->state_code)->value('name') ?? $party->state_code,
            ]);
        }

        return $warnings;
    }

    /**
     * Checks $data and puts it on $party, unsaved; every refused field at
     * once.
     *
     * @param  PartyData  $data
     *
     * @throws FieldErrors
     */
    private function apply(?User $actor, Party $party, array $data): void
    {
        $refusals = new Refusals;

        $name = trim((string) preg_replace('/\s+/u', ' ', $data['name']));
        if ($name === '' || mb_strlen($name) > Party::NAME_MAX) {
            $refusals->add('name', (string) __('Give the party a name of up to :max characters.', ['max' => Party::NAME_MAX]));
        }

        $isCustomer = $data['is_customer'];
        $isSupplier = $data['is_supplier'];
        if (! $isCustomer && ! $isSupplier) {
            $refusals->add('is_customer', (string) __('Choose whether the party is a customer, a supplier or both.'));
        }

        $type = $data['registration_type'];
        $gstin = self::blankToNull(strtoupper((string) preg_replace('/\s+/', '', (string) ($data['gstin'] ?? ''))));
        $state = null;

        if (! in_array($type, Party::REGISTRATION_TYPES, true)) {
            $refusals->add('registration_type', (string) __('Choose how the party is registered under GST.'));
        } elseif (in_array($type, Party::REGISTERED, true)) {
            $state = $this->checkGstin($refusals, $gstin, $party->exists ? $party->id : null);
        } else {
            if ($gstin !== null) {
                // A mistyped GSTIN is told so first: correcting it makes the
                // party Regular on the form.
                $refusals->add('gstin', Gstin::formatRefusal($gstin) ?? (string) __('Leave the GSTIN blank for a party that isn’t registered under GST, or choose how it is registered.'));
            }

            $state = $type === 'overseas'
                ? Party::FOREIGN_STATE
                : $this->addressState($refusals, self::blankToNull((string) ($data['state_code'] ?? '')));
        }

        $groupId = self::blankToNull((string) ($data['customer_group_id'] ?? ''));
        if ($groupId !== null) {
            if (! $isCustomer) {
                $refusals->add('customer_group_id', (string) __('Only a customer goes in a customer group.'));
            } elseif ($groupId !== $party->customer_group_id && ! CustomerGroup::query()->whereKey($groupId)->whereNull('archived_at')->exists()) {
                $refusals->add('customer_group_id', (string) __('Choose a customer group in use.'));
            }
        }

        $phone = self::blankToNull((string) ($data['phone'] ?? ''));
        if ($phone !== null) {
            $phone = Phone::normalise($phone);

            if ($phone === null) {
                $refusals->add('phone', (string) __('Enter a 10-digit Indian phone number, such as 98123 45621.'));
            }
        }

        $email = self::blankToNull(mb_strtolower(trim((string) ($data['email'] ?? ''))));
        if ($email !== null && (mb_strlen($email) > self::EMAIL_MAX || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $refusals->add('email', (string) __('Enter an email address, such as name@example.com.'));
        }

        $address = self::blankToNull(trim((string) preg_replace('/[ \t]+/u', ' ', (string) ($data['address'] ?? ''))));
        if ($address !== null && mb_strlen($address) > self::ADDRESS_MAX) {
            $refusals->add('address', (string) __('Keep the address to :max characters.', ['max' => self::ADDRESS_MAX]));
        }

        $city = self::blankToNull(trim((string) preg_replace('/\s+/u', ' ', (string) ($data['city'] ?? ''))));
        if ($city !== null && mb_strlen($city) > self::CITY_MAX) {
            $refusals->add('city', (string) __('Keep the city to :max characters.', ['max' => self::CITY_MAX]));
        }

        $pin = self::blankToNull((string) preg_replace('/\s+/', '', (string) ($data['pin_code'] ?? '')));
        if ($pin !== null) {
            if ($type === 'overseas') {
                $refusals->add('pin_code', (string) __('A PIN code is for an address in India. Leave it blank for a party outside India.'));
            } elseif (! PinCodes::isValid($pin)) {
                $refusals->add('pin_code', (string) __('A PIN code is 6 digits, such as 110001.'));
            }
        }

        if ($actor !== null) {
            $this->checkCredit($refusals, $actor, $party, $data);
        }

        $refusals->throwIfAny();
        assert(is_string($state));

        $party->fill([
            'name' => $name,
            'is_customer' => $isCustomer,
            'is_supplier' => $isSupplier,
            'registration_type' => $type,
            'gstin' => $gstin,
            'state_code' => $state,
            'customer_group_id' => $groupId,
            'phone' => $phone,
            'email' => $email,
            'address' => $address,
            'city' => $city,
            'pin_code' => $pin,
        ]);

        if (array_key_exists('credit_limit_paise', $data)) {
            $party->credit_limit_paise = $data['credit_limit_paise'];
        }

        if (array_key_exists('credit_days', $data)) {
            $party->credit_days = $data['credit_days'];
        }
    }

    /**
     * The GSTIN of a registered party: required, well-formed, in a GST
     * state, and not another active party's. Returns its state.
     */
    private function checkGstin(Refusals $refusals, ?string $gstin, ?string $except): ?string
    {
        if ($gstin === null) {
            $refusals->add('gstin', (string) __('A party registered under GST needs its GSTIN.'));

            return null;
        }

        $refusal = Gstin::formatRefusal($gstin);
        if ($refusal !== null) {
            $refusals->add('gstin', $refusal);

            return null;
        }

        $code = substr($gstin, 0, 2);
        $state = GstState::query()->find($code);
        if (! $state instanceof GstState || $state->place_of_supply_only) {
            $refusals->add('gstin', (string) __('The GSTIN begins with :code, which isn’t a GST state code.', ['code' => $code]));

            return null;
        }

        $holder = self::gstinHolder($gstin, $except);
        if ($holder !== null) {
            $refusals->add('gstin', (string) __('“:name” already has this GSTIN.', ['name' => $holder->name]));
        }

        return $code;
    }

    /**
     * The state of an unregistered party's or a consumer's address, or the
     * business's own state (its main company's) when none is given.
     */
    private function addressState(Refusals $refusals, ?string $given): ?string
    {
        $state = $given ?? Company::query()->whereNull('archived_at')->orderBy('created_at')->value('state_code');

        if (! is_string($state) || ! GstState::query()->forCompanies()->whereKey($state)->exists()) {
            $refusals->add('state_code', (string) __('Choose the state of the party’s address.'));

            return null;
        }

        return $state;
    }

    /**
     * Credit limit and days: a change (or any on a new party) needs the
     * whole business.
     *
     * @param  PartyData  $data
     */
    private function checkCredit(Refusals $refusals, User $actor, Party $party, array $data): void
    {
        $wholeBusiness = null;

        foreach (['credit_limit_paise' => 'credit_limit', 'credit_days' => 'credit_days'] as $column => $field) {
            if (! array_key_exists($column, $data)) {
                continue;
            }

            $value = $data[$column];

            if ($value !== null && ($value < 0 || ($column === 'credit_days' && $value > self::CREDIT_DAYS_MAX))) {
                $refusals->add($field, $column === 'credit_days'
                    ? (string) __('Credit days are from 0 to :max.', ['max' => self::CREDIT_DAYS_MAX])
                    : (string) __('Enter an amount in rupees and paise, such as 49.50.'));

                continue;
            }

            if ($value === $party->getAttribute($column)) {
                continue;
            }

            $wholeBusiness ??= $this->access->canManageWholeBusiness($actor);

            if (! $wholeBusiness) {
                $refusals->add($field, (string) __('Changing credit needs “:permission” for the whole business.', [
                    'permission' => $this->access->permissionName(),
                ]));
            }
        }
    }

    private static function gstinHolder(string $gstin, ?string $except): ?Party
    {
        return Party::query()
            ->where('gstin', $gstin)
            ->whereNull('archived_at')
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->first(['id', 'name']);
    }

    /**
     * Records what changed: business fields with their values, personal
     * ones by name only. The name is personal if the party had or has no
     * GSTIN.
     */
    private function recordChange(string $action, Party $party, User $actor, bool $wasPersonal): void
    {
        $changed = array_values(array_diff(array_keys($party->getChanges()), ['updated_at']));
        [$old, $new] = self::auditValues($party, $changed, $wasPersonal);

        $this->audit->record($action, $party, $old, $new, RequestContext::fromRequest(request()), Actor::user($actor->id));
    }

    /**
     * @param  list<string>  $fields  the fields that changed (or were set)
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null}
     */
    private static function auditValues(Party $party, array $fields, bool $wasPersonal): array
    {
        $previous = $party->getPrevious();
        $personalName = $wasPersonal || $party->nameIsPersonal();
        $old = [];
        $new = [];
        $personal = [];

        foreach ($fields as $field) {
            if (in_array($field, Party::PERSONAL, true) || ($field === 'name' && $personalName)) {
                $personal[] = $field;
            } elseif ($field === 'name' || in_array($field, Party::BUSINESS, true)) {
                if (array_key_exists($field, $previous)) {
                    $old[$field] = $previous[$field];
                }
                $new[$field] = $party->getAttributes()[$field] ?? null;
            }
        }

        if ($personal !== []) {
            $new['personal_fields'] = $personal;
        }

        return [$old === [] ? null : $old, $new === [] ? null : $new];
    }

    private static function blankToNull(string $value): ?string
    {
        return $value === '' ? null : $value;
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
                throw FieldErrors::of('gstin', (string) __('Someone has just saved a party with this GSTIN. Reload and check.'));
            }

            throw $e;
        }
    }
}
