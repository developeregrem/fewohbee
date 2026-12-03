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
 * that takes `value`. Resolves once the reloaded list shows it.
 */
export async function addListEntry(page, { list, field, value }) {
    await page.goto(`${baseUrl}${list}`);
    await page.click('.fab-add-inline');
    await waitForDialog(page);
    await page.fill(`#modal-content-ajax [name="${field}"]`, value);
    const reloaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await page.click('#modal-content-ajax [type="submit"]');
    await reloaded;
    await page.waitFor(`() => [...document.querySelectorAll('tbody tr')].some((row) => row.textContent.includes(${JSON.stringify(value)}))`);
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
