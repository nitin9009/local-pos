import { Form, Head, Link, setLayoutProps } from '@inertiajs/react';
import { useState } from 'react';
import { ActionButton, ConfirmAction } from '@/components/confirm-action';
import FormErrors from '@/components/form-errors';
import FormField from '@/components/form-field';
import Heading from '@/components/heading';
import SaveWarnings from '@/components/save-warnings';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { isValidGstin } from '@/lib/gstin';
import { tk, useTrans } from '@/lib/i18n';
import { balanceText } from '@/lib/money';
import {
    anonymise as anonymiseParty,
    archive as archiveParty,
    create as createParty,
    edit as editParty,
    index as partiesIndex,
    restore as restoreParty,
    store as storeParty,
    update as updateParty,
} from '@/routes/parties';
import { party as partyLedger } from '@/routes/ledgers';

type Party = {
    id: string;
    name: string;
    is_customer: boolean;
    is_supplier: boolean;
    registration_type: string;
    gstin: string | null;
    state_code: string;
    state: string;
    customer_group_id: string | null;
    group: string | null;
    phone: string | null;
    email: string | null;
    address: string | null;
    city: string | null;
    pin_code: string | null;
    credit_limit: string;
    credit_days: string;
    archived: boolean;
    anonymised: boolean;
};

type RegistrationType = { value: string; label: string; registered: boolean };

/** Debits less credits in a company's books; `ledger` when it may be opened. */
type CompanyBalance = {
    company_id: string;
    company: string;
    balance_paise: number;
    ledger: boolean;
};

