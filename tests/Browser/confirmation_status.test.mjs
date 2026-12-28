// The booking confirmation with an automation that sets the status once it is sent: the plan and
// the front desk show the new status without loading the page again, whether the mail goes
// through the editor or right away. Status, automation and settings are set up in the database and taken away again.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, closeDialog, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { runSql } from './support/database.mjs';
import { openPlan } from './support/plan.mjs';
import { barOf, detailsReady, openReservation, withReservation } from './support/reservation.mjs';

const name = 'Browser test confirmed';
const colour = 'rgb(18, 52, 86)'; // #123456
const confirm = '#modal-content-ajax .modal-footer [data-action="reservation-dialog#sendConfirmation"]';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
    runSql(`INSERT INTO reservation_status (name, color, contrast_color, is_blocking) VALUES ('${name}', '#123456', '#ffffff', 1)`);
    runSql(`INSERT INTO workflows (name, is_enabled, is_system, trigger_type, trigger_config, conditions, action_type, action_config, priority, created_at, updated_at)
        SELECT '${name}', 1, 0, 'reservation.confirmation_sent', '[]', '[]', 'change_reservation_status', JSON_OBJECT('statusId', id), 0, NOW(), NOW()
        FROM reservation_status WHERE name = '${name}'`);
    runSql(`UPDATE app_settings SET confirmation_template_id = (SELECT MIN(t.id) FROM templates t
        JOIN template_types y ON y.id = t.template_type_id WHERE y.name = 'TEMPLATE_RESERVATION_EMAIL')`);
});
after(async () => {
    try {
        runSql('UPDATE app_settings SET confirmation_template_id = NULL, confirmation_send_immediately = 0');
        // Every confirmation sent left an entry; without the automation nothing would tell whose it was
        runSql(`DELETE l FROM workflow_logs l JOIN workflows w ON w.id = l.workflow_id WHERE w.name = '${name}'`);
        runSql(`DELETE FROM workflows WHERE name = '${name}'`);
        runSql(`DELETE FROM reservation_status WHERE name = '${name}'`);
    } finally {
        await browserPage?.close();
    }
});
const page = () => browserPage;

const barColour = (page, id) => page.evaluate((selector) => getComputedStyle(document.querySelector(selector)).backgroundColor, barOf(id));

/** The bar takes the colour of the new status, on the page that was open all along */
async function planShowsStatus(page, id) {
    await page.waitFor(`() => {
        const bar = document.querySelector(${JSON.stringify(barOf(id))});
        return bar && getComputedStyle(bar).backgroundColor === '${colour}';
    }`, { message: 'the plan does not show the new status' });
    assert.ok(await page.evaluate(() => window.browserTestSamePage === true), 'the page was loaded again');
}

const rowOf = (id) => `.frontdesk-table tr:has(a[data-url$="/reservation/get/${id}"])`;

/** The name of the status picked in the reservation's row, as page expression */
const statusOf = (id) => `document.querySelector(${JSON.stringify(`${rowOf(id)} select`)})?.selectedOptions[0].textContent.trim()`;
const statusInRow = (page, id) => page.evaluate(statusOf(id));

/** The front desk on the day the reservation arrives */
async function openFrontdesk(page, { id, free }) {
    await page.goto(`${baseUrl}/operations/frontdesk?date=${free.from}`);
    await page.waitFor(rowOf(id));
}

/**
 * Counts how often the page asks for the day and keeps the first answer back until release(),
 * which resolves once the page has dealt with it.
 */
function holdFirstDay(page) {
    return page.evaluate(() => {
        const send = window.fetch;
        const days = window.browserTestDays = { asked: 0, held: false, release: null };
        window.fetch = async (url, options) => {
            if (!String(url).includes('/operations/frontdesk')) {
                return send(url, options);
            }
            days.asked++;
            if (days.asked > 1) {
                return send(url, options);
            }
            // The answer itself is complete, only late: aborted, the page must not get it
            const answer = await send(url, { ...options, signal: null });
            const text = await answer.text();
            await new Promise((resolve) => {
                days.release = () => { resolve(); return new Promise((done) => { setTimeout(done, 200); }); };
                days.held = true;
            });
            options?.signal?.throwIfAborted();
            return new Response(text, { status: answer.status, headers: answer.headers });
        };
    });
}

/** Sends the confirmation from the details shown; resolves once they are back with its document */
async function sendConfirmation(page, immediately, editorOpen = async () => {}) {
    await page.click(confirm);
    if (!immediately) {
        await page.waitFor('#template-form .simple-html-editor-content');
        await editorOpen();
        await page.fill('#template-to', 'gast@example.com');
        await page.fill('#template-subject', 'Buchungsbestätigung');
        await page.click('#modal-content-ajax .modal-footer [form="template-form"]');
    }
    await page.waitFor('#correspondence.active', { message: 'the confirmation was not sent' });
}

for (const immediately of [false, true]) {
    const how = immediately ? 'right away' : 'from the editor';

    uiTest(`the plan shows the status set after the confirmation was sent ${how}`, page, async (page) => {
        runSql(`UPDATE app_settings SET confirmation_send_immediately = ${immediately ? 1 : 0}`);
        await withReservation(page, {}, async ({ id }) => {
            await page.evaluate(() => { window.browserTestSamePage = true; });
            assert.notEqual(await barColour(page, id), colour);
            await openReservation(page, id);
            await sendConfirmation(page, immediately);
            await planShowsStatus(page, id);
            await closeDialog(page);
        });
    });

    uiTest(`the front desk shows the status set after the confirmation was sent ${how}`, page, async (page) => {
        runSql(`UPDATE app_settings SET confirmation_send_immediately = ${immediately ? 1 : 0}`);
        await withReservation(page, {}, async (reservation) => {
            try {
                await openFrontdesk(page, reservation);
                assert.notEqual(await statusInRow(page, reservation.id), name);

                // The day is being loaded, slowly, when the confirmation is sent
                await holdFirstDay(page);
                await page.click('[data-action="click->housekeeping#submitFilters"]');
                await page.waitFor(() => window.browserTestDays.held);

                await page.click(`${rowOf(reservation.id)} a[data-url$="/reservation/get/${reservation.id}"]`);
                await waitForDialog(page);
                await detailsReady(page);
                await sendConfirmation(page, immediately, async () => {
                    assert.equal(await page.evaluate(() => window.browserTestDays.asked), 1, 'opening the editor loaded the day again');
                });
                await page.waitFor(`() => ${statusOf(reservation.id)} === ${JSON.stringify(name)}`, { message: 'the front desk does not show the new status' });
                assert.equal(await page.evaluate(() => window.browserTestDays.asked), 2);

                // The late answer still has the old status and must not replace the new one
                await page.evaluate(() => window.browserTestDays.release());
                assert.equal(await statusInRow(page, reservation.id), name, 'a late answer replaced the new status');
                await closeDialog(page);
            } finally {
                await openPlan(page); // where the reservation is deleted again
            }
        });
    });
}
