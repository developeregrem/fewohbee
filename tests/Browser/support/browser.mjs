// A small driver for a headless Chromium over the DevTools protocol, for the browser tests.
// Uses only what Node brings along (fetch, WebSocket, node:test): no packages to install.
import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';

const MOUSE = 'primaryHoverType=2,availableHoverTypes=2,primaryPointerType=4,availablePointerTypes=4';
const TOUCH = 'primaryHoverType=1,availableHoverTypes=1,primaryPointerType=2,availablePointerTypes=2';

/**
 * Starts a browser with one page. `touch` makes the page see a touch screen (pointer: coarse,
 * no hover) like a phone or tablet; the size is the viewport in CSS pixels.
 */
export async function launch({ width = 1280, height = 900, touch = false } = {}) {
    const binary = process.env.CHROME_BIN || 'chromium';
    const profile = mkdtempSync(join(tmpdir(), 'fewohbee-browser-'));
    const child = spawn(binary, [
        '--headless=new', '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--mute-audio',
        '--no-first-run', '--no-default-browser-check', '--disable-extensions',
        '--remote-debugging-port=0', `--user-data-dir=${profile}`,
        `--blink-settings=${touch ? TOUCH : MOUSE}`, `--window-size=${width},${height}`,
        'about:blank',
    ], { stdio: 'ignore' });

    // The browser picks a free port and writes it into the profile
    const portFile = join(profile, 'DevToolsActivePort');
    let port = '';
    for (let i = 0; i < 200 && !port; i++) {
        if (existsSync(portFile)) {
            port = readFileSync(portFile, 'utf8').split('\n')[0].trim();
        }
        if (!port) {
            await sleep(50);
        }
    }
    if (!port) {
        child.kill();
        throw new Error(`Chromium did not start (${binary}); set CHROME_BIN to its path.`);
    }
    const targets = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    const target = targets.find((candidate) => candidate.type === 'page');
    const page = new Page(target.webSocketDebuggerUrl, () => {
        child.kill();
        rmSync(profile, { recursive: true, force: true });
    });
    try {
        await page.open({ width, height, touch });
    } catch (error) {
        await page.close();
        throw error;
    }

    return page;
}

export class Page {
    constructor(socketUrl, onClose) {
        this.socketUrl = socketUrl;
        this.onClose = onClose;
        this.sequence = 0;
        this.pending = new Map();
        this.listeners = new Set();
        /** JavaScript errors and console.error output of the page, newest last */
        this.errors = [];
    }

    async open({ width, height, touch }) {
        this.socket = new WebSocket(this.socketUrl);
        await new Promise((resolve, reject) => {
            this.socket.onopen = resolve;
            this.socket.onerror = reject;
        });
        this.socket.onmessage = (message) => this.receive(JSON.parse(message.data));
        await this.send('Page.enable');
        await this.send('Runtime.enable');
        await this.send('Page.setLifecycleEventsEnabled', { enabled: true });
        await this.setViewport({ width, height, touch });
        this.on('Runtime.exceptionThrown', ({ exceptionDetails }) => {
            this.errors.push(exceptionDetails.exception?.description || exceptionDetails.text);
        });
        this.on('Runtime.consoleAPICalled', ({ type, args }) => {
            if (type === 'error') {
                this.errors.push(args.map((arg) => arg.value ?? arg.description ?? '').join(' '));
            }
        });
    }

    receive(message) {
        if (message.id && this.pending.has(message.id)) {
            const { resolve, reject } = this.pending.get(message.id);
            this.pending.delete(message.id);
            if (message.error) {
                reject(new Error(`${message.error.message} ${message.error.data || ''}`));
            } else {
                resolve(message.result);
            }
            return;
        }
        for (const listener of [...this.listeners]) {
            if (listener.method === message.method) {
                listener.callback(message.params);
            }
        }
    }

    send(method, params = {}) {
        const id = ++this.sequence;
        this.socket.send(JSON.stringify({ id, method, params }));

        return new Promise((resolve, reject) => this.pending.set(id, { resolve, reject }));
    }

    on(method, callback) {
        const listener = { method, callback };
        this.listeners.add(listener);

        return () => this.listeners.delete(listener);
    }

    /** Resolves with the event's parameters once `accept` agrees, or rejects after the timeout. */
    waitForEvent(method, accept = () => true, timeout = 15000) {
        return new Promise((resolve, reject) => {
            const timer = setTimeout(() => {
                off();
                reject(new Error(`Timed out waiting for ${method}`));
            }, timeout);
            const off = this.on(method, (params) => {
                if (accept(params)) {
                    clearTimeout(timer);
                    off();
                    resolve(params);
                }
            });
        });
    }

