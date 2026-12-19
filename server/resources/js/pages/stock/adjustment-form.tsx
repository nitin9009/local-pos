import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { ClipboardPen } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import type { BranchOption } from '@/components/branch-picker';
import BranchPicker from '@/components/branch-picker';
import DateField from '@/components/date-field';
import FormErrors from '@/components/form-errors';
import FormField from '@/components/form-field';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import type {
    FoundItem,
    FoundVariant,
    ItemLookup,
} from '@/components/stock/item-finder';
import ItemFinder, { itemName } from '@/components/stock/item-finder';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import {
    formatQuantity,
    fromThousandths,
    signedThousandths,
} from '@/lib/quantity';
import { lineValue, ratioHalfUp, thousandths } from '@/lib/stock-value';
import { cn } from '@/lib/utils';
import { index, create, store } from '@/routes/stock-adjustments';

type Book = {
    branch_id: string;
    company: string;
    godown: string;
    begin_on: string | null;
    locked_through: string | null;
    today: string;
    /** Whether quantities on hand may be shown (stock.view at the branch). */
    can_view_stock: boolean;
};

export type Reason = { key: string; label: string; out: boolean; itc: boolean };

/** A variant found, with what the branch has of it today. */
type Variant = FoundVariant & {
    /** In the base unit; null without stock.view at the branch. */
    on_hand: string | null;
    /** Value on hand ÷ quantity, per base unit; only with cost visibility. */
    average_paise: number | null;
    /** How a line written off is valued: a rate is typed only when neither. */
    valued_by: 'average' | 'saved' | null;
    /**
     * How a line found is valued: below zero, what brings the stock up to
     * zero goes at the average it went out at, and any more as below.
     */
    valued_by_in: 'average' | 'saved' | 'below_zero' | null;
    /** What the stock below zero is worth; only with stock.view and cost visibility. */
    hole_paise: number | null;
};

type Props = {
    branches: BranchOption[];
    book: Book | null;
    reasons: Reason[];
    canSeeCost: boolean;
    entryId: string;
    itemLookup?: ItemLookup<Variant>;
};

type Line = {
    key: number;
    item: FoundItem<Variant>;
    variant: Variant;
    quantity: string;
    packId: string;
    rate: string;
};

/** A line writing off more than is on hand: thousandths of the base unit. */
type Shortfall = { onHand: number; below: number };

const MAX_LINES = 500;

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

const textareaClass =
    'min-h-20 w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * Stock → Adjust stock (ADR 0032): stock written off with a reason, or
 * found extra in a count, at a branch's main godown. Each line is valued
 * when saved, at the average cost of what is on hand, else the saved cost;
 * a rate is typed only where there is neither.
 */
