import { Form, Link, router } from '@inertiajs/react';
import { useId, useState } from 'react';
import type { BranchOption } from '@/components/branch-picker';
import BranchPicker from '@/components/branch-picker';
import DateField from '@/components/date-field';
import FormErrors from '@/components/form-errors';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCalendarDate, formatDateTime } from '@/lib/dates';
import { useTrans } from '@/lib/i18n';
import { jsonCall } from '@/lib/json';
import { formatRupees } from '@/lib/money';
import { selectClass } from '@/lib/select';
import {
    creditNotes,
    customers as customersRoute,
    index,
} from '@/routes/bills';
import CounterBillsNotice from '@/components/counter-bills-notice';
import type { BillListData, ReviewFlag } from './bill-types';
import { FLAG_LABELS } from './bill-types';

// Counts in Indian grouping (1,00,000), whatever the reader's language.
const COUNT = new Intl.NumberFormat('en-IN');

/** The invoices' or credit notes' list: the same shape. */
type ListRoute = typeof index | typeof creditNotes;

type Found = {
    id: string;
    name: string;
    gstin: string | null;
    phone: string | null;
    archived: boolean;
};

/** The list's query as it stands, with `changes` applied; empty values left out. */
export function listQuery(
    list: BillListData<unknown>,
    changes: Record<string, string | null> = {},
): Record<string, string> {
    const all: Record<string, string | null> = {
        branch: list.branch_id,
        ...list.filters,
        ...changes,
    };

    return Object.fromEntries(
        Object.entries(all).filter(
            (entry): entry is [string, string] =>
                entry[1] !== null && entry[1] !== '',
        ),
    );
}

/**
 * The filters above a list of bills or credit notes (ADR 0043, S8): the
 * branch, the days, then counter, shift, kind, payment or refund mode,
 * review flags, and a customer. A customer is found by phone or GSTIN in
 * a POST, so the number stays out of the URL, history and access logs;
 * the list's URL carries only the customer's ID.
 */
