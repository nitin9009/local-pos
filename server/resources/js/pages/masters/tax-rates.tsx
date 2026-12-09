import { EmptyState } from '@local-pos/ui';
import { Form, Head } from '@inertiajs/react';
import { Percent } from 'lucide-react';
import { useState } from 'react';
import { ActionButton, ConfirmAction } from '@/components/confirm-action';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { groupWholeRupees, regroupRupees } from '@/lib/money';
import {
    archive as archiveRate,
    index as taxRatesIndex,
    rename as renameRate,
    restore as restoreRate,
    store as storeRate,
} from '@/routes/tax-rates';
import { store as storeHistory } from '@/routes/tax-rates/history';
import {
    store as storeVersion,
    update as updateVersion,
} from '@/routes/tax-rates/versions';

type Kind = 'taxable' | 'exempt' | 'nil_rated' | 'non_gst';

type SlabUnit = 'piece' | 'pair';

type Version = {
    id: string;
    rate: string;
    slab_threshold_paise: number | null;
    rate_above: string | null;
    effective_from: string;
    /** The day before the next version starts; null for the latest. */
    until: string | null;
    in_effect: boolean;
};

type TaxRate = {
    id: string;
    name: string;
    kind: Kind;
    slab_unit: SlabUnit;
    is_default: boolean;
    archived: boolean;
    current: Version | null;
    versions: Version[];
};

type Props = {
    rates: TaxRate[];
    today: string;
    nameMax: number;
    canManage: boolean;
};

/** The first day of GST. */
const GST_START = '2017-07-01';

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/** The day after a "YYYY-MM-DD" date, as "YYYY-MM-DD". */
function nextDay(ymd: string): string {
    const date = new Date(`${ymd}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + 1);

    return date.toISOString().slice(0, 10);
}

/** The day before a "YYYY-MM-DD" date, as "YYYY-MM-DD". */
function previousDay(ymd: string): string {
    const date = new Date(`${ymd}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() - 1);

    return date.toISOString().slice(0, 10);
}

/**
 * Tax rates with their history (ADR 0026 §3). A change takes effect from
 * a date; documents dated before it keep the rate they had. A change
 * already in effect can't be edited; a scheduled one can, until its date.
 */
