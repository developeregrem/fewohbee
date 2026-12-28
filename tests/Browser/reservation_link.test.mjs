// The link to a reservation in emails and in the notification bell: the plan opens the reservation
// in its dialog, once, also when the login comes first.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { admin, baseUrl, closeDialog, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { detailsReady, withReservation } from './support/reservation.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const link = (id) => `${baseUrl}/reservation/?reservation=${id}`;

/** Follows a link inside the app (a Turbo visit, unlike goto()) */
const visit = (page, url) => page.evaluate((url) => {
    const a = document.createElement('a');
    a.href = url;
    document.body.append(a);
    a.click();
}, url);

async function showsReservation(page, id) {
    await waitForDialog(page);
    await detailsReady(page);
    await page.waitFor(`#modal-content-ajax [data-url$="/reservation/edit/${id}"]`);
}

uiTest('a link to a reservation opens it in the plan, once', page, async (page) => {
    await withReservation(page, {}, async ({ id }) => {
        await page.goto(link(id));
        await showsReservation(page, id);
        assert.equal(await page.evaluate(() => location.pathname + location.search), '/reservation/');
        await closeDialog(page);

        // Loaded again, the plan shows without the dialog
        await page.goto(await page.evaluate(() => location.href));
        await page.waitFor('.table-reservation tbody tr[data-appartment]');
        assert.equal(await page.count('#modalCenter.show'), 0);
    });
});

uiTest('back to the plan does not open the reservation again, the link does', page, async (page) => {
    await withReservation(page, {}, async ({ id }) => {
        await page.goto(link(id));
        await showsReservation(page, id);
        await closeDialog(page);

        await visit(page, `${baseUrl}/customers/`);
        await page.waitFor(() => location.pathname === '/customers/' && !document.querySelector('#table-filter'));
        await page.evaluate(() => history.back());
        await page.waitFor('.table-reservation tbody tr[data-appartment]');
        assert.equal(await page.count('#modalCenter.show'), 0);

        // From the bell, on the plan already
        await visit(page, link(id));
        await showsReservation(page, id);
        await closeDialog(page);
    });
});

uiTest('a link to a reservation opens it after the login', page, async (page) => {
    await withReservation(page, {}, async ({ id }) => {
        await page.goto(`${baseUrl}/logout`);
        await page.goto(link(id));
        await page.fill('[name="_username"]', admin.username);
        await page.fill('[name="_password"]', admin.password);
        await page.click('form button[type="submit"]');
        await showsReservation(page, id);
        await closeDialog(page);
    });
});

uiTest('a link to a reservation that is gone says so', page, async (page) => {
    await page.goto(link(99999999));
    await page.waitFor('[data-flash="warning"]');
    await page.waitFor('.table-reservation tbody tr[data-appartment]');
    assert.equal(await page.count('#modalCenter.show'), 0);
});