export default function BillFilters({
    idPrefix,
    branches,
    list,
    route,
    kinds,
    modes,
    flags,
    noun,
}: {
    idPrefix: string;
    branches: BranchOption[];
    list: BillListData<unknown>;
    route: ListRoute;
    kinds: Record<string, string>;
    modes: Record<string, string>;
    flags: string[];
    /** "Bills" or "Credit notes", for the totals. */
    noun: string;
}) {
    const { t, locale } = useTrans();
    const counterName = (id: string) =>
        list.counters.find((one) => one.id === id)?.name ?? '';

    return (
        <>
            <BranchPicker
                branches={branches}
                current={list.branch_id}
                href={(id) => route.url({ query: { branch: id } })}
            />
            <Form
                noValidate
                {...route.form()}
                className="flex flex-wrap items-end gap-4"
            >
                {({ processing, errors: posted }) => {
                    // What the list refused in the address, until the form is sent.
                    const errors: Partial<Record<string, string>> = {
                        ...list.refused,
                        ...posted,
                    };

                    return (
                        <>
                            {/* Above the filters, full width: never beside From. */}
                            {Object.values(errors).some(Boolean) && (
                                <div className="basis-full">
                                    <FormErrors errors={errors} />
                                </div>
                            )}
                            <input
                                type="hidden"
                                name="branch"
                                value={list.branch_id}
                            />
                            <input
                                type="hidden"
                                name="customer"
                                value={list.filters.customer ?? ''}
                            />
                            <DateField
                                id={`${idPrefix}-from`}
                                name="from"
                                label={t('From')}
                                defaultValue={list.filters.from}
                                shown={(date) => t('From :date', { date })}
                                error={errors.from}
                            />
                            <DateField
                                id={`${idPrefix}-to`}
                                name="to"
                                label={t('To')}
                                defaultValue={list.filters.to}
                                shown={(date) =>
                                    t('Up to and including :date', { date })
                                }
                                error={errors.to}
                            />
                            <Choice
                                id={`${idPrefix}-counter`}
                                name="counter"
                                label={t('Counter')}
                                every={t('Every counter')}
                                value={list.filters.counter}
                                options={list.counters.map((one) => [
                                    one.id,
                                    one.name,
                                ])}
                                error={errors.counter}
                            />
                            <Choice
                                id={`${idPrefix}-shift`}
                                name="shift"
                                label={t('Shift')}
                                every={t('Every shift')}
                                value={list.filters.shift}
                                options={list.shifts.map((one) => [
                                    one.id,
                                    t(':counter · :when · :who', {
                                        counter: counterName(one.counter_id),
                                        when: formatDateTime(
                                            one.opened_at,
                                            locale,
                                        ),
                                        who: one.opened_by,
                                    }),
                                ])}
                                error={errors.shift}
                            />
                            <Choice
                                id={`${idPrefix}-kind`}
                                name="kind"
                                label={t('Document')}
                                every={t('Every kind')}
                                value={list.filters.kind}
                                options={Object.entries(kinds).map(
                                    ([key, label]) => [key, t(label)],
                                )}
                                error={errors.kind}
                            />
                            <Choice
                                id={`${idPrefix}-mode`}
                                name="mode"
                                label={t('Paid by')}
                                every={t('Every way')}
                                value={list.filters.mode}
                                options={Object.entries(modes).map(
                                    ([key, label]) => [key, t(label)],
                                )}
                                error={errors.mode}
                            />
                            <Choice
                                id={`${idPrefix}-flag`}
                                name="flag"
                                label={t('Review')}
                                every={t('Everything')}
                                value={list.filters.flag}
                                options={flags.map((key) => [
                                    key,
                                    t(FLAG_LABELS[key] ?? key),
                                ])}
                                error={errors.flag}
                            />
                            <div className="pb-7">
                                <Button type="submit" disabled={processing}>
                                    {t('Show')}
                                </Button>
                            </div>
                        </>
                    );
                }}
            </Form>
            <CustomerFilter idPrefix={idPrefix} list={list} route={route} />
            <CounterBillsNotice bills={list.counter_bills} />
            <dl className="flex flex-wrap gap-x-8 gap-y-2 rounded-xl border p-4 text-sm">
                <div>
                    <dt className="text-muted-foreground">{noun}</dt>
                    <dd className="text-lg font-semibold tabular-nums">
                        {COUNT.format(list.count)}
                    </dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">{t('Total (₹)')}</dt>
                    <dd className="text-lg font-semibold tabular-nums">
                        {formatRupees(list.total_paise)}
                    </dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">{t('Days')}</dt>
                    <dd className="text-lg font-semibold">
                        {list.filters.from === list.filters.to
                            ? formatCalendarDate(list.filters.from, locale)
                            : t(':from to :to', {
                                  from: formatCalendarDate(
                                      list.filters.from,
                                      locale,
                                  ),
                                  to: formatCalendarDate(
                                      list.filters.to,
                                      locale,
                                  ),
                              })}
                    </dd>
                </div>
            </dl>
        </>
    );
}

function Choice({
    id,
    name,
    label,
    every,
    value,
    options,
    error,
}: {
    id: string;
    name: string;
    label: string;
    every: string;
    value: string | null;
    options: [string, string][];
    error?: string;
}) {
    return (
        <div className="grid gap-2 pb-7">
            <Label htmlFor={id}>{label}</Label>
            <select
                id={id}
                name={name}
                defaultValue={value ?? ''}
                className={selectClass}
                aria-describedby={
                    error === undefined ? undefined : `${id}-error`
                }
            >
                <option value="">{every}</option>
                {options.map(([key, shown]) => (
                    <option key={key} value={key}>
                        {shown}
                    </option>
                ))}
            </select>
            <InputError id={`${id}-error`} message={error} />
        </div>
    );
}

/**
 * The customer filter: the chosen customer, or a lookup by phone or GSTIN.
 * Its own form, so the number typed is never part of the list's query.
 */
