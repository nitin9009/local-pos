import { tk } from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';

/**
 * The print service's commands (A1b-2, ADR 0047 §5). Rust refuses a print
 * unless the window is in front and the user started it: `beginPrint` is
 * called from the click or key that starts the action (or as the reprint
 * question opens), and its one-use token goes with the print.
 */

export type PrinterList = {
    printers: string[];
    chosen: string | null;
    paper: string;
};

export type Printed = {
    /** How many times the document has printed: 1 for the original. */
    prints: number;
    /** When, as a reprint prints it. */
    printed: string;
};

export type Purpose = 'print' | 'reprint';

/** The printer settings' test receipt, as Rust names it. */
export const TEST_RECEIPT = 'test-receipt';

/** A refusal from Rust, by its key, or `unreachable` if Rust didn't answer. */
export class PrintRefused extends Error {
    constructor(readonly key: string) {
        super(key);
    }
}

async function call<T>(
    command: string,
    args?: Record<string, unknown>,
): Promise<T> {
    try {
        return await invoke<T>(command, args);
    } catch (error) {
        const key =
            typeof error === 'object' && error !== null && 'refused' in error
                ? String((error as { refused: unknown }).refused)
                : 'unreachable';

        throw new PrintRefused(key);
    }
}

export const listPrinters = () => call<PrinterList>('printers');

export const savePrinter = (printer: string, paper: string) =>
    call<PrinterList>('save_printer', { printer, paper });

export const beginPrint = (purpose: Purpose, document: string) =>
    call<string>('begin_print', { purpose, document });

export const printTest = (token: string, purpose: Purpose) =>
    call<Printed>('print_test', { token, purpose });

/** What each refusal says, in English (tk): callers translate it with t(). */
export function refusalText(key: string): string {
    switch (key) {
        case 'not_in_front':
            return tk(
                'Nothing was printed: the counter’s window wasn’t in front.',
            );
        case 'no_action':
        case 'expired':
            return tk('Nothing was printed: start the print again.');
        case 'too_soon':
            return tk(
                'Press it again: a reprint waits a moment after the question opens.',
            );
        case 'no_printer':
            return tk('Choose the receipt printer first.');
        case 'printer_failed':
            return tk(
                'The printer didn’t take the receipt. Check that it is on and has paper, then try again.',
            );
        case 'unknown_printer':
            return tk('Choose a printer from the list.');
        case 'unknown_paper':
            return tk('Choose the paper.');
        case 'not_saved':
            return tk('The choice couldn’t be saved. Try again.');
        default:
            return tk(
                'The app couldn’t reach its printing. Close it and open it again.',
            );
    }
}
