import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { Scale } from 'lucide-react';
import type { CompanyOption } from '@/components/company-picker';
import CompanyPicker from '@/components/company-picker';
import type { CounterBills } from '@/components/counter-bills-notice';
import CounterBillsNotice from '@/components/counter-bills-notice';
import DateField from '@/components/date-field';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { balanceText, formatRupees } from '@/lib/money';
import { cn } from '@/lib/utils';
import { account as accountLedger } from '@/routes/ledgers';
import { index } from '@/routes/trial-balance';
import { Button } from '@/components/ui/button';

type Nature = 'asset' | 'liability' | 'income' | 'expense';

type Group = {
    id: string;
    name: string;
    depth: number;
    balance: number;
    accounts: { id: string; name: string; balance: number }[];
};

type Book = {
    company_id: string;
    as_on: string;
    year_start: string;
    today: string;
    natures: { key: Nature; groups: Group[] }[];
    earlier_profit: number;
    debits: number;
    credits: number;
    balanced: boolean;
    opening_difference: number;
    opening_closed: boolean;
};

type Props = {
    companies: CompanyOption[];
    book: Book | null;
    counterBills: CounterBills | null;
};

const NATURE_LABELS: Record<Nature, string> = {
    asset: tk('Assets'),
    liability: tk('Liabilities'),
    income: tk('Income'),
    expense: tk('Expenses'),
};

// Narrower steps on a phone, so the amounts keep their room.
const GROUP_INDENT = [
    'pl-3',
    'pl-6 sm:pl-8',
    'pl-9 sm:pl-13',
    'pl-12 sm:pl-18',
    'pl-15 sm:pl-23',
];
const ACCOUNT_INDENT = [
    'pl-6 sm:pl-8',
    'pl-9 sm:pl-13',
    'pl-12 sm:pl-18',
    'pl-15 sm:pl-23',
    'pl-18 sm:pl-28',
];

/**
 * The debit and credit cells of a balance, debits less credits. Amounts
 * never wrap; names do, so the amounts stay on screen.
 */
function Amounts({ balance }: { balance: number }) {
    return (
        <>
            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                {balance > 0 ? formatRupees(balance) : ''}
            </td>
            <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                {balance < 0 ? formatRupees(-balance) : ''}
            </td>
        </>
    );
}

/**
 * Accounts → Trial balance (ADR 0031): every account's balance as on a
 * day, by posting date, in its group, with the check that the debits
 * equal the credits.
 */
