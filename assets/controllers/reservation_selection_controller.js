import { Controller } from '@hotwired/stimulus';
import { request, serializeForm } from '../js/http.js';
import { dialogParts } from '../js/dialog.js';
import { iniStartOrEndDate } from '../js/utils.js';

/* stimulusFetch: 'lazy' */

/**
 * The reservations a document or an invoice is for, in the shared dialog; the server keeps them
 * (documents and invoices each their own). On the selection a reservation is taken out again
 * (removeUrl); the search finds more by period or by guest, and a hit picked goes into the
 * selection, which the server shows again (selectUrl). What comes before and after (the start
 * from a reservation, "add another", on to the templates or the positions) is the flow's own.
 */
export default class extends Controller {
    static targets = ['filterButton', 'filter', 'results'];
    static values = { removeUrl: String, selectUrl: String };

    /** Takes a reservation out (by its place in the selection) */
    remove(event) {
        event.preventDefault();
        this.showAnswer(this.removeUrlValue, { reservationkey: event.currentTarget.dataset.reservationKey });
    }

    /** The search by period or by guest (action param filter), the switch marks the one shown */
    filter(event) {
        event.preventDefault();
        const { filter } = event.params;
        this.filterButtonTargets.forEach((button) => {
            const active = button.dataset.reservationSelectionFilterParam === filter;
            button.classList.toggle('active', active);
            button.setAttribute('aria-pressed', String(active));
        });
        this.filterTargets.forEach((container) => container.classList.toggle('d-none', container.dataset.filter !== filter));
    }

    /** Reservations in the period; a start alone gets the day after as its end */
    searchPeriod(event) {
        event.preventDefault();
        iniStartOrEndDate('from', 'end', 1);
        this.search(event.currentTarget.dataset.url, event.currentTarget.form);
    }

    /** Reservations of the guests found by name */
    searchGuest(event) {
        event.preventDefault();
        this.search(event.currentTarget.dataset.url, event.currentTarget);
    }

    /** A hit goes into the selection; without one (data-reservation-id) back to the selection */
    select(event) {
        event.preventDefault();
        this.showAnswer(this.selectUrlValue, { reservationid: event.currentTarget.dataset.reservationId ?? '' });
    }

    search(url, form) {
        if (url && form && this.hasResultsTarget) {
            request({ url, method: 'POST', data: serializeForm(form), target: this.resultsTarget });
        }
    }

    /** Posts `data` and shows the answer as the dialog's content */
    showAnswer(url, data) {
        const content = dialogParts()?.content;
        if (url && content) {
            request({ url, method: 'POST', data, target: content });
        }
    }
}
