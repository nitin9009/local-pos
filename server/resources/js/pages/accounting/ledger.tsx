import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link, setLayoutProps } from '@inertiajs/react';
import { BookOpen } from 'lucide-react';
import type { CompanyOption } from '@/components/company-picker';
import CompanyPicker from '@/components/company-picker';
import DateField from '@/components/date-field';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { balanceText, formatRupees } from '@/lib/money';
import { cn } from '@/lib/utils';
import { index as accountsIndex } from '@/routes/accounts';
import {
    account as accountLedger,
    party as partyLedger,
} from '@/routes/ledgers';
import { edit as editParty, index as partiesIndex } from '@/routes/parties';
import { show } from '@/routes/vouchers';
import type { VoucherKind } from './vouchers';
import { kindLabel } from './vouchers';

type Subject = {
    kind: 'account' | 'party';
    id: string;
    name: string;
    group: string | null;
    company_id: string;
    company: string;
    resets_yearly: boolean;
};

type Line = {
    id: string;
    posting_date: string;
    document_date: string;
    reported_late: boolean;
    voucher_id: string;
    number: string;
    kind: VoucherKind;
    narration: string | null;
    own: string | null;
    particulars: { name: string | null; several: boolean };
    debit_paise: number;
    credit_paise: number;
    balance_paise: number;
};

type Statement = {
    from: string;
    to: string;
    today: string;
    opening_paise: number;
    brought_forward_paise: number | null;
    debits_paise: number;
    credits_paise: number;
    closing_paise: number;
    lines: Line[];
    next: { date: string; id: string } | null;
};

type Props = {
    subject: Subject;
    statement: Statement;
    companies?: CompanyOption[];
};

/**
 * The ledger of an account, or of a party in a company (ADR 0031): its
 * lines between two days by posting date, with the balance before them, a
 * running balance and the totals, a hundred lines a page.
 */
