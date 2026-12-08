import { EmptyState } from '@local-pos/ui';
import { Form, Head, usePage } from '@inertiajs/react';
import { Percent } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import {
    archive as archiveRate,
    index as taxRatesIndex,
    rename as renameRate,
    store as storeRate,
} from '@/routes/tax-rates';
import {
    store as storeVersion,
    update as updateVersion,
} from '@/routes/tax-rates/versions';

type Kind = 'taxable' | 'exempt' | 'nil_rated' | 'non_gst';

type Version = {
    id: string;
    rate: string;
    effective_from: string;
    in_effect: boolean;
};

type TaxRate = {
    id: string;
    name: string;
    kind: Kind;
    is_default: boolean;
    archived: boolean;
    current: Version | null;
    versions: Version[];
};

type Props = {
    rates: TaxRate[];
    today: string;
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

/**
 * Tax rates with their history (ADR 0026 §3). A change takes effect from
 * a date; documents dated before it keep the rate they had. A change
 * already in effect can't be edited; a scheduled one can, until its date.
 */
export default function TaxRatesIndex({ rates, today, canManage }: Props) {
    const { t } = useTrans();
    const { errors } = usePage().props as { errors?: Record<string, string> };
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

                {errors?.taxRates && (
                    <p
                        role="alert"
                        className="rounded-md border border-destructive-foreground/40 px-4 py-3 text-sm text-destructive-foreground"
                    >
                        {errors.taxRates}
                    </p>
                )}

                {canManage && <RateForm today={today} />}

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
                                    canManage={false}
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
 * A date field that also shows the chosen date with the month as a word,
 * so it can't be misread as day-month or month-day.
 */
function DateField({
    id,
    label,
    min,
    defaultValue,
    error,
}: {
    id: string;
    label: string;
    min: string;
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
            <InputError message={error} />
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
            <InputError message={error} />
        </div>
    );
}

function RateForm({ today }: { today: string }) {
    const { t } = useTrans();
    const kindLabel = useKindLabel();
    const [kind, setKind] = useState<Kind>('taxable');

    return (
        <Form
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
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="new-rate-name">{t('Name')}</Label>
                            <Input
                                id="new-rate-name"
                                name="name"
                                required
                                maxLength={60}
                            />
                            <InputError message={errors.name} />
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
                            <InputError message={errors.kind} />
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
    canManage,
}: {
    rate: TaxRate;
    today: string;
    canManage: boolean;
}) {
    const { t, locale } = useTrans();
    const kindLabel = useKindLabel();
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
                    : t(':rate% since :date', {
                          rate: rate.current.rate,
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
                                {t(':rate% from :date', {
                                    rate: version.rate,
                                    date: formatCalendarDate(
                                        version.effective_from,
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
                                        today={today}
                                    />
                                )}
                        </li>
                    ))}
                </ol>
            </details>

            {canManage && (
                <div className="flex flex-wrap items-start gap-3">
                    {rate.kind === 'taxable' && scheduled.length === 0 && (
                        <details className="grow">
                            <summary className="cursor-pointer text-sm font-medium underline-offset-4 hover:underline">
                                {t('Change the rate from a date')}
                                <span className="sr-only"> {rate.name}</span>
                            </summary>
                            <Form
                                {...storeVersion.form(rate.id)}
                                options={{ preserveScroll: true }}
                                resetOnSuccess
                                className="mt-3 grid gap-3 sm:grid-cols-2"
                            >
                                {({ processing, errors }) => (
                                    <>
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
                    <details className="grow">
                        <summary className="cursor-pointer text-sm font-medium underline-offset-4 hover:underline">
                            {t('Rename')}
                            <span className="sr-only"> {rate.name}</span>
                        </summary>
                        <Form
                            {...renameRate.form(rate.id)}
                            options={{ preserveScroll: true }}
                            className="mt-3 grid gap-3"
                        >
                            {({ processing, errors }) => (
                                <>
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
                                            maxLength={60}
                                            defaultValue={rate.name}
                                        />
                                        <InputError message={errors.name} />
                                    </div>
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
                    <Form
                        {...archiveRate.form(rate.id)}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <Button
                                type="submit"
                                size="sm"
                                variant="secondary"
                                disabled={processing}
                                aria-describedby={nameId}
                            >
                                {t('Archive')}
                            </Button>
                        )}
                    </Form>
                </div>
            )}
        </li>
    );
}

function VersionForm({ version, today }: { version: Version; today: string }) {
    const { t } = useTrans();

    return (
        <Form
            {...updateVersion.form(version.id)}
            options={{ preserveScroll: true }}
            className="grid gap-3 rounded-md border p-3 sm:grid-cols-2"
        >
            {({ processing, errors }) => (
                <>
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
