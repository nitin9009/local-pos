import { describe, expect, it } from 'vitest';

/*
 * Every form turns off the browser's own validation (noValidate), so the
 * app's translated field errors show instead of the browser's English
 * popups. `required` stays on the controls for screen readers.
 */
const sources = import.meta.glob<string>(
    ['../**/*.tsx', '!../**/*.test.tsx', '!../test/**'],
    { query: '?raw', import: 'default', eager: true },
);

describe('forms', () => {
    it('reads the interface source', () => {
        expect(Object.keys(sources).length).toBeGreaterThan(20);
    });

    it('turns off browser validation on every form', () => {
        const missing: string[] = [];

        for (const [file, source] of Object.entries(sources)) {
            for (const match of source.matchAll(
                /^[ \t]*<(Form|form)(?=[\s>])/gm,
            )) {
                const tag = source.slice(
                    match.index,
                    source.indexOf('>', match.index) + 1,
                );

                if (!/\bnoValidate\b/.test(tag)) {
                    const line = source
                        .slice(0, match.index)
                        .split('\n').length;
                    missing.push(`${file}:${line}`);
                }
            }
        }

        expect(missing).toEqual([]);
    });
});
