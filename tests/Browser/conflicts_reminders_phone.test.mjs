// Conflicts and reminders on a phone, by taps: a conflict resolved from the plan's button is back
// in the plan, a reminder made from today's header is confirmed from the bell.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import {
    addListEntry, byText, closeDialog, controllersOf, deleteListEntry, openFromBell, signedInPage, uiTest, waitForDialog,
} from './support/app.mjs';
import { newEntryToday } from './support/calendar.mjs';
import { clearConflicts, markConflicts } from './support/database.mjs';
import { nextTable, openPlan } from './support/plan.mjs';
import { barOf } from './support/reservation.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 390, height: 844, touch: true });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

uiTest('a conflict is resolved by taps and is back in the plan', page, async (page) => {
    await openPlan(page);
    const id = await page.evaluate(() => document.querySelector('.table-reservation .reservation-inner[data-reservation-id]')?.dataset.reservationId);
    assert.ok(id, 'no reservation in the plan');
    markConflicts([id]);
    try {
        await openPlan(page);
        assert.equal(await page.count(barOf(id)), 0, 'a conflict is in the plan');
        await page.tap('[data-conflict-button]');
        await waitForDialog(page);
        await controllersOf(page, '#modal-content-ajax .modal-body');
        const resolve = `#modal-content-ajax [data-url$="/conflicts/${id}/resolve"]`;
        const reloaded = await nextTable(page);
        await page.tap(resolve);
        await page.waitForHidden(resolve, { message: 'the resolved conflict is still listed' });
        await reloaded();
        assert.equal(await page.count(barOf(id)), 1, 'the resolved stay is not in the plan');
        await closeDialog(page);
    } finally {
        clearConflicts([id]);
    }
});

uiTest('a reminder made from today\'s header is confirmed by taps from the bell', page, async (page) => {
    const calendar = `Browser test ${Date.now()}`;
    const title = `Reminder ${Date.now()}`;
    await addListEntry(page, { list: '/settings/calendars', field: 'calendar[name]', value: calendar, check: ['calendar[requiresConfirmation]'] });
    try {
        await openPlan(page);
        await newEntryToday(page, { calendar, title, tap: true });
        await openFromBell(page, '/reservation/calendar-reminder', { tap: true });
        const reminder = await byText(page, '#modal-content-ajax li', title);
        await page.tap(`${reminder} [data-url$="/confirm"]`);
        await page.waitForHidden(reminder, { message: 'the confirmed reminder is still listed' });
        await closeDialog(page);
    } finally {
        await deleteListEntry(page, { list: '/settings/calendars', text: calendar });
    }
});