type Props = {
    party: Party | null;
    registrationTypes: RegistrationType[];
    states: { code: string; name: string }[];
    ownState: string | null;
    groups: { id: string; name: string }[];
    limits: {
        name: number;
        address: number;
        city: number;
        email: number;
        creditDays: number;
    };
    canManage: boolean;
    canManageWholeBusiness: boolean;
    canAnonymise: boolean;
    canSeeLedger: boolean;
    balances: CompanyBalance[];
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

const textareaClass =
    'min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-destructive md:text-sm';

const FOREIGN = '96';

/**
 * One customer or supplier (ADR 0029). The place of supply comes from the
 * GSTIN for a registered party, from the address for an unregistered
 * party or a consumer, and is 96 Foreign Country for an overseas party.
 *
 * Credit limit and days need "Add and change customers and suppliers"
 * for the whole business; without it they are shown read-only. An
 * archived party is read-only, with Restore; only the owner can
 * anonymise a party, for good, and not while it has a balance in any
 * company: the button is then disabled, saying where.
 */
export default function PartyPage(props: Props) {
    const { t } = useTrans();
    const { party, canManageWholeBusiness, canAnonymise, balances } = props;
    const title = party === null ? t('Add a customer or supplier') : party.name;
    const open = balances.filter((row) => row.balance_paise !== 0);

    setLayoutProps({
        breadcrumbs: [
            { title: tk('Customers and suppliers'), href: partiesIndex() },
            {
                title,
                href: party === null ? createParty() : editParty(party.id),
            },
        ],
    });

    return (
        <>
            <Head title={title} />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={title}
                        description={
                            party === null
                                ? t(
                                      'A customer, a supplier or both. Every company in the business shares it.',
                                  )
                                : undefined
                        }
                    />
                    <div className="flex flex-wrap gap-4 text-sm">
                        {party !== null && props.canSeeLedger && (
                            <Link
                                href={partyLedger.url(party.id)}
                                className="underline-offset-4 hover:underline"
                            >
                                {t('Ledger')}
                            </Link>
                        )}
                        <Link
                            href={partiesIndex.url()}
                            className="underline-offset-4 hover:underline"
                        >
                            {t('All customers and suppliers')}
                        </Link>
                    </div>
                </div>

                <SaveWarnings<string>
                    from="partyWarnings"
                    title={t('Saved. Please check:')}
                >
                    {(line) => line}
                </SaveWarnings>

                {party?.archived ? (
                    <ArchivedParty
                        party={party}
                        registrationTypes={props.registrationTypes}
                        canRestore={canManageWholeBusiness}
                    />
                ) : (
                    <>
                        <PartyForm {...props} />
                        {party !== null && canManageWholeBusiness && (
                            <div>
                                <ConfirmAction
                                    form={archiveParty.form(party.id)}
                                    size="default"
                                    label={t('Archive this party')}
                                    title={t('Archive “:name”?', {
                                        name: party.name,
                                    })}
                                    description={t(
                                        'Documents keep it, but it can’t be chosen for new ones until it’s restored.',
                                    )}
                                    confirmLabel={t('Archive the party')}
                                />
                            </div>
                        )}
                    </>
                )}

                {party !== null && (props.canSeeLedger || canAnonymise) && (
                    <section
                        aria-labelledby="balances-heading"
                        className="grid gap-3"
                    >
                        <h2
                            id="balances-heading"
                            className="text-base font-semibold"
                        >
                            {t('Balance by company')}
                        </h2>
                        {balances.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('Nothing posted for this party yet.')}
                            </p>
                        ) : (
                            <dl className="grid max-w-md gap-2 text-sm">
                                {balances.map((row) => (
                                    <div
                                        key={row.company_id}
                                        className="flex flex-wrap justify-between gap-x-4"
                                    >
                                        <dt>
                                            {row.ledger ? (
                                                <Link
                                                    href={partyLedger.url(
                                                        party.id,
                                                        {
                                                            query: {
                                                                company:
                                                                    row.company_id,
                                                            },
                                                        },
                                                    )}
                                                    className="underline-offset-4 hover:underline"
                                                >
                                                    {row.company}
                                                </Link>
                                            ) : (
                                                row.company
                                            )}
                                        </dt>
                                        <dd className="font-medium tabular-nums">
                                            ₹{balanceText(row.balance_paise, t)}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        )}
                    </section>
                )}

                {party !== null && !party.anonymised && canAnonymise && (
                    <section
                        aria-labelledby="anonymise-heading"
                        className="grid gap-3 rounded-xl border p-4"
                    >
                        <h2
                            id="anonymise-heading"
                            className="text-base font-semibold"
                        >
                            {t('Anonymise this party')}
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'For a person who asks to be forgotten. Their name, phone, email and address are removed for good; documents keep the party and its GST details. Not possible while the party has a balance.',
                            )}
                        </p>
                        {open.length > 0 && (
                            <p
                                id="anonymise-blocked"
                                className="text-sm font-medium"
                            >
                                {open.length === 1
                                    ? t(
                                          'Not possible while :name has a balance of ₹:amount in :company.',
                                          {
                                              name: party.name,
                                              amount: balanceText(
                                                  open[0].balance_paise,
                                                  t,
                                              ),
                                              company: open[0].company,
                                          },
                                      )
                                    : t(
                                          'Not possible while :name has a balance in :count companies.',
                                          {
                                              name: party.name,
                                              count: open.length,
                                          },
                                      )}
                            </p>
                        )}
                        <div>
                            <ConfirmAction
                                form={anonymiseParty.form(party.id)}
                                size="default"
                                disabled={open.length > 0}
                                describedBy={
                                    open.length > 0
                                        ? 'anonymise-blocked'
                                        : undefined
                                }
                                label={t('Anonymise this party')}
                                title={t('Anonymise “:name”?', {
                                    name: party.name,
                                })}
                                description={t(
                                    'The name and contact details are removed for good and can’t be brought back, and the party is archived. Because this can’t be undone, you may be asked for your password first; then choose Anonymise again.',
                                )}
                                confirmLabel={t('Anonymise the party')}
                            />
                        </div>
                    </section>
                )}
            </div>
        </>
    );
}

PartyPage.layout = {
    breadcrumbs: [
        {
            title: tk('Customers and suppliers'),
            href: partiesIndex(),
        },
    ],
};

/**
 * An archived or anonymised party, read-only, with Restore for someone
 * who may archive it (never for an anonymised one).
 */
