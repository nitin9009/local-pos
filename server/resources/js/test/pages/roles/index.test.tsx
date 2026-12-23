import { isNoLimit, NO_LIMIT } from '@local-pos/ui';
import { cleanup, render } from '@testing-library/react';
import axe from 'axe-core';
import { afterEach, describe, expect, it, vi } from 'vitest';
import RolesIndex from '@/pages/roles/index';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * The roles list (ADR 0018): a role whose limit is at the catalogue's
 * maximum has no limit, and says so, rather than ₹90,00,00,00,000 (W2b-2
 * fix 1).
 */

afterEach(() => {
    cleanup();
});

function role(
    id: string,
    name: string,
    limits: Record<string, number | boolean>,
) {
    return {
        id,
        name,
        level: 3,
        scope_type: 'tenant' as const,
        kind: 'system' as const,
        members_count: 1,
        can_edit: false,
        limits,
        permissions: [],
    };
}

describe('roles/index', () => {
    it('shows a limit at its maximum as "No limit", and others as figures', async () => {
        render(
            <RolesIndex
                roles={[
                    role('r-admin', 'Admin', {
                        max_discount_basis_points: 10_000,
                        bill_edit_window_minutes: 525_600,
                        max_return_paise: 9_000_000_000_000,
                        see_cost_and_margin: true,
                    }),
                    role('r-cashier', 'Cashier', {
                        max_discount_basis_points: 500,
                        bill_edit_window_minutes: 15,
                        max_return_paise: 200_000,
                        see_cost_and_margin: false,
                    }),
                ]}
                canCreate={false}
            />,
        );
        const text = document.body.textContent ?? '';

        expect(text).toContain('Discount: No limit');
        expect(text).toContain('Edit bills: No limit');
        expect(text).toContain('Returns: No limit');
        expect(text).not.toContain('90,00,00,00,000');
        expect(text).toContain('Discount up to 5%');
        expect(text).toContain('Edit bills for 15 minutes');
        expect(text).toContain('Returns up to ₹2,000');

        const result = await axe.run(document.body, {
            rules: {
                region: { enabled: false },
                'color-contrast': { enabled: false },
            },
        });
        expect(result.violations.map((violation) => violation.id)).toEqual([]);
    });

    it('treats only the maximum as no limit', () => {
        expect(isNoLimit('max_return_paise', NO_LIMIT.max_return_paise)).toBe(
            true,
        );
        expect(
            isNoLimit('max_return_paise', NO_LIMIT.max_return_paise - 1),
        ).toBe(false);
        expect(isNoLimit('max_discount_basis_points', 10_000)).toBe(true);
        expect(isNoLimit('bill_edit_window_minutes', 1_440)).toBe(false);
    });
});
