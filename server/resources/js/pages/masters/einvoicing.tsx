import { EmptyState } from '@local-pos/ui';
import { Form, Head } from '@inertiajs/react';
import { FileCheck } from 'lucide-react';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCalendarDate, formatDateTime } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { groupWholeRupees, regroupRupees } from '@/lib/money';
import { declare, index as einvoicingIndex } from '@/routes/einvoicing';

type DeclarationRow = {
    financial_year: number;
    label: string;
    turnover_paise: number;
    reason: string | null;
    declared_by: string;
    declared_at: string | null;
};

/** The declaration in force for a year, and the corrections it replaced (newest first). */
type Declaration = DeclarationRow & {
    replaced: DeclarationRow[];
    /** Coverage that stays although this year no longer supports it: documents were issued under it. */
    coverage_held_from: string | null;
};

type Pan = {
    pan: string;
    companies: { id: string; name: string; gstin: string }[];
    covered_from: string | null;
    can_declare: boolean;
    declarations: Declaration[];
};

type Props = {
    thresholdPaise: number;
    years: { value: number; label: string }[];
    pans: Pan[];
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * E-invoicing coverage by PAN (ADR 0026 §6): declared turnover per year,
 * and from when the PAN must e-invoice. No GSP connection yet (Phase 5).
 */
export default function EInvoicingIndex({
    thresholdPaise,
    years,
    pans,
}: Props) {
    const { t, locale } = useTrans();
    const threshold = `₹${groupWholeRupees(thresholdPaise) ?? ''}`;

    return (
        <>
            <Head title={t('E-invoicing')} />
            <div className="flex max-w-4xl flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('E-invoicing')}
                    description={t(
                        'A PAN must e-invoice from 1 April after the first financial year whose aggregate turnover exceeds :amount, and it stays covered. Declare each year’s turnover for the whole PAN, across all its GSTINs.',
                        { amount: threshold },
                    )}
                />

                {pans.length === 0 ? (
                    <EmptyState
                        icon={<FileCheck />}
                        title={t('No company has a GSTIN yet')}
                        description={t(
                            'E-invoicing is decided for the PAN in a company’s GSTIN. Add the GSTIN to the company first.',
                        )}
                    />
                ) : (
                    pans.map((pan) => (
                        <section
                            key={pan.pan}
                            aria-labelledby={`pan-${pan.pan}`}
                            className="grid gap-4 rounded-xl border p-4"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h2
                                    id={`pan-${pan.pan}`}
                                    className="text-base font-semibold"
                                >
                                    {t('PAN :pan', { pan: pan.pan })}
                                </h2>
                                {pan.covered_from ? (
                                    <Badge>
                                        {t('Must e-invoice from :date', {
                                            date: formatCalendarDate(
                                                pan.covered_from,
                                                locale,
                                            ),
                                        })}
                                    </Badge>
                                ) : (
                                    <Badge variant="secondary">
                                        {t('Not required to e-invoice')}
                                    </Badge>
                                )}
                            </div>

                            <ul className="grid gap-1 text-sm text-muted-foreground">
                                {pan.companies.map((company) => (
                                    <li key={company.id}>
                                        {t(':name · GSTIN :gstin', {
                                            name: company.name,
                                            gstin: company.gstin,
                                        })}
                                    </li>
                                ))}
                            </ul>

                            {pan.declarations.length === 0 ? (
                                <p className="text-sm">
                                    {t('No turnover declared yet.')}
                                </p>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full text-sm">
                                        <caption className="sr-only">
                                            {t(
                                                'Declared turnover for PAN :pan',
                                                {
                                                    pan: pan.pan,
                                                },
                                            )}
                                        </caption>
                                        <thead className="text-left text-muted-foreground">
                                            <tr>
                                                <th
                                                    scope="col"
                                                    className="py-2 pr-4 font-medium"
                                                >
                                                    {t('Financial year')}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className="py-2 pr-4 text-right font-medium"
                                                >
                                                    {t('Turnover (₹)')}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className="py-2 pr-4 font-medium"
                                                >
                                                    {t('Declared by')}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className="py-2 pr-4 font-medium"
                                                >
                                                    {t('When')}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className="py-2 pr-4 font-medium"
                                                >
                                                    {t('Reason')}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className="py-2 font-medium"
                                                >
                                                    {t('Status')}
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {pan.declarations.flatMap((row) => [
                                                <DeclarationTableRow
                                                    key={`${row.financial_year}-in-force`}
                                                    row={row}
                                                    status={t('In force')}
                                                    note={
                                                        row.coverage_held_from
                                                            ? t(
                                                                  'Coverage stays because documents were issued under it',
                                                              )
                                                            : undefined
                                                    }
                                                />,
                                                ...row.replaced.map(
                                                    (earlier, index) => (
                                                        <DeclarationTableRow
                                                            key={`${row.financial_year}-replaced-${index}`}
                                                            row={earlier}
                                                            status={t(
                                                                'Replaced by a correction',
                                                            )}
                                                            replaced
                                                        />
                                                    ),
                                                ),
                                            ])}
                                        </tbody>
                                    </table>
                                </div>
                            )}

                            {pan.can_declare && (
                                <DeclareForm pan={pan} years={years} />
                            )}
                        </section>
                    ))
                )}
            </div>
        </>
    );
}

function DeclarationTableRow({
    row,
    status,
    note,
    replaced = false,
}: {
    row: DeclarationRow;
    status: string;
    note?: string;
    replaced?: boolean;
}) {
    const { locale } = useTrans();

    return (
        <tr className={replaced ? 'text-muted-foreground' : 'border-t'}>
            <td className="py-2 pr-4">{row.label}</td>
            <td className="py-2 pr-4 text-right tabular-nums">
                {groupWholeRupees(
                    row.turnover_paise - (row.turnover_paise % 100),
                )}
            </td>
            <td className="py-2 pr-4">{row.declared_by}</td>
            <td className="py-2 pr-4">
                {formatDateTime(row.declared_at, locale)}
            </td>
            <td className="py-2 pr-4">{row.reason ?? ''}</td>
            <td className="py-2">
                {status}
                {note && (
                    <span className="block text-xs text-muted-foreground">
                        {note}
                    </span>
                )}
            </td>
        </tr>
    );
}

function DeclareForm({ pan, years }: { pan: Pan; years: Props['years'] }) {
    const { t } = useTrans();
    const id = `declare-${pan.pan}`;

    return (
        <Form
            noValidate
            {...declare.form()}
            options={{ preserveScroll: true }}
            resetOnSuccess
            className="grid gap-3 border-t pt-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-3 sm:grid-cols-3">
                    <FormErrors />
                    <legend className="mb-2 text-sm font-semibold">
                        {t('Declare turnover')}
                    </legend>
                    {pan.companies.length > 1 ? (
                        <div className="grid gap-2">
                            <Label htmlFor={`${id}-company`}>
                                {t('Company')}
                            </Label>
                            <select
                                id={`${id}-company`}
                                name="company_id"
                                className={selectClass}
                            >
                                {pan.companies.map((company) => (
                                    <option key={company.id} value={company.id}>
                                        {company.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    ) : (
                        <input
                            type="hidden"
                            name="company_id"
                            value={pan.companies[0]?.id ?? ''}
                        />
                    )}
                    <div className="grid gap-2">
                        <Label htmlFor={`${id}-year`}>
                            {t('Financial year')}
                        </Label>
                        <select
                            id={`${id}-year`}
                            name="financial_year"
                            className={selectClass}
                        >
                            {years.map((year) => (
                                <option key={year.value} value={year.value}>
                                    {year.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor={`${id}-turnover`}>
                            {t('Aggregate turnover (₹)')}
                        </Label>
                        <Input
                            id={`${id}-turnover`}
                            name="turnover"
                            inputMode="numeric"
                            required
                            aria-describedby={`${id}-turnover-help`}
                            onBlur={(event) => {
                                event.currentTarget.value = regroupRupees(
                                    event.currentTarget.value,
                                );
                            }}
                        />
                        <p
                            id={`${id}-turnover-help`}
                            className="text-xs text-muted-foreground"
                        >
                            {t(
                                'Whole rupees, for the whole PAN. It is recorded in the audit log.',
                            )}
                        </p>
                        <InputError message={errors.turnover} />
                    </div>
                    <div className="grid gap-2 sm:col-span-3">
                        <Label htmlFor={`${id}-reason`}>
                            {t('Reason for a correction')}
                        </Label>
                        <Input
                            id={`${id}-reason`}
                            name="reason"
                            maxLength={500}
                            aria-describedby={`${id}-reason-help`}
                        />
                        <p
                            id={`${id}-reason-help`}
                            className="text-xs text-muted-foreground"
                        >
                            {t(
                                'Needed when you change a year already declared. A correction can withdraw e-invoicing until a document is issued under it.',
                            )}
                        </p>
                        <InputError message={errors.reason} />
                    </div>
                    <div className="sm:col-span-3">
                        <Button type="submit" disabled={processing}>
                            {t('Declare turnover')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

EInvoicingIndex.layout = {
    breadcrumbs: [
        {
            title: tk('E-invoicing'),
            href: einvoicingIndex(),
        },
    ],
};
