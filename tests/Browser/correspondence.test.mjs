// The documents of a reservation with a mouse: an e-mail and a PDF from the templates of the
// sample data, an e-mail with a PDF attached, and the e-mail started from the front desk. Every
// test makes a reservation of its own and deletes it again, its documents with it.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, byText, closeDialog, confirmDeletePopover, signedInPage, uiTest, waitForDialog } from './support/app.mjs';
import { runSql } from './support/database.mjs';
import { openPlan } from './support/plan.mjs';
import { newDocument, pickTemplate } from './support/correspondence.mjs';
import { openReservation, withReservation } from './support/reservation.mjs';

let browserPage;
before(async () => {
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    await browserPage?.close();
});
const page = () => browserPage;

const emailTemplate = 'E-Mail Vorlage für Reservierungen';
const pdfTemplate = 'PDF Vorlage für Reservierungen';
const recipient = 'gast@example.com';
const submit = '#modal-content-ajax .modal-footer [form="template-form"]';

/** The details are back on their documents, one of them named `name` (or none, `listed` false) */
function documentsShowing(page, name, listed = true) {
    return page.waitFor(`() => document.querySelector('#modal-content-ajax [data-reservation-delete]')
        && document.querySelector('#correspondence.active')
        && [...document.querySelectorAll('#correspondence .list-group-item')].some((item) => item.textContent.includes(${JSON.stringify(name)})) === ${listed}`,
    { message: `the documents ${listed ? 'do not list' : 'still list'} ${name}` });
}

/** Deletes a document from the details' list */
async function deleteDocument(page, name) {
    const item = await byText(page, '#correspondence .list-group-item', name);
    await page.click(`${item} .text-danger`);
    await confirmDeletePopover(page);
    await documentsShowing(page, name, false);
    await page.waitFor(() => document.querySelector('.popover') === null);
}

/** Fills an e-mail's recipient and subject; its text comes from the template, in the editor */
async function writeEmail(page, subject) {
    await page.waitFor('#template-form .simple-html-editor-content', { message: 'the text has no editor' });
    assert.ok((await page.text('#template-form .simple-html-editor-content')).trim().length > 0, 'the template gave no text');
    await page.fill('#template-to', recipient);
    await page.fill('#template-subject', subject);
}

uiTest('an e-mail is written from a template, sent, read and deleted again', page, async (page) => {
    await withReservation(page, {}, async ({ id }) => {
        await openReservation(page, id);
        await newDocument(page);
        await pickTemplate(page, emailTemplate);
        const subject = `Browser test ${Date.now()}`;
        await writeEmail(page, subject);
        await page.click(submit);
        await documentsShowing(page, subject);

        // Read: recipient, subject and the template's text, in a sandbox in which a script that
        // got into the text does not run; back on the documents
        const item = await byText(page, '#correspondence .list-group-item', subject);
        const showLink = `${item} [data-url*="/correspondence/show/"]`;
        const mailId = Number(await page.evaluate((selector) => document.querySelector(selector).dataset.url.match(/\/show\/(\d+)/)[1], showLink));
        runSql(`UPDATE correspondence SET text = CONCAT(text, '<img src="x" onerror="parent.postMessage(''mail-script'', ''*'')">') WHERE id = ${mailId}`);
        await page.evaluate(() => {
            window.browserTestMailScript = false;
            window.browserTestMailLoaded = false;
            window.addEventListener('message', (event) => { window.browserTestMailScript ||= event.data === 'mail-script'; });
            document.addEventListener('load', (event) => { window.browserTestMailLoaded ||= event.target.matches?.('.correspondence-mail-frame'); }, true);
        });
        await page.click(showLink);
        await page.waitFor(() => !document.querySelector('#correspondence') && window.browserTestMailLoaded, { message: 'the mail did not load' });
        const mail = await page.text('#modal-content-ajax');
        assert.ok(mail.includes(recipient) && mail.includes(subject), 'the mail shows neither recipient nor subject');
        const frame = await page.evaluate(() => {
            const element = document.querySelector('#modal-content-ajax iframe.correspondence-mail-frame');
            return { sandbox: element.getAttribute('sandbox'), text: new DOMParser().parseFromString(element.srcdoc, 'text/html').body.textContent };
        });
        assert.equal(frame.sandbox, 'allow-popups allow-popups-to-escape-sandbox', 'the mail is not shown in the sandbox');
        assert.ok(frame.text.trim().length > 0, 'the mail has no text');
        assert.equal(await page.evaluate(() => window.browserTestMailScript), false, 'a script in the text of the mail ran');
        await page.click('#modal-content-ajax .modal-footer a');
        await documentsShowing(page, subject);

        await deleteDocument(page, subject);
    });
});

