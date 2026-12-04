import { Controller } from '@hotwired/stimulus';
import { iniStartOrEndDate } from '../js/utils.js';

/* stimulusFetch: 'lazy' */

/**
 * The search for further reservations of a document or an invoice: switches between the search by
 * period and by guest, and sends the period search when a date changes. Everything else is plain
 * forms in Turbo frames (reservation_form_select_reservation_fields.html.twig): the searches load
 * their hits into a frame of their own, a hit and taking a reservation out send the selection's
 * frame to the server, which shows it again.
 */
export default class extends Controller {
    static targets = ['filterButton', 'filter'];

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

    /** A start alone gets the day after as its end (and the other way round); then it searches */
    searchPeriod(event) {
        iniStartOrEndDate('from', 'end', 1);
        event.currentTarget.form.requestSubmit();
    }
}
