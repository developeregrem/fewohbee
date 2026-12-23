// A new reservation in three steps with a mouse: rooms and period (from days selected in the plan
// or by hand from the free rooms of a period), the guest (found by name or added on the way), and
// the preview that creates it. Every test deletes what it created again.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { closeDialog, confirmDeletePopover, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { germanDate, markFreeBlock, openPlan, reservationIds } from './support/plan.mjs';
import { backToDetails, deleteGuest, deleteReservation, openReservation } from './support/reservation.mjs';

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

/** Marks the preview shown; the returned function waits for the one that replaces it */
async function nextPreview(page) {
    await page.evaluate(() => { document.querySelector('#modal-content-ajax .modal-body').dataset.browserTestOld = ''; });
    return () => page.waitFor(`${preview}`).then(() => page.waitFor('#modal-content-ajax .modal-body:not([data-browser-test-old])'));
}

/** From the guest step on to the preview, for the guest of the sample data */
async function pickGuest(page) {
    await page.fill('#lastname', 'Mustermann');
    await page.waitFor('#customers .list-group-item');
    await page.click('#customers .list-group-item');
    await page.waitFor(preview);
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

    // The status of the booking is picked at its badge in the preview, like the status of a saved
    // booking. The last other one: the sample data lists the system status "Storniert / No-Show"
    // first, and the plan does not show a stay with a status that blocks nothing.
    await page.click('#reservation-status-toggle');
    await page.waitFor('#modal-content-ajax .reservation-status-option');
    const status = await page.evaluate(() => {
        const option = [...document.querySelectorAll('#modal-content-ajax .reservation-status-option[aria-current="false"]')].at(-1);
        option.dataset.browserTestPick = '';
        return option.textContent.trim();
    });
    await page.click('[data-browser-test-pick]');
    assert.equal((await page.text('#reservation-status-toggle .status-badge')).trim(), status, 'the badge does not show the status picked');
    // The dot of the create button takes the colour of the status picked
    const [colour, dot] = await page.evaluate(() => [
        document.querySelector('[data-browser-test-pick]').dataset.color,
        document.querySelector('#newReservationPreview .btn-primary .color-dot').style.getPropertyValue('--dot-color'),
    ]);
    assert.equal(dot, colour, 'the create button does not show the colour of the status picked');

    const id = await create(page, free.rooms[0], before);
    await openReservation(page, id);
    assert.equal((await page.text('#modal-content-ajax .reservation-status-toggle .status-badge')).trim(), status, 'the reservation does not have the status picked');
    await closeDialog(page);
    await deleteReservation(page, id);
});

uiTest('"add reservation" lists the free rooms of a period; rooms are added, show their guests, and are removed again', page, async (page) => {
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

    // A room opens its guests, no status (that is the booking's, picked in the preview)
    await page.click('#available-appartments .list-group-item:nth-child(1) > a');
    await page.waitFor('#available-appartments .appartment-options:not(.d-none)');
    assert.equal(await page.count('#modal-content-ajax select[name="status"]'), 0, 'a room still asks for a status');
    await page.click('#available-appartments .appartment-options:not(.d-none) .btn-primary');
    await page.waitFor(selectedRooms);
    assert.equal(await page.count(selectedRooms), 1);
    assert.equal(await page.evaluate(() => document.getElementById('from').value), from, 'the period is not kept');

    // Added, it shows its guests at once; a guest more is saved by itself and counted in its summary
    const firstRoom = `${selectedRooms}:nth-child(1)`;
    assert.equal(await page.count(`${firstRoom} [data-room-options]:not(.d-none)`), 1, 'the room added does not show its guests');
    // Compared as the page holds it: the summary is taken over from the server's answer once saved
    const summary = await page.evaluate((selector) => document.querySelector(selector).textContent, `${firstRoom} [data-room-summary]`);
    await page.click(`${firstRoom} [data-action="click->guest-counts#increment"]`);
    await page.waitFor(`() => document.querySelector(${JSON.stringify(`${firstRoom} [data-room-summary]`)}).textContent !== ${JSON.stringify(summary)}`,
        { message: 'the summary does not count the guest added' });
    const counted = await page.text(`${firstRoom} [data-room-summary]`);

    // A second room; one room's options close when another's open
    await listRooms();
    await page.click('#available-appartments .list-group-item:nth-child(1) > a');
    await page.click('#available-appartments .list-group-item:nth-child(2) > a');
    assert.equal(await page.count('#available-appartments .appartment-options:not(.d-none)'), 1);
    await page.click('#available-appartments .appartment-options:not(.d-none) .btn-primary');
    await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(selectedRooms)}).length === 2`);

    // The step shown again: the guest saved before is kept, only the room added last is open
    assert.equal(await page.text(`${firstRoom} [data-room-summary]`), counted, 'the guest added to the first room is lost');
    assert.equal(await page.count(`${firstRoom} [data-room-options]:not(.d-none)`), 0, 'the first room is still open');
    assert.equal(await page.count(`${selectedRooms}:nth-child(2) [data-room-options]:not(.d-none)`), 1, 'the room added last is not open');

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

uiTest('a guest added to a room just before another room is removed is kept', page, async (page) => {
    await openPlan(page);
    await page.click('.fab-add-inline');
    await waitForDialog(page);
    await page.waitFor('#modal-content-ajax #reservation-period');
    const year = new Date().getFullYear() + 1;
    await page.evaluate((from) => { document.getElementById('from').value = from; }, `${year}-05-11`);
    await page.fill('#end', `${year}-05-14`);
    await page.waitFor('#available-appartments .list-group-item');
    for (const count of [1, 2]) {
        if (count > 1) {
            await page.click('#reservation-period button.btn-primary');
            await page.waitFor('#available-appartments .list-group-item');
        }
        await page.click('#available-appartments .list-group-item:nth-child(1) > a');
        await page.click('#available-appartments .appartment-options:not(.d-none) .btn-primary');
        await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(selectedRooms)}).length === ${count}`);
    }

    // A guest more in the room added last (open), and at once, before it is saved, the other room removed
    const last = `${selectedRooms}:nth-child(2)`;
    const persons = Number(await page.attribute(`${last} input[name="persons"]`, 'value'));
    await page.click(`${last} [data-action="click->guest-counts#increment"]`);
    await page.click(`${selectedRooms}:nth-child(1) .btn-icon.text-danger`);
    await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(selectedRooms)}).length === 1`);
    assert.equal(await page.attribute(`${selectedRooms} input[name="persons"]`, 'value'), String(persons + 1), 'the guest added is lost');
    await closeDialog(page);
});

uiTest('a free room opens and adds its own guests, whichever rooms are selected already', page, async (page) => {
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
    await page.click(`${room(1)} [data-action="click->guest-counts#increment"]`);
    await page.click(`${room(1)} .appartment-options .btn-primary`);
    await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(selectedRooms)}).length === 3`);
    assert.equal(await page.attribute(`${selectedRooms}:nth-child(3) input[name="persons"]`, 'value'), '1', 'the room added does not have its guest');
    assert.equal(await page.attribute(`${selectedRooms}:nth-child(1) input[name="persons"]`, 'value'), '0', 'the guest went to another room');
    await closeDialog(page);
});

