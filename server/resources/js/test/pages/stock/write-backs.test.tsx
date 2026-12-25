import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import WriteBackFormPage from '@/pages/stock/write-back-form';
import WriteDownPage from '@/pages/stock/write-down';
import { formState, router } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * Stock → Write back a write-down, and a write-back's page (ADR 0032
 * amendment of 25 Dec 2026, #121 part 2). Old shampoo cost ₹100 a piece; ten
 * were written down on 22 Dec to ₹68.57 (₹314.30), and four have left since.
 */
async function violationsIn(container: HTMLElement): Promise<string[]> {
    const result = await axe.run(container, {
        rules: {
            region: { enabled: false },
            'color-contrast': { enabled: false },
        },
    });

    return result.violations.map((violation) => violation.id);
}

afterEach(() => {
    cleanup();
    formState.errors = {};
    vi.restoreAllMocks();
});

const shampoo = {
    variant_id: 'v-1',
    item: 'Old shampoo',
    variant: null,
    unit: 'pcs',
    per_unit: 'pc',
    held_on_date: '10',
    held_now: '6',
    value_on_date_paise: 68_570,
    left_paise: 31_430,
    selling_price_paise: 7_619,
    selling_cost_paise: 762,
    offered_nrv_paise: 6_857,
    // 4 of the 10 out since 23 Dec.
    outflows_since: [[4_000, 10_000]] as [number, number][],
};

const form: ComponentProps<typeof WriteBackFormPage> = {
    branches: [{ id: 'b-1', name: 'Gwalior' }],
    branchId: 'b-1',
    today: '2026-12-25',
    canSeeCost: true,
    entryId: 'e-1',
    recent: [],
    offer: { lines: [shampoo], more: false, refused: null },
};

function showFor(day: string) {
    fireEvent.change(screen.getByLabelText('Value the stock as on'), {
        target: { value: day },
    });
    fireEvent.click(
        screen.getByRole('button', { name: 'Show items written down' }),
    );
}

function cells(name: string): string[] {
    const row = screen.getByText(name).closest('tr') as HTMLElement;

    return within(row)
        .getAllByRole('cell')
        .map((cell) => cell.textContent ?? '');
}

function nrvField(): HTMLElement {
    return screen.getByLabelText(
        'Net realisable value of Old shampoo per pc, in rupees',
    );
}

describe('The write-back form', () => {
    it('shows each line’s value, what is left, and for a backdated day the share to cost of goods sold', async () => {
        const reload = vi.spyOn(router, 'reload');
        const { container } = render(<WriteBackFormPage {...form} />);
        expect(screen.queryByRole('table')).toBeNull();

        showFor('2026-12-23');
        expect(reload).toHaveBeenCalledWith({
            only: ['offer'],
            data: {
                branch: 'b-1',
                as_on: '2026-12-23',
                cost_basis: 'percent',
                cost: '',
            },
        });

        // At the NRV the prices give, the stock is worth no more than its value.
        expect(cells('Old shampoo')).toEqual([
            'Old shampoo',
            '10 pcs',
            '6 pcs',
            '₹68.57 / pc',
            '314.30',
            '₹76.19 / pcless ₹7.62',
            '',
            'Not above its value',
            '',
            'Leave out',
        ]);

        // NRV ₹80: ₹114.30 back, 4/10 of it to cost of goods sold.
        fireEvent.change(nrvField(), { target: { value: '80' } });
        expect(cells('Old shampoo').slice(7, 9)).toEqual(['114.30', '45.72']);
        expect(
            screen.getByText(/^This is backdated: units held on 23 Dec 2026/),
        ).toBeTruthy();
        expect(
            screen.getByRole('button', { name: 'Write back and post' }),
        ).toBeTruthy();
        expect(await violationsIn(container)).toEqual([]);
    });

    it('holds a write-back to what is left, so stock goes back no higher than its cost', () => {
        render(
            <WriteBackFormPage
                {...form}
                offer={{
                    lines: [
                        {
                            ...shampoo,
                            held_on_date: '6',
                            value_on_date_paise: 48_000,
                            left_paise: 12_000,
                            outflows_since: [],
                        },
                    ],
                    more: false,
                    refused: null,
                }}
            />,
        );
        showFor('2026-12-25');
        expect(screen.queryByText(/^This is backdated/)).toBeNull();

        // 6 × ₹120 less ₹480 would be ₹240; ₹120 is all that is left.
        fireEvent.change(nrvField(), { target: { value: '120' } });
        expect(cells('Old shampoo').slice(7, 9)).toEqual([
            '120all that is left',
            '0',
        ]);

        fireEvent.click(
            screen.getByRole('button', { name: 'Leave out Old shampoo' }),
        );
        expect(screen.queryByRole('table')).toBeNull();
    });

    it('says when nothing has a write-down left, and takes a refusal away once its NRV changes', () => {
        render(
            <WriteBackFormPage
                {...form}
                offer={{ lines: [], more: false, refused: null }}
            />,
        );
        showFor('2026-12-25');
        expect(screen.getByRole('status').textContent).toBe(
            'Nothing held on 25 Dec 2026 has a write-down left to write back.',
        );
        cleanup();

        const refusal =
            'This isn’t above its value of ₹68.57 / pc on that day, so there is nothing to write back.';
        formState.errors = { 'lines.0.nrv': refusal };
        render(<WriteBackFormPage {...form} />);
        showFor('2026-12-25');
        fireEvent.submit(nrvField().closest('form') as HTMLFormElement);
        expect(document.getElementById('nrv-v-1-error')?.textContent).toBe(
            refusal,
        );

        fireEvent.change(nrvField(), { target: { value: '75' } });
        expect(document.getElementById('nrv-v-1-error')).toBeNull();
        expect(screen.queryByText(refusal)).toBeNull();
    });

    it('puts every refusal away when the items are shown again, and a line’s other refusals when its NRV changes', () => {
        const nothing =
            'Nothing is left of this item’s write-downs to write back on that day.';
        formState.errors = {
            reason: 'Say why the stock is being written back.',
            'lines.0.variant_id': nothing,
        };
        render(<WriteBackFormPage {...form} />);
        showFor('2026-12-25');
        fireEvent.submit(nrvField().closest('form') as HTMLFormElement);
        expect(document.getElementById('nrv-v-1-error')?.textContent).toBe(
            nothing,
        );
        expect(screen.getAllByText(nothing)).toHaveLength(2);

        fireEvent.change(nrvField(), { target: { value: '90' } });
        expect(document.getElementById('nrv-v-1-error')).toBeNull();
        expect(
            screen.getAllByText('Say why the stock is being written back.'),
        ).toHaveLength(2);

        fireEvent.submit(nrvField().closest('form') as HTMLFormElement);
        showFor('2026-12-23');
        expect(screen.queryByText(nothing)).toBeNull();
        expect(
            screen.queryByText('Say why the stock is being written back.'),
        ).toBeNull();
    });

    it('says why there is no branch, and lists earlier write-backs', () => {
        render(<WriteBackFormPage {...form} branches={[]} branchId={null} />);
        expect(
            screen.getByText('No branch to write stock back at'),
        ).toBeTruthy();
        cleanup();

        render(
            <WriteBackFormPage
                {...form}
                recent={[
                    {
                        id: 'run-2',
                        kind: 'write_back',
                        as_on: '2026-12-23',
                        reason: 'Prices back up after the season',
                        voucher: 'WB/26-27/00001',
                        correction: 'WB/26-27/00002',
                    },
                ]}
            />,
        );
        expect(
            screen.getByRole('heading', {
                name: 'Earlier write-backs at this branch',
            }),
        ).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: 'WB/26-27/00001, WB/26-27/00002' })
                .getAttribute('href'),
        ).toBe('/stock/write-downs/run-2');
    });
});

