import { EmptyState } from '@local-pos/ui';
import { Form, Head } from '@inertiajs/react';
import { CalendarDays } from 'lucide-react';
import type { CompanyOption } from '@/components/company-picker';
import CompanyPicker from '@/components/company-picker';
import DateField from '@/components/date-field';
import FormErrors from '@/components/form-errors';
import FormField from '@/components/form-field';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatCalendarDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import {
    annualReturn,
    begin,
    index,
    lock,
    open,
    unlock,
} from '@/routes/financial-years';

type Books = {
    company_id: string;
    begin_on: string | null;
    locked_through: string | null;
    years: {
        id: string;
        label: string;
        starts_on: string;
        ends_on: string;
        current: boolean;
        ended: boolean;
        annual_return_filed_on: string | null;
        /** The last day a credit note reduces GST on its bills (CGST s.34(2)). */
        credit_notes_until: string;
    }[];
    /** "2027-28", or null when it is open already. */
    next: string | null;
    earliest: string;
    latest: string;
    today: string;
    yesterday: string;
    last_month_end: string;
    has_postings: boolean;
    canManage: boolean;
    canLock: boolean;
};

type Props = {
    companies: CompanyOption[];
    books: Books | null;
};

const textareaClass =
    'min-h-20 w-full rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * A company's financial years (ADR 0031): the day its books begin, the
 * years open, and the day they are locked up to. Only Admins lock and
 * unlock; unlocking needs a reason and tells the owner.
 */
export default function FinancialYearsPage({ companies, books }: Props) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Financial years')} />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <Heading
                    title={t('Financial years')}
                    description={t(
                        'When your books begin, and up to which day they are locked. A new year opens by itself on 1 April.',
                    )}
                />
                <CompanyPicker
                    companies={companies}
                    current={books?.company_id ?? null}
                    href={(id) => index.url({ query: { company: id } })}
                />

                {books === null ? (
                    <EmptyState
                        icon={<CalendarDays />}
                        title={t('No financial years yet')}
                        description={t(
                            'They’re added when you save your business profile.',
                        )}
                    />
                ) : (
                    <div key={books.company_id} className="grid gap-8">
                        <Years books={books} />
                        <Begin books={books} />
                        <Lock books={books} />
                        <AnnualReturns books={books} />
                    </div>
                )}
            </div>
        </>
    );
}

function CompanyField({ books }: { books: Books }) {
    return <input type="hidden" name="company_id" value={books.company_id} />;
}

function Years({ books }: { books: Books }) {
    const { t, locale } = useTrans();

    return (
        <section aria-labelledby="years-heading" className="grid gap-3">
            <h2 id="years-heading" className="text-lg font-semibold">
                {t('Open years')}
            </h2>
            <ul className="grid gap-2">
                {books.years.map((year) => (
                    <li
                        key={year.id}
                        className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl border px-4 py-3"
                    >
                        <span className="font-semibold">{year.label}</span>
                        <span className="text-sm text-muted-foreground">
                            {t(':from to :to', {
                                from: formatCalendarDate(
                                    year.starts_on,
                                    locale,
                                ),
                                to: formatCalendarDate(year.ends_on, locale),
                            })}
                        </span>
                        {year.current && <Badge>{t('This year')}</Badge>}
                        <LockBadge year={year} through={books.locked_through} />
                    </li>
                ))}
            </ul>
            {books.canManage && books.next !== null && (
                <Form
                    noValidate
                    {...open.form()}
                    options={{ preserveScroll: true }}
                    className="grid gap-2"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors errors={errors} />
                            <CompanyField books={books} />
                            <div>
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="secondary"
                                    disabled={processing}
                                >
                                    {t('Open :year now', {
                                        year: books.next ?? '',
                                    })}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            )}
        </section>
    );
}

function LockBadge({
    year,
    through,
}: {
    year: Books['years'][number];
    through: string | null;
}) {
    const { t } = useTrans();

    if (through === null || through < year.starts_on) {
        return null;
    }

    return (
        <Badge variant="secondary">
            {through >= year.ends_on ? t('Locked') : t('Partly locked')}
        </Badge>
    );
}

