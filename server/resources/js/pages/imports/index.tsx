import { EmptyState } from '@local-pos/ui';
import { Form, Head, Link, setLayoutProps } from '@inertiajs/react';
import { FileUp } from 'lucide-react';
import FormErrors from '@/components/form-errors';
import FormField from '@/components/form-field';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDateTime } from '@/lib/dates';
import { importStatusLabel, kindTitle, templateCsv } from '@/lib/imports';
import type { ImportKind, ImportStatus } from '@/lib/imports';
import { useTrans } from '@/lib/i18n';
import imports from '@/routes/imports';

type Column = { key: string; required: boolean };

type Recent = {
    id: string;
    status: ImportStatus;
    file_name: string;
    uploaded_at: string | null;
    uploaded_by: string | null;
    records: number;
    created: number;
    skipped: number;
    failed: number;
    errors: number;
};

type Props = {
    kind: ImportKind;
    columns: Column[];
    canImport: boolean;
    canSeeCost: boolean;
    canSetCredit: boolean;
    /** Items: the tax rates as the item form lists them, to copy. */
    taxRateNames: string[];
    /** Items: the units' names and symbols, to copy. */
    unitNames: { name: string; symbol: string }[];
    recent: Recent[];
};

/**
 * Masters → Import items, and Import customers and suppliers (ADR 0033):
 * upload a CSV file to have it checked. Nothing is saved until the check
 * is confirmed on its own page. Records already there are skipped, never
 * changed.
 */
