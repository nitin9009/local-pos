import { EmptyState } from '@local-pos/ui';
import { Form, Head } from '@inertiajs/react';
import { Tags } from 'lucide-react';
import { ActionButton, ConfirmAction } from '@/components/confirm-action';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import {
    archive as archiveBrand,
    restore as restoreBrand,
    store as storeBrand,
    update as updateBrand,
} from '@/routes/brands';
import {
    archive as archiveCategory,
    index as categoriesIndex,
    restore as restoreCategory,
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

type Archived = { id: string; name: string };

type Props = {
    categories: Category[];
    archivedCategories: Archived[];
    brands: Brand[];
    archivedBrands: Archived[];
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
    archivedCategories,
    brands,
    archivedBrands,
    nameMax,
    canManage,
    canManageWholeBusiness,
}: Props) {
    const { t } = useTrans();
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
                            noValidate
                            {...storeCategory.form()}
                            options={{ preserveScroll: true }}
                            resetOnSuccess
                            className="grid gap-3 rounded-xl border p-4 sm:grid-cols-[1fr_1fr_auto] sm:items-end"
                        >
                            {({ processing, errors: fieldErrors }) => (
                                <>
                                    <div className="sm:col-span-3">
                                        <FormErrors errors={fieldErrors} />
                                    </div>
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
                                            id="new-category-name-error"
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
                                        <InputError
                                            id="new-category-parent-error"
                                            message={fieldErrors.parent_id}
                                        />
                                    </div>
                                    <Button type="submit" disabled={processing}>
                                        {t('Add category')}
                                    </Button>
                                </>
                            )}
                        </Form>
                    )}
                    <ArchivedList
                        heading={t('Archived categories')}
                        rows={archivedCategories}
                        kind="category"
                        canRestore={canManageWholeBusiness}
                    />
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
                            noValidate
                            {...storeBrand.form()}
                            options={{ preserveScroll: true }}
                            resetOnSuccess
                            className="flex flex-wrap items-end gap-3 rounded-xl border p-4"
                        >
                            {({ processing, errors: fieldErrors }) => (
                                <>
                                    <div className="basis-full">
                                        <FormErrors errors={fieldErrors} />
                                    </div>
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
                                            id="new-brand-name-error"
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
                    <ArchivedList
                        heading={t('Archived brands')}
                        rows={archivedBrands}
                        kind="brand"
                        canRestore={canManageWholeBusiness}
                    />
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
    const { t, tc } = useTrans();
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
                {tc(':count item|:count items', items)}
            </span>
            {canChange && (
                <>
                    <details className="grow">
                        <summary className="cursor-pointer text-sm font-medium underline-offset-4 hover:underline">
                            {t('Rename')}
                            <span className="sr-only"> {name}</span>
                        </summary>
                        <Form
                            noValidate
                            {...rename}
                            options={{ preserveScroll: true }}
                            className="mt-2 grid gap-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <FormErrors errors={errors} />
                                    <div className="flex flex-wrap items-end gap-3">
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
                                            <InputError
                                                id={`${nameId}-new-error`}
                                                message={errors.name}
                                            />
                                        </div>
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
                        form={archive}
                        label={t('Archive')}
                        describedBy={nameId}
                        title={t('Archive “:name”?', { name })}
                        description={
                            kind === 'category'
                                ? t(
                                      'Items in it keep it, but no new item can go in it until it’s restored.',
                                  )
                                : t(
                                      'Items of this brand keep it, but no new item can take it until it’s restored.',
                                  )
                        }
                        confirmLabel={
                            kind === 'category'
                                ? t('Archive the category')
                                : t('Archive the brand')
                        }
                    />
                </>
            )}
        </div>
    );
}

/** Archived categories or brands, each with Restore for those who may. */
function ArchivedList({
    heading,
    rows,
    kind,
    canRestore,
}: {
    heading: string;
    rows: Archived[];
    kind: 'category' | 'brand';
    canRestore: boolean;
}) {
    const { t } = useTrans();

    if (rows.length === 0) {
        return null;
    }

    return (
        <div className="grid gap-2">
            <h3 className="text-sm font-semibold">{heading}</h3>
            <ul className="grid gap-2">
                {rows.map((row) => (
                    <li
                        key={row.id}
                        className="flex flex-wrap items-center gap-3 text-sm"
                    >
                        <span id={`archived-${kind}-${row.id}`}>
                            {row.name}
                        </span>
                        {canRestore && (
                            <ActionButton
                                form={
                                    kind === 'category'
                                        ? restoreCategory.form(row.id)
                                        : restoreBrand.form(row.id)
                                }
                                label={t('Restore')}
                                describedBy={`archived-${kind}-${row.id}`}
                            />
                        )}
                    </li>
                ))}
            </ul>
        </div>
    );
}

ItemCategories.layout = {
    breadcrumbs: [
        {
            title: tk('Categories and brands'),
            href: categoriesIndex(),
        },
    ],
};
