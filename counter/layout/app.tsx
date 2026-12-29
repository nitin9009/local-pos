/**
 * The counter app's whole window for the layout checks: the real App, with
 * `@tauri-apps/api/core` swapped for ./fake-tauri.ts by the checks' Vite.
 * `?lang=hi` opens it in Hindi.
 */
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { App } from '../src/app';
import { LOCALE_KEY } from '../src/i18n';
import '../src/styles.css';

const lang = new URLSearchParams(window.location.search).get('lang');
window.localStorage.setItem(LOCALE_KEY, lang === 'hi' ? 'hi' : 'en');

const root = document.getElementById('app');

if (root !== null) {
    createRoot(root).render(
        <StrictMode>
            <App />
        </StrictMode>,
    );
}
