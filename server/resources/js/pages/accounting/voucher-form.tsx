import { EmptyState } from '@local-pos/ui';
import { Form, Head, router } from '@inertiajs/react';
import { NotebookPen } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import type { CompanyOption } from '@/components/company-picker';
import CompanyPicker from '@/components/company-picker';
import DateField from '@/components/date-field';
import FormErrors from '@/components/form-errors';
import FormField from '@/components/form-field';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees, rupeesToPaise } from '@/lib/money';
import {
    create as createJournal,
    store as storeJournal,
} from '@/routes/journals';
import {
    create as createOpening,
    store as storeOpening,
} from '@/routes/opening-balances';
import { index } from '@/routes/vouchers';

type PartyKind = 'customer' | 'supplier';

type Book = {
    company_id: string;
    begin_on: string | null;
    locked_through: string | null;
    today: string;
    has_postings: boolean;
    accounts: {
        id: string;
        name: string;
        group: string;
        party: PartyKind | null;
    }[];
};

type PartyLookup = {
    search: string;
    kind: PartyKind;
    parties: { id: string; name: string; gstin: string | null }[];
};

type Props = {
    kind: 'journal' | 'opening';
    companies: CompanyOption[];
    book: Book | null;
    entryId: string;
    partyLookup?: PartyLookup;
};

type Line = {
    key: number;
    accountId: string;
    partyId: string;
    partyName: string;
    debit: string;
    credit: string;
};

const MAX_LINES = 500;

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

const textareaClass =
    'min-h-20 w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

function blankLine(key: number): Line {
    return {
        key,
        accountId: '',
        partyId: '',
        partyName: '',
        debit: '',
        credit: '',
    };
}

/** Paise typed so far: an amount that isn't one yet counts as nothing. */
function paiseOf(text: string): number {
    return text.trim() === '' ? 0 : (rupeesToPaise(text) ?? 0);
}

/**
 * A journal, or a company's opening balances (ADR 0031 §5). Each line is
 * a debit or a credit to one account; customers and suppliers lines name
 * the party. A journal's debits and credits must be equal; whatever opening
 * balances don't balance goes to the opening difference account.
 */
export default function VoucherFormPage({
    kind,
    companies,
    book,
    entryId,
    partyLookup,
}: Props) {
    const { t } = useTrans();
    const title = kind === 'opening' ? t('Opening balances') : t('New journal');

    return (
        <>
            <Head title={title} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={title}
                    description={
                        kind === 'opening'
                            ? t(
                                  'What each asset and liability held on the day the books begin. Customers and suppliers are entered one by one.',
                              )
                            : t(
                                  'Debits and credits must be equal. Once posted, a journal can’t be edited: it can be reversed.',
                              )
                    }
                />
                <CompanyPicker
                    companies={companies}
                    current={book?.company_id ?? null}
                    href={(id) =>
                        (kind === 'opening'
                            ? createOpening
                            : createJournal
                        ).url({
                            query: { company: id },
                        })
                    }
                />
                {book === null || book.begin_on === null ? (
                    <EmptyState
                        icon={<NotebookPen />}
                        title={t('No books to post to')}
                        description={t(
                            'You need the permission to post at a company whose financial year is open.',
                        )}
                    />
                ) : (
                    <VoucherForm
                        key={book.company_id}
                        kind={kind}
                        book={book}
                        entryId={entryId}
                        partyLookup={partyLookup}
                    />
                )}
            </div>
        </>
    );
}

