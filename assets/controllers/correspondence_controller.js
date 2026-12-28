import { Controller } from '@hotwired/stimulus';
import { request, serializeForm } from '../js/http.js';
import { enableDeletePopover, setModalTitle } from '../js/utils.js';
import { createSimpleHtmlEditor } from '../js/simple-html-editor.js';

/* stimulusFetch: 'lazy' */

/**
 * The documents of reservations in the shared dialog: from the documents tab of a reservation's
 * details (reading a sent e-mail, deleting), through the reservations they are for (picked with
 * the reservations controller, shared with invoices) and the templates, to the e-mail or PDF
 * written from one, saved or sent. An e-mail being written takes PDFs and invoices of its
 * reservations as attachments, or a new PDF from a template; the server keeps the e-mail in the
 * session meanwhile, and its page (draftUrl) shows it again with the attachments.
 *
 * Every step answers with the dialog's next content; sent or saved, the dialog goes back to the
 * details of the reservation on their documents (detailsUrl). An e-mail sent is told by the event
 * correspondence:sent on document: automations may have changed the reservations' status.
 */
export default class extends Controller {
    static targets = ['editor'];
    static values = { detailsUrl: String, draftUrl: String, draftTitle: String };

    connect() {
        this.element.querySelectorAll('[data-correspondence-delete]').forEach((trigger) => {
            enableDeletePopover({ root: trigger, onSuccess: (_trigger, data) => this.backUnlessFeedback(data) });
        });
    }

    get dialogContent() {
        return document.getElementById('modal-content-ajax');
    }

    // ----- the text of an e-mail or a PDF -----

    editorTargetConnected(textarea) {
        const container = document.createElement('div');
        container.className = 'simple-html-editor-content border rounded p-2';
        container.style.minHeight = '200px';
        textarea.after(container);
        textarea.hidden = true;
        this.editors ??= new Map();
        this.editors.set(textarea, createSimpleHtmlEditor(container, textarea.value, {
            onUpdate: (html) => { textarea.value = html; },
            labels: { fontFamily: textarea.dataset.fontFamilyLabel, fontSize: textarea.dataset.fontSizeLabel, linkPrompt: textarea.dataset.linkPromptLabel },
        }));
    }

    editorTargetDisconnected(textarea) {
        this.editors?.get(textarea)?.destroy();
        this.editors?.delete(textarea);
    }

    /** The editors' text into their fields, as the editor writes it, before it is sent */
    syncEditors() {
        this.editors?.forEach((editor, textarea) => { textarea.value = editor.getHTML(); });
    }

    // ----- to the template -----

    /**
     * The reservations a document is for: from the details a new one with their reservation
     * (data-reservation-id, data-create-new), from the templates back to the ones picked.
     */
    start(event) {
        event.preventDefault();
        const { url, reservationId, createNew } = event.currentTarget.dataset;
        const data = { createNew: createNew === 'true' ? 'true' : 'false' };
        if (reservationId) {
            data.reservationid = reservationId;
        }
        this.post(url, data);
    }

    /**
     * The invoices of the reservation in a new e-mail, written from the default invoice mail: the
     * server prepares it (data-url, data-token) and answers with the editor.
     */
    sendInvoice(event) {
        event.preventDefault();
        const { url, token, title } = event.currentTarget.dataset;
        setModalTitle(title || '');
        this.post(url, { _token: token });
    }

    /**
     * The templates for the reservations picked. While an e-mail is written (data-inprocess) only
     * files to attach, and the server keeps what was typed.
     */
    chooseTemplate(event) {
        event.preventDefault();
        const { url, title, templateId, inprocess } = event.currentTarget.dataset;
        let data = { inProcess: 'false' };
        const form = this.element.querySelector('#template-form');
        if (inprocess === 'true' && form) {
            this.syncEditors();
            data = new FormData(form);
            data.set('templateId', templateId || '');
            data.set('inProcess', 'true');
        }
        setModalTitle(title || '');
        this.post(url, data);
    }

    /** A template written out for the reservations, as e-mail or PDF to edit */
    preview(event) {
        event.preventDefault();
        const { url, title, inprocess } = event.currentTarget.dataset;
        setModalTitle(title || '');
        this.post(url, { inProcess: inprocess || 'false' });
    }

    // ----- the e-mail and its attachments -----

