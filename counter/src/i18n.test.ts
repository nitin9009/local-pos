import { describe, expect, it } from 'vitest';
import { LOCALE_KEY, saveLocale, storedLocale, textFor } from './i18n';

function memoryStorage(initial: Record<string, string> = {}) {
    const values = new Map(Object.entries(initial));

    return {
        getItem: (key: string) => values.get(key) ?? null,
        setItem: (key: string, value: string) => void values.set(key, value),
        values,
    };
}

describe('counter text', () => {
    it('translates from the server’s lang/hi.json', () => {
        expect(textFor('hi').t('Language')).toBe('भाषा');
        expect(textFor('en').t('Language')).toBe('Language');
    });

    it('fills placeholders and chooses plural forms as the back office does', () => {
        const { t, tc } = textFor('en');

        expect(t('Version :version', { version: '0.1.0' })).toBe(
            'Version 0.1.0',
        );
        expect(tc(':count item|:count items', 1)).toBe('1 item');
        expect(tc(':count item|:count items', 3)).toBe('3 items');
    });

    it('keeps the language under the app’s key, English when unset or unknown', () => {
        const storage = memoryStorage();

        expect(storedLocale(storage)).toBe('en');
        saveLocale(storage, 'hi');
        expect(storage.values.get(LOCALE_KEY)).toBe('hi');
        expect(storedLocale(storage)).toBe('hi');
        expect(storedLocale(memoryStorage({ [LOCALE_KEY]: 'fr' }))).toBe('en');
        expect(LOCALE_KEY).toMatch(
            /^com\.adaptiveenterprisesolutions\.localpos\.counter\./,
        );
    });

    it('survives storage that refuses', () => {
        const refusing = {
            getItem: () => {
                throw new Error('denied');
            },
            setItem: () => {
                throw new Error('denied');
            },
        };

        expect(storedLocale(refusing)).toBe('en');
        expect(() => saveLocale(refusing, 'hi')).not.toThrow();
    });
});
