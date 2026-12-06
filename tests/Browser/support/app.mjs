// What every browser test needs: the address of the test server, a signed-in page and a test
// that leaves a screenshot behind when it fails. bin/run-tests.sh starts the server on the
// prepared test database and sets BROWSER_TEST_URL and CHROME_BIN.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { launch } from './browser.mjs';

export const baseUrl = (process.env.BROWSER_TEST_URL || 'http://127.0.0.1:8012').replace(/\/$/, '');

/** Created by app:first-run in bin/run-tests.sh */
export const admin = { username: 'test-admin', password: 'ChangeMe123!' };

const failureDirectory = new URL('../../../var/browser-tests/', import.meta.url).pathname;

/** A page signed in as the test admin (a real click on submit: the CSRF token hangs on it) */
export async function signedInPage(options = {}) {
    const page = await launch(options);
    await page.goto(`${baseUrl}/login`);
    await page.fill('[name="_username"]', admin.username);
    await page.fill('[name="_password"]', admin.password);
    const loaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await page.click('form button[type="submit"]');
    await loaded;
    assert.ok(!(await page.evaluate(() => location.pathname.endsWith('/login'))), 'The test admin could not sign in.');

    return page;
}

/**
 * A test on a page: fails as well when the page logged a JavaScript error, and keeps a
 * screenshot of the page in var/browser-tests/ when it fails.
 */
export function uiTest(name, page, fn) {
    test(name, async () => {
        const current = await page();
        current.errors.length = 0;
        try {
            await fn(current);
            assert.deepEqual(current.errors, [], 'The page logged JavaScript errors.');
        } catch (error) {
            await current.screenshot(`${failureDirectory}${name.replace(/[^a-z0-9]+/gi, '-')}.png`).catch(() => {});
            throw error;
        }
    });
}

/**
 * The shared dialog of base.html.twig is open and has its content. Waits for the end of the
 * fade-in as well: Bootstrap ignores closing a dialog while it is still appearing.
 */
export async function waitForDialog(page) {
    await page.waitFor('#modalCenter.show .modal-content');
    await page.waitFor(() => {
        const modal = document.getElementById('modalCenter');
        return getComputedStyle(modal).opacity === '1' && getComputedStyle(modal.querySelector('.modal-dialog')).transform === 'none';
    });
    // the loader is a spinner; one inside the content (a field that saves itself) stays hidden
    await page.waitFor(() => ![...document.querySelectorAll('#modal-content-ajax .spinner-border')].some((el) => el.getClientRects().length > 0)
        && document.querySelector('#modal-content-ajax').children.length > 0);
}

/**
 * Lazy Stimulus controllers (stimulusFetch: 'lazy') are loaded, by identifier: until then the
 * actions of content that just arrived do nothing. Stimulus connects a controller as it registers
 * it, so registered means connected.
 */
export function controllersLoaded(page, ...identifiers) {
    return page.waitFor(`() => ${JSON.stringify(identifiers)}.every((id) => window.Stimulus?.router.modulesByIdentifier.has(id))`,
        { message: `controllers not loaded: ${identifiers.join(', ')}` });
}

/**
 * Marks the element of `selector` whose text has `text` (waiting for it) and resolves with a
 * selector for that element.
 */
export async function byText(page, selector, text) {
    await page.waitFor(`() => [...document.querySelectorAll(${JSON.stringify(selector)})].some((el) => el.textContent.includes(${JSON.stringify(text)}))`,
        { message: `no ${selector} with ${text}` });
    const mark = `m${Date.now()}${Math.random().toString(36).slice(2, 8)}`;
    await page.evaluate((selector, text, mark) => {
        [...document.querySelectorAll(selector)].find((el) => el.textContent.includes(text)).dataset.browserTest = mark;
    }, selector, text, mark);

    return `[data-browser-test="${mark}"]`;
}

