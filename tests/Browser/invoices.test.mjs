// The invoices with a mouse: a new invoice made from a reservation and an invoice edited, the
// list found by typing and paged through (also after coming back with the browser), and a number and date that reach the preview however
// fast it is opened. Every invoice saved here is deleted again, then the plan opened, where the
// reservation it was for is deleted.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, byText, closeDialog, controllersOf, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { runSql } from './support/database.mjs';
import { openPlan } from './support/plan.mjs';
import { detailsReady, openReservation, withReservation } from './support/reservation.mjs';
import { contentReady, selectionOf } from './support/selection.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const rows = '#invoice-table tbody tr';
const count = '#invoice-table .data-footer > span';
const number = '#modal-content-ajax #invoiceidInput';
const invoiceDate = '#modal-content-ajax #invoiceDate';
const toPreview = '#modal-content-ajax .modal-footer [data-url$="/invoices/new/invoice/preview"]';
const backToPositions = '#modal-content-ajax .modal-footer [data-url$="/invoices/create/positions/create"]';
/** Number and date in the preview's header, in this order */
const previewHeader = '#create-new-invoice dl dd';
const miscPositions = '#modal-content-ajax .list-group-item:has([data-url*="/edit/miscellaneous/"])';
const positionRows = '#modal-content-ajax table.invoice-positions tbody tr';

/** Deletes the invoices whose number starts with `prefix`, with their positions */
function deleteInvoices(prefix) {
    const ids = `SELECT id FROM invoices WHERE number LIKE '${prefix}%'`;
    for (const table of ['reservations_has_invoices', 'invoice_positions', 'invoice_appartments']) {
        runSql(`DELETE FROM ${table} WHERE invoice_id IN (${ids})`);
    }
    runSql(`DELETE FROM invoices WHERE number LIKE '${prefix}%'`);
}

/** The text of the row of `rows` that holds `text` */
function rowText(page, rows, text) {
    return page.evaluate((selector, wanted) => [...document.querySelectorAll(selector)]
        .find((row) => row.textContent.includes(wanted))?.textContent.replace(/\s+/g, ' ').trim() ?? null, rows, text);
}

/** Waits until the row of `rows` holding `text` holds `value` too */
function rowShows(page, rows, text, value) {
    return page.waitFor(`() => [...document.querySelectorAll(${JSON.stringify(rows)})]
        .some((row) => row.textContent.includes(${JSON.stringify(text)}) && row.textContent.includes(${JSON.stringify(value)}))`,
    { message: `no row with ${text} shows ${value}` });
}

/** Fills the dialog of a further position (description, amount, price, VAT) and saves it */
async function savePosition(page, form, { description, amount, price }) {
    await page.waitFor(form);
    await contentReady(page);
    await page.fill(`${form} #invoice_misc_position_description`, description);
    await page.fill(`${form} #invoice_misc_position_amount`, amount);
    await page.fill(`${form} #invoice_misc_position_price`, price);
    await page.fill(`${form} #invoice_misc_position_vat`, '7');
    await page.click(`${form} [type="submit"]`);
}

/**
 * Makes an invoice for `reservation` with a further position "UI-Zusatz" (2 × 12,50) and the
 * number given, as the dialog makes it, and resolves once the overview is back.
 */
async function createInvoice(page, reservation, invoiceNumber) {
    await startInvoice(page, reservation);
    // The room of the reservation is a position of its own
    assert.equal(await page.count('#modal-content-ajax .list-group-item:has([data-url*="/edit/position/apartment/"])'), 1);

    await page.click('#modal-content-ajax [data-url$="/invoices/new/new/miscellaneous"]');
    await savePosition(page, '#new-miscellaneous-position', { description: 'UI-Zusatz', amount: '2', price: '12,50' });
    await positionsReady(page);
    await rowShows(page, miscPositions, 'UI-Zusatz', 'UI-Zusatz');

    await page.fill(number, invoiceNumber);
    await page.click(toPreview);
    assert.equal((await previewShown(page))[0], invoiceNumber);
    assert.match(await rowText(page, '#create-new-invoice tr', 'UI-Zusatz'), /25,00/);

    await page.click('#newInvoicePreview [data-url$="/invoices/create/new/invoice"]');
    await page.waitFor(`() => location.pathname === '/invoices/' && !document.querySelector('.modal.show')`,
        { message: 'saving the invoice did not lead back to the overview' });
    await controllersOf(page, '[data-controller~="invoices"]');
}

