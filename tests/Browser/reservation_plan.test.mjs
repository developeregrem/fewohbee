// The reservation plan with a mouse: paging, opening a reservation, selecting free days,
// the week view and the dialogs of its toolbar (reservations_controller.js).
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, closeDialog, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { arrivalDayHalves, firstDay, germanDate, markFreeBlock, openPlan, shownDays, tableSwitched } from './support/plan.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

/** The start day in the toolbar: it changes at once, the table follows with the response */
function startDay(page) {
    return page.evaluate(() => document.getElementById('start').value);
}

uiTest('the plan shows the rooms with their reservations', page, async (page) => {
    await openPlan(page);

    assert.ok(await page.count('.table-reservation tbody tr[data-appartment]') > 0, 'no rooms');
    assert.ok(await page.count('.table-reservation .reservation-inner') > 0, 'no reservations');
});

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
    const free = await markFreeBlock(page, { days: 4 });
    assert.ok(free, 'no room with four free days in a row');

    await page.drag('[data-select-from]', '[data-select-to]');
    await waitForDialog(page);

    // The room with the period dragged over, ready to add
    const dialog = await page.text('#modal-content-ajax');
    assert.ok(dialog.includes(`${germanDate(free.from)} – ${germanDate(free.to)}`), `the dialog does not show ${free.from} – ${free.to}`);
    await closeDialog(page);
});

uiTest('dragging across rooms selects the same days in each of them', page, async (page) => {
    await openPlan(page);
    const free = await markFreeBlock(page, { days: 3, rooms: 2 });
    assert.ok(free, 'no two neighbouring rooms with the same three free days');

    await page.drag('[data-select-from]', '[data-select-to]');
    await waitForDialog(page);

    const period = `${germanDate(free.from)} – ${germanDate(free.to)}`;
    const dialog = await page.text('#modal-content-ajax');
    assert.equal(dialog.split(period).length - 1, 2, `the dialog does not show ${period} for both rooms`);
    await closeDialog(page);
});

const addDays = (iso, days) => new Date(Date.parse(`${iso}T12:00:00Z`) + days * 86400000).toISOString().slice(0, 10);

/** The week view's table has arrived: whole weeks from a Monday */
async function weekViewShown(page) {
    await page.waitFor(() => document.body.classList.contains('reservations-week-fit'));
    await tableSwitched(page);
    await page.waitFor(() => {
        const days = [...new Set([...document.querySelectorAll('.table-reservation thead tr.table-days th[data-day]')].map((th) => th.dataset.day))];
        return days.length > 0 && days.length % 7 === 0 && new Date(`${days[0]}T12:00:00Z`).getUTCDay() === 1;
    }, { message: 'the table does not show whole weeks from a Monday' });
}

/**
 * Back in the normal view with its day count of before. Waits for its table: that request takes
 * the day count back to the server, which keeps it for the next visit
 */
async function normalViewShown(page, interval) {
    await page.waitFor(() => !document.body.classList.contains('reservations-week-fit'));
    await tableSwitched(page);
    await page.waitFor('[data-reservations-week-toggle][aria-pressed="false"]');
    assert.equal(await page.evaluate(() => document.getElementById('interval').value), interval);
    assert.equal((await shownDays(page)).length, Number(interval) + 1);
}

uiTest('the week view fills the window with whole weeks and is left by its own button', page, async (page) => {
    await openPlan(page);
    const interval = await page.evaluate(() => document.getElementById('interval').value);

    await page.click('[data-reservations-week-toggle]');
    await weekViewShown(page);
    const weeks = (await shownDays(page)).length / 7;

    // A wider window takes more weeks, each day still with its weekday written out
    await page.setViewport({ width: 2560, height: 900 });
    try {
        await page.waitFor(`() => new Set([...document.querySelectorAll('.table-reservation thead tr.table-days th[data-day]')].map((th) => th.dataset.day)).size > ${weeks * 7}`, { message: 'the wider window shows no more weeks' });
        await weekViewShown(page);
    } finally {
        await page.setViewport({ width: 1440, height: 900 });
    }
    await page.waitFor(`() => new Set([...document.querySelectorAll('.table-reservation thead tr.table-days th[data-day]')].map((th) => th.dataset.day)).size === ${weeks * 7}`);

    // Its buttons appear while the mouse moves
    await page.mouse('mouseMoved', 700, 400);
    await page.mouse('mouseMoved', 720, 420);
    await page.click('[data-reservations-week-close]');
    await normalViewShown(page, interval);
});

