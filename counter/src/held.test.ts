import { describe, expect, it, vi } from 'vitest';
import { textFor } from './i18n';

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const { BillQueue, billBack, billHolds, billKeeper, heldRefusal, stored } =
    await import('./held');

const { t, tc } = textFor('en');
const ID = '0194f3a0-0000-7000-8000-000000000901';
const line = {
    key: 1,
    match: {
        variant_id: 'v-dal',
        name: 'Toor Dal',
        sku: null,
        unit: 'pcs',
        per_unit: 'pc',
        decimals: 0,
        pack_id: null,
        packs: [],
    },
    quantity: '2',
    packId: null,
    discount: null,
};
const customer = {
    id: '0194f3a0-0000-7000-8000-000000000026',
    name: 'Asha Traders',
    gstin: '27AAPFU0939F1ZV',
    phone: '98xxxxxx01',
    state: { code: '27', name: 'Maharashtra' },
    has_address: true,
};

describe('the open bill’s queue', () => {
    it('runs jobs in the order asked, even when an earlier one is slower or fails', async () => {
        const queue = new BillQueue();
        const done: string[] = [];
        const slow = queue.run(
            () =>
                new Promise<void>((resolve) =>
                    setTimeout(() => {
                        done.push('keep');
                        resolve();
                    }, 20),
                ),
        );
        const failed = queue.run(async () => {
            done.push('broken');
            throw new Error('no');
        });
        const hold = queue.run(async () => {
            done.push('hold');
        });

        await Promise.allSettled([slow, failed, hold]);
        expect(done).toEqual(['keep', 'broken', 'hold']);
    });
});

describe('what goes to Rust', () => {
    it('names the customer by ID only', () => {
        expect(
            stored({ id: ID, lines: [line], billDiscount: null, customer }),
        ).toEqual({
            id: ID,
            lines: [line],
            billDiscount: null,
            customerId: customer.id,
        });
    });

    it('keeps the bill and its figures, and clears it, through the queue in order', async () => {
        const calls: string[] = [];
        invoke.mockImplementation(async (command: string, args?: unknown) => {
            calls.push(`${command}:${JSON.stringify(args ?? null)}`);
        });
        const queue = new BillQueue();
        const keeper = billKeeper(null, queue);

        expect(keeper.keepsCustomer).toBe(true);
        expect(keeper.openLines()).toBe(0);
        keeper.keep(
            { id: ID, lines: [line], billDiscount: null, customer },
            { lines: [], total_paise: 33_000 },
        );
        // What a shift's close asks (A8-3a): whether the open bill has lines.
        expect(keeper.openLines()).toBe(1);
        keeper.clear();
        expect(keeper.openLines()).toBe(0);
        await queue.run(async () => undefined);

        expect(calls).toHaveLength(2);
        expect(calls[0]).toContain('bill_keep');
        expect(calls[0]).toContain(`"customerId":"${customer.id}"`);
        expect(calls[0]).not.toContain('Asha Traders');
        expect(calls[0]).toContain('"total_paise":33000');
        expect(calls[1]).toBe('bill_clear:null');
    });
});

describe('a bill back from Rust', () => {
    it('comes back with its customer as the picker shows them', () => {
        const back = billBack({
            id: ID,
            bill: {
                id: ID,
                lines: [line],
                billDiscount: null,
                customerId: 'x',
            },
            figures: null,
            held: { name: 'Asha', at: '2026-12-28T10:00:00.000Z' },
            recalled: null,
            customer: {
                id: customer.id,
                name: 'Asha Traders',
                gstin: customer.gstin,
                phone: '98xxxxxx01',
                state_code: '27',
                has_address: true,
            },
        });

        expect(back?.customer).toEqual(customer);
        expect(back?.held?.name).toBe('Asha');
    });

    it('counts the lines of the open bill found on signing in', () => {
        const keeper = billKeeper({
            id: ID,
            lines: [line, { ...line, key: 2 }],
            billDiscount: null,
            customer: null,
        });

        expect(keeper.openLines()).toBe(2);
    });

    it('is dropped when it isn’t a bill the screen made', () => {
        expect(
            billBack({
                id: ID,
                bill: { lines: 'nope' },
                figures: null,
                held: null,
                recalled: null,
                customer: null,
            }),
        ).toBeNull();
    });
});

describe('refusals', () => {
    it('say why in words', () => {
        expect(heldRefusal('held_limit', t, tc)).toBe(
            '10 bills are held, the most this counter keeps. Recall or discard one first.',
        );
        expect(heldRefusal('not_held', t, tc)).toContain('isn’t held any more');
        expect(heldRefusal('open_not_empty', t, tc)).toContain(
            'Hold or clear this bill first',
        );
        expect(heldRefusal('read_failed', t, tc)).toContain('restart the app');
    });

    it('come back from hold, recall and discard as text', async () => {
        invoke.mockImplementation(async (command: string) => {
            throw command === 'bill_hold' ? 'held_limit' : 'not_held';
        });
        const holds = billHolds(t, tc, (iso) => iso, new BillQueue());

        expect(
            await holds.hold(
                { id: ID, lines: [line], billDiscount: null },
                null,
            ),
        ).toContain('10 bills are held');
        expect((await holds.recall(ID)).error).toContain('isn’t held any more');
        expect(await holds.discard(ID)).toContain('isn’t held any more');
    });
});
