// The popovers of the reservation plan with a mouse: a reservation's summary on hover with its
// invoice and payment status, holidays, and the calendar entries of a day.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { addListEntry, closeDialog, confirmDeletePopover, deleteListEntry, dialogClosed, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { neutralPoint, nextTable, openPlan } from './support/plan.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const summary = '.popover.reservation-bar-popover';

/** Moves the mouse onto `selector` (the first match) */
async function hover(page, selector) {
    const { x, y } = await page.centreOf(selector);
    await page.mouse('mouseMoved', x, y);
}

/** Moves the mouse onto nothing in particular */
async function moveAway(page) {
    const { x, y } = await neutralPoint(page);
    await page.mouse('mouseMoved', x, y);
}

/** Marks the first reservation of the plan (data-hover-this) and shows its summary */
async function showFirstSummary(page) {
    await page.evaluate(() => {
        document.querySelector('.table-reservation .reservation-inner').dataset.hoverThis = '';
    });
    await hover(page, '[data-hover-this]');
    await page.waitFor(summary);
}

/** Bootstrap keeps a popover in the page while it fades out */
function noPopover(page) {
    return page.waitFor(() => document.querySelector('.popover') === null, { message: 'a popover is still open' });
}

uiTest('hovering a reservation shows its summary, which stays while the mouse is on it', page, async (page) => {
    await openPlan(page);
    await showFirstSummary(page);

    // From the bar onto the summary: it stays, so its links can be clicked
    await hover(page, summary);
    await new Promise((resolve) => setTimeout(resolve, 400));
    assert.equal(await page.count(summary), 1);

    await moveAway(page);
    await noPopover(page);
});

uiTest('a holiday shows its name on hover, or on a click where calendars offer new entries', page, async (page) => {
    await openPlan(page);
    const holiday = '.table-reservation thead tr.table-days .holiday-info';
    const content = await page.attribute(holiday, 'data-bs-content');
    assert.ok(content, 'no holiday in the period shown');
    // The name, before the link for a new calendar entry
    const name = content.split('<hr')[0];

    // With a calendar the popover has a link, so it stays until a click elsewhere
    if (await page.attribute(holiday, 'data-bs-trigger') === 'click') {
        await page.click(holiday);
        await page.waitFor('.popover');
        assert.ok((await page.text('.popover .popover-body')).startsWith(name), 'the popover does not name the holiday');
        const { x, y } = await neutralPoint(page);
        await page.mouse('mousePressed', x, y);
        await page.mouse('mouseReleased', x, y);
    } else {
        await hover(page, holiday);
        await page.waitFor('.popover');
        assert.equal(await page.text('.popover .popover-body'), name);
        await moveAway(page);
    }
    await noPopover(page);
});

uiTest('the invoice in a summary opens in the dialog, which hides the summary', page, async (page) => {
    await openPlan(page);
    await showFirstSummary(page);
    const title = await page.attribute(`${summary} .js-invoice-link`, 'title');

    await page.click(`${summary} .js-invoice-link`);
    await waitForDialog(page);
    assert.equal(await page.text('#modalCenter .modal-title'), title);
    await noPopover(page);
    await closeDialog(page);

    // The summaries come back with the dialog closed
    await showFirstSummary(page);
    await moveAway(page);
    await noPopover(page);
});