export default function AdjustmentFormPage({
    branches,
    book,
    reasons,
    canSeeCost,
    entryId,
    itemLookup,
}: Props) {
    const { t } = useTrans();
    // A new form, with the new entry ID, after each save.
    const [round, setRound] = useState(0);

    return (
        <>
            <Head title={t('Adjust stock')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Adjust stock')}
                    description={t(
                        'Write off stock that was damaged, expired, lost or given away, or add stock found in a count. It is valued at the average cost of what is on hand.',
                    )}
                />
                <BranchPicker
                    branches={branches}
                    current={book?.branch_id ?? null}
                    href={(id) => create.url({ query: { branch: id } })}
                />
                {book === null ? (
                    <EmptyState
                        icon={<ClipboardPen />}
                        title={t('No branch to adjust stock at')}
                        description={t(
                            'You need the permission “:permission” at a branch.',
                            { permission: t('Adjust and transfer stock') },
                        )}
                    />
                ) : book.begin_on === null ? (
                    <EmptyState
                        icon={<ClipboardPen />}
                        title={t('No books to enter stock in')}
                        description={t('Open a financial year first.')}
                    />
                ) : (
                    <AdjustmentForm
                        key={`${book.branch_id}-${round}`}
                        book={book}
                        beginOn={book.begin_on}
                        reasons={reasons}
                        canSeeCost={canSeeCost}
                        entryId={entryId}
                        itemLookup={itemLookup}
                        onSaved={() => setRound((n) => n + 1)}
                    />
                )}
                <p className="text-sm">
                    <Link
                        href={index.url(
                            book === null
                                ? undefined
                                : { query: { branch: book.branch_id } },
                        )}
                        className="underline underline-offset-4"
                    >
                        {t('See the stock adjustments')}
                    </Link>
                </p>
            </div>
        </>
    );
}

function AdjustmentForm({
    book,
    beginOn,
    reasons,
    canSeeCost,
    entryId,
    itemLookup,
    onSaved,
}: {
    book: Book;
    beginOn: string;
    reasons: Reason[];
    canSeeCost: boolean;
    entryId: string;
    itemLookup?: ItemLookup<Variant>;
    onSaved: () => void;
}) {
    const { t, locale } = useTrans();
    // Kept for the form's life: sending it again saves it once.
    const [entry] = useState(entryId);
    const nextKey = useRef(0);
    const [lines, setLines] = useState<Line[]>([]);
    const [reason, setReason] = useState('');
    const lateId = useId();
    const belowId = useId();
    const chosen = reasons.find((one) => one.key === reason);
    // Valued as stock out until a reason says otherwise.
    const out = chosen?.out ?? true;
    const short =
        chosen?.out === true ? shortfalls(lines) : new Map<number, Shortfall>();

    const add = (item: FoundItem<Variant>, variant: Variant) => {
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
                        {t('In :godown of :company.', {
                            godown: book.godown,
                            company: book.company,
                        })}
                    </p>

                    <fieldset className="grid max-w-xl gap-2">
                        <legend className="mb-2 text-sm font-medium">
                            {t('Reason')}
                        </legend>
                        {reasons.map((one) => (
                            <div
                                key={one.key}
                                className="flex items-center gap-2"
                            >
                                <input
                                    id={`reason-${one.key}`}
                                    type="radio"
                                    name="reason"
                                    value={one.key}
                                    checked={reason === one.key}
                                    onChange={() => setReason(one.key)}
                                    aria-describedby="reason-error"
                                    className="size-4"
                                />
                                <label
                                    htmlFor={`reason-${one.key}`}
                                    className="text-sm"
                                >
                                    {one.label}
                                    <span className="text-muted-foreground">
                                        {' · '}
                                        {one.out
                                            ? t('takes stock out')
                                            : t('adds stock')}
                                    </span>
                                </label>
                            </div>
                        ))}
                        <InputError id="reason-error" message={errors.reason} />
                        {/* Always takes its room, so choosing a reason never
                            moves Find and the rest of the form down. */}
                        <p
                            aria-hidden={chosen?.itc !== true}
                            className={cn(
                                'text-sm text-muted-foreground',
                                chosen?.itc !== true && 'invisible',
                            )}
                        >
                            {t(
                                'Input tax credit on these goods may need reversing in GSTR-3B; check with your CA.',
                            )}
                        </p>
                    </fieldset>

                    <div className="grid max-w-xl gap-3">
                        <DateField
                            id="document-date"
                            name="document_date"
                            label={t('Date')}
                            min={beginOn}
                            max={book.today}
                            defaultValue={book.today}
                            shown={(date) => t('On :date', { date })}
                            error={errors.document_date}
                        />
                        {book.locked_through !== null && (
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
                                                book.locked_through,
                                                locale,
                                            ),
                                        },
                                    )}
                                </label>
                            </div>
                        )}
                    </div>

                    <ItemFinder
                        branchId={book.branch_id}
                        itemLookup={itemLookup}
                        canSeeCost={canSeeCost}
                        full={lines.length >= MAX_LINES}
                        onAdd={add}
                        details={(item, variant) =>
                            variant.on_hand === null
                                ? []
                                : [
                                      t('On hand :quantity', {
                                          quantity: formatQuantity(
                                              variant.on_hand,
                                              item.unit,
                                              item.per_unit,
                                          ),
                                      }),
                                  ]
                        }
                    />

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
                                out={out}
                                shortfall={short.get(line.key)}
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

                    <FormField
                        id="note"
                        label={
                            reason === 'other'
                                ? t('Note (say why)')
                                : t('Note (optional)')
                        }
                        error={errors.note}
                    >
                        <textarea
                            id="note"
                            name="note"
                            maxLength={500}
                            required={reason === 'other'}
                            className={textareaClass}
                        />
                    </FormField>

                    {(short.size > 0 || errors.below_zero !== undefined) && (
                        <div className="grid max-w-xl gap-1">
                            <div className="flex items-center gap-2">
                                <input
                                    id={belowId}
                                    type="checkbox"
                                    name="below_zero"
                                    value="1"
                                    aria-describedby={`${belowId}-error`}
                                    className="size-4"
                                />
                                <label htmlFor={belowId} className="text-sm">
                                    {t('I know, write it off anyway')}
                                </label>
                            </div>
                            <InputError
                                id={`${belowId}-error`}
                                message={errors.below_zero}
                            />
                        </div>
                    )}

                    <div>
                        <Button type="submit" disabled={processing}>
                            {t('Save the adjustment')}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

