import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { formatCalendarDate, formatDateTime } from '@/lib/dates';
import { useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { formatQuantity } from '@/lib/quantity';
import { create as createBack } from '@/routes/stock-write-backs';
import { create, show } from '@/routes/stock-write-downs';
import { show as voucherRoute } from '@/routes/vouchers';

type RunLine = {
    line_no: number;
    item: string;
    variant: string | null;
    unit: string;
    per_unit: string;
    held_on_date: string;
    held_now: string;
    /** Money only with see_cost_and_margin; per base unit where it says so. */
    value_on_date_paise: number | null;
    selling_price_paise: number | null;
    selling_cost_paise: number | null;
    offered_nrv_paise: number | null;
    nrv_paise: number | null;
    value_at_nrv_paise: number | null;
    amount_paise: number | null;
    corrected_paise: number | null;
    /** A write-back's line: the write-down run it writes back. */
    writes_back: { id: string; number: string } | null;
};

type VoucherRef = { id: string; number: string; posting_date: string };

type Props = {
    run: {
        id: string;
        kind: 'write_down' | 'write_back';
        branch: string;
        company: string;
        as_on: string;
        reason: string;
        selling_cost_paise: number | null;
        selling_cost_percent: string | null;
        posted_by: string;
        posted_at: string | null;
        voucher: VoucherRef;
        correction: VoucherRef | null;
        /** A write-down's write-backs, or the write-downs a write-back draws on. */
        linked: { id: string; number: string; as_on: string }[];
        lines: RunLine[];
    };
    canSeeCost: boolean;
};

/**
 * A write-down or write-back run (ADR 0032 amendment of 25 Dec 2026, #121):
 * its reason, its vouchers, the runs it is linked to, and per line what was
 * held on the day and now, its value, NRV, the amount written down or back
 * and the share corrected through cost of goods sold.
 */
export default function WriteDownPage({ run, canSeeCost }: Props) {
    const { t, locale } = useTrans();
    const back = run.kind === 'write_back';
    const money = (paise: number | null) =>
        paise === null ? '' : formatRupees(paise);
    const total = (key: 'amount_paise' | 'corrected_paise') =>
        run.lines.reduce((sum, line) => sum + (line[key] ?? 0), 0);
    const title = back
        ? t('Write-back :number', { number: run.voucher.number })
        : t('Write-down :number', { number: run.voucher.number });
    const amountHeading = back ? t('Written back') : t('Written down');
    const correctedHeading = back
        ? t('To cost of goods sold')
        : t('Back from cost of goods sold');

    return (
        <>
            <Head title={title} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={title}
                    description={
                        back
                            ? t(
                                  'Stock written back to net realisable value at :branch, :company.',
                                  { branch: run.branch, company: run.company },
                              )
                            : t(
                                  'Stock written down to net realisable value at :branch, :company.',
                                  { branch: run.branch, company: run.company },
                              )
                    }
                />
                <dl className="grid max-w-3xl grid-cols-[max-content_1fr] gap-x-6 gap-y-2 text-sm">
                    <dt className="text-muted-foreground">
                        {t('Valued as on')}
                    </dt>
                    <dd>{formatCalendarDate(run.as_on, locale)}</dd>
                    <dt className="text-muted-foreground">{t('Reason')}</dt>
                    <dd className="whitespace-pre-line">{run.reason}</dd>
                    <dt className="text-muted-foreground">
                        {t('Cost of selling')}
                    </dt>
                    <dd>
                        {run.selling_cost_percent !== null
                            ? t(':percent% of the price', {
                                  percent: run.selling_cost_percent,
                              })
                            : run.selling_cost_paise !== null
                              ? t('₹:amount per unit', {
                                    amount: formatRupees(
                                        run.selling_cost_paise,
                                    ),
                                })
                              : t('None')}
                    </dd>
                    <dt className="text-muted-foreground">
                        {back ? t('Written back by') : t('Written down by')}
                    </dt>
                    <dd>
                        <Link
                            href={voucherRoute.url(run.voucher.id)}
                            className="underline underline-offset-4"
                        >
                            {run.voucher.number}
                        </Link>
                        {' · '}
                        {t('dated :date', {
                            date: formatCalendarDate(
                                run.voucher.posting_date,
                                locale,
                            ),
                        })}
                    </dd>
                    {run.correction !== null && (
                        <>
                            <dt className="text-muted-foreground">
                                {correctedHeading}
                            </dt>
                            <dd>
                                <Link
                                    href={voucherRoute.url(run.correction.id)}
                                    className="underline underline-offset-4"
                                >
                                    {run.correction.number}
                                </Link>
                                {' · '}
                                {t(
                                    'dated :date, for the units that left after :day',
                                    {
                                        date: formatCalendarDate(
                                            run.correction.posting_date,
                                            locale,
                                        ),
                                        day: formatCalendarDate(
                                            run.as_on,
                                            locale,
                                        ),
                                    },
                                )}
                            </dd>
                        </>
                    )}
                    {run.linked.length > 0 && (
                        <>
                            <dt className="text-muted-foreground">
                                {back ? t('Writes back') : t('Written back by')}
                            </dt>
                            <dd>
                                {run.linked.map((linked, i) => (
                                    <span key={linked.id}>
                                        {i > 0 && ', '}
                                        <Link
                                            href={show.url(linked.id)}
                                            className="underline underline-offset-4"
                                        >
                                            {linked.number}
                                        </Link>{' '}
                                        {t('(:date)', {
                                            date: formatCalendarDate(
                                                linked.as_on,
                                                locale,
                                            ),
                                        })}
                                    </span>
                                ))}
                            </dd>
                        </>
                    )}
                    <dt className="text-muted-foreground">{t('Posted by')}</dt>
                    <dd>
                        {run.posted_at === null
                            ? run.posted_by
                            : t(':name, :when', {
                                  name: run.posted_by,
                                  when: formatDateTime(run.posted_at, locale),
                              })}
                    </dd>
                </dl>

                <div className="overflow-x-auto rounded-md border">
                    <table className="w-full text-sm">
                        <caption className="sr-only">
                            {back
                                ? t('Items written back')
                                : t('Items written down')}
                        </caption>
                        <thead className="bg-muted/50 text-left">
                            <tr>
                                <th className="px-2 py-2">{t('Item')}</th>
                                <th className="px-2 py-2 text-right">
                                    {t('Held on the day')}
                                </th>
                                <th className="px-2 py-2 text-right">
                                    {t('Held now')}
                                </th>
                                {canSeeCost && (
                                    <>
                                        <th className="px-2 py-2 text-right">
                                            {t('Value on the day')}
                                        </th>
                                        <th className="px-2 py-2 text-right">
                                            {t('Net realisable value')}
                                        </th>
                                        <th className="px-2 py-2 text-right">
                                            {amountHeading}
                                        </th>
                                        <th className="px-2 py-2 text-right">
                                            {correctedHeading}
                                        </th>
                                    </>
                                )}
                                {back && (
                                    <th className="px-2 py-2">
                                        {t('Writes back')}
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody>
                            {run.lines.map((line) => (
                                <tr
                                    key={line.line_no}
                                    className="border-t align-top"
                                >
                                    <td className="px-2 py-2">
                                        {line.item}
                                        {line.variant !== null && (
                                            <span className="block text-muted-foreground">
                                                {line.variant}
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                        {formatQuantity(
                                            line.held_on_date,
                                            line.unit,
                                            line.per_unit,
                                        )}
                                    </td>
                                    <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                        {formatQuantity(
                                            line.held_now,
                                            line.unit,
                                            line.per_unit,
                                        )}
                                    </td>
                                    {canSeeCost && (
                                        <>
                                            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                {money(
                                                    line.value_on_date_paise,
                                                )}
                                            </td>
                                            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                {line.nrv_paise === null
                                                    ? ''
                                                    : t('₹:amount / :unit', {
                                                          amount: formatRupees(
                                                              line.nrv_paise,
                                                          ),
                                                          unit: line.per_unit,
                                                      })}
                                                {line.offered_nrv_paise !==
                                                    null &&
                                                    line.offered_nrv_paise !==
                                                        line.nrv_paise && (
                                                        <span className="block text-muted-foreground">
                                                            {t(
                                                                'offered ₹:amount',
                                                                {
                                                                    amount: formatRupees(
                                                                        line.offered_nrv_paise,
                                                                    ),
                                                                },
                                                            )}
                                                        </span>
                                                    )}
                                            </td>
                                            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                {money(line.amount_paise)}
                                            </td>
                                            <td className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                {money(line.corrected_paise)}
                                            </td>
                                        </>
                                    )}
                                    {back && (
                                        <td className="px-2 py-2 whitespace-nowrap">
                                            {line.writes_back !== null && (
                                                <Link
                                                    href={show.url(
                                                        line.writes_back.id,
                                                    )}
                                                    className="underline underline-offset-4"
                                                >
                                                    {line.writes_back.number}
                                                </Link>
                                            )}
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                        {canSeeCost && (
                            <tfoot>
                                <tr className="border-t font-medium">
                                    <td colSpan={5} className="px-2 py-2">
                                        {t('Total')}
                                    </td>
                                    <td className="px-2 py-2 text-right tabular-nums">
                                        {formatRupees(total('amount_paise'))}
                                    </td>
                                    <td className="px-2 py-2 text-right tabular-nums">
                                        {formatRupees(total('corrected_paise'))}
                                    </td>
                                    {back && <td />}
                                </tr>
                            </tfoot>
                        )}
                    </table>
                </div>
                <p className="text-sm">
                    <Link
                        href={back ? createBack.url() : create.url()}
                        className="underline underline-offset-4"
                    >
                        {back
                            ? t('Write back more stock')
                            : t('Write down more stock')}
                    </Link>
                </p>
            </div>
        </>
    );
}
