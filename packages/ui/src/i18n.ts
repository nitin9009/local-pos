/**
 * Laravel's JSON translations in TypeScript (ADR 0019), shared by the back
 * office (server/resources/js/lib/i18n.ts) and the counter app (ADR 0047).
 * Keys are the English text; `:name` placeholders are replaced as Laravel
 * does, and "singular|plural" forms are chosen as its MessageSelector does.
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

        const rule = match[1] ?? '';
        const value = match[2] ?? '';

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

    return (plain[index] ?? plain[0] ?? text).trim();
}