    /** A PDF or an invoice of the reservations attached to the e-mail being written */
    attach(event) {
        event.preventDefault();
        const { url, attachmentId, isInvoice } = event.currentTarget.dataset;
        request({
            url,
            method: 'POST',
            data: { id: attachmentId, isInvoice: isInvoice === 'true' ? 'true' : 'false' },
            loader: false,
            onSuccess: (data) => {
                if (!this.showFeedback(data)) {
                    this.showDraft();
                }
            },
        });
    }

    /** Takes an attachment off the e-mail (the document stays) */
    detach(event) {
        event.preventDefault();
        const link = event.currentTarget;
        const token = link.closest('form')?.querySelector('[name="_csrf_token"]')?.value;
        request({
            url: link.dataset.url,
            method: 'POST',
            data: { id: link.dataset.attachmentId, _csrf_token: token },
            loader: false,
            onSuccess: (data) => {
                if (!this.showFeedback(data)) {
                    link.closest('li')?.remove();
                }
            },
        });
    }

    /**
     * Sends the e-mail; the server answers with what is missing, else nothing. The form stays
     * meanwhile, so a message has its place; its buttons wait, sending takes a moment.
     */
    send(event) {
        event.preventDefault();
        this.syncEditors();
        const form = event.currentTarget;
        const buttons = document.querySelectorAll(`[form="${form.id}"], #${form.id} [type="submit"]`);
        buttons.forEach((button) => { button.disabled = true; });
        request({
            url: form.dataset.url,
            method: 'POST',
            data: serializeForm(form),
            loader: false,
            onSuccess: (data) => this.announceSentUnlessFeedback(data),
            onError: (message) => this.showAlert(message),
            onComplete: () => buttons.forEach((button) => { button.disabled = false; }),
        });
    }

    /**
     * Saves the PDF for every reservation picked. Written as attachment, the e-mail is shown
     * again with it (the server answers with a marker); else the details.
     */
    saveFile(event) {
        event.preventDefault();
        this.syncEditors();
        const form = event.currentTarget;
        request({
            url: form.dataset.url,
            method: 'POST',
            data: serializeForm(form),
            loader: false,
            onError: (message) => this.showAlert(message),
            onSuccess: (data) => {
                if (data.includes('data-is-attachment')) {
                    this.showDraft();
                } else {
                    this.backUnlessFeedback(data);
                }
            },
        });
    }

    /** The e-mail being written, with its attachments */
    showDraft() {
        setModalTitle(this.draftTitleValue);
        this.post(this.draftUrlValue, { inProcess: 'false' });
    }

    // ----- documents sent -----

    /** An e-mail sent, with recipient, text and attachments */
    showMail(event) {
        event.preventDefault();
        const { url, title, reservationId } = event.currentTarget.dataset;
        setModalTitle(title || '');
        this.post(url, { reservationId });
    }

    /** The details of the reservation on their documents */
    back(event) {
        event?.preventDefault();
        request({ url: this.detailsUrlValue, target: this.dialogContent });
    }

    // ----- helpers -----

    /** Shows what the server says, or goes back to the details when it says nothing */
    backUnlessFeedback(data) {
        if (!this.showFeedback(data)) {
            this.back();
        }
    }

    /** Shows what the server says, or goes back to the details and tells the page the e-mail was sent */
    announceSentUnlessFeedback(data) {
        if (!this.showFeedback(data)) {
            this.back();
            this.dispatch('sent', { target: document });
        }
    }

    /** Shows the server's messages above the content; false when there are none */
    showFeedback(data) {
        const overlay = this.dialogContent?.querySelector('#flash-message-overlay');
        if (!overlay || typeof data !== 'string' || data.trim() === '') {
            return false;
        }
        overlay.innerHTML = data;
        return true;
    }

    /** A request that failed: its message above the content */
    showAlert(message) {
        const overlay = this.dialogContent?.querySelector('#flash-message-overlay');
        if (!overlay || !message) {
            return;
        }
        const alert = document.createElement('div');
        alert.className = 'alert alert-danger alert-dismissible fade show';
        alert.setAttribute('role', 'alert');
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn-close';
        close.dataset.bsDismiss = 'alert';
        close.setAttribute('aria-label', 'Close');
        alert.append(document.createTextNode(message), close);
        overlay.replaceChildren(alert);
    }

        /** Posts `data` and shows the answer as the dialog's content */
    post(url, data) {
        if (url) {
            request({ url, method: 'POST', data, target: this.dialogContent });
        }
    }
}
