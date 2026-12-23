import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { formatCalendarDate, formatDateTime } from '@/lib/dates';
import { useTrans } from '@/lib/i18n';
import { index } from '@/routes/bills';
import { show as voucherRoute } from '@/routes/vouchers';
import type { Printed } from './copy-printer';
import type { ReviewFlag } from './bill-types';
import { ReviewBadges } from './bill-filters';

/** What both views show around a bill or credit note (BillView::around). */
export type DocumentAround = {
    id: string;
    number: string;
    branch: { id: string; name: string };
    company: string;
    document_date: string;
    issued_at: string;
    counter: { id: string; name: string };
    issued_by: string;
    shift: {
        id: string;
        business_date: string;
        opened_at: string;
        opened_by: string;
    } | null;
    voucher: {
        id: string;
        number: string;
        posting_date: string;
        reported_late: boolean;
        /** Whether the viewer may open it (accounts.view). */
        link: boolean;
    } | null;
    printed: Printed;
    may_reprint: boolean;
    paper: string;
    flags: ReviewFlag[];
};

/** The document's place, people, shift, voucher and review flags. */
export default function DocumentDetails({
    document,
    children,
}: {
    document: DocumentAround;
    /** More rows, such as the bill it was against. */
    children?: ReactNode;
}) {
    const { t, locale } = useTrans();
    const voucher = document.voucher;

    return (
        <dl className="grid gap-x-8 gap-y-3 rounded-xl border p-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
            <Row term={t('Date')}>
                {formatCalendarDate(document.document_date, locale)}
                <span className="block text-muted-foreground">
                    {t('Saved :when', {
                        when: formatDateTime(document.issued_at, locale),
                    })}
                </span>
            </Row>
            <Row term={t('Counter')}>
                {t(':counter, :branch', {
                    counter: document.counter.name,
                    branch: document.branch.name,
                })}
                <span className="block text-muted-foreground">
                    {document.company}
                </span>
            </Row>
            <Row term={t('Saved by')}>{document.issued_by}</Row>
            <Row term={t('Shift')}>
                {document.shift === null ? (
                    t('No shift')
                ) : (
                    <>
                        {t('Opened :when by :who', {
                            when: formatDateTime(
                                document.shift.opened_at,
                                locale,
                            ),
                            who: document.shift.opened_by,
                        })}
                        <Link
                            href={index.url({
                                query: {
                                    branch: document.branch.id,
                                    shift: document.shift.id,
                                },
                            })}
                            className="block underline underline-offset-4"
                        >
                            {t('Bills in this shift')}
                        </Link>
                    </>
                )}
            </Row>
            <Row term={t('Voucher')}>
                {voucher === null ? (
                    t('Not posted yet')
                ) : (
                    <>
                        {voucher.link ? (
                            <Link
                                href={voucherRoute.url(voucher.id)}
                                className="underline underline-offset-4"
                            >
                                {voucher.number}
                            </Link>
                        ) : (
                            voucher.number
                        )}
                        <span className="block text-muted-foreground">
                            {t('Posted :date', {
                                date: formatCalendarDate(
                                    voucher.posting_date,
                                    locale,
                                ),
                            })}
                        </span>
                    </>
                )}
            </Row>
            {document.flags.length > 0 && (
                <Row term={t('To review')}>
                    <span className="flex flex-wrap gap-1">
                        <ReviewBadges flags={document.flags} />
                    </span>
                </Row>
            )}
            {children}
        </dl>
    );
}

export function Row({ term, children }: { term: string; children: ReactNode }) {
    return (
        <div>
            <dt className="text-muted-foreground">{term}</dt>
            <dd className="mt-0.5">{children}</dd>
        </div>
    );
}
