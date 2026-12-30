import { tk } from '../text';

/**
 * The counter's one key map (ADR 0035 §7), shared by the web counter and
 * the counter app, so a cashier's hands learn it once.
 *
 * It avoids every key the browser keeps or acts on: F1 (help), F3 and
 * Ctrl+F (find), F5 and Ctrl+R (reload), F6, Ctrl+L and Alt+D (address
 * bar), F7 (caret browsing), F10 and Alt (menu), F11 (full screen), F12
 * (developer tools), Ctrl+W, Ctrl+T and Ctrl+N (tabs and windows), Ctrl+H
 * (history) and Shift+F5, Shift+F6 and Shift+F10. Shift+F12 does nothing
 * in Chrome or Edge, so it takes a return (W2b-1).
 */
export type CounterAction =
    | 'scan'
    | 'quantity'
    | 'pack'
    | 'lineDiscount'
    | 'billDiscount'
    | 'payment'
    | 'removeLine'
    | 'clearBill'
    | 'close'
    | 'hold'
    | 'recall'
    | 'takeReturn';

export type CounterKey = {
    action: CounterAction;
    /** KeyboardEvent.key */
    key: string;
    shift: boolean;
    /** Shown on screen, as printed on the key. */
    shown: string;
    label: string;
    /** Kept from other uses on the web; the counter app uses it (A4-2, `KeyHelp`'s `shown`). */
    reserved?: boolean;
    /** Only where it says, such as the list of lines. */
    where?: string;
};

export const COUNTER_KEYS: readonly CounterKey[] = [
    {
        action: 'scan',
        key: 'F2',
        shift: false,
        shown: 'F2',
        label: tk('Scan or search'),
    },
    {
        action: 'quantity',
        key: 'F4',
        shift: false,
        shown: 'F4',
        label: tk('Quantity'),
    },
    {
        action: 'pack',
        key: 'F4',
        shift: true,
        shown: 'Shift+F4',
        label: tk('Unit or pack'),
    },
    {
        action: 'lineDiscount',
        key: 'F8',
        shift: false,
        shown: 'F8',
        label: tk('Line discount'),
    },
    {
        action: 'billDiscount',
        key: 'F8',
        shift: true,
        shown: 'Shift+F8',
        label: tk('Bill discount'),
    },
    {
        action: 'payment',
        key: 'F9',
        shift: false,
        shown: 'F9',
        label: tk('Payment'),
    },
    {
        action: 'removeLine',
        key: 'Delete',
        shift: false,
        shown: 'Delete',
        label: tk('Remove the line'),
        where: tk('in the list of lines'),
    },
    {
        // In the list, or the scan box while it is empty: with text in it,
        // Windows keeps Shift+Delete for cut (Nitin, 30 Dec 2026).
        action: 'clearBill',
        key: 'Delete',
        shift: true,
        shown: 'Shift+Delete',
        label: tk('Clear the bill'),
        where: tk('in the list of lines, or an empty scan box'),
    },
    {
        action: 'close',
        key: 'Escape',
        shift: false,
        shown: 'Esc',
        label: tk('Close'),
    },
    {
        // A button is the main way in: many laptops need Fn for F12.
        action: 'takeReturn',
        key: 'F12',
        shift: true,
        shown: 'Shift+F12',
        label: tk('Take a return'),
    },
    {
        action: 'hold',
        key: 'F2',
        shift: true,
        shown: 'Shift+F2',
        label: tk('Hold the bill'),
        reserved: true,
    },
    {
        action: 'recall',
        key: 'F9',
        shift: true,
        shown: 'Shift+F9',
        label: tk('Recall a held bill'),
        reserved: true,
    },
];

/** The action a key press asks for, if any. Ctrl, Alt and Meta never act. */
export function counterAction(event: {
    key: string;
    shiftKey: boolean;
    ctrlKey: boolean;
    altKey: boolean;
    metaKey: boolean;
}): CounterAction | null {
    if (event.ctrlKey || event.altKey || event.metaKey) {
        return null;
    }

    const found =
        COUNTER_KEYS.find(
            (one) => one.key === event.key && one.shift === event.shiftKey,
        ) ??
        // Esc acts with or without Shift.
        COUNTER_KEYS.find(
            (one) => one.key === event.key && one.key === 'Escape',
        );

    return found?.action ?? null;
}

/**
 * A quantity typed before a scan: "3*8901234567890" adds 3; "1.5*rice"
 * searches for rice with 1.5.
 */
export function splitQuantity(typed: string): {
    quantity: string | null;
    text: string;
} {
    const match = /^\s*(\d{1,9}(?:\.\d{1,3})?)\s*\*\s*(.+)$/.exec(typed);

    return match === null
        ? { quantity: null, text: typed.trim() }
        : { quantity: match[1] ?? null, text: (match[2] ?? '').trim() };
}
