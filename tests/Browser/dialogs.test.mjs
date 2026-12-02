// The shared dialog (#modalCenter, assets/js/dialog.js): opened from the rows of lists and from
// inside another dialog, in the size its opener asks for.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, closeDialog, signedInPage, uiTest, waitForDialog } from './support/app.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1280, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

/** Opens a list, clicks the first row (not its link: the whole row opens) and returns the name */
async function openFirstRow(page, path) {
    await page.goto(`${baseUrl}${path}`);
    await page.waitFor('[data-row-link-target="link"]');
    // The name without the initials some lists show in front of it
    const name = await page.evaluate(() => {
        const link = document.querySelector('[data-row-link-target="link"]');
        return (link.querySelector('.data-table-link-text') || link).textContent.trim();
    });
    // A plain cell of the row (or the name's cell beside the name), so the row-link controller opens it
    await page.evaluate(() => {
        const link = document.querySelector('[data-row-link-target="link"]');
        const plain = [...link.closest('tr').cells].find((td) => !td.contains(link)
            && !td.matches('.cell-actions, [data-row-link-ignore]') && !td.querySelector('a, button, input, select, textarea, label'));
        (plain || link.closest('td')).dataset.rowTarget = '';
    });
    await page.click('[data-row-target]');
    await waitForDialog(page);

    return name;
}

/** The width class of the dialog: modal-sm, modal-lg, modal-xl or '' for the middle size */
function dialogSize(page) {
    return page.evaluate(() => ['modal-sm', 'modal-lg', 'modal-xl'].find((size) => document.querySelector('#modalCenter .modal-dialog').classList.contains(size)) || '');
}

uiTest('a guest opens in a dialog from the list', page, async (page) => {
    const name = await openFirstRow(page, '/customers/');

    // "Lastname, Firstname" in the list
    assert.ok((await page.text('#modal-content-ajax')).includes(name.split(',')[0].trim()), `the dialog does not name ${name}`);
    await closeDialog(page);
});

uiTest('the guest search narrows the list without reloading the page', page, async (page) => {
    await page.goto(`${baseUrl}/customers/`);
    await page.waitFor('[data-row-link-target="link"]');
    await page.evaluate(() => { window.notReloaded = true; });

    await page.fill('#search', 'zzzz-no-such-guest');
    await page.waitFor(() => document.querySelectorAll('[data-row-link-target="link"]').length === 0);

    assert.equal(await page.evaluate(() => window.notReloaded), true);
});

uiTest('an invoice opens in a dialog from the list', page, async (page) => {
    // "RE-2026-0001 · Lastname, Firstname" on narrow screens
    const number = (await openFirstRow(page, '/invoices/')).split('·')[0].trim();

    assert.ok((await page.text('#modalCenterTitle')).includes(number), `the dialog is not titled ${number}`);
    await closeDialog(page);
});

uiTest('a reservation status opens in a dialog ready to edit', page, async (page) => {
    await openFirstRow(page, '/settings/status/');

    assert.ok(await page.count('#modal-content-ajax form input:not([type="hidden"])') > 0, 'no fields to edit');
    assert.equal(await dialogSize(page), '', 'a settings dialog is narrow');
    await closeDialog(page);
});

uiTest('a price opens in a large dialog', page, async (page) => {
    await openFirstRow(page, '/settings/prices/');

    assert.equal(await dialogSize(page), 'modal-lg');
    await closeDialog(page);
});

uiTest('a dialog takes the size its opener asks for, and only for itself', page, async (page) => {
    // The rooms list opens a room narrow and its calendar sync large
    await page.goto(`${baseUrl}/settings/apartments/`);
    await page.click('[data-modal-size="lg"]');
    await waitForDialog(page);
    assert.equal(await dialogSize(page), 'modal-lg');
    await closeDialog(page);

    await page.click('[data-row-link-target="link"]');
    await waitForDialog(page);
    assert.equal(await dialogSize(page), '');
    await closeDialog(page);
});

uiTest('an invoice in a guest\'s reservation history opens in the same dialog', page, async (page) => {
    // A guest of the sample data with an invoice
    await page.goto(`${baseUrl}/customers/`);
    await page.fill('#search', 'Mustermann');
    await page.waitFor(() => [...document.querySelectorAll('[data-row-link-target="link"]')].some((link) => link.textContent.includes('Mustermann')));
    await page.click('[data-row-link-target="link"]');
    await waitForDialog(page);
    await page.click('#modal-content-ajax [data-bs-target="#reservationHistoryCollapse"]');
    await page.waitFor('#reservationHistoryCollapse.show [data-action="click->remote-dialog#open"]');
    const number = await page.text('#reservationHistoryCollapse [data-action="click->remote-dialog#open"]');

    await page.click('#reservationHistoryCollapse [data-action="click->remote-dialog#open"]');
    await page.waitFor(`() => !document.getElementById('reservationHistoryCollapse') && document.getElementById('modal-content-ajax').textContent.includes(${JSON.stringify(number)})`);
    await waitForDialog(page);
    await closeDialog(page);
});

uiTest('an entry added in a dialog can be deleted after confirming', page, async (page) => {
    const name = `Browser test ${Date.now()}`;
    await page.goto(`${baseUrl}/settings/status/`);
    await page.click('.fab-add-inline');
    await waitForDialog(page);
    await page.fill('#modal-content-ajax [name="reservation_status[name]"]', name);
    const reloaded = page.waitForEvent('Page.lifecycleEvent', ({ name: event }) => event === 'networkIdle', 30000);
    await page.click('#modal-content-ajax [type="submit"]');
    await reloaded;
    await page.waitFor(`() => [...document.querySelectorAll('tbody tr')].some((row) => row.textContent.includes(${JSON.stringify(name)}))`);

    // The row's delete button asks first
    await page.evaluate((name) => {
        const row = [...document.querySelectorAll('tbody tr')].find((tr) => tr.textContent.includes(name));
        row.querySelector('[data-popover="delete"]').dataset.deleteThis = '';
    }, name);
    await page.click('[data-delete-this]');
    // Its buttons work once it has faded in
    await page.waitFor('.popover .popover-delete');
    await page.waitFor(() => getComputedStyle(document.querySelector('.popover')).opacity === '1');
    const deleted = page.waitForEvent('Page.lifecycleEvent', ({ name: event }) => event === 'networkIdle', 30000);
    await page.click('.popover .popover-delete');
    await deleted;

    await page.waitFor(`() => ![...document.querySelectorAll('tbody tr')].some((row) => row.textContent.includes(${JSON.stringify(name)}))`);
});
