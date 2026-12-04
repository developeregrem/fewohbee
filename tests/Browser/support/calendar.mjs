// Calendar entries of the plan and the dialogs of the notifications: an entry for today made and
// opened from the day's header, and what the bell lists.
import { byText, controllersOf, dialogClosed, waitForDialog } from './app.mjs';
import { nextTable } from './plan.mjs';

/** Today as the server counts reminders: the date in UTC */
export const today = () => new Date().toISOString().slice(0, 10);

/** Today's header in the plan's table */
export const todayHeader = () => `.table-reservation thead tr.table-days th[data-day="${today()}"]`;

const pressWith = (page, tap) => (selector) => (tap ? page.tap(selector) : page.click(selector));

/**
 * Makes an entry for today in `calendar` from the plan, which is open: a day without anything
 * leads straight to the form, else its popover has the link. Resolves once the plan shows it.
 */
export async function newEntryToday(page, { calendar, title, tap = false }) {
    const press = pressWith(page, tap);
    const direct = `${todayHeader()} > a.js-calendar-entry-link`;
    if (await page.count(direct) > 0) {
        await press(direct);
    } else {
        await press(todayHeader());
        await press('.popover a.js-calendar-entry-link[href*="/calendar-entry/new"]');
    }
    await waitForDialog(page);
    await controllersOf(page, '#modal-content-ajax .modal-body');
    await page.evaluate((name) => {
        const select = document.querySelector('#modal-content-ajax [name="calendar_entry[calendar]"]');
        select.value = [...select.options].find((option) => option.textContent.trim() === name).value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }, calendar);
    await page.fill('#modal-content-ajax [name="calendar_entry[title]"]', title);
    const saved = await nextTable(page);
    await press('#modal-content-ajax [type="submit"]');
    await dialogClosed(page);
    await saved();
}

/** Opens today's entry with `title` from the popover of the day's header */
export async function openEntry(page, title, { tap = false } = {}) {
    const press = pressWith(page, tap);
    await press(todayHeader());
    await press(await byText(page, '.popover .js-calendar-entry-link', title));
    await waitForDialog(page);
    await controllersOf(page, '#modal-content-ajax .modal-body');
}