    async setViewport({ width, height, touch = false }) {
        await this.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: touch && width < 768 });
        await this.send('Emulation.setTouchEmulationEnabled', touch ? { enabled: true, maxTouchPoints: 5 } : { enabled: false });
    }

    /** prefers-color-scheme of the device: 'light', 'dark' or '' for the default */
    async setColorScheme(scheme) {
        await this.send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value: scheme }] });
    }

    /** Loads a page and waits until the network has settled (lazy controllers included). */
    async goto(url) {
        const idle = this.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
        const result = await this.send('Page.navigate', { url });
        if (result.errorText) {
            throw new Error(`Could not open ${url}: ${result.errorText}`);
        }
        await idle;
    }

    /** Runs a function in the page with JSON arguments and returns its JSON result. */
    async evaluate(fn, ...args) {
        const expression = typeof fn === 'function' ? `(${fn})(...${JSON.stringify(args)})` : fn;
        const { result, exceptionDetails } = await this.send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
        if (exceptionDetails) {
            throw new Error(exceptionDetails.exception?.description || exceptionDetails.text);
        }

        return result.value;
    }

    /**
     * Waits until `condition` holds: a selector that has to match a visible element, or a
     * function (also as source text) evaluated in the page.
     */
    async waitFor(condition, { timeout = 10000, message = null } = {}) {
        const isSelector = typeof condition === 'string' && !/^\s*(\(|async\b|function\b)/.test(condition);
        const check = isSelector
            ? `(() => { const el = document.querySelector(${JSON.stringify(condition)}); return !!el && el.getClientRects().length > 0; })()`
            : `(${condition})()`;
        const end = Date.now() + timeout;
        while (Date.now() < end) {
            if (await this.evaluate(check)) {
                return;
            }
            await sleep(50);
        }
        throw new Error(message || `Timed out waiting for ${typeof condition === 'string' ? condition : 'condition'}`);
    }

    /** Waits until nothing matches the selector or nothing that matches is visible. */
    async waitForHidden(selector, options = {}) {
        await this.waitFor(`() => { const el = document.querySelector(${JSON.stringify(selector)}); return !el || el.getClientRects().length === 0; }`, options);
    }

    /** Centre of the first visible match, scrolled into view */
    async centreOf(selector) {
        await this.waitFor(selector);
        return this.evaluate((sel) => {
            const element = [...document.querySelectorAll(sel)].find((el) => el.getClientRects().length > 0);
            element.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
            const rect = element.getBoundingClientRect();

            return { x: rect.x + rect.width / 2, y: rect.y + rect.height / 2 };
        }, selector);
    }

    /** A real click with the mouse (pointer and mouse events, focus) on the element's centre */
    async click(selector) {
        const { x, y } = await this.centreOf(selector);
        await this.mouse('mouseMoved', x, y);
        await this.mouse('mousePressed', x, y);
        await this.mouse('mouseReleased', x, y);
    }

    /** Presses the mouse on one element, moves to another and releases it there */
    async drag(fromSelector, toSelector) {
        const from = await this.centreOf(fromSelector);
        await this.mouse('mouseMoved', from.x, from.y);
        await this.mouse('mousePressed', from.x, from.y);
        const to = await this.evaluate((sel) => {
            const rect = document.querySelector(sel).getBoundingClientRect();

            return { x: rect.x + rect.width / 2, y: rect.y + rect.height / 2 };
        }, toSelector);
        const steps = 5;
        for (let i = 1; i <= steps; i++) {
            await this.mouse('mouseMoved', from.x + ((to.x - from.x) * i) / steps, from.y + ((to.y - from.y) * i) / steps, 'left');
        }
        await this.mouse('mouseReleased', to.x, to.y);
    }

    mouse(type, x, y, buttons = null) {
        const pressed = type === 'mousePressed' || type === 'mouseReleased';

        return this.send('Input.dispatchMouseEvent', {
            type, x, y,
            button: pressed || buttons ? 'left' : 'none',
            buttons: type === 'mousePressed' || buttons ? 1 : 0,
            clickCount: pressed ? 1 : 0,
        });
    }

    /** Sets the value of a field as typing would, with input and change events */
    async fill(selector, value) {
        await this.waitFor(selector);
        await this.evaluate((sel, val) => {
            const field = document.querySelector(sel);
            field.focus();
            field.value = val;
            field.dispatchEvent(new Event('input', { bubbles: true }));
            field.dispatchEvent(new Event('change', { bubbles: true }));
        }, selector, value);
    }

    async press(key) {
        const codes = { Enter: 13, Escape: 27, Tab: 9 };
        await this.send('Input.dispatchKeyEvent', { type: 'keyDown', key, windowsVirtualKeyCode: codes[key] || 0 });
        await this.send('Input.dispatchKeyEvent', { type: 'keyUp', key, windowsVirtualKeyCode: codes[key] || 0 });
    }

    text(selector) {
        return this.evaluate((sel) => document.querySelector(sel)?.textContent.trim() ?? null, selector);
    }

    count(selector) {
        return this.evaluate((sel) => document.querySelectorAll(sel).length, selector);
    }

    attribute(selector, name) {
        return this.evaluate((sel, attr) => document.querySelector(sel)?.getAttribute(attr) ?? null, selector, name);
    }

    async screenshot(file) {
        const { data } = await this.send('Page.captureScreenshot', { format: 'png' });
        mkdirSync(dirname(file), { recursive: true });
        writeFileSync(file, Buffer.from(data, 'base64'));
    }

    async close() {
        try {
            await this.send('Browser.close');
        } catch {
            // already gone
        }
        this.socket?.close();
        this.onClose();
    }
}
