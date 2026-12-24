import { balanceText, EmptyState } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { Building2 } from 'lucide-react';
import { useState } from 'react';
import { ActionButton, ConfirmAction } from '@/components/confirm-action';
import DateField from '@/components/date-field';
import FormErrors from '@/components/form-errors';
import FormField from '@/components/form-field';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDate } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { selectClass } from '@/lib/select';
import {
    index as companiesIndex,
    store as storeCompany,
} from '@/routes/companies';
import { index as settingsIndex } from '@/routes/business-settings';
import { store as storeBranch } from '@/routes/companies/branches';
import {
    archive as archiveDirector,
    restore as restoreDirector,
    store as storeDirector,
} from '@/routes/companies/directors';
import { create as createJournal } from '@/routes/journals';

type Company = {
    id: string;
    name: string;
    legal_name: string | null;
    gstin: string | null;
    state: string;
    books_begin_on: string | null;
    /** Its bills print "No address set" until it has one. */
    has_address: boolean;
    branches: { id: string; name: string; code: string }[];
    can_add_branch: boolean;
    /** Its owners are directors: their cash is each director's loan (ADR 0044 D2). */
    by_directors: boolean;
    directors: Director[];
    can_manage_directors: boolean;
    /** What the shared Directors' loan account still holds (in credit above nil), to split by journal (D6). */
    shared_loan_paise: number;
    can_post_journal: boolean;
};

type Director = {
    id: string;
    name: string;
    din: string | null;
    archived: boolean;
};

type State = { code: string; name: string };

type Props = {
    companies: Company[];
    canAdd: boolean;
    states: State[];
    defaultBooksBegin: string;
};

/**
 * Companies and branches (ADR 0045): each company with its GSTIN, state,
 * the day its books begin and its branches. An Admin adds a company (its
 * chart of accounts and financial years come with it) or a branch (with
 * its main godown). A company's details are changed in Business settings.
 */
export default function CompaniesIndex({
    companies,
    canAdd,
    states,
    defaultBooksBegin,
}: Props) {
    const { t } = useTrans();
    const branchable = companies.filter((company) => company.can_add_branch);

    return (
        <>
            <Head title={t('Companies and branches')} />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <Heading
                    title={t('Companies and branches')}
                    description={t(
                        'Each GSTIN is a company, with its own books, invoice series and branches. Change a company’s details under Settings, Business profile.',
                    )}
                />

                {companies.length === 0 ? (
                    <EmptyState
                        icon={<Building2 />}
                        title={t('No companies to show')}
                        description={t(
                            'You can see only the companies where you hold that permission.',
                        )}
                    />
                ) : (
                    <section
                        aria-labelledby="companies-heading"
                        className="grid gap-4"
                    >
                        <h2
                            id="companies-heading"
                            className="text-lg font-semibold"
                        >
                            {t('Companies')}
                        </h2>
                        <ul className="grid gap-4 lg:grid-cols-2">
                            {companies.map((company) => (
                                <CompanyCard
                                    key={company.id}
                                    company={company}
                                />
                            ))}
                        </ul>
                    </section>
                )}

                <div className="grid gap-8 lg:grid-cols-2">
                    {canAdd && (
                        <AddCompany
                            // A new form once a company is added: every field
                            // back to its default, the books' day included.
                            key={companies.length}
                            states={states}
                            defaultBooksBegin={defaultBooksBegin}
                        />
                    )}
                    {branchable.length > 0 && (
                        <AddBranch companies={branchable} />
                    )}
                </div>
            </div>
        </>
    );
}