export default function TrialBalancePage({
    companies,
    book,
    counterBills,
}: Props) {
    const { t, locale } = useTrans();
    const empty =
        book === null ||
        (book.earlier_profit === 0 &&
            book.natures.every((nature) => nature.groups.length === 0));

    return (
        <>
            <Head title={t('Trial balance')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Trial balance')}
                    description={t(
                        'Every account’s balance on a day, by the day entries were posted. The debits always equal the credits.',
                    )}
                />
                <CompanyPicker
                    companies={companies}
                    current={book?.company_id ?? null}
                    href={(id) =>
                        index.url({
                            query: {
                                company: id,
                                ...(book === null ? {} : { as_on: book.as_on }),
                            },
                        })
                    }
                />

                {book !== null && (
                    <Form
                        noValidate
                        {...index.form()}
                        className="flex flex-wrap items-end gap-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <FormErrors errors={errors} />
                                <input
                                    type="hidden"
                                    name="company"
                                    value={book.company_id}
                                />
                                <DateField
                                    id="trial-balance-as-on"
                                    name="as_on"
                                    label={t('As on')}
                                    defaultValue={book.as_on}
                                    shown={(date) =>
                                        t('At the end of :date', { date })
                                    }
                                    error={errors.as_on}
                                />
                                <div className="pb-7">
                                    <Button type="submit" disabled={processing}>
                                        {t('Show')}
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                )}

                <CounterBillsNotice bills={counterBills} />

                {book !== null && !empty && (
                    <p
                        role="status"
                        className={cn(
                            'rounded-md border px-3 py-2 text-sm',
                            book.balanced
                                ? 'border-border'
                                : 'border-destructive font-medium text-destructive',
                        )}
                    >
                        {book.balanced
                            ? t('The debits equal the credits.')
                            : t(
                                  'The debits and credits differ by ₹:amount. Please contact support: the books need checking.',
                                  {
                                      amount: formatRupees(
                                          Math.abs(book.debits - book.credits),
                                      ),
                                  },
                              )}
                    </p>
                )}

                {book !== null && book.opening_difference !== 0 && (
                    <p
                        className={cn(
                            'rounded-md border px-3 py-2 text-sm',
                            book.opening_closed
                                ? 'border-destructive font-medium text-destructive'
                                : 'border-border',
                        )}
                    >
                        {book.opening_closed
                            ? t(
                                  'Difference in opening balances is ₹:amount, but opening entry is finished: the day the books begin is locked. Check the opening balances and opening stock.',
                                  {
                                      amount: balanceText(
                                          book.opening_difference,
                                          t,
                                      ),
                                  },
                              )
                            : t(
                                  'Difference in opening balances is ₹:amount. It should be nil once all opening balances and opening stock are entered.',
                                  {
                                      amount: balanceText(
                                          book.opening_difference,
                                          t,
                                      ),
                                  },
                              )}
                    </p>
                )}

                {book === null || empty ? (
                    <EmptyState
                        icon={<Scale />}
                        title={t('Nothing posted yet')}
                        description={t(
                            'Balances appear here once opening balances, journals or bills are posted.',
                        )}
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border">
                        <table className="w-full text-left text-sm">
                            <caption className="sr-only">
                                {t('Trial balance as on :date', {
                                    date: formatCalendarDate(
                                        book.as_on,
                                        locale,
                                    ),
                                })}
                            </caption>
                            <thead className="bg-muted text-muted-foreground">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 font-medium"
                                    >
                                        {t('Account')}
                                    </th>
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
                                </tr>
                            </thead>
                            {book.natures
                                .filter((nature) => nature.groups.length > 0)
                                .map((nature) => (
                                    <tbody key={nature.key}>
                                        <tr className="border-t bg-muted/40">
                                            <th
                                                scope="colgroup"
                                                colSpan={3}
                                                className="px-3 py-2 font-semibold"
                                            >
                                                {t(NATURE_LABELS[nature.key])}
                                            </th>
                                        </tr>
                                        {nature.groups.map((group) => (
                                            <GroupRows
                                                key={group.id}
                                                group={group}
                                                asOn={book.as_on}
                                                yearStart={
                                                    nature.key === 'income' ||
                                                    nature.key === 'expense'
                                                        ? book.year_start
                                                        : null
                                                }
                                            />
                                        ))}
                                    </tbody>
                                ))}
                            {book.earlier_profit !== 0 && (
                                <tbody>
                                    <tr className="border-t">
                                        <th
                                            scope="row"
                                            className="px-3 py-2 font-medium"
                                        >
                                            {t(
                                                'Profit and loss from earlier years',
                                            )}
                                            <span className="block font-normal text-muted-foreground">
                                                {t(
                                                    'Income less expenses before :date',
                                                    {
                                                        date: formatCalendarDate(
                                                            book.year_start,
                                                            locale,
                                                        ),
                                                    },
                                                )}
                                            </span>
                                        </th>
                                        <Amounts
                                            balance={book.earlier_profit}
                                        />
                                    </tr>
                                </tbody>
                            )}
                            <tfoot>
                                <tr className="border-t font-semibold">
                                    <th scope="row" className="px-3 py-2">
                                        {t('Total')}
                                    </th>
                                    <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                        {formatRupees(book.debits)}
                                    </td>
                                    <td className="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                        {formatRupees(book.credits)}
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                )}
            </div>
        </>
    );
}

/**
 * A group's total, then its accounts, each linked to its ledger for the
 * days that make up its balance.
 */
function GroupRows({
    group,
    asOn,
    yearStart,
}: {
    group: Group;
    asOn: string;
    yearStart: string | null;
}) {
    const depth = Math.min(group.depth, GROUP_INDENT.length - 1);

    return (
        <>
            <tr className="border-t">
                <th
                    scope="row"
                    className={cn(
                        'py-2 pr-3 font-medium break-words',
                        GROUP_INDENT[depth],
                    )}
                >
                    {group.name}
                </th>
                <Amounts balance={group.balance} />
            </tr>
            {group.accounts.map((account) => (
                <tr key={account.id} className="border-t text-muted-foreground">
                    <th
                        scope="row"
                        className={cn(
                            'py-2 pr-3 font-normal break-words',
                            ACCOUNT_INDENT[depth],
                        )}
                    >
                        <Link
                            href={accountLedger.url(account.id, {
                                query: {
                                    ...(yearStart === null
                                        ? {}
                                        : { from: yearStart }),
                                    to: asOn,
                                },
                            })}
                            className="text-foreground underline-offset-4 hover:underline"
                        >
                            {account.name}
                        </Link>
                    </th>
                    <Amounts balance={account.balance} />
                </tr>
            ))}
        </>
    );
}

TrialBalancePage.layout = {
    breadcrumbs: [{ title: tk('Trial balance'), href: index() }],
};
