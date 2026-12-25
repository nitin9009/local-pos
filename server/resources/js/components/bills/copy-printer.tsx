import { COPY_LABELS } from '@local-pos/ui';
import type { CopyKind, CopyMark, PageSize } from '@local-pos/ui';
import type { ReactNode } from 'react';
import { useEffect, useId, useState } from 'react';
import FormErrors from '@/components/form-errors';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatDateTime } from '@/lib/dates';
import { tk, useTrans } from '@/lib/i18n';
import { jsonCall } from '@/lib/json';
import { selectClass } from '@/lib/select';

export type Printed = { count: number; last: string | null };

/** The page a copy's paper (`a4`, `a5`) prints on, as the shared pages name it. */
export function pageSize(paper: string): PageSize {
    return paper === 'a5' ? 'A5' : 'A4';
}

const PAPERS: Record<string, string> = {
    '80mm': tk('80 mm thermal'),
    '58mm': tk('58 mm thermal'),
    a4: tk('A4'),
    a5: tk('A5'),
};

/** The pages that travel with goods: a duplicate for the transporter prints only on these. */
const PAGES = ['a4', 'a5'];

/** While a copy prints, only it prints. */
const PRINT_ONLY_COPY =
    '@media print { body * { visibility: hidden; } [data-print-area], [data-print-area] * { visibility: visible; } [data-print-area] { position: absolute; inset: 0 auto auto 0; width: 100%; } }';

/**
 * Prints a copy of a bill or credit note (ADR 0043, S8). The user picks
 * the copy (a tax invoice's duplicate for the transporter, triplicate for
 * the supplier, or a plain copy; a bill of supply or credit note, a copy
 * only) and the paper, and presses Print. The copy is recorded on the
 * server first; the page then opens the print dialog with the copy's
 * marking and the "DUPLICATE / REPRINT · printed …" band at the server's time. A
 * cancelled dialog can't be detected: the copy still counts.
 *
 * The last copy printed stays on screen too, under "The copy as printed",
 * with its marking and band, until the page is left (A1b-2): whoever
 * prints sees what the paper says, not only the original above.
 */