function VoucherForm({
    kind,
    book,
    entryId,
    partyLookup,
}: {
    kind: 'journal' | 'opening';
    book: Book;
    entryId: string;
    partyLookup?: PartyLookup;
}) {
    const { t, locale } = useTrans();
    const least = kind === 'opening' ? 1 : 2;
    // Kept for the form's life: sending it again posts it once.
    const [entry] = useState(entryId);
    const nextKey = useRef(least);
    const [lines, setLines] = useState<Line[]>(() =>
        Array.from({ length: least }, (_, i) => blankLine(i)),
    );
    const [searching, setSearching] = useState<number | null>(null);
    const lateId = useId();
    const accounts = new Map(book.accounts.map((a) => [a.id, a]));

    const debits = lines.reduce((sum, line) => sum + paiseOf(line.debit), 0);
    const credits = lines.reduce((sum, line) => sum + paiseOf(line.credit), 0);
    const difference = Math.abs(debits - credits);

    const change = (key: number, values: Partial<Line>) =>
        setLines((current) =>
            current.map((line) =>
                line.key === key ? { ...line, ...values } : line,
            ),
        );

    const findParties = (key: number, search: string, partyKind: PartyKind) => {
        setSearching(key);
        router.reload({
            only: ['partyLookup'],
            data: { party_search: search, party_kind: partyKind },
        });
    };

    const target = kind === 'opening' ? storeOpening : storeJournal;
    const lockedThrough = book.locked_through;

    return (
        <Form
            noValidate
            {...target.form()}
            options={{ preserveScroll: true, preserveState: true }}
            className="grid gap-6"
        >
            {({ processing, errors }) => (
                <>
                    <FormErrors errors={errors} />
                    <input
                        type="hidden"
                        name="company_id"
                        value={book.company_id}
                    />
                    <input type="hidden" name="entry_id" value={entry} />

                    {kind === 'opening' ? (
                        <p className="max-w-2xl text-sm">
                            {t(
                                'Dated :date, the day the books begin. That day can’t change once something is posted.',
                                {
                                    date: formatCalendarDate(
                                        book.begin_on,
                                        locale,
                                    ),
                                },
                            )}
                        </p>
                    ) : (
                        <div className="grid max-w-xl gap-3">
                            <DateField
                                id="document-date"
                                name="document_date"
                                label={t('Date')}
                                min={book.begin_on ?? undefined}
                                defaultValue={book.today}
                                shown={(date) => t('On :date', { date })}
                                error={errors.document_date}
                            />
                            {lockedThrough !== null && (
                                <div className="flex items-center gap-2">
                                    <input
                                        id={lateId}
                                        type="checkbox"
                                        name="first_open_day"
                                        value="1"
                                        className="size-4"
                                    />
                                    <label htmlFor={lateId} className="text-sm">
                                        {t(
                                            'The books are locked up to :date. If the date falls in that period, post it on the first open day (marked as reported late)',
                                            {
                                                date: formatCalendarDate(
                                                    lockedThrough,
                                                    locale,
                                                ),
                                            },
                                        )}
                                    </label>
                                </div>
                            )}
                        </div>
                    )}

                    <fieldset className="grid gap-3">
                        <legend className="mb-2 text-lg font-semibold">
                            {t('Lines')}
                        </legend>
                        <InputError id="lines-error" message={errors.lines} />
                        {lines.map((line, i) => (
                            <LineFields
                                key={line.key}
                                index={i}
                                line={line}
                                account={accounts.get(line.accountId) ?? null}
                                book={book}
                                errors={errors}
                                canRemove={lines.length > least}
                                lookup={
                                    searching === line.key
                                        ? (partyLookup ?? null)
                                        : null
                                }
                                onChange={(values) => change(line.key, values)}
                                onFind={(search, partyKind) =>
                                    findParties(line.key, search, partyKind)
                                }
                                onRemove={() =>
                                    setLines((current) =>
                                        current.filter(
                                            (other) => other.key !== line.key,
                                        ),
                                    )
                                }
                            />
                        ))}
                        <div>
                            <Button
                                type="button"
                                variant="secondary"
                                size="sm"
                                disabled={lines.length >= MAX_LINES}
                                onClick={() => {
                                    const key = nextKey.current++;
                                    setLines((current) => [
                                        ...current,
                                        blankLine(key),
                                    ]);
                                }}
                            >
                                {t('Add a line')}
                            </Button>
                        </div>
                    </fieldset>

                    <div role="status" className="grid max-w-xl gap-1 text-sm">
                        <p>
                            {t('Debits ₹:debits, credits ₹:credits', {
                                debits: formatRupees(debits),
                                credits: formatRupees(credits),
                            })}
                        </p>
                        {difference > 0 && (
                            <p className="font-medium">
                                {kind === 'opening'
                                    ? t(
                                          '₹:amount doesn’t balance and will go to the opening difference account.',
                                          { amount: formatRupees(difference) },
                                      )
                                    : t('They differ by ₹:amount.', {
                                          amount: formatRupees(difference),
                                      })}
                            </p>
                        )}
                    </div>

                    <FormField
                        id="narration"
                        label={t('Narration (optional)')}
                        error={errors.narration}
                    >
                        <textarea
                            id="narration"
                            name="narration"
                            maxLength={500}
                            className={textareaClass}
                        />
                    </FormField>

                    <div>
                        <Button type="submit" disabled={processing}>
                            {kind === 'opening'
                                ? t('Post the opening balances')
                                : t('Post the journal')}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

function LineFields({
    index,
    line,
    account,
    book,
    errors,
    canRemove,
    lookup,
    onChange,
    onFind,
    onRemove,
}: {
    index: number;
    line: Line;
    account: Book['accounts'][number] | null;
    book: Book;
    errors: Partial<Record<string, string>>;
    canRemove: boolean;
    lookup: PartyLookup | null;
    onChange: (values: Partial<Line>) => void;
    onFind: (search: string, kind: PartyKind) => void;
    onRemove: () => void;
}) {
    const { t } = useTrans();
    const [search, setSearch] = useState('');
    const prefix = `line-${line.key}`;
    const name = (field: string) => `lines[${index}][${field}]`;
    const error = (field: string) => errors[`lines.${index}.${field}`];
    const partyKind = account?.party ?? null;

    return (
        <div
            role="group"
            aria-label={t('Line :number', { number: index + 1 })}
            className="grid gap-3 rounded-xl border p-3 md:grid-cols-[2fr_1fr_1fr_auto] md:items-start"
        >
            <div className="grid gap-2">
                <Label htmlFor={`${prefix}-account`}>{t('Account')}</Label>
                <select
                    id={`${prefix}-account`}
                    name={name('account_id')}
                    value={line.accountId}
                    onChange={(event) =>
                        onChange({
                            accountId: event.target.value,
                            partyId: '',
                            partyName: '',
                        })
                    }
                    className={selectClass}
                >
                    <option value="">{t('Choose an account')}</option>
                    {book.accounts.map((option) => (
                        <option key={option.id} value={option.id}>
                            {t(':account (:group)', {
                                account: option.name,
                                group: option.group,
                            })}
                        </option>
                    ))}
                </select>
                <InputError
                    id={`${prefix}-account-error`}
                    message={error('account_id')}
                />

                {partyKind !== null && (
                    <div className="grid gap-2">
                        <input
                            type="hidden"
                            name={name('party_id')}
                            value={line.partyId}
                        />
                        <Label htmlFor={`${prefix}-party`}>
                            {partyKind === 'customer'
                                ? t('Customer')
                                : t('Supplier')}
                        </Label>
                        {line.partyId !== '' && (
                            <p className="text-sm font-medium">
                                {line.partyName}
                            </p>
                        )}
                        <div className="flex gap-2">
                            <Input
                                id={`${prefix}-party`}
                                data-field={`lines.${index}.party_id`}
                                value={search}
                                placeholder={t('Name, phone or GSTIN')}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter') {
                                        event.preventDefault();
                                        onFind(search, partyKind);
                                    }
                                }}
                            />
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => onFind(search, partyKind)}
                            >
                                {t('Find')}
                            </Button>
                        </div>
                        <InputError
                            id={`${prefix}-party-error`}
                            message={error('party_id')}
                        />
                        {lookup !== null && lookup.search === search && (
                            <ul
                                aria-label={t('Matching parties')}
                                className="grid gap-1"
                            >
                                {lookup.parties.length === 0 && (
                                    <li className="text-sm text-muted-foreground">
                                        {t('No match.')}
                                    </li>
                                )}
                                {lookup.parties.map((party) => (
                                    <li key={party.id}>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            aria-pressed={
                                                party.id === line.partyId
                                            }
                                            onClick={() =>
                                                onChange({
                                                    partyId: party.id,
                                                    partyName: party.name,
                                                })
                                            }
                                        >
                                            {party.gstin === null
                                                ? party.name
                                                : t(':name, GSTIN :gstin', {
                                                      name: party.name,
                                                      gstin: party.gstin,
                                                  })}
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                )}
            </div>

            <AmountField
                id={`${prefix}-debit`}
                name={name('debit')}
                label={t('Debit (₹)')}
                value={line.debit}
                error={error('debit')}
                onChange={(debit) => onChange({ debit })}
            />
            <AmountField
                id={`${prefix}-credit`}
                name={name('credit')}
                label={t('Credit (₹)')}
                value={line.credit}
                error={error('credit')}
                onChange={(credit) => onChange({ credit })}
            />

            <div className="md:pt-6">
                {canRemove && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={onRemove}
                    >
                        {t('Remove line :number', { number: index + 1 })}
                    </Button>
                )}
            </div>
        </div>
    );
}

function AmountField({
    id,
    name,
    label,
    value,
    error,
    onChange,
}: {
    id: string;
    name: string;
    label: string;
    value: string;
    error?: string;
    onChange: (value: string) => void;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                name={name}
                inputMode="decimal"
                autoComplete="off"
                value={value}
                onChange={(event) => onChange(event.target.value)}
                className="text-right tabular-nums"
            />
            <InputError id={`${id}-error`} message={error} />
        </div>
    );
}

VoucherFormPage.layout = {
    breadcrumbs: [{ title: tk('Vouchers'), href: index() }],
};
