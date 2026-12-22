import { createContext, useContext } from 'react';
import type { ReactNode } from 'react';

export type TextReplacements = Record<string, string | number>;

/**
 * How shared components translate (ADR 0019, ADR 0035): the app around them
 * passes its own functions. The back office uses the server's lang files;
 * the counter app will use the same strings.
 */
export type UiText = {
    /** A sentence in English, translated; :name placeholders filled in. */
    t: (text: string, replacements?: TextReplacements) => string;
    /** A "singular|plural" sentence chosen by count; :count filled in. */
    tc: (
        text: string,
        count: number,
        replacements?: TextReplacements,
    ) => string;
};

function fill(text: string, replacements: TextReplacements = {}): string {
    let filled = text;

    for (const [name, value] of Object.entries(replacements)) {
        filled = filled.replaceAll(`:${name}`, String(value));
    }

    return filled;
}

/** English, untranslated: for tests and stories that need no provider. */
export const englishText: UiText = {
    t: fill,
    tc: (text, count, replacements = {}) => {
        const [one, many] = text.split('|');

        return fill(count === 1 ? (one ?? text) : (many ?? one ?? text), {
            count,
            ...replacements,
        });
    },
};

const UiTextContext = createContext<UiText>(englishText);

export function UiTextProvider({
    text,
    children,
}: {
    text: UiText;
    children: ReactNode;
}) {
    return <UiTextContext value={text}>{children}</UiTextContext>;
}

export function useUiText(): UiText {
    return useContext(UiTextContext);
}

/**
 * Marks a string for translation where it is defined, outside a component
 * (a key map's labels); t() translates it where it is shown.
 */
export function tk(text: string): string {
    return text;
}
