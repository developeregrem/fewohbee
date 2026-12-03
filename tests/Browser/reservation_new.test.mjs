// A new reservation in three steps with a mouse: rooms and period (from days selected in the plan
// or by hand from the free rooms of a period), the guest (found by name or added on the way), and
// the preview that creates it. Every test deletes what it created again.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { closeDialog, confirmDeletePopover, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { germanDate, markFreeBlock, openPlan, reservationIds } from './support/plan.mjs';
import { backToDetails, deleteGuest, deleteReservation } from './support/reservation.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const selectedRooms = '#modal-content-ajax #selectedAppartments [data-selected-room]';
const toGuest = '#modalCenter .modal-footer [data-url$="/reservation/select/customer"]';
const backToRooms = '#createNewCustomerFooter [data-url$="/reservation/select/appartment"]';
const preview = '#newReservationPreview';

/** Selects three free days of a room in the plan; resolves with them once the room step shows the room */
async function selectInPlan(page) {
    await openPlan(page);
    const free = await markFreeBlock(page, { days: 3 });
    assert.ok(free, 'no room with three free days in a row');
    await page.drag('[data-select-from]', '[data-select-to]');
    await waitForDialog(page);
    await page.waitFor(selectedRooms);
    assert.equal(await page.count(selectedRooms), 1);

    return free;
}

/** Goes on to the guest */
async function goToGuest(page) {
    await page.click(toGuest);
    await page.waitFor('#modal-content-ajax #lastname');
}

/** Creates the reservation from the preview; resolves with its id once the plan shows it in `room` */
async function create(page, room, before) {
    const reloaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await page.click(`${preview} .btn-primary`);
    await reloaded;
    await page.waitFor('.table-reservation tbody tr[data-appartment]');
    const created = (await reservationIds(page)).filter((id) => !before.includes(id));
    assert.equal(created.length, 1, `the plan shows ${created.length} new reservations`);
    assert.equal(await page.count(`.table-reservation tr[data-appartment="${room}"] [data-reservation-id="${created[0]}"]`) > 0, true, 'not in the room selected');

    return created[0];
}

uiTest('days selected in the plan become a reservation for a guest found by name', page, async (page) => {
    const free = await selectInPlan(page);
    const before = await reservationIds(page);

    // To the guest and back: the room stays selected
    await goToGuest(page);
    await page.click(backToRooms);
    await page.waitFor(selectedRooms);
    assert.equal(await page.count(selectedRooms), 1);
    await goToGuest(page);

    // Typing searches
    await page.fill('#lastname', 'Mustermann');
    await page.waitFor('#customers .list-group-item');
    const guest = (await page.text('#customers .list-group-item .fw-semibold'));
    await page.click('#customers .list-group-item');

    await page.waitFor(preview);
    const shown = await page.text('#modal-content-ajax');
    assert.ok(shown.includes(guest), `the preview does not name ${guest}`);
    assert.ok(shown.includes(germanDate(free.from)), `the preview does not show ${free.from}`);

    const id = await create(page, free.rooms[0], before);
    await deleteReservation(page, id);
});

