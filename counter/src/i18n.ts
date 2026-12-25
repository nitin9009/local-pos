import { choose, translate } from '@local-pos/ui';
import type { Replacements, UiText } from '@local-pos/ui';
import hindiStrings from '../../server/lang/hi.json';

/**
 * Interface text in English or Hindi (ADR 0019, ADR 0047). The counter uses
 * the server's own lang/hi.json, bundled at build time, so both say the same
 * thing in the same words and TranslationsTest checks the counter's t() keys
 * too. The language is chosen on this computer and kept for its Windows user.
 */

export type Locale = 'en' | 'hi';

/** Each language in its own script, so anyone can find theirs. */
export const LOCALES: Record<Locale, string> = { en: 'English', hi: 'हिन्दी' };

/** Key names share the app's reverse-domain prefix (ADR 0047 §3). */
export const LOCALE_KEY =
    'com.adaptiveenterprisesolutions.localpos.counter.locale';

const catalogues: Record<Locale, Record<string, string>> = {
    en: {},
    hi: hindiStrings as Record<string, string>,
};

export function isLocale(value: unknown): value is Locale {
    return value === 'en' || value === 'hi';
}

export function storedLocale(storage: Pick<Storage, 'getItem'>): Locale {
    try {
        const value = storage.getItem(LOCALE_KEY);

        return isLocale(value) ? value : 'en';
    } catch {
        return 'en';
    }
}

export function saveLocale(
    storage: Pick<Storage, 'setItem'>,
    locale: Locale,
): void {
    try {
        storage.setItem(LOCALE_KEY, locale);
    } catch {
        // Storage refused (full or disabled): the choice lasts this session.
    }
}

/** t() and tc() for packages/ui's UiTextProvider and the counter's own screens. */
export function textFor(locale: Locale): UiText {
    const strings = catalogues[locale];

    return {
        t: (key: string, replacements?: Replacements) =>
            translate(strings, key, replacements),
        tc: (key: string, count: number, replacements: Replacements = {}) =>
            translate(
                { [key]: choose(strings[key] ?? key, count, locale) },
                key,
                { count, ...replacements },
            ),
    };
}
