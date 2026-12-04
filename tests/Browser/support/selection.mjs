// The reservations a document or an invoice is for, picked in the dialog: the selection, the
// search by period or by guest, and taking one out again.
import { byText, controllersOf, waitForDialog } from './app.mjs';
import { germanDate } from './plan.mjs';

const pressWith = (page, tap) => (selector) => (tap ? page.tap(selector) : page.click(selector));

/** The content of the dialog is there with its controllers */
export async function contentReady(page) {
    await waitForDialog(page);
    await controllersOf(page, '#modal-content-ajax > [data-controller]');
}

/** The selection shows `count` reservations */
export async function selectionOf(page, count) {
    await page.waitFor(`() => document.querySelectorAll('#modal-content-ajax [data-reservation-key]').length === ${count}`,
        { message: `the selection does not show ${count} reservations` });
    await contentReady(page);
}

/** The reservations selected, by the day they start (in the order listed) */
export function selectedDays(page) {
    return page.evaluate(() => [...document.querySelectorAll('#modal-content-ajax li:has([data-reservation-key])')]
        .map((li) => li.textContent.match(/\d{2}\.\d{2}\.\d{4}/)[0]));
}

/** "Add another reservation" (the link to the search ends in `path`) */
export async function addAnother(page, path, { tap = false } = {}) {
    await pressWith(page, tap)(`#modal-content-ajax .modal-footer [data-url$="${path}"]`);
    await page.waitFor('#modal-content-ajax #filter-reservations-period');
    await contentReady(page);
}

/** Finds `reservation` by its period and picks it */
export async function pickByPeriod(page, reservation, { tap = false } = {}) {
    await page.fill('#modal-content-ajax #from', reservation.free.from);
    await page.fill('#modal-content-ajax #end', reservation.free.to);
    await pressWith(page, tap)(`#container-filter-reservations-result [data-reservation-id="${reservation.id}"]`);
}

/**
 * Lists the reservations of the guests named Mustermann and picks the one with `id`, or without
 * the first one that is not `except`; resolves with the id picked.
 */
export async function pickByGuest(page, { id = null, except = null, tap = false } = {}) {
    const press = pressWith(page, tap);
    await press('#modal-content-ajax #button-filter-customer');
    await page.waitFor('#modal-content-ajax #container-filter-reservations-customer #lastname');
    await page.fill('#modal-content-ajax #lastname', 'Mustermann');
    await press('#modal-content-ajax #filter-reservations-customer-name [type="submit"]');
    const hit = id !== null
        ? `#container-filter-reservations-result [data-reservation-id="${id}"]`
        : `#container-filter-reservations-result [data-reservation-id]:not([data-reservation-id="${except}"])`;
    await page.waitFor(hit);
    const picked = await page.attribute(hit, 'data-reservation-id');
    await press(hit);

    return picked;
}

/** Takes the reservation starting on `day` out of the selection */
export async function remove(page, day, { tap = false } = {}) {
    const item = await byText(page, '#modal-content-ajax li:has([data-reservation-key])', germanDate(day));
    await pressWith(page, tap)(`${item} [data-reservation-key]`);
}