/** Finds the invoice by its number in the list and opens it */
async function openInvoice(page, invoiceNumber) {
    await page.fill('#search', invoiceNumber);
    await listShows(page, 1, invoiceNumber, 1);
    await page.click(`${rows} td:first-child`);
    await waitForDialog(page);
    await page.waitFor('#modal-content-ajax #invoiceEditButton');
    await contentReady(page);
}

/** The list shows `n` invoices, every one of them with `text`, of `total` found */
function listShows(page, n, text, total) {
    return page.waitFor(`() => {
        const shown = [...document.querySelectorAll(${JSON.stringify(rows)})];
        return shown.length === ${n} && shown.every((row) => row.textContent.includes(${JSON.stringify(text)}))
            && /\\b${total}\\b/.test(document.querySelector(${JSON.stringify(count)})?.textContent ?? '');
    }`, { message: `the list does not show ${n} of ${total} invoices with ${text}` });
}

/** Starts an invoice for `reservation` from its details and goes on to its positions */
async function startInvoice(page, reservation) {
    await openReservation(page, reservation.id);
    await detailsReady(page);
    await page.click('#modal-content-ajax #dropdownInvoice');
    await page.click('#modal-content-ajax .dropdown-menu.show [data-url$="/invoices/select/reservation"]');
    await selectionOf(page, 1);
    await page.click('#modal-content-ajax .modal-footer [data-url$="/invoices/create/positions/create"]');
    await positionsReady(page);
}

async function positionsReady(page) {
    await page.waitFor(number);
    await contentReady(page);
}

/** The preview is there: resolves with the number and date of its header */
async function previewShown(page) {
    await page.waitFor(previewHeader);
    await contentReady(page);
    return page.evaluate((selector) => [...document.querySelectorAll(selector)].slice(0, 2)
        .map((value) => value.textContent.trim()), previewHeader);
}

uiTest('a new invoice is made from a reservation with a further position and listed', page, async (page) => {
    const invoiceNumber = `UI-NEU-${Date.now()}`;
    await withReservation(page, {}, async (reservation) => {
        try {
            await createInvoice(page, reservation, invoiceNumber);

            // Listed; the pen of its row opens it in edit mode
            await page.fill('#search', invoiceNumber);
            await listShows(page, 1, invoiceNumber, 1);
            await page.click(`${rows} [data-edit="true"]`);
            await waitForDialog(page);
            await page.waitFor('#modal-content-ajax [data-invoice-id]');
            await editing(page);
            await closeDialog(page);

            await openInvoice(page, invoiceNumber);
            assert.equal(await page.text('#modal-content-ajax dl dd'), invoiceNumber);
            assert.match(await rowText(page, positionRows, 'UI-Zusatz'), /25,00/);
            // The room of the reservation is invoiced as well
            assert.equal(await page.count(`#modal-content-ajax [data-url*="/edit/position/apartment/"]`), 1);
            await closeDialog(page);
        } finally {
            deleteInvoices(invoiceNumber);
            await openPlan(page);
        }
    });
});

/** The invoice in the dialog is in edit mode (also once it is shown again) */
async function editing(page) {
    await page.waitFor('#modal-content-ajax .invoice-edit-field:not(.d-none)', { message: 'the invoice is not in edit mode' });
    assert.equal(await page.count('#modal-content-ajax #invoiceEditButton:not(.d-none)'), 0);
}

