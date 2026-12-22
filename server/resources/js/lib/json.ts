/**
 * JSON calls from a page to its own server, for screens that answer as the
 * user types (the web counter's lookups and preview) where an Inertia
 * visit would be too heavy. Same origin, the session cookie, and Laravel's
 * XSRF-TOKEN cookie sent back as X-XSRF-TOKEN.
 *
 * A signed-out or expired session (401, 419) reloads the page, which
 * takes the user to sign in.
 */

export class JsonCallFailed extends Error {
    constructor(public readonly status: number) {
        super(`The server answered ${status}.`);
    }
}

function xsrfToken(): string | null {
    const found = document.cookie
        .split('; ')
        .find((one) => one.startsWith('XSRF-TOKEN='));

    return found === undefined
        ? null
        : decodeURIComponent(found.slice('XSRF-TOKEN='.length));
}

/**
 * The answer's JSON for 2xx and for the statuses listed in `accept`
 * (such as 422 when its body is meant for the screen); otherwise throws.
 */
export async function jsonCall<T>(
    url: string,
    options: {
        method?: 'GET' | 'POST';
        body?: unknown;
        accept?: number[];
    } = {},
): Promise<{ status: number; data: T }> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };
    const token = xsrfToken();

    if (token !== null) {
        headers['X-XSRF-TOKEN'] = token;
    }

    if (options.body !== undefined) {
        headers['Content-Type'] = 'application/json';
    }

    const response = await fetch(url, {
        method: options.method ?? 'GET',
        headers,
        credentials: 'same-origin',
        body:
            options.body === undefined
                ? undefined
                : JSON.stringify(options.body),
    });

    if (response.status === 401 || response.status === 419) {
        window.location.reload();

        throw new JsonCallFailed(response.status);
    }

    if (!response.ok && !(options.accept ?? []).includes(response.status)) {
        throw new JsonCallFailed(response.status);
    }

    return { status: response.status, data: (await response.json()) as T };
}
