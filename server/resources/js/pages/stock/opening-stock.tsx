import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link, router } from '@inertiajs/react';
import { Boxes } from 'lucide-react';
import { useRef, useState } from 'react';
import FormErrors from '@/components/form-errors';
import FormField from '@/components/form-field';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCalendarDate } from '@/lib/dates';
import type { Replacements } from '@/lib/i18n';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { costPerUnit, lineValue } from '@/lib/stock-value';
import { cn } from '@/lib/utils';
import { index as financialYears } from '@/routes/financial-years';
import { create, store } from '@/routes/opening-stock';
import { show } from '@/routes/vouchers';

type BranchOption = { id: string; name: string };

type Book = {
    branch_id: string;
    company: string;
    godown: string;
    begin_on: string | null;
    locked: boolean;
    /** Whether the viewer may unlock the books (financial_years.lock). */
    can_unlock: boolean;
    today: string;
    posted: {
        id: string;
        number: string;
        posting_date: string;
        items: number;
        value_paise: number | null;
        reversed: boolean;
        link: boolean;
    }[];
};

type FoundItem = {
    id: string;
    name: string;
    unit: string;
    decimals: number;
    variants: {
        id: string;
        label: string | null;
        sku: string | null;
        cost_paise: number | null;
        has_cost: boolean;
    }[];
    packs: { id: string; unit: string; factor: string }[];
};

type ItemLookup = { search: string; items: FoundItem[] };

type Props = {
    branches: BranchOption[];
    book: Book | null;
    canSeeCost: boolean;
    entryId: string;
    itemLookup?: ItemLookup;
};

type Line = {
    key: number;
    item: FoundItem;
    variant: FoundItem['variants'][number];
    quantity: string;
    packId: string;
    rate: string;
};

const MAX_LINES = 500;

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

const textareaClass =
    'min-h-20 w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * Stock → Opening stock (ADR 0032): what each item had in a branch's main
 * godown on the day the books begin, at cost. It posts Dr Stock, Cr
 * Difference in opening balances, and can be reversed like any voucher.
 */
