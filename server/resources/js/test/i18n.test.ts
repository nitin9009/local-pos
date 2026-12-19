import { describe, expect, it } from 'vitest';
import { choose } from '@/lib/i18n';

/*
 * tc()'s choice of form, as Laravel's trans_choice makes it: by the
 * locale's plural rule, unless a form names its numbers.
 */
describe('choose', () => {
    const problems = ':count problem|:count problems';

    it('English: 1 takes the first form, 0 and 2 the second', () => {
        expect(choose(problems, 1, 'en')).toBe(':count problem');
        expect(choose(problems, 0, 'en')).toBe(':count problems');
        expect(choose(problems, 2, 'en')).toBe(':count problems');
    });

    it('Hindi: 0 and 1 take the first form', () => {
        const hindi = ':count समस्या|:count समस्याएँ';

        expect(choose(hindi, 0, 'hi')).toBe(':count समस्या');
        expect(choose(hindi, 1, 'hi')).toBe(':count समस्या');
        expect(choose(hindi, 5, 'hi')).toBe(':count समस्याएँ');
    });

    it('Forms that name their numbers win: {0}, {1}, [2,*]', () => {
        const text = '{0} None|{1} One|[2,*] :count';

        expect(choose(text, 0, 'en')).toBe('None');
        expect(choose(text, 1, 'en')).toBe('One');
        expect(choose(text, 7, 'en')).toBe(':count');
    });

    it('One form is used for every number', () => {
        expect(choose('Below zero (:count)', 1, 'en')).toBe(
            'Below zero (:count)',
        );
        expect(choose('Below zero (:count)', 3, 'hi')).toBe(
            'Below zero (:count)',
        );
    });
});
