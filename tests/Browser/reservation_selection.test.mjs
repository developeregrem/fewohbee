// The reservations a document or an invoice is for, with a mouse: picked in the dialog, more found
// by period or by guest, removed again, and on to the templates or the invoice positions. The
// server keeps the selection; nothing is saved, the tests' reservations are deleted again.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, closeDialog, controllersOf, signedInPage, uiTest } from './support/app.mjs';
import { openCorrespondence } from './support/correspondence.mjs';
import { germanDate, openPlan } from './support/plan.mjs';
import { detailsReady, openReservation, withReservation } from './support/reservation.mjs';
import { addAnother, contentReady, pickByGuest, pickByPeriod, remove, selectedDays, selectionOf } from './support/selection.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

uiTest('a document is for further reservations found by period and by guest, and for fewer again', page, async (page) => {
    await withReservation(page, {}, async (first) => {
        await withReservation(page, {}, async (second) => {
            await openReservation(page, first.id);
            await detailsReady(page);
            await openCorrespondence(page);
            await page.click('#correspondence [data-url$="/correspondence/select/reservation"]');
            await selectionOf(page, 1);

            await addAnother(page, '/correspondence/get/reservations');
            await pickByPeriod(page, second);
            await selectionOf(page, 2);
            assert.deepEqual((await selectedDays(page)).sort(), [germanDate(first.free.from), germanDate(second.free.from)].sort());

            await remove(page, first.free.from);
            await selectionOf(page, 1);
            assert.deepEqual(await selectedDays(page), [germanDate(second.free.from)]);

            await addAnother(page, '/correspondence/get/reservations');
            await pickByGuest(page, { id: first.id });
            await selectionOf(page, 2);

            // On to the templates
            await page.click('#modal-content-ajax .modal-footer [data-url$="/reservation/select/template"]');
            await page.waitFor('#modal-content-ajax [data-url*="/reservation/select/template/"]');
            await closeDialog(page);
        });
    });
});

uiTest('an invoice started in the details takes a further reservation, its positions open on a tap and lead back', page, async (page) => {
    await withReservation(page, {}, async (first) => {
        await withReservation(page, {}, async (second) => {
            await openReservation(page, first.id);
            await detailsReady(page);
            await page.click('#modal-content-ajax #dropdownInvoice');
            await page.click('#modal-content-ajax .dropdown-menu.show [data-url$="/invoices/select/reservation"]');
            await selectionOf(page, 1);
            assert.deepEqual(await selectedDays(page), [germanDate(first.free.from)]);

            await addAnother(page, '/invoices/new');
            await pickByGuest(page, { id: second.id });
            await selectionOf(page, 2);
            await remove(page, second.free.from);
            await selectionOf(page, 1);
            await addAnother(page, '/invoices/new');
            await pickByPeriod(page, second);
            await selectionOf(page, 2);

            // The positions, and back to the reservations picked
            await page.click('#modal-content-ajax .modal-footer [data-url$="/invoices/create/positions/create"]');
            await page.waitFor('#modal-content-ajax .modal-footer [data-url$="/invoices/select/reservation"]');
            await contentReady(page);
            // A position opens on a tap on its row, without a pen of its own
            const position = '#modal-content-ajax .list-group-item:has([data-url*="/edit/position/apartment/"])';
            assert.equal(await page.count(`${position} .fa-pen`), 0);
            await page.click(`${position} .me-auto`);
            await page.waitFor('#edit-apartment-position');
            await contentReady(page);
            await page.click('#edit-apartment-position .modal-footer [data-url$="/invoices/create/positions/create"]');
            await page.waitFor('#modal-content-ajax .modal-footer [data-url$="/invoices/select/reservation"]');
            await contentReady(page);
            await page.click('#modal-content-ajax .modal-footer [data-url$="/invoices/select/reservation"]');
            await selectionOf(page, 2);
            await closeDialog(page);
        });
    });
});

uiTest('the front desk starts an invoice for a guest arriving', page, async (page) => {
    await withReservation(page, {}, async (reservation) => {
        await page.goto(`${baseUrl}/operations/frontdesk?date=${reservation.free.from}`);
        const start = `a[data-url$="/invoices/select/reservation"][data-remote-dialog-reservationid-param="${reservation.id}"]`;
        await page.waitFor(`() => document.querySelector(${JSON.stringify(start)})`);
        await controllersOf(page, '[data-controller~="frontdesk"]');
        await page.click(start);
        await selectionOf(page, 1);
        assert.deepEqual(await selectedDays(page), [germanDate(reservation.free.from)]);
        await closeDialog(page);
        await openPlan(page);
    });
});
