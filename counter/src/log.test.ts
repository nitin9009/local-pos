import { beforeEach, describe, expect, it, vi } from 'vitest';

const invoke = vi.fn();
vi.mock('@tauri-apps/api/core', () => ({
    invoke: (...args: unknown[]) => invoke(...args),
}));

const { log, logUncaught } = await import('./log');

describe('the screens’ log', () => {
    beforeEach(() => {
        invoke.mockReset();
    });

    it('sends every line to Rust’s client_log, which redacts it', async () => {
        invoke.mockResolvedValue(undefined);

        await log('info', 'Counter opened', { screen: 'shell' });

        expect(invoke).toHaveBeenCalledWith('client_log', {
            level: 'info',
            message: 'Counter opened',
            fields: { screen: 'shell' },
        });
    });

    it('never throws when the bridge fails', async () => {
        invoke.mockImplementation(async () => {
            throw new Error('no bridge');
        });

        const answer = await log('error', 'Something failed');

        expect(answer).toBeUndefined();
        expect(invoke).toHaveBeenCalledTimes(1);
    });

    it('logs uncaught errors and rejections by message only', () => {
        invoke.mockResolvedValue(undefined);
        const target = new EventTarget() as unknown as Window;
        logUncaught(target);

        target.dispatchEvent(
            Object.assign(new Event('error'), {
                message: 'boom',
                filename: 'app.js',
                lineno: 3,
            }),
        );
        target.dispatchEvent(
            Object.assign(new Event('unhandledrejection'), {
                reason: new Error('rejected'),
            }),
        );

        expect(invoke).toHaveBeenCalledWith('client_log', {
            level: 'error',
            message: 'Uncaught error in the counter screens',
            fields: { message: 'boom', source: 'app.js', line: 3 },
        });
        expect(invoke).toHaveBeenCalledWith('client_log', {
            level: 'error',
            message: 'Unhandled rejection in the counter screens',
            fields: { message: 'rejected' },
        });
    });
});
