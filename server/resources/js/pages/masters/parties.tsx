import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link } from '@inertiajs/react';
import { Contact } from 'lucide-react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import { create, edit, index } from '@/routes/parties';

type PartyRow = {
    id: string;
    name: string;
    is_customer: boolean;
    is_supplier: boolean;
    registration_type: string;
    gstin: string | null;
    group: string | null;
    phone: string | null;
    city: string | null;
    archived: boolean;
    anonymised: boolean;
};

type Option = { id: string; name: string };

type Props = {
    parties: PartyRow[];
    next: string | null;
    hasArchived: boolean;
    filters: {
        q: string;
        kind: 'customer' | 'supplier' | null;
        group: string | null;
        archived: boolean;
        after: string | null;
    };
    groups: Option[];
    canManage: boolean;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * Masters → Customers and suppliers (ADR 0029). A phone number or GSTIN
 * typed in the search finds its party exactly; anything else searches
 * names. Pages go newest first, 50 at a time: keyset pagination. Without
 * "Add and change customers and suppliers", phone numbers are masked.
 */
export default function PartiesIndex({
    parties,
    next,
    hasArchived,
    filters,
    groups,
    canManage,
}: Props) {
    const { t } = useTrans();
    const query = {
        ...(filters.q !== '' ? { q: filters.q } : {}),
        ...(filters.kind ? { kind: filters.kind } : {}),
        ...(filters.group ? { group: filters.group } : {}),
        ...(filters.archived ? { archived: '1' } : {}),
    };
    const filtered =
        filters.q !== '' ||
        filters.kind !== null ||
        filters.group !== null ||
        filters.archived;

    return (
        <>
            <Head title={t('Customers and suppliers')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={t('Customers and suppliers')}
                        description={t(
                            'The people and businesses you sell to and buy from, shared by every company in the business.',
                        )}
                    />
                    {canManage && (
                        <Button asChild>
                            <Link href={create.url()}>
                                {t('Add a customer or supplier')}
                            </Link>
                        </Button>
                    )}
                </div>

                <Form
                    noValidate
                    {...index.form()}
                    className="grid gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-[2fr_1fr_1fr_auto_auto] lg:items-end"
                    role="search"
                    aria-label={t('Find parties')}
                >
                    <div className="grid gap-2">
                        <Label htmlFor="parties-q">
                            {t('Name, phone or GSTIN')}
                        </Label>
                        <Input
                            id="parties-q"
                            name="q"
                            type="search"
                            maxLength={100}
                            defaultValue={filters.q}
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="parties-kind">
                            {t('Customers or suppliers')}
                        </Label>
                        <select
                            id="parties-kind"
                            name="kind"
                            className={selectClass}
                            defaultValue={filters.kind ?? ''}
                        >
                            <option value="">{t('Both')}</option>
                            <option value="customer">{t('Customers')}</option>
                            <option value="supplier">{t('Suppliers')}</option>
                        </select>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="parties-group">
                            {t('Customer group')}
                        </Label>
                        <select
                            id="parties-group"
                            name="group"
                            className={selectClass}
                            defaultValue={filters.group ?? ''}
                        >
                            <option value="">{t('Any group')}</option>
                            {groups.map((group) => (
                                <option key={group.id} value={group.id}>
                                    {group.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="flex h-9 items-center gap-2 text-sm">
                        <input
                            id="parties-archived"
                            type="checkbox"
                            name="archived"
                            value="1"
                            defaultChecked={filters.archived}
                        />
                        <Label htmlFor="parties-archived">
                            {t('Show archived parties')}
                        </Label>
                    </div>
                    <Button type="submit" variant="secondary">
                        {t('Find')}
                    </Button>
                </Form>

                {parties.length === 0 ? (
                    <EmptyState
                        icon={<Contact />}
                        title={
                            filtered
                                ? t('No parties match')
                                : hasArchived
                                  ? t('No active parties')
                                  : t('No customers or suppliers yet')
                        }
                        description={
                            hasArchived
                                ? t(
                                      'Every party is archived. Open the archived parties to restore one.',
                                  )
                                : t(
                                      'Add the customers you sell to on credit or by invoice, and the suppliers you buy from.',
                                  )
                        }
                        action={
                            hasArchived ? (
                                <Button asChild variant="secondary">
                                    <Link
                                        href={index.url({
                                            query: { archived: '1' },
                                        })}
                                    >
                                        {t('Show archived parties')}
                                    </Link>
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <ul
                        className="grid gap-3"
                        aria-label={t('Customers and suppliers')}
                    >
                        {parties.map((party) => (
                            <PartyCard key={party.id} party={party} />
                        ))}
                    </ul>
                )}

                <nav
                    className="flex flex-wrap gap-3"
                    aria-label={t('Pages of parties')}
                >
                    {filters.after !== null && (
                        <Button asChild variant="secondary">
                            <Link href={index.url({ query })}>
                                {t('First page')}
                            </Link>
                        </Button>
                    )}
                    {next !== null && (
                        <Button asChild variant="secondary">
                            <Link
                                href={index.url({
                                    query: { ...query, after: next },
                                })}
                            >
                                {t('Next page')}
                            </Link>
                        </Button>
                    )}
                </nav>
            </div>
        </>
    );
}

function PartyCard({ party }: { party: PartyRow }) {
    const { t } = useTrans();

    return (
        <li className="grid gap-2 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                <Link
                    href={edit.url(party.id)}
                    className="font-medium underline-offset-4 hover:underline"
                >
                    {party.name}
                </Link>
                {party.is_customer && (
                    <Badge variant="outline">{t('Customer')}</Badge>
                )}
                {party.is_supplier && (
                    <Badge variant="outline">{t('Supplier')}</Badge>
                )}
                {party.anonymised ? (
                    <Badge variant="secondary">{t('Anonymised')}</Badge>
                ) : (
                    party.archived && (
                        <Badge variant="secondary">{t('Archived')}</Badge>
                    )
                )}
            </div>
            <dl className="grid gap-1 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <Detail term={t('GST registration')}>
                    {party.registration_type}
                </Detail>
                <Detail term={t('GSTIN')}>{party.gstin ?? '—'}</Detail>
                <Detail term={t('Phone')}>{party.phone ?? '—'}</Detail>
                <Detail term={t('City')}>{party.city ?? '—'}</Detail>
                {party.group !== null && (
                    <Detail term={t('Customer group')}>{party.group}</Detail>
                )}
            </dl>
        </li>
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

PartiesIndex.layout = {
    breadcrumbs: [
        {
            title: tk('Customers and suppliers'),
            href: index(),
        },
    ],
};
