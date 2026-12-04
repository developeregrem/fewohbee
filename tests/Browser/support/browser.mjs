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
    const exited = new Promise((resolve) => child.once('exit', resolve));
    const page = new Page(target.webSocketDebuggerUrl, async () => {
        // The browser still writes its profile while it shuts down
        if (child.exitCode === null && child.signalCode === null) {
            child.kill();
            await Promise.race([exited, sleep(5000)]);
        }
        rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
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
            // A link wrapped onto two lines: its box's centre is between them, on what surrounds it
            const rect = element.getClientRects()[0];

            return { x: rect.x + rect.width / 2, y: rect.y + rect.height / 2 };
        }, selector);
    }

    /** A real click with the mouse (pointer and mouse events, focus) on the element's centre */
    async click(selector) {
        await this.clickAt(await this.centreOf(selector));
    }

    /** A real click with the mouse on a point of the viewport */
    async clickAt({ x, y }) {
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

    /**
     * HTML drag and drop (draggable="true") with the mouse: picks the element up and drops it on
     * a point, firing dragstart/dragover/drop/dragend as a real drag does.
     */
    async dragAndDrop(fromSelector, to) {
        await this.send('Input.setInterceptDrags', { enabled: true });
        try {
            const from = await this.centreOf(fromSelector);
            const intercepted = this.waitForEvent('Input.dragIntercepted');
            await this.mouse('mouseMoved', from.x, from.y);
            await this.mouse('mousePressed', from.x, from.y);
            await this.mouse('mouseMoved', from.x + 10, from.y + 2, 'left');
            await this.mouse('mouseMoved', from.x + 20, from.y + 4, 'left');
            const { data } = await intercepted;
            await this.send('Input.dispatchDragEvent', { type: 'dragEnter', x: to.x, y: to.y, data });
            // A browser repeats dragover while the pointer rests, about every 50 ms
            for (let i = 0; i < 6; i++) {
                await this.send('Input.dispatchDragEvent', { type: 'dragOver', x: to.x, y: to.y, data });
                await sleep(50);
            }
            await this.send('Input.dispatchDragEvent', { type: 'drop', x: to.x, y: to.y, data });
            await this.mouse('mouseReleased', to.x, to.y);
        } finally {
            await this.send('Input.setInterceptDrags', { enabled: false });
        }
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

    /** A finger on the screen: 'touchStart', 'touchMove' or 'touchEnd' at the points given */
    touch(type, points = []) {
        return this.send('Input.dispatchTouchEvent', { type, touchPoints: points.map(({ x, y }) => ({ x, y })) });
    }

    /** A short tap on the element's centre (the browser makes a click of it) */
    async tap(selector) {
        await this.tapAt(await this.centreOf(selector));
    }

    async tapAt(point) {
        await this.touch('touchStart', [point]);
        await this.touch('touchEnd');
    }

    /**
     * Centre of the part of the element inside the viewport, without scrolling (a gesture must
     * not move the page before it starts); scrolled into view only if none of it is visible.
     */
    async visibleCentreOf(selector) {
        await this.waitFor(selector);
        return this.evaluate((sel) => {
            const element = document.querySelector(sel);
            const visible = () => {
                const rect = element.getBoundingClientRect();
                return {
                    left: Math.max(rect.left, 0), right: Math.min(rect.right, window.innerWidth),
                    top: Math.max(rect.top, 0), bottom: Math.min(rect.bottom, window.innerHeight),
                };
            };
            let box = visible();
            if (box.right <= box.left || box.bottom <= box.top) {
                element.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'instant' });
                box = visible();
            }
            return { x: (box.left + box.right) / 2, y: (box.top + box.bottom) / 2 };
        }, selector);
    }

    /** A quick swipe starting in the visible part of the element, `dx`/`dy` pixels long (dx < 0: to the left) */
    async swipe(selector, { dx = 0, dy = 0 }) {
        const from = await this.visibleCentreOf(selector);
        await this.touch('touchStart', [from]);
        const steps = 6;
        for (let i = 1; i <= steps; i++) {
            await this.touch('touchMove', [{ x: from.x + (dx * i) / steps, y: from.y + (dy * i) / steps }]);
        }
        await this.touch('touchEnd');
    }

    /** Presses a finger on one element for `hold` ms, moves it to another and lifts it there */
    async longPressDrag(fromSelector, toSelector, { hold = 600 } = {}) {
        const from = await this.centreOf(fromSelector);
        await this.touch('touchStart', [from]);
        await sleep(hold);
        const to = await this.evaluate((sel) => {
            const rect = document.querySelector(sel).getBoundingClientRect();

            return { x: rect.x + rect.width / 2, y: rect.y + rect.height / 2 };
        }, toSelector);
        const steps = 5;
        for (let i = 1; i <= steps; i++) {
            await this.touch('touchMove', [{ x: from.x + ((to.x - from.x) * i) / steps, y: from.y + ((to.y - from.y) * i) / steps }]);
        }
        await this.touch('touchEnd');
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
        const codes = { Enter: 13, Escape: 27, Tab: 9, ArrowLeft: 37, ArrowRight: 39 };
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
        await this.onClose();
    }
}