uiTest('"add reservation" lists the free rooms of a period; rooms are added with a status and removed again', page, async (page) => {
    await openPlan(page);
    await page.click('.fab-add-inline');
    await waitForDialog(page);
    await page.waitFor('#modal-content-ajax #reservation-period');

    // A period next year, free in the sample data
    const year = new Date().getFullYear() + 1;
    const from = `${year}-03-09`;
    const end = `${year}-03-12`;
    const listRooms = async () => {
        await page.evaluate(() => { document.getElementById('available-appartments').innerHTML = ''; });
        await page.click('#reservation-period button.btn-primary');
        await page.waitFor('#available-appartments .list-group-item');
    };
    await page.evaluate((from) => { document.getElementById('from').value = from; }, from);
    await page.fill('#end', end);
    await page.waitFor('#available-appartments .list-group-item');
    const freeRooms = await page.count('#available-appartments .list-group-item');
    assert.ok(freeRooms >= 2, `only ${freeRooms} free rooms`);

    // A room opens its guests and status; a status other than the first one is taken over
    await page.click('#available-appartments .list-group-item:nth-child(1) > a');
    await page.waitFor('#available-appartments .appartment-options:not(.d-none)');
    const status = await page.evaluate(() => {
        const select = document.querySelector('#available-appartments .appartment-options:not(.d-none) select[name="status"]');
        const option = [...select.options].find((candidate) => !candidate.selected);
        select.value = option.value;
        return option.textContent.trim();
    });
    await page.click('#available-appartments .appartment-options:not(.d-none) .btn-primary');
    await page.waitFor(selectedRooms);
    assert.equal(await page.count(selectedRooms), 1);
    assert.ok((await page.text(selectedRooms)).includes(status), `the room does not show the status ${status}`);
    assert.equal(await page.evaluate(() => document.getElementById('from').value), from, 'the period is not kept');

    // A second room; one room's options close when another's open
    await listRooms();
    await page.click('#available-appartments .list-group-item:nth-child(1) > a');
    await page.click('#available-appartments .list-group-item:nth-child(2) > a');
    assert.equal(await page.count('#available-appartments .appartment-options:not(.d-none)'), 1);
    await page.click('#available-appartments .appartment-options:not(.d-none) .btn-primary');
    await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(selectedRooms)}).length === 2`);

    // Removed one by one; without rooms the guest step is refused
    await page.click(`${selectedRooms}:nth-child(2) .btn-icon.text-danger`);
    await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(selectedRooms)}).length === 1`);
    await page.click(`${selectedRooms} .btn-icon.text-danger`);
    await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(selectedRooms)}).length === 0 && document.getElementById('reservation-period')`);
    assert.equal(await page.count(toGuest), 0, 'a way on without rooms');
    await page.evaluate(() => document.getElementById('reservation-period').requestSubmit());
    await page.waitFor('#modal-content-ajax #flash-message-overlay .alert-danger');
    assert.equal(await page.count('#modal-content-ajax #lastname'), 0);
    await closeDialog(page);
});

uiTest('a free room opens and adds its own guests and status, whichever rooms are selected already', page, async (page) => {
    await openPlan(page);
    await page.click('.fab-add-inline');
    await waitForDialog(page);
    await page.waitFor('#modal-content-ajax #reservation-period');
    const year = new Date().getFullYear() + 1;
    await page.evaluate((from) => { document.getElementById('from').value = from; }, `${year}-04-13`);
    await page.fill('#end', `${year}-04-15`);
    await page.waitFor('#available-appartments .list-group-item');

    // The selected rooms are numbered from 0 in the dialog: two of them make a "1" next to the
    // free room with the id 1
    const room = (id) => `#available-appartments .list-group-item:has([data-appartment-id="${id}"])`;
    const others = await page.evaluate(() => [...document.querySelectorAll('#available-appartments .list-group-item > a')]
        .map((link) => link.dataset.appartmentId).filter((id) => id !== '1').slice(0, 2));
    assert.equal(await page.count(room(1)), 1, 'the room with the id 1 is not free');
    assert.equal(others.length, 2);
    for (const [index, id] of others.entries()) {
        if (index > 0) {
            await page.click('#reservation-period button.btn-primary');
            await page.waitFor(room(id));
        }
        await page.click(`${room(id)} > a`);
        await page.click(`${room(id)} .appartment-options .btn-primary`);
        await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(selectedRooms)}).length === ${index + 1}`);
    }
    await page.click('#reservation-period button.btn-primary');
    await page.waitFor(room(1));

    await page.click(`${room(1)} > a`);
    await page.waitFor(`${room(1)} .appartment-options:not(.d-none)`, { message: 'the free room did not open its options' });
    assert.equal(await page.count('#selectedAppartments [data-room-options]:not(.d-none)'), 0, 'a selected room opened instead');
    const status = await page.evaluate((sel) => {
        const select = document.querySelector(`${sel} select[name="status"]`);
        const option = [...select.options].find((candidate) => !candidate.selected);
        select.value = option.value;
        return option.textContent.trim();
    }, room(1));
    await page.click(`${room(1)} .appartment-options .btn-primary`);
    await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(selectedRooms)}).length === 3`);
    assert.ok((await page.text(`${selectedRooms}:nth-child(3)`)).includes(status), `the room added does not show the status ${status}`);
    await closeDialog(page);
});

