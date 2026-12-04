// The documents of a reservation on a phone, by taps only: from the details to the templates, an
// e-mail's form with its editor, and back. Nothing is saved.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { closeDialog, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { openPlan } from './support/plan.mjs';
import { newDocument, pickTemplate } from './support/correspondence.mjs';
import { detailsReady } from './support/reservation.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 390, height: 844, touch: true });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

uiTest('a document of a reservation is started by taps, its e-mail has the editor, and back', page, async (page) => {
    await openPlan(page);
    const id = await page.evaluate(() => document.querySelector('.table-reservation .reservation-inner[data-reservation-id]')?.dataset.reservationId);
    assert.ok(id, 'no reservation in the plan');
    const bar = `.table-reservation .reservation-inner[data-reservation-id="${id}"]`;

    await page.tap(bar);
    await page.waitFor('.popover.reservation-bar-popover');
    await page.tap(bar);
    await waitForDialog(page);
    await detailsReady(page);

    await newDocument(page, { tap: true });
    await pickTemplate(page, 'E-Mail Vorlage für Reservierungen', { tap: true });
    await page.waitFor('#template-form .simple-html-editor-content', { message: 'the text has no editor' });
    await page.tap('#modal-content-ajax .modal-footer a');
    await page.waitFor('#modal-content-ajax [data-url*="/reservation/select/template/"]');
    await closeDialog(page);
});
