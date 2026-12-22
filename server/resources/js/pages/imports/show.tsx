import { Form, Head, Link, setLayoutProps, usePoll } from '@inertiajs/react';
import { useEffect } from 'react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import {
    OpeningRows,
    OpeningSummary,
} from '@/components/imports/opening-entries';
import type { OpeningTotal } from '@/components/imports/opening-entries';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/dates';
import { importStatusLabel, isOpeningKind, kindTitle } from '@/lib/imports';
import type { ImportKind, ImportStatus } from '@/lib/imports';
import { useTrans } from '@/lib/i18n';
import type { Replacements } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { index as financialYears } from '@/routes/financial-years';
import imports from '@/routes/imports';
import { edit as editItem } from '@/routes/items';
import { edit as editParty } from '@/routes/parties';

type LineError = {
    line: number | null;
    column: string | null;
    message: string;
    /** A page that puts it right, linked for those who may use it. */
    help?: 'financial_years';
};

type Summary = {
    create: number;
    skip: number;
    differ: number;
    new: { categories?: string[]; brands?: string[]; groups?: string[] };
    /** Counts the check points out; an empty list when there are none. */
    notes?: { same_name?: number; again?: number };
    /** Opening entries: the totals for each branch or company. */
    totals?: OpeningTotal[];
};

type Import = {
    id: string;
    status: ImportStatus;
    file_name: string;
    file_bytes: number;
    uploaded_at: string | null;
    uploaded_by: string | null;
    expires_at: string | null;
    confirmed_at: string | null;
    finished_at: string | null;
    lines: number;
    records: number;
    created: number;
    skipped: number;
    failed: number;
    error_count: number;
    errors: LineError[];
    summary: Summary | null;
    /** Opening entries: lines adding to those already there; confirming needs a tick. */
    adds_to_existing: number;
    stopped_because: string | null;
    details_cleared: boolean;
    can_confirm: boolean;
    can_carry_on: boolean;
    earlier: { id: string; at: string | null; by: string | null } | null;
};

type ItemShown = {
    name: string | null;
    unit: string | null;
    tax_rate: string | null;
    category: string | null;
    brand: string | null;
    variants: {
        options: Record<string, string>;
        sku: string | null;
        barcode: string | null;
        sale_price_paise: number | null;
        mrp_paise: number | null;
        cost_paise: number | null;
    }[];
};

type PackShown = {
    name: string | null;
    item_id: string | null;
    /** "bag (30 kg)" */
    pack: string | null;
    price_paise: number | null;
    variants: {
        sku: string | null;
        options: Record<string, string>;
        barcode: string | null;
    }[];
};

type PartyShown = {
    name: string | null;
    customer: boolean;
    supplier: boolean;
    gstin: string | null;
    phone: string | null;
    city: string | null;
    state: string | null;
    customer_group: string | null;
    /** Added beside a party of the same name with another phone. */
    same_name: boolean;
};

type Row = {
    position: number;
    first_line: number;
    last_line: number;
    status: 'pending' | 'skip' | 'created' | 'skipped' | 'failed';
    existing_id: string | null;
    record_id: string | null;
    differs: string[];
    message: string | null;
    /** Items and parties as typed here; opening entries in their component. */
    shown: unknown;
};

type Props = {
    kind: ImportKind;
    import: Import;
    rows: Row[];
    failedRows: Row[];
    canSeeCost: boolean;
    /** May unlock the books: a locked first day links to Financial years. */
    canUnlock: boolean;
};

type T = (key: string, replacements?: Replacements) => string;
type TC = (key: string, count: number, replacements?: Replacements) => string;

/**
 * One import (ADR 0033): the file's problems, or what it would add and
 * skip, confirmed here by whoever uploaded it; then its progress, and what
 * it added. A running import is checked every few seconds.
 */
