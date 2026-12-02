// The reservation plan on a phone: the week view of one week, paged and closed by swiping, and
// swiping up in the normal view, which hands the rooms more and more of the screen.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, signedInPage, uiTest } from './support/app.mjs';
import { firstDay, openPlan, shownDays, tableSwitched } from './support/plan.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 390, height: 844, touch: true });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const body = (page, className) => page.evaluate((name) => document.body.classList.contains(name), className);

const addDays = (iso, days) => new Date(Date.parse(`${iso}T12:00:00Z`) + days * 86400000).toISOString().slice(0, 10);

async function openWeekView(page) {
    await page.tap('[data-reservations-week-toggle]');
    await page.waitFor(() => document.body.classList.contains('reservations-week-focus'));
    await tableSwitched(page);
    await page.waitFor(() => {
        const days = [...new Set([...document.querySelectorAll('.table-reservation thead tr.table-days th[data-day]')].map((th) => th.dataset.day))];
        return days.length === 7 && new Date(`${days[0]}T12:00:00Z`).getUTCDay() === 1;
    }, { message: 'the week view does not show one week from Monday' });
}

/**
 * Swiping up on the header ends the week view. Waits for the normal table: its request takes the
 * day count of before back to the server, which keeps it in the session for the next visit
 */
async function closeWeekView(page) {
    await page.swipe('.table-reservation thead', { dy: -200 });
    await page.waitFor(() => !document.body.classList.contains('reservations-week-focus'));
    await tableSwitched(page);
    await page.waitFor(() => document.querySelectorAll('.table-reservation thead tr.table-days th[data-day]').length > 7);
}

uiTest('the week button opens one week from Monday', page, async (page) => {
    await openPlan(page);
    const interval = await page.evaluate(() => document.getElementById('interval').value);

    await openWeekView(page);

    // Swiping up on the header ends it, with the day count of before
    await closeWeekView(page);
    assert.equal(await page.evaluate(() => document.getElementById('interval').value), interval);
});

uiTest('a sideways swipe pages the week view by a week', page, async (page) => {
    await openPlan(page);
    await openWeekView(page);
    const monday = (await shownDays(page))[0];

    await page.swipe('.table-reservation tbody', { dx: -200 });
    await page.waitFor(`() => ${firstDay} === ${JSON.stringify(addDays(monday, 7))}`);

    await page.swipe('.table-reservation tbody', { dx: 200 });
    await page.waitFor(`() => ${firstDay} === ${JSON.stringify(monday)}`);
    await closeWeekView(page);
});

uiTest('the week view is still open on the next visit', page, async (page) => {
    await openPlan(page);
    await openWeekView(page);

    await page.goto(`${baseUrl}/reservation/`);
    await page.waitFor(() => document.body.classList.contains('reservations-week-focus'));
    await tableSwitched(page);
    assert.equal((await shownDays(page)).length, 7);

    await closeWeekView(page);
});

uiTest('swiping up hides the navigation, then the filter row, then opens the week view', page, async (page) => {
    await openPlan(page);

    await page.swipe('.table-reservation thead', { dy: -200 });
    await page.waitFor(() => document.body.classList.contains('reservations-hide-nav'), { message: 'step 1' });
    assert.equal(await body(page, 'reservations-hide-filter'), false);

    await page.swipe('.table-reservation thead', { dy: -200 });
    await page.waitFor(() => document.body.classList.contains('reservations-hide-filter'), { message: 'step 2' });

    await page.swipe('.table-reservation thead', { dy: -200 });
    await page.waitFor(() => document.body.classList.contains('reservations-week-focus'), { message: 'step 3' });
    await tableSwitched(page);
    assert.equal((await shownDays(page)).length, 7);

    // Down: back to the normal view with the rooms still on the whole screen, then step by step back
    await page.swipe('.table-reservation thead', { dy: 200 });
    await page.waitFor(() => !document.body.classList.contains('reservations-week-focus'), { message: 'step 4' });
    await tableSwitched(page);
    assert.ok((await shownDays(page)).length > 7);
    assert.equal(await body(page, 'reservations-hide-filter'), true);
    await page.swipe('.table-reservation thead', { dy: 200 });
    await page.waitFor(() => !document.body.classList.contains('reservations-hide-filter'), { message: 'step 5' });
    await page.swipe('.table-reservation thead', { dy: 200 });
    await page.waitFor(() => !document.body.classList.contains('reservations-hide-nav'), { message: 'step 6' });
});

uiTest('a sideways swipe pages the normal view by its day count', page, async (page) => {
    await openPlan(page);
    const start = await page.evaluate(() => document.getElementById('start').value);
    const days = Number(await page.evaluate(() => document.getElementById('interval').value));
    // The table is wider than a phone: swiping first scrolls it to its edge
    await page.evaluate(() => {
        const scroller = document.querySelector('.table-reservation').closest('.js-fit-vh');
        scroller.scrollLeft = scroller.scrollWidth;
    });

    await page.swipe('.table-reservation tbody', { dx: -200 });
    await page.waitFor(`() => ${firstDay} === ${JSON.stringify(addDays(start, days))}`);

    await page.fill('#start', start);
    await page.waitFor(`() => ${firstDay} === ${JSON.stringify(start)}`);
});
