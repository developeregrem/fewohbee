// The reservation plan with a mouse: paging, opening a reservation, selecting free days,
// the week view and the dialogs of its toolbar (reservations_controller.js).
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, closeDialog, signedInPage, uiTest, waitForDialog } from './support/app.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

/**
 * The plan as on a first visit: views and settings the plan remembers in the browser are reset.
 * The period shown is remembered by the server, so a test that changes it changes it back.
 */
async function openPlan(page) {
    await page.evaluate(() => localStorage.clear());
    await page.goto(`${baseUrl}/reservation/`);
    await page.waitFor('.table-reservation tbody tr[data-appartment] .td-empty');
}

/** The start day in the toolbar: it changes at once, the table follows with the response */
function startDay(page) {
    return page.evaluate(() => document.getElementById('start').value);
}

uiTest('the plan shows the rooms with their reservations', page, async (page) => {
    await openPlan(page);

    assert.ok(await page.count('.table-reservation tbody tr[data-appartment]') > 0, 'no rooms');
    assert.ok(await page.count('.table-reservation .reservation-inner') > 0, 'no reservations');
});

/** The first day of the table shown: the old table holds the new start day as its last day */
const firstDay = `document.querySelector('.table-reservation thead th[data-day]')?.dataset.day`;

uiTest('the arrows page by the number of days shown', page, async (page) => {
    await openPlan(page);
    const before = await startDay(page);
    const days = Number(await page.evaluate(() => document.getElementById('interval').value));

    await page.click('.js-shift-date[data-direction="forward"]');
    await page.waitFor(`() => document.getElementById('start').value !== ${JSON.stringify(before)}`);
    const expected = new Date(`${before}T12:00:00Z`);
    expected.setUTCDate(expected.getUTCDate() + days);
    assert.equal(await startDay(page), expected.toISOString().slice(0, 10));
    await page.waitFor(`() => ${firstDay} === ${JSON.stringify(expected.toISOString().slice(0, 10))}`);

    // Back again, until the table has arrived: the server remembers the period for the next visit
    await page.click('.js-shift-date[data-direction="backward"]');
    await page.waitFor(`() => document.getElementById('start').value === ${JSON.stringify(before)}`);
    await page.waitFor(`() => ${firstDay} === ${JSON.stringify(before)}`);
});

/** 2026-12-03 as the German interface prints it */
function germanDate(isoDay) {
    const [year, month, day] = isoDay.split('-');

    return `${day}.${month}.${year}`;
}

uiTest('a click on a reservation opens it', page, async (page) => {
    await openPlan(page);
    // The bar reads "Lastname, Firstname"
    const lastname = (await page.text('.table-reservation .reservation-inner')).split(',')[0].trim();

    await page.click('.table-reservation .reservation-inner');
    await waitForDialog(page);

    assert.ok((await page.text('#modal-content-ajax')).includes(lastname), `the dialog does not name ${lastname}`);
    await closeDialog(page);
});

uiTest('dragging over free days of a room selects them for a new reservation', page, async (page) => {
    await openPlan(page);
    // Four free days in a row of one room (eight half-day cells), marked for the drag
    const found = await page.evaluate(() => {
        for (const row of document.querySelectorAll('.table-reservation tbody tr[data-appartment]')) {
            const cells = [...row.querySelectorAll('.td-empty')];
            for (let i = 0; i + 8 < cells.length; i++) {
                const run = cells.slice(i, i + 8);
                const consecutive = run.every((cell, index) => index === 0 || cell.previousElementSibling === run[index - 1]);
                if (consecutive) {
                    run[1].dataset.dragFrom = '';
                    run[6].dataset.dragTo = '';
                    return { room: row.dataset.appartment, from: run[1].dataset.day, to: run[6].dataset.day };
                }
            }
        }
        return null;
    });
    assert.ok(found, 'no room with four free days in a row');

    await page.drag('[data-drag-from]', '[data-drag-to]');
    await waitForDialog(page);

    // The room with the period dragged over, ready to add
    const dialog = await page.text('#modal-content-ajax');
    assert.ok(dialog.includes(`${germanDate(found.from)} – ${germanDate(found.to)}`), `the dialog does not show ${found.from} – ${found.to}`);
    await closeDialog(page);
});

uiTest('the week view fills the window with whole weeks and is left by its own button', page, async (page) => {
    await openPlan(page);

    await page.click('[data-reservations-week-toggle]');
    await page.waitFor(() => document.body.classList.contains('reservations-week-fit'));
    // The table is loaded again for the fitted span: whole weeks from a Monday
    await page.waitFor(() => {
        const days = [...new Set([...document.querySelectorAll('.table-reservation thead th[data-day]')].map((th) => th.dataset.day))];
        return days.length > 0 && days.length % 7 === 0 && new Date(`${days[0]}T12:00:00Z`).getUTCDay() === 1;
    }, { message: 'the table does not show whole weeks' });

    // Its buttons appear while the mouse moves
    await page.mouse('mouseMoved', 700, 400);
    await page.mouse('mouseMoved', 720, 420);
    await page.click('[data-reservations-week-close]');
    await page.waitFor(() => !document.body.classList.contains('reservations-week-fit'));
    await page.waitFor('[data-reservations-week-toggle][aria-pressed="false"]');
});

uiTest('"add reservation" asks for period and room', page, async (page) => {
    await openPlan(page);

    await page.click('.fab-add-inline');
    await waitForDialog(page);

    assert.ok(await page.count('#modal-content-ajax input[type="date"]') >= 2, 'no period fields');
    await closeDialog(page);
});

uiTest('the lock opens the list of room blocks', page, async (page) => {
    await openPlan(page);

    await page.click('[data-action="click->reservations#openBlockListAction"]');
    await waitForDialog(page);

    await closeDialog(page);
});