uiTest('the preview takes an extra price, and a room guest out and in again', page, async (page) => {
    await selectInPlan(page);
    await goToGuest(page);
    await page.fill('#lastname', 'Mustermann');
    await page.waitFor('#customers .list-group-item');
    await page.click('#customers .list-group-item');
    await page.waitFor(preview);

    /** Marks the preview shown; the returned function waits for the one that replaces it */
    const nextPreview = async () => {
        await page.evaluate(() => { document.querySelector('#modal-content-ajax .modal-body').dataset.browserTestOld = ''; });
        return () => page.waitFor(`${preview}`).then(() => page.waitFor('#modal-content-ajax .modal-body:not([data-browser-test-old])'));
    };

    // An extra price: the preview comes back on its prices
    await page.click('#modal-content-ajax a[href="#prices"]');
    await page.waitFor('#prices.active');
    const extra = '#reservation-price-misc-options form[id^="update-misc-price-"] input[type="checkbox"]';
    const checked = await page.evaluate((sel) => document.querySelector(sel).checked, extra);
    let reloaded = await nextPreview();
    await page.click(extra);
    await reloaded();
    await page.waitFor('#prices.active');
    assert.equal(await page.evaluate((sel) => document.querySelector(sel).checked, extra), !checked);

    // The booker is the room's guest: taken out and put in again, found by name (the anonymous
    // guest of the sample data is never found, and a guest is in a room once only)
    await page.click('#modal-content-ajax a[href="#guests"]');
    await page.waitFor('#guests.active');
    assert.equal(await page.count('#guests .list-group-item'), 1);
    reloaded = await nextPreview();
    await page.click('#guests .list-group-item .btn-icon.text-danger');
    await confirmDeletePopover(page);
    await reloaded();
    await page.waitFor(() => document.querySelector('#guests.active') && document.querySelectorAll('#guests .list-group-item').length === 0);
    // The confirmation fades out above the button
    await page.waitFor(() => document.querySelector('.popover') === null);

    await page.click('#guests .btn-secondary');
    await page.waitFor('#modal-content-ajax #lastname');
    await page.fill('#lastname', 'Mustermann');
    await page.waitFor('#customers .list-group-item');
    await page.click('#customers .list-group-item');
    await page.waitFor(() => document.querySelector('#guests.active') && document.querySelectorAll('#guests .list-group-item').length === 1);
    assert.ok((await page.text('#guests')).includes('Mustermann'));

    // The guest's form, and back to the preview on its guests
    await page.click('#guests .list-group-item .btn-icon:not(.text-danger)');
    await page.waitFor('#modal-content-ajax [name^="firstname-"]');
    await page.click(backToDetails);
    await page.waitFor(() => document.querySelector('#newReservationPreview') && document.querySelector('#guests.active')
        && document.querySelectorAll('#guests .list-group-item').length === 1);
    await closeDialog(page);
});

uiTest('a guest added on the way is kept when going back from the preview', page, async (page) => {
    const lastname = `Browsertest${Date.now()}`;
    const free = await selectInPlan(page);
    const before = await reservationIds(page);
    await goToGuest(page);

    await page.click('#modal-content-ajax .btn-secondary > .fa-plus');
    await page.waitFor('#customer-selection [name^="lastname-"]');
    await page.fill('#customer-selection [name^="firstname-"]', 'Anna');
    await page.fill('#customer-selection [name^="lastname-"]', lastname);
    await page.click('#customer-selection [type="submit"]');
    await page.waitFor(preview);
    assert.ok((await page.text('#modal-content-ajax')).includes(lastname));

    // Back to the guest: the one added is offered to go on with
    await page.click(`${preview} [data-url$="/reservation/select/customer"]`);
    await page.waitFor('#createNewCustomerFooter .btn-primary');
    assert.ok((await page.text('#createNewCustomerFooter .btn-primary')).includes(lastname));
    await page.click('#createNewCustomerFooter .btn-primary');
    await page.waitFor(preview);

    const id = await create(page, free.rooms[0], before);
    await deleteReservation(page, id);
    await deleteGuest(page, lastname);
});
