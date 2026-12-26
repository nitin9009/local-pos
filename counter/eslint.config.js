import js from '@eslint/js';
import { defineConfig } from 'eslint/config';
import prettier from 'eslint-config-prettier/flat';
import jsxA11y from 'eslint-plugin-jsx-a11y';
import reactHooks from 'eslint-plugin-react-hooks';
import globals from 'globals';
import tseslint from 'typescript-eslint';

/** The counter's screens: the server's rules, plus no console (ADR 0047 §4). */
export default defineConfig(
    {
        ignores: ['node_modules/**', 'dist/**', 'src-tauri/**'],
    },
    js.configs.recommended,
    tseslint.configs.strict,
    reactHooks.configs.flat.recommended,
    jsxA11y.flatConfigs.recommended,
    {
        files: ['**/*.{ts,tsx}'],
        languageOptions: {
            globals: globals.browser,
        },
        rules: {
            // The counter's search box keeps the focus (brief §5).
            'jsx-a11y/no-autofocus': 'off',
            // Logs go through src/log.ts, which the Rust side redacts.
            'no-console': 'error',
        },
    },
    {
        // Build scripts run in Node (notices, A1c).
        files: ['scripts/**/*.mjs'],
        languageOptions: {
            globals: globals.node,
        },
    },
    prettier,
);
