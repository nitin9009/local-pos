import { EmptyState, moveReasonLabel } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { Bell } from 'lucide-react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { tk, useTrans } from '@/lib/i18n';
import { index as devicesIndex } from '@/routes/devices';
import { index as financialYearsIndex } from '@/routes/financial-years';
import { index as noticesIndex, read, readAll } from '@/routes/notices';
import { index as peopleIndex } from '@/routes/people';
import { creditNote, invoice } from '@/routes/bills';
import { index as shiftsIndex } from '@/routes/shifts';
import { index as supportAccessIndex } from '@/routes/support-access';
import { formatCalendarDate, formatDateTime, formatMonth } from '@/lib/dates';
import { formatRupees } from '@/lib/money';

type Notice = {
    id: string;
    kind: string;
    data: Record<string, string | number | boolean | null>;
    read: boolean;
    created_at: string;
};

/**
 * The member's own notices in this business (ADR 0023 amendment). Each is
 * written in the reader's language from its kind and data.
 */
export default function NoticesIndex({
    notices,
    may_view_bills: mayViewBills,
}: {
    notices: Notice[];
    /** Whether a notice naming a bill links to it (sales.view, S8). */
    may_view_bills: boolean;
}) {
    const { t } = useTrans();
    const unread = notices.some((notice) => !notice.read);

    return (
        <>
            <Head title={t('Notices')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Notices')}
                    description={t(
                        'Things in this business that need your attention.',
                    )}
                />

                {unread && (
                    <Form
                        noValidate
                        {...readAll.form()}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <>
                                <FormErrors />
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="secondary"
                                    disabled={processing}
                                >
                                    {t('Mark all as read')}
                                </Button>
                            </>
                        )}
                    </Form>
                )}

                {notices.length === 0 ? (
                    <EmptyState
                        icon={<Bell />}
                        title={t('No notices')}
                        description={t('You’re all caught up.')}
                    />
                ) : (
                    <ul className="grid gap-3">
                        {notices.map((notice) => (
                            <NoticeItem
                                key={notice.id}
                                notice={notice}
                                mayViewBills={mayViewBills}
                            />
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

function NoticeItem({
    notice,
    mayViewBills,
}: {
    notice: Notice;
    mayViewBills: boolean;
}) {
    const { t, locale } = useTrans();
    // Notices from S8 on name the document by ID too; older ones don't.
    const invoiceId = notice.data.invoice_id;
    const noteId = notice.data.credit_note_id;

    return (
        <li className="grid gap-2 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                {!notice.read && <Badge>{t('New')}</Badge>}
                <time
                    dateTime={notice.created_at}
                    className="text-sm text-muted-foreground"
                >
                    {formatDateTime(notice.created_at, locale)}
                </time>
            </div>
            <NoticeText notice={notice} />
            {mayViewBills && typeof invoiceId === 'string' && (
                <Link
                    href={invoice.url(invoiceId)}
                    className="text-sm underline underline-offset-4"
                >
                    {t('Open the bill')}
                </Link>
            )}
            {mayViewBills && typeof noteId === 'string' && (
                <Link
                    href={creditNote.url(noteId)}
                    className="text-sm underline underline-offset-4"
                >
                    {t('Open the credit note')}
                </Link>
            )}
            {!notice.read && (
                <Form
                    noValidate
                    {...read.form(notice.id)}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <>
                            <FormErrors />
                            <Button
                                type="submit"
                                size="sm"
                                variant="ghost"
                                disabled={processing}
                            >
                                {t('Mark as read')}
                            </Button>
                        </>
                    )}
                </Form>
            )}
        </li>
    );
}

function NoticeText({ notice }: { notice: Notice }) {
    const { t, tc, locale } = useTrans();

    if (notice.kind === 'books.unlocked') {
        const replace = {
            name: String(notice.data.name ?? ''),
            company: String(notice.data.company ?? ''),
            from: formatCalendarDate(String(notice.data.from ?? ''), locale),
            to: formatCalendarDate(String(notice.data.to ?? ''), locale),
        };

        return (
            <p className="text-sm">
                {notice.data.to === null
                    ? t(
                          ':name unlocked the books of :company, which were locked up to :from.',
                          replace,
                      )
                    : t(
                          ':name unlocked the books of :company. They were locked up to :from, and are now locked up to :to.',
                          replace,
                      )}{' '}
                {typeof notice.data.reason === 'string' &&
                    notice.data.reason !== '' && (
                        <>
                            {t('Reason: :reason', {
                                reason: notice.data.reason,
                            })}{' '}
                        </>
                    )}
                <Link
                    href={financialYearsIndex()}
                    className="underline underline-offset-4"
                >
                    {t('See the financial years')}
                </Link>
            </p>
        );
    }

    if (notice.kind === 'cashier.pin_lockouts') {
        return (
            <p className="text-sm">
                {t(
                    ':name was locked out of their counter PIN :count times in 24 hours. Check who is trying it, then unlock or reset it on the People page.',
                    {
                        name: String(notice.data.name ?? ''),
                        count: Number(notice.data.locks ?? 0),
                    },
                )}{' '}
                <Link
                    href={peopleIndex()}
                    className="underline underline-offset-4"
                >
                    {t('Open People')}
                </Link>
            </p>
        );
    }

    // Device-issued numbers (ADR 0037).
    const numbers = {
        counter: String(notice.data.counter ?? ''),
        device: String(notice.data.device ?? ''),
        number: String(notice.data.number ?? ''),
        highest: String(notice.data.highest ?? ''),
    };
    const creditNote = notice.data.doc_type === 'credit_note';
    const billOfSupply = notice.data.doc_type === 'bill_of_supply';

    if (notice.kind === 'numbers.quarantined') {
        return (
            <p className="text-sm">
                {notice.data.reason === 'after_handover'
                    ? t(
                          'Bill :number from :device at :counter was put aside: that PC was replaced, and the number comes after the last one recorded for it. The bill was printed, so check it with the counter.',
                          numbers,
                      )
                    : t(
                          'Bill :number from :device at :counter was put aside: that number was already recorded for another bill. The bill was printed, so check it with the counter.',
                          numbers,
                      )}
            </p>
        );
    }

    if (notice.kind === 'numbers.jumped') {
        return (
            <p className="text-sm">
                {tc(
                    ':device at :counter jumped to :number, skipping :count number. Check the PC’s settings.|:device at :counter jumped to :number, skipping :count numbers. Check the PC’s settings.',
                    Number(notice.data.skipped ?? 0),
                    numbers,
                )}
            </p>
        );
    }

    if (notice.kind === 'numbers.nearly_full') {
        return (
            <p className="text-sm">
                {creditNote
                    ? t(
                          ':counter has used 90% of this year’s credit note numbers: it has reached :number, and the last is :highest. Widen the running number in the format before it runs out.',
                          numbers,
                      )
                    : billOfSupply
                      ? t(
                            ':counter has used 90% of this year’s bill of supply numbers: it has reached :number, and the last is :highest. Widen the running number in the format before it runs out.',
                            numbers,
                        )
                      : t(
                            ':counter has used 90% of this year’s invoice numbers: it has reached :number, and the last is :highest. Widen the running number in the format before it runs out.',
                            numbers,
                        )}
            </p>
        );
    }

    // Counter sync (ADR 0039).
    if (notice.kind === 'sync.sequence_conflict') {
        return (
            <p className="text-sm">
                {t(
                    ':device at :counter sent entries the server already has, with other content: a forged batch, or a PC restored from a backup. Its new entries are refused. Revoke it and record its last numbers.',
                    numbers,
                )}{' '}
                <Link
                    href={devicesIndex()}
                    className="underline underline-offset-4"
                >
                    {t('Open Counters and devices')}
                </Link>
            </p>
        );
    }

    if (notice.kind === 'sync.sequence_jumped') {
        return (
            <p className="text-sm">
                {tc(
                    ':device at :counter skipped :count entry in its sequence: it never arrived. Check the PC.|:device at :counter skipped :count entries in its sequence: they never arrived. Check the PC.',
                    Number(notice.data.skipped ?? 0),
                    numbers,
                )}
            </p>
        );
    }

    if (notice.kind === 'sync.held') {
        return (
            <p className="text-sm">
                {notice.data.revoked
                    ? tc(
                          ':device at :counter sent :count entry after it was revoked. It waits for an Admin to accept or reject it.|:device at :counter sent :count entries after it was revoked. They wait for an Admin to accept or reject them.',
                          Number(notice.data.count ?? 0),
                          numbers,
                      )
                    : tc(
                          ':count entry from :device at :counter couldn’t be applied. It waits for an Admin to accept or reject it.|:count entries from :device at :counter couldn’t be applied. They wait for an Admin to accept or reject them.',
                          Number(notice.data.count ?? 0),
                          numbers,
                      )}{' '}
                <Link
                    href={devicesIndex()}
                    className="underline underline-offset-4"
                >
                    {t('Open Counters and devices')}
                </Link>
            </p>
        );
    }

    if (notice.kind === 'sync.bill_held') {
        return (
            <p className="text-sm">
                {notice.data.kind === 'credit_note'
                    ? t(
                          'Credit note :number from :device at :counter is recorded but couldn’t be posted: :reason. It waits for an Admin to accept or reject it.',
                          {
                              ...numbers,
                              reason: billHoldReason(notice.data.reason, t),
                          },
                      )
                    : t(
                          'Bill :number from :device at :counter is recorded but couldn’t be posted: :reason. It waits for an Admin to accept or reject it.',
                          {
                              ...numbers,
                              reason: billHoldReason(notice.data.reason, t),
                          },
                      )}{' '}
                <Link
                    href={devicesIndex()}
                    className="underline underline-offset-4"
                >
                    {t('Open Counters and devices')}
                </Link>
            </p>
        );
    }

    if (notice.kind === 'sales.reported_late') {
        return (
            <p className="text-sm">
                {t(
                    'Bill :number of :company, dated :date, was posted on :posted because the books were locked. Report it in the return for :period.',
                    {
                        number: String(notice.data.number ?? ''),
                        company: String(notice.data.company ?? ''),
                        date: formatCalendarDate(
                            String(notice.data.document_date ?? ''),
                            locale,
                        ),
                        posted: formatCalendarDate(
                            String(notice.data.posting_date ?? ''),
                            locale,
                        ),
                        period: formatMonth(
                            String(notice.data.period ?? ''),
                            locale,
                        ),
                    },
                )}
            </p>
        );
    }

    if (notice.kind === 'sales.return_reported_late') {
        return (
            <p className="text-sm">
                {t(
                    'Credit note :number of :company, dated :date, was posted on :posted because the books were locked. Report it in the return for :period.',
                    {
                        number: String(notice.data.number ?? ''),
                        company: String(notice.data.company ?? ''),
                        date: formatCalendarDate(
                            String(notice.data.document_date ?? ''),
                            locale,
                        ),
                        posted: formatCalendarDate(
                            String(notice.data.posting_date ?? ''),
                            locale,
                        ),
                        period: formatMonth(
                            String(notice.data.period ?? ''),
                            locale,
                        ),
                    },
                )}
            </p>
        );
    }

    if (notice.kind === 'sales.over_credit_limit') {
        const over = formatRupees(Number(notice.data.over_paise ?? 0));
        const number = String(notice.data.number ?? '');
        const company = String(notice.data.company ?? '');

        return (
            <p className="text-sm">
                {notice.data.party === null || notice.data.party === undefined
                    ? t(
                          'Bill :number of :company took its customer ₹:over over their credit limit.',
                          { number, company, over },
                      )
                    : t(
                          'Bill :number of :company took :customer ₹:over over their credit limit.',
                          {
                              number,
                              company,
                              over,
                              customer: String(notice.data.party),
                          },
                      )}
            </p>
        );
    }

    if (notice.kind === 'shifts.awaiting_approval') {
        const difference = Number(notice.data.difference_paise ?? 0);
        const about = {
            name: String(notice.data.closed_by ?? ''),
            counter: String(notice.data.counter ?? ''),
            branch: String(notice.data.branch ?? ''),
            amount: formatRupees(Math.abs(difference)),
        };

        const branchId =
            typeof notice.data.branch_id === 'string'
                ? notice.data.branch_id
                : null;

        return (
            <p className="text-sm">
                {difference < 0
                    ? t(
                          ':name closed the shift at :counter, :branch, with the cash short by ₹:amount.',
                          about,
                      )
                    : t(
                          ':name closed the shift at :counter, :branch, with the cash over by ₹:amount.',
                          about,
                      )}{' '}
                <Link
                    href={shiftsIndex.url(
                        branchId === null
                            ? undefined
                            : { query: { branch: branchId } },
                    )}
                    className="font-medium underline underline-offset-4"
                >
                    {t('Approve it on the Shifts page.')}
                </Link>
            </p>
        );
    }

    if (notice.kind === 'shifts.open_long') {
        return (
            <p className="text-sm">
                {t(
                    'The shift at :counter, :branch, opened :opened and held by :holder, has been open more than a day.',
                    {
                        counter: String(notice.data.counter ?? ''),
                        branch: String(notice.data.branch ?? ''),
                        opened: formatDateTime(
                            String(notice.data.opened_at ?? ''),
                            locale,
                        ),
                        holder: String(notice.data.holder ?? ''),
                    },
                )}
            </p>
        );
    }

    if (notice.kind === 'shifts.difference_reported_late') {
        return (
            <p className="text-sm">
                {t(
                    'Cash difference :number at :counter of :company, closed on :date, was posted on :posted because the books were locked.',
                    {
                        number: String(notice.data.number ?? ''),
                        counter: String(notice.data.counter ?? ''),
                        company: String(notice.data.company ?? ''),
                        date: formatCalendarDate(
                            String(notice.data.document_date ?? ''),
                            locale,
                        ),
                        posted: formatCalendarDate(
                            String(notice.data.posting_date ?? ''),
                            locale,
                        ),
                    },
                )}
            </p>
        );
    }

    if (notice.kind === 'shifts.pay_reported_late') {
        return (
            <p className="text-sm">
                {t(
                    'Cash moved at :counter of :company on :date, :number, was posted on :posted because the books were locked.',
                    {
                        number: String(notice.data.number ?? ''),
                        counter: String(notice.data.counter ?? ''),
                        company: String(notice.data.company ?? ''),
                        date: formatCalendarDate(
                            String(notice.data.document_date ?? ''),
                            locale,
                        ),
                        posted: formatCalendarDate(
                            String(notice.data.posting_date ?? ''),
                            locale,
                        ),
                    },
                )}
            </p>
        );
    }

    if (notice.kind === 'shifts.pay_held') {
        const what = String(notice.data.what ?? '');

        return (
            <p className="text-sm">
                {t(
                    ':what of ₹:amount from :device at :counter couldn’t be posted: :reason. The cash has moved; an Admin decides how it posts.',
                    {
                        what: moveReasonLabel(
                            what,
                            what === 'owner_capital' ? 'in' : 'out',
                            t,
                            notice.data.by_directors === true,
                        ),
                        amount: formatRupees(
                            Number(notice.data.amount_paise ?? 0),
                        ),
                        device: String(notice.data.device ?? ''),
                        counter: String(notice.data.counter ?? ''),
                        reason: payHoldReason(
                            String(notice.data.reason ?? ''),
                            t,
                        ),
                    },
                )}{' '}
                <Link
                    href={devicesIndex()}
                    className="underline underline-offset-4"
                >
                    {t('Open Counters and devices')}
                </Link>
            </p>
        );
    }

    if (notice.kind === 'parties.possible_duplicate') {
        return (
            <p className="text-sm">
                {t(
                    ':device at :counter added a customer whose phone number is already saved for another party. Check the customers list for a duplicate.',
                    numbers,
                )}
            </p>
        );
    }

    const name = String(notice.data.name ?? '');
    const support: Record<string, string> = {
        'support.requested': t(
            ':name from support asks to see your business for :minutes minutes. Reason: :reason',
            {
                name,
                minutes: Number(notice.data.minutes ?? 0),
                reason: String(notice.data.reason ?? ''),
            },
        ),
        'support.entered': t(':name from support has entered your business.', {
            name,
        }),
        'support.elevation_requested': t(
            ':name from support asks to make changes for :minutes minutes. Reason: :reason',
            {
                name,
                minutes: Number(notice.data.minutes ?? 0),
                reason: String(notice.data.reason ?? ''),
            },
        ),
        'support.elevation_approved': t(
            'Write access for :name from support was approved.',
            { name },
        ),
        'support.elevation_used': t(
            ':name from support has started making changes.',
            { name },
        ),
        'support.ended':
            notice.data.how === 'expired'
                ? t('Support access for :name has expired.', { name })
                : t('Support access for :name has ended.', { name }),
    };

    if (notice.kind in support) {
        return (
            <p className="text-sm">
                {support[notice.kind]}{' '}
                <Link
                    href={supportAccessIndex()}
                    className="underline underline-offset-4"
                >
                    {t('Open support access')}
                </Link>
            </p>
        );
    }

    return (
        <p className="text-sm">
            {t('A notice of a kind this page can’t show.')}
        </p>
    );
}

NoticesIndex.layout = {
    breadcrumbs: [
        {
            title: tk('Notices'),
            href: noticesIndex(),
        },
    ],
};

/** Why a counter app's pay-out was held (S7b-3b), in a sentence. */
function payHoldReason(
    reason: string,
    t: ReturnType<typeof useTrans>['t'],
): string {
    switch (reason) {
        case 'account_not_chosen':
            return t('its account isn’t one of the petty expense accounts');
        case 'unknown_account':
            return t('its account isn’t in the company’s chart');
        case 'account_archived':
            return t('its account is archived');
        case 'no_open_year':
            return t('no financial year covers its date');
        case 'director_not_named':
            return t('it names no director');
        case 'unknown_director':
            return t('the director it names isn’t on the server');
        default:
            return t('the server couldn’t post it');
    }
}

/** Why the poster held a counter's bill (ADR 0044), in a sentence. */
function billHoldReason(
    reason: unknown,
    t: ReturnType<typeof useTrans>['t'],
): string {
    switch (reason) {
        case 'figures_inconsistent':
            return t('its figures don’t add up');
        case 'bill_held':
            return t('the bill it returns is held');
        case 'bill_rejected':
            return t('the bill it returns was rejected');
        case 'return_exceeds_sale':
            return t('it returns more than is left on its bill');
        case 'unknown_item':
            return t('an item on it isn’t on the server');
        case 'no_open_year':
            return t('no financial year covers its date');
        case 'customer_refused':
            return t('its customer wasn’t found');
        case 'old_format':
            return t('it was sent in an old format');
        default:
            return t('the server couldn’t post it');
    }
}
