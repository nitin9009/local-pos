import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { UsersRound } from 'lucide-react';
import { ActionButton, ConfirmAction } from '@/components/confirm-action';
import FormErrors from '@/components/form-errors';
import FormField from '@/components/form-field';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { tk, useTrans } from '@/lib/i18n';
import {
    archive,
    index,
    restore,
    store,
    update,
} from '@/routes/customer-groups';
import { show as showPriceList } from '@/routes/price-lists';

type Group = {
    id: string;
    name: string;
    customers: number;
    price_list: { id: string; name: string } | null;
};

type Archived = { id: string; name: string };

type Props = {
    groups: Group[];
    archivedGroups: Archived[];
    nameMax: number;
    canManage: boolean;
    canManageWholeBusiness: boolean;
    canSeePriceLists: boolean;
};

/**
 * Masters → Customer groups (ADR 0029 §3). A business starts with none;
 * each customer can be in one, for price lists and reports later. Anyone
 * who may add parties may add a group; renaming or archiving changes it
 * for the whole business, so it needs a role for all of it.
 */
export default function CustomerGroups({
    groups,
    archivedGroups,
    nameMax,
    canManage,
    canManageWholeBusiness,
    canSeePriceLists,
}: Props) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Customer groups')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Customer groups')}
                    description={t(
                        'Group customers, such as Wholesale or Staff, for price lists and reports. A customer is in one group at most.',
                    )}
                />

                {groups.length === 0 ? (
                    <EmptyState
                        icon={<UsersRound />}
                        title={t('No customer groups yet')}
                        description={t(
                            'Add a group, then choose it on each customer’s page.',
                        )}
                    />
                ) : (
                    <ul
                        className="grid gap-2"
                        aria-label={t('Customer groups')}
                    >
                        {groups.map((group) => (
                            <li
                                key={group.id}
                                className="rounded-xl border p-4"
                            >
                                <GroupRow
                                    group={group}
                                    nameMax={nameMax}
                                    canChange={canManageWholeBusiness}
                                    canSeePriceLists={canSeePriceLists}
                                />
                            </li>
                        ))}
                    </ul>
                )}

                {canManage && (
                    <Form
                        noValidate
                        {...store.form()}
                        options={{ preserveScroll: true }}
                        resetOnSuccess
                        className="flex flex-wrap items-end gap-3 rounded-xl border p-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <div className="basis-full">
                                    <FormErrors errors={errors} />
                                </div>
                                <FormField
                                    id="new-group-name"
                                    label={t('New customer group')}
                                    error={errors.name}
                                >
                                    <Input
                                        id="new-group-name"
                                        name="name"
                                        required
                                        maxLength={nameMax}
                                    />
                                </FormField>
                                <Button type="submit" disabled={processing}>
                                    {t('Add group')}
                                </Button>
                            </>
                        )}
                    </Form>
                )}

                {archivedGroups.length > 0 && (
                    <section
                        aria-labelledby="archived-groups-heading"
                        className="grid gap-2"
                    >
                        <h2
                            id="archived-groups-heading"
                            className="text-sm font-semibold"
                        >
                            {t('Archived groups')}
                        </h2>
                        <ul className="grid gap-2">
                            {archivedGroups.map((group) => (
                                <li
                                    key={group.id}
                                    className="flex flex-wrap items-center gap-3 text-sm"
                                >
                                    <span id={`archived-group-${group.id}`}>
                                        {group.name}
                                    </span>
                                    {canManageWholeBusiness && (
                                        <ActionButton
                                            form={restore.form(group.id)}
                                            label={t('Restore')}
                                            describedBy={`archived-group-${group.id}`}
                                        />
                                    )}
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </>
    );
}

function GroupRow({
    group,
    nameMax,
    canChange,
    canSeePriceLists,
}: {
    group: Group;
    nameMax: number;
    canChange: boolean;
    canSeePriceLists: boolean;
}) {
    const { t, tc } = useTrans();
    const nameId = `group-${group.id}-name`;

    return (
        <div className="flex flex-wrap items-start gap-3">
            <span id={nameId} className="font-medium">
                {group.name}
            </span>
            <span className="text-sm text-muted-foreground">
                {tc(':count customer|:count customers', group.customers)}
            </span>
            {group.price_list !== null && (
                <span className="text-sm text-muted-foreground">
                    {t('Price list')}:{' '}
                    {canSeePriceLists ? (
                        <Link
                            href={showPriceList.url(group.price_list.id)}
                            className="text-foreground underline underline-offset-4"
                        >
                            {group.price_list.name}
                        </Link>
                    ) : (
                        group.price_list.name
                    )}
                </span>
            )}
            {canChange && (
                <>
                    <details className="grow">
                        <summary className="cursor-pointer text-sm font-medium underline-offset-4 hover:underline">
                            {t('Rename')}
                            <span className="sr-only"> {group.name}</span>
                        </summary>
                        <Form
                            noValidate
                            {...update.form(group.id)}
                            options={{ preserveScroll: true }}
                            className="mt-2 grid gap-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <FormErrors errors={errors} />
                                    <div className="flex flex-wrap items-end gap-3">
                                        <FormField
                                            id={`${nameId}-new`}
                                            label={t('Name')}
                                            error={errors.name}
                                        >
                                            <Input
                                                id={`${nameId}-new`}
                                                name="name"
                                                required
                                                maxLength={nameMax}
                                                defaultValue={group.name}
                                            />
                                        </FormField>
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
                    </details>
                    <ConfirmAction
                        form={archive.form(group.id)}
                        label={t('Archive')}
                        describedBy={nameId}
                        title={t('Archive “:name”?', { name: group.name })}
                        description={t(
                            'Customers in it keep it, but no other customer can join it until it’s restored.',
                        )}
                        confirmLabel={t('Archive the group')}
                    />
                </>
            )}
        </div>
    );
}

CustomerGroups.layout = {
    breadcrumbs: [
        {
            title: tk('Customer groups'),
            href: index(),
        },
    ],
};
