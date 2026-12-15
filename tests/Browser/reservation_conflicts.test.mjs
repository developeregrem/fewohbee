// Conflicts with a mouse: stays an import could not place, listed in a dialog of their own from the
// plan's conflict button or the notifications on any page. Resolved, a stay is back in the plan;
// ignored, it leaves the list. The conflicts are made in the database (support/database.mjs),
// the reservations they come from through the plan.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, bellCount, closeDialog, controllersOf, openFromBell, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { clearConflicts, markConflicts } from './support/database.mjs';
import { nextTable, openPlan } from './support/plan.mjs';
import { barOf, createReservation, deleteReservation } from './support/reservation.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const resolveButton = (id) => `[data-url$="/conflicts/${id}/resolve"]`;
const resolveOf = (id) => `#modal-content-ajax ${resolveButton(id)}`;
const lineOf = (id) => `#modal-content-ajax li:has(${resolveButton(id)})`;
const ignoreOf = (id) => `${lineOf(id)} [data-popover="delete"]`;

/** The number on the plan's conflict button, 0 without it */
const planConflicts = (page) => page.evaluate(() => {
    const button = document.querySelector('[data-conflict-button]');
    return !button || button.classList.contains('d-none') ? 0 : Number(button.querySelector('[data-conflict-count-badge]').textContent);
});

/** The list of conflicts in the dialog, ready for clicks */
async function conflictsReady(page) {
    await waitForDialog(page);
    await controllersOf(page, '#modal-content-ajax .modal-body');
}

/** Makes ordinary reservations of them again and deletes them in the plan */
async function cleanUp(page, ids) {
    clearConflicts(ids);
    await openPlan(page);
    for (const id of ids) {
        if (await page.count(barOf(id)) > 0) {
            await deleteReservation(page, id);
        }
    }
}

uiTest('a conflict stays while the other stay is there; resolved it is back in the plan', page, async (page) => {
    const other = await createReservation(page);
    const conflict = await createReservation(page);
    try {
        markConflicts([conflict.id], { clashWith: other.id });
        await openPlan(page);
        assert.equal(await page.count(barOf(conflict.id)), 0, 'a conflict is in the plan');
        const conflicts = await planConflicts(page);
        await page.click('[data-conflict-button]');
        await conflictsReady(page);

        // Not while the other reservation has the room on these days: the dialog says so
        await page.click(resolveOf(conflict.id));
        await page.waitFor('#modal-content-ajax #flash-message-overlay .alert');
        assert.equal(await page.count(lineOf(conflict.id)), 1);
        await closeDialog(page);

        await deleteReservation(page, other.id);
        await page.click('[data-conflict-button]');
        await conflictsReady(page);
        const reloaded = await nextTable(page);
        await page.click(resolveOf(conflict.id));
        await page.waitForHidden(lineOf(conflict.id), { message: 'the resolved conflict is still listed' });
        await reloaded();
        assert.equal(await page.count(barOf(conflict.id)), 1, 'the resolved stay is not in the plan');
        assert.equal(await planConflicts(page), conflicts - 1);
        await closeDialog(page);
    } finally {
        await cleanUp(page, [other.id, conflict.id]);
    }
});

uiTest('from the notifications on another page conflicts are ignored and resolved one after the other', page, async (page) => {
    const first = await createReservation(page);
    const second = await createReservation(page);
    try {
        markConflicts([first.id, second.id]);
        await page.goto(`${baseUrl}/customers/`);
        const before = await page.evaluate(bellCount);
        await openFromBell(page, '/reservation/conflicts');

        const ignore = ignoreOf(first.id);
        // Leave time to click the confirmation while its opening animation is still running.
        await page.evaluate((selector) => {
            document.querySelector(selector).addEventListener('inserted.bs.popover', ({ currentTarget }) => {
                document.getElementById(currentTarget.getAttribute('aria-describedby')).style.transitionDuration = '2s';
            }, { once: true });
        }, ignore);
        await page.click(ignore);
        await page.click(`form[action$="/conflicts/${first.id}/ignore"] .popover-delete`);
        await page.waitForHidden(lineOf(first.id), { message: 'the ignored conflict is still listed' });
        await conflictsReady(page);
        // The confirmation fades out over the new list; a click on it then goes nowhere
        await page.waitFor(() => document.querySelector('.popover') === null, { message: 'the confirmation is still there' });
        await page.click(resolveOf(second.id));
        await page.waitForHidden(lineOf(second.id), { message: 'the resolved conflict is still listed' });

        // The bell counts them no more
        await page.waitFor(`() => (${bellCount})() === ${before - 2}`, { message: 'the bell still counts the conflicts' });
        await closeDialog(page);
    } finally {
        await cleanUp(page, [first.id, second.id]);
    }
});
