import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import DateField from '@/components/date-field';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { SeriesProblem } from '@/components/series-problem';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import { seriesPreview, seriesProblem } from '@/lib/series';
import { business, complete, invoice, show } from '@/routes/setup';

type Props = {
    steps: string[];
    done: string[];
    company: {
        name: string;
        legal_name: string | null;
        gstin: string | null;
        state_code: string;
    } | null;
    /** The day the books begin, or will if this is saved as it is. */
    booksBeginOn: string;
    booksEarliest: string;
    hasBranch: boolean;
    states: { code: string; name: string }[];
    format: string | null;
    preview: { year: number; branch: string; counter: string };
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * Setting up the business (ADR 0025 §7). Any step can be skipped and
 * done later; the printer and items steps arrive with their features.
 */
export default function Setup({
    steps,
    done,
    company,
    booksBeginOn,
    booksEarliest,
    hasBranch,
    states,
    format,
    preview,
}: Props) {
    const { t } = useTrans();
    const titles: Record<string, string> = {
        business: t('Business profile'),
        invoice: t('Invoice format'),
        printer: t('Printer test'),
        items: t('First items'),
    };

    return (
        <>
            <Head title={t('Set up your business')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title={t('Set up your business')}
                    description={t(
                        'Four short steps. Skip any of them and come back later; you can change everything in Settings too.',
                    )}
                />

                <ol className="flex flex-wrap gap-2" aria-label={t('Steps')}>
                    {steps.map((step, index) => (
                        <li key={step}>
                            <Badge
                                variant={
                                    done.includes(step)
                                        ? 'default'
                                        : 'secondary'
                                }
                            >
                                {index + 1}. {titles[step]}
                                {done.includes(step) ? ` · ${t('Done')}` : ''}
                            </Badge>
                        </li>
                    ))}
                </ol>

                <BusinessStep
                    company={company}
                    booksBeginOn={booksBeginOn}
                    booksEarliest={booksEarliest}
                    hasBranch={hasBranch}
                    states={states}
                    title={titles.business}
                />
                <InvoiceStep
                    format={format}
                    preview={preview}
                    title={titles.invoice}
                    disabled={company === null}
                />
                <PlaceholderStep
                    step="printer"
                    title={titles.printer}
                    text={t(
                        'Printer tests come with the counter app. Mark this done to finish setup for now.',
                    )}
                    done={done.includes('printer')}
                />
                <PlaceholderStep
                    step="items"
                    title={titles.items}
                    text={t(
                        'Adding items comes with the item master. Mark this done to finish setup for now.',
                    )}
                    done={done.includes('items')}
                />
            </div>
        </>
    );
}

function BusinessStep({
    company,
    booksBeginOn,
    booksEarliest,
    hasBranch,
    states,
    title,
}: {
    company: Props['company'];
    booksBeginOn: string;
    booksEarliest: string;
    hasBranch: boolean;
    states: Props['states'];
    title: string;
}) {
    const { t } = useTrans();

    return (
        <Form
            noValidate
            {...business.form()}
            options={{ preserveScroll: true }}
            className="grid max-w-xl gap-2 rounded-xl border p-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-2">
                    <legend className="text-base font-semibold">
                        1. {title}
                    </legend>
                    <FormErrors />
                    <Label htmlFor="company-name">{t('Business name')}</Label>
                    <Input
                        id="company-name"
                        name="name"
                        required
                        maxLength={150}
                        defaultValue={company?.name ?? ''}
                    />
                    <InputError id="company-name-error" message={errors.name} />
                    <Label htmlFor="company-legal-name">
                        {t('Legal name (if different)')}
                    </Label>
                    <Input
                        id="company-legal-name"
                        name="legal_name"
                        maxLength={200}
                        defaultValue={company?.legal_name ?? ''}
                    />
                    <InputError
                        id="company-legal-name-error"
                        message={errors.legal_name}
                    />
                    <Label htmlFor="company-state">{t('State')}</Label>
                    <select
                        id="company-state"
                        name="state_code"
                        required
                        className={selectClass}
                        defaultValue={company?.state_code ?? ''}
                    >
                        <option value="" disabled>
                            {t('Choose the state')}
                        </option>
                        {states.map(({ code, name }) => (
                            <option key={code} value={code}>
                                {code} · {name}
                            </option>
                        ))}
                    </select>
                    <InputError
                        id="company-state-error"
                        message={errors.state_code}
                    />
                    <Label htmlFor="company-gstin">
                        {t('GSTIN (leave empty if not registered)')}
                    </Label>
                    <Input
                        id="company-gstin"
                        name="gstin"
                        maxLength={15}
                        className="font-mono uppercase"
                        defaultValue={company?.gstin ?? ''}
                    />
                    <InputError
                        id="company-gstin-error"
                        message={errors.gstin}
                    />
                    <DateField
                        id="books-begin-on"
                        name="books_begin_on"
                        label={t('Books begin on')}
                        min={booksEarliest}
                        defaultValue={booksBeginOn}
                        shown={(date) => t('From :date', { date })}
                        error={errors.books_begin_on}
                    />
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'The day you start keeping accounts here, usually 1 April. You’ll enter what you owned and owed on it as opening balances.',
                        )}
                    </p>
                    {!hasBranch && (
                        <>
                            <Label htmlFor="branch-name">
                                {t('First shop or branch')}
                            </Label>
                            <Input
                                id="branch-name"
                                name="branch_name"
                                required
                                maxLength={150}
                            />
                            <InputError
                                id="branch-name-error"
                                message={errors.branch_name}
                            />
                            <Label htmlFor="branch-code">
                                {t(
                                    'Short code for that branch (used in invoice numbers)',
                                )}
                            </Label>
                            <Input
                                id="branch-code"
                                name="branch_code"
                                required
                                maxLength={10}
                                className="max-w-32 font-mono uppercase"
                            />
                            <InputError
                                id="branch-code-error"
                                message={errors.branch_code}
                            />
                        </>
                    )}
                    <div>
                        <Button type="submit" disabled={processing}>
                            {t('Save business profile')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

function InvoiceStep({
    format,
    preview,
    title,
    disabled,
}: {
    format: string | null;
    preview: Props['preview'];
    title: string;
    disabled: boolean;
}) {
    const { t } = useTrans();
    const [value, setValue] = useState(format ?? '{CTR}/{FY}/{SEQ:5}');
    const example = seriesPreview(value, preview);
    const problem = seriesProblem(value, preview);

    return (
        <Form
            noValidate
            {...invoice.form()}
            options={{ preserveScroll: true }}
            className="grid max-w-xl gap-2 rounded-xl border p-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-2" disabled={disabled}>
                    <legend className="text-base font-semibold">
                        2. {title}
                    </legend>
                    <FormErrors />
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'GST invoice numbers are at most 16 characters: letters, digits, "-" and "/". {FY} is the financial year, {BR} the branch code, {CTR} the counter code, and {SEQ:5} a five-digit running number.',
                        )}
                    </p>
                    <Label htmlFor="series-format">
                        {t('Invoice number format')}
                    </Label>
                    <Input
                        id="series-format"
                        name="format"
                        required
                        maxLength={64}
                        value={value}
                        onChange={(event) => setValue(event.target.value)}
                        className="max-w-sm font-mono"
                    />
                    <InputError
                        id="series-format-error"
                        message={errors.format}
                    />
                    <p role="status" className="text-sm">
                        {t(
                            'First number this year: :example (:length characters)',
                            {
                                example,
                                length: example.length,
                            },
                        )}
                    </p>
                    <SeriesProblem problem={problem} />
                    <div>
                        <Button
                            type="submit"
                            disabled={processing || problem !== null}
                        >
                            {t('Save invoice format')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

function PlaceholderStep({
    step,
    title,
    text,
    done,
}: {
    step: 'printer' | 'items';
    title: string;
    text: string;
    done: boolean;
}) {
    const { t } = useTrans();

    return (
        <section className="grid max-w-xl gap-2 rounded-xl border p-4">
            <h2 className="text-base font-semibold">
                {step === 'printer' ? 3 : 4}. {title}
            </h2>
            <p className="text-sm text-muted-foreground">{text}</p>
            {!done && (
                <Form
                    noValidate
                    {...complete.form(step)}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <>
                            <FormErrors />
                            <Button
                                type="submit"
                                size="sm"
                                variant="secondary"
                                disabled={processing}
                            >
                                {t('Mark :step as done', { step: title })}
                            </Button>
                        </>
                    )}
                </Form>
            )}
        </section>
    );
}

Setup.layout = {
    breadcrumbs: [{ title: tk('Set up your business'), href: show() }],
};