uiTest('the week view pages by the weeks shown, with the arrow keys and its edge buttons', page, async (page) => {
    await openPlan(page);
    const interval = await page.evaluate(() => document.getElementById('interval').value);
    await page.click('[data-reservations-week-toggle]');
    await weekViewShown(page);
    const days = await shownDays(page);

    await page.press('ArrowRight');
    await page.waitFor(`() => ${firstDay} === ${JSON.stringify(addDays(days[0], days.length))}`);
    await page.mouse('mouseMoved', 700, 400);
    await page.mouse('mouseMoved', 720, 420);
    await page.click('[data-reservations-week-page="backward"]');
    await page.waitFor(`() => ${firstDay} === ${JSON.stringify(days[0])}`);
    await page.press('ArrowLeft');
    await page.waitFor(`() => ${firstDay} === ${JSON.stringify(addDays(days[0], -days.length))}`);
    await page.mouse('mouseMoved', 700, 400);
    await page.mouse('mouseMoved', 720, 420);
    await page.click('[data-reservations-week-page="forward"]');
    await page.waitFor(`() => ${firstDay} === ${JSON.stringify(days[0])}`);

    // Escape ends it
    await page.press('Escape');
    await normalViewShown(page, interval);
});

uiTest('the week view is open again on the next visit', page, async (page) => {
    await openPlan(page);
    const interval = await page.evaluate(() => document.getElementById('interval').value);
    await page.click('[data-reservations-week-toggle]');
    await weekViewShown(page);
    const days = await shownDays(page);

    await page.goto(`${baseUrl}/reservation/`);
    await weekViewShown(page);
    assert.deepEqual(await shownDays(page), days);

    await page.press('Escape');
    await normalViewShown(page, interval);
});

uiTest('the week icon of the annual calendar opens the table in the week view', page, async (page) => {
    await openPlan(page);
    const interval = await page.evaluate(() => document.getElementById('interval').value);
    await page.goto(`${baseUrl}/reservation/view/yearly`);
    try {
        await page.waitFor('[data-action~="click->reservations#openWeekViewFromYearlyAction"]');
        await page.click('[data-action~="click->reservations#openWeekViewFromYearlyAction"]');
        await weekViewShown(page);

        await page.press('Escape');
        await normalViewShown(page, interval);
    } finally {
        // The view is remembered by the server
        if (await page.count('[data-reservations-yearly="true"]') > 0) {
            await page.goto(`${baseUrl}/reservation/view/table`);
        }
    }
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

    await page.click('.reservations-toolbar-icons [data-url$="/reservation/blocks/"]');
    await waitForDialog(page);

    await closeDialog(page);
});

