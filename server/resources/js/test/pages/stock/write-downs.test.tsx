import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import axe from 'axe-core';
import type { ComponentProps, ReactElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import WriteDownPage from '@/pages/stock/write-down';
import WriteDownFormPage from '@/pages/stock/write-down-form';
import { formState, router } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

/*
 * Stock → Write down to net realisable value, and a run's page (ADR 0032
 * amendment of 25 Dec 2026, #121). Old shampoo cost ₹100 a piece; at ₹76.19
 * without GST less ₹7.62 to sell, its NRV is ₹68.57. Ten were held on
 * 20 Dec, six are held now.
 */
async function violations(ui: ReactElement): Promise<string[]> {
    const { container } = render(ui);
    const result = await axe.run(container, {
        rules: {
            region: { enabled: false },
            'color-contrast': { enabled: false },
        },
    });

    return result.violations.map(
        (violation) =>
            `${violation.id}: ${violation.nodes.map((node) => node.target.join(' ')).join(', ')}`,
    );
}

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
    value_on_date_paise: 100_000,
    selling_price_paise: 7_619,
    selling_cost_paise: 762,
    offered_nrv_paise: 6_857,
    // 4 of the 10 out since 20 Dec.
    outflows_since: [[4_000, 10_000]] as [number, number][],
};

const form: ComponentProps<typeof WriteDownFormPage> = {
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
        screen.getByRole('button', { name: 'Show items below cost' }),
    );
}

function nrvField(): HTMLElement {
    return screen.getByLabelText(
        'Net realisable value of Old shampoo per pc, in rupees',
    );
}

function cells(name: string): string[] {
    const row = screen.getByText(name).closest('tr') as HTMLElement;

    return within(row)
        .getAllByRole('cell')
        .map((cell) => cell.textContent ?? '');
}

