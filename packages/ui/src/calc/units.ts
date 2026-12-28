/**
 * How a unit's symbol shows, as App\Masters\DefaultMasters does: a default
 * unit's own symbol is translated ("kg", Hindi "किलो"), and after "/" the
 * singular where it has one ("₹300 / pc", not "₹300 / pcs"). A symbol the
 * business chose, or a unit of its own, shows as typed.
 *
 * Pure. Pest and Vitest hold both sides to server/tests/Fixtures/
 * unit-symbols.json; a new default unit changes it on both sides.
 */
import type { Translate } from './bill-builder';

/** DefaultMasters::UNITS: system_key → its default symbol. */
export const DEFAULT_UNIT_SYMBOLS: Readonly<Record<string, string>> = {
    pcs: 'pcs',
    nos: 'nos',
    kg: 'kg',
    g: 'g',
    l: 'l',
    ml: 'ml',
    m: 'm',
    cm: 'cm',
    dozen: 'doz',
    box: 'box',
    bag: 'bag',
    pack: 'pack',
    pair: 'pair',
    set: 'set',
    bottle: 'btl',
};

/** DefaultMasters::UNIT_SINGULAR_SYMBOLS */
export const UNIT_SINGULAR_SYMBOLS: Readonly<Record<string, string>> = {
    pcs: 'pc',
    nos: 'no.',
};

function isDefault(systemKey: string | null, symbol: string): boolean {
    return (
        systemKey !== null &&
        Object.hasOwn(DEFAULT_UNIT_SYMBOLS, systemKey) &&
        DEFAULT_UNIT_SYMBOLS[systemKey] === symbol
    );
}

/** DefaultMasters::shownSymbol: after a number, "2 kg". */
export function unitShown(
    systemKey: string | null,
    symbol: string,
    t: Translate,
): string {
    return isDefault(systemKey, symbol) ? t(symbol) : symbol;
}

/** DefaultMasters::shownPerSymbol: after "/", "₹300 / pc". */
export function unitPerShown(
    systemKey: string | null,
    symbol: string,
    t: Translate,
): string {
    const singular =
        systemKey !== null && isDefault(systemKey, symbol)
            ? UNIT_SINGULAR_SYMBOLS[systemKey]
            : undefined;

    if (singular !== undefined) {
        return t(singular);
    }

    return unitShown(systemKey, symbol, t);
}