uiTest('an invoice is edited: number and date, a position changed and deleted, in one edit mode', page, async (page) => {
    const prefix = `UI-EDIT-${Date.now()}`;
    await withReservation(page, {}, async (reservation) => {
        try {
            await createInvoice(page, reservation, prefix);
            await openInvoice(page, prefix);
            await page.click('#modal-content-ajax #invoiceEditButton');
            await editing(page);

            // Number and date, in a dialog of their own
            await page.click('#modal-content-ajax [data-url$="/edit/number/show"]');
            await page.waitFor('#invoice-number-form');
            await contentReady(page);
            await page.fill('#invoice-number-form #invoice-number', `${prefix}-2`);
            await page.fill('#invoice-number-form #date', '2041-04-05');
            await page.click('#invoice-number-form [type="submit"]');
            await page.waitFor(`() => document.querySelector('#modal-content-ajax dl dd')?.textContent.trim() === ${JSON.stringify(`${prefix}-2`)}`,
                { message: 'the invoice does not show its new number' });
            await editing(page);

            // The price of the further position, its total follows
            await page.click(`${await byText(page, positionRows, 'UI-Zusatz')} td:first-child`);
            await savePosition(page, '#edit-miscellaneous-position', { description: 'UI-Zusatz', amount: '2', price: '20,00' });
            await rowShows(page, positionRows, 'UI-Zusatz', '40,00');
            await editing(page);

            // A position's dialog left by its link back
            await page.click(`${await byText(page, positionRows, 'UI-Zusatz')} td:first-child`);
            await page.waitFor('#edit-miscellaneous-position');
            await contentReady(page);
            await page.click('#edit-miscellaneous-position .modal-footer [data-action$="#showInvoiceAction"]');
            await page.waitFor('#modal-content-ajax [data-invoice-id]');
            await editing(page);

            // The position deleted, the next one could be deleted at once
            await page.click(`${await byText(page, positionRows, 'UI-Zusatz')} [data-action$="#removeMiscPositionEditAction"]`);
            await page.waitFor(`() => document.querySelector('#modal-content-ajax [data-invoice-id]')
                && ![...document.querySelectorAll(${JSON.stringify(positionRows)})].some((row) => row.textContent.includes('UI-Zusatz'))`,
            { message: 'the position is still shown' });
            await editing(page);
            await closeDialog(page);

            // Saved; opened anew, the invoice is shown, not edited
            await openInvoice(page, `${prefix}-2`);
            assert.deepEqual(await page.evaluate(() => [...document.querySelectorAll('#modal-content-ajax dl dd')]
                .slice(0, 2).map((value) => value.textContent.trim())), [`${prefix}-2`, '05.04.2041']);
            assert.equal(await rowText(page, positionRows, 'UI-Zusatz'), null);
            assert.equal(await page.count('#modal-content-ajax .invoice-edit-field:not(.d-none)'), 0);
            await closeDialog(page);
        } finally {
            deleteInvoices(prefix);
            await openPlan(page);
        }
    });
});

uiTest('the invoice list finds invoices as typed, pages through them and counts them all', page, async (page) => {
    // One more than a page holds
    const mark = `ui-list-${Date.now()}`;
    const invoices = Array.from({ length: 21 }, (_, i) => `('${mark}-${String(i + 1).padStart(2, '0')}', CURDATE(), 1, 'Listentest')`);
    runSql(`INSERT INTO invoices (number, date, status, lastname) VALUES ${invoices.join(', ')}`);
    try {
        await page.goto(`${baseUrl}/invoices/`);
        await controllersOf(page, '[data-controller~="invoices"]');

        await page.fill('#search', mark);
        await listShows(page, 20, mark, 21);

        await page.click('#invoice-table .data-footer a[data-page="2"]');
        await listShows(page, 1, mark, 21);

        // A new search starts on its first page; one without hits says so
        await page.fill('#search', `${mark}-1`);
        await listShows(page, 10, `${mark}-1`, 10);
        await page.fill('#search', `${mark}-none`);
        await page.waitFor(`() => document.querySelector('#invoice-table') && !document.querySelector(${JSON.stringify(rows)})`,
            { message: 'the list still shows invoices for a search without hits' });
    } finally {
        runSql(`DELETE FROM invoices WHERE number LIKE '${mark}-%'`);
    }
});

