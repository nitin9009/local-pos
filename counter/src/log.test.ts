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

    it('logs uncaught errors, rejections and CSP violations by message only', () => {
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

        target.dispatchEvent(
            Object.assign(new Event('securitypolicyviolation'), {
                effectiveDirective: 'script-src',
                blockedURI: 'inline',
                sourceFile: 'index.html',
                lineNumber: 1,
            }),
        );
        expect(invoke).toHaveBeenCalledWith('client_log', {
            level: 'error',
            message: 'The content security policy blocked something',
            fields: {
                directive: 'script-src',
                blocked: 'inline',
                source: 'index.html',
                line: 1,
            },
        });
    });
});
