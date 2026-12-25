import {
    ReprintConfirm,
    ReprintRefusal,
    useReprintAsk,
    useUiText,
} from '@local-pos/ui';
import { useEffect, useId, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import {
    beginPrint,
    listPrinters,
    PrintRefused,
    printTest,
    refusalText,
    savePrinter,
    TEST_RECEIPT,
} from './printer';
import type { PrinterList } from './printer';

const field =
    'h-10 w-full rounded-md border border-input bg-background px-3 text-base outline-none focus-visible:ring-2 focus-visible:ring-ring';
const button =
    'inline-flex h-10 items-center justify-center rounded-md border border-border px-4 text-sm font-medium outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50';

const PAPERS: Record<string, string> = {
    '58mm': '58 mm thermal',
    '80mm': '80 mm thermal',
};

function keyOf(error: unknown): string {
    return error instanceof PrintRefused ? error.key : 'unreachable';
}

/**
 * The counter's receipt printer (A1b-2, ADR 0047 §5): which printer and
 * paper, and a test receipt. The app prints to the printer chosen here and
 * never changes the shop's default printer.
 *
 * "Print again" asks first, with the print count, as every reprint does:
 * the token is asked for as the question opens, and Rust takes it only a
 * moment later, with the window still in front. The reprint prints
 * "DUPLICATE / REPRINT" with the time and its print number.
 */
export function PrinterSettings() {
    const { t, tc } = useUiText();
    const id = useId();
    const [list, setList] = useState<PrinterList | null>(null);
    const [printer, setPrinter] = useState('');
    const [paper, setPaper] = useState('80mm');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [message, setMessage] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [prints, setPrints] = useState(0);
    const reprintToken = useRef<string | null>(null);

    useEffect(() => {
        let current = true;

        listPrinters()
            .then((answer) => {
                if (!current) {
                    return;
                }
                setList(answer);
                setPrinter(answer.chosen ?? '');
                setPaper(answer.paper in PAPERS ? answer.paper : '80mm');
            })
            .catch(
                (error: unknown) =>
                    current && setMessage(t(refusalText(keyOf(error)))),
            );

        return () => {
            current = false;
        };
    }, [t]);

    const again = useReprintAsk<'receipt'>(async () => {
        try {
            // A token lost to a refusal is asked for again; Rust then waits
            // its moment before taking it.
            reprintToken.current ??= await beginPrint('reprint', TEST_RECEIPT);
            const printed = await printTest(reprintToken.current, 'reprint');
            reprintToken.current = null;
            setPrints(printed.prints);
            setMessage(t('Reprint printed.'));
        } catch (error) {
            const key = keyOf(error);
            if (key !== 'too_soon') {
                reprintToken.current = null;
            }
            throw new ReprintRefusal(t(refusalText(key)));
        }
    });

    const save = async (event: FormEvent) => {
        event.preventDefault();
        setBusy(true);
        setMessage(null);

        try {
            const answer = await savePrinter(printer, paper);
            setList(answer);
            setErrors({});
            setMessage(t('The receipt printer was saved.'));
        } catch (error) {
            const key = keyOf(error);
            if (key === 'unknown_paper') {
                setErrors({ paper: t(refusalText(key)) });
            } else if (key === 'unknown_printer') {
                setErrors({ printer: t(refusalText(key)) });
            } else {
                setErrors({});
                setMessage(t(refusalText(key)));
            }
        } finally {
            setBusy(false);
        }
    };

    // The click starts the action: the token is asked for here.
    const printOriginal = async () => {
        setBusy(true);
        setMessage(null);

        try {
            const token = await beginPrint('print', TEST_RECEIPT);
            const printed = await printTest(token, 'print');
            setPrints(printed.prints);
            setMessage(t('Test receipt printed.'));
        } catch (error) {
            setMessage(t(refusalText(keyOf(error))));
        } finally {
            setBusy(false);
        }
    };

    const askAgain = async (from: HTMLElement) => {
        setMessage(null);
        reprintToken.current = null;
        again.ask('receipt', from);

        try {
            reprintToken.current = await beginPrint('reprint', TEST_RECEIPT);
        } catch {
            // Asked for again on confirm, where a refusal shows.
            reprintToken.current = null;
        }
    };

    const chosen = list?.chosen ?? null;

    return (
        <section
            aria-labelledby={`${id}-title`}
            className="w-full max-w-md space-y-3 rounded-md border border-border p-4"
        >
            <h2 id={`${id}-title`} className="text-base font-medium">
                {t('Receipt printer')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {t(
                    'This app prints to the printer chosen here and keeps the shop’s default printer unchanged.',
                )}
            </p>
            <form
                noValidate
                className="space-y-3"
                onSubmit={(event) => void save(event)}
            >
                <div className="space-y-1">
                    <label
                        htmlFor={`${id}-printer`}
                        className="text-sm font-medium"
                    >
                        {t('Printer')}
                    </label>
                    <select
                        id={`${id}-printer`}
                        name="printer"
                        className={field}
                        value={printer}
                        aria-describedby={
                            errors.printer === undefined
                                ? undefined
                                : `${id}-printer-error`
                        }
                        onChange={(event) => setPrinter(event.target.value)}
                    >
                        <option value="">{t('Choose a printer')}</option>
                        {(list?.printers ?? []).map((name) => (
                            <option key={name} value={name}>
                                {name}
                            </option>
                        ))}
                    </select>
                    {errors.printer !== undefined && (
                        <p
                            id={`${id}-printer-error`}
                            className="text-sm text-destructive"
                        >
                            {errors.printer}
                        </p>
                    )}
                </div>
                <div className="space-y-1">
                    <label
                        htmlFor={`${id}-paper`}
                        className="text-sm font-medium"
                    >
                        {t('Paper')}
                    </label>
                    <select
                        id={`${id}-paper`}
                        name="paper"
                        className={field}
                        value={paper}
                        aria-describedby={
                            errors.paper === undefined
                                ? undefined
                                : `${id}-paper-error`
                        }
                        onChange={(event) => setPaper(event.target.value)}
                    >
                        {Object.entries(PAPERS).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ))}
                    </select>
                    {errors.paper !== undefined && (
                        <p
                            id={`${id}-paper-error`}
                            className="text-sm text-destructive"
                        >
                            {errors.paper}
                        </p>
                    )}
                </div>
                <div className="flex flex-wrap gap-2">
                    <button type="submit" className={button} disabled={busy}>
                        {t('Save')}
                    </button>
                    <button
                        type="button"
                        className={button}
                        disabled={busy || chosen === null}
                        onClick={() => void printOriginal()}
                    >
                        {t('Print a test receipt')}
                    </button>
                    {prints > 0 && (
                        <button
                            type="button"
                            className={button}
                            aria-expanded={again.asking !== null}
                            onClick={(event) =>
                                void askAgain(event.currentTarget)
                            }
                        >
                            {t('Print again')}
                        </button>
                    )}
                </div>
            </form>
            {again.asking !== null && (
                <ReprintConfirm
                    counts={[
                        tc(
                            'This test receipt has printed :count time.|This test receipt has printed :count times.',
                            prints,
                        ),
                    ]}
                    busy={again.recording}
                    refusal={again.refusal}
                    onConfirm={() => void again.confirm()}
                    onCancel={again.close}
                />
            )}
            <p role="status" className="text-sm empty:hidden">
                {message}
            </p>
        </section>
    );
}
