// Forms sent without leaving the page (ajax_form_controller.js), mostly in the shared dialog. The
// server's answer decides what follows: the form again with its errors (it replaces the dialog's
// content), a message (shown in the form, which stays as it is) or nothing (saved: the page loads anew).
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, closeDialog, deleteListEntry, openAddDialog, signedInPage, uiTest, waitForDialog } from './support/app.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1280, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const submit = '#modal-content-ajax [type="submit"]';
const value = (page, selector) => page.evaluate((selector) => document.querySelector(selector).value, selector);

/** Sends the dialog's form and waits for the page that loads after saving */
async function saveAndReload(page) {
    const reloaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await page.click(submit);
    await reloaded;
}

const listShows = (page, text) => page.waitFor(`() => [...document.querySelectorAll('tbody tr')].some((row) => row.textContent.includes(${JSON.stringify(text)}))`,
    { message: `the list does not show "${text}"` });

uiTest('a form the server refuses comes back with its errors in the dialog; corrected, it saves', page, async (page) => {
    const username = `browsertest${Date.now()}`;
    const field = (name) => `#modal-content-ajax [name="user[${name}]"]`;

    await openAddDialog(page, '/settings/users/');
    await page.fill(field('username'), username);
    await page.fill(field('firstname'), 'Browser');
    await page.fill(field('lastname'), 'Test');
    await page.fill(field('email'), `${username}@example.org`);
    // Long enough for the browser, too short for the server
    await page.fill(field('password'), 'short');
    await page.click('#modal-content-ajax [name="user[roleEntities][]"]');
    await page.click(submit);

    await page.waitFor('#modal-content-ajax .is-invalid', { message: 'the form shows no error' });
    assert.equal(await value(page, field('username')), username, 'the form came back empty');
    assert.ok(await page.evaluate(() => document.getElementById('modalCenter').classList.contains('show')), 'the dialog closed');
    assert.equal(await page.count(`${submit}:disabled`), 0, 'the form cannot be sent again');

    await page.fill(field('password'), 'a password long enough');
    await saveAndReload(page);
    assert.ok(await page.evaluate(() => location.pathname.endsWith('/settings/users/')), 'saved, the users are not shown');
    await listShows(page, username);

    await deleteListEntry(page, { list: '/settings/users/', text: username });
});

uiTest('a refusal as a message is shown in the dialog; a checkbox there reveals its fields', page, async (page) => {
    const name = `Browser test ${Date.now()}`;

    await openAddDialog(page, '/settings/reservationorigin/');
    await page.fill('#modal-content-ajax [name="name-new"]', name);
    assert.ok(await page.evaluate(() => document.getElementById('surcharge-fields-new').classList.contains('d-none')), 'the fee fields show from the start');
    await page.click('#surcharge-enabled-new');
    await page.waitFor(() => !document.getElementById('surcharge-fields-new').classList.contains('d-none'),
        { message: 'the checkbox does not reveal the fee fields' });

    // Charging fees without a fee: the server says so
    await page.click(submit);
    await page.waitFor('#modal-content-ajax #flash-message-overlay .alert', { message: 'the refusal shows no message' });
    assert.equal(await value(page, '#modal-content-ajax [name="name-new"]'), name, 'the form was replaced');
    assert.equal(await page.count(`${submit}:disabled`), 0, 'the form cannot be sent again');

    await page.fill('#modal-content-ajax [name="commission-new"]', '10');
    await saveAndReload(page);
    await listShows(page, name);

    await deleteListEntry(page, { list: '/settings/reservationorigin/', text: name });
});

uiTest('a form whose own controller prepares it before sending saves what was entered', page, async (page) => {
    const openPrice = async () => {
        await page.goto(`${baseUrl}/settings/prices/`);
        await page.waitFor('[data-row-link-target="link"]');
        await page.click('[data-row-link-target="link"]');
        await waitForDialog(page);
    };
    const description = '#modal-content-ajax [id^="description-"]';

    await openPrice();
    const original = await value(page, description);
    const changed = `${original} (browser test)`;
    await page.fill(description, changed);
    await saveAndReload(page);

    await openPrice();
    assert.equal(await value(page, description), changed, 'the price was not saved');
    await page.fill(description, original);
    await saveAndReload(page);
    await openPrice();
    assert.equal(await value(page, description), original);
    await closeDialog(page);
});

uiTest('a form on a page of its own (the template editor) saves and comes back', page, async (page) => {
    await page.goto(`${baseUrl}/settings/templates/`);
    await page.waitFor('[data-row-link-target="link"]');
    const editor = await page.attribute('[data-row-link-target="link"]', 'href');
    await page.goto(new URL(editor, baseUrl).href);
    await page.waitFor('form[data-controller~="ajax-form"] [type="submit"]');

    const reloaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await page.click('form[data-controller~="ajax-form"] [type="submit"]');
    await reloaded;
    assert.equal(await page.evaluate(() => location.pathname), new URL(editor, baseUrl).pathname, 'saved, the editor is not shown again');
    assert.equal(await page.evaluate(() => document.querySelector('#flash-message-overlay')?.textContent.trim() ?? ''), '', 'saving was refused');
});
