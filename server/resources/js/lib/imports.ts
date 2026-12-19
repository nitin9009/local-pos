import type { Replacements } from '@/lib/i18n';

/**
 * Imports (ADR 0033): the two kinds, what each status is called, and the
 * empty template a user fills in.
 */

export type ImportKind = 'items' | 'parties';

export type ImportStatus =
    'invalid' | 'ready' | 'expired' | 'running' | 'done' | 'stopped';

type T = (key: string, replacements?: Replacements) => string;

export function kindTitle(kind: ImportKind, t: T): string {
    return kind === 'items'
        ? t('Import items')
        : t('Import customers and suppliers');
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
