import { Controller } from '@hotwired/stimulus';
import { Dropdown } from 'bootstrap';
import { request } from '../js/http.js';

/**
 * Check-in cell of a frontdesk or check-in overview row: marks a check-in at the desk, takes it
 * back or mails the invitation, then swaps the cell for the one the server renders with the new
 * state. A cell that comes with a notice (the outcome, e.g. "invitation sent") opens its menu
 * again, where the notice stands at the top.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        url: String,
        token: String,
        notice: Boolean,
    };

    connect() {
        if (this.noticeValue) {
            const toggle = this.element.querySelector('[data-bs-toggle="dropdown"]');
            if (toggle) {
                Dropdown.getOrCreateInstance(toggle).show();
            }
        }
    }

    send({ params: { intent } }) {
        const toggle = this.element.querySelector('[data-bs-toggle="dropdown"]');
        Dropdown.getInstance(toggle)?.hide();
        request({
            url: this.urlValue,
            method: 'POST',
            data: { _token: this.tokenValue, intent },
            loader: false,
            onSuccess: (html) => {
                this.element.outerHTML = html;
            },
        });
    }
}
