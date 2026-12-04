// The dialog of a reservation with a mouse: its remark, an extra price, its period and its room,
// the booker and the guests of the room. Every test makes a reservation of its own and deletes it
// again (and a guest it added).
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { confirmDeletePopover, signedInPage, uiTest } from './support/app.mjs';
import { germanDate, nextTable } from './support/plan.mjs';
import { backToDetails, barOf, deleteGuest, nextDialogContent, openReservation, withReservation } from './support/reservation.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const addDays = (iso, days) => new Date(Date.parse(`${iso}T12:00:00Z`) + days * 86400000).toISOString().slice(0, 10);
const details = '#modal-content-ajax [data-reservation-delete]';
const dialogText = (page) => page.text('#modal-content-ajax');

/** Waits for the details of the reservation again, showing `text` */
function detailsShowing(page, text) {
    return page.waitFor(`() => document.querySelector(${JSON.stringify(details)})
        && document.getElementById('modal-content-ajax').textContent.includes(${JSON.stringify(text)})`, { message: `the details do not show ${text}` });
}

/** Opens the change of period and room */
async function openChange(page, id) {
    await page.click(`#modal-content-ajax [data-url$="/reservation/edit/${id}"]`);
    await page.waitFor('#modal-content-ajax #reservation-period');
}

/** Saved: the change of period and room says so; back to the details */
async function savedAndBack(page, id) {
    await page.waitFor('#modal-content-ajax #reservation-period');
    await page.waitFor('#modal-content-ajax .alert-success');
    await page.click(backToDetails);
    await page.waitFor(details);
}

/** A room of the free rooms listed to change to (its save button names it) */
const freeRoom = (id) => `#available-appartments .list-group-item:has(button[data-appartment-id="${id}"])`;

uiTest('the remark, an extra price and the period of a reservation change in its dialog', page, async (page) => {
    await withReservation(page, {}, async ({ id, free }) => {
        await openReservation(page, id);

        // The remark: the details come back with it
        const remark = `Browser test ${Date.now()}`;
        let reloaded;
        await page.click('#modal-content-ajax [data-url$="/edit/remark"]');
        await page.waitFor('#modal-content-ajax textarea[name$="[remark]"]');
        await page.fill('#modal-content-ajax textarea[name$="[remark]"]', remark);
        await page.click('#modal-content-ajax #reservation-edit-save');
        await detailsShowing(page, remark);

        // An extra price: the details come back on their prices
        await page.click('#modal-content-ajax a[href="#prices"]');
        await page.waitFor('#prices.active');
        const extra = '#reservation-price-misc-options form[id^="update-misc-price-"] input[type="checkbox"]';
        const checked = await page.evaluate((sel) => document.querySelector(sel).checked, extra);
        reloaded = await nextDialogContent(page);
        await page.click(extra);
        await reloaded();
        await page.waitFor('#prices.active');
        assert.equal(await page.evaluate((sel) => document.querySelector(sel).checked, extra), !checked);

        // One night instead of two; the plan follows
        await openChange(page, id);
        const end = addDays(free.from, 1);
        await page.fill('#end', end);
        reloaded = await nextDialogContent(page);
        const table = await nextTable(page);
        await page.click('#modalCenter #reservation-edit-save');
        await reloaded();
        await table();
        await savedAndBack(page, id);
        await detailsShowing(page, germanDate(end));
        assert.ok(await page.count(barOf(id)) > 0);
    });
});

uiTest('the status of a reservation changes at its badge, and the plan shows it again', page, async (page) => {
    await withReservation(page, {}, async ({ id }) => {
        await openReservation(page, id);
        const badge = '#modal-content-ajax .reservation-status-toggle .status-badge';
        const before = (await page.text(badge)).trim();

        // The badge opens the statuses, the current one marked; another is saved at once
        await page.click('#modal-content-ajax .reservation-status-toggle');
        await page.waitFor('#modal-content-ajax .reservation-status-option');
        assert.equal(await page.text('#modal-content-ajax .reservation-status-option[aria-current="true"]').then((text) => text.trim()), before);
        const next = await page.evaluate(() => [...document.querySelectorAll('#modal-content-ajax .reservation-status-option[aria-current="false"]')]
            .find((option) => option.getClientRects().length)?.textContent.trim());
        assert.ok(next, 'no other status to pick');
        const table = await nextTable(page);
        await page.click('#modal-content-ajax .reservation-status-option[aria-current="false"]');
        await page.waitFor(`() => document.querySelector(${JSON.stringify(badge)})?.textContent.trim() === ${JSON.stringify(next)}`,
            { message: `the badge does not show ${next}` });
        await table();
        assert.ok(await page.count(details) > 0, 'the details are gone');

        // The change of period and room asks for no status any more
        await openChange(page, id);
        assert.equal(await page.count('#modal-content-ajax select[name="status"]'), 0, 'the change still asks for a status');
        await page.click(backToDetails);
        await page.waitFor(details);
    });
});