uiTest('paging quickly ends on the table of the last click', page, async (page) => {
    await openPlan(page);
    const before = await startDay(page);
    // Every table request is held, so the answers can arrive in the wrong order
    const held = [];
    const settled = new Set();
    const offPaused = page.on('Fetch.requestPaused', (request) => held.push(request));
    const offFinished = page.on('Network.loadingFinished', ({ requestId }) => settled.add(requestId));
    const offFailed = page.on('Network.loadingFailed', ({ requestId }) => settled.add(requestId));
    await page.send('Network.enable');
    await page.send('Fetch.enable', { patterns: [{ urlPattern: '*/reservation/table?*' }] });
    try {
        await page.click('.js-shift-date[data-direction="forward"]');
        await waitUntil(() => held.length === 1);
        await page.click('.js-shift-date[data-direction="forward"]');
        await waitUntil(() => held.length === 2);
        const last = await startDay(page);

        // The newer answer first, then the older one
        await page.send('Fetch.continueRequest', { requestId: held[1].requestId });
        await page.waitFor(`() => ${firstDay} === ${JSON.stringify(last)}`);
        await page.send('Fetch.continueRequest', { requestId: held[0].requestId }).catch(() => {});
        await waitUntil(() => settled.has(held[0].networkId));

        assert.equal(await page.evaluate(`${firstDay}`), last, 'an older table replaced the newer one');
    } finally {
        await page.send('Fetch.disable');
        offPaused();
        offFinished();
        offFailed();
    }

    // Back to where the other tests expect the plan: the server remembers the period
    await page.fill('#start', before);
    await page.waitFor(`() => ${firstDay} === ${JSON.stringify(before)}`);
});

/** Waits for a condition on this side of the browser */
async function waitUntil(condition, timeout = 10000) {
    const end = Date.now() + timeout;
    while (!condition()) {
        if (Date.now() > end) {
            throw new Error('Timed out waiting for the browser');
        }
        await new Promise((resolve) => setTimeout(resolve, 20));
    }
}

uiTest('in the annual calendar dragging over free days selects them for the room', page, async (page) => {
    // The view is remembered by the server: back to the table afterwards
    await page.goto(`${baseUrl}/reservation/view/yearly`);
    try {
        await page.waitFor('[data-reservations-yearly="true"] .reservation-yearly-parent');
        const free = await page.evaluate(() => {
            const cells = [...document.querySelectorAll('[data-reservations-yearly="true"] .reservation-yearly-parent')];
            const blocked = (cell) => {
                const reservation = cell.querySelector('.reservation-yearly');
                return reservation && !reservation.classList.contains('month-reservationstartend');
            };
            const next = (iso) => new Date(Date.parse(`${iso}T12:00:00Z`) + 86400000).toISOString().slice(0, 10);
            for (let i = 0; i + 2 < cells.length; i++) {
                const run = cells.slice(i, i + 3);
                if (run.every((cell) => !blocked(cell) && !cell.querySelector('.reservation-yearly'))
                    && next(run[0].dataset.day) === run[1].dataset.day && next(run[1].dataset.day) === run[2].dataset.day) {
                    run[0].dataset.selectFrom = '';
                    run[2].dataset.selectTo = '';
                    return { from: run[0].dataset.day, to: run[2].dataset.day };
                }
            }
            return null;
        });
        assert.ok(free, 'no three free days in a row');

        await page.drag('[data-select-from]', '[data-select-to]');
        await waitForDialog(page);

        assert.ok((await page.text('#modal-content-ajax')).includes(`${germanDate(free.from)} – ${germanDate(free.to)}`));
        await closeDialog(page);
    } finally {
        await page.goto(`${baseUrl}/reservation/view/table`);
    }
});

uiTest('the setting "calendar week" shows or hides the weeks of the annual calendar too', page, async (page) => {
    await page.evaluate(() => localStorage.clear());
    await page.goto(`${baseUrl}/reservation/view/yearly`);
    try {
        const weeks = '#calendar .month-week';
        const shownWeeks = () => page.evaluate((selector) => [...document.querySelectorAll(selector)].filter((cell) => cell.getClientRects().length > 0).length, weeks);
        // A line of a month without any stay: its height is the day's own, not the week's
        const lineHeight = () => page.evaluate(() => [...document.querySelectorAll('#calendar tbody tr')]
            .find((row) => !row.querySelector('.reservation-yearly'))?.getBoundingClientRect().height);
        await page.waitFor(weeks);
        assert.ok(await shownWeeks() > 0, 'no weeks shown by default');
        const height = await lineHeight();

        // Switched off by its label in the settings
        await page.click('.reservations-toolbar-icons [data-bs-target="#settingsModal"]');
        await page.waitFor('#settingsModal.show');
        await page.waitFor(() => getComputedStyle(document.getElementById('settingsModal')).opacity === '1');
        await page.click('label[for="show-week"]');
        assert.equal(await page.evaluate(() => document.getElementById('show-month').checked), true, 'the label switched the month');
        await page.waitFor(`() => [...document.querySelectorAll('${weeks}')].every((cell) => cell.getClientRects().length === 0)`,
            { message: 'the weeks stay' });
        assert.ok(Math.abs((await lineHeight()) - height) < 2, 'the lines of a month changed their height');
        await page.press('Escape');

        // Kept on the next visit
        await page.goto(`${baseUrl}/reservation/view/yearly`);
        await page.waitFor('#calendar.calendar-weeks-hidden');
        assert.equal(await shownWeeks(), 0, 'the weeks are back');
    } finally {
        await page.goto(`${baseUrl}/reservation/view/table`);
        await page.evaluate(() => localStorage.clear());
    }
});

