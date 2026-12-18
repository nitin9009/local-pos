import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { BookOpen } from 'lucide-react';
import { useState } from 'react';
import type { CompanyOption } from '@/components/company-picker';
import CompanyPicker from '@/components/company-picker';
import { ActionButton, ConfirmAction } from '@/components/confirm-action';
import FormErrors from '@/components/form-errors';
import FormField from '@/components/form-field';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { tk, useTrans } from '@/lib/i18n';
import {
    archive as archiveGroup,
    restore as restoreGroup,
    store as storeGroup,
    update as updateGroup,
} from '@/routes/account-groups';
import {
    archive as archiveAccount,
    index,
    restore as restoreAccount,
    store as storeAccount,
    update as updateAccount,
} from '@/routes/accounts';
import { account as accountLedger } from '@/routes/ledgers';

type Account = {
    id: string;
    name: string;
    /** As it is saved, for the form: `name` may be a translation. */
    stored_name: string;
    /** The application posts to it: it can be renamed only. */
    required: boolean;
};

type Group = {
    id: string;
    name: string;
    /** What a built-in group holds, in plain words. */
    plainly: string | null;
    depth: number;
    built_in: boolean;
    takes_accounts: boolean;
    accounts: Account[];
};

type NatureKey = 'asset' | 'liability' | 'income' | 'expense';

type Nature = { key: NatureKey; groups: Group[] };

type Titles = Record<NatureKey, string>;

