<?php

declare(strict_types=1);

namespace App\Http\Controllers\Masters;

use App\Accounting\AccountingAccess;
use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CustomerGroup;
use App\Models\GstState;
use App\Models\Party;
use App\Models\User;
use App\Parties\PartyAccess;
use App\Parties\PartyBalances;
use App\Parties\PartyList;
use App\Parties\PartyService;
use App\Parties\Phone;
use App\Support\Rupees;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Masters → Customers and suppliers (ADR 0029). The pages need
 * parties.view; adding and changing need parties.manage, and PartyService
 * asks for it for the whole business where a change affects every company
 * (credit, archiving). Someone with parties.view only sees a phone number
 * masked.
 */
final class PartiesController extends Controller
{
    use AttemptsChanges;

    public function __construct(
        private readonly PartyService $parties,
        private readonly PartyAccess $access,
        private readonly PartyBalances $balances,
        private readonly AccountingAccess $accounting,
    ) {}

    /** Two queries for the page of parties, one for the groups. */
    public function index(Request $request, #[CurrentUser] User $user, PartyList $list): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'kind' => ['nullable', 'string', Rule::in(PartyList::KINDS)],
            'group' => ['nullable', 'uuid'],
            'archived' => ['nullable', 'boolean'],
            'after' => ['nullable', 'uuid'],
        ]);
        $search = isset($filters['q']) ? (string) $filters['q'] : null;
        /** @var 'customer'|'supplier'|null $kind */
        $kind = $filters['kind'] ?? null;
        $group = isset($filters['group']) ? (string) $filters['group'] : null;
        $archived = (bool) ($filters['archived'] ?? false);
        $after = isset($filters['after']) ? (string) $filters['after'] : null;

        $page = $list->page($search, $kind, $group, $archived, $after);
        $canManage = $this->access->canManage($user);
        $types = self::registrationTypes();

        return Inertia::render('masters/parties', [
            'parties' => $page['parties']->map(fn (Party $party): array => [
                'id' => $party->id,
                'name' => self::shownName($party),
                'is_customer' => $party->is_customer,
                'is_supplier' => $party->is_supplier,
                'registration_type' => $types[$party->registration_type] ?? $party->registration_type,
                'gstin' => $party->gstin,
                'group' => $party->customerGroup?->name,
                'phone' => self::shownPhone($party->phone, $canManage),
                'city' => $party->city,
                'archived' => $party->isArchived(),
                'anonymised' => $party->isAnonymised(),
            ])->all(),
            'next' => $page['next'],
            // "No active parties" links to the archived ones, only for the
            // whole list unfiltered.
            'hasArchived' => $search === null && $kind === null && $group === null && ! $archived && $after === null
                && $page['parties']->isEmpty() && Party::query()->whereNotNull('archived_at')->exists(),
            'filters' => ['q' => $search ?? '', 'kind' => $kind, 'group' => $group, 'archived' => $archived, 'after' => $after],
            'groups' => self::groupOptions(null),
            'canManage' => $canManage,
        ]);
    }

    public function create(#[CurrentUser] User $user): Response
    {
        return Inertia::render('masters/party', [
            'party' => null,
            ...$this->formOptions($user, null),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $data = self::partyData($request);
        $party = null;

        $response = $this->attempt(function () use ($user, $data, &$party): void {
            $party = $this->parties->create($user, $data);
            self::flashWarnings($this->parties->warnings($party));
        }, __('Party added.'));

        return $party instanceof Party ? to_route('parties.edit', $party->id) : $response;
    }

    public function edit(#[CurrentUser] User $user, string $party): Response
    {
        $found = Party::query()->with(['customerGroup:id,name', 'state:code,name'])->findOrFail($party);
        $canManage = $this->access->canManage($user);

        return Inertia::render('masters/party', [
            'party' => [
                'id' => $found->id,
                'name' => self::shownName($found),
                'is_customer' => $found->is_customer,
                'is_supplier' => $found->is_supplier,
                'registration_type' => $found->registration_type,
                'gstin' => $found->gstin,
                'state_code' => $found->state_code,
                'state' => $found->state->name,
                'customer_group_id' => $found->customer_group_id,
                'group' => $found->customerGroup?->name,
                // Masked for someone who may only look (ADR 0029 §5).
                'phone' => self::shownPhone($found->phone, $canManage),
                'email' => $found->email,
                'address' => $found->address,
                'city' => $found->city,
                'pin_code' => $found->pin_code,
                'credit_limit' => $found->credit_limit_paise === null ? '' : Rupees::fromPaise($found->credit_limit_paise),
                'credit_days' => $found->credit_days === null ? '' : (string) $found->credit_days,
                'archived' => $found->isArchived(),
                'anonymised' => $found->isAnonymised(),
            ],
            ...$this->formOptions($user, $found),
        ]);
    }

    public function update(Request $request, #[CurrentUser] User $user, string $party): RedirectResponse
    {
        $found = Party::query()->findOrFail($party);
        $data = self::partyData($request);

        return $this->attempt(function () use ($user, $found, $data): void {
            $this->parties->update($user, $found, $data);
            self::flashWarnings($this->parties->warnings($found));
        }, __('Party saved.'));
    }

    public function archive(#[CurrentUser] User $user, string $party): RedirectResponse
    {
        $found = Party::query()->findOrFail($party);

        return $this->attempt(fn () => $this->parties->archive($user, $found), __('Party archived.'));
    }

    public function restore(#[CurrentUser] User $user, string $party): RedirectResponse
    {
        $found = Party::query()->findOrFail($party);

        return $this->attempt(fn () => $this->parties->restore($user, $found), __('Party restored.'));
    }

    public function anonymise(#[CurrentUser] User $user, string $party): RedirectResponse
    {
        $found = Party::query()->findOrFail($party);

        return $this->attempt(fn () => $this->parties->anonymise($user, $found), __('Party anonymised.'));
    }

    /**
     * The registration types in the form's order, with their labels.
     *
     * @return array<string, string>
     */
    public static function registrationTypes(): array
    {
        return [
            'regular' => __('Regular'),
            'composition' => __('Composition'),
            'unregistered' => __('Unregistered'),
            'consumer' => __('Consumer'),
            'sez_unit' => __('SEZ unit'),
            'sez_developer' => __('SEZ developer'),
            'overseas' => __('Overseas'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(User $user, ?Party $party): array
    {
        $types = self::registrationTypes();
        $canAnonymise = $party !== null && $this->access->canAnonymise($user);

        return [
            'registrationTypes' => array_map(
                fn (string $value): array => ['value' => $value, 'label' => $types[$value], 'registered' => in_array($value, Party::REGISTERED, true)],
                Party::REGISTRATION_TYPES,
            ),
            // In code order, as a list (see SetupController).
            'states' => GstState::query()->forCompanies()->orderBy('code')->get(['code', 'name'])
                ->map(fn (GstState $state): array => ['code' => $state->code, 'name' => $state->name])->all(),
            // An unregistered party or a consumer is in the business's own
            // state unless another is chosen.
            'ownState' => Company::query()->whereNull('archived_at')->orderBy('created_at')->value('state_code'),
            'groups' => self::groupOptions($party?->customer_group_id),
            'limits' => [
                'name' => Party::NAME_MAX,
                'address' => PartyService::ADDRESS_MAX,
                'city' => PartyService::CITY_MAX,
                'email' => PartyService::EMAIL_MAX,
                'creditDays' => PartyService::CREDIT_DAYS_MAX,
            ],
            'canManage' => $this->access->canManage($user),
            'canManageWholeBusiness' => $this->access->canManageWholeBusiness($user),
            'canAnonymise' => $canAnonymise,
            // Held somewhere: the ledger shows only the companies where it is.
            'canSeeLedger' => $party !== null && $user->can('accounts.view'),
            'balances' => $party === null ? [] : $this->balancesFor($user, $party, $canAnonymise),
        ];
    }

    /**
     * The party's balance in each company where it has entries: those
     * whose books $user may see, or all of them for the owner, who needs
     * every balance to know why a party can't be anonymised (ADR 0029 §5).
     * At most two queries, none when there is nothing to show.
     *
     * @return list<array{company_id: string, company: string, balance_paise: int, ledger: bool}>
     */
    private function balancesFor(User $user, Party $party, bool $canAnonymise): array
    {
        if (! $canAnonymise && ! $user->can('accounts.view')) {
            return [];
        }

        $rows = $this->balances->byCompany($party);
        if ($rows === []) {
            return [];
        }

        $visible = array_map(fn (Company $company): string => $company->id, $this->accounting->companies($user));
        $shown = [];
        foreach ($rows as $row) {
            $ledger = in_array($row['company_id'], $visible, true);
            if ($ledger || $canAnonymise) {
                $shown[] = [...$row, 'ledger' => $ledger];
            }
        }

        return $shown;
    }

    /**
     * Groups in use, and the party's own even if archived.
     *
     * @return list<array{id: string, name: string}>
     */
    private static function groupOptions(?string $current): array
    {
        return array_values(CustomerGroup::query()
            ->where(fn ($query) => $query->whereNull('archived_at')->when($current !== null, fn ($own) => $own->orWhere('id', $current)))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (CustomerGroup $group): array => ['id' => $group->id, 'name' => $group->name])
            ->all());
    }

    /**
     * What the form sent, for PartyService. Credit fields only when sent:
     * without the whole business they are shown, disabled, and not sent.
     *
     * @return array{name: string, is_customer: bool, is_supplier: bool, registration_type: string, gstin: string|null, state_code: string|null, customer_group_id: string|null, phone: string|null, email: string|null, address: string|null, city: string|null, pin_code: string|null, credit_limit_paise?: int|null, credit_days?: int|null}
     */
    private static function partyData(Request $request): array
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:'.Party::NAME_MAX],
            'is_customer' => ['nullable', 'boolean'],
            'is_supplier' => ['nullable', 'boolean'],
            'registration_type' => ['required', 'string', Rule::in(Party::REGISTRATION_TYPES)],
            'gstin' => ['nullable', 'string', 'max:20'],
            'state_code' => ['nullable', 'string', 'size:2'],
            'customer_group_id' => ['nullable', 'uuid'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'string', 'max:'.PartyService::EMAIL_MAX],
            'address' => ['nullable', 'string', 'max:'.PartyService::ADDRESS_MAX],
            'city' => ['nullable', 'string', 'max:'.PartyService::CITY_MAX],
            'pin_code' => ['nullable', 'string', 'max:7'],
            'credit_limit' => ['nullable', 'string', 'max:20'],
            'credit_days' => ['nullable', 'integer', 'min:0', 'max:'.PartyService::CREDIT_DAYS_MAX],
        ]);

        $data = [
            'name' => (string) $input['name'],
            'is_customer' => (bool) ($input['is_customer'] ?? false),
            'is_supplier' => (bool) ($input['is_supplier'] ?? false),
            'registration_type' => (string) $input['registration_type'],
            'gstin' => self::stringOrNull($input, 'gstin'),
            'state_code' => self::stringOrNull($input, 'state_code'),
            'customer_group_id' => self::stringOrNull($input, 'customer_group_id'),
            'phone' => self::stringOrNull($input, 'phone'),
            'email' => self::stringOrNull($input, 'email'),
            'address' => self::stringOrNull($input, 'address'),
            'city' => self::stringOrNull($input, 'city'),
            'pin_code' => self::stringOrNull($input, 'pin_code'),
        ];

        if ($request->exists('credit_limit')) {
            $text = self::stringOrNull($input, 'credit_limit');
            $data['credit_limit_paise'] = $text === null ? null : (Rupees::toPaise($text) ?? throw ValidationException::withMessages([
                'credit_limit' => __('Enter an amount in rupees and paise, such as 49.50.'),
            ]));
        }

        if ($request->exists('credit_days')) {
            $data['credit_days'] = isset($input['credit_days']) ? (int) $input['credit_days'] : null;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private static function stringOrNull(array $input, string $field): ?string
    {
        $text = isset($input[$field]) ? trim((string) $input[$field]) : '';

        return $text === '' ? null : $text;
    }

    private static function shownName(Party $party): string
    {
        return $party->isAnonymised() ? (string) __('Anonymised party') : $party->name;
    }

    private static function shownPhone(?string $phone, bool $full): ?string
    {
        if ($phone === null) {
            return null;
        }

        return $full ? Phone::display($phone) : Phone::mask($phone);
    }

    /**
     * Shown on the party's page after saving, in a status message.
     *
     * @param  list<string>  $warnings
     */
    private static function flashWarnings(array $warnings): void
    {
        if ($warnings !== []) {
            Inertia::flash('partyWarnings', $warnings);
        }
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        return $this->attemptChange($change, $done, 'party');
    }
}