export default function ImportIndex({
    kind,
    columns,
    canImport,
    canSeeCost,
    canSetCredit,
    taxRateNames,
    unitNames,
    recent,
}: Props) {
    const { t, tc, locale } = useTrans();
    const routes = imports[kind];
    const title = kindTitle(kind, t);

    setLayoutProps({ breadcrumbs: [{ title, href: routes.index() }] });

    const downloadTemplate = () => {
        const blob = new Blob([templateCsv(columns.map((c) => c.key))], {
            type: 'text/csv;charset=utf-8',
        });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download =
            kind === 'items'
                ? 'items-template.csv'
                : 'customers-and-suppliers-template.csv';
        link.click();
        URL.revokeObjectURL(url);
    };

    return (
        <>
            <Head title={title} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={title}
                    description={
                        kind === 'items'
                            ? t(
                                  'Add many items at once from a CSV file. Items already there are skipped, never changed.',
                              )
                            : t(
                                  'Add many customers and suppliers at once from a CSV file. Parties already there are skipped, never changed.',
                              )
                    }
                />

                {canImport ? (
                    <Form
                        noValidate
                        {...routes.store.form()}
                        options={{ preserveScroll: 'errors' }}
                        className="grid max-w-xl gap-3 rounded-xl border p-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <FormErrors errors={errors} />
                                <FormField
                                    id="import-file"
                                    label={t('CSV file')}
                                    error={errors.file}
                                >
                                    <Input
                                        id="import-file"
                                        name="file"
                                        type="file"
                                        accept=".csv,text/csv"
                                        aria-describedby="import-file-hint"
                                    />
                                </FormField>
                                <p
                                    id="import-file-hint"
                                    className="text-sm text-muted-foreground"
                                >
                                    {t(
                                        'Up to 2,000 lines and 1 MB. Nothing is saved yet: the file is checked first, and you see what it would add.',
                                    )}
                                </p>
                                <div className="flex flex-wrap gap-2">
                                    <Button type="submit" disabled={processing}>
                                        {t('Check file')}
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        onClick={downloadTemplate}
                                    >
                                        {t('Download empty template')}
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                ) : (
                    <p role="status" className="text-sm">
                        {t('Support access never imports files.')}
                    </p>
                )}

                <section
                    aria-labelledby="import-guide-heading"
                    className="grid gap-3"
                >
                    <h2
                        id="import-guide-heading"
                        className="text-base font-semibold"
                    >
                        {t('How to prepare the file')}
                    </h2>
                    <ul className="grid max-w-3xl list-disc gap-1 pl-5 text-sm">
                        <li>
                            {t(
                                'In Excel, choose File → Save As and pick “CSV UTF-8 (Comma delimited)”. Other kinds of CSV file are refused.',
                            )}
                        </li>
                        <li>
                            {kind === 'items'
                                ? t(
                                      'Before typing, format the sku and barcode columns as Text, so Excel keeps every digit.',
                                  )
                                : t(
                                      'Before typing, format the phone and pincode columns as Text, so Excel keeps every digit.',
                                  )}
                        </li>
                        <li>
                            {t(
                                'The first row names the columns, in any order. Leave out the columns you don’t need.',
                            )}
                        </li>
                        <li>
                            {t(
                                'Amounts are in rupees, such as 49.50 or 1,250. Write yes or no (or y or n) where a column asks.',
                            )}
                        </li>
                        {kind === 'items' && (
                            <li>
                                {t(
                                    'Lines with the same name make one item with variants, such as sizes: the first line is its main variant.',
                                )}
                            </li>
                        )}
                    </ul>
                    <div className="overflow-x-auto">
                        <table className="w-full max-w-4xl text-sm">
                            <caption className="sr-only">
                                {t('Columns')}
                            </caption>
                            <thead>
                                <tr className="border-b text-left">
                                    <th scope="col" className="py-2 pr-4">
                                        {t('Column')}
                                    </th>
                                    <th scope="col" className="py-2 pr-4">
                                        {t('Needed')}
                                    </th>
                                    <th scope="col" className="py-2">
                                        {t('What to write')}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {guide(
                                    kind,
                                    columns,
                                    canSeeCost,
                                    canSetCredit,
                                    t,
                                    {
                                        tax_rate: taxRateNames,
                                        unit: unitNames.map(
                                            (unit) =>
                                                `${unit.symbol} (${unit.name})`,
                                        ),
                                    },
                                ).map((row) => (
                                    <tr
                                        key={row.columns}
                                        className="border-b align-top"
                                    >
                                        <th
                                            scope="row"
                                            className="py-2 pr-4 text-left font-mono font-normal"
                                        >
                                            {row.columns}
                                        </th>
                                        <td className="py-2 pr-4">
                                            {row.required ? t('Yes') : t('No')}
                                        </td>
                                        <td className="py-2">
                                            {row.text}
                                            {row.list.length > 0 && (
                                                <>
                                                    <span className="mt-1 block text-muted-foreground">
                                                        {t(
                                                            'This business has:',
                                                        )}
                                                    </span>
                                                    <ul className="flex flex-wrap gap-x-3 gap-y-1">
                                                        {row.list.map(
                                                            (name) => (
                                                                <li key={name}>
                                                                    <code>
                                                                        {name}
                                                                    </code>
                                                                </li>
                                                            ),
                                                        )}
                                                    </ul>
                                                </>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>

                <section
                    aria-labelledby="recent-imports-heading"
                    className="grid gap-3"
                >
                    <h2
                        id="recent-imports-heading"
                        className="text-base font-semibold"
                    >
                        {t('Recent imports')}
                    </h2>
                    {recent.length === 0 ? (
                        <EmptyState
                            icon={<FileUp />}
                            title={t('No imports yet')}
                            description={t(
                                'Files you check appear here, with what they added.',
                            )}
                        />
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <caption className="sr-only">
                                    {t('Recent imports')}
                                </caption>
                                <thead>
                                    <tr className="border-b text-left">
                                        <th scope="col" className="py-2 pr-4">
                                            {t('File')}
                                        </th>
                                        <th scope="col" className="py-2 pr-4">
                                            {t('Uploaded')}
                                        </th>
                                        <th scope="col" className="py-2 pr-4">
                                            {t('Status')}
                                        </th>
                                        <th scope="col" className="py-2">
                                            {t('Result')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {recent.map((row) => (
                                        <tr key={row.id} className="border-b">
                                            <td className="py-2 pr-4">
                                                <Link
                                                    href={routes.show.url(
                                                        row.id,
                                                    )}
                                                    className="underline-offset-4 hover:underline"
                                                >
                                                    {row.file_name}
                                                </Link>
                                            </td>
                                            <td className="py-2 pr-4">
                                                {t(':when by :name', {
                                                    when: formatDateTime(
                                                        row.uploaded_at,
                                                        locale,
                                                    ),
                                                    name:
                                                        row.uploaded_by ?? '—',
                                                })}
                                            </td>
                                            <td className="py-2 pr-4">
                                                {importStatusLabel(
                                                    row.status,
                                                    t,
                                                )}
                                            </td>
                                            <td className="py-2">
                                                {resultText(row, t, tc)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>
        </>
    );
}

type T = (
    key: string,
    replacements?: Record<string, string | number>,
) => string;

type TC = (key: string, count: number) => string;

function resultText(row: Recent, t: T, tc: TC): string {
    if (row.status === 'invalid') {
        return tc(':count problem|:count problems', row.errors);
    }

    if (row.status === 'ready' || row.status === 'expired') {
        return tc(':count record checked|:count records checked', row.records);
    }

    return t('Added :created, skipped :skipped, not added :failed', {
        created: row.created,
        skipped: row.skipped,
        failed: row.failed,
    });
}

type GuideRow = {
    columns: string;
    required: boolean;
    text: string;
    /** What this business has, to copy into the column. */
    list: string[];
};

/**
 * What each column takes, in the order of the template. The option columns
 * share one row.
 */
function guide(
    kind: ImportKind,
    columns: Column[],
    canSeeCost: boolean,
    canSetCredit: boolean,
    t: T,
    lists: Record<string, string[]>,
): GuideRow[] {
    const texts: Record<string, string> =
        kind === 'items'
            ? {
                  name: t(
                      'The item’s name. Lines with the same name are one item.',
                  ),
                  kind: t('goods or service. Empty means goods.'),
                  unit: t(
                      'A unit’s symbol or name from Masters → Units, such as kg or pcs.',
                  ),
                  tax_rate: t(
                      'A tax rate as the item form lists it, such as GST 5% or Exempt (0%), or just its name.',
                  ),
                  hsn_code: t('The HSN code for goods, or SAC for services.'),
                  prices_include_tax: t(
                      'yes or no. Empty follows the business’s setting.',
                  ),
                  sale_price: t('The price in rupees, such as 49.50.'),
                  mrp: t(
                      'The MRP in rupees, if it has one. A price that includes tax can’t be above it.',
                  ),
                  cost: canSeeCost
                      ? t('What it costs you, in rupees.')
                      : t(
                            'Leave this column out: your role doesn’t show costs.',
                        ),
                  sku: t(
                      'Your own code for it: up to 40 letters, digits or symbols, with no spaces.',
                  ),
                  barcode: t(
                      'The barcode printed on it, with its check digit. One per line.',
                  ),
                  category: t(
                      'Its category. One that isn’t there yet is added.',
                  ),
                  brand: t('Its brand. One that isn’t there yet is added.'),
                  option: t(
                      'For variants: up to three options and their values, such as Size and M.',
                  ),
              }
            : {
                  name: t('The customer’s or supplier’s name.'),
                  customer: t('yes if they buy from you.'),
                  supplier: t('yes if you buy from them. A party can be both.'),
                  registration: t(
                      'One of :types. Empty means regular with a GSTIN, else unregistered.',
                      {
                          types: 'regular, composition, unregistered, consumer, sez_unit, sez_developer, overseas',
                      },
                  ),
                  gstin: t(
                      'Their 15-character GSTIN, if registered. It decides their state.',
                  ),
                  phone: t('A 10-digit Indian mobile or phone number.'),
                  email: t('Their email address.'),
                  address: t('Their address.'),
                  city: t('Their town or city.'),
                  state: t(
                      'The state’s name or two-digit GST code. Empty means your business’s state.',
                  ),
                  pincode: t('A 6-digit PIN code.'),
                  customer_group: t(
                      'A customer group, such as Wholesale. One that isn’t there yet is added.',
                  ),
                  credit_limit: canSetCredit
                      ? t('The most they may owe you, in rupees.')
                      : t(
                            'Leave this column out: credit needs your role for the whole business.',
                        ),
                  credit_days: canSetCredit
                      ? t('Days they have to pay, from 0 to 365.')
                      : t(
                            'Leave this column out: credit needs your role for the whole business.',
                        ),
              };
    const rows: GuideRow[] = [];
    const options = columns.filter((c) => c.key.startsWith('option'));

    for (const column of columns) {
        if (column.key.startsWith('option')) {
            if (column === options[0]) {
                rows.push({
                    columns: `${options[0].key} … ${options[options.length - 1].key}`,
                    required: false,
                    text: texts.option ?? '',
                    list: [],
                });
            }

            continue;
        }

        rows.push({
            columns: column.key,
            required: column.required,
            text: texts[column.key] ?? '',
            list: lists[column.key] ?? [],
        });
    }

    return rows;
}

ImportIndex.layout = { breadcrumbs: [] };