function CompanyCard({ company }: { company: Company }) {
    const { t, locale } = useTrans();

    return (
        <li className="grid gap-3 rounded-xl border p-4">
            <h3 className="text-base font-semibold">{company.name}</h3>
            {!company.has_address && (
                <p className="rounded-md border border-warning-foreground/40 bg-warning p-3 text-sm text-warning-foreground">
                    {t('No address yet: its bills print “No address set”.')}{' '}
                    <Link
                        href={settingsIndex({
                            query: { level: `company:${company.id}` },
                        })}
                        className="underline underline-offset-4"
                    >
                        {t('Add it in its business profile')}
                    </Link>
                </p>
            )}
            <dl className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-[auto_1fr]">
                {company.legal_name && (
                    <>
                        <dt className="text-muted-foreground">
                            {t('Legal name')}
                        </dt>
                        <dd>{company.legal_name}</dd>
                    </>
                )}
                <dt className="text-muted-foreground">{t('GSTIN')}</dt>
                <dd className="font-mono">
                    {company.gstin ?? (
                        <span className="font-sans">{t('Not registered')}</span>
                    )}
                </dd>
                <dt className="text-muted-foreground">{t('State')}</dt>
                <dd>{company.state}</dd>
                <dt className="text-muted-foreground">{t('Books begin on')}</dt>
                <dd>
                    {company.books_begin_on
                        ? formatDate(company.books_begin_on, locale)
                        : '—'}
                </dd>
                <dt className="text-muted-foreground">{t('Branches')}</dt>
                <dd>
                    {company.branches.length === 0 ? (
                        t('No branches yet')
                    ) : (
                        <ul className="grid gap-1">
                            {company.branches.map((branch) => (
                                <li key={branch.id}>
                                    {t(':name (:code)', {
                                        name: branch.name,
                                        code: branch.code,
                                    })}
                                </li>
                            ))}
                        </ul>
                    )}
                </dd>
            </dl>
            {(company.by_directors || company.directors.length > 0) && (
                <Directors company={company} />
            )}
        </li>
    );
}

/**
 * A company's directors (ADR 0044 D2): each has their own loan account
 * under Directors' loan accounts, which a director's cash at a drawer
 * posts to and is warned about on. While the shared account of S7b-3b
 * still holds a balance, it says so, with the journal that splits it (D6).
 */