export default function LedgerPage({
    subject,
    statement,
    companies = [],
}: Props) {
    const { t, locale } = useTrans();
    const query = (more: Record<string, string> = {}) => ({
        ...(subject.kind === 'party' ? { company: subject.company_id } : {}),
        from: statement.from,
        to: statement.to,
        ...more,
    });
    const url = (more: Record<string, string> = {}) =>
        subject.kind === 'party'
            ? partyLedger.url(subject.id, { query: query(more) })
            : accountLedger.url(subject.id, { query: query(more) });
    const form =
        subject.kind === 'party'
            ? partyLedger.form(subject.id)
            : accountLedger.form(subject.id);
    const showOwn =
        new Set(
            statement.lines
                .map((line) => line.own)
                .filter((own) => own !== null),
        ).size > (subject.kind === 'party' ? 1 : 0);
    const first = statement.brought_forward_paise === null;
    const title = t('Ledger: :name', { name: subject.name });

    setLayoutProps({
        breadcrumbs:
            subject.kind === 'party'
                ? [
                      {
                          title: tk('Customers and suppliers'),
                          href: partiesIndex(),
                      },
                      { title: subject.name, href: editParty(subject.id) },
                      { title: tk('Ledger'), href: url() },
                  ]
                : [
                      { title: tk('Chart of accounts'), href: accountsIndex() },
                      { title, href: url() },
                  ],
    });

    return (
        <>
            <Head title={title} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={title}
                    description={
                        subject.group === null
                            ? subject.company
                            : t(':group, :company', {
                                  group: subject.group,
                                  company: subject.company,
                              })
                    }
                />
                {subject.kind === 'party' && (
                    <CompanyPicker
                        companies={companies}
                        current={subject.company_id}
                        href={(id) =>
                            partyLedger.url(subject.id, {
                                query: {
                                    company: id,
                                    from: statement.from,
                                    to: statement.to,
                                },
                            })
                        }
                    />
                )}

                <Form
                    noValidate
                    {...form}
                    className="flex flex-wrap items-end gap-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors errors={errors} />
                            {subject.kind === 'party' && (
                                <input
                                    type="hidden"
                                    name="company"
                                    value={subject.company_id}
                                />
                            )}
                            <DateField
                                id="ledger-from"
                                name="from"
                                label={t('From')}
                                defaultValue={statement.from}
                                shown={(date) => t('From :date', { date })}
                                error={errors.from}
                            />
                            <DateField
                                id="ledger-to"
                                name="to"
                                label={t('To')}
                                defaultValue={statement.to}
                                shown={(date) =>
                                    t('Up to and including :date', { date })
                                }
                                error={errors.to}
                            />
                            <div className="pb-7">
                                <Button type="submit" disabled={processing}>
                                    {t('Show')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>

                <p className="text-sm text-muted-foreground">
                    {t(
                        'By the day each entry was posted to the books. A bill reported late shows its own date beside it.',
                    )}
                    {subject.resets_yearly &&
                        ' ' +
                            t(
                                'Income and expense accounts start each financial year at nil.',
                            )}
                </p>

                <dl className="grid grid-cols-2 gap-4 rounded-xl border p-4 text-sm md:grid-cols-4">
                    <Figure
                        label={t('Opening balance')}
                        value={balanceText(statement.opening_paise, t)}
                    />
                    <Figure
                        label={t('Debits')}
                        value={formatRupees(statement.debits_paise)}
                    />
                    <Figure
                        label={t('Credits')}
                        value={formatRupees(statement.credits_paise)}
                    />
                    <Figure
                        label={t('Closing balance')}
                        value={balanceText(statement.closing_paise, t)}
                    />
                </dl>

                {statement.lines.length === 0 ? (
                    <EmptyState
                        icon={<BookOpen />}
                        title={t('Nothing posted in these days')}
                        description={t('Choose other days, or post a journal.')}
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border">
                        {/*
                         * Date, Debit, Credit and Balance always show. Below
                         * xl the voucher goes under the date, and below sm the
                         * particulars do too. The opening and closing rows
                         * have the same cells as a line, so the amounts stay
                         * under their headings whichever columns are hidden.
                         */}
                        <table className="w-full text-left text-sm">
                            <caption className="sr-only">
                                {t('Entries in the order they were posted')}
                            </caption>
                            <thead className="bg-muted text-muted-foreground">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 font-medium"
                                    >
                                        {t('Date')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="hidden px-3 py-2 font-medium whitespace-nowrap xl:table-cell"
                                    >
                                        {t('Voucher')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="hidden px-3 py-2 font-medium sm:table-cell"
                                    >
                                        {t('Particulars')}
                                    </th>
                                    {showOwn && (
                                        <th
                                            scope="col"
                                            className="hidden px-3 py-2 font-medium xl:table-cell"
                                        >
                                            {subject.kind === 'party'
                                                ? t('Account')
                                                : t('Party')}
                                        </th>
                                    )}
                                    <th
                                        scope="col"
                                        className="px-3 py-2 text-right font-medium whitespace-nowrap"
                                    >
                                        {t('Debit (₹)')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 text-right font-medium whitespace-nowrap"
                                    >
                                        {t('Credit (₹)')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 text-right font-medium whitespace-nowrap"
                                    >
                                        {t('Balance (₹)')}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <SummaryRow
                                    date={first ? statement.from : null}
                                    label={
                                        first
                                            ? t('Opening balance')
                                            : t(
                                                  'Brought forward from the page before',
                                              )
                                    }
                                    showOwn={showOwn}
                                    balance={balanceText(
                                        statement.brought_forward_paise ??
                                            statement.opening_paise,
                                        t,
                                    )}
                                    className="bg-muted/40"
                                />
                                {statement.lines.map((line) => {
                                    const voucher = (
                                        <>
                                            <Link
                                                href={show.url(line.voucher_id)}
                                                className="font-medium underline-offset-4 hover:underline"
                                            >
                                                {line.number}
                                            </Link>
                                            <span className="block text-muted-foreground">
                                                {t(kindLabel(line.kind))}
                                            </span>
                                        </>
                                    );
                                    const particulars =
                                        line.particulars.name ??
                                        (line.particulars.several
                                            ? t('Several accounts')
                                            : '');

                                    return (
                                        <tr
                                            key={line.id}
                                            className="border-t align-top"
                                        >
                                            <td className="px-3 py-2">
                                                <span className="whitespace-nowrap">
                                                    {formatCalendarDate(
                                                        line.posting_date,
                                                        locale,
                                                    )}
                                                </span>
                                                {line.reported_late && (
                                                    <span className="mt-1 block">
                                                        <Badge variant="outline">
                                                            {t('Dated :date', {
                                                                date: formatCalendarDate(
                                                                    line.document_date,
                                                                    locale,
                                                                ),
                                                            })}
                                                        </Badge>
                                                    </span>
                                                )}
                                                <span className="mt-1 block xl:hidden">
                                                    {voucher}
                                                </span>
                                                <span className="mt-1 block break-words sm:hidden">
                                                    {particulars}
                                                </span>
                                            </td>
                                            <td className="hidden px-3 py-2 whitespace-nowrap xl:table-cell">
                                                {voucher}
                                            </td>
                                            <td className="hidden px-3 py-2 break-words sm:table-cell">
                                                {particulars}
                                                {showOwn &&
                                                    line.own !== null && (
                                                        <span className="block text-muted-foreground xl:hidden">
                                                            {subject.kind ===
                                                            'party'
                                                                ? t(
                                                                      'Account: :name',
                                                                      {
                                                                          name: line.own,
                                                                      },
                                                                  )
                                                                : t(
                                                                      'Party: :name',
                                                                      {
                                                                          name: line.own,
                                                                      },
                                                                  )}
                                                        </span>
                                                    )}
                                                {line.narration !== null && (
                                                    <span className="hidden text-muted-foreground md:block">
                                                        {line.narration}
                                                    </span>
                                                )}
                                            </td>
                                            {showOwn && (
                                                <td className="hidden px-3 py-2 xl:table-cell">
                                                    {line.own ?? ''}
                                                </td>
                                            )}
                                            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                                {line.debit_paise > 0
                                                    ? formatRupees(
                                                          line.debit_paise,
                                                      )
                                                    : ''}
                                            </td>
                                            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                                {line.credit_paise > 0
                                                    ? formatRupees(
                                                          line.credit_paise,
                                                      )
                                                    : ''}
                                            </td>
                                            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                                {balanceText(
                                                    line.balance_paise,
                                                    t,
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                            {statement.next === null && (
                                <tfoot>
                                    <SummaryRow
                                        date={statement.to}
                                        label={t('Closing balance')}
                                        showOwn={showOwn}
                                        debits={formatRupees(
                                            statement.debits_paise,
                                        )}
                                        credits={formatRupees(
                                            statement.credits_paise,
                                        )}
                                        balance={balanceText(
                                            statement.closing_paise,
                                            t,
                                        )}
                                        className="font-semibold"
                                    />
                                </tfoot>
                            )}
                        </table>
                    </div>
                )}

                {(!first || statement.next !== null) && (
                    <nav
                        aria-label={t('Pages of the ledger')}
                        className="flex gap-3 text-sm"
                    >
                        {!first && (
                            <Link
                                href={url()}
                                className="underline underline-offset-4"
                            >
                                {t('First page')}
                            </Link>
                        )}
                        {statement.next !== null && (
                            <Link
                                href={url({
                                    after_date: statement.next.date,
                                    after: statement.next.id,
                                })}
                                className="underline underline-offset-4"
                            >
                                {t('Next page')}
                            </Link>
                        )}
                    </nav>
                )}
            </div>
        </>
    );
}

/**
 * The opening (or brought forward) and closing rows: the same cells as a
 * line, with the label where the particulars go, and under the date
 * below sm, where the particulars column is hidden.
 */
function SummaryRow({
    date,
    label,
    showOwn,
    debits = '',
    credits = '',
    balance,
    className,
}: {
    date: string | null;
    label: string;
    showOwn: boolean;
    debits?: string;
    credits?: string;
    balance: string;
    className?: string;
}) {
    const { locale } = useTrans();

    return (
        <tr className={cn('border-t align-top', className)}>
            <td className="px-3 py-2">
                {date !== null && (
                    <span className="whitespace-nowrap">
                        {formatCalendarDate(date, locale)}
                    </span>
                )}
                <span className="block font-medium sm:hidden">{label}</span>
            </td>
            <td className="hidden xl:table-cell" />
            <th
                scope="row"
                className="hidden px-3 py-2 font-medium sm:table-cell"
            >
                {label}
            </th>
            {showOwn && <td className="hidden xl:table-cell" />}
            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                {debits}
            </td>
            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                {credits}
            </td>
            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                {balance}
            </td>
        </tr>
    );
}

function Figure({ label, value }: { label: string; value: string }) {
    return (
        <div>
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="text-base font-semibold tabular-nums">{value}</dd>
        </div>
    );
}

LedgerPage.layout = {
    breadcrumbs: [{ title: tk('Chart of accounts'), href: accountsIndex() }],
};