export default function TaxRatesIndex({
    rates,
    today,
    nameMax,
    canManage,
}: Props) {
    const { t } = useTrans();
    const active = rates.filter((rate) => !rate.archived);
    const archived = rates.filter((rate) => rate.archived);

    return (
        <>
            <Head title={t('Tax rates')} />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <Heading
                    title={t('Tax rates')}
                    description={t(
                        'Each rate keeps its history. A change takes effect from a date, and documents dated before it keep the rate they had.',
                    )}
                />

                {canManage && <RateForm today={today} nameMax={nameMax} />}

                <section aria-labelledby="rates-heading" className="grid gap-4">
                    <h2 id="rates-heading" className="text-lg font-semibold">
                        {t('Rates in use')}
                    </h2>
                    {active.length === 0 ? (
                        <EmptyState
                            icon={<Percent />}
                            title={t('No tax rates yet')}
                            description={t(
                                'Add the GST rates your items are sold at.',
                            )}
                        />
                    ) : (
                        <ul className="grid gap-4">
                            {active.map((rate) => (
                                <RateRow
                                    key={rate.id}
                                    rate={rate}
                                    today={today}
                                    nameMax={nameMax}
                                    canManage={canManage}
                                />
                            ))}
                        </ul>
                    )}
                </section>

                {archived.length > 0 && (
                    <section
                        aria-labelledby="archived-heading"
                        className="grid gap-4"
                    >
                        <h2
                            id="archived-heading"
                            className="text-lg font-semibold"
                        >
                            {t('Archived')}
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Archived rates aren’t offered for new items. Older documents still use them.',
                            )}
                        </p>
                        <ul className="grid gap-4">
                            {archived.map((rate) => (
                                <RateRow
                                    key={rate.id}
                                    rate={rate}
                                    today={today}
                                    nameMax={nameMax}
                                    canManage={false}
                                    canRestore={canManage}
                                />
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </>
    );
}

function useKindLabel() {
    const { t } = useTrans();

    return (kind: Kind): string =>
        ({
            taxable: t('Taxable'),
            exempt: t('Exempt'),
            nil_rated: t('Nil-rated'),
            non_gst: t('Non-GST'),
        })[kind];
}

/**
 * What a version charges: "18%", or "5% up to ₹2,500 a piece, 18% above"
 * ("a pair" for footwear: the rate's slab unit).
 */
function useRateText() {
    const { t } = useTrans();

    return (version: Version, unit: SlabUnit): string => {
        if (
            version.slab_threshold_paise === null ||
            version.rate_above === null
        ) {
            return t(':rate%', { rate: version.rate });
        }

        const replace = {
            rate: version.rate,
            threshold:
                groupWholeRupees(version.slab_threshold_paise) ??
                String(version.slab_threshold_paise / 100),
            above: version.rate_above,
        };

        return unit === 'pair'
            ? t(':rate% up to ₹:threshold a pair, :above% above', replace)
            : t(':rate% up to ₹:threshold a piece, :above% above', replace);
    };
}

/** A select for what a slab's price is per. */
function SlabUnitSelect({
    id,
    value,
    onChange,
}: {
    id: string;
    value: SlabUnit;
    onChange: (unit: SlabUnit) => void;
}) {
    const { t } = useTrans();

    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{t('Price slab is per')}</Label>
            <select
                id={id}
                name="slab_unit"
                className={selectClass}
                value={value}
                onChange={(event) => onChange(event.target.value as SlabUnit)}
            >
                <option value="piece">{t('Piece')}</option>
                <option value="pair">{t('Pair')}</option>
            </select>
        </div>
    );
}

/**
 * The optional price slab (ADR 0026): one rate up to a price per piece (or
 * pair, for footwear) after discount, another above it. With
 * `onUnitChange`, the unit is chosen here too (a new rate).
 */
function SlabFields({
    id,
    unit,
    onUnitChange,
    version,
    errors,
}: {
    id: string;
    unit: SlabUnit;
    onUnitChange?: (unit: SlabUnit) => void;
    version?: Version;
    errors: Record<string, string | undefined>;
}) {
    const { t } = useTrans();
    const [on, setOn] = useState(
        version !== undefined && version.slab_threshold_paise !== null,
    );

    return (
        <fieldset className="grid gap-3 sm:col-span-2">
            <legend className="sr-only">{t('Price slab')}</legend>
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={on}
                    onChange={(event) => setOn(event.target.checked)}
                    aria-controls={on ? `${id}-slab` : undefined}
                />
                {t('A different rate above a price per piece or pair')}
            </label>
            {on && (
                <div id={`${id}-slab`} className="grid gap-3 sm:grid-cols-2">
                    {onUnitChange !== undefined && (
                        <SlabUnitSelect
                            id={`${id}-unit`}
                            value={unit}
                            onChange={onUnitChange}
                        />
                    )}
                    <div className="grid gap-2">
                        <Label htmlFor={`${id}-threshold`}>
                            {unit === 'pair'
                                ? t('Up to this price a pair (₹)')
                                : t('Up to this price a piece (₹)')}
                        </Label>
                        <Input
                            id={`${id}-threshold`}
                            name="slab_threshold"
                            required
                            inputMode="numeric"
                            maxLength={20}
                            aria-describedby={`${id}-threshold-help`}
                            defaultValue={
                                version?.slab_threshold_paise == null
                                    ? undefined
                                    : (groupWholeRupees(
                                          version.slab_threshold_paise,
                                      ) ?? undefined)
                            }
                            onBlur={(event) => {
                                event.currentTarget.value = regroupRupees(
                                    event.currentTarget.value,
                                );
                            }}
                        />
                        <p
                            id={`${id}-threshold-help`}
                            className="text-xs text-muted-foreground"
                        >
                            {t(
                                'Whole rupees, after discount. The rate above applies to anything dearer.',
                            )}
                        </p>
                        <InputError
                            id={`${id}-threshold-error`}
                            message={errors.slab_threshold}
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor={`${id}-above`}>
                            {t('Rate above that price (%)')}
                        </Label>
                        <Input
                            id={`${id}-above`}
                            name="rate_above"
                            required
                            inputMode="decimal"
                            maxLength={10}
                            defaultValue={version?.rate_above ?? undefined}
                            className="font-mono"
                        />
                        <InputError
                            id={`${id}-above-error`}
                            message={errors.rate_above}
                        />
                    </div>
                </div>
            )}
        </fieldset>
    );
}

/**
 * A date field that also shows the chosen date with the month as a word,
 * so it can't be misread as day-month or month-day.
 */
function DateField({
    id,
    label,
    min,
    max,
    defaultValue,
    error,
}: {
    id: string;
    label: string;
    min: string;
    max?: string;
    defaultValue: string;
    error?: string;
}) {
    const { t, locale } = useTrans();
    const [value, setValue] = useState(defaultValue);

    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                type="date"
                name="effective_from"
                required
                min={min}
                max={max}
                value={value}
                aria-describedby={`${id}-shown`}
                onChange={(event) => setValue(event.target.value)}
            />
            <p id={`${id}-shown`} className="text-sm text-muted-foreground">
                {value === ''
                    ? t('No date chosen')
                    : t('From :date', {
                          date: formatCalendarDate(value, locale),
                      })}
            </p>
            <InputError id={`${id}-error`} message={error} />
        </div>
    );
}

function RateInput({
    id,
    defaultValue,
    error,
}: {
    id: string;
    defaultValue?: string;
    error?: string;
}) {
    const { t } = useTrans();

    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{t('Rate (%)')}</Label>
            <Input
                id={id}
                name="rate"
                required
                inputMode="decimal"
                maxLength={10}
                defaultValue={defaultValue}
                className="font-mono"
            />
            <InputError id={`${id}-error`} message={error} />
        </div>
    );
}