function Directors({ company }: { company: Company }) {
    const { t, tc } = useTrans();
    const headingId = `directors-${company.id}-heading`;
    const inUse = company.directors.filter((director) => !director.archived);
    const archived = company.directors.filter((director) => director.archived);

    return (
        <section
            id={`directors-${company.id}`}
            aria-labelledby={headingId}
            className="grid gap-3 border-t pt-3"
        >
            <h4 id={headingId} className="font-semibold">
                {t('Directors')}
            </h4>
            <p className="text-sm text-muted-foreground">
                {t(
                    'Each director has their own loan account under Directors’ loan accounts. Their cash out of or into a drawer posts to it.',
                )}
            </p>
            {company.shared_loan_paise !== 0 && (
                <p className="rounded-md border border-warning-foreground/40 bg-warning p-3 text-sm text-warning-foreground">
                    {t(
                        'The shared Directors’ loan account still holds ₹:amount not yet split by director, so the warnings on a director’s cash may be too low.',
                        {
                            amount: balanceText(-company.shared_loan_paise, t),
                        },
                    )}{' '}
                    {company.can_post_journal ? (
                        <Link
                            href={createJournal({
                                query: { company: company.id },
                            })}
                            className="underline underline-offset-4"
                        >
                            {t('Post the journal that splits it')}
                        </Link>
                    ) : (
                        t('An Accountant posts the journal that splits it.')
                    )}
                </p>
            )}
            {inUse.length === 0 ? (
                <p className="text-sm">{t('No directors yet.')}</p>
            ) : (
                <ul className="grid gap-2">
                    {inUse.map((director) => (
                        <li
                            key={director.id}
                            className="flex flex-wrap items-center justify-between gap-2 text-sm"
                        >
                            <span id={`director-${director.id}`}>
                                {director.din === null
                                    ? director.name
                                    : t(':name (DIN :din)', {
                                          name: director.name,
                                          din: director.din,
                                      })}
                            </span>
                            {company.can_manage_directors && (
                                <ConfirmAction
                                    form={archiveDirector.form(director.id)}
                                    label={t('Archive')}
                                    describedBy={`director-${director.id}`}
                                    title={t('Archive “:name”?', {
                                        name: director.name,
                                    })}
                                    description={t(
                                        'Their cash can no longer be recorded at a drawer. Their loan account is archived too once its balance is nil; until then it stays, so the balance shows.',
                                    )}
                                    confirmLabel={t('Archive the director')}
                                />
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {archived.length > 0 && (
                <details className="text-sm">
                    <summary>
                        {tc(
                            '{1} :count archived director|[2,*] :count archived directors',
                            archived.length,
                        )}
                    </summary>
                    <ul className="mt-2 grid gap-2">
                        {archived.map((director) => (
                            <li
                                key={director.id}
                                className="flex flex-wrap items-center justify-between gap-2"
                            >
                                <span id={`archived-director-${director.id}`}>
                                    {director.name}
                                </span>
                                {company.can_manage_directors && (
                                    <ActionButton
                                        form={restoreDirector.form(director.id)}
                                        label={t('Restore')}
                                        describedBy={`archived-director-${director.id}`}
                                    />
                                )}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            {company.can_manage_directors && (
                <Form
                    noValidate
                    {...storeDirector.form()}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="grid gap-3 rounded-md border p-3"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors />
                            <input
                                type="hidden"
                                name="company_id"
                                value={company.id}
                            />
                            <FormField
                                id={`director-name-${company.id}`}
                                label={t('Director’s name')}
                                error={errors.name}
                            >
                                <Input
                                    id={`director-name-${company.id}`}
                                    name="name"
                                    required
                                    maxLength={100}
                                />
                            </FormField>
                            <FormField
                                id={`director-din-${company.id}`}
                                label={t('DIN (optional)')}
                                error={errors.din}
                            >
                                <Input
                                    id={`director-din-${company.id}`}
                                    name="din"
                                    inputMode="numeric"
                                    maxLength={8}
                                    autoComplete="off"
                                    className="font-mono"
                                />
                            </FormField>
                            <div>
                                <Button type="submit" disabled={processing}>
                                    {t('Add director')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            )}
        </section>
    );
}

function AddCompany({
    states,
    defaultBooksBegin,
}: {
    states: State[];
    defaultBooksBegin: string;
}) {
    const { t } = useTrans();
    const [gstin, setGstin] = useState('');
    const typed = gstin.trim().toUpperCase();
    // A GSTIN decides the state: its first two digits.
    const fromGstin =
        typed.length >= 2
            ? (states.find((state) => state.code === typed.slice(0, 2)) ?? null)
            : null;

    return (
        <section aria-labelledby="add-company-heading" className="grid gap-3">
            <h2 id="add-company-heading" className="text-lg font-semibold">
                {t('Add a company')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'It gets its own chart of accounts and financial years. Settings it doesn’t set itself come from the whole business.',
                )}
            </p>
            <Form
                noValidate
                {...storeCompany.form()}
                errorBag="company"
                options={{ preserveScroll: true }}
                resetOnSuccess
                onSuccess={() => setGstin('')}
                className="grid gap-3 rounded-xl border p-4"
            >
                {({ processing, errors }) => (
                    <>
                        <FormErrors />
                        <FormField
                            id="company-name"
                            label={t('Company name')}
                            error={errors.name}
                        >
                            <Input
                                id="company-name"
                                name="name"
                                required
                                maxLength={150}
                            />
                        </FormField>
                        <FormField
                            id="company-legal-name"
                            label={t('Legal name (if different)')}
                            error={errors.legal_name}
                        >
                            <Input
                                id="company-legal-name"
                                name="legal_name"
                                maxLength={200}
                            />
                        </FormField>
                        <FormField
                            id="company-gstin"
                            label={t('GSTIN (leave blank if not registered)')}
                            error={errors.gstin}
                        >
                            <Input
                                id="company-gstin"
                                name="gstin"
                                maxLength={15}
                                autoComplete="off"
                                className="font-mono uppercase"
                                value={gstin}
                                onChange={(event) =>
                                    setGstin(event.target.value)
                                }
                                aria-describedby={
                                    typed === ''
                                        ? undefined
                                        : 'company-gstin-state'
                                }
                            />
                        </FormField>
                        {typed === '' ? (
                            <FormField
                                id="company-state"
                                label={t('State')}
                                error={errors.state_code}
                            >
                                <select
                                    id="company-state"
                                    name="state_code"
                                    required
                                    defaultValue=""
                                    className={selectClass}
                                >
                                    <option value="" disabled>
                                        {t('Choose the state')}
                                    </option>
                                    {states.map((state) => (
                                        <option
                                            key={state.code}
                                            value={state.code}
                                        >
                                            {state.name}
                                        </option>
                                    ))}
                                </select>
                            </FormField>
                        ) : (
                            <p
                                id="company-gstin-state"
                                className="text-sm text-muted-foreground"
                                role="status"
                            >
                                {fromGstin
                                    ? t('State: :state (from the GSTIN)', {
                                          state: fromGstin.name,
                                      })
                                    : t(
                                          'The state comes from the GSTIN’s first two digits.',
                                      )}
                            </p>
                        )}
                        <FormField
                            id="company-address"
                            label={t('Address printed on bills')}
                            error={errors.address}
                        >
                            <Input
                                id="company-address"
                                name="address"
                                maxLength={200}
                                aria-describedby="company-address-hint"
                            />
                            <p
                                id="company-address-hint"
                                className="text-sm text-muted-foreground"
                            >
                                {t(
                                    'Needed with a GSTIN: tax invoices and credit notes print it. A branch can print its own.',
                                )}
                            </p>
                        </FormField>
                        <DateField
                            id="company-books-begin-on"
                            name="books_begin_on"
                            label={t('Books begin on')}
                            defaultValue={defaultBooksBegin}
                            shown={(date) => t('From :date', { date })}
                            error={errors.books_begin_on}
                        />
                        <div>
                            <Button type="submit" disabled={processing}>
                                {t('Add company')}
                            </Button>
                        </div>
                    </>
                )}
            </Form>
        </section>
    );
}

function AddBranch({ companies }: { companies: Company[] }) {
    const { t } = useTrans();

    return (
        <section aria-labelledby="add-branch-heading" className="grid gap-3">
            <h2 id="add-branch-heading" className="text-lg font-semibold">
                {t('Add a branch')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'It gets a main godown for its stock. Its code appears in invoice numbers, so keep it short.',
                )}
            </p>
            <Form
                noValidate
                {...storeBranch.form()}
                errorBag="branch"
                options={{ preserveScroll: true }}
                resetOnSuccess
                className="grid gap-3 rounded-xl border p-4"
            >
                {({ processing, errors }) => (
                    <>
                        <FormErrors />
                        <FormField
                            id="branch-company"
                            label={t('Company')}
                            error={errors.company_id}
                        >
                            <select
                                id="branch-company"
                                name="company_id"
                                required
                                defaultValue={
                                    companies.length === 1
                                        ? companies[0].id
                                        : ''
                                }
                                className={selectClass}
                            >
                                <option value="" disabled>
                                    {t('Choose the company')}
                                </option>
                                {companies.map((company) => (
                                    <option key={company.id} value={company.id}>
                                        {company.name}
                                    </option>
                                ))}
                            </select>
                        </FormField>
                        <FormField
                            id="branch-name"
                            label={t('Branch name')}
                            error={errors.branch_name}
                        >
                            <Input
                                id="branch-name"
                                name="branch_name"
                                required
                                maxLength={150}
                            />
                        </FormField>
                        <FormField
                            id="branch-code"
                            label={t('Branch code')}
                            error={errors.branch_code}
                        >
                            <Input
                                id="branch-code"
                                name="branch_code"
                                required
                                maxLength={10}
                                autoComplete="off"
                                className="font-mono uppercase"
                            />
                        </FormField>
                        <div>
                            <Button type="submit" disabled={processing}>
                                {t('Add branch')}
                            </Button>
                        </div>
                    </>
                )}
            </Form>
        </section>
    );
}

CompaniesIndex.layout = {
    breadcrumbs: [
        { title: tk('Companies and branches'), href: companiesIndex() },
    ],
};
