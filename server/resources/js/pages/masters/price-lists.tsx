import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { IndianRupee } from 'lucide-react';
import { ActionButton } from '@/components/confirm-action';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import PriceListFields from '@/components/price-list-fields';
import { Button } from '@/components/ui/button';
import { tk, useTrans } from '@/lib/i18n';
import { index, restore, show, store } from '@/routes/price-lists';

type List = {
    id: string;
    name: string;
    /** "10", or '' for none. */
    discount: string;
    round_to_rupee: boolean;
    /** How many prices it fixes. */
    fixed: number;
    groups: string[];
};

type Props = {
    lists: List[];
    archivedLists: { id: string; name: string }[];
    nameMax: number;
    canManage: boolean;
};

/**
 * Masters → Price lists (ADR 0030): what customers in a group pay instead
 * of the normal price. Adding and changing them needs a role for the
 * whole business; each list's prices and groups are on its own page.
 */
export default function PriceLists({
    lists,
    archivedLists,
    nameMax,
    canManage,
}: Props) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Price lists')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Price lists')}
                    description={t(
                        'Special prices for customer groups, such as Wholesale. Everyone else pays the normal price.',
                    )}
                />

                {lists.length === 0 ? (
                    <EmptyState
                        icon={<IndianRupee />}
                        title={t('No price lists yet')}
                        description={t(
                            'Add a list, set its prices, then put customer groups on it.',
                        )}
                    />
                ) : (
                    <ul className="grid gap-2" aria-label={t('Price lists')}>
                        {lists.map((list) => (
                            <li
                                key={list.id}
                                className="grid gap-2 rounded-xl border p-4"
                            >
                                <Link
                                    href={show.url(list.id)}
                                    className="justify-self-start font-medium underline-offset-4 hover:underline"
                                >
                                    {list.name}
                                </Link>
                                <dl className="flex flex-wrap gap-x-6 gap-y-1 text-sm">
                                    <Detail term={t('Percentage off')}>
                                        {list.discount === ''
                                            ? '—'
                                            : `${list.discount}%`}
                                    </Detail>
                                    <Detail term={t('Fixed prices')}>
                                        {list.fixed}
                                    </Detail>
                                    <Detail term={t('Customer groups')}>
                                        {list.groups.length === 0
                                            ? '—'
                                            : list.groups.join(', ')}
                                    </Detail>
                                </dl>
                            </li>
                        ))}
                    </ul>
                )}

                {canManage && (
                    <Form
                        noValidate
                        {...store.form()}
                        options={{ preserveScroll: 'errors' }}
                        className="rounded-xl border p-4"
                    >
                        {({ processing, errors }) => (
                            <fieldset className="grid gap-3">
                                <legend className="text-base font-semibold">
                                    {t('New price list')}
                                </legend>
                                <FormErrors errors={errors} />
                                <PriceListFields
                                    idPrefix="new-list"
                                    nameMax={nameMax}
                                    errors={errors}
                                />
                                <div>
                                    <Button type="submit" disabled={processing}>
                                        {t('Add price list')}
                                    </Button>
                                </div>
                            </fieldset>
                        )}
                    </Form>
                )}

                {archivedLists.length > 0 && (
                    <section
                        aria-labelledby="archived-lists-heading"
                        className="grid gap-2"
                    >
                        <h2
                            id="archived-lists-heading"
                            className="text-sm font-semibold"
                        >
                            {t('Archived price lists')}
                        </h2>
                        <ul className="grid gap-2">
                            {archivedLists.map((list) => (
                                <li
                                    key={list.id}
                                    className="flex flex-wrap items-center gap-3 text-sm"
                                >
                                    <span id={`archived-list-${list.id}`}>
                                        <Link
                                            href={show.url(list.id)}
                                            className="underline-offset-4 hover:underline"
                                        >
                                            {list.name}
                                        </Link>
                                    </span>
                                    {canManage && (
                                        <ActionButton
                                            form={restore.form(list.id)}
                                            label={t('Restore')}
                                            describedBy={`archived-list-${list.id}`}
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

function Detail({
    term,
    children,
}: {
    term: string;
    children: React.ReactNode;
}) {
    return (
        <div className="flex flex-wrap gap-x-2">
            <dt className="text-muted-foreground">{term}</dt>
            <dd>{children}</dd>
        </div>
    );
}

PriceLists.layout = {
    breadcrumbs: [
        {
            title: tk('Price lists'),
            href: index(),
        },
    ],
};