describe('The write-down form', () => {
    it('shows each line’s split for a backdated day: held then and now, written down, and back from cost of goods sold', async () => {
        const reload = vi.spyOn(router, 'reload');
        const { container } = render(<WriteDownFormPage {...form} />);
        // Nothing shows until asked for.
        expect(screen.queryByRole('table')).toBeNull();

        showFor('2026-12-20');
        expect(reload).toHaveBeenCalledWith({
            only: ['offer'],
            data: {
                branch: 'b-1',
                as_on: '2026-12-20',
                cost_basis: 'percent',
                cost: '',
            },
        });

        expect(cells('Old shampoo')).toEqual([
            'Old shampoo',
            '10 pcs',
            '6 pcs',
            '₹100 / pc',
            '₹76.19 / pcless ₹7.62',
            '',
            '314.30',
            '125.72',
            'Leave out',
        ]);
        const nrv = screen.getByLabelText(
            'Net realisable value of Old shampoo per pc, in rupees',
        ) as HTMLInputElement;
        expect(nrv.value).toBe('68.57');
        expect(nrv.name).toBe('lines[0][nrv]');
        expect(
            screen.getByText(/^This is backdated: units held on 20 Dec 2026/),
        ).toBeTruthy();
        expect(
            screen.getByRole('button', { name: 'Write down and post' }),
        ).toBeTruthy();
        expect(await violationsIn(container)).toEqual([]);
    });

    it('works each line out again as its NRV changes, and leaves a line out', () => {
        render(<WriteDownFormPage {...form} />);
        showFor('2026-12-20');

        const nrv = screen.getByLabelText(
            'Net realisable value of Old shampoo per pc, in rupees',
        );
        fireEvent.change(nrv, { target: { value: '70' } });
        expect(cells('Old shampoo').slice(6, 8)).toEqual(['300', '120']);

        // At or above cost: nothing to write down.
        fireEvent.change(nrv, { target: { value: '120' } });
        expect(cells('Old shampoo')[6]).toBe('Not below cost');

        fireEvent.click(
            screen.getByRole('button', { name: 'Leave out Old shampoo' }),
        );
        expect(screen.queryByRole('table')).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Write down and post' }),
        ).toBeNull();
    });

    it('asks for the items again when the day or the cost of selling changes, and says no backdating today', () => {
        render(<WriteDownFormPage {...form} />);
        showFor('2026-12-25');
        expect(screen.queryByText(/^This is backdated/)).toBeNull();

        fireEvent.change(
            screen.getByRole('textbox', {
                name: 'Cost of selling, taken off the price',
            }),
            { target: { value: '5' } },
        );
        expect(screen.queryByRole('table')).toBeNull();
        expect(screen.getByRole('status').textContent).toBe(
            'The date or the cost of selling has changed. Show the items again before posting.',
        );
    });

    it('says when nothing is below cost, and shows a refused cost of selling under its field', () => {
        render(
            <WriteDownFormPage
                {...form}
                offer={{ lines: [], more: false, refused: null }}
            />,
        );
        showFor('2026-12-20');
        expect(screen.getByRole('status').textContent).toBe(
            'Nothing held on 20 Dec 2026 is worth less than its cost at these prices.',
        );
        cleanup();

        render(
            <WriteDownFormPage
                {...form}
                offer={{
                    lines: [],
                    more: false,
                    refused: {
                        cost: 'Enter a share below 100, such as 5 or 2.5.',
                    },
                }}
            />,
        );
        const error = document.getElementById('cost-error');
        expect(error?.textContent).toBe(
            'Enter a share below 100, such as 5 or 2.5.',
        );
    });

    it('shows a refused line’s error under its NRV', () => {
        formState.errors = {
            'lines.0.nrv':
                'At this value the stock would be worth nothing. Write it off with a stock adjustment instead.',
        };
        render(<WriteDownFormPage {...form} />);
        showFor('2026-12-25');
        fireEvent.submit(
            screen
                .getByRole('button', { name: 'Write down and post' })
                .closest('form') as HTMLFormElement,
        );

        expect(document.getElementById('nrv-v-1-error')?.textContent).toBe(
            'At this value the stock would be worth nothing. Write it off with a stock adjustment instead.',
        );
    });

    it('follows weighted average for the departed share: stock bought since dilutes it', () => {
        render(
            <WriteDownFormPage
                {...form}
                offer={{
                    // 10 bought after the day, then 15 of the 20 out: 3/4 departed.
                    lines: [
                        {
                            ...shampoo,
                            held_now: '5',
                            outflows_since: [[15_000, 20_000]],
                        },
                    ],
                    more: false,
                    refused: null,
                }}
            />,
        );
        showFor('2026-12-20');

        expect(cells('Old shampoo').slice(6, 8)).toEqual(['314.30', '235.73']);
    });

    it('takes a refusal away from under an NRV once the NRV changes', () => {
        formState.errors = {
            'lines.0.nrv':
                'This isn’t below its cost of ₹100 / pc on that day, so there is nothing to write down.',
        };
        render(<WriteDownFormPage {...form} />);
        showFor('2026-12-25');
        const nrv = screen.getByLabelText(
            'Net realisable value of Old shampoo per pc, in rupees',
        );
        fireEvent.change(nrv, { target: { value: '120' } });
        fireEvent.submit(nrv.closest('form') as HTMLFormElement);

        // Refused as sent: shown under the field and in the list at the top.
        expect(document.getElementById('nrv-v-1-error')?.textContent).toBe(
            'This isn’t below its cost of ₹100 / pc on that day, so there is nothing to write down.',
        );
        expect(
            screen.getAllByText(
                'This isn’t below its cost of ₹100 / pc on that day, so there is nothing to write down.',
            ),
        ).toHaveLength(2);

        // Changed to a value below cost: the refusal no longer applies.
        fireEvent.change(nrv, { target: { value: '60' } });
        expect(document.getElementById('nrv-v-1-error')).toBeNull();
        expect(
            screen.queryByText(
                'This isn’t below its cost of ₹100 / pc on that day, so there is nothing to write down.',
            ),
        ).toBeNull();
    });

    it('puts every refusal away when the items are shown again, and a line’s other refusals when its NRV changes', () => {
        const later =
            'This item was written down or back on 25 Dec 2026. Date this run on that day or later.';
        formState.errors = {
            reason: 'Say why the stock is being written down.',
            'lines.0.variant_id': later,
        };
        render(<WriteDownFormPage {...form} />);
        showFor('2026-12-24');
        fireEvent.submit(nrvField().closest('form') as HTMLFormElement);

        // Refused as sent: under the line and in the list at the top.
        expect(document.getElementById('nrv-v-1-error')?.textContent).toBe(
            later,
        );
        expect(screen.getAllByText(later)).toHaveLength(2);

        // Edited NRV: the line's refusal goes, the reason's stays.
        fireEvent.change(nrvField(), { target: { value: '60' } });
        expect(document.getElementById('nrv-v-1-error')).toBeNull();
        expect(screen.queryByText(later)).toBeNull();
        expect(
            screen.getAllByText('Say why the stock is being written down.'),
        ).toHaveLength(2);

        // Posted again and refused again, then shown for another day: all go.
        fireEvent.submit(nrvField().closest('form') as HTMLFormElement);
        expect(screen.getAllByText(later)).toHaveLength(2);
        showFor('2026-12-25');
        expect(screen.queryByText(later)).toBeNull();
        expect(
            screen.queryByText('Say why the stock is being written down.'),
        ).toBeNull();
    });

    it('says why there is no branch, and lists earlier runs', () => {
        render(<WriteDownFormPage {...form} branches={[]} branchId={null} />);
        expect(
            screen.getByText('No branch to write stock down at'),
        ).toBeTruthy();
        cleanup();

        render(
            <WriteDownFormPage
                {...form}
                recent={[
                    {
                        id: 'run-1',
                        kind: 'write_down',
                        as_on: '2026-12-20',
                        reason: 'Season over',
                        voucher: 'WD/26-27/00001',
                        correction: 'WD/26-27/00002',
                    },
                ]}
            />,
        );
        expect(
            screen
                .getByRole('link', { name: 'WD/26-27/00001, WD/26-27/00002' })
                .getAttribute('href'),
        ).toBe('/stock/write-downs/run-1');
    });
});

