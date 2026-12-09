import { fileURLToPath } from 'node:url';
import react from '@vitejs/plugin-react';
import { defineConfig } from 'vitest/config';

/**
 * Front-end tests (ADR 0008): Vitest with Testing Library in jsdom, and
 * axe-core for accessibility. Pages render with Inertia mocked
 * (resources/js/test/inertia.tsx); Wayfinder's route helpers must be
 * generated first, as in CI.
 */
export default defineConfig({
    plugins: [react()],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
        },
    },
    test: {
        environment: 'jsdom',
        include: ['resources/js/**/*.test.{ts,tsx}'],
        setupFiles: ['resources/js/test/setup.ts'],
        restoreMocks: true,
    },
});
