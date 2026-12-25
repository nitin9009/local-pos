import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';

// React, Vite and Tailwind come from the repository root's node_modules, so
// packages/ui and the spike share one React. Nothing here is installed globally.
export default defineConfig({
    root: fileURLToPath(new URL('.', import.meta.url)),
    plugins: [react(), tailwindcss()],
    resolve: {
        alias: {
            '@local-pos/ui': fileURLToPath(
                new URL('../../packages/ui/src/index.ts', import.meta.url),
            ),
        },
        dedupe: ['react', 'react-dom'],
    },
    build: { outDir: 'dist', emptyOutDir: true, target: 'es2022' },
    test: { environment: 'node', include: ['src/**/*.test.ts'] },
});
