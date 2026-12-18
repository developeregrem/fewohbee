// An invoice sent by e-mail with a mouse: from the documents of its reservation and from the
// invoice's dialog, the editor prefilled with the default invoice mail. The template and the
// invoices are set up in the database, as the sample data has neither, and taken away again;
// every test makes a reservation of its own and deletes it, its documents with it.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { byText, closeDialog, controllersLoaded, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { openCorrespondence } from './support/correspondence.mjs';
import { runSql } from './support/database.mjs';
import { detailsReady, openReservation, withReservation } from './support/reservation.mjs';

const templateName = 'Browser test invoice mail';
const recipient = 'rechnung@example.com';
const editor = '#modal-content-ajax #template-form';
const submit = '#modal-content-ajax .modal-footer [form="template-form"]';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
    runSql(`INSERT INTO templates (template_type_id, name, subject, text, is_default, hidden)
        SELECT id, '${templateName}', 'Rechnung [[ invoice.number ]]', '<p>Ihre Rechnung [[ invoice.number ]]</p>', 1, 0
        FROM template_types WHERE name = 'TEMPLATE_INVOICE_EMAIL'`);
});
after(async () => {
    runSql(`DELETE FROM templates WHERE name = '${templateName}'`);
    await browserPage?.close();
});
const page = () => browserPage;

/**
 * Gives the reservation an open invoice addressed to `recipient`, hands its number to `fn` and
 * deletes it again, so that the reservation can be deleted.
 */
async function withInvoice(reservationId, fn) {
    const number = `BT-MAIL-${Date.now()}`;
    runSql(`INSERT INTO invoices (number, date, status, lastname, email) VALUES ('${number}', CURDATE(), 1, 'Browser', '${recipient}')`);
    runSql(`INSERT INTO reservations_has_invoices (reservation_id, invoice_id)
        SELECT ${Number(reservationId)}, id FROM invoices WHERE number = '${number}'`);
    try {
        await fn(number);
    } finally {
        runSql(`DELETE FROM reservations_has_invoices WHERE invoice_id IN (SELECT id FROM invoices WHERE number = '${number}')`);
        runSql(`DELETE FROM invoices WHERE number = '${number}'`);
    }
}

/** The editor shows the mail about invoice `number`, to `recipient`, with the invoice attached */
async function prefilledFor(page, number) {
    await page.waitFor(`${editor} .simple-html-editor-content`, { message: 'the mail editor did not open' });
    assert.equal(await page.evaluate(() => document.getElementById('template-to').value), recipient);
    assert.equal(await page.evaluate(() => document.getElementById('template-subject').value), `Rechnung ${number}`);
    assert.ok((await page.text(`${editor} .simple-html-editor-content`)).includes(number), 'the text is not about the invoice');
    assert.equal(await page.count(`${editor} .list-group-item`), 1);
    assert.ok((await page.text(`${editor} .list-group-item`)).includes(number), 'the invoice is not attached');
}

uiTest('from the documents of a reservation the invoice mail is written and sent', page, async (page) => {
    await withReservation(page, {}, async ({ id }) => {
        await withInvoice(id, async (number) => {
            await openReservation(page, id);
            await openCorrespondence(page);
            await controllersLoaded(page, 'correspondence');
            await page.click('#correspondence .dropdown-toggle-split');
            await page.waitFor('#correspondence-send-invoice');
            await page.click('#correspondence-send-invoice');
            await prefilledFor(page, number);

            await page.click(submit);
            await page.waitFor(`() => document.querySelector('#correspondence.active')
                && [...document.querySelectorAll('#correspondence .list-group-item')].some((item) => item.textContent.includes(${JSON.stringify(`Rechnung ${number}`)}))`,
            { message: 'the documents do not list the mail' });
            await closeDialog(page);
        });
    });
});

uiTest('from the invoice\'s dialog the invoice mail is written, and once sent the invoice shows again', page, async (page) => {
    await withReservation(page, {}, async ({ id }) => {
        await withInvoice(id, async (number) => {
            await openReservation(page, id);
            await page.click('#dropdownInvoice');
            await page.click(await byText(page, '#modal-content-ajax .dropdown-menu .dropdown-item', number));
            await waitForDialog(page);
            await page.waitFor('#modal-content-ajax [data-invoice-id] #invoice-send-mail');
            const invoiceId = await page.evaluate(() => document.querySelector('#modal-content-ajax [data-invoice-id]').dataset.invoiceId);
            await controllersLoaded(page, 'invoices');
            await page.click('#invoice-send-mail');
            await prefilledFor(page, number);

            await page.click(submit);
            await page.waitFor(`() => document.querySelector('#modal-content-ajax [data-invoice-id="${invoiceId}"] #invoice-send-mail')
                && document.querySelector('#modal-content-ajax .alert-success')`,
            { message: 'the invoice is not shown again after sending' });
            await closeDialog(page);

            // The mail is among the documents of the reservation
            await openReservation(page, id);
            await detailsReady(page);
            await openCorrespondence(page);
            assert.ok((await page.text('#correspondence')).includes(`Rechnung ${number}`), 'the documents do not list the mail');
            await closeDialog(page);
        });
    });
});
