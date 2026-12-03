// The reservation plan on a touch screen (a tablet in landscape): selecting free days by two
// taps or by a long press, and a reservation that shows its summary before it opens.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, closeDialog, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { arrivalDayHalves, germanDate, markFreeBlock, neutralPoint, openPlan } from './support/plan.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1024, height: 768, touch: true });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

uiTest('the page sees a touch screen', page, async (page) => {
    assert.equal(await page.evaluate(() => matchMedia('(pointer: coarse)').matches), true);
    assert.equal(await page.evaluate(() => matchMedia('(hover: hover)').matches), false);
});

uiTest('a tap on the first and one on the last free day select them for a new reservation', page, async (page) => {
    await openPlan(page);
    const free = await markFreeBlock(page, { days: 3 });
    assert.ok(free, 'no room with three free days in a row');

    await page.tap('[data-select-from]');
    await page.waitFor('[data-select-from].ui-selecting');
    await page.tap('[data-select-to]');
    await waitForDialog(page);

    assert.ok((await page.text('#modal-content-ajax')).includes(`${germanDate(free.from)} – ${germanDate(free.to)}`));
    await closeDialog(page);
});

uiTest('a long press and a drag select the same days across rooms', page, async (page) => {
    await openPlan(page);
    const free = await markFreeBlock(page, { days: 3, rooms: 2 });
    assert.ok(free, 'no two neighbouring rooms with the same three free days');

    await page.longPressDrag('[data-select-from]', '[data-select-to]');
    await waitForDialog(page);

    const period = `${germanDate(free.from)} – ${germanDate(free.to)}`;
    assert.equal((await page.text('#modal-content-ajax')).split(period).length - 1, 2, `the dialog does not show ${period} for both rooms`);
    await closeDialog(page);
});

uiTest('a finger moving down scrolls instead of selecting', page, async (page) => {
    await openPlan(page);
    // A free day in two rooms: from the first down to the second (sideways would page the plan)
    assert.ok(await markFreeBlock(page, { days: 1, rooms: 2 }));
    const start = await page.evaluate(() => document.getElementById('start').value);

    // Moved right away, without the long press; then longer than a long press takes
    await page.longPressDrag('[data-select-from]', '[data-select-to]', { hold: 0 });
    await new Promise((resolve) => setTimeout(resolve, 600));

    assert.equal(await page.count('.ui-selecting'), 0);
    assert.equal(await page.count('#modalCenter.show'), 0);
    assert.equal(await page.evaluate(() => document.getElementById('start').value), start, 'the plan paged');
});

uiTest('a first tap on a reservation shows its summary, a second one opens it', page, async (page) => {
    await openPlan(page);
    const lastname = (await page.text('.table-reservation .reservation-inner')).split(',')[0].trim();

    await page.tap('.table-reservation .reservation-inner');
    await page.waitFor('.popover');
    assert.equal(await page.count('#modalCenter.show'), 0, 'the first tap opened the reservation');

    await page.tap('.table-reservation .reservation-inner');
    await waitForDialog(page);
    assert.ok((await page.text('#modal-content-ajax')).includes(lastname));
    // The summary does not stay on top of the dialog
    await noPopover(page);
    await closeDialog(page);
});

/** Bootstrap keeps a popover in the page while it fades out */
function noPopover(page) {
    return page.waitFor(() => document.querySelector('.popover') === null, { message: 'a popover is still open' });
}

/** A first tap shows the summary of `reservation`, a tap elsewhere closes it, and so a next tap shows it again */
async function tapElsewhereCloses(page, reservation) {
    await page.tap(reservation);
    await page.waitFor('.popover.reservation-bar-popover');

    await page.tapAt(await neutralPoint(page));
    await noPopover(page);

    await page.tap(reservation);
    await page.waitFor('.popover.reservation-bar-popover');
    assert.equal(await page.count('#modalCenter.show'), 0, 'the tap opened the reservation');
    await page.tapAt(await neutralPoint(page));
    await noPopover(page);
}

uiTest('a tap elsewhere closes the summary', page, async (page) => {
    await openPlan(page);

    await tapElsewhereCloses(page, '.table-reservation .reservation-inner');
});

uiTest('in the annual calendar too, a tap elsewhere closes the summary', page, async (page) => {
    // The view is remembered by the server: back to the table afterwards
    await page.goto(`${baseUrl}/reservation/view/yearly`);
    try {
        // A stay, not a block: blocks look alike there but open at once
        const stay = '[data-reservations-yearly="true"] .reservation-popover:not(.month-reservation-blocked)';
        await page.waitFor(stay);

        await tapElsewhereCloses(page, stay);
    } finally {
        await page.goto(`${baseUrl}/reservation/view/table`);
    }
});

uiTest('in the annual calendar a tap on a stay\'s half of its arrival day shows the stay and selects nothing', page, async (page) => {
    await page.goto(`${baseUrl}/reservation/view/yearly`);
    try {
        await page.waitFor('[data-reservations-yearly="true"] .reservation-yearly-parent');
        const day = await arrivalDayHalves(page);
        assert.ok(day, 'no arrival day with a free half');

        await page.tapAt(day.stay);
        await page.waitFor('.popover.reservation-bar-popover');
        assert.equal(await page.count('.ui-selecting'), 0, 'the tap started a selection');
        await page.tapAt(await neutralPoint(page));
        await noPopover(page);

        // The free half is the first tap of a selection
        await page.tapAt(day.free);
        await page.waitFor(`[data-day="${day.date}"].ui-selecting`);
        await page.tapAt(day.free);
        await waitForDialog(page);
        assert.ok((await page.text('#modal-content-ajax')).includes(germanDate(day.date)));
        await closeDialog(page);
    } finally {
        await page.goto(`${baseUrl}/reservation/view/table`);
    }
});
