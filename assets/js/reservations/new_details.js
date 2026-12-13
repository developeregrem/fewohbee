import { send } from '../http.js';

/**
 * The times, status, origin and remark in the preview of a new booking
 * (Reservations/reservation_form_show_fields.html.twig) go to the session before the preview loads
 * anew or is left (ReservationServiceController::saveNewReservationDetailsAction), so it shows them
 * again, e.g. after an extra price, and its prices follow the origin. Resolves once saved, at once
 * where `root` holds no preview.
 */
export function saveDetails(root) {
    const section = root?.querySelector('[data-details-url]');
    if (!section) {
        return Promise.resolve();
    }
    const data = new URLSearchParams();
    section.querySelectorAll('input[name], select[name], textarea[name]').forEach((field) => data.append(field.name, field.value));
    data.append('_token', section.dataset.detailsToken || '');

    return send(section.dataset.detailsUrl, { method: 'POST', data }).catch(() => {});
}
