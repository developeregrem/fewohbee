// Calendar entries to confirm with a mouse: a calendar that asks for confirmation reminds of
// today's entries in the notifications on any page; confirmed there, an entry leaves the list, and
// its dialog in the plan reopens, changes and deletes it. The calendar is made for the test and
// deleted again, its entries with it.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import {
    addListEntry, baseUrl, bellCount, byText, closeDialog, confirmDeletePopover, deleteListEntry, dialogClosed, openFromBell,
    signedInPage, uiTest,
} from './support/app.mjs';
import { newEntryToday, openEntry, todayHeader } from './support/calendar.mjs';
import { nextTable, openPlan } from './support/plan.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const reminders = '/reservation/calendar-reminder';

uiTest('a reminder is confirmed from the notifications on another page, and reopened, changed and deleted in the plan', page, async (page) => {
    const calendar = `Browser test ${Date.now()}`;
    const title = `Reminder ${Date.now()}`;
    await addListEntry(page, { list: '/settings/calendars', field: 'calendar[name]', value: calendar, check: ['calendar[requiresConfirmation]'] });
    try {
        await openPlan(page);
        await newEntryToday(page, { calendar, title });

        // Confirmed from the page of guests: it leaves the list, and the bell counts it no more
        await page.goto(`${baseUrl}/customers/`);
        const before = await page.evaluate(bellCount);
        await openFromBell(page, reminders);
        const reminder = await byText(page, '#modal-content-ajax li', title);
        await page.click(`${reminder} [data-url$="/confirm"]`);
        await page.waitForHidden(reminder, { message: 'the confirmed reminder is still listed' });
        await page.waitFor(`() => (${bellCount})() === ${before - 1}`, { message: 'the bell still counts the reminder' });
        await closeDialog(page);

        // Reopened in the plan, the bell lists it again
        await openPlan(page);
        await openEntry(page, title);
        const reopened = await nextTable(page);
        await page.click('#modal-content-ajax [data-url$="/unconfirm"]');
        await dialogClosed(page);
        await reopened();
        await openFromBell(page, reminders);
        await byText(page, '#modal-content-ajax li', title);
        await closeDialog(page);

        // A title too long: the server answers with the form, which says so; corrected, the plan
        // shows the new title
        await openEntry(page, title);
        await page.fill('#modal-content-ajax [name="calendar_entry[title]"]', 'x'.repeat(101));
        await page.click('#modal-content-ajax [type="submit"]');
        await page.waitFor('#modal-content-ajax .invalid-feedback');
        await page.fill('#modal-content-ajax [name="calendar_entry[title]"]', `${title} changed`);
        const saved = await nextTable(page);
        await page.click('#modal-content-ajax [type="submit"]');
        await dialogClosed(page);
        await saved();
        assert.ok((await page.attribute(todayHeader(), 'data-bs-content')).includes(`${title} changed`), 'the plan shows the old title');

        // Deleted from its dialog after confirming
        await openEntry(page, `${title} changed`);
        const deleted = await nextTable(page);
        await page.click('#modal-content-ajax .js-calendar-entry-delete');
        await confirmDeletePopover(page);
        await dialogClosed(page);
        await deleted();
        assert.ok(!(await page.attribute(todayHeader(), 'data-bs-content') ?? '').includes(title), 'the plan still shows the entry');
    } finally {
        await deleteListEntry(page, { list: '/settings/calendars', text: calendar });
    }
});
