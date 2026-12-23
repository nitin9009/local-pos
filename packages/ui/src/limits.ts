/**
 * A role limit set to its largest value in the catalogue
 * (config/permissions.php, `max`) means no limit: an Admin's 100% discount,
 * a year's bill edit window, or ₹90,00,00,00,000 of returns. Wherever a
 * limit is shown it says "No limit" instead (W2b-2). `NoLimitTest` checks
 * these values against the catalogue.
 */
export const NO_LIMIT = {
    max_discount_basis_points: 10_000,
    bill_edit_window_minutes: 525_600,
    max_return_paise: 9_000_000_000_000,
} as const;

export type LimitKey = keyof typeof NO_LIMIT;

/** Whether a limit is the catalogue's largest, which means no limit. */
export function isNoLimit(key: LimitKey, value: number): boolean {
    return value >= NO_LIMIT[key];
}