uiTest('in the annual calendar a stay opens on its arrival day too, whose free half selects the day', page, async (page) => {
    await page.goto(`${baseUrl}/reservation/view/yearly`);
    try {
        await page.waitFor('[data-reservations-yearly="true"] .reservation-yearly-parent');
        const day = await arrivalDayHalves(page);
        assert.ok(day, 'no arrival day with a free half');

        await page.clickAt(day.stay);
        await waitForDialog(page);
        assert.equal(await page.count('#modal-content-ajax [data-reservation-delete]'), 1, 'not the reservation');
        await closeDialog(page);

        await page.clickAt(day.free);
        await waitForDialog(page);
        assert.ok(await page.count('#modal-content-ajax #selectedAppartments') === 1, 'not a new reservation');
        assert.ok((await page.text('#modal-content-ajax')).includes(germanDate(day.date)));
        await closeDialog(page);
    } finally {
        await page.goto(`${baseUrl}/reservation/view/table`);
    }
});

/**
 * Marks a reservation that can move a day later (the night after it is free) and returns its
 * id and the day it starts: the day header above its left edge.
 */
function markMovableReservation(page) {
    return page.evaluate(() => {
        for (const bar of document.querySelectorAll('.table-reservation .reservation-inner[draggable="true"]')) {
            const cell = bar.closest('td');
            const after = cell.nextElementSibling;
            if (!after?.classList.contains('td-empty') || !after.nextElementSibling?.classList.contains('td-empty')) {
                continue;
            }
            bar.dataset.moveThis = '';
            return { id: bar.dataset.reservationId };
        }
        return null;
    });
}

/** Page expression: the day a reservation starts in the table, the header above its left edge */
const startOf = (id) => `(() => {
    const bar = document.querySelector('.table-reservation .reservation-inner[data-reservation-id="${id}"]');
    if (!bar) return null;
    const left = bar.getBoundingClientRect().left + 2;
    return [...document.querySelectorAll('.table-reservation .table-days th[data-day]')]
        .find((th) => { const rect = th.getBoundingClientRect(); return left >= rect.left && left < rect.right; })?.dataset.day ?? null;
})()`;

/** Drops the marked reservation on `day` in its own row */
async function moveTo(page, id, day) {
    await page.centreOf(`.reservation-inner[data-reservation-id="${id}"]`);
    const target = await page.evaluate((id, day) => {
        const header = document.querySelector(`.table-reservation .table-days th[data-day="${day}"]`).getBoundingClientRect();
        const bar = document.querySelector(`.table-reservation .reservation-inner[data-reservation-id="${id}"]`).getBoundingClientRect();
        return { x: header.left + header.width / 2, y: bar.top + bar.height / 2 };
    }, id, day);
    await page.dragAndDrop(`.reservation-inner[data-reservation-id="${id}"]`, target);
}

