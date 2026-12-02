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
 * Closes the dialog and waits for the end of the fade-out, the backdrop's included: until then
 * the backdrop catches clicks and Bootstrap ignores opening the dialog again.
 */
export async function closeDialog(page) {
    await page.click('#modalCenter.show .btn-close');
    await page.waitForHidden('#modalCenter');
    await page.waitFor(() => document.querySelector('.modal-backdrop') === null);
}