export default function ImportShow({
    kind,
    import: run,
    rows,
    failedRows,
    canSeeCost,
    canUnlock,
}: Props) {
    const { t, tc, locale } = useTrans();
    const routes = imports[kind];
    const title = kindTitle(kind, t);
    const done = run.created + run.skipped + run.failed;
    const running = run.status === 'running';
    const { start, stop } = usePoll(
        3000,
        { only: ['import', 'rows', 'failedRows'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (running) {
            start();
        } else {
            stop();
        }
    }, [running, start, stop]);

    setLayoutProps({
        breadcrumbs: [
            { title, href: routes.index() },
            { title: run.file_name, href: routes.show(run.id) },
        ],
    });

    return (
        <>
            <Head title={run.file_name} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={run.file_name}
                    description={t(':title · uploaded :when by :name', {
                        title,
                        when: formatDateTime(run.uploaded_at, locale),
                        name: run.uploaded_by ?? '—',
                    })}
                />

                <section
                    aria-labelledby="import-status-heading"
                    className="grid max-w-3xl gap-3"
                >
                    <h2
                        id="import-status-heading"
                        className="text-base font-semibold"
                    >
                        {importStatusLabel(run.status, t)}
                    </h2>

                    {run.earlier !== null && (
                        <p className="text-sm">
                            <Link
                                href={routes.show.url(run.earlier.id)}
                                className="underline underline-offset-4"
                            >
                                {t(
                                    'This file was imported before, on :when by :name.',
                                    {
                                        when: formatDateTime(
                                            run.earlier.at,
                                            locale,
                                        ),
                                        name: run.earlier.by ?? '—',
                                    },
                                )}
                            </Link>{' '}
                            {isOpeningKind(kind)
                                ? t(
                                      'Importing it again posts its entries again, adding to them.',
                                  )
                                : t(
                                      'Importing it again adds only what isn’t there yet.',
                                  )}
                        </p>
                    )}

                    {run.status === 'invalid' && (
                        <>
                            <p className="text-sm">
                                {tc(
                                    'The file has :count problem, listed below. Nothing was saved. Correct the file and check it again.|The file has :count problems, listed below. Nothing was saved. Correct the file and check it again.',
                                    run.error_count,
                                )}
                            </p>
                            <div>
                                <Button asChild variant="secondary">
                                    <Link href={routes.index()}>
                                        {t('Check a corrected file')}
                                    </Link>
                                </Button>
                            </div>
                        </>
                    )}

                    {run.status === 'expired' && (
                        <p className="text-sm">
                            {t(
                                'This check is more than a day old, so it can’t be confirmed. Check the file again to import it.',
                            )}
                        </p>
                    )}

                    {run.status === 'ready' &&
                        run.summary !== null &&
                        isOpeningKind(kind) && (
                            <OpeningSummary
                                kind={kind}
                                importId={run.id}
                                create={run.summary.create}
                                totals={run.summary.totals ?? []}
                                addsToExisting={run.adds_to_existing}
                                canConfirm={run.can_confirm}
                                canSeeCost={canSeeCost}
                                expiresAt={run.expires_at}
                                uploadedBy={run.uploaded_by}
                                t={t}
                                tc={tc}
                                locale={locale}
                            />
                        )}

                    {run.status === 'ready' &&
                        run.summary !== null &&
                        !isOpeningKind(kind) && (
                            <ReadySummary
                                run={run}
                                summary={run.summary}
                                kind={kind}
                                t={t}
                                tc={tc}
                                locale={locale}
                            />
                        )}

                    {(run.status === 'running' ||
                        run.status === 'stopped' ||
                        run.status === 'done') && (
                        <div role="status" className="grid gap-2 text-sm">
                            <progress
                                className="h-2 w-full max-w-md accent-primary"
                                max={Math.max(run.records, 1)}
                                value={done}
                                aria-label={t('Import progress')}
                            />
                            <p>
                                {t(
                                    ':done of :total done: added :created, skipped :skipped, not added :failed.',
                                    {
                                        done,
                                        total: run.records,
                                        created: run.created,
                                        skipped: run.skipped,
                                        failed: run.failed,
                                    },
                                )}
                            </p>
                            {run.status === 'running' && (
                                <p className="text-muted-foreground">
                                    {t(
                                        'You can leave this page: the import carries on without you.',
                                    )}
                                </p>
                            )}
                            {run.status === 'done' && (
                                <p>
                                    {t('Finished :when.', {
                                        when: formatDateTime(
                                            run.finished_at,
                                            locale,
                                        ),
                                    })}
                                </p>
                            )}
                            {run.status === 'stopped' &&
                                run.stopped_because !== null && (
                                    <p>
                                        {t('Stopped: :reason', {
                                            reason: run.stopped_because,
                                        })}
                                    </p>
                                )}
                        </div>
                    )}

                    {run.can_carry_on && (
                        <Form
                            noValidate
                            {...routes.carryOn.form(run.id)}
                            options={{ preserveScroll: true }}
                            className="grid gap-2"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <FormErrors errors={errors} />
                                    <p className="text-sm">
                                        {t(
                                            'What was added stays added. Carrying on does the rest.',
                                        )}
                                    </p>
                                    <div>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {t('Carry on')}
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    )}

                    {run.details_cleared && (
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'The details of each line have been cleared, as they are a week after an import finishes.',
                            )}
                        </p>
                    )}
                </section>

                {run.errors.length > 0 && (
                    <section
                        aria-labelledby="import-errors-heading"
                        className="grid gap-2"
                    >
                        <h2
                            id="import-errors-heading"
                            className="text-base font-semibold"
                        >
                            {t('Problems')}
                        </h2>
                        {run.error_count > run.errors.length && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Showing the first :shown of :count problems.',
                                    {
                                        shown: run.errors.length,
                                        count: run.error_count,
                                    },
                                )}
                            </p>
                        )}
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <caption className="sr-only">
                                    {t('Problems')}
                                </caption>
                                <thead>
                                    <tr className="border-b text-left">
                                        <th scope="col" className="py-2 pr-4">
                                            {t('Line')}
                                        </th>
                                        <th scope="col" className="py-2 pr-4">
                                            {t('Column')}
                                        </th>
                                        <th scope="col" className="py-2">
                                            {t('Problem')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {run.errors.map((error, index) => (
                                        <tr
                                            key={index}
                                            className="border-b align-top"
                                        >
                                            <td className="py-2 pr-4 tabular-nums">
                                                {error.line ?? t('Whole file')}
                                            </td>
                                            <td className="py-2 pr-4 font-mono">
                                                {error.column ?? '—'}
                                            </td>
                                            <td className="py-2">
                                                {error.message}
                                                {error.help ===
                                                    'financial_years' &&
                                                    canUnlock && (
                                                        <>
                                                            {' '}
                                                            <Link
                                                                href={financialYears()}
                                                                className="underline underline-offset-4"
                                                            >
                                                                {t(
                                                                    'Go to Financial years',
                                                                )}
                                                            </Link>
                                                        </>
                                                    )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                )}

                {isOpeningKind(kind) &&
                    rows.length > 0 &&
                    rows.some((row) => row.shown !== null) && (
                        <OpeningRows
                            kind={kind}
                            heading={
                                run.records > rows.length
                                    ? t('The first :shown of :count vouchers', {
                                          shown: rows.length,
                                          count: run.records,
                                      })
                                    : t('Vouchers')
                            }
                            rows={rows}
                            canSeeCost={canSeeCost}
                            t={t}
                        />
                    )}

                {!isOpeningKind(kind) && failedRows.length > 0 && (
                    <Rows
                        id="import-failed"
                        heading={t('Not added')}
                        rows={failedRows}
                        kind={kind}
                        canSeeCost={canSeeCost}
                        t={t}
                    />
                )}

                {!isOpeningKind(kind) &&
                    rows.length > 0 &&
                    rows.some((row) => row.shown !== null) && (
                        <Rows
                            id="import-rows"
                            heading={
                                run.records > rows.length
                                    ? t('The first :shown of :count records', {
                                          shown: rows.length,
                                          count: run.records,
                                      })
                                    : t('Records')
                            }
                            rows={rows}
                            kind={kind}
                            canSeeCost={canSeeCost}
                            t={t}
                        />
                    )}
            </div>
        </>
    );
}

function ReadySummary({
    run,
    summary,
    kind,
    t,
    tc,
    locale,
}: {
    run: Import;
    summary: Summary;
    kind: ImportKind;
    t: T;
    tc: TC;
    locale: string;
}) {
    const routes = imports[kind];
    const added = [
        ...(summary.new.categories?.length
            ? [
                  t('New categories: :names', {
                      names: summary.new.categories.join(', '),
                  }),
              ]
            : []),
        ...(summary.new.brands?.length
            ? [
                  t('New brands: :names', {
                      names: summary.new.brands.join(', '),
                  }),
              ]
            : []),
        ...(summary.new.groups?.length
            ? [
                  t('New customer groups: :names', {
                      names: summary.new.groups.join(', '),
                  }),
              ]
            : []),
    ];
    const sameName = summary.notes?.same_name ?? 0;
    const nothing = summary.create === 0;

    return (
        <>
            <ul className="grid list-disc gap-1 pl-5 text-sm">
                <li>
                    {nothing
                        ? t(
                              'Nothing to add: everything in the file is already there.',
                          )
                        : kind === 'items'
                          ? tc(
                                ':count item will be added.|:count items will be added.',
                                summary.create,
                            )
                          : kind === 'packs'
                            ? tc(
                                  ':count pack will be added.|:count packs will be added.',
                                  summary.create,
                              )
                            : tc(
                                  ':count customer or supplier will be added.|:count customers and suppliers will be added.',
                                  summary.create,
                              )}
                </li>
                {summary.skip > 0 && (
                    <li>
                        {tc(
                            ':count is already there and will be skipped.|:count are already there and will be skipped.',
                            summary.skip,
                        )}{' '}
                        {summary.differ > 0 &&
                            (summary.skip === 1
                                ? t(
                                      'It has different values in the file, which are not saved.',
                                  )
                                : tc(
                                      ':count of them has different values in the file, which are not saved.|:count of them have different values in the file, which are not saved.',
                                      summary.differ,
                                  ))}
                    </li>
                )}
                {sameName > 0 && (
                    <li>
                        {tc(
                            ':count has the same name as an existing party but a different phone, so it will be added as a new party.|:count have the same name as existing parties but different phones, so they will be added as new parties.',
                            sameName,
                        )}
                    </li>
                )}
                {added.map((text) => (
                    <li key={text}>{text}</li>
                ))}
            </ul>
            {nothing ? null : run.can_confirm ? (
                <Form
                    noValidate
                    {...routes.confirm.form(run.id)}
                    options={{ preserveScroll: true }}
                    className="grid gap-2"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors errors={errors} />
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Confirm by :when, or check the file again. Each record is checked again as it is saved.',
                                    {
                                        when: formatDateTime(
                                            run.expires_at,
                                            locale,
                                        ),
                                    },
                                )}
                            </p>
                            <div>
                                <Button type="submit" disabled={processing}>
                                    {t('Import')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            ) : (
                <p className="text-sm">
                    {t('Only :name, who uploaded this file, can confirm it.', {
                        name: run.uploaded_by ?? '—',
                    })}
                </p>
            )}
        </>
    );
}

