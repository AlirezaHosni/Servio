/**
 * A small JSON request helper for the few calls that must NOT go through Inertia
 * (e.g. the .env editor: Inertia would keep the response in the browser's history state).
 *
 *     const { ok, status, data } = await requestJson('/servers/1/sites/2/environment');
 *     await requestJson(url, { method: 'PUT', body: { env_content: '…' } });
 *
 * CSRF: Laravel sets an XSRF-TOKEN cookie (readable by JS, encrypted) and accepts it back in
 * the X-XSRF-TOKEN header. That's how Inertia and axios do it too.
 */
export async function requestJson(url, { method = 'GET', body } = {}) {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
            Accept: 'application/json', // Laravel then answers errors (422, 403…) as JSON
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });

    const data = await response.json().catch(() => ({}));

    return { ok: response.ok, status: response.status, data };
}

function xsrfToken() {
    const cookie = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='));

    return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : '';
}
