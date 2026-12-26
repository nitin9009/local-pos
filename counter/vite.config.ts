import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import { defineConfig } from 'vitest/config';

/**
 * The counter's screens (ADR 0047). Tauri loads dist/ from the app itself
 * (frontendDist), so the build needs no server and fetches nothing: fonts
 * are Windows' own (Segoe UI, Nirmala UI for Devanagari).
 */
export default defineConfig({
    plugins: [react(), tailwindcss()],
    resolve: {
        // packages/ui is outside this root: one React for both (ADR 0035).
        dedupe: ['react', 'react-dom'],
    },
    // Tauri serves the files itself; relative paths keep them inside the app.
    base: './',
    clearScreen: false,
    build: {
        outDir: 'dist',
        emptyOutDir: true,
        // WebView2 is Chromium, kept current by Windows (ADR 0046).
        target: 'chrome120',
        // Most of the bundle is lang/hi.json, read from the app itself: no
        // network to save, so one chunk is fine.
        chunkSizeWarningLimit: 1024,
    },
    test: {
        environment: 'jsdom',
        // The release scripts' tests run in Node (their own environment line).
        include: ['src/**/*.test.{ts,tsx}', 'scripts/**/*.test.mjs'],
        restoreMocks: true,
    },
});