uiTest('the payment status of an invoice changes in the summary', page, async (page) => {
    await openPlan(page);
    const statusOf = () => page.evaluate(() => Number(document.querySelector('.table-reservation .reservation-inner')
        .getAttribute('data-bs-content').match(/invoice-status-is-(\d+)/)[1]));

    /** Picks a status in the menu and waits for the plan that shows it */
    const pick = async (status) => {
        await showFirstSummary(page);
        await page.click(`${summary} .js-invoice-status`);
        await page.waitFor(`${summary} .invoice-status-popover-menu`);
        assert.equal(await page.attribute(`${summary} .js-invoice-status`, 'aria-expanded'), 'true');
        const reloaded = await nextTable(page);
        await page.evaluate((sel) => { document.querySelector(sel).dataset.oldSummary = ''; }, summary);
        await page.click(`${summary} .js-invoice-status-option[data-status="${status}"]`);
        await page.waitFor(`${summary} .js-invoice-status.invoice-status-is-${status}`);
        await reloaded();
        // The old table's summary went with it (the mouse resting on the new table may show another)
        await page.waitFor(() => document.querySelector('[data-old-summary]') === null, { message: 'the summary of the old table stays' });
        await moveAway(page);
        await noPopover(page);
    };

    await showFirstSummary(page);
    const before = await statusOf();
    const other = await page.evaluate((current) => {
        const options = document.getElementById('invoice-status-popover-menu').content.querySelectorAll('.js-invoice-status-option');
        return Number([...options].find((option) => Number(option.dataset.status) !== current).dataset.status);
    }, before);

    // A click elsewhere in the summary closes the menu
    await page.click(`${summary} .js-invoice-status`);
    await page.waitFor(`${summary} .invoice-status-popover-menu`);
    await page.click(`${summary} .popover-header`);
    await page.waitFor(() => document.querySelector('.invoice-status-popover-menu') === null);
    await moveAway(page);
    await noPopover(page);

    await pick(other);
    assert.equal(await statusOf(), other);
    await pick(before);
    assert.equal(await statusOf(), before);
    await moveAway(page);
});

uiTest('a day takes a calendar entry, shows it on a click and deletes it after confirming', page, async (page) => {
    const calendar = `Browser test ${Date.now()}`;
    const entry = `Entry ${Date.now()}`;
    // With a calendar each day offers a new entry
    await addListEntry(page, { list: '/settings/calendars', field: 'calendar[name]', value: calendar });
    try {
        await openPlan(page);
        const day = await page.evaluate(() => {
            const link = document.querySelector('.table-reservation thead tr.table-days a.js-calendar-entry-link');
            return link?.closest('th').dataset.day;
        });
        assert.ok(day, 'no day without a holiday offers a new entry');
        const dayHeader = `.table-reservation thead tr.table-days th[data-day="${day}"]`;

        // A day without entries leads straight to the form
        await page.click(`${dayHeader} a.js-calendar-entry-link`);
        await waitForDialog(page);
        await page.fill('#modal-content-ajax [name="calendar_entry[title]"]', entry);
        const saved = await nextTable(page);
        await page.click('#modal-content-ajax [type="submit"]');
        await dialogClosed(page);
        await saved();

        // Now the day shows its entries on a click, and a click elsewhere closes them
        await page.click(`${dayHeader}.calendar-info`);
        await page.waitFor(`() => document.querySelector('.popover')?.textContent.includes(${JSON.stringify(entry)})`);
        const { x, y } = await neutralPoint(page);
        await page.mouse('mousePressed', x, y);
        await page.mouse('mouseReleased', x, y);
        await noPopover(page);

        // The entry's title opens it
        await page.click(`${dayHeader}.calendar-info`);
        await page.waitFor('.popover .js-calendar-entry-link');
        await page.click('.popover .js-calendar-entry-link');
        await waitForDialog(page);
        assert.equal(await page.evaluate(() => document.querySelector('#modal-content-ajax [name="calendar_entry[title]"]').value), entry);
        await noPopover(page);
        await closeDialog(page);

        // Deleting asks in a second popover; afterwards both are gone with the entry
        await page.click(`${dayHeader}.calendar-info`);
        await page.waitFor('.popover .js-calendar-entry-delete');
        await page.click('.popover .js-calendar-entry-delete');
        const deleted = await nextTable(page);
        await confirmDeletePopover(page);
        await deleted();
        await noPopover(page);
        // Without entries the day leads straight to the form again
        assert.equal(await page.attribute(dayHeader, 'data-bs-content'), null);
        assert.equal(await page.count(`${dayHeader} > a.js-calendar-entry-link`), 1);
    } finally {
        await deleteListEntry(page, { list: '/settings/calendars', text: calendar });
    }
});
