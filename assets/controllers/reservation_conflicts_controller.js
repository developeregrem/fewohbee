import { Controller } from '@hotwired/stimulus';
import { request } from '../js/http.js';
import { dialogParts } from '../js/dialog.js';
import { enableDeletePopover } from '../js/utils.js';

/* stimulusFetch: 'lazy' */

/**
 * The conflicts of imported stays in the shared dialog, opened from the plan's conflict button or
 * the notifications on any page: stays the import of another portal's calendar could not place,
 * resolved once their days are free or ignored; below them imported stays without a guest yet, a
 * page at a time.
 *
 * Every change loads the list again (url, with the page shown) and tells the page
 * (reservation-conflicts:changed): the plan reloads its table, the bell its count. Each list
 * tells its count (reservation-conflicts:listed) for the plan's conflict button.
 */
export default class extends Controller {
    static values = { url: String, count: Number };

    connect() {
        this.dispatch('listed', { target: document, detail: { count: this.countValue } });
        // Ignoring is a deletion to confirm; the server answers with the list
        this.element.querySelectorAll('[data-popover="delete"]').forEach((trigger) => {
            enableDeletePopover({ root: trigger, onSuccess: (_trigger, html) => this.changed(html) });
        });
    }

    /** Places a stay again: possible once no reservation or block has its room on its days */
    resolve(event) {
        event.preventDefault();
        const trigger = event.currentTarget;
        request({
            url: trigger.dataset.url,
            method: 'POST',
            data: { _token: trigger.dataset.token || '' },
            loader: false,
            onSuccess: (data) => {
                if (!this.showFeedback(data)) {
                    this.changed();
                }
            },
        });
    }

    /** Another page of the stays without a guest */
    page(event) {
        event.preventDefault();
        this.load(event.currentTarget.getAttribute('href'));
    }

    /** Tells the page and shows the list after the change: the server's answer, or loaded again */
    changed(html = null) {
        this.dispatch('changed', { target: document });
        if (html) {
            dialogParts().content.innerHTML = html;
        } else {
            this.load(this.urlValue);
        }
    }

    load(url) {
        const content = dialogParts()?.content;
        if (url && content) {
            request({ url, target: content });
        }
    }

    /** Shows what the server says above the list; false when it says nothing */
    showFeedback(data) {
        const overlay = this.element.querySelector('#flash-message-overlay');
        if (!overlay || typeof data !== 'string' || data.trim() === '') {
            return false;
        }
        overlay.innerHTML = data;
        return true;
    }
}
