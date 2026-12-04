import { Controller } from '@hotwired/stimulus';
import { request, serializeForm } from '../js/http.js';
import { closeDialog, dialogParts } from '../js/dialog.js';
import { enableDeletePopover } from '../js/utils.js';

/* stimulusFetch: 'lazy' */

/**
 * Calendar entries in the shared dialog: an entry opened from the plan (new, changed, reopened
 * after confirming, deleted), and the reminders of calendars that ask for confirmation, opened
 * from the notifications on any page and confirmed one by one.
 *
 * Every change tells the page (calendar-entry:changed): the plan reloads its table, the bell its
 * count. An entry's dialog closes then; the reminders are loaded again (url).
 */
export default class extends Controller {
    static values = { url: String };

    connect() {
        this.element.querySelectorAll('.js-calendar-entry-delete').forEach((trigger) => {
            enableDeletePopover({ root: trigger, onSuccess: () => this.done() });
        });
    }

    /** Saves the entry; the server answers with the form when something is missing */
    save(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const content = dialogParts()?.content;
        request({
            url: form.action,
            method: 'POST',
            data: serializeForm(form),
            target: content,
            onSuccess: (html) => {
                if (html.trim() !== '') {
                    content.innerHTML = html;
                } else {
                    this.done();
                }
            },
        });
    }

    /** Reopens a confirmed entry, so the reminders list it again */
    unconfirm(event) {
        event.preventDefault();
        this.post(event.currentTarget, () => this.done());
    }

    /** Confirms a reminder; the list follows */
    confirm(event) {
        event.preventDefault();
        this.post(event.currentTarget, () => {
            this.dispatch('changed', { target: document });
            const content = dialogParts()?.content;
            if (this.urlValue && content) {
                request({ url: this.urlValue, target: content, loader: false });
            }
        });
    }

    /** Posts the button's token to its url */
    post(button, onSuccess) {
        request({
            url: button.dataset.url,
            method: 'POST',
            data: { _token: button.dataset.token || '' },
            loader: false,
            onSuccess,
        });
    }

    /** The entry is changed: the dialog closes, the page follows */
    done() {
        closeDialog();
        this.dispatch('changed', { target: document });
    }
}