/** A line's quantity in thousandths of the base unit, or null while it isn't one. */
function baseMilli(line: Line): number | null {
    const entered = thousandths(line.quantity);
    const pack = line.item.packs.find((one) => one.id === line.packId);

    if (entered === null || pack === undefined) {
        return entered;
    }

    const factor = thousandths(pack.factor);

    return factor === null ? null : ratioHalfUp(entered, factor, 1000);
}

/**
 * The lines that write off more than is on hand, each by what the lines
 * before it leave, as the server checks them. Only where the quantity on
 * hand may be seen.
 */
function shortfalls(lines: Line[]): Map<number, Shortfall> {
    const found = new Map<number, Shortfall>();
    const left = new Map<string, number | null>();

    for (const line of lines) {
        const { on_hand: onHand, id } = line.variant;
        const start = left.has(id)
            ? (left.get(id) ?? null)
            : onHand === null
              ? null
              : signedThousandths(onHand);
        const milli = baseMilli(line);

        if (start === null || milli === null) {
            continue;
        }

        left.set(id, start - milli);

        if (milli > start) {
            found.set(line.key, { onHand: start, below: milli - start });
        }
    }

    return found;
}

/**
 * About what a line will be worth: the server works it out again when
 * saved. Found stock below zero fills the hole at its own average first.
 */
function estimate(
    line: Line,
    valuedBy: Variant['valued_by_in'],
    typesRate: boolean,
): number | null {
    const { variant } = line;
    const factor =
        line.item.packs.find((one) => one.id === line.packId)?.factor ?? null;

    if (valuedBy !== 'below_zero') {
        return lineValue({
            quantity: line.quantity,
            factor,
            rate: typesRate ? line.rate : '',
            costPaise:
                valuedBy === 'average'
                    ? variant.average_paise
                    : variant.cost_paise,
        });
    }

    const base = baseMilli(line);
    const onHand =
        variant.on_hand === null ? null : signedThousandths(variant.on_hand);

    if (
        base === null ||
        onHand === null ||
        onHand >= 0 ||
        variant.hole_paise === null
    ) {
        return null;
    }

    const filled = Math.min(base, -onHand);
    const hole =
        filled === -onHand
            ? variant.hole_paise
            : ratioHalfUp(variant.hole_paise, filled, -onHand);
    const rest = base - filled;

    if (rest === 0) {
        return hole;
    }

    if (variant.cost_paise !== null && variant.cost_paise > 0) {
        return hole + ratioHalfUp(variant.cost_paise, rest, 1000);
    }

    const typed = lineValue({
        quantity: line.quantity,
        factor,
        rate: line.rate,
        costPaise: null,
    });

    return typed === null ? null : hole + ratioHalfUp(typed, rest, base);
}

