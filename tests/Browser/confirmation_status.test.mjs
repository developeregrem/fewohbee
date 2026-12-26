// The booking confirmation with an automation that sets the status once it is sent: the plan
// shows the new status without loading the page again, whether the mail goes through the editor
// or right away. Status, automation and settings are set up in the database and taken away again.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { closeDialog, signedInPage, uiTest } from './support/app.mjs';
import { runSql } from './support/database.mjs';
import { barOf, openReservation, withReservation } from './support/reservation.mjs';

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
    runSql('UPDATE app_settings SET confirmation_template_id = NULL, confirmation_send_immediately = 0');
    runSql(`DELETE FROM workflows WHERE name = '${name}'`);
    runSql(`DELETE FROM reservation_status WHERE name = '${name}'`);
    await browserPage?.close();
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

for (const immediately of [false, true]) {
    uiTest(`the plan shows the status set after the confirmation was sent ${immediately ? 'right away' : 'from the editor'}`, page, async (page) => {
        runSql(`UPDATE app_settings SET confirmation_send_immediately = ${immediately ? 1 : 0}`);
        await withReservation(page, {}, async ({ id }) => {
            await page.evaluate(() => { window.browserTestSamePage = true; });
            assert.notEqual(await barColour(page, id), colour);
            await openReservation(page, id);
            await page.click(confirm);
            if (!immediately) {
                await page.waitFor('#template-form .simple-html-editor-content');
                await page.fill('#template-to', 'gast@example.com');
                await page.fill('#template-subject', 'Buchungsbestätigung');
                await page.click('#modal-content-ajax .modal-footer [form="template-form"]');
            }
            await page.waitFor('#correspondence.active', { message: 'the confirmation was not sent' });
            await planShowsStatus(page, id);
            await closeDialog(page);
        });
    });
}
