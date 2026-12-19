import { router, usePage } from '@inertiajs/react';
import { useCallback } from 'react';
import { update as updateLocale } from '@/routes/locale';

/**
 * Interface text in English or Hindi (ADR 0019).
 *
 * Keys are the English text, as in Laravel's JSON translations. The server
 * shares the current locale's lang/<locale>.json as `translations`; English
 * shares nothing because its keys are the text. `:name` placeholders are
 * replaced as Laravel does.
 *
 * Every string a user can read goes through t(). Strings defined outside a
 * component (breadcrumbs, static lists) are marked with tk() so that
 * TranslationsTest finds them, and translated with t() where they render.
 *
 * A string that depends on a number goes through tc(), in Laravel's
 * trans_choice format: "The file has :count problem|The file has :count
 * problems", optionally with {0}, {1} or [2,*] in front of a form. Put
 * :count in every form, so the Hindi can repeat it exactly.
 */

export type Replacements = Record<string, string | number>;

export function translate(
    translations: Record<string, string>,
    key: string,
    replacements: Replacements = {},
): string {
    let text = translations[key] ?? key;

    for (const [name, value] of Object.entries(replacements)) {
        text = text.replaceAll(`:${name}`, String(value));
    }

    return text;
}

/**
 * Which form of "singular|plural" a number takes, as Laravel's
 * MessageSelector chooses: an explicit {n}, {a,b} or [a,b] form first,
 * else by the locale's plural rule. In Hindi, 0 and 1 take the first form.
 */
export function choose(text: string, count: number, locale: string): string {
    const forms = text.split('|');
    const condition = /^[{[]([^[\]{}]*)[}\]]([\s\S]*)$/;

    for (const form of forms) {
        const match = form.trim().match(condition);

        if (match === null) {
            continue;
        }

        const [, rule, value] = match;

        if (form.trim().startsWith('{')) {
            if (rule.split(',').some((n) => Number(n) === count)) {
                return value.trim();
            }
        } else {
            const [from, to] = rule.split(',').map((n) => n.trim());

            if (
                (from === '*' || count >= Number(from)) &&
                (to === '*' || count <= Number(to))
            ) {
                return value.trim();
            }
        }
    }

    const plain = forms.map((form) =>
        form.trim().replace(/^[{[]([^[\]{}]*)[}\]]/, ''),
    );
    const index =
        locale === 'hi'
            ? count === 0 || count === 1
                ? 0
                : 1
            : count === 1
              ? 0
              : 1;

    return (plain[index] ?? plain[0]).trim();
}

/** Marks a translation key defined outside a component; returns it unchanged. */
export function tk(key: string): string {
    return key;
}

/**
 * Switches the interface language. The server saves it and redirects back;
 * that response carries the new `translations`, `locale` and translated
 * navigation, so the page re-renders in the new language at once. No
 * manual refresh, no second request.
 */
export function switchLocale(locale: string): void {
    router.post(
        updateLocale().url,
        { locale },
        { preserveScroll: true, preserveState: false },
    );
}

export function useTrans() {
    const { translations, locale } = usePage().props;

    const t = useCallback(
        (key: string, replacements?: Replacements) =>
            translate(translations, key, replacements),
        [translations],
    );

    /** A string that depends on a number; :count is filled in. */
    const tc = useCallback(
        (key: string, count: number, replacements: Replacements = {}) =>
            translate(
                { [key]: choose(translations[key] ?? key, count, locale) },
                key,
                { count, ...replacements },
            ),
        [translations, locale],
    );

    return { t, tc, locale };
}
