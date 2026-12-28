import { Controller } from '@hotwired/stimulus';
import { send, serializeForm } from '../js/http.js';
import { dialogParts, initDialogContent } from '../js/dialog.js';

/**
 * A form sent without leaving the page, mostly one of the shared dialog. The answer decides what
 * follows:
 * - the form again, with its errors (it has a .modal-body): it replaces the dialog's content;
 * - something else (feedback.html.twig with the messages of a refusal): shown in the form's
 *   #flash-message-overlay, the form stays as it is;
 * - nothing: saved. The page loads anew, or the one of success-url.
 *
 *   <form data-controller="ajax-form" data-action="submit->ajax-form#submit"
 *         data-ajax-form-url-value="…" data-ajax-form-success-url-value="…">
 *
 * Before that page loads, `ajax-form:saved` is dispatched; where the dialog was opened from a page
 * that wants to go on by itself, preventDefault() keeps success-url from being followed.
 *
 * Without url the form's action is used. A controller that prepares the form (fills hidden
 * fields) comes first in data-action: submit->prices#beforeSubmitAction submit->ajax-form#submit.
 *
 * Loaded at once, not lazily: a form sent before its controller is there would leave the page.
 *
 * A checkbox can show or hide a part of the form:
 *   <input type="checkbox" data-action="change->ajax-form#reveal" data-ajax-form-fields-param="#fields">
 */
export default class extends Controller {
    static values = {
        url: String,
        successUrl: String,
    };

    async submit(event) {
        event.preventDefault();
        const form = this.element;
        const button = event.submitter || form.querySelector('[type="submit"]');
        this.setBusy(button, true);

        let text;
        try {
            const response = await send(this.urlValue || form.action, {
                method: form.getAttribute('method') || 'POST',
                data: serializeForm(form),
            });
            text = await response.text();
            // 422: a form Symfony found invalid; its content is the form with the errors
            if (!response.ok && response.status !== 422) {
                throw new Error(text || response.statusText);
            }
        } catch (error) {
            this.setBusy(button, false);
            if (!this.showMessage(error.message) && !this.replaceDialog(error.message)) {
                console.error(error);
            }
            return;
        }
        this.setBusy(button, false);

        if (text.includes('modal-body') && this.replaceDialog(text)) {
            return;
        }
        if (text.trim() !== '' && this.showMessage(text)) {
            return;
        }
        if (this.dispatch('saved', { cancelable: true }).defaultPrevented) {
            return;
        }
        if (this.successUrlValue) {
            window.location.href = this.successUrlValue;
        } else {
            window.location.reload();
        }
    }

    /** Puts `html` into the shared dialog in place of this form; false if the form is not there */
    replaceDialog(html) {
        const dialog = dialogParts();
        if (!dialog?.content.contains(this.element)) {
            return false;
        }
        dialog.content.innerHTML = html;
        initDialogContent(dialog.content);

        return true;
    }

    reveal({ currentTarget, params }) {
        this.element.querySelector(params.fields)?.classList.toggle('d-none', !currentTarget.checked);
    }

    /** Puts `html` into the form's message area; false if the form has none */
    showMessage(html) {
        const overlay = this.element.querySelector('#flash-message-overlay');
        if (!overlay) {
            return false;
        }
        overlay.innerHTML = html;

        return true;
    }

    /** Locks the button while the form is on its way; a button of type input says so with … */
    setBusy(button, busy) {
        if (!button) {
            return;
        }
        button.disabled = busy;
        if (button instanceof HTMLInputElement) {
            if (busy) {
                button.dataset.label = button.value;
                button.value = `${button.value}…`;
            } else if (button.dataset.label !== undefined) {
                button.value = button.dataset.label;
            }
        }
    }
}