uiTest('a reservation dragged a day later moves there', page, async (page) => {
    await openPlan(page);
    const movable = await markMovableReservation(page);
    assert.ok(movable, 'no reservation with a free night after it');
    const start = await page.evaluate(startOf(movable.id));
    const later = new Date(Date.parse(`${start}T12:00:00Z`) + 86400000).toISOString().slice(0, 10);

    await moveTo(page, movable.id, later);
    await page.waitFor('#flash-message-container .alert-success');
    await page.waitFor(`() => ${startOf(movable.id)} === ${JSON.stringify(later)}`, { message: 'the reservation did not move' });

    // And back, for the other tests
    await moveTo(page, movable.id, start);
    await page.waitFor(`() => ${startOf(movable.id)} === ${JSON.stringify(start)}`, { message: 'the reservation did not move back' });
});

uiTest('a reservation dropped onto another one stays and the plan says why', page, async (page) => {
    await openPlan(page);
    // Two reservations in different rooms of the same kind, as close to each other as there are:
    // both have to be on screen once the drag has scrolled to the one it takes
    const pair = await page.evaluate(() => {
        const bars = [...document.querySelectorAll('.table-reservation .reservation-inner[draggable="true"]')];
        const distance = (a, b) => {
            const [ra, rb] = [a.getBoundingClientRect(), b.getBoundingClientRect()];
            return Math.abs(ra.top - rb.top) + Math.abs(ra.left - rb.left);
        };
        let best = null;
        for (const moving of bars) {
            const row = moving.closest('tr');
            for (const other of bars) {
                if (other.closest('tr') !== row && other.closest('tr').dataset.eventSpace === row.dataset.eventSpace
                    && (!best || distance(moving, other) < best.distance)) {
                    best = { moving: moving.dataset.reservationId, other: other.dataset.reservationId, distance: distance(moving, other) };
                }
            }
        }
        return best;
    });
    assert.ok(pair, 'no two reservations in different rooms');
    const start = await page.evaluate(startOf(pair.moving));
    const occupied = await page.evaluate(startOf(pair.other));

    // Where to drop, measured after scrolling to the reservation taken, as dragAndDrop does
    await page.centreOf(`.reservation-inner[data-reservation-id="${pair.moving}"]`);
    const target = await page.evaluate((id, day) => {
        const header = document.querySelector(`.table-reservation .table-days th[data-day="${day}"]`).getBoundingClientRect();
        const bar = document.querySelector(`.table-reservation .reservation-inner[data-reservation-id="${id}"]`).getBoundingClientRect();
        return { x: header.left + header.width / 2, y: bar.top + bar.height / 2 };
    }, pair.other, occupied);
    assert.ok(await page.evaluate(({ x, y }) => x > 0 && y > 0 && x < innerWidth && y < innerHeight, target),
        'the occupied day is not on screen next to the reservation taken');
    await page.dragAndDrop(`.reservation-inner[data-reservation-id="${pair.moving}"]`, target);

    await page.waitFor('#flash-message-container .alert-warning');
    assert.equal(await page.evaluate(startOf(pair.moving)), start);
    assert.equal(await page.count('.reservation-dragging, .reservation-moving, .reservation-drop-target'), 0, 'drag state left behind');
});

uiTest('resting the mouse on a room or the annual view button does not switch the view', page, async (page) => {
    await openPlan(page);
    // A link Turbo would load ahead on hover sets the view in the session: the next visit would
    // open the annual calendar
    const requests = [];
    await page.send('Network.enable');
    const off = page.on('Network.requestWillBeSent', ({ request }) => requests.push(request.url));
    for (const selector of ['.table-reservation .room-label', '.view-switch a[href$="/view/yearly"]']) {
        const { x, y } = await page.centreOf(selector);
        await page.mouse('mouseMoved', x, y);
        await new Promise((resolve) => setTimeout(resolve, 600));
        await page.mouse('mouseMoved', 5, 5);
    }
    off();
    await page.send('Network.disable');
    assert.deepEqual(requests.filter((url) => url.includes('/view/')), [], 'a view link was loaded on hover');

    await openPlan(page);
    assert.equal(await page.count('[data-reservations-yearly="true"]'), 0, 'the plan opened in the annual view');
});