const run: ComponentProps<typeof WriteDownPage> = {
    canSeeCost: true,
    run: {
        id: 'run-1',
        kind: 'write_down',
        branch: 'Gwalior',
        company: 'Asha Stores',
        as_on: '2026-12-20',
        reason: 'Season over: selling below cost',
        selling_cost_paise: null,
        selling_cost_percent: '10',
        posted_by: 'Asha Owner',
        posted_at: null,
        voucher: {
            id: 'v-1',
            number: 'WD/26-27/00001',
            posting_date: '2026-12-20',
        },
        correction: {
            id: 'v-2',
            number: 'WD/26-27/00002',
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
                value_on_date_paise: 100_000,
                selling_price_paise: 7_619,
                selling_cost_paise: 762,
                offered_nrv_paise: 6_857,
                nrv_paise: 6_857,
                value_at_nrv_paise: 68_570,
                amount_paise: 31_430,
                corrected_paise: 12_572,
                writes_back: null,
            },
        ],
        linked: [],
    },
};

describe('A write-down run', () => {
    it('shows its reason, both vouchers, and each line’s split', async () => {
        expect(await violations(<WriteDownPage {...run} />)).toEqual([]);

        expect(
            screen.getByRole('heading', { name: 'Write-down WD/26-27/00001' }),
        ).toBeTruthy();
        expect(
            screen.getByText('Season over: selling below cost'),
        ).toBeTruthy();
        expect(screen.getByText('10% of the price')).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: 'WD/26-27/00002' })
                .getAttribute('href'),
        ).toBe('/vouchers/v-2');
        expect(
            screen.getByText(
                /dated 25 Dec 2026, for the units that left after 20 Dec 2026/,
            ),
        ).toBeTruthy();
        expect(cells('Old shampoo')).toEqual([
            'Old shampoo',
            '10 pcs',
            '6 pcs',
            '1,000',
            '₹68.57 / pc',
            '314.30',
            '125.72',
        ]);
    });

    it('shows quantities only to those who can’t see cost', () => {
        render(
            <WriteDownPage
                canSeeCost={false}
                run={{
                    ...run.run,
                    lines: run.run.lines.map((line) => ({
                        ...line,
                        value_on_date_paise: null,
                        selling_price_paise: null,
                        selling_cost_paise: null,
                        offered_nrv_paise: null,
                        nrv_paise: null,
                        value_at_nrv_paise: null,
                        amount_paise: null,
                        corrected_paise: null,
                    })),
                }}
            />,
        );

        expect(cells('Old shampoo')).toEqual([
            'Old shampoo',
            '10 pcs',
            '6 pcs',
        ]);
        expect(
            screen.queryByRole('columnheader', { name: 'Written down' }),
        ).toBeNull();
    });
});
