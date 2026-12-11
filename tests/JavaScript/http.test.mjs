// The HTTP helper of the controllers (assets/js/http.js) against a recorded fetch.
import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';

// What the module and its imports touch of the browser
globalThis.document = { addEventListener() {}, querySelector: () => null };
globalThis.HTMLFormElement = class {};
const { isAbort, request, send } = await import('../../assets/js/http.js');

let calls;
let answer;
beforeEach(() => {
    calls = [];
    answer = () => Promise.resolve(new Response('<p>ok</p>', { status: 200 }));
    globalThis.fetch = (url, options) => {
        calls.push({ url, options });
        if (options.signal?.aborted) {
            return Promise.reject(new DOMException('aborted', 'AbortError'));
        }
        return answer(options);
    };
});

/** Resolves once request() has called onComplete, or after the callbacks would have run */
function settle() {
    return new Promise((resolve) => setTimeout(resolve, 10));
}

test('a GET request carries its data in the query string and is marked as AJAX request', async () => {
    await send('/reservation/table?object=all', { data: { start: '2026-12-02', interval: 30 } });

    assert.equal(calls[0].url, '/reservation/table?object=all&start=2026-12-02&interval=30');
    assert.equal(calls[0].options.method, 'GET');
    assert.equal(calls[0].options.headers['X-Requested-With'], 'XMLHttpRequest');
    assert.equal(calls[0].options.body, undefined);
});

test('a POST request sends its data as form body', async () => {
    await send('/settings/status/new', { method: 'post', data: { name: 'Option', color: '#ffcc00' } });

    assert.equal(calls[0].options.method, 'POST');
    assert.equal(calls[0].options.body, 'name=Option&color=%23ffcc00');
    assert.match(calls[0].options.headers['Content-Type'], /^application\/x-www-form-urlencoded/);
});

test('URLSearchParams are sent as they are', async () => {
    const data = new URLSearchParams();
    data.append('indices[]', '1');
    data.append('indices[]', '2');

    await send('/bank-import/bulk', { method: 'POST', data });

    assert.equal(calls[0].options.body, 'indices%5B%5D=1&indices%5B%5D=2');
});

test('a form with a file stays multipart and gets its content type from the browser', async () => {
    const data = new FormData();
    data.append('title', 'Front');
    data.append('image', new File(['png'], 'front.png', { type: 'image/png' }));

    await send('/upload', { method: 'POST', data });

    assert.ok(calls[0].options.body instanceof FormData);
    assert.equal(calls[0].options.headers['Content-Type'], undefined);
});

test('json goes as JSON body, and further headers are added to the AJAX marker', async () => {
    await send('/settings/rooms/categories/1/images/reorder', { method: 'POST', json: { order: [3, 1] }, headers: { Accept: 'application/json' } });

    assert.equal(calls[0].options.body, '{"order":[3,1]}');
    assert.equal(calls[0].options.headers['Content-Type'], 'application/json');
    assert.equal(calls[0].options.headers.Accept, 'application/json');
    assert.equal(calls[0].options.headers['X-Requested-With'], 'XMLHttpRequest');
});

test('send() resolves with the response whatever its status', async () => {
    answer = () => Promise.resolve(new Response('missing', { status: 404 }));

    const response = await send('/nowhere');

    assert.equal(response.status, 404);
});

test('request() puts the answer into its target', async () => {
    const target = { innerHTML: '' };
    let completed = false;

    request({ url: '/customers/1/get', target, onComplete: () => { completed = true; } });
    assert.match(target.innerHTML, /spinner-border/, 'the loader shows while waiting');
    await settle();

    assert.equal(target.innerHTML, '<p>ok</p>');
    assert.ok(completed);
});

test('request() reports a failed answer with its status', async () => {
    answer = () => Promise.resolve(new Response('Not allowed', { status: 403 }));
    const reported = [];

    request({ url: '/settings/', onError: (message, status) => reported.push([message, status]) });
    await settle();

    assert.deepEqual(reported, [['Not allowed', 403]]);
});

test('an aborted request calls none of the callbacks: the one that replaced it takes over', async () => {
    let release;
    answer = (options) => new Promise((resolve, reject) => {
        release = () => resolve(new Response('old table'));
        options.signal.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
    });
    const controller = new AbortController();
    const target = { innerHTML: '' };
    const called = [];

    request({
        url: '/reservation/table',
        target,
        loader: false,
        signal: controller.signal,
        onSuccess: () => called.push('success'),
        onError: () => called.push('error'),
        onComplete: () => called.push('complete'),
    });
    controller.abort();
    release();
    await settle();

    assert.deepEqual(called, []);
    assert.equal(target.innerHTML, '');
});

test('isAbort() tells an abort from a failure', () => {
    assert.ok(isAbort(new DOMException('aborted', 'AbortError')));
    assert.ok(!isAbort(new TypeError('Failed to fetch')));
    assert.ok(!isAbort(null));
});
