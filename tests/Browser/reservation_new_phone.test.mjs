// A new reservation on a phone, by taps only: the full screen dialog walks through rooms, guest
// and preview, and the reservation is deleted again from its details.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { confirmDeletePopover, dialogClosed, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { markFreeBlock, nextTable, openPlan, reservationIds } from './support/plan.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 390, height: 844, touch: true });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const preview = '#newReservationPreview';

uiTest('a reservation is made and deleted again by taps', page, async (page) => {
    await openPlan(page);
    const free = await markFreeBlock(page, { days: 2 });
    assert.ok(free, 'no room with two free days in a row');
    const before = await reservationIds(page);

    await page.tap('[data-select-from]');
    await page.waitFor('[data-select-from].ui-selecting');
    await page.tap('[data-select-to]');
    await waitForDialog(page);
    await page.waitFor('#modal-content-ajax #selectedAppartments [data-selected-room]');

    await page.tap('#modalCenter .modal-footer [data-url$="/reservation/select/customer"]');
    await page.waitFor('#modal-content-ajax #lastname');
    await page.fill('#lastname', 'Mustermann');
    await page.waitFor('#customers .list-group-item');
    await page.tap('#customers .list-group-item');
    await page.waitFor(preview);

    const reloaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await page.tap(`${preview} .btn-primary`);
    await reloaded;
    await page.waitFor('.table-reservation tbody tr[data-appartment]');
    const created = (await reservationIds(page)).filter((id) => !before.includes(id));
    assert.equal(created.length, 1, `the plan shows ${created.length} new reservations`);
    const bar = `.table-reservation tr[data-appartment="${free.rooms[0]}"] [data-reservation-id="${created[0]}"]`;
    assert.ok(await page.count(bar) > 0, 'not in the room selected');

    // A first tap shows the summary, a second one opens the reservation
    await page.tap(bar);
    await page.waitFor('.popover.reservation-bar-popover');
    await page.tap(bar);
    await waitForDialog(page);
    await page.waitFor('#modalCenter [data-reservation-delete]');
    const table = await nextTable(page);
    await page.tap('#modalCenter [data-reservation-delete]');
    await confirmDeletePopover(page);
    await table();
    await dialogClosed(page);
    assert.equal(await page.count(`.table-reservation [data-reservation-id="${created[0]}"]`), 0);
});
