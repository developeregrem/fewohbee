// The dialog of a reservation on a phone, by taps only: opened from the plan, on to the change of
// period and room and back. Nothing is saved.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { closeDialog, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { openPlan } from './support/plan.mjs';
import { backToDetails, detailsReady } from './support/reservation.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 390, height: 844, touch: true });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

uiTest('a reservation opens by taps, and its change of period and room leads back to it', page, async (page) => {
    await openPlan(page);
    const id = await page.evaluate(() => document.querySelector('.table-reservation .reservation-inner[data-reservation-id]')?.dataset.reservationId);
    assert.ok(id, 'no reservation in the plan');
    const bar = `.table-reservation .reservation-inner[data-reservation-id="${id}"]`;

    await page.tap(bar);
    await page.waitFor('.popover.reservation-bar-popover');
    await page.tap(bar);
    await waitForDialog(page);
    await detailsReady(page);

    await page.tap(`#modal-content-ajax [data-url$="/reservation/edit/${id}"]`);
    await page.waitFor('#modal-content-ajax #reservation-period');
    await page.tap(backToDetails);
    await page.waitFor('#modal-content-ajax [data-reservation-delete]');
    await closeDialog(page);
});
