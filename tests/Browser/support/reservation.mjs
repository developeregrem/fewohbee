// Reservations for tests of their dialog: made through the steps of a new reservation, opened from
// the plan, and deleted again; and a guest made on the way, deleted from the list of guests.
import assert from 'node:assert/strict';
import { baseUrl, closeDialog, confirmDeletePopover, controllersLoaded, dialogClosed, waitForDialog } from './app.mjs';
import { markFreeBlock, nextTable, openPlan, reservationIds } from './plan.mjs';

/**
 * Selects `days` free days of a room in the plan, from `earliest` on if given (see
 * markFreeBlock()), and makes them a reservation for the guest of the sample data. Resolves with
 * its id and the days once the plan shows it.
 */
export async function createReservation(page, { days = 3, earliest = null } = {}) {
    await openPlan(page);
    const free = await markFreeBlock(page, { days, earliest });
    assert.ok(free, `no room with ${days} free days in a row`);
    const before = await reservationIds(page);
    await page.drag('[data-select-from]', '[data-select-to]');
    await waitForDialog(page);
    await page.click('#modalCenter .modal-footer [data-url$="/reservation/select/customer"]');
    await page.waitFor('#modal-content-ajax #lastname');
    await page.fill('#lastname', 'Mustermann');
    await page.waitFor('#customers .list-group-item');
    await page.click('#customers .list-group-item');
    await page.waitFor('#newReservationPreview');

    const reloaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await page.click('#newReservationPreview .btn-primary');
    await reloaded;
    await page.waitFor('.table-reservation tbody tr[data-appartment]');
    const created = (await reservationIds(page)).filter((id) => !before.includes(id));
    assert.equal(created.length, 1, `the plan shows ${created.length} new reservations`);

    return { id: created[0], free };
}

/** The reservation's bar in the plan */
export const barOf = (id) => `.table-reservation [data-reservation-id="${id}"]`;

/** Opens a reservation of the plan in its dialog */
export async function openReservation(page, id) {
    // The summary of a bar stays while the mouse rests on it (e.g. where the last delete was
    // confirmed) and can cover the bar to open: the mouse moves off the plan first
    await page.mouse('mouseMoved', 0, 0);
    await page.waitFor('() => !document.querySelector(".popover.reservation-bar-popover")',
        { message: 'a summary of the plan stays open' });
    await page.click(barOf(id));
    await waitForDialog(page);
    await detailsReady(page);
}

/**
 * The details of a reservation are in the dialog with their controllers (reservation-dialog and
 * correspondence, loaded on first use; before, their buttons do nothing).
 */
export async function detailsReady(page) {
    await page.waitFor('#modal-content-ajax [data-reservation-delete]');
    await controllersLoaded(page, 'reservation-dialog', 'correspondence');
}

/** The dialog opens by itself (a link to the plan) with the details of this reservation */
export async function showsReservation(page, id) {
    await waitForDialog(page);
    await detailsReady(page);
    await page.waitFor(`#modal-content-ajax [data-url$="/reservation/edit/${id}"]`, { message: `the dialog does not show reservation ${id}` });
}

/** The link of a page of the dialog back to the details */
export const backToDetails = '#modal-content-ajax .modal-footer [data-action="click->reservation-dialog#back"]';

/**
 * Makes a reservation (see createReservation()), hands it to `fn` and deletes it again, also when
 * `fn` fails: then with the failure of `fn`, not one of deleting.
 */
export async function withReservation(page, options, fn) {
    const reservation = await createReservation(page, options);
    let failure = null;
    try {
        await fn(reservation);
    } catch (error) {
        failure = error;
        throw error;
    } finally {
        try {
            await deleteReservation(page, reservation.id);
        } catch (cleanup) {
            if (!failure) {
                throw cleanup;
            }
        }
    }
}

/** Deletes a reservation from its details; the plan follows without reloading the page */
export async function deleteReservation(page, id) {
    if (await page.count('#modalCenter.show [data-reservation-delete]') === 0) {
        if (await page.count('#modalCenter.show') > 0) {
            await closeDialog(page);
        }
        await openReservation(page, id);
    }
    await detailsReady(page);
    const reloaded = await nextTable(page);
    await page.click('#modalCenter [data-reservation-delete]');
    await confirmDeletePopover(page);
    await reloaded();
    await dialogClosed(page);
    assert.equal(await page.count(barOf(id)), 0);
}

/** Deletes a guest from its dialog in the list of guests */
export async function deleteGuest(page, lastname) {
    await page.goto(`${baseUrl}/customers/`);
    await page.fill('#search', lastname);
    await page.waitFor(`() => [...document.querySelectorAll('[data-row-link-target="link"]')].length === 1
        && document.querySelector('[data-row-link-target="link"]').textContent.includes(${JSON.stringify(lastname)})`);
    await page.click('[data-row-link-target="link"]');
    await waitForDialog(page);
    await page.click('#modal-content-ajax #boxDefault .btn-danger');
    await page.waitFor('#modal-content-ajax #boxDelete:not(.d-none)');
    const reloaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await page.click('#modal-content-ajax #boxDelete .btn-danger');
    await reloaded;
    await page.fill('#search', lastname);
    await page.waitFor(() => document.querySelectorAll('[data-row-link-target="link"]').length === 0);
}

/**
 * Marks the dialog's content; the returned function waits for the content that replaces it
 * (the same dialog loaded again looks alike).
 */
export async function nextDialogContent(page) {
    await page.evaluate(() => { document.querySelector('#modal-content-ajax > *').dataset.browserTestOld = ''; });
    return () => page.waitFor(() => {
        const first = document.querySelector('#modal-content-ajax > *');
        return first !== null && first.dataset.browserTestOld === undefined && !document.querySelector('#modal-content-ajax .spinner-border');
    }, { message: 'the dialog was not loaded again' });
}