function RateForm({ today, nameMax }: { today: string; nameMax: number }) {
    const { t } = useTrans();
    const kindLabel = useKindLabel();
    const [kind, setKind] = useState<Kind>('taxable');
    const [unit, setUnit] = useState<SlabUnit>('piece');

    return (
        <Form
            noValidate
            {...storeRate.form()}
            options={{ preserveScroll: true }}
            resetOnSuccess
            className="grid gap-4 rounded-xl border p-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-4">
                    <legend className="text-base font-semibold">
                        {t('Add a tax rate')}
                    </legend>
                    <FormErrors errors={errors} />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="new-rate-name">{t('Name')}</Label>
                            <Input
                                id="new-rate-name"
                                name="name"
                                required
                                maxLength={nameMax}
                            />
                            <InputError
                                id="new-rate-name-error"
                                message={errors.name}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="new-rate-kind">{t('Kind')}</Label>
                            <select
                                id="new-rate-kind"
                                name="kind"
                                className={selectClass}
                                value={kind}
                                onChange={(event) =>
                                    setKind(event.target.value as Kind)
                                }
                            >
                                {(
                                    [
                                        'taxable',
                                        'exempt',
                                        'nil_rated',
                                        'non_gst',
                                    ] as Kind[]
                                ).map((value) => (
                                    <option key={value} value={value}>
                                        {kindLabel(value)}
                                    </option>
                                ))}
                            </select>
                            <InputError
                                id="new-rate-kind-error"
                                message={errors.kind}
                            />
                        </div>
                        {kind === 'taxable' && (
                            <RateInput id="new-rate-rate" error={errors.rate} />
                        )}
                        <DateField
                            id="new-rate-from"
                            label={t('Takes effect from')}
                            min={GST_START}
                            defaultValue={today}
                            error={errors.effective_from}
                        />
                        {kind === 'taxable' && (
                            <SlabFields
                                id="new-rate"
                                unit={unit}
                                onUnitChange={setUnit}
                                errors={errors}
                            />
                        )}
                    </div>
                    <div>
                        <Button type="submit" disabled={processing}>
                            {t('Add tax rate')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

function RateRow({
    rate,
    today,
    nameMax,
    canManage,
    canRestore = false,
}: {
    rate: TaxRate;
    today: string;
    nameMax: number;
    canManage: boolean;
    canRestore?: boolean;
}) {
    const { t, locale } = useTrans();
    const kindLabel = useKindLabel();
    const rateText = useRateText();
    const earliest = rate.versions[0]?.effective_from ?? null;
    const [unit, setUnit] = useState<SlabUnit>(rate.slab_unit);
    const nameId = `rate-${rate.id}-name`;
    const scheduled = rate.versions.filter((version) => !version.in_effect);

    return (
        <li className="grid gap-3 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                <span id={nameId} className="font-medium">
                    {rate.name}
                </span>
                <Badge variant="outline">{kindLabel(rate.kind)}</Badge>
                {rate.is_default && (
                    <Badge variant="secondary">{t('Default')}</Badge>
                )}
            </div>
            <p className="text-sm">
                {rate.current === null
                    ? t('Not in effect yet')
                    : t(':rate since :date', {
                          rate: rateText(rate.current, rate.slab_unit),
                          date: formatCalendarDate(
                              rate.current.effective_from,
                              locale,
                          ),
                      })}
            </p>

            <details>
                <summary className="cursor-pointer text-sm font-medium underline-offset-4 hover:underline">
                    {t('History')}
                    <span className="sr-only"> {rate.name}</span>
                </summary>
                <ol className="mt-2 grid gap-2 text-sm">
                    {rate.versions.map((version) => (
                        <li key={version.id} className="grid gap-2">
                            <span>
                                {version.until === null
                                    ? t(':rate from :date', {
                                          rate: rateText(
                                              version,
                                              rate.slab_unit,
                                          ),
                                          date: formatCalendarDate(
                                              version.effective_from,
                                              locale,
                                          ),
                                      })
                                    : t(':rate, :from – :until', {
                                          rate: rateText(
                                              version,
                                              rate.slab_unit,
                                          ),
                                          from: formatCalendarDate(
                                              version.effective_from,
                                              locale,
                                          ),
                                          until: formatCalendarDate(
                                              version.until,
                                              locale,
                                          ),
                                      })}{' '}
                                {!version.in_effect && (
                                    <Badge variant="secondary">
                                        {t('Scheduled')}
                                    </Badge>
                                )}
                            </span>
                            {canManage &&
                                !version.in_effect &&
                                rate.kind === 'taxable' && (
                                    <VersionForm
                                        version={version}
                                        unit={rate.slab_unit}
                                        today={today}
                                    />
                                )}
                        </li>
                    ))}
                </ol>
            </details>

            {canRestore && (
                <div>
                    <ActionButton
                        form={restoreRate.form(rate.id)}
                        label={t('Restore')}
                        describedBy={nameId}
                    />
                </div>
            )}

            {canManage && (
                <div className="flex flex-wrap items-start gap-3">
                    {rate.kind === 'taxable' && scheduled.length === 0 && (
                        <details className="grow">
                            <summary className="cursor-pointer text-sm font-medium underline-offset-4 hover:underline">
                                {t('Change the rate from a date')}
                                <span className="sr-only"> {rate.name}</span>
                            </summary>
                            <Form
                                noValidate
                                {...storeVersion.form(rate.id)}
                                options={{ preserveScroll: true }}
                                resetOnSuccess
                                className="mt-3 grid gap-3 sm:grid-cols-2"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <div className="sm:col-span-2">
                                            <FormErrors errors={errors} />
                                        </div>
                                        <RateInput
                                            id={`rate-${rate.id}-new`}
                                            error={errors.rate}
                                        />
                                        <DateField
                                            id={`rate-${rate.id}-new-from`}
                                            label={t('Takes effect from')}
                                            min={today}
                                            defaultValue={today}
                                            error={errors.effective_from}
                                        />
                                        <SlabFields
                                            id={`rate-${rate.id}-new`}
                                            unit={rate.slab_unit}
                                            errors={errors}
                                        />
                                        <div>
                                            <Button
                                                type="submit"
                                                size="sm"
                                                disabled={processing}
                                            >
                                                {t('Schedule the change')}
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        </details>
                    )}
                    {earliest !== null && earliest > GST_START && (
                        <details className="grow">
                            <summary className="cursor-pointer text-sm font-medium underline-offset-4 hover:underline">
                                {t('Add an earlier rate')}
                                <span className="sr-only"> {rate.name}</span>
                            </summary>
                            <p className="mt-2 text-sm text-muted-foreground">
                                {t(
                                    'For dates before :date, which this rate doesn’t cover yet. Documents dated earlier can then use it; nothing already billed changes.',
                                    {
                                        date: formatCalendarDate(
                                            earliest,
                                            locale,
                                        ),
                                    },
                                )}
                            </p>
                            <Form
                                noValidate
                                {...storeHistory.form(rate.id)}
                                options={{ preserveScroll: true }}
                                resetOnSuccess
                                className="mt-3 grid gap-3 sm:grid-cols-2"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <div className="sm:col-span-2">
                                            <FormErrors errors={errors} />
                                        </div>
                                        {rate.kind === 'taxable' && (
                                            <RateInput
                                                id={`rate-${rate.id}-earlier`}
                                                error={errors.rate}
                                            />
                                        )}
                                        <DateField
                                            id={`rate-${rate.id}-earlier-from`}
                                            label={t('Takes effect from')}
                                            min={GST_START}
                                            max={previousDay(earliest)}
                                            defaultValue={GST_START}
                                            error={errors.effective_from}
                                        />
                                        {rate.kind === 'taxable' && (
                                            <SlabFields
                                                id={`rate-${rate.id}-earlier`}
                                                unit={rate.slab_unit}
                                                errors={errors}
                                            />
                                        )}
                                        <div>
                                            <Button
                                                type="submit"
                                                size="sm"
                                                disabled={processing}
                                            >
                                                {t('Add the earlier rate')}
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        </details>
                    )}
                    <details className="grow">
                        <summary className="cursor-pointer text-sm font-medium underline-offset-4 hover:underline">
                            {t('Rename')}
                            <span className="sr-only"> {rate.name}</span>
                        </summary>
                        <Form
                            noValidate
                            {...renameRate.form(rate.id)}
                            options={{ preserveScroll: true }}
                            className="mt-3 grid gap-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <FormErrors errors={errors} />
                                    <div className="grid gap-2">
                                        <Label
                                            htmlFor={`rate-${rate.id}-rename`}
                                        >
                                            {t('Name')}
                                        </Label>
                                        <Input
                                            id={`rate-${rate.id}-rename`}
                                            name="name"
                                            required
                                            maxLength={nameMax}
                                            defaultValue={rate.name}
                                        />
                                        <InputError
                                            id={`rate-${rate.id}-rename-error`}
                                            message={errors.name}
                                        />
                                    </div>
                                    {rate.kind === 'taxable' && (
                                        <SlabUnitSelect
                                            id={`rate-${rate.id}-unit`}
                                            value={unit}
                                            onChange={setUnit}
                                        />
                                    )}
                                    <div>
                                        <Button
                                            type="submit"
                                            size="sm"
                                            disabled={processing}
                                        >
                                            {t('Save')}
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    </details>
                    <ConfirmAction
                        form={archiveRate.form(rate.id)}
                        label={t('Archive')}
                        describedBy={nameId}
                        title={t('Archive “:name”?', { name: rate.name })}
                        description={t(
                            'It isn’t offered for new items until it’s restored. Items and older documents that use it keep it.',
                        )}
                        confirmLabel={t('Archive the tax rate')}
                    />
                </div>
            )}
        </li>
    );
}

function VersionForm({
    version,
    unit,
    today,
}: {
    version: Version;
    unit: SlabUnit;
    today: string;
}) {
    const { t } = useTrans();

    return (
        <Form
            noValidate
            {...updateVersion.form(version.id)}
            options={{ preserveScroll: true }}
            className="grid gap-3 rounded-md border p-3 sm:grid-cols-2"
        >
            {({ processing, errors }) => (
                <>
                    <div className="sm:col-span-2">
                        <FormErrors errors={errors} />
                    </div>
                    <RateInput
                        id={`version-${version.id}-rate`}
                        defaultValue={version.rate}
                        error={errors.rate}
                    />
                    <DateField
                        id={`version-${version.id}-from`}
                        label={t('Takes effect from')}
                        min={nextDay(today)}
                        defaultValue={version.effective_from}
                        error={errors.effective_from}
                    />
                    <SlabFields
                        id={`version-${version.id}`}
                        unit={unit}
                        version={version}
                        errors={errors}
                    />
                    <div>
                        <Button type="submit" size="sm" disabled={processing}>
                            {t('Save the scheduled change')}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

TaxRatesIndex.layout = {
    breadcrumbs: [
        {
            title: tk('Tax rates'),
            href: taxRatesIndex(),
        },
    ],
};
