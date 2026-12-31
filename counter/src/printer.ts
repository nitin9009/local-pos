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
    /** Whether the job opened the cash drawer. */
    drawer: boolean;
};

/** The last bill saved on this PC (A5-2), for a reprint after a restart. */
export type LastBill = {
    id: string;
    number: string;
    prints: number;
    /** False for a bill saved before printing came: the back office reprints it. */
    printable: boolean;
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

/**
 * A saved bill (A5-2): its receipt printed, answering once the printer has
 * it, or its A4 or A5 copy recorded as the page's print dialog opens.
 */
export const billPrint = (
    token: string,
    purpose: Purpose,
    id: string,
    format: 'receipt' | 'A4' | 'A5',
    nothingCameOut: boolean,
) =>
    call<Printed>('bill_print', {
        token,
        purpose,
        id,
        format,
        nothingCameOut,
    });

/** A saved credit note (A7-1c), printed as a bill is. */
export const notePrint = (
    token: string,
    purpose: Purpose,
    id: string,
    format: 'receipt' | 'A4' | 'A5',
    nothingCameOut: boolean,
) =>
    call<Printed>('note_print', {
        token,
        purpose,
        id,
        format,
        nothingCameOut,
    });

/**
 * An exchange's credit note and new bill (A7-2b), in one job: the token is
 * begun for the note, whose ID goes here.
 */
export const exchangePrint = (
    token: string,
    purpose: Purpose,
    id: string,
    format: 'receipt' | 'A4' | 'A5',
    nothingCameOut: boolean,
) =>
    call<{ note: Printed; bill: Printed }>('exchange_print', {
        token,
        purpose,
        id,
        format,
        nothingCameOut,
    });

export const lastBill = () => call<LastBill | null>('last_bill');

/** How many saved bills wait to reach the server. */
export const billsWaiting = () => call<number>('bills_waiting');

/** What each refusal says, in English (tk): callers translate it with t(). */
export function refusalText(
    key: string,
    document: 'invoice' | 'credit_note' | 'exchange' = 'invoice',
): string {
    if (document === 'exchange') {
        switch (key) {
            case 'no_receipt':
                return tk(
                    'This exchange was saved before it could print here. Reprint it from the back office once it reaches the server.',
                );
            case 'already_printed':
                return tk(
                    'This exchange has printed already. Use “Print both again”.',
                );
            case 'not_printed_yet':
                return tk(
                    'This exchange hasn’t printed yet. Use “Print both”.',
                );
            case 'unknown_bill':
                return tk('This exchange isn’t on this PC.');
        }
    }

    if (document === 'credit_note') {
        switch (key) {
            case 'no_receipt':
                return tk(
                    'This credit note was saved before it could print here. Reprint it from the back office once it reaches the server.',
                );
            case 'already_printed':
                return tk(
                    'This credit note has printed already. Use “Print again”.',
                );
            case 'not_printed_yet':
                return tk(
                    'This credit note hasn’t printed yet. Use “Print the credit note”.',
                );
            case 'unknown_bill':
                return tk('This credit note isn’t on this PC.');
        }
    }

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
        case 'printer_offline':
            return tk(
                'The receipt printer is off or not connected. Switch it on and check its cable, then print again.',
            );
        case 'paper_out':
            return tk(
                'The receipt printer is out of paper. Load a roll, then print again.',
            );
        case 'paper_jam':
            return tk(
                'The paper is stuck in the receipt printer. Clear it, then print again.',
            );
        case 'door_open':
            return tk(
                'The receipt printer’s cover is open. Close it, then print again.',
            );
        case 'printer_attention':
        case 'printer_error':
            return tk(
                'The receipt printer needs attention. Check it, then print again.',
            );
        case 'printer_stuck':
            return tk(
                'The receipt didn’t print in time and was taken off the printer’s queue. Check that the printer is on and has paper, then print again.',
            );
        case 'busy':
            return tk(
                'Another print is still going. Wait for it, then try again.',
            );
        case 'no_receipt':
            return tk(
                'This bill was saved before printing came. Reprint it from the back office once it reaches the server.',
            );
        case 'already_printed':
            return tk('This bill has printed already. Use “Print again”.');
        case 'not_printed_yet':
            return tk('This bill hasn’t printed yet. Use “Print the bill”.');
        case 'unknown_bill':
            return tk('This bill isn’t on this PC.');
        case 'signed_out':
            return tk('Sign in again to print.');
        case 'must_change':
            return tk('Change your PIN first, then print.');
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
