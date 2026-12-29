import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

/**
 * The layout checks (layout.test.ts), apart from `npm test`: they drive a
 * real browser, in Node, one screen at a time.
 */
export default defineConfig({
    root: fileURLToPath(new URL('..', import.meta.url)),
    test: {
        include: ['layout/**/*.test.ts'],
        environment: 'node',
        fileParallelism: false,
        testTimeout: 120_000,
        hookTimeout: 180_000,
    },
});