uiTest('a reservation moves to another room from its dialog', page, async (page) => {
    await withReservation(page, { days: 2 }, async ({ id, free }) => {
        await openReservation(page, id);
        await openChange(page, id);
        await page.click('#modal-content-ajax #selectedAppartments .btn-secondary');
        await page.waitFor('#available-appartments .list-group-item');

        // On other days the room booked is free as well, and opens its own guests and status in
        // the list, not the ones of the booking above it
        const booked = free.rooms[0];
        const period = await page.evaluate(() => [document.getElementById('from').value, document.getElementById('end').value]);
        const setPeriod = async ([from, end]) => {
            await page.evaluate((from) => { document.getElementById('from').value = from; }, from);
            await page.evaluate(() => { document.getElementById('available-appartments').replaceChildren(); });
            await page.fill('#end', end);
            await page.waitFor('#available-appartments .list-group-item');
        };
        const year = new Date().getFullYear() + 1;
        await setPeriod([`${year}-05-11`, `${year}-05-12`]);
        assert.equal(await page.count(freeRoom(booked)), 1, 'the room booked is not free next year');
        await page.click(`${freeRoom(booked)} > a`);
        await page.waitFor(`${freeRoom(booked)} [data-room-options]:not(.d-none)`, { message: 'the room booked did not open its options in the list' });
        await setPeriod(period);

        const other = await page.evaluate((booked) => [...document.querySelectorAll('#available-appartments button[data-appartment-id]')]
            .map((button) => button.dataset.appartmentId).find((room) => room !== booked), booked);
        assert.ok(other, 'no other free room');
        await page.click(`${freeRoom(other)} > a`);
        const reloaded = await nextDialogContent(page);
        const table = await nextTable(page);
        await page.click(`${freeRoom(other)} .btn-primary`);
        await reloaded();
        await table();
        await savedAndBack(page, id);
        assert.ok(await page.count(`.table-reservation tr[data-appartment="${other}"] [data-reservation-id="${id}"]`) > 0, 'the plan does not show it in the other room');
    });
});

uiTest('the booker is swapped for a guest added on the way, edited, and put in the room', page, async (page) => {
    const lastname = `Browsertest${Date.now()}`;
    await withReservation(page, {}, async ({ id }) => {
        await openReservation(page, id);
        const bookerMenu = '#modal-content-ajax .dropdown:has([data-tab="booker"]) > .dropdown-toggle';

        // A new guest becomes the booker; the plan shows the name
        await page.click(bookerMenu);
        await page.click('#modal-content-ajax .dropdown-menu.show [data-action$="#changeGuest"][data-tab="booker"]');
        await page.waitFor('#modal-content-ajax #lastname');
        await page.click('#modal-content-ajax .btn-secondary > .fa-plus');
        await page.waitFor('#customer-selection [name^="lastname-"]');
        await page.fill('#customer-selection [name^="firstname-"]', 'Anna');
        await page.fill('#customer-selection [name^="lastname-"]', lastname);
        let table = await nextTable(page);
        await page.click('#customer-selection [type="submit"]');
        await detailsShowing(page, lastname);
        await table();
        assert.ok((await page.text(barOf(id))).includes(lastname), 'the plan does not show the new booker');

        // Edited from the same menu
        await page.click(bookerMenu);
        await page.click('#modal-content-ajax .dropdown-menu.show [data-url$="/reservation/edit/customer/edit"]');
        await page.waitFor('#modal-content-ajax [name^="firstname-"]');
        await page.fill('#modal-content-ajax [name^="firstname-"]', 'Berta');
        await page.click('#createNewCustomerFooter [type="submit"]');
        await detailsShowing(page, 'Berta');

        // In the room instead of the guest of the sample data
        await page.click('#modal-content-ajax a[href="#guests"]');
        await page.waitFor('#guests.active');
        assert.equal(await page.count('#guests .list-group-item'), 1);
        let reloaded = await nextDialogContent(page);
        await page.click('#guests .list-group-item .btn-icon.text-danger');
        await confirmDeletePopover(page);
        await reloaded();
        await page.waitFor(() => document.querySelector('#guests.active') && document.querySelectorAll('#guests .list-group-item').length === 0);
        await page.waitFor(() => document.querySelector('.popover') === null);
        await page.click('#guests .btn-secondary');
        await page.waitFor('#modal-content-ajax #lastname');
        await page.fill('#lastname', lastname);
        await page.waitFor('#customers .list-group-item');
        await page.click('#customers .list-group-item');
        await page.waitFor(() => document.querySelector('#guests.active') && document.querySelectorAll('#guests .list-group-item').length === 1);
        assert.ok((await page.text('#guests')).includes(lastname));
        assert.ok((await dialogText(page)).includes('Berta'));
    });
    await deleteGuest(page, lastname);
});