export default function OpeningStockPage({
    branches,
    book,
    canSeeCost,
    entryId,
    itemLookup,
}: Props) {
    const { t, locale } = useTrans();
    // A new form, with the new entry ID, after each save.
    const [round, setRound] = useState(0);

    return (
        <>
            <Head title={t('Opening stock')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Opening stock')}
                    description={t(
                        'What each item had in stock on the day the books begin, at cost. It goes into the branch’s main godown.',
                    )}
                />
                <BranchPicker
                    branches={branches}
                    current={book?.branch_id ?? null}
                />
                {book === null ? (
                    <EmptyState
                        icon={<Boxes />}
                        title={t('No branch to enter stock for')}
                        description={t(
                            'You need the permission “:permission” at a branch.',
                            { permission: t('Adjust and transfer stock') },
                        )}
                    />
                ) : book.begin_on === null ? (
                    <EmptyState
                        icon={<Boxes />}
                        title={t('No books to enter stock in')}
                        description={t('Open a financial year first.')}
                    />
                ) : book.locked ? (
                    <div
                        role="status"
                        className="grid max-w-2xl gap-1 rounded-md border border-destructive px-3 py-2 text-sm font-medium text-destructive"
                    >
                        {book.can_unlock ? (
                            <>
                                <p>
                                    {t(
                                        'The books are locked on :date, the day they begin. Unlock them to enter opening stock.',
                                        {
                                            date: formatCalendarDate(
                                                book.begin_on,
                                                locale,
                                            ),
                                        },
                                    )}
                                </p>
                                <p>
                                    <Link
                                        href={financialYears()}
                                        className="underline underline-offset-4"
                                    >
                                        {t('Go to Financial years')}
                                    </Link>
                                </p>
                            </>
                        ) : (
                            <p>
                                {t(
                                    'The books are locked on :date, the day they begin. Ask an Admin to unlock them to enter opening stock.',
                                    {
                                        date: formatCalendarDate(
                                            book.begin_on,
                                            locale,
                                        ),
                                    },
                                )}
                            </p>
                        )}
                    </div>
                ) : (
                    <OpeningForm
                        key={`${book.branch_id}-${round}`}
                        book={book}
                        beginOn={book.begin_on}
                        canSeeCost={canSeeCost}
                        entryId={entryId}
                        itemLookup={itemLookup}
                        onSaved={() => setRound((n) => n + 1)}
                    />
                )}
                {book !== null && book.posted.length > 0 && (
                    <Posted book={book} />
                )}
            </div>
        </>
    );
}

function BranchPicker({
    branches,
    current,
}: {
    branches: BranchOption[];
    current: string | null;
}) {
    const { t } = useTrans();

    if (branches.length < 2) {
        return null;
    }

    return (
        <nav aria-label={t('Branch')}>
            <ul className="flex flex-wrap gap-2">
                {branches.map((branch) => (
                    <li key={branch.id}>
                        <Link
                            href={create.url({ query: { branch: branch.id } })}
                            aria-current={
                                branch.id === current ? 'page' : undefined
                            }
                            className={cn(
                                'inline-block rounded-md border px-3 py-1.5 text-sm hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none',
                                branch.id === current &&
                                    'border-primary font-semibold',
                            )}
                        >
                            {branch.name}
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}

function OpeningForm({
    book,
    beginOn,
    canSeeCost,
    entryId,
    itemLookup,
    onSaved,
}: {
    book: Book;
    beginOn: string;
    canSeeCost: boolean;
    entryId: string;
    itemLookup?: ItemLookup;
    onSaved: () => void;
}) {
    const { t, locale } = useTrans();
    // Kept for the form's life: sending it again saves it once.
    const [entry] = useState(entryId);
    const nextKey = useRef(0);
    const [lines, setLines] = useState<Line[]>([]);
    const [search, setSearch] = useState('');
    const [searched, setSearched] = useState<string | null>(null);

    const find = () => {
        const text = search.trim();

        if (text === '') {
            return;
        }

        setSearched(text);
        router.reload({
            only: ['itemLookup'],
            data: { branch: book.branch_id, item_search: text },
        });
    };

    const add = (item: FoundItem, variant: FoundItem['variants'][number]) => {
        const key = nextKey.current++;
        setLines((current) =>
            current.length >= MAX_LINES
                ? current
                : [
                      ...current,
                      {
                          key,
                          item,
                          variant,
                          quantity: '',
                          packId: '',
                          rate: '',
                      },
                  ],
        );
    };

    const change = (key: number, values: Partial<Line>) =>
        setLines((current) =>
            current.map((line) =>
                line.key === key ? { ...line, ...values } : line,
            ),
        );

    const found =
        itemLookup !== undefined && itemLookup.search === searched
            ? itemLookup.items
            : null;

    return (
        <Form
            noValidate
            {...store.form()}
            options={{ preserveScroll: true, preserveState: true }}
            onSuccess={onSaved}
            className="grid gap-6"
        >
            {({ processing, errors }) => (
                <>
                    <FormErrors errors={errors} />
                    <input
                        type="hidden"
                        name="branch_id"
                        value={book.branch_id}
                    />
                    <input type="hidden" name="entry_id" value={entry} />

                    <p className="max-w-2xl text-sm">
                        {t(
                            'Dated :date, the day the books of :company begin, in :godown.',
                            {
                                date: formatCalendarDate(beginOn, locale),
                                company: book.company,
                                godown: book.godown,
                            },
                        )}
                    </p>

                    <div className="grid max-w-xl gap-2">
                        <Label htmlFor="item-search">{t('Find an item')}</Label>
                        <div className="flex gap-2">
                            <Input
                                id="item-search"
                                value={search}
                                maxLength={60}
                                autoComplete="off"
                                placeholder={t('Name, barcode or SKU')}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter') {
                                        event.preventDefault();
                                        find();
                                    }
                                }}
                            />
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={find}
                            >
                                {t('Find')}
                            </Button>
                        </div>
                        {found !== null && (
                            <ul
                                aria-label={t('Matching items')}
                                className="grid gap-1"
                            >
                                {found.length === 0 && (
                                    <li className="text-sm text-muted-foreground">
                                        {t('No match.')}
                                    </li>
                                )}
                                {found.flatMap((item) =>
                                    item.variants.map((variant) => (
                                        <li
                                            key={variant.id}
                                            className="flex flex-wrap items-center gap-x-2"
                                        >
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                aria-describedby={`found-${variant.id}`}
                                                disabled={
                                                    lines.length >= MAX_LINES
                                                }
                                                onClick={() =>
                                                    add(item, variant)
                                                }
                                            >
                                                {t('Add :item', {
                                                    item: itemName(
                                                        item,
                                                        variant,
                                                    ),
                                                })}
                                            </Button>
                                            <span
                                                id={`found-${variant.id}`}
                                                className="text-sm text-muted-foreground"
                                            >
                                                {foundDetails(
                                                    item,
                                                    variant,
                                                    canSeeCost,
                                                    t,
                                                )}
                                            </span>
                                        </li>
                                    )),
                                )}
                            </ul>
                        )}
                    </div>

                    <fieldset className="grid gap-3">
                        <legend className="mb-2 text-lg font-semibold">
                            {t('Items')}
                        </legend>
                        <InputError id="lines-error" message={errors.lines} />
                        {lines.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Find an item above and add it. Add as many as you like, up to 500.',
                                )}
                            </p>
                        )}
                        {lines.map((line, i) => (
                            <LineFields
                                key={line.key}
                                index={i}
                                line={line}
                                canSeeCost={canSeeCost}
                                errors={errors}
                                onChange={(values) => change(line.key, values)}
                                onRemove={() =>
                                    setLines((current) =>
                                        current.filter(
                                            (other) => other.key !== line.key,
                                        ),
                                    )
                                }
                            />
                        ))}
                    </fieldset>

                    {canSeeCost && lines.length > 0 && <Total lines={lines} />}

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
                            {t('Save the opening stock')}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

/** "Counted in kg · SKU RICE-1 · Saved cost ₹90 per kg": tells similar names apart. */
function foundDetails(
    item: FoundItem,
    variant: FoundItem['variants'][number],
    canSeeCost: boolean,
    t: (text: string, replace?: Replacements) => string,
): string {
    const parts = [t('Counted in :unit', { unit: item.unit })];

    if (variant.sku !== null) {
        parts.push(t('SKU :sku', { sku: variant.sku }));
    }

    if (canSeeCost) {
        parts.push(
            variant.cost_paise !== null && variant.cost_paise > 0
                ? t('Saved cost ₹:amount per :unit', {
                      amount: formatRupees(variant.cost_paise),
                      unit: item.unit,
                  })
                : t('No saved cost'),
        );
    }

    return parts.join(' · ');
}

/** The line's value as the server will work it out, for display. */
function valueOf(line: Line): number | null {
    const pack = line.item.packs.find((one) => one.id === line.packId);

    return lineValue({
        quantity: line.quantity,
        factor: pack?.factor ?? null,
        rate: line.rate,
        costPaise: line.variant.cost_paise,
    });
}

/** The total of the lines worked out so far (costs visible only). */
function Total({ lines }: { lines: Line[] }) {
    const { t } = useTrans();
    const values = lines.map(valueOf);
    const total = values.reduce<number>((sum, value) => sum + (value ?? 0), 0);
    const missing = values.filter((value) => value === null).length;

    return (
        <div role="status" className="grid max-w-xl gap-1 text-sm">
            <p className="font-medium">
                {t('Total ₹:amount', { amount: formatRupees(total) })}
            </p>
            {missing > 0 && (
                <p className="text-muted-foreground">
                    {t(
                        ':count line(s) not counted yet: enter a quantity, and a rate where there is no saved cost.',
                        { count: missing },
                    )}
                </p>
            )}
        </div>
    );
}

function itemName(
    item: FoundItem,
    variant: FoundItem['variants'][number],
): string {
    return variant.label === null
        ? item.name
        : `${item.name} (${variant.label})`;
}

function LineFields({
    index,
    line,
    canSeeCost,
    errors,
    onChange,
    onRemove,
}: {
    index: number;
    line: Line;
    canSeeCost: boolean;
    errors: Partial<Record<string, string>>;
    onChange: (values: Partial<Line>) => void;
    onRemove: () => void;
}) {
    const { t } = useTrans();
    const prefix = `stock-line-${line.key}`;
    const name = (field: string) => `lines[${index}][${field}]`;
    const error = (field: string) => errors[`lines.${index}.${field}`];
    const pack = line.item.packs.find((one) => one.id === line.packId);
    const unit = pack === undefined ? line.item.unit : pack.unit;
    const saved = costPerUnit(line.variant.cost_paise, pack?.factor ?? null);
    const value = valueOf(line);

    return (
        <div
            role="group"
            aria-label={t('Line :number', { number: index + 1 })}
            className="grid gap-3 rounded-xl border p-3 md:grid-cols-[2fr_1fr_1fr_1fr_auto] md:items-start"
        >
            <div className="grid gap-1 text-sm">
                <input
                    type="hidden"
                    name={name('variant_id')}
                    value={line.variant.id}
                />
                <span className="font-medium">
                    {itemName(line.item, line.variant)}
                </span>
                {line.variant.sku !== null && (
                    <span className="text-muted-foreground">
                        {t('SKU :sku', { sku: line.variant.sku })}
                    </span>
                )}
                {!canSeeCost && (
                    <span
                        className={cn(
                            !line.variant.has_cost &&
                                'font-medium text-destructive',
                        )}
                    >
                        {line.variant.has_cost
                            ? t('At its saved cost.')
                            : t(
                                  'No saved cost: ask someone who can see costs to enter its rate.',
                              )}
                    </span>
                )}
                <InputError
                    id={`${prefix}-remove-error`}
                    message={error('variant_id')}
                />
            </div>

            <div className="grid gap-2">
                <Label htmlFor={`${prefix}-quantity`}>{t('Quantity')}</Label>
                <Input
                    id={`${prefix}-quantity`}
                    name={name('quantity')}
                    inputMode="decimal"
                    autoComplete="off"
                    value={line.quantity}
                    onChange={(event) =>
                        onChange({ quantity: event.target.value })
                    }
                    className="text-right tabular-nums"
                />
                <InputError
                    id={`${prefix}-quantity-error`}
                    message={error('quantity')}
                />
            </div>

            <div className="grid gap-2">
                <Label htmlFor={`${prefix}-unit`}>{t('Unit')}</Label>
                <select
                    id={`${prefix}-unit`}
                    name={name('pack_id')}
                    value={line.packId}
                    onChange={(event) =>
                        onChange({ packId: event.target.value })
                    }
                    className={selectClass}
                >
                    <option value="">{line.item.unit}</option>
                    {line.item.packs.map((one) => (
                        <option key={one.id} value={one.id}>
                            {t(':unit of :factor :base', {
                                unit: one.unit,
                                factor: one.factor,
                                base: line.item.unit,
                            })}
                        </option>
                    ))}
                </select>
                <InputError
                    id={`${prefix}-unit-error`}
                    message={error('pack_id')}
                />
            </div>

            {canSeeCost ? (
                <div className="grid gap-2">
                    <Label htmlFor={`${prefix}-rate`}>
                        {t('Rate (₹ per :unit)', { unit })}
                    </Label>
                    <Input
                        id={`${prefix}-rate`}
                        name={name('rate')}
                        inputMode="decimal"
                        autoComplete="off"
                        value={line.rate}
                        placeholder={
                            saved === null ? undefined : formatRupees(saved)
                        }
                        onChange={(event) =>
                            onChange({ rate: event.target.value })
                        }
                        className="text-right tabular-nums"
                    />
                    <InputError
                        id={`${prefix}-rate-error`}
                        message={error('rate')}
                    />
                    {!line.variant.has_cost && line.rate.trim() === '' && (
                        <p className="text-sm font-medium text-destructive">
                            {t('No saved cost: enter a rate')}
                        </p>
                    )}
                    {value !== null && (
                        <p className="text-sm tabular-nums">
                            {t('Value ₹:amount', {
                                amount: formatRupees(value),
                            })}
                        </p>
                    )}
                </div>
            ) : (
                <div className="hidden md:block" />
            )}

            <div className="md:pt-6">
                <Button
                    id={`${prefix}-remove`}
                    type="button"
                    variant="ghost"
                    size="sm"
                    data-field={`lines.${index}.variant_id`}
                    onClick={onRemove}
                >
                    {t('Remove line :number', { number: index + 1 })}
                </Button>
            </div>
        </div>
    );
}

function Posted({ book }: { book: Book }) {
    const { t, locale } = useTrans();
    const showValue = book.posted.some((entry) => entry.value_paise !== null);

    return (
        <section className="grid gap-2">
            <h2 className="text-base font-semibold">
                {t('Opening stock entered in :company', {
                    company: book.company,
                })}
            </h2>
            <div className="overflow-x-auto rounded-xl border">
                <table className="w-full text-left text-sm">
                    <thead className="bg-muted text-muted-foreground">
                        <tr>
                            <th scope="col" className="px-3 py-2 font-medium">
                                {t('Number')}
                            </th>
                            <th
                                scope="col"
                                className="hidden px-3 py-2 font-medium sm:table-cell"
                            >
                                {t('Date')}
                            </th>
                            <th
                                scope="col"
                                className="px-3 py-2 text-right font-medium"
                            >
                                {t('Lines')}
                            </th>
                            {showValue && (
                                <th
                                    scope="col"
                                    className="px-3 py-2 text-right font-medium"
                                >
                                    {t('Value (₹)')}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {book.posted.map((entry) => (
                            <tr key={entry.id} className="border-t">
                                <td className="px-3 py-2">
                                    <span className="flex flex-wrap items-center gap-2">
                                        {entry.link ? (
                                            <Link
                                                href={show.url(entry.id)}
                                                className="underline-offset-4 hover:underline"
                                            >
                                                {entry.number}
                                            </Link>
                                        ) : (
                                            entry.number
                                        )}
                                        {entry.reversed && (
                                            <Badge variant="outline">
                                                {t('Reversed')}
                                            </Badge>
                                        )}
                                    </span>
                                </td>
                                <td className="hidden px-3 py-2 sm:table-cell">
                                    {formatCalendarDate(
                                        entry.posting_date,
                                        locale,
                                    )}
                                </td>
                                <td className="px-3 py-2 text-right tabular-nums">
                                    {entry.items}
                                </td>
                                {showValue && (
                                    <td className="px-3 py-2 text-right tabular-nums">
                                        {entry.value_paise === null
                                            ? ''
                                            : formatRupees(entry.value_paise)}
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

OpeningStockPage.layout = {
    breadcrumbs: [{ title: tk('Opening stock'), href: create() }],
};