function LineFields({
    index,
    line,
    out,
    shortfall,
    canSeeCost,
    errors,
    onChange,
    onRemove,
}: {
    index: number;
    line: Line;
    out: boolean;
    shortfall: Shortfall | undefined;
    canSeeCost: boolean;
    errors: Partial<Record<string, string>>;
    onChange: (values: Partial<Line>) => void;
    onRemove: () => void;
}) {
    const { t } = useTrans();
    const prefix = `adjust-line-${line.key}`;
    const name = (field: string) => `lines[${index}][${field}]`;
    const error = (field: string) => errors[`lines.${index}.${field}`];
    const pack = line.item.packs.find((one) => one.id === line.packId);
    const unit = pack === undefined ? line.item.per_unit : pack.per_unit;
    const valuedBy = out ? line.variant.valued_by : line.variant.valued_by_in;
    // Below zero without a saved cost, a rate for any more than fills it.
    const holeRate = valuedBy === 'below_zero' && !line.variant.has_cost;
    const typesRate = canSeeCost && (valuedBy === null || holeRate);
    const value = canSeeCost ? estimate(line, valuedBy, typesRate) : null;
    const shown = (milli: number) =>
        formatQuantity(
            fromThousandths(milli),
            line.item.unit,
            line.item.per_unit,
        );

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
                {line.variant.on_hand !== null && (
                    <span className="text-muted-foreground">
                        {t('On hand :quantity', {
                            quantity: formatQuantity(
                                line.variant.on_hand,
                                line.item.unit,
                                line.item.per_unit,
                            ),
                        })}
                    </span>
                )}
                <span
                    className={cn(
                        valuedBy === null &&
                            !canSeeCost &&
                            'font-medium text-destructive',
                    )}
                >
                    <Valuation
                        line={line}
                        valuedBy={valuedBy}
                        canSeeCost={canSeeCost}
                    />
                </span>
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
                    // Without a rate field, a refusal of the rate leads here.
                    data-field={typesRate ? undefined : `lines.${index}.rate`}
                    aria-describedby={
                        shortfall === undefined ? undefined : `${prefix}-below`
                    }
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
                {/* Said before saving; once refused, the refusal says it. */}
                {shortfall !== undefined && error('quantity') === undefined && (
                    <p
                        id={`${prefix}-below`}
                        role="status"
                        className="rounded-md border border-warning-foreground/40 bg-warning px-2 py-1 text-sm text-warning-foreground"
                    >
                        {shortfall.onHand > 0
                            ? t(
                                  'Only :quantity on hand: stock will go :below below zero.',
                                  {
                                      quantity: shown(shortfall.onHand),
                                      below: shown(shortfall.below),
                                  },
                              )
                            : t(
                                  'None on hand: stock will go :below below zero.',
                                  { below: shown(shortfall.below) },
                              )}
                    </p>
                )}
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

            <div className="grid gap-2">
                {typesRate && (
                    <>
                        <Label htmlFor={`${prefix}-rate`}>
                            {holeRate
                                ? t(
                                      'Rate for any more than brings the stock up to zero (₹ / :unit)',
                                      { unit },
                                  )
                                : t('Rate (₹ / :unit)', { unit })}
                        </Label>
                        <Input
                            id={`${prefix}-rate`}
                            name={name('rate')}
                            inputMode="decimal"
                            autoComplete="off"
                            value={line.rate}
                            onChange={(event) =>
                                onChange({ rate: event.target.value })
                            }
                            className="text-right tabular-nums"
                        />
                    </>
                )}
                <InputError
                    id={`${prefix}-rate-error`}
                    message={error('rate')}
                />
                {value !== null && (
                    <p className="text-sm tabular-nums">
                        {t('Value about ₹:amount', {
                            amount: formatRupees(value),
                        })}
                    </p>
                )}
            </div>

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

/** How the line will be valued, as the server will do it today. */
function Valuation({
    line,
    valuedBy,
    canSeeCost,
}: {
    line: Line;
    valuedBy: Variant['valued_by_in'];
    canSeeCost: boolean;
}) {
    const { t } = useTrans();
    const { variant, item } = line;

    if (valuedBy === 'below_zero') {
        if (variant.has_cost) {
            return canSeeCost && variant.cost_paise !== null
                ? t(
                      'Stock is below zero: up to zero at the average cost it went out at, any more at its saved cost, ₹:amount / :unit.',
                      {
                          amount: formatRupees(variant.cost_paise),
                          unit: item.per_unit,
                      },
                  )
                : t(
                      'Stock is below zero: up to zero at the average cost it went out at, any more at its saved cost.',
                  );
        }

        return canSeeCost
            ? t(
                  'Stock is below zero: up to zero at the average cost it went out at. Enter a rate for any more.',
              )
            : t(
                  'Stock is below zero: up to zero at the average cost it went out at. For any more, ask someone who can see costs to enter its rate.',
              );
    }

    if (valuedBy === 'average') {
        return canSeeCost && variant.average_paise !== null
            ? t('At the average cost of what is on hand, ₹:amount / :unit.', {
                  amount: formatRupees(variant.average_paise),
                  unit: item.per_unit,
              })
            : t('At the average cost of what is on hand.');
    }

    if (valuedBy === 'saved') {
        return canSeeCost && variant.cost_paise !== null
            ? t('At its saved cost, ₹:amount / :unit.', {
                  amount: formatRupees(variant.cost_paise),
                  unit: item.per_unit,
              })
            : t('At its saved cost.');
    }

    return canSeeCost
        ? t('None on hand and no saved cost: enter a rate.')
        : t(
              'None on hand and no saved cost: ask someone who can see costs to enter its rate.',
          );
}

AdjustmentFormPage.layout = {
    breadcrumbs: [{ title: tk('Adjust stock'), href: create() }],
};