function Rows({
    id,
    heading,
    rows,
    kind,
    canSeeCost,
    t,
}: {
    id: string;
    heading: string;
    rows: Row[];
    kind: ImportKind;
    canSeeCost: boolean;
    t: T;
}) {
    return (
        <section aria-labelledby={`${id}-heading`} className="grid gap-2">
            <h2 id={`${id}-heading`} className="text-base font-semibold">
                {heading}
            </h2>
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <caption className="sr-only">{heading}</caption>
                    <thead>
                        <tr className="border-b text-left">
                            <th scope="col" className="py-2 pr-4">
                                {t('Lines')}
                            </th>
                            <th scope="col" className="py-2 pr-4">
                                {kind === 'parties' ? t('Party') : t('Item')}
                            </th>
                            <th scope="col" className="py-2 pr-4">
                                {t('Details')}
                            </th>
                            <th scope="col" className="py-2">
                                {t('Result')}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row) => (
                            <tr
                                key={row.position}
                                className="border-b align-top"
                            >
                                <td className="py-2 pr-4 tabular-nums">
                                    {row.first_line === row.last_line
                                        ? row.first_line
                                        : `${row.first_line}–${row.last_line}`}
                                </td>
                                <td className="py-2 pr-4">
                                    {isItem(row.shown) ||
                                    isParty(row.shown) ||
                                    isPack(row.shown)
                                        ? (row.shown.name ?? '—')
                                        : '—'}
                                </td>
                                <td className="py-2 pr-4">
                                    {isItem(row.shown)
                                        ? itemDetails(row.shown, canSeeCost, t)
                                        : isParty(row.shown)
                                          ? partyDetails(row.shown, t)
                                          : isPack(row.shown)
                                            ? packDetails(row.shown, t)
                                            : '—'}
                                </td>
                                <td className="py-2">
                                    <RowResult row={row} kind={kind} t={t} />
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

function isItem(shown: unknown): shown is ItemShown {
    return typeof shown === 'object' && shown !== null && 'tax_rate' in shown;
}

function isParty(shown: unknown): shown is PartyShown {
    return typeof shown === 'object' && shown !== null && 'customer' in shown;
}

function isPack(shown: unknown): shown is PackShown {
    return typeof shown === 'object' && shown !== null && 'pack' in shown;
}

function packDetails(pack: PackShown, t: T) {
    return (
        <div className="grid gap-1">
            <span>
                {[
                    pack.pack,
                    pack.price_paise === null
                        ? null
                        : t('Price :amount', {
                              amount: `₹${formatRupees(pack.price_paise)}`,
                          }),
                ]
                    .filter((part) => part !== null && part !== '')
                    .join(' · ')}
            </span>
            <ul className="grid gap-1">
                {pack.variants
                    .filter((variant) => variant.barcode !== null)
                    .map((variant) => (
                        <li
                            key={variant.barcode}
                            className="text-muted-foreground"
                        >
                            {t('Barcode :barcode for :variant', {
                                barcode: variant.barcode ?? '',
                                variant:
                                    Object.entries(variant.options)
                                        .map(
                                            ([name, value]) =>
                                                `${name}: ${value}`,
                                        )
                                        .join(', ') ||
                                    (variant.sku ?? '—'),
                            })}
                        </li>
                    ))}
            </ul>
        </div>
    );
}

function itemDetails(item: ItemShown, canSeeCost: boolean, t: T) {
    return (
        <div className="grid gap-1">
            <span>
                {[item.unit, item.tax_rate, item.category, item.brand]
                    .filter((part) => part !== null && part !== '')
                    .join(' · ')}
            </span>
            <ul className="grid gap-1">
                {item.variants.map((variant, index) => (
                    <li key={index} className="text-muted-foreground">
                        {[
                            Object.entries(variant.options)
                                .map(([name, value]) => `${name}: ${value}`)
                                .join(', '),
                            variant.sale_price_paise === null
                                ? null
                                : t('Price :amount', {
                                      amount: `₹${formatRupees(variant.sale_price_paise)}`,
                                  }),
                            variant.mrp_paise === null
                                ? null
                                : t('MRP :amount', {
                                      amount: `₹${formatRupees(variant.mrp_paise)}`,
                                  }),
                            canSeeCost && variant.cost_paise !== null
                                ? t('Cost :amount', {
                                      amount: `₹${formatRupees(variant.cost_paise)}`,
                                  })
                                : null,
                            variant.sku === null
                                ? null
                                : t('SKU :sku', { sku: variant.sku }),
                            variant.barcode,
                        ]
                            .filter((part) => part !== null && part !== '')
                            .join(' · ')}
                    </li>
                ))}
            </ul>
        </div>
    );
}

function partyDetails(party: PartyShown, t: T) {
    const roles = [
        party.customer ? t('Customer') : null,
        party.supplier ? t('Supplier') : null,
    ].filter((role) => role !== null);

    return [
        roles.join(', '),
        party.gstin,
        party.phone,
        [party.city, party.state].filter((part) => part !== null).join(', '),
        party.customer_group,
    ]
        .filter((part) => part !== null && part !== '')
        .join(' · ');
}

function RowResult({ row, kind, t }: { row: Row; kind: ImportKind; t: T }) {
    // A pack's links go to its item.
    const edit = (id: string) =>
        kind === 'parties'
            ? editParty.url(id)
            : editItem.url(isPack(row.shown) ? (row.shown.item_id ?? id) : id);

    const sameName =
        isParty(row.shown) && row.shown.same_name ? (
            <span className="text-muted-foreground">
                {t(
                    'Same name as an existing party, different phone: added as a new party.',
                )}
            </span>
        ) : null;

    switch (row.status) {
        case 'pending':
            return (
                <span className="grid gap-1">
                    <span>{t('To be added')}</span>
                    {sameName}
                </span>
            );
        case 'skip':
        case 'skipped':
            return (
                <span className="grid gap-1">
                    {row.existing_id === null ? (
                        <span>{t('Already there: skipped')}</span>
                    ) : (
                        <Link
                            href={edit(row.existing_id)}
                            className="underline underline-offset-4"
                        >
                            {t('Already there: skipped')}
                        </Link>
                    )}
                    {row.differs.length > 0 && (
                        <span className="text-muted-foreground">
                            {t('Different in the file: :columns', {
                                columns: row.differs.join(', '),
                            })}
                        </span>
                    )}
                </span>
            );
        case 'created':
            return (
                <span className="grid gap-1">
                    {row.record_id === null ? (
                        <span>{t('Added')}</span>
                    ) : (
                        <Link
                            href={edit(row.record_id)}
                            className="underline underline-offset-4"
                        >
                            {t('Added')}
                        </Link>
                    )}
                    {sameName}
                </span>
            );
        case 'failed':
            return <>{row.message ?? t('Not added')}</>;
    }
}

ImportShow.layout = { breadcrumbs: [] };