const run: ComponentProps<typeof WriteDownPage> = {
    canSeeCost: true,
    run: {
        id: 'run-2',
        kind: 'write_back',
        branch: 'Gwalior',
        company: 'Asha Stores',
        as_on: '2026-12-23',
        reason: 'Prices back up after the season',
        selling_cost_paise: null,
        selling_cost_percent: '10',
        posted_by: 'Asha Owner',
        posted_at: null,
        voucher: {
            id: 'v-3',
            number: 'WB/26-27/00001',
            posting_date: '2026-12-23',
        },
        correction: {
            id: 'v-4',
            number: 'WB/26-27/00002',
            posting_date: '2026-12-25',
        },
        lines: [
            {
                line_no: 1,
                item: 'Old shampoo',
                variant: null,
                unit: 'pcs',
                per_unit: 'pc',
                held_on_date: '10',
                held_now: '6',
                value_on_date_paise: 68_570,
                selling_price_paise: 7_619,
                selling_cost_paise: 762,
                offered_nrv_paise: 6_857,
                nrv_paise: 8_000,
                value_at_nrv_paise: 80_000,
                amount_paise: 11_430,
                corrected_paise: 4_572,
                writes_back: { id: 'run-1', number: 'WD/26-27/00001' },
            },
        ],
        linked: [
            { id: 'run-1', number: 'WD/26-27/00001', as_on: '2026-12-22' },
        ],
    },
};

describe('A write-back run', () => {
    it('shows its vouchers, the write-down it writes back, and each line’s split', async () => {
        const { container } = render(<WriteDownPage {...run} />);
        expect(await violationsIn(container)).toEqual([]);

        expect(
            screen.getByRole('heading', { name: 'Write-back WB/26-27/00001' }),
        ).toBeTruthy();
        expect(
            screen.getByText(
                'Stock written back to net realisable value at Gwalior, Asha Stores.',
            ),
        ).toBeTruthy();
        // Its correction's row, and the column of each line's share.
        expect(screen.getAllByText('To cost of goods sold')).toHaveLength(2);
        expect(
            screen
                .getAllByRole('link', { name: 'WD/26-27/00001' })
                .map((link) => link.getAttribute('href')),
        ).toEqual(['/stock/write-downs/run-1', '/stock/write-downs/run-1']);
        expect(cells('Old shampoo')).toEqual([
            'Old shampoo',
            '10 pcs',
            '6 pcs',
            '685.70',
            // Typed above the NRV the prices offered.
            '₹80 / pcoffered ₹68.57',
            '114.30',
            '45.72',
            'WD/26-27/00001',
        ]);
        expect(
            screen.getByRole('link', { name: 'Write back more stock' }),
        ).toBeTruthy();
    });
});