uiTest('a link in the text is inserted, changed and taken away again with its button', page, async (page) => {
    await withReservation(page, {}, async ({ id }) => {
        await openReservation(page, id);
        await newDocument(page);
        await pickTemplate(page, emailTemplate);
        const text = '#template-form .ProseMirror';
        const linkButton = '#template-form button:has(> .fa-link)';
        const html = () => page.evaluate(() => document.querySelector('#template-form textarea[name="msg"]').value);
        // The address asked for is answered here; what the question offered is kept
        const answer = (value) => page.evaluate((v) => {
            window.prompt = (question, offered) => {
                window.offered = offered;
                return v;
            };
        }, value);

        // Without a selection the address goes in as linked text
        await page.click(`${text} p`);
        await answer('https://example.com/a');
        await page.click(linkButton);
        await page.waitFor(`${text} a[href="https://example.com/a"]`);
        assert.equal(await page.evaluate(() => window.offered), '');

        // The cursor in the link: its address is offered, and changed for the whole link
        await page.click(`${text} a[href="https://example.com/a"]`);
        await answer('https://example.com/b');
        await page.click(linkButton);
        await page.waitFor(`${text} a[href="https://example.com/b"]`);
        assert.equal(await page.evaluate(() => window.offered), 'https://example.com/a');
        assert.equal(await page.count(`${text} a`), 1);
        assert.match(await html(), /<a [^>]*href="https:\/\/example\.com\/b"[^>]*>https:\/\/example\.com\/a<\/a>/);

        // Emptied, the link goes and its text stays
        await page.click(`${text} a`);
        await answer('');
        await page.click(linkButton);
        await page.waitFor(`() => !document.querySelector('${text} a')`);
        assert.ok((await html()).includes('https://example.com/a'), 'the text of the link went too');

        await closeDialog(page);
    });
});

uiTest('a PDF is saved from a template, downloaded and deleted again', page, async (page) => {
    await withReservation(page, {}, async ({ id }) => {
        await openReservation(page, id);
        await newDocument(page);
        await pickTemplate(page, pdfTemplate);
        await page.waitFor('#template-form .simple-html-editor-content');
        assert.equal(await page.evaluate(() => document.getElementById('template-subject').value), pdfTemplate);
        const name = `Browser test ${Date.now()}`;
        await page.fill('#template-subject', name);
        await page.click(submit);
        await documentsShowing(page, name);

        // The download is the PDF
        const item = await byText(page, '#correspondence .list-group-item', name);
        const pdf = await page.evaluate(async (item) => {
            const link = document.querySelector(`${item} [href*="/export/pdf/"], ${item} [data-url*="/export/pdf/"]`);
            const url = link.getAttribute('href') !== '#' && link.getAttribute('href') ? link.getAttribute('href') : link.dataset.url;
            const response = await fetch(url);
            return { status: response.status, start: (await response.text()).slice(0, 4) };
        }, item);
        assert.deepEqual(pdf, { status: 200, start: '%PDF' });

        await deleteDocument(page, name);
    });
});

uiTest('an e-mail takes a new PDF as attachment, keeps what was typed, and lets go of it again', page, async (page) => {
    await withReservation(page, {}, async ({ id }) => {
        await openReservation(page, id);
        await newDocument(page);
        await pickTemplate(page, emailTemplate);
        const subject = `Browser test ${Date.now()}`;
        await writeEmail(page, subject);

        // A new PDF: only files are offered while writing an e-mail
        await page.click('#template-form [data-inprocess="true"]');
        await page.waitFor('#modal-content-ajax [data-url*="/reservation/select/template/"]');
        assert.ok(!(await page.text('#modal-content-ajax')).includes(emailTemplate), 'an e-mail is offered as attachment');
        await pickTemplate(page, pdfTemplate);
        const name = `Anhang ${Date.now()}`;
        await page.fill('#template-subject', name);
        await page.click(submit);

        // Back at the e-mail, as it was typed, with the PDF attached
        const attachment = '#template-form .list-group-item';
        await page.waitFor(`() => document.getElementById('template-to') && [...document.querySelectorAll(${JSON.stringify(attachment)})].some((item) => item.textContent.includes(${JSON.stringify(name)}))`,
            { message: 'the e-mail does not show its attachment' });
        assert.deepEqual(await page.evaluate(() => [document.getElementById('template-to').value, document.getElementById('template-subject').value]), [recipient, subject]);
        await page.waitFor('#template-form .simple-html-editor-content');

        // Let go of it; then attached again from the documents of the reservation
        await page.click(`${attachment} .text-danger`);
        await page.waitFor(`() => document.querySelectorAll(${JSON.stringify(attachment)}).length === 0`, { message: 'the attachment stayed' });
        await page.click('#template-form [data-inprocess="true"]');
        await page.click(await byText(page, '#modal-content-ajax .list-group-item[data-attachment-id]', name));
        await page.waitFor(`() => [...document.querySelectorAll(${JSON.stringify(attachment)})].some((item) => item.textContent.includes(${JSON.stringify(name)}))`,
            { message: 'the document was not attached' });
        await closeDialog(page);
    });
});

uiTest('the front desk starts an e-mail or a PDF for the guests arriving, saved to their reservation', page, async (page) => {
    await withReservation(page, {}, async ({ id, free }) => {
        await page.goto(`${baseUrl}/operations/frontdesk?date=${free.from}`);
        await page.click(`[data-url$="/template/quick?reservationId=${id}"]`);
        await waitForDialog(page);
        await pickTemplate(page, emailTemplate);
        await page.waitFor('#template-form .simple-html-editor-content', { message: 'the text has no editor' });

        // Back to the templates, a PDF instead: saved, the dialog shows the reservation's documents
        await page.click('#modal-content-ajax .modal-footer a');
        await pickTemplate(page, pdfTemplate);
        const name = `Browser test ${Date.now()}`;
        await page.fill('#template-subject', name);
        await page.click(submit);
        await documentsShowing(page, name);
        assert.equal(await page.count(`#modal-content-ajax [data-url$="/reservation/edit/${id}"]`), 1, 'the documents of another reservation');
        await deleteDocument(page, name);
        await closeDialog(page);
        await openPlan(page);
    });
});
