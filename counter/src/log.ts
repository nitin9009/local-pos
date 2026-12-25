import { invoke } from '@tauri-apps/api/core';

/**
 * The screens' log (ADR 0047 §4). Nothing is written from here: each line goes
 * to the Rust side's client_log command, which redacts it (PINs, keys, tokens,
 * phone numbers, GSTINs) before it reaches the log file. console.* is not
 * used: ESLint refuses it, so nothing bypasses the redaction.
 *
 * Keep messages fixed sentences and put values in fields, named for what
 * they are: a field named pin, key, token, phone or gstin is never written.
 */

export type LogLevel = 'error' | 'warn' | 'info';
export type LogFields = Record<string, string | number | boolean | null>;

export async function log(
    level: LogLevel,
    message: string,
    fields: LogFields = {},
): Promise<void> {
    try {
        await invoke('client_log', { level, message, fields });
    } catch {
        // The log must never break the counter; there is nowhere else to write.
    }
}

/** Uncaught errors, rejections and CSP violations, as messages only (never the page's data). */
export function logUncaught(target: Window): void {
    target.addEventListener('error', (event) => {
        void log('error', 'Uncaught error in the counter screens', {
            message: event.message,
            source: event.filename,
            line: event.lineno,
        });
    });
    target.addEventListener('unhandledrejection', (event) => {
        void log('error', 'Unhandled rejection in the counter screens', {
            message:
                event.reason instanceof Error
                    ? event.reason.message
                    : String(event.reason),
        });
    });
    // A blocked script, style or connection means the CSP and the app disagree
    // (ADR 0047 §2): logged, so a release never fails silently.
    target.addEventListener('securitypolicyviolation', (event) => {
        void log('error', 'The content security policy blocked something', {
            directive: event.effectiveDirective,
            blocked: event.blockedURI,
            source: event.sourceFile,
            line: event.lineNumber,
        });
    });
}
