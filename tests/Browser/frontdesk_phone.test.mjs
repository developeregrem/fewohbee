// The front desk on a phone, by taps: a guest's card opens the reservation's details and its
// remark. It takes the first guest the test data has at the front desk; nothing is saved.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, closeDialog, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { detailsReady } from './support/reservation.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 390, height: 844, touch: true });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

/** The first day from today on that lists a guest at the front desk, open; the guest's reservation */
async function dayWithGuest(page) {
    const day = new Date();
    for (let i = 0; i < 30; i++) {
        await page.goto(`${baseUrl}/operations/frontdesk?date=${day.toISOString().slice(0, 10)}`);
        await page.waitFor('[data-housekeeping-target="content"]');
        const id = await page.evaluate(() => [...document.querySelectorAll('.d-lg-none .card a[data-url*="/reservation/get/"]')]
            .map((link) => link.dataset.url.match(/\/reservation\/get\/(\d+)$/)?.[1])
            .find(Boolean));
        if (id) {
            return id;
        }
        day.setDate(day.getDate() + 1);
    }
    assert.fail('the front desk lists no guest in the next 30 days');
}

uiTest('a guest\'s card opens the details and the remark by taps', page, async (page) => {
    const id = await dayWithGuest(page);
    const card = `.d-lg-none .card:has(a[data-url$="/reservation/get/${id}"])`;

    await page.tap(`${card} a[data-url$="/reservation/get/${id}"]`);
    await waitForDialog(page);
    await detailsReady(page);
    await closeDialog(page);

    await page.tap(`${card} a[data-url$="/reservation/${id}/edit/remark"]`);
    await waitForDialog(page);
    await page.waitFor('#modal-content-ajax textarea');
    await closeDialog(page);
});
