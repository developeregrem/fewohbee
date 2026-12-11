/**
 * Shared HTTP helpers for Stimulus controllers.
 */
import { generateCsrfHeaders, generateCsrfToken } from './csrf_protection.js';
import { modalLoader } from './loader.js';

export function serializeData(data) {
    if (!data) {
        return '';
    }
    if (typeof data === 'string') {
        return data;
    }
    if (data instanceof URLSearchParams) {
        return data.toString();
    }
    if (data instanceof FormData) {
        // A form with an actual file selected has to stay multipart - flattening
        // it to a query string would coerce the File value to a useless
        // "[object File]" string and silently drop the upload. An empty file
        // input also yields a File instance (name: '', size: 0), so check the
        // name too - otherwise a genuinely selected but 0-byte file would be
        // indistinguishable from "nothing selected" and get dropped the same way.
        for (const value of data.values()) {
            if (value instanceof File && (value.size > 0 || value.name !== '')) {
                return data;
            }
        }

        return new URLSearchParams([...data.entries()]).toString();
    }
    if (typeof data === 'object') {
        return new URLSearchParams(Object.entries(data)).toString();
    }
    return '';
}

export function serializeForm(selectorOrNode) {
    const node = typeof selectorOrNode === 'string' ? document.querySelector(selectorOrNode) : selectorOrNode;
    if (!node) {
        return '';
    }
    if (node instanceof HTMLFormElement) {
        // Only trigger stateless CSRF rotation for fields managed by Symfony's csrf-protection controller.
        // Legacy forms using the custom CSRFProtectionService rely on a stable `_csrf_token` value.
        if (node.querySelector('input[data-controller="csrf-protection"]')) {
            generateCsrfToken(node);
        }
        return serializeData(new FormData(node));
    }
    const params = new URLSearchParams();
    if (node.name) {
        params.append(node.name, node.value ?? '');
    }
    return params.toString();
}

export function serializeSelectors(selectors = []) {
    const params = new URLSearchParams();
    selectors.forEach((selector) => {
        document.querySelectorAll(selector).forEach((node) => {
            if (node.name) {
                params.append(node.name, node.value ?? '');
            }
        });
    });
    return params.toString();
}

/** Adds the CSRF headers of a form protected by the csrf-protection controller */
function addCsrfHeaders(headers, csrfForm) {
    const form = typeof csrfForm === 'string' ? document.querySelector(csrfForm) : csrfForm;
    if (form instanceof HTMLFormElement && form.querySelector('input[data-controller="csrf-protection"]')) {
        generateCsrfToken(form);
        Object.assign(headers, generateCsrfHeaders(form));
    }
}

/**
 * Sends a request to the app the way its controllers expect it: marked as AJAX request
 * (isXmlHttpRequest()), `data` as query string for GET or as form body otherwise (multipart when
 * it carries a file), with the CSRF headers of `csrfForm`. `json` is sent as JSON body instead of
 * `data`; `headers` adds to the headers (e.g. Accept).
 *
 * Resolves with the Response whatever its status; rejects when the network fails or `signal`
 * aborts the request (see isAbort()).
 */
export function send(url, { method = 'GET', data = null, json = undefined, headers = {}, csrfForm = null, signal = null } = {}) {
    const serialized = serializeData(data);
    const options = { method: method.toUpperCase(), headers: { 'X-Requested-With': 'XMLHttpRequest', ...headers }, signal };
    let finalUrl = url;

    if (json !== undefined) {
        options.headers['Content-Type'] = 'application/json';
        options.body = JSON.stringify(json);
        addCsrfHeaders(options.headers, csrfForm);
    } else if (options.method === 'GET') {
        if (serialized) {
            finalUrl += (finalUrl.includes('?') ? '&' : '?') + serialized;
        }
    } else {
        if (!(serialized instanceof FormData)) {
            // A FormData body gets its multipart Content-Type (with boundary) from the browser
            options.headers['Content-Type'] = 'application/x-www-form-urlencoded; charset=UTF-8';
        }
        options.body = serialized;
        addCsrfHeaders(options.headers, csrfForm);
    }

    return fetch(finalUrl, options);
}

/** The request was aborted on purpose: nothing to report */
export function isAbort(error) {
    return error?.name === 'AbortError';
}

/**
 * send() with callbacks. Without onSuccess the response replaces the content of `target`, or the
 * page reloads when there is no target; without onError the message goes into `target`, or to the
 * console. A request aborted through `signal` calls none of the callbacks: the request that
 * replaced it takes over.
 */
export function request({ url, method = 'GET', data = null, target = null, loader = true, onSuccess = null, onError = null, onComplete = null, csrfForm = null, signal = null }) {
    const targetEl = typeof target === 'string' ? document.querySelector(target) : target;
    const pending = send(url, { method, data, csrfForm, signal });
    if (targetEl && loader) {
        targetEl.innerHTML = modalLoader;
    }

    let aborted = false;
    pending
        .then(async (response) => {
            const text = await response.text();
            if (!response.ok) {
                const message = text || response.statusText || 'Unbekannter Fehler';
                const error = new Error(message);
                error.status = response.status;
                throw error;
            }
            if (onSuccess) {
                onSuccess(text);
            } else if (targetEl) {
                targetEl.innerHTML = text;
            } else {
                location.reload();
            }
        })
        .catch((err) => {
            if (isAbort(err)) {
                aborted = true;
                return;
            }
            const message = err && err.message ? err.message : 'Request fehlgeschlagen';
            const status = Number.isInteger(err?.status) ? err.status : null;
            if (onError) {
                onError(message, status);
            } else if (targetEl) {
                targetEl.innerHTML = message;
            } else {
                console.error(status ? `${status} ${message}` : message);
            }
        })
        .finally(() => {
            if (onComplete && !aborted) {
                onComplete();
            }
        });
}
