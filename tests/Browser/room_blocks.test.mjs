// Room blocks in the reservation plan: blocking days selected in the plan instead of reserving
// them, the room picker of the form, a block refused over a reservation, a block opened from the
// plan and from the annual calendar, and the list that deletes several blocks at once. Every test
// removes its blocks again.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, closeDialog, confirmDeletePopover, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { markFreeBlock, nextTable, openPlan } from './support/plan.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const lock = '.reservations-toolbar-icons [data-url$="/reservation/blocks/"]';
const picker = '#modal-content-ajax [data-block-room-picker]';

/** The blocks with `reason` the plan shows */
const blocksShown = (page, reason) => page.count(`.table-reservation .blocked-inner[title=${JSON.stringify(reason)}]`);

/**
 * Selects free days of `rooms` neighbouring rooms in the plan and blocks them instead of
 * reserving them. Resolves with the days once the plan shows the blocks.
 */
async function blockFromSelection(page, { days, rooms, reason }) {
    await openPlan(page);
    const free = await markFreeBlock(page, { days, rooms });
    assert.ok(free, `no ${rooms} neighbouring rooms with ${days} free days`);
    await page.drag('[data-select-from]', '[data-select-to]');
    await waitForDialog(page);

    // The form takes the rooms and the period of the selection
    await page.click('#modal-content-ajax [data-url*="fromSelection"], #modalCenter .modal-footer [data-url*="fromSelection"]');
    // The picker counts the rooms once its controller has loaded
    await page.waitFor(`() => document.querySelector(${JSON.stringify(`${picker} [data-block-selected-count]`)})?.textContent.trim() === ${JSON.stringify(String(rooms))}`,
        { message: `the picker does not count ${rooms} rooms` });
    assert.equal(await page.evaluate(() => document.getElementById('block-from').value), free.from);
    await page.fill('#block-reason', reason);

    // Blocking reloads the page with the plan
    const reloaded = page.waitForEvent('Page.lifecycleEvent', ({ name }) => name === 'networkIdle', 30000);
    await page.click('#modalCenter [type="submit"][form="roomblock-form"]');
    await reloaded;
    await page.waitFor('.table-reservation tbody tr[data-appartment]');
    assert.equal(await blocksShown(page, reason), rooms);

    return free;
}

/**
 * Opens the list of blocks and shows the month of `day`. Waits for the filtered list itself: the
 * list first shown may hold the same blocks, and the answer would replace it under the test.
 */
async function openList(page, day) {
    await page.click(lock);
    await waitForDialog(page);
    await page.waitFor('#block-filter-month');
    await page.evaluate((year) => {
        document.querySelector('#modal-content-ajax .modal-body').dataset.browserTestOld = '1';
        document.getElementById('block-filter-year').value = year;
    }, day.slice(0, 4));
    // One change sends year and month together. The controller loads lazily, and a change
    // before it is there goes unheard: then once more.
    for (let attempt = 1; ; attempt++) {
        await page.fill('#block-filter-month', String(Number(day.slice(5, 7))));
        try {
            await page.waitFor('#modal-content-ajax .modal-body:not([data-browser-test-old])', { timeout: 3000 });
            return;
        } catch (error) {
            if (attempt === 3) {
                throw error;
            }
        }
    }
}

/** Checks the box of every block in the list whose line shows `reason`; resolves with their number */
function selectListed(page, reason) {
    return page.evaluate(async (reason) => {
        const boxes = [...document.querySelectorAll('#modal-content-ajax .list-group-item')]
            .filter((item) => item.textContent.includes(reason))
            .map((item) => item.querySelector('[data-block-select]'));
        boxes.forEach((box) => box.click());
        return boxes.length;
    }, reason);
}

uiTest('days selected in the plan are blocked instead, and the list deletes the blocks together', page, async (page) => {
    const reason = `Browser test ${Date.now()}`;
    const free = await blockFromSelection(page, { days: 3, rooms: 2, reason });

    await openList(page, free.from);
    await page.waitFor(`() => [...document.querySelectorAll('#modal-content-ajax .list-group-item')].filter((item) => item.textContent.includes(${JSON.stringify(reason)})).length === 2`);
    assert.equal(await selectListed(page, reason), 2);
    assert.equal(await page.text('[data-block-bulk-count]'), '2');

    // Deleting asks first
    await page.click('[data-block-bulk-delete]');
    await page.waitFor('[data-block-bulk-confirm]:not(.d-none)');
    const reloaded = await nextTable(page);
    await page.click('[data-block-bulk-confirm] .btn-danger');
    await page.waitFor('#modal-content-ajax .alert-success');
    assert.ok(!(await page.text('#modal-content-ajax')).includes(reason));
    // The plan behind the dialog follows
    await reloaded();
    assert.equal(await blocksShown(page, reason), 0);
    await closeDialog(page);
});