function ArchivedParty({
    party,
    registrationTypes,
    canRestore,
}: {
    party: Party;
    registrationTypes: RegistrationType[];
    canRestore: boolean;
}) {
    const { t } = useTrans();
    const type =
        registrationTypes.find(
            (option) => option.value === party.registration_type,
        )?.label ?? party.registration_type;

    return (
        <>
            <div className="flex flex-wrap items-center justify-between gap-3 rounded-md border bg-muted px-4 py-3">
                <p role="status" className="text-sm font-semibold">
                    {party.anonymised
                        ? t('This party is anonymised.')
                        : t('This party is archived.')}{' '}
                    <span className="font-normal text-muted-foreground">
                        {party.anonymised
                            ? t(
                                  'Its name and contact details were removed for good.',
                              )
                            : t(
                                  'It can’t be chosen for new documents until it’s restored.',
                              )}
                    </span>
                </p>
                {canRestore && !party.anonymised && (
                    <ActionButton
                        form={restoreParty.form(party.id)}
                        label={t('Restore this party')}
                        size="default"
                    />
                )}
            </div>

            <section
                aria-labelledby="party-details-heading"
                className="grid gap-3 rounded-xl border p-4"
            >
                <h2
                    id="party-details-heading"
                    className="text-base font-semibold"
                >
                    {t('Party details')}
                </h2>
                <dl className="grid gap-2 text-sm sm:grid-cols-2">
                    <Detail term={t('Customer or supplier')}>
                        {[
                            party.is_customer ? t('Customer') : null,
                            party.is_supplier ? t('Supplier') : null,
                        ]
                            .filter(Boolean)
                            .join(', ')}
                    </Detail>
                    <Detail term={t('GST registration')}>{type}</Detail>
                    <Detail term={t('GSTIN')}>{party.gstin ?? '—'}</Detail>
                    <Detail term={t('Place of supply')}>
                        {party.state_code} {party.state}
                    </Detail>
                    <Detail term={t('Customer group')}>
                        {party.group ?? '—'}
                    </Detail>
                    <Detail term={t('Phone')}>{party.phone ?? '—'}</Detail>
                    <Detail term={t('Email')}>{party.email ?? '—'}</Detail>
                    <Detail term={t('Address')}>
                        {[party.address, party.city, party.pin_code]
                            .filter(Boolean)
                            .join(', ') || '—'}
                    </Detail>
                    <Detail term={t('Credit limit')}>
                        {party.credit_limit === ''
                            ? '—'
                            : `₹${party.credit_limit}`}
                    </Detail>
                    <Detail term={t('Credit days')}>
                        {party.credit_days === '' ? '—' : party.credit_days}
                    </Detail>
                </dl>
            </section>
        </>
    );
}

function Detail({
    term,
    children,
}: {
    term: string;
    children: React.ReactNode;
}) {
    return (
        <div className="flex flex-wrap gap-x-2">
            <dt className="text-muted-foreground">{term}</dt>
            <dd>{children}</dd>
        </div>
    );
}