export default function CopyPrinter({
    allowed,
    defaultPaper,
    printed: initial,
    url,
    render,
}: {
    allowed: CopyKind[];
    defaultPaper: string;
    printed: Printed;
    /** Where the copy is recorded. */
    url: string;
    /** The document as it prints on `paper`, marked. */
    render: (copy: CopyMark, paper: string) => ReactNode;
}) {
    const { t, tc, locale } = useTrans();
    const id = useId();
    // A plain copy unless chosen otherwise: a duplicate or triplicate is deliberate.
    const [copy, setCopy] = useState<CopyKind>(
        allowed.includes('copy') ? 'copy' : (allowed[0] ?? 'copy'),
    );
    const [chosenPaper, setPaper] = useState(
        defaultPaper in PAPERS ? defaultPaper : '80mm',
    );
    const [printed, setPrinted] = useState(initial);
    const [printing, setPrinting] = useState<{
        copy: CopyMark;
        paper: string;
        seq: number;
    } | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState<string | null>(null);
    const papers = Object.keys(PAPERS).filter(
        (one) => copy !== 'duplicate_transporter' || PAGES.includes(one),
    );
    // The duplicate for the transporter travels with the goods: A4 or A5.
    const paper = papers.includes(chosenPaper) ? chosenPaper : 'a4';

    // Once the marked copy is on the page, the browser's print dialog.
    useEffect(() => {
        if (printing !== null) {
            window.print();
        }
    }, [printing]);

    const print = async () => {
        setBusy(true);
        setMessage(null);

        try {
            const answer = await jsonCall<{
                printed_at?: string;
                printed?: Printed;
                errors?: Record<string, string>;
            }>(url, { method: 'POST', body: { copy, paper }, accept: [422] });

            if (answer.data.errors !== undefined) {
                setErrors(answer.data.errors);

                return;
            }

            setErrors({});
            setPrinted(answer.data.printed ?? printed);
            setMessage(t('Copy recorded. Choose your printer in the dialog.'));
            setPrinting({
                copy: {
                    kind: copy,
                    printed: formatDateTime(
                        answer.data.printed_at ?? new Date().toISOString(),
                        locale,
                    ),
                },
                paper,
                seq: (printing?.seq ?? 0) + 1,
            });
        } catch {
            setMessage(t('The copy couldn’t be recorded. Try again.'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <section
                aria-labelledby={`${id}-title`}
                className="space-y-4 rounded-xl border p-4 print:hidden"
            >
                <h2 id={`${id}-title`} className="font-semibold">
                    {t('Print a copy')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'A copy is never the original. It is marked as a copy, with the time it was printed, and every copy is recorded.',
                    )}
                </p>
                <form
                    noValidate
                    className="flex flex-wrap items-end gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void print();
                    }}
                >
                    <FormErrors errors={errors} />
                    {allowed.length > 1 ? (
                        <fieldset className="grid gap-2" data-field="copy">
                            <legend className="mb-2 text-sm font-medium">
                                {t('Which copy')}
                            </legend>
                            {allowed.map((one) => (
                                <label
                                    key={one}
                                    className="flex items-center gap-2 text-sm"
                                >
                                    <input
                                        type="radio"
                                        name="copy"
                                        value={one}
                                        checked={copy === one}
                                        onChange={() => setCopy(one)}
                                    />
                                    {t(COPY_LABELS[one])}
                                </label>
                            ))}
                            <InputError
                                id={`${id}-copy-error`}
                                message={errors.copy}
                            />
                        </fieldset>
                    ) : (
                        <p className="text-sm">
                            {t('Marked: :copy', { copy: t(COPY_LABELS.copy) })}
                        </p>
                    )}
                    <div className="grid gap-2">
                        <Label htmlFor={`${id}-paper`}>{t('Paper')}</Label>
                        <select
                            id={`${id}-paper`}
                            name="paper"
                            value={paper}
                            className={selectClass}
                            aria-describedby={
                                errors.paper === undefined
                                    ? undefined
                                    : `${id}-paper-error`
                            }
                            onChange={(event) => setPaper(event.target.value)}
                        >
                            {papers.map((one) => (
                                <option key={one} value={one}>
                                    {t(PAPERS[one] ?? one)}
                                </option>
                            ))}
                        </select>
                        <InputError
                            id={`${id}-paper-error`}
                            message={errors.paper}
                        />
                    </div>
                    <Button type="submit" disabled={busy}>
                        {t('Print')}
                    </Button>
                </form>
                <p role="status" className="text-sm empty:hidden">
                    {message}
                </p>
                <p className="text-sm text-muted-foreground">
                    {printed.count === 0 || printed.last === null
                        ? t('No copies printed yet.')
                        : tc(
                              ':count copy printed, the last on :when.|:count copies printed, the last on :when.',
                              printed.count,
                              { when: formatDateTime(printed.last, locale) },
                          )}
                </p>
            </section>
            {/* Outside the section, which never prints. On screen as well
                as on paper: the marked copy, until the page is left. */}
            {printing !== null && (
                <section
                    aria-labelledby={`${id}-printed`}
                    className="space-y-2"
                >
                    <h2
                        id={`${id}-printed`}
                        className="font-semibold print:hidden"
                    >
                        {t('The copy as printed')}
                    </h2>
                    <div
                        className="w-fit max-w-full overflow-x-auto rounded-md border p-3 print:overflow-visible print:border-0 print:p-0"
                        data-print-area
                    >
                        <style>{PRINT_ONLY_COPY}</style>
                        {render(printing.copy, printing.paper)}
                    </div>
                </section>
            )}
        </>
    );
}