uiTest('a block opens from the plan, takes a new reason and is deleted from its dialog', page, async (page) => {
    const reason = `Browser test ${Date.now()}`;
    await blockFromSelection(page, { days: 2, rooms: 1, reason });

    await page.click(`.table-reservation .blocked-inner[title=${JSON.stringify(reason)}]`);
    await waitForDialog(page);
    assert.equal(await page.evaluate(() => document.getElementById('block-reason').value), reason);
    const renamed = `${reason} renamed`;
    await page.fill('#block-reason', renamed);
    let reloaded = await nextTable(page);
    await page.click('#modalCenter [type="submit"][form="roomblock-edit-form"]');
    await page.waitFor('#modal-content-ajax .alert-success');
    await reloaded();
    assert.equal(await blocksShown(page, renamed), 1);
    await closeDialog(page);

    await page.click(`.table-reservation .blocked-inner[title=${JSON.stringify(renamed)}]`);
    await waitForDialog(page);
    await page.click('#modalCenter .modal-footer [data-popover="delete"]');
    reloaded = await nextTable(page);
    await confirmDeletePopover(page);
    await page.waitFor('#modal-content-ajax .alert-success');
    await reloaded();
    assert.equal(await blocksShown(page, renamed), 0);
    await closeDialog(page);
});

uiTest('the room picker narrows by a search, and a block over a reservation is refused', page, async (page) => {
    await openPlan(page);
    // A room with a reservation, blocked for all the days shown
    const room = await page.evaluate(() => {
        const row = document.querySelector('.table-reservation tbody tr[data-appartment] .reservation-inner')?.closest('tr');
        const days = [...document.querySelectorAll('.table-reservation thead tr.table-days th[data-day]')].map((th) => th.dataset.day);
        return row ? { id: row.dataset.appartment, from: days[0], end: days[days.length - 1] } : null;
    });
    assert.ok(room, 'no room with a reservation');

    // The list's button opens the form in the same dialog
    await page.click(lock);
    await waitForDialog(page);
    await page.click('#modalCenter .modal-footer [data-url$="/reservation/blocks/form"]');
    await page.waitFor(picker);

    const number = await page.evaluate((id) => document.getElementById(`block-room-${id}`).closest('[data-block-room-item]').dataset.search.split(' ')[0], room.id);
    const roomCount = await page.count(`${picker} [data-block-room-item]`);
    await page.fill(`${picker} [data-block-room-search]`, number);
    const shown = await page.evaluate((sel) => [...document.querySelectorAll(`${sel} [data-block-room-item]`)].filter((item) => !item.classList.contains('d-none')).length, picker);
    assert.ok(shown >= 1 && shown < roomCount, `the search for ${number} shows ${shown} of ${roomCount} rooms`);
    // "All" means all rooms found
    await page.click('#block-room-all');
    assert.equal(await page.text(`${picker} [data-block-selected-count]`), String(shown));
    await page.click('#block-room-all');
    assert.equal(await page.text(`${picker} [data-block-selected-count]`), '0');
    await page.fill(`${picker} [data-block-room-search]`, '');
    assert.equal(await page.evaluate((sel) => document.querySelectorAll(`${sel} [data-block-room-item].d-none`).length, picker), 0);

    await page.click(`#block-room-${room.id}`);
    assert.equal(await page.text(`${picker} [data-block-selected-count]`), '1');
    await page.fill('#block-from', room.from);
    await page.fill('#block-end', room.end);
    await page.fill('#block-reason', `Browser test ${Date.now()}`);
    await page.click('#modalCenter [type="submit"][form="roomblock-form"]');

    // The form comes back with the reservation in the way
    await page.waitFor('#modal-content-ajax .alert-danger');
    assert.ok(await page.count(picker) === 1, 'the form is gone');
    await closeDialog(page);
});

uiTest('a block opens from the annual calendar, and deleting it takes it off the calendar', page, async (page) => {
    const reason = `Browser test ${Date.now()}`;
    const free = await blockFromSelection(page, { days: 2, rooms: 1, reason });
    const block = `#calendar .month-reservation-blocked[data-bs-content=${JSON.stringify(reason)}]`;

    // The view is remembered by the server: back to the table afterwards
    await page.goto(`${baseUrl}/reservation/view/yearly`);
    try {
        await page.waitFor('#calendar');
        let reloaded = await nextTable(page, '#calendar');
        await page.evaluate((year) => { document.getElementById('year').value = year; }, free.from.slice(0, 4));
        await page.fill('#table-filter select[name="apartment"]', free.rooms[0]);
        await reloaded();
        assert.ok(await page.count(block) > 0, 'the annual calendar shows no block');

        await page.click(block);
        await waitForDialog(page);
        assert.equal(await page.evaluate(() => document.getElementById('block-reason').value), reason);
        await page.click('#modalCenter .modal-footer [data-popover="delete"]');
        reloaded = await nextTable(page, '#calendar');
        await confirmDeletePopover(page);
        await page.waitFor('#modal-content-ajax .alert-success');
        await reloaded();
        assert.equal(await page.count(block), 0);
        await closeDialog(page);
    } finally {
        await page.goto(`${baseUrl}/reservation/view/table`);
    }
});
