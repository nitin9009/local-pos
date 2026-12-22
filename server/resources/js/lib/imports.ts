import type { Replacements } from '@/lib/i18n';

/**
 * Imports (ADR 0033): the kinds, what each status is called, and the empty
 * template a user fills in.
 */

export type ImportKind =
    'items' | 'packs' | 'parties' | 'opening_stock' | 'opening_balances';

/** Kinds whose records are opening vouchers, each posted whole. */
export function isOpeningKind(
    kind: ImportKind,
): kind is 'opening_stock' | 'opening_balances' {
    return kind === 'opening_stock' || kind === 'opening_balances';
}

export type ImportStatus =
    'invalid' | 'ready' | 'expired' | 'running' | 'done' | 'stopped';

type T = (key: string, replacements?: Replacements) => string;

export function kindTitle(kind: ImportKind, t: T): string {
    switch (kind) {
        case 'items':
            return t('Import items');
        case 'packs':
            return t('Import packs');
        case 'parties':
            return t('Import customers and suppliers');
        case 'opening_stock':
            return t('Import opening stock');
        case 'opening_balances':
            return t('Import opening balances');
    }
}

/** The empty template's file name. */
export function templateName(kind: ImportKind): string {
    switch (kind) {
        case 'items':
            return 'items-template.csv';
        case 'packs':
            return 'packs-template.csv';
        case 'parties':
            return 'customers-and-suppliers-template.csv';
        case 'opening_stock':
            return 'opening-stock-template.csv';
        case 'opening_balances':
            return 'opening-balances-template.csv';
    }
}

export function importStatusLabel(status: ImportStatus, t: T): string {
    switch (status) {
        case 'invalid':
            return t('Has problems');
        case 'ready':
            return t('Checked, waiting to be confirmed');
        case 'expired':
            return t('Check expired');
        case 'running':
            return t('Importing');
        case 'done':
            return t('Done');
        case 'stopped':
            return t('Stopped');
    }
}

/**
 * The header row as a CSV UTF-8 file: with the byte order mark Excel needs
 * to open it as UTF-8, and Windows line endings. No example line, so an
 * untouched template adds nothing.
 */
export function templateCsv(columns: string[]): string {
    return `\u{FEFF}${columns.join(',')}\r\n`;
}
