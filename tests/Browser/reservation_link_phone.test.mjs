// The link to a reservation in emails, on a phone: the reservation opens over the plan, and the
// phone's "back" closes it and stays on the plan.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, dialogClosed, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { openPlan } from './support/plan.mjs';
import { detailsReady } from './support/reservation.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 390, height: 844, touch: true });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

uiTest('a link to a reservation opens it on a phone, and back closes it', page, async (page) => {
    await openPlan(page);
    const id = await page.evaluate(() => document.querySelector('.table-reservation .reservation-inner[data-reservation-id]')?.dataset.reservationId);
    assert.ok(id, 'no reservation in the plan');

    // Another page first: leaving the plan by "back" would not look like staying on it
    await page.goto(`${baseUrl}/customers/`);
    await page.goto(`${baseUrl}/reservation/?reservation=${id}`);
    await waitForDialog(page);
    await detailsReady(page);
    await page.waitFor(`#modal-content-ajax [data-url$="/reservation/edit/${id}"]`);

    await page.evaluate(() => {
        window.browserTestSamePage = true;
        history.back();
    });
    await dialogClosed(page);
    assert.ok(await page.evaluate(() => window.browserTestSamePage === true), 'back left the plan');
    assert.equal(await page.evaluate(() => location.pathname + location.search), '/reservation/');
    assert.ok(await page.count('.table-reservation tbody tr[data-appartment]') > 0);
});