function PartyForm({
    party,
    registrationTypes,
    states,
    ownState,
    groups,
    limits,
    canManage,
    canManageWholeBusiness,
}: Props) {
    const { t } = useTrans();
    const creating = party === null;
    const [gstin, setGstin] = useState(party?.gstin ?? '');
    const [isCustomer, setIsCustomer] = useState(party?.is_customer ?? true);
    const [isSupplier, setIsSupplier] = useState(party?.is_supplier ?? false);
    // The registration someone chose, or the party already has. Until then
    // a new party follows the boxes ticked (most customers are consumers,
    // most suppliers registered), and is Regular once its GSTIN is typed.
    const [chosenType, setChosenType] = useState(
        party?.registration_type ?? null,
    );
    const [switched, setSwitched] = useState(false);
    const type =
        chosenType ??
        (isCustomer && !isSupplier && !isValidGstin(gstin)
            ? 'consumer'
            : 'regular');
    const registered =
        registrationTypes.find((option) => option.value === type)?.registered ??
        false;
    // A registered party's state is its GSTIN's first two digits.
    const gstinState = states.find(
        (state) => state.code === gstin.trim().slice(0, 2),
    );
    const form = creating ? storeParty.form() : updateParty.form(party.id);

    const typeGstin = (text: string) => {
        setGstin(text);

        // A valid GSTIN means a registered party: unregistered and
        // consumer become Regular; composition and SEZ stay.
        if (isValidGstin(text)) {
            if (!registered) {
                setChosenType(creating ? null : 'regular');
                setSwitched(true);
            }
        } else {
            setSwitched(false);
        }
    };

    return (
        <Form
            noValidate
            {...form}
            // A new party opens at the top of its page; a refused one stays
            // where it was, and FormErrors moves to the first error.
            options={{ preserveScroll: creating ? 'errors' : true }}
            className="grid gap-4 rounded-xl border p-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-4" disabled={!canManage}>
                    <legend className="text-base font-semibold">
                        {t('Party details')}
                    </legend>

                    <FormErrors errors={errors} />

                    <div className="grid gap-3 sm:grid-cols-2">
                        <FormField
                            id="party-name"
                            label={t('Name')}
                            error={errors.name}
                        >
                            <Input
                                id="party-name"
                                name="name"
                                required
                                maxLength={limits.name}
                                defaultValue={party?.name}
                                autoComplete="off"
                            />
                        </FormField>

                        <fieldset className="grid gap-2">
                            <legend className="text-sm font-medium">
                                {t('This party is a')}
                            </legend>
                            <div className="flex flex-wrap gap-4 text-sm">
                                <div className="flex items-center gap-2">
                                    <input
                                        id="party-customer"
                                        type="checkbox"
                                        name="is_customer"
                                        value="1"
                                        checked={isCustomer}
                                        onChange={(event) =>
                                            setIsCustomer(event.target.checked)
                                        }
                                    />
                                    <Label htmlFor="party-customer">
                                        {t('Customer')}
                                    </Label>
                                </div>
                                <div className="flex items-center gap-2">
                                    <input
                                        id="party-supplier"
                                        type="checkbox"
                                        name="is_supplier"
                                        value="1"
                                        checked={isSupplier}
                                        onChange={(event) =>
                                            setIsSupplier(event.target.checked)
                                        }
                                    />
                                    <Label htmlFor="party-supplier">
                                        {t('Supplier')}
                                    </Label>
                                </div>
                            </div>
                            <InputError
                                id="party-customer-error"
                                message={errors.is_customer}
                            />
                        </fieldset>
                    </div>

                    <fieldset className="grid gap-3 rounded-lg border p-3">
                        <legend className="px-1 text-sm font-semibold">
                            {t('GST')}
                        </legend>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <FormField
                                id="party-registration"
                                label={t('GST registration')}
                                error={errors.registration_type}
                            >
                                <select
                                    id="party-registration"
                                    name="registration_type"
                                    required
                                    className={selectClass}
                                    value={type}
                                    onChange={(event) => {
                                        setChosenType(event.target.value);
                                        setSwitched(false);
                                    }}
                                >
                                    {registrationTypes.map((option) => (
                                        <option
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </option>
                                    ))}
                                </select>
                                <p
                                    aria-live="polite"
                                    className="text-sm text-muted-foreground"
                                >
                                    {switched &&
                                        t(
                                            'Changed to Regular, because the party has a GSTIN.',
                                        )}
                                </p>
                            </FormField>

                            {type !== 'overseas' && (
                                <FormField
                                    id="party-gstin"
                                    label={
                                        registered
                                            ? t('GSTIN')
                                            : t('GSTIN (if registered)')
                                    }
                                    error={errors.gstin}
                                >
                                    <Input
                                        id="party-gstin"
                                        name="gstin"
                                        required={registered}
                                        maxLength={15}
                                        className="font-mono uppercase"
                                        value={gstin}
                                        onChange={(event) =>
                                            typeGstin(event.target.value)
                                        }
                                        autoComplete="off"
                                    />
                                </FormField>
                            )}

                            {registered ? (
                                <div className="grid gap-2">
                                    <p className="text-sm font-medium">
                                        {t('Place of supply')}
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        {gstinState !== undefined
                                            ? `${gstinState.code} ${gstinState.name}`
                                            : t(
                                                  'From the GSTIN’s first two digits.',
                                              )}
                                    </p>
                                </div>
                            ) : type === 'overseas' ? (
                                <div className="grid gap-2">
                                    <p className="text-sm font-medium">
                                        {t('Place of supply')}
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        {FOREIGN} {t('Foreign Country')}
                                    </p>
                                </div>
                            ) : (
                                <FormField
                                    id="party-state"
                                    label={t('State (place of supply)')}
                                    error={errors.state_code}
                                >
                                    <select
                                        id="party-state"
                                        name="state_code"
                                        className={selectClass}
                                        defaultValue={
                                            party !== null &&
                                            party.state_code !== FOREIGN
                                                ? party.state_code
                                                : (ownState ?? '')
                                        }
                                    >
                                        <option value="">
                                            {t('The business’s own state')}
                                        </option>
                                        {states.map((state) => (
                                            <option
                                                key={state.code}
                                                value={state.code}
                                            >
                                                {state.code} {state.name}
                                            </option>
                                        ))}
                                    </select>
                                </FormField>
                            )}
                        </div>
                    </fieldset>

                    {isCustomer && (
                        <FormField
                            id="party-group"
                            label={t('Customer group')}
                            error={errors.customer_group_id}
                        >
                            <select
                                id="party-group"
                                name="customer_group_id"
                                className={selectClass}
                                defaultValue={party?.customer_group_id ?? ''}
                            >
                                <option value="">{t('No group')}</option>
                                {groups.map((group) => (
                                    <option key={group.id} value={group.id}>
                                        {group.name}
                                    </option>
                                ))}
                            </select>
                        </FormField>
                    )}

                    <fieldset className="grid gap-3 rounded-lg border p-3">
                        <legend className="px-1 text-sm font-semibold">
                            {t('Contact')}
                        </legend>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <FormField
                                id="party-phone"
                                label={t('Phone')}
                                error={errors.phone}
                            >
                                <Input
                                    id="party-phone"
                                    name="phone"
                                    type="tel"
                                    inputMode="tel"
                                    maxLength={20}
                                    defaultValue={party?.phone ?? ''}
                                    autoComplete="off"
                                />
                            </FormField>
                            <FormField
                                id="party-email"
                                label={t('Email')}
                                error={errors.email}
                            >
                                <Input
                                    id="party-email"
                                    name="email"
                                    type="email"
                                    maxLength={limits.email}
                                    defaultValue={party?.email ?? ''}
                                    autoComplete="off"
                                />
                            </FormField>
                            <div className="sm:col-span-2">
                                <FormField
                                    id="party-address"
                                    label={t('Address')}
                                    error={errors.address}
                                >
                                    <textarea
                                        id="party-address"
                                        name="address"
                                        rows={2}
                                        maxLength={limits.address}
                                        className={textareaClass}
                                        defaultValue={party?.address ?? ''}
                                        autoComplete="off"
                                    />
                                </FormField>
                            </div>
                            <FormField
                                id="party-city"
                                label={t('City')}
                                error={errors.city}
                            >
                                <Input
                                    id="party-city"
                                    name="city"
                                    maxLength={limits.city}
                                    defaultValue={party?.city ?? ''}
                                    autoComplete="off"
                                />
                            </FormField>
                            {type !== 'overseas' && (
                                <FormField
                                    id="party-pin"
                                    label={t('PIN code')}
                                    error={errors.pin_code}
                                >
                                    <Input
                                        id="party-pin"
                                        name="pin_code"
                                        inputMode="numeric"
                                        maxLength={7}
                                        defaultValue={party?.pin_code ?? ''}
                                        autoComplete="off"
                                    />
                                </FormField>
                            )}
                        </div>
                    </fieldset>

                    <fieldset
                        className="grid gap-3 rounded-lg border p-3"
                        disabled={!canManageWholeBusiness}
                    >
                        <legend className="px-1 text-sm font-semibold">
                            {t('Credit')}
                        </legend>
                        <p className="text-sm text-muted-foreground">
                            {canManageWholeBusiness
                                ? t(
                                      'Stored now; billing checks them from a later update.',
                                  )
                                : t(
                                      'Changing credit needs “Add and change customers and suppliers” for the whole business.',
                                  )}
                        </p>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <FormField
                                id="party-credit-limit"
                                label={t('Credit limit (₹)')}
                                error={errors.credit_limit}
                            >
                                <Input
                                    id="party-credit-limit"
                                    name="credit_limit"
                                    inputMode="decimal"
                                    maxLength={20}
                                    defaultValue={party?.credit_limit ?? ''}
                                />
                            </FormField>
                            <FormField
                                id="party-credit-days"
                                label={t('Credit days')}
                                error={errors.credit_days}
                            >
                                <Input
                                    id="party-credit-days"
                                    name="credit_days"
                                    type="number"
                                    min={0}
                                    max={limits.creditDays}
                                    step={1}
                                    defaultValue={party?.credit_days ?? ''}
                                />
                            </FormField>
                        </div>
                    </fieldset>

                    {canManage && (
                        <div>
                            <Button type="submit" disabled={processing}>
                                {creating ? t('Add the party') : t('Save')}
                            </Button>
                        </div>
                    )}
                </fieldset>
            )}
        </Form>
    );
}
