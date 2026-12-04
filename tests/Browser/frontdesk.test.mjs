// The front desk with a mouse, for a guest arriving: the reservation's details and remark open from
// its row, its status changes there, and deleted in its details it leaves the day. Every test
// makes a reservation of its own and deletes it again.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, closeDialog, confirmDeletePopover, dialogClosed, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { openPlan } from './support/plan.mjs';
import { barOf, createReservation, deleteReservation, detailsReady, withReservation } from './support/reservation.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const rowOf = (id) => `.frontdesk-table tr:has(a[data-url$="/reservation/get/${id}"])`;

/** The front desk on the day the reservation arrives */
async function openFrontdesk(page, reservation) {
    await page.goto(`${baseUrl}/operations/frontdesk?date=${reservation.free.from}`);
    await page.waitFor(rowOf(reservation.id));
}

uiTest('a reservation\'s details and remark open from its row, and its status changes there', page, async (page) => {
    await withReservation(page, {}, async (reservation) => {
        await openFrontdesk(page, reservation);

        await page.click(`${rowOf(reservation.id)} a[data-url$="/reservation/get/${reservation.id}"]`);
        await waitForDialog(page);
        await detailsReady(page);
        await closeDialog(page);

        // The remark, saved, leads to the details
        await page.click(`${rowOf(reservation.id)} a[data-url$="/reservation/${reservation.id}/edit/remark"]`);
        await waitForDialog(page);
        await page.fill('#modal-content-ajax textarea', `Remark ${Date.now()}`);
        await page.click('#modal-content-ajax #reservation-edit-save');
        await detailsReady(page);
        await closeDialog(page);

        // Another status the day's filter shows, kept after loading the day again
        const select = `${rowOf(reservation.id)} select`;
        const other = await page.evaluate((select) => {
            const field = document.querySelector(select);
            const shown = [...document.querySelectorAll('input[name="statuses[]"]:checked')].map((box) => box.value);
            return [...field.options].find((option) => option.value !== field.value && shown.includes(option.value))?.value;
        }, select);
        assert.ok(other, 'the day\'s filter shows no other status');
        await page.fill(select, other);
        // The day loads again, its row with the status saved
        await page.waitFor(`() => {
            const field = document.querySelector(${JSON.stringify(select)});
            return field !== null && !field.disabled && field.value === ${JSON.stringify(other)};
        }`, { message: 'the status is still being saved' });
        await openFrontdesk(page, reservation);
        assert.equal(await page.evaluate((select) => document.querySelector(select).value, select), other);
        await openPlan(page);
    });
});

uiTest('a reservation deleted in its details leaves the day', page, async (page) => {
    const reservation = await createReservation(page);
    let deleted = false;
    try {
        await openFrontdesk(page, reservation);
        await page.click(`${rowOf(reservation.id)} a[data-url$="/reservation/get/${reservation.id}"]`);
        await waitForDialog(page);
        await detailsReady(page);
        await page.click('#modalCenter [data-reservation-delete]');
        await confirmDeletePopover(page);
        await dialogClosed(page);
        deleted = true;
        await page.waitForHidden(rowOf(reservation.id), { message: 'the day still lists the reservation' });
    } finally {
        if (!deleted) {
            await openPlan(page);
            if (await page.count(barOf(reservation.id)) > 0) {
                await deleteReservation(page, reservation.id);
            }
        }
    }
});