uiTest('search and footer of a long list stay in place while it scrolls, another page or search begins at its first row', page, async (page) => {
    const mark = `ui-scroll-${Date.now()}`;
    const invoices = Array.from({ length: 41 }, (_, i) => `('${mark}-${String(i + 1).padStart(2, '0')}', CURDATE(), 1, 'Listentest')`);
    runSql(`INSERT INTO invoices (number, date, status, lastname) VALUES ${invoices.join(', ')}`);
    try {
        await page.goto(`${baseUrl}/invoices/`);
        await controllersOf(page, '[data-controller~="invoices"]');
        await page.fill('#search', mark);
        await listShows(page, 20, mark, 41);

        // Down to the end of the page, the last pixels one by one: there the footer used to jump
        const places = await page.evaluate(async () => {
            const end = document.scrollingElement.scrollHeight - window.innerHeight;
            const places = [];
            for (const top of [end / 2, ...Array.from({ length: 31 }, (_, i) => end - 30 + i)]) {
                window.scrollTo({ top, behavior: 'instant' });
                await new Promise((resolve) => requestAnimationFrame(resolve));
                places.push({
                    search: document.querySelector('.data-toolbar').getBoundingClientRect().top,
                    footer: document.querySelector('#invoice-table .data-footer').getBoundingClientRect().bottom,
                });
            }
            return places;
        });
        for (const { search, footer } of places) {
            assert.ok(Math.abs(search) < 1, `the search is at ${search}`);
            assert.ok(Math.abs(footer - places[0].footer) < 1, `the footer moved from ${places[0].footer} to ${footer}`);
        }

        const atFirstRow = () => page.waitFor(() => Math.abs(document.querySelector('.data-card').getBoundingClientRect().top) < 1,
            { message: 'the list does not begin at its first row' });
        await page.click('#invoice-table .data-footer a[data-page="2"]');
        await listShows(page, 20, mark, 41);
        await atFirstRow();

        await page.evaluate(() => window.scrollTo({ top: document.scrollingElement.scrollHeight, behavior: 'instant' }));
        await page.fill('#search', `${mark}-`);
        await page.waitFor(() => document.getElementById('page').value === '1');
        await atFirstRow();
    } finally {
        runSql(`DELETE FROM invoices WHERE number LIKE '${mark}-%'`);
    }
});

uiTest('a number and date typed just before going on are those of the preview', page, async (page) => {
    await withReservation(page, {}, async (reservation) => {
        await startInvoice(page, reservation);

        // Going on at once, before the number and date are saved while typing pauses
        await page.fill(number, 'UI-VORHER');
        await page.fill(invoiceDate, '2041-03-02');
        await page.click(toPreview);
        assert.deepEqual(await previewShown(page), ['UI-VORHER', '02.03.2041']);

        // Back, the number saved before is changed and the preview opened at once again
        await page.click(backToPositions);
        await positionsReady(page);
        assert.equal(await page.evaluate((selector) => document.querySelector(selector).value, number), 'UI-VORHER');
        await page.fill(number, 'UI-NEU');
        await page.click(toPreview);
        assert.deepEqual(await previewShown(page), ['UI-NEU', '02.03.2041']);

        await closeDialog(page);
    });
});

uiTest('the invoice search works after coming back to the list with the browser', page, async (page) => {
    await page.goto(`${baseUrl}/invoices/`);
    await controllersOf(page, '[data-controller~="invoices"]');
    await page.click('.app-nav-link[href$="/customers/"]');
    await page.waitFor(() => location.pathname === '/customers/' && document.querySelector('#search'));

    await page.evaluate(() => history.back());
    await page.waitFor(() => location.pathname === '/invoices/' && document.querySelector('#search'));
    await controllersOf(page, '[data-controller~="invoices"]');
    await page.fill('#search', 'ui-no-such-invoice');
    await page.waitFor(`() => document.querySelector('#invoice-table') && !document.querySelector(${JSON.stringify(rows)})`,
        { message: 'the search did not run' });
});
