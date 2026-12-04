// The reservations of a document on a phone, by taps: from the details to the selection, one more
// found by guest, and taken out again. Nothing is saved.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { closeDialog, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { openCorrespondence } from './support/correspondence.mjs';
import { openPlan } from './support/plan.mjs';
import { barOf, detailsReady } from './support/reservation.mjs';
import { addAnother, pickByGuest, selectedDays, selectionOf } from './support/selection.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 390, height: 844, touch: true });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

uiTest('a document takes a further reservation found by guest and lets go of it, by taps', page, async (page) => {
    await openPlan(page);
    const id = await page.evaluate(() => document.querySelector('.table-reservation .reservation-inner[data-reservation-id]')?.dataset.reservationId);
    assert.ok(id, 'no reservation in the plan');
    await page.tap(barOf(id));
    await page.waitFor('.popover.reservation-bar-popover');
    await page.tap(barOf(id));
    await waitForDialog(page);
    await detailsReady(page);

    await openCorrespondence(page, { tap: true });
    await page.tap('#correspondence [data-url$="/correspondence/select/reservation"]');
    await selectionOf(page, 1);
    const [own] = await selectedDays(page);

    await addAnother(page, '/correspondence/get/reservations', { tap: true });
    await pickByGuest(page, { except: id, tap: true });
    await selectionOf(page, 2);

    // The other one goes again
    const other = await page.evaluate((own) => [...document.querySelectorAll('#modal-content-ajax li:has([data-reservation-key])')]
        .findIndex((li) => !li.textContent.includes(own)), own);
    await page.tap(`#modal-content-ajax li:has([data-reservation-key]):nth-of-type(${other + 1}) [data-reservation-key]`);
    await selectionOf(page, 1);
    assert.deepEqual(await selectedDays(page), [own]);
    await closeDialog(page);
});
