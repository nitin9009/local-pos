import { EmptyState } from '@local-pos/ui';
import { Head, Link } from '@inertiajs/react';
import { NotebookPen } from 'lucide-react';
import type { CompanyOption } from '@/components/company-picker';
import CompanyPicker from '@/components/company-picker';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';
import { create as createJournal } from '@/routes/journals';
import { create as createOpening } from '@/routes/opening-balances';
import { index, show } from '@/routes/vouchers';

export type VoucherKind =
    | 'opening'
    | 'opening_stock'
    | 'stock_adjustment'
    | 'journal'
    | 'reversal'
    | 'sale'
    | 'sale_return'
    | 'shift_difference'
    | 'cash_payment'
    | 'cash_receipt'
    | 'stock_write_down'
    | 'stock_write_back'
    // Shown for a run's correction through Cost of goods sold (Voucher::shownKind).
    | 'stock_write_down_correction'
    | 'stock_write_back_correction';

type Book = {
    company_id: string;
    vouchers: {
        id: string;
        number: string;
        kind: VoucherKind;
        document_date: string;
        posting_date: string;
        reported_late: boolean;
        narration: string | null;
        total_paise: number;
        reversed: boolean;
    }[];
    next: string | null;
    first: boolean;
    canPost: boolean;
};

type Props = {
    companies: CompanyOption[];
    book: Book | null;
};

const KIND_LABELS: Record<VoucherKind, string> = {
    opening: tk('Opening balances'),
    opening_stock: tk('Opening stock'),
    stock_adjustment: tk('Stock adjustment'),
    journal: tk('Journal'),
    reversal: tk('Reversal'),
    sale: tk('Sale'),
    sale_return: tk('Sales return'),
    shift_difference: tk('Cash short or over'),
    cash_payment: tk('Cash paid out'),
    cash_receipt: tk('Cash paid in'),
    stock_write_down: tk('Stock written down'),
    stock_write_back: tk('Stock written back'),
    stock_write_down_correction: tk('Write-down correction'),
    stock_write_back_correction: tk('Write-back correction'),
};

export function kindLabel(kind: VoucherKind): string {
    return KIND_LABELS[kind];
}

/**
 * A company's posted vouchers, newest first (ADR 0031 §5). Nothing posted
 * is edited: a mistake is reversed, from the voucher's own page.
 */
export default function VouchersPage({ companies, book }: Props) {
    const { t, locale } = useTrans();

    return (
        <>
            <Head title={t('Vouchers')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Vouchers')}
                    description={t(
                        'Everything posted to the books. A posted voucher never changes: to correct one, reverse it and post it again.',
                    )}
                />
                <CompanyPicker
                    companies={companies}
                    current={book?.company_id ?? null}
                    href={(id) => index.url({ query: { company: id } })}
                />

                {book?.canPost && (
                    <div className="flex flex-wrap gap-2">
                        <Button asChild>
                            <Link
                                href={createJournal.url({
                                    query: { company: book.company_id },
                                })}
                            >
                                {t('New journal')}
                            </Link>
                        </Button>
                        <Button asChild variant="secondary">
                            <Link
                                href={createOpening.url({
                                    query: { company: book.company_id },
                                })}
                            >
                                {t('Enter opening balances')}
                            </Link>
                        </Button>
                    </div>
                )}

                {book === null || book.vouchers.length === 0 ? (
                    <EmptyState
                        icon={<NotebookPen />}
                        title={t('Nothing posted yet')}
                        description={t(
                            'Opening balances, journals and bills appear here once they are posted.',
                        )}
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border">
                        <table className="w-full text-left text-sm">
                            <caption className="sr-only">
                                {t('Posted vouchers, newest first')}
                            </caption>
                            <thead className="bg-muted text-muted-foreground">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 font-medium whitespace-nowrap"
                                    >
                                        {t('Number')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 font-medium"
                                    >
                                        {t('Type')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 font-medium"
                                    >
                                        {t('Date')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="hidden px-3 py-2 font-medium md:table-cell"
                                    >
                                        {t('Narration')}
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 text-right font-medium"
                                    >
                                        {t('Amount (₹)')}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {book.vouchers.map((voucher) => (
                                    <tr key={voucher.id} className="border-t">
                                        <td className="px-3 py-2 font-medium whitespace-nowrap">
                                            <Link
                                                href={show.url(voucher.id)}
                                                className="underline-offset-4 hover:underline"
                                            >
                                                {voucher.number}
                                            </Link>
                                        </td>
                                        <td className="px-3 py-2">
                                            <span className="flex flex-wrap items-center gap-2">
                                                {t(kindLabel(voucher.kind))}
                                                {voucher.reversed && (
                                                    <Badge variant="secondary">
                                                        {t('Reversed')}
                                                    </Badge>
                                                )}
                                            </span>
                                        </td>
                                        <td className="px-3 py-2">
                                            <span className="flex flex-wrap items-center gap-2">
                                                {formatCalendarDate(
                                                    voucher.document_date,
                                                    locale,
                                                )}
                                                {voucher.reported_late && (
                                                    <Badge variant="outline">
                                                        {t(
                                                            'Posted :date, reported late',
                                                            {
                                                                date: formatCalendarDate(
                                                                    voucher.posting_date,
                                                                    locale,
                                                                ),
                                                            },
                                                        )}
                                                    </Badge>
                                                )}
                                            </span>
                                        </td>
                                        <td className="hidden max-w-xs px-3 py-2 break-words md:table-cell">
                                            {voucher.narration ?? ''}
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {formatRupees(voucher.total_paise)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {book !== null && (!book.first || book.next !== null) && (
                    <nav
                        aria-label={t('Pages of vouchers')}
                        className="flex gap-3 text-sm"
                    >
                        {!book.first && (
                            <Link
                                href={index.url({
                                    query: { company: book.company_id },
                                })}
                                className="underline underline-offset-4"
                            >
                                {t('Newest')}
                            </Link>
                        )}
                        {book.next !== null && (
                            <Link
                                href={index.url({
                                    query: {
                                        company: book.company_id,
                                        before: book.next,
                                    },
                                })}
                                className="underline underline-offset-4"
                            >
                                {t('Older')}
                            </Link>
                        )}
                    </nav>
                )}
            </div>
        </>
    );
}

VouchersPage.layout = {
    breadcrumbs: [{ title: tk('Vouchers'), href: index() }],
};
