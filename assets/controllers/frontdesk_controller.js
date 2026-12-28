import { Controller } from '@hotwired/stimulus';
import { request } from '../js/http.js';

/* stimulusFetch: 'lazy' */

/**
 * The day of the front desk: a reservation's status changed in its row, and the day loaded again
 * afterwards, as when a reservation opened from it changes in its dialog
 * (reservation-dialog:changed, :deleted) or an e-mail is sent from there (correspondence:sent),
 * as automations may change the status. The housekeeping controller on the same element loads
 * the day, as it does for the filters; dialogs open through remote-dialog.
 */
export default class extends Controller {
    static reloadOn = ['reservation-dialog:changed', 'reservation-dialog:deleted', 'correspondence:sent'];

    connect() {
        this.boundReload = () => this.reload();
        this.constructor.reloadOn.forEach((name) => document.addEventListener(name, this.boundReload));
    }

    disconnect() {
        this.constructor.reloadOn.forEach((name) => document.removeEventListener(name, this.boundReload));
    }

    /** Saves the status picked; the day follows (its filters may leave the reservation out now) */
    updateStatus(event) {
        const select = event.currentTarget;
        const { url, token } = select.dataset;
        if (!url || !token) {
            return;
        }
        select.disabled = true;
        request({
            url,
            method: 'POST',
            loader: false,
            data: { status: select.value, _token: token },
            onSuccess: () => this.reload(),
            // Not saved: the day shows the status it has
            onError: () => this.reload(),
            onComplete: () => { select.disabled = false; },
        });
    }

    reload() {
        this.application.getControllerForElementAndIdentifier(this.element, 'housekeeping')?.submitFilters();
    }
}