function CustomerFilter({
    idPrefix,
    list,
    route,
}: {
    idPrefix: string;
    list: BillListData<unknown>;
    route: ListRoute;
}) {
    const { t } = useTrans();
    const id = useId();
    const [search, setSearch] = useState('');
    const [found, setFound] = useState<Found[] | null>(null);
    const [error, setError] = useState<string | undefined>(undefined);
    const [busy, setBusy] = useState(false);
    const go = (customer: string | null) =>
        router.get(
            route.url({
                query: listQuery(list, { customer, after: null }),
            }),
        );

    if (list.customer !== null) {
        return (
            <p className="flex flex-wrap items-center gap-2 text-sm">
                <span>
                    {t('Customer: :name', { name: list.customer.name })}
                    {list.customer.gstin !== null &&
                        ` (${list.customer.gstin})`}
                </span>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => go(null)}
                >
                    {t('Every customer')}
                </Button>
            </p>
        );
    }

    const find = async () => {
        setBusy(true);
        setError(undefined);

        try {
            const answer = await jsonCall<{
                customers?: Found[];
                errors?: Record<string, string>;
            }>(customersRoute.url(), {
                method: 'POST',
                body: { q: search },
                accept: [422],
            });

            if (answer.data.errors !== undefined) {
                setError(answer.data.errors.q);
                setFound(null);

                return;
            }

            setFound(answer.data.customers ?? []);
        } catch {
            setError(t('Customers couldn’t be looked up. Try again.'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <form
            noValidate
            className="grid max-w-xl gap-2"
            onSubmit={(event) => {
                event.preventDefault();
                void find();
            }}
        >
            <Label htmlFor={`${idPrefix}-customer-search`}>
                {t('Customer’s phone or GSTIN')}
            </Label>
            <div className="flex gap-2">
                <Input
                    id={`${idPrefix}-customer-search`}
                    inputMode="text"
                    autoComplete="off"
                    value={search}
                    aria-invalid={error !== undefined}
                    aria-describedby={
                        error === undefined
                            ? undefined
                            : `${idPrefix}-customer-search-error`
                    }
                    onChange={(event) => setSearch(event.target.value)}
                />
                <Button type="submit" variant="secondary" disabled={busy}>
                    {t('Find')}
                </Button>
            </div>
            <InputError
                id={`${idPrefix}-customer-search-error`}
                message={error}
            />
            <div role="status" id={id} className="text-sm">
                {found !== null && found.length === 0 && (
                    <p>{t('No customer has that phone number or GSTIN.')}</p>
                )}
            </div>
            {found !== null && found.length > 0 && (
                <ul aria-labelledby={id} className="grid gap-1">
                    {found.map((one) => (
                        <li key={one.id}>
                            <Button
                                type="button"
                                variant="outline"
                                className="h-auto w-full justify-start gap-2 py-2 text-left"
                                onClick={() => go(one.id)}
                            >
                                <span className="font-medium">{one.name}</span>
                                {one.gstin !== null && <span>{one.gstin}</span>}
                                {one.phone !== null && <span>{one.phone}</span>}
                                {one.archived && (
                                    <Badge variant="secondary">
                                        {t('Archived')}
                                    </Badge>
                                )}
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
        </form>
    );
}

/** A document's review flags as badges; a missing cost once corrected says when. */
export function ReviewBadges({ flags }: { flags: ReviewFlag[] }) {
    const { t, locale } = useTrans();

    return (
        <>
            {flags.map((one) => (
                <Badge key={one.flag} variant="outline">
                    {one.corrected_on === null
                        ? t(FLAG_LABELS[one.flag] ?? one.flag)
                        : t(':flag, cost corrected :date', {
                              flag: t(FLAG_LABELS[one.flag] ?? one.flag),
                              date: formatCalendarDate(
                                  one.corrected_on,
                                  locale,
                              ),
                          })}
                </Badge>
            ))}
        </>
    );
}

/** First page and next page links under a list. */
export function ListPages({
    list,
    route,
    label,
}: {
    list: BillListData<unknown>;
    route: ListRoute;
    label: string;
}) {
    const { t } = useTrans();

    if (list.first && list.next === null) {
        return null;
    }

    return (
        <nav aria-label={label} className="flex gap-3 text-sm">
            {!list.first && (
                <Link
                    href={route.url({ query: listQuery(list) })}
                    className="underline underline-offset-4"
                >
                    {t('First page')}
                </Link>
            )}
            {list.next !== null && (
                <Link
                    href={route.url({
                        query: listQuery(list, { after: list.next }),
                    })}
                    className="underline underline-offset-4"
                >
                    {t('Next page')}
                </Link>
            )}
        </nav>
    );
}