/** The element of `selector` is there, and so are the controllers its data-controller names */
export async function controllersOf(page, selector) {
    // There, not necessarily visible: on phones a dialog's wrapper has no box (display: contents)
    await page.waitFor(`() => document.querySelector(${JSON.stringify(selector)}) !== null`, { message: `no ${selector}` });
    const names = await page.evaluate((selector) => document.querySelector(selector).dataset.controller || '', selector);
    await controllersLoaded(page, ...names.split(/\s+/).filter(Boolean));
}

/** Opens the dialog of the bell's item whose link ends in `path` */
export async function openFromBell(page, path, { tap = false } = {}) {
    const press = (selector) => (tap ? page.tap(selector) : page.click(selector));
    await press('#navbarNotifications');
    await press(`.notification-panel [data-url$="${path}"]`);
    await waitForDialog(page);
    await controllersOf(page, '#modal-content-ajax .modal-body');
}

/** The number on the bell, 0 without it; runs in the page */
export function bellCount() {
    return document.querySelector('[data-notifications-badge]').classList.contains('d-none')
        ? 0 : Number(document.querySelector('[data-notifications-count]').textContent);
}

/** Closes the dialog and waits until it is gone (dialogClosed) */
export async function closeDialog(page) {
    await page.click('#modalCenter.show .btn-close');
    await dialogClosed(page);
}

/**
 * The dialog has faded out, its backdrop included: until then the backdrop catches clicks and
 * Bootstrap ignores opening the dialog again.
 */
export async function dialogClosed(page) {
    await page.waitForHidden('#modalCenter');
    await page.waitFor(() => document.querySelector('.modal-backdrop') === null);
}

/**
 * Adds an entry to a list of the settings through its dialog: `field` is the name of the field
 * that takes `value`, `check` names checkboxes to tick. Resolves once the reloaded list shows it.
 */
export async function addListEntry(page, { list, field, value, check = [] }) {
    await openAddDialog(page, list);
    await page.fill(`#modal-content-ajax [name="${field}"]`, value);
    for (const name of check) {
        await page.click(`#modal-content-ajax [name="${name}"]`);
    }
    const reloaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await page.click('#modal-content-ajax [type="submit"]');
    await reloaded;
    await page.waitFor(`() => [...document.querySelectorAll('tbody tr')].some((row) => row.textContent.includes(${JSON.stringify(value)}))`);
}

/** Opens a list and the dialog of its add button */
export async function openAddDialog(page, list) {
    await page.goto(`${baseUrl}${list}`);
    // The button in the header with a mouse, the round one on touch screens (AddButton)
    await page.click(await page.evaluate(() => (document.querySelector('.fab-add')?.getClientRects().length ? '.fab-add' : '.fab-add-inline')));
    await waitForDialog(page);
}

/** Deletes the entry of a list whose row shows `text`, confirming in the delete popover. */
export async function deleteListEntry(page, { list, text }) {
    await page.goto(`${baseUrl}${list}`);
    const found = await page.evaluate((text) => {
        const row = [...document.querySelectorAll('tbody tr')].find((tr) => tr.textContent.includes(text));
        const button = row?.querySelector('[data-popover="delete"]');
        if (button) {
            button.dataset.deleteThis = '';
        }
        return !!button;
    }, text);
    assert.ok(found, `no entry "${text}" to delete in ${list}`);
    await page.click('[data-delete-this]');
    const reloaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await confirmDeletePopover(page);
    await reloaded;
    await page.waitFor(`() => ![...document.querySelectorAll('tbody tr')].some((row) => row.textContent.includes(${JSON.stringify(text)}))`);
}

/** Confirms the open delete popover; its buttons work once it has faded in. */
export async function confirmDeletePopover(page) {
    await page.waitFor('.popover .popover-delete');
    await page.waitFor(() => [...document.querySelectorAll('.popover')].some((tip) => tip.querySelector('.popover-delete') && getComputedStyle(tip).opacity === '1'));
    await page.click('.popover .popover-delete');
}