uiTest('the preview takes an extra price, and a room guest out and in again', page, async (page) => {
    await selectInPlan(page);
    await goToGuest(page);
    await page.fill('#lastname', 'Mustermann');
    await page.waitFor('#customers .list-group-item');
    await page.click('#customers .list-group-item');
    await page.waitFor(preview);

    // An extra price: the preview comes back on its prices
    await page.click('#modal-content-ajax a[href="#prices"]');
    await page.waitFor('#prices.active');
    const extra = '#reservation-price-misc-options form[id^="update-misc-price-"] input[type="checkbox"]';
    const checked = await page.evaluate((sel) => document.querySelector(sel).checked, extra);
    let reloaded = await nextPreview(page);
    await page.click(extra);
    await reloaded();
    await page.waitFor('#prices.active');
    assert.equal(await page.evaluate((sel) => document.querySelector(sel).checked, extra), !checked);

    // The booker is the room's guest: taken out and put in again, found by name (the anonymous
    // guest of the sample data is never found, and a guest is in a room once only)
    await page.click('#modal-content-ajax a[href="#guests"]');
    await page.waitFor('#guests.active');
    assert.equal(await page.count('#guests .list-group-item'), 1);
    reloaded = await nextPreview(page);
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

uiTest('the preview keeps its times, status, origin and remark when it loads anew', page, async (page) => {
    await selectInPlan(page);
    await goToGuest(page);
    await pickGuest(page);

    // The status is picked at its badge
    const status = await page.evaluate(() => document.getElementById('reservation-status').value);
    await page.click('#reservation-status-toggle');
    await page.waitFor('#modal-content-ajax .reservation-status-option');
    await page.click('#modal-content-ajax .reservation-status-option[aria-current="false"]');
    const picked = await page.evaluate(() => {
        const other = (id) => [...document.getElementById(id).options].map((option) => option.value)
            .find((value) => value !== document.getElementById(id).value);
        const set = (id, value) => {
            const field = document.getElementById(id);
            field.value = value ?? '';
            return field.value;
        };
        return {
            status: document.getElementById('reservation-status').value,
            origin: set('reservation-origin', other('reservation-origin')),
            remark: set('reservation-remark', 'Test'),
            arrival: set('reservation-arrivalTime', '17:30'),
        };
    });
    assert.ok(picked.status && picked.origin, 'the sample data have a single status or origin');
    assert.notEqual(picked.status, status, 'the status picked at the badge did not reach its field');

    // An extra price: the preview loads anew, the details stay
    await page.click('#modal-content-ajax a[href="#prices"]');
    await page.waitFor('#prices.active');
    const reloaded = await nextPreview(page);
    await page.click('#reservation-price-misc-options form[id^="update-misc-price-"] input[type="checkbox"]');
    await reloaded();
    await page.click('#modal-content-ajax a[href="#reservation"]');
    await page.waitFor('#reservation.active');
    const shown = await page.evaluate(() => ({
        status: document.getElementById('reservation-status').value,
        origin: document.getElementById('reservation-origin').value,
        remark: document.getElementById('reservation-remark').value,
        arrival: document.getElementById('reservation-arrivalTime').value,
    }));
    assert.deepEqual(shown, picked, 'the preview lost what was picked');
    await closeDialog(page);
});

uiTest('another origin loads the preview anew with its prices, on the details', page, async (page) => {
    await selectInPlan(page);
    await goToGuest(page);
    await pickGuest(page);

    const reloaded = await nextPreview(page);
    const origin = await page.evaluate(() => {
        const field = document.getElementById('reservation-origin');
        const other = [...field.options].map((option) => option.value).find((value) => value !== field.value);
        field.value = other ?? '';
        field.dispatchEvent(new Event('change', { bubbles: true }));
        return other;
    });
    assert.ok(origin, 'the sample data have a single origin');
    await reloaded();
    const shown = await page.evaluate(() => ({
        origin: document.getElementById('reservation-origin').value,
        details: !!document.querySelector('#reservation.active'),
    }));
    assert.deepEqual(shown, { origin, details: true }, 'the preview did not load anew on the details with the origin picked');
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