function Begin({ books }: { books: Books }) {
    const { t, locale } = useTrans();

    return (
        <section
            aria-labelledby="begin-heading"
            className="grid max-w-xl gap-3 rounded-xl border p-4"
        >
            <h2 id="begin-heading" className="text-lg font-semibold">
                {t('When your books begin')}
            </h2>
            <p className="text-sm">
                {t(
                    'Your books begin on :date. Nothing can be entered before that day.',
                    { date: formatCalendarDate(books.begin_on, locale) },
                )}
            </p>
            {books.has_postings && (
                <p className="text-sm text-muted-foreground">
                    {t('Fixed: entries have been posted.')}
                </p>
            )}
            {!books.has_postings &&
                books.canManage &&
                books.locked_through !== null && (
                    <p className="text-sm text-muted-foreground">
                        {t('To change the day, unlock the books first.')}
                    </p>
                )}
            {!books.has_postings &&
                books.canManage &&
                books.locked_through === null && (
                    <Form
                        noValidate
                        {...begin.form()}
                        options={{ preserveScroll: true }}
                        className="grid gap-3"
                    >
                        {({ processing, errors }) => (
                            <>
                                <FormErrors errors={errors} />
                                <CompanyField books={books} />
                                <DateField
                                    id="books-begin-on"
                                    name="books_begin_on"
                                    label={t('Books begin on')}
                                    min={books.earliest}
                                    max={books.latest}
                                    defaultValue={books.begin_on ?? ''}
                                    shown={(date) => t('From :date', { date })}
                                    error={errors.books_begin_on}
                                />
                                <div>
                                    <Button
                                        type="submit"
                                        size="sm"
                                        variant="secondary"
                                        disabled={processing}
                                    >
                                        {t('Change the day')}
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                )}
        </section>
    );
}

/** The end of last month, unless it is already locked or before the books. */
function suggestedLock(books: Books): string {
    const day = books.last_month_end;

    if (books.begin_on === null || day < books.begin_on) {
        return '';
    }

    return books.locked_through !== null && day <= books.locked_through
        ? ''
        : day;
}

function Lock({ books }: { books: Books }) {
    const { t, locale } = useTrans();

    return (
        <section
            aria-labelledby="lock-heading"
            className="grid max-w-xl gap-4 rounded-xl border p-4"
        >
            <h2 id="lock-heading" className="text-lg font-semibold">
                {t('Locking the books')}
            </h2>
            <p className="text-sm">
                {books.locked_through === null
                    ? t(
                          'The books are not locked. Lock them after filing a GST return, so nothing in it can change.',
                      )
                    : t(
                          'The books are locked up to :date. Nothing can be entered on or before that day.',
                          {
                              date: formatCalendarDate(
                                  books.locked_through,
                                  locale,
                              ),
                          },
                      )}
            </p>
            {books.canLock ? (
                <LockForm
                    // Back to a new suggestion after each lock.
                    key={`lock-${books.locked_through ?? ''}`}
                    books={books}
                />
            ) : (
                <p className="text-sm text-muted-foreground">
                    {t('Only an Admin can lock or unlock the books.')}
                </p>
            )}
            {books.canLock && books.locked_through !== null && (
                <UnlockForm
                    key={`unlock-${books.locked_through}`}
                    books={books}
                />
            )}
        </section>
    );
}

function LockForm({ books }: { books: Books }) {
    const { t } = useTrans();

    return (
        <Form
            noValidate
            {...lock.form()}
            options={{ preserveScroll: true }}
            className="grid gap-3"
        >
            {({ processing, errors }) => (
                <>
                    <FormErrors errors={errors} />
                    <CompanyField books={books} />
                    <DateField
                        id="locked-through"
                        name="locked_through"
                        label={t('Lock up to')}
                        min={books.begin_on ?? undefined}
                        max={books.yesterday}
                        defaultValue={suggestedLock(books)}
                        shown={(date) =>
                            t('Up to and including :date', { date })
                        }
                        error={errors.locked_through}
                    />
                    <div>
                        <Button type="submit" disabled={processing}>
                            {t('Lock the books')}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

function UnlockForm({ books }: { books: Books }) {
    const { t } = useTrans();

    return (
        <details>
            <summary className="cursor-pointer text-sm font-medium underline-offset-4 hover:underline">
                {t('Unlock the books')}
            </summary>
            <Form
                noValidate
                {...unlock.form()}
                options={{ preserveScroll: true }}
                className="mt-3 grid gap-3"
            >
                {({ processing, errors }) => (
                    <>
                        <FormErrors errors={errors} />
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'The owner is told, and the reason goes into the audit log.',
                            )}
                        </p>
                        <CompanyField books={books} />
                        <DateField
                            id="unlocked-to"
                            name="unlocked_to"
                            label={t(
                                'Keep locked up to (leave empty to unlock everything)',
                            )}
                            min={books.begin_on ?? undefined}
                            max={books.locked_through ?? undefined}
                            defaultValue=""
                            required={false}
                            shown={(date) =>
                                t('Up to and including :date', { date })
                            }
                            error={errors.unlocked_to}
                        />
                        <FormField
                            id="unlock-reason"
                            label={t('Reason')}
                            error={errors.reason}
                        >
                            <textarea
                                id="unlock-reason"
                                name="reason"
                                required
                                maxLength={500}
                                className={textareaClass}
                            />
                        </FormField>
                        <div>
                            <Button
                                type="submit"
                                variant="destructive"
                                disabled={processing}
                            >
                                {t('Unlock the books')}
                            </Button>
                        </div>
                    </>
                )}
            </Form>
        </details>
    );
}

/**
 * When each ended year's annual return was filed (CGST s.34(2), ADR 0041):
 * after it, or after 30 November following the year if earlier, a credit
 * note against that year's bills can't reduce GST.
 */
function AnnualReturns({ books }: { books: Books }) {
    const { t, locale } = useTrans();
    const ended = books.years.filter((year) => year.ended);

    if (ended.length === 0) {
        return null;
    }

    return (
        <section
            aria-labelledby="annual-returns-heading"
            className="grid max-w-xl gap-4 rounded-xl border p-4"
        >
            <h2 id="annual-returns-heading" className="text-lg font-semibold">
                {t('Annual returns')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'A credit note reduces GST on a year’s bills only up to 30 November after the year, or the day its annual return was filed, if that is earlier.',
                )}
            </p>
            {ended.map((year) => (
                <div key={year.id} className="grid gap-2">
                    <h3 className="font-medium">{year.label}</h3>
                    <p className="text-sm">
                        {t(
                            'Credit notes reduce GST on this year’s bills up to :date.',
                            {
                                date: formatCalendarDate(
                                    year.credit_notes_until,
                                    locale,
                                ),
                            },
                        )}
                    </p>
                    {books.canManage && (
                        <Form
                            noValidate
                            {...annualReturn.form()}
                            options={{ preserveScroll: true }}
                            className="grid gap-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <FormErrors errors={errors} />
                                    <CompanyField books={books} />
                                    <input
                                        type="hidden"
                                        name="financial_year_id"
                                        value={year.id}
                                    />
                                    <DateField
                                        id={`annual-return-${year.id}`}
                                        name="annual_return_filed_on"
                                        label={t(
                                            'Annual return for :year filed on (leave empty if not filed)',
                                            { year: year.label },
                                        )}
                                        min={year.ends_on}
                                        max={books.today}
                                        defaultValue={
                                            year.annual_return_filed_on ?? ''
                                        }
                                        required={false}
                                        shown={(date) =>
                                            t('Filed on :date', { date })
                                        }
                                        error={errors.annual_return_filed_on}
                                    />
                                    <div>
                                        <Button
                                            type="submit"
                                            size="sm"
                                            variant="secondary"
                                            disabled={processing}
                                        >
                                            {t('Save the date')}
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    )}
                </div>
            ))}
        </section>
    );
}

FinancialYearsPage.layout = {
    breadcrumbs: [{ title: tk('Financial years'), href: index() }],
};