type Props = {
    companies: CompanyOption[];
    company: string | null;
    natures: Nature[];
    archivedAccounts: { id: string; name: string }[];
    archivedGroups: { id: string; name: string }[];
    canManage: boolean;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/** Padding for each step down the tree. */
const INDENT = ['', 'sm:pl-6', 'sm:pl-12', 'sm:pl-18', 'sm:pl-24'];

/**
 * A company's chart of accounts (ADR 0031): its groups, as accountants
 * know them with plain words beside each, and the accounts in them.
 * Customers and suppliers are parties, not accounts, so nothing is added
 * to their two groups here.
 */
export default function AccountsPage({
    companies,
    company,
    natures,
    archivedAccounts,
    archivedGroups,
    canManage,
}: Props) {
    const { t } = useTrans();
    const titles: Titles = {
        asset: t('Assets: what the business has'),
        liability: t('Liabilities: what the business owes'),
        income: t('Income: what the business earns'),
        expense: t('Expenses: what the business spends'),
    };

    return (
        <>
            <Head title={t('Chart of accounts')} />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <Heading
                    title={t('Chart of accounts')}
                    description={t(
                        'Every account your books are kept in. Bills and purchases will post to the built-in ones; add your own for other expenses, banks and loans.',
                    )}
                />
                <CompanyPicker
                    companies={companies}
                    current={company}
                    href={(id) => index.url({ query: { company: id } })}
                />

                {company === null ? (
                    <EmptyState
                        icon={<BookOpen />}
                        title={t('No accounts yet')}
                        description={t(
                            'They’re added when you save your business profile.',
                        )}
                    />
                ) : (
                    <div key={company} className="grid gap-8">
                        {canManage && (
                            <div className="grid items-start gap-4 lg:grid-cols-2">
                                <AddAccount
                                    company={company}
                                    natures={natures}
                                    titles={titles}
                                />
                                <AddGroup
                                    company={company}
                                    natures={natures}
                                    titles={titles}
                                />
                            </div>
                        )}

                        {natures.map((nature) => (
                            <section
                                key={nature.key}
                                aria-labelledby={`nature-${nature.key}`}
                                className="grid gap-3"
                            >
                                <h2
                                    id={`nature-${nature.key}`}
                                    className="text-lg font-semibold"
                                >
                                    {titles[nature.key]}
                                </h2>
                                <ul className="grid gap-3">
                                    {nature.groups.map((group) => (
                                        <GroupItem
                                            key={group.id}
                                            group={group}
                                            nature={nature}
                                            canManage={canManage}
                                        />
                                    ))}
                                </ul>
                            </section>
                        ))}

                        <Archived
                            title={t('Archived accounts')}
                            rows={archivedAccounts}
                            form={(id) => restoreAccount.form(id)}
                            canManage={canManage}
                        />
                        <Archived
                            title={t('Archived groups')}
                            rows={archivedGroups}
                            form={(id) => restoreGroup.form(id)}
                            canManage={canManage}
                        />
                    </div>
                )}
            </div>
        </>
    );
}

/** A select of the groups accounts may be added to. */
function GroupSelect({
    id,
    name,
    natures,
    titles,
}: {
    id: string;
    name: string;
    natures: Nature[];
    titles: Titles;
}) {
    const { t } = useTrans();

    return (
        <select
            id={id}
            name={name}
            required
            className={selectClass}
            defaultValue=""
        >
            <option value="">{t('Choose a group')}</option>
            {natures.map((nature) => (
                <optgroup key={nature.key} label={titles[nature.key]}>
                    {nature.groups
                        .filter((group) => group.takes_accounts)
                        .map((group) => (
                            <option key={group.id} value={group.id}>
                                {group.name}
                            </option>
                        ))}
                </optgroup>
            ))}
        </select>
    );
}

type AddProps = { company: string; natures: Nature[]; titles: Titles };

function AddAccount({ company, natures, titles }: AddProps) {
    const { t } = useTrans();

    return (
        <Form
            noValidate
            {...storeAccount.form()}
            options={{ preserveScroll: true }}
            resetOnSuccess
            className="rounded-xl border p-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-3">
                    <legend className="text-base font-semibold">
                        {t('Add an account')}
                    </legend>
                    <FormErrors errors={errors} />
                    <input type="hidden" name="company_id" value={company} />
                    <FormField
                        id="new-account-name"
                        label={t('Name')}
                        error={errors.name}
                    >
                        <Input
                            id="new-account-name"
                            name="name"
                            required
                            maxLength={100}
                        />
                    </FormField>
                    <FormField
                        id="new-account-group"
                        label={t('Group')}
                        error={errors.account_group_id}
                    >
                        <GroupSelect
                            id="new-account-group"
                            name="account_group_id"
                            natures={natures}
                            titles={titles}
                        />
                    </FormField>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'For a customer or supplier, add them under Customers and suppliers instead. Each gets its own ledger.',
                        )}
                    </p>
                    <div>
                        <Button type="submit" disabled={processing}>
                            {t('Add account')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

function AddGroup({ company, natures, titles }: AddProps) {
    const { t } = useTrans();

    return (
        <Form
            noValidate
            {...storeGroup.form()}
            options={{ preserveScroll: true }}
            resetOnSuccess
            className="rounded-xl border p-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-3">
                    <legend className="text-base font-semibold">
                        {t('Add a group')}
                    </legend>
                    <FormErrors errors={errors} />
                    <input type="hidden" name="company_id" value={company} />
                    <FormField
                        id="new-group-name"
                        label={t('Name')}
                        error={errors.name}
                    >
                        <Input
                            id="new-group-name"
                            name="name"
                            required
                            maxLength={80}
                        />
                    </FormField>
                    <FormField
                        id="new-group-parent"
                        label={t('Inside this group')}
                        error={errors.parent_group_id}
                    >
                        <GroupSelect
                            id="new-group-parent"
                            name="parent_group_id"
                            natures={natures}
                            titles={titles}
                        />
                    </FormField>
                    <div>
                        <Button type="submit" disabled={processing}>
                            {t('Add group')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

function GroupItem({
    group,
    nature,
    canManage,
}: {
    group: Group;
    nature: Nature;
    canManage: boolean;
}) {
    const { t } = useTrans();
    const nameId = `group-${group.id}`;
    const [changing, setChanging] = useState(false);

    return (
        <li className={INDENT[Math.min(group.depth, INDENT.length - 1)]}>
            <div className="grid gap-3 rounded-xl border p-4">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                    <h3 id={nameId} className="font-semibold">
                        {group.name}
                    </h3>
                    {group.plainly !== null && (
                        <span className="text-sm text-muted-foreground">
                            {group.plainly}
                        </span>
                    )}
                    {canManage && !group.built_in && (
                        <div className="ml-auto flex flex-wrap items-start gap-2">
                            <ChangeButton
                                open={changing}
                                of={nameId}
                                onToggle={() => setChanging(!changing)}
                            />
                            <ConfirmAction
                                form={archiveGroup.form(group.id)}
                                label={t('Archive')}
                                describedBy={nameId}
                                title={t('Archive “:name”?', {
                                    name: group.name,
                                })}
                                description={t(
                                    'You can restore it later. A group with accounts in it can’t be archived.',
                                )}
                                confirmLabel={t('Archive the group')}
                            />
                        </div>
                    )}
                </div>

                {changing && (
                    <Form
                        noValidate
                        {...updateGroup.form(group.id)}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setChanging(false)}
                        className="grid max-w-xl gap-3"
                    >
                        {({ processing, errors }) => (
                            <>
                                <FormErrors errors={errors} />
                                <FormField
                                    id={`${nameId}-name`}
                                    label={t('Name')}
                                    error={errors.name}
                                >
                                    <Input
                                        id={`${nameId}-name`}
                                        name="name"
                                        required
                                        maxLength={80}
                                        defaultValue={group.name}
                                    />
                                </FormField>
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
                )}

                {group.accounts.length > 0 && (
                    <ul aria-labelledby={nameId} className="grid gap-2">
                        {group.accounts.map((account) => (
                            <AccountItem
                                key={account.id}
                                account={account}
                                group={group}
                                nature={nature}
                                canManage={canManage}
                            />
                        ))}
                    </ul>
                )}
            </div>
        </li>
    );
}

function AccountItem({
    account,
    group,
    nature,
    canManage,
}: {
    account: Account;
    group: Group;
    nature: Nature;
    canManage: boolean;
}) {
    const { t } = useTrans();
    const nameId = `account-${account.id}`;
    const [changing, setChanging] = useState(false);

    return (
        <li className="grid gap-3 border-t pt-2">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                <Link
                    id={nameId}
                    href={accountLedger.url(account.id)}
                    className="underline-offset-4 hover:underline"
                >
                    {account.name}
                </Link>
                {account.required && (
                    <Badge variant="secondary">{t('Built in')}</Badge>
                )}
                {canManage && (
                    <div className="ml-auto flex flex-wrap items-start gap-2">
                        <ChangeButton
                            open={changing}
                            of={nameId}
                            onToggle={() => setChanging(!changing)}
                        />
                        {!account.required && (
                            <ConfirmAction
                                form={archiveAccount.form(account.id)}
                                label={t('Archive')}
                                describedBy={nameId}
                                title={t('Archive “:name”?', {
                                    name: account.name,
                                })}
                                description={t(
                                    'Nothing more can be posted to it until it’s restored. What’s already in it stays in your reports.',
                                )}
                                confirmLabel={t('Archive the account')}
                            />
                        )}
                    </div>
                )}
            </div>
            {changing && (
                <Form
                    noValidate
                    {...updateAccount.form(account.id)}
                    options={{ preserveScroll: true }}
                    onSuccess={() => setChanging(false)}
                    className="grid max-w-xl gap-3"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormErrors errors={errors} />
                            <FormField
                                id={`${nameId}-name`}
                                label={t('Name')}
                                error={errors.name}
                            >
                                <Input
                                    id={`${nameId}-name`}
                                    name="name"
                                    required
                                    maxLength={100}
                                    defaultValue={account.stored_name}
                                />
                            </FormField>
                            {account.required ? (
                                <>
                                    <input
                                        type="hidden"
                                        name="account_group_id"
                                        value={group.id}
                                    />
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'Bills and purchases post to this account, so it stays in its group.',
                                        )}
                                    </p>
                                </>
                            ) : (
                                <FormField
                                    id={`${nameId}-group`}
                                    label={t('Group')}
                                    error={errors.account_group_id}
                                >
                                    <select
                                        id={`${nameId}-group`}
                                        name="account_group_id"
                                        required
                                        className={selectClass}
                                        defaultValue={group.id}
                                    >
                                        {nature.groups
                                            .filter((one) => one.takes_accounts)
                                            .map((one) => (
                                                <option
                                                    key={one.id}
                                                    value={one.id}
                                                >
                                                    {one.name}
                                                </option>
                                            ))}
                                    </select>
                                </FormField>
                            )}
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
            )}
        </li>
    );
}

function ChangeButton({
    open,
    of,
    onToggle,
}: {
    open: boolean;
    of: string;
    onToggle: () => void;
}) {
    const { t } = useTrans();

    return (
        <Button
            type="button"
            size="sm"
            variant="ghost"
            aria-expanded={open}
            aria-describedby={of}
            onClick={onToggle}
        >
            {t('Change')}
        </Button>
    );
}

function Archived({
    title,
    rows,
    form,
    canManage,
}: {
    title: string;
    rows: { id: string; name: string }[];
    form: (id: string) => React.ComponentProps<typeof ActionButton>['form'];
    canManage: boolean;
}) {
    const { t } = useTrans();

    if (rows.length === 0) {
        return null;
    }

    return (
        <section className="grid gap-2">
            <h2 className="text-base font-semibold">{title}</h2>
            <ul className="grid gap-2">
                {rows.map((row) => (
                    <li
                        key={row.id}
                        className="flex flex-wrap items-center gap-3 text-sm"
                    >
                        <span id={`archived-${row.id}`}>{row.name}</span>
                        {canManage && (
                            <ActionButton
                                form={form(row.id)}
                                label={t('Restore')}
                                describedBy={`archived-${row.id}`}
                            />
                        )}
                    </li>
                ))}
            </ul>
        </section>
    );
}

AccountsPage.layout = {
    breadcrumbs: [{ title: tk('Chart of accounts'), href: index() }],
};
