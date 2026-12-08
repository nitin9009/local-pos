import { EmptyState } from '@local-pos/ui';
import { Form, Head, usePage } from '@inertiajs/react';
import { Tags } from 'lucide-react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/lib/i18n';
import {
    archive as archiveBrand,
    store as storeBrand,
    update as updateBrand,
} from '@/routes/brands';
import {
    archive as archiveCategory,
    store as storeCategory,
    update as updateCategory,
} from '@/routes/item-categories';

type Category = {
    id: string;
    name: string;
    parent_id: string | null;
    items: number;
};

type Brand = { id: string; name: string; items: number };

type Props = {
    categories: Category[];
    brands: Brand[];
    nameMax: number;
    canManage: boolean;
    canManageWholeBusiness: boolean;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * Masters → Categories and brands (ADR 0028 §1). Categories go two levels
 * deep. Anyone who may add items may add one; renaming or archiving
 * changes it for the whole business, so it needs a role for all of it.
 */
export default function ItemCategories({
    categories,
    brands,
    nameMax,
    canManage,
    canManageWholeBusiness,
}: Props) {
    const { t } = useTrans();
    const { errors } = usePage().props as { errors?: Record<string, string> };
    const top = categories.filter((category) => category.parent_id === null);

    return (
        <>
            <Head title={t('Categories and brands')} />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <Heading
                    title={t('Categories and brands')}
                    description={t(
                        'Group items for finding them and for reports. A category can have sub-categories, one level down.',
                    )}
                />

                {errors?.catalogue && (
                    <p
                        role="alert"
                        className="rounded-md border border-destructive-foreground/40 px-4 py-3 text-sm text-destructive-foreground"
                    >
                        {errors.catalogue}
                    </p>
                )}

                <section
                    aria-labelledby="categories-heading"
                    className="grid gap-4"
                >
                    <h2
                        id="categories-heading"
                        className="text-lg font-semibold"
                    >
                        {t('Categories')}
                    </h2>
                    {top.length === 0 ? (
                        <EmptyState
                            icon={<Tags />}
                            title={t('No categories yet')}
                            description={t(
                                'Add categories such as Grocery or Clothing, and sub-categories under them.',
                            )}
                        />
                    ) : (
                        <ul className="grid gap-3">
                            {top.map((category) => (
                                <li
                                    key={category.id}
                                    className="grid gap-2 rounded-xl border p-4"
                                >
                                    <NameRow
                                        kind="category"
                                        id={category.id}
                                        name={category.name}
                                        items={category.items}
                                        nameMax={nameMax}
                                        canChange={canManageWholeBusiness}
                                    />
                                    {categories.some(
                                        (child) =>
                                            child.parent_id === category.id,
                                    ) && (
                                        <ul className="ml-6 grid gap-2 border-l pl-4">
                                            {categories
                                                .filter(
                                                    (child) =>
                                                        child.parent_id ===
                                                        category.id,
                                                )
                                                .map((child) => (
                                                    <li key={child.id}>
                                                        <NameRow
                                                            kind="category"
                                                            id={child.id}
                                                            name={child.name}
                                                            items={child.items}
                                                            nameMax={nameMax}
                                                            canChange={
                                                                canManageWholeBusiness
                                                            }
                                                        />
                                                    </li>
                                                ))}
                                        </ul>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    {canManage && (
                        <Form
                            {...storeCategory.form()}
                            options={{ preserveScroll: true }}
                            resetOnSuccess
                            className="grid gap-3 rounded-xl border p-4 sm:grid-cols-[1fr_1fr_auto] sm:items-end"
                        >
                            {({ processing, errors: fieldErrors }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="new-category-name">
                                            {t('New category')}
                                        </Label>
                                        <Input
                                            id="new-category-name"
                                            name="name"
                                            required
                                            maxLength={nameMax}
                                        />
                                        <InputError
                                            message={fieldErrors.name}
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="new-category-parent">
                                            {t('Under')}
                                        </Label>
                                        <select
                                            id="new-category-parent"
                                            name="parent_id"
                                            className={selectClass}
                                            defaultValue=""
                                        >
                                            <option value="">
                                                {t('Nothing (top level)')}
                                            </option>
                                            {top.map((category) => (
                                                <option
                                                    key={category.id}
                                                    value={category.id}
                                                >
                                                    {category.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <Button type="submit" disabled={processing}>
                                        {t('Add category')}
                                    </Button>
                                </>
                            )}
                        </Form>
                    )}
                </section>

                <section
                    aria-labelledby="brands-heading"
                    className="grid gap-4"
                >
                    <h2 id="brands-heading" className="text-lg font-semibold">
                        {t('Brands')}
                    </h2>
                    {brands.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t('No brands yet.')}
                        </p>
                    ) : (
                        <ul className="grid gap-2">
                            {brands.map((brand) => (
                                <li
                                    key={brand.id}
                                    className="rounded-xl border p-4"
                                >
                                    <NameRow
                                        kind="brand"
                                        id={brand.id}
                                        name={brand.name}
                                        items={brand.items}
                                        nameMax={nameMax}
                                        canChange={canManageWholeBusiness}
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                    {canManage && (
                        <Form
                            {...storeBrand.form()}
                            options={{ preserveScroll: true }}
                            resetOnSuccess
                            className="flex flex-wrap items-end gap-3 rounded-xl border p-4"
                        >
                            {({ processing, errors: fieldErrors }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="new-brand-name">
                                            {t('New brand')}
                                        </Label>
                                        <Input
                                            id="new-brand-name"
                                            name="name"
                                            required
                                            maxLength={nameMax}
                                        />
                                        <InputError
                                            message={fieldErrors.name}
                                        />
                                    </div>
                                    <Button type="submit" disabled={processing}>
                                        {t('Add brand')}
                                    </Button>
                                </>
                            )}
                        </Form>
                    )}
                </section>
            </div>
        </>
    );
}

function NameRow({
    kind,
    id,
    name,
    items,
    nameMax,
    canChange,
}: {
    kind: 'category' | 'brand';
    id: string;
    name: string;
    items: number;
    nameMax: number;
    canChange: boolean;
}) {
    const { t } = useTrans();
    const nameId = `${kind}-${id}-name`;
    const rename =
        kind === 'category' ? updateCategory.form(id) : updateBrand.form(id);
    const archive =
        kind === 'category' ? archiveCategory.form(id) : archiveBrand.form(id);

    return (
        <div className="flex flex-wrap items-start gap-3">
            <span id={nameId} className="font-medium">
                {name}
            </span>
            <span className="text-sm text-muted-foreground">
                {t(':count items', { count: items })}
            </span>
            {canChange && (
                <>
                    <details className="grow">
                        <summary className="cursor-pointer text-sm font-medium underline-offset-4 hover:underline">
                            {t('Rename')}
                            <span className="sr-only"> {name}</span>
                        </summary>
                        <Form
                            {...rename}
                            options={{ preserveScroll: true }}
                            className="mt-2 flex flex-wrap items-end gap-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor={`${nameId}-new`}>
                                            {t('Name')}
                                        </Label>
                                        <Input
                                            id={`${nameId}-new`}
                                            name="name"
                                            required
                                            maxLength={nameMax}
                                            defaultValue={name}
                                        />
                                        <InputError message={errors.name} />
                                    </div>
                                    <Button
                                        type="submit"
                                        size="sm"
                                        disabled={processing}
                                    >
                                        {t('Save')}
                                    </Button>
                                </>
                            )}
                        </Form>
                    </details>
                    <Form {...archive} options={{ preserveScroll: true }}>
                        {({ processing }) => (
                            <Button
                                type="submit"
                                size="sm"
                                variant="secondary"
                                disabled={processing}
                                aria-describedby={nameId}
                            >
                                {t('Archive')}
                            </Button>
                        )}
                    </Form>
                </>
            )}
        </div>
    );
}
